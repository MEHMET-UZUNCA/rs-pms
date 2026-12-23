#!/usr/bin/env bash
# Canlı sunucuda güncelleme (docs/15). pms kullanıcısıyla, proje klasöründen çalıştırılır:
#   su -s /bin/bash - pms
#   cd /home/pms/rs-pms && bash scripts/guncelle.sh
# Sırası: yedek → bakım modu → git pull → paketler → veritabanı → tanımlar → ekranlar → Fidelio köprüsü → önbellek → arka plan işlerini
# yeniden başlat → aç.
# Yedek alınamazsa hiçbir şey yapmadan durur (site açık kalır); bilerek yedeksiz devam etmek için: bash scripts/guncelle.sh --yedeksiz
# Veritabanı göçünden önceki bir adım hata verirse site eski kodla yeniden açılır; göç başladıktan sonraki hatada site BAKIM MODUNDA
# kalır (yarım şemayla açılmaz): sebebi giderip betiği yeniden çalıştırın, göçler kaldığı yerden devam eder (docs/15 §15.7).
# Eski dinleyiciler durdurulduktan sonra, site açılmadan saat dilimi kesimi kaydedilir (bir kez; docs/28 §28.1a).
set -euo pipefail
cd "$(dirname "$0")/.."

SKIP_BACKUP=0
for arg in "$@"; do
    case "$arg" in
        --yedeksiz) SKIP_BACKUP=1 ;;
        -h|--help) sed -n '2,/^set -e/p' "$0" | grep '^#' | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Bilinmeyen seçenek: $arg (yalnız --yedeksiz)" >&2; exit 2 ;;
    esac
done

# Denetim 9: güncelleme başlarken yapılandırma önbellekli miydi (canlı: evet). Önbellekliyse elle "git pull" yapılmış olsa da yeni kod eski
# önbellekteki saat dilimiyle (UTC) yazar; yerel saat aşağıdaki optimize adımından sonra başlar.
START_UTC=$(date -u '+%Y-%m-%d %H:%M:%S')
CONFIG_WAS_CACHED=0
[ -f bootstrap/cache/config.php ] && CONFIG_WAS_CACHED=1

if [ "$(id -u)" -eq 0 ]; then
    echo "Root olarak çalıştırmayın. Önce: su -s /bin/bash - pms" >&2
    exit 1
fi

# Güvenlik (tester bulgusu): canlıda APP_DEBUG=true ise hata ekranları ve API cevapları iç ayrıntı gösterebilir
debug_check() {
    local state
    state=$(php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config("app.env"), "|", config("app.debug") ? "1" : "0";' 2>/dev/null || echo "?|?")
    if [ "$state" = "production|1" ]; then
        echo "" >&2
        echo "!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!" >&2
        echo "!!  UYARI: APP_ENV=production iken APP_DEBUG=true.                     !!" >&2
        echo "!!  Hata ekranları iç ayrıntı (dosya yolu, sorgu) gösterebilir.         !!" >&2
        echo "!!  .env'de APP_DEBUG=false yapın, sonra: php artisan optimize          !!" >&2
        echo "!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!" >&2
        echo "" >&2
    fi
}
debug_check

echo "== Yedek"
if ! php artisan pms:backup; then
    if [ "$SKIP_BACKUP" -eq 1 ]; then
        echo "UYARI: yedek alınamadı; --yedeksiz verildiği için YEDEKSİZ devam ediliyor." >&2
    else
        echo "HATA: yedek alınamadı (BACKUP_PATH, mysqldump, disk alanı). Hiçbir şey değişmedi, site açık." >&2
        echo "      Sebebi giderip yeniden çalıştırın; bilerek yedeksiz güncellemek için: bash scripts/guncelle.sh --yedeksiz" >&2
        exit 1
    fi
fi

echo "== Bakım modu"
php artisan down --retry=30 || true
# Göçten önceki adım hata verirse site bakımda kalmasın: veritabanı değişmedi, önceki derlenmiş ekranlarla açılır, hata ekranda kalır
trap 'echo "HATA: güncelleme yarıda kaldı (veritabanı değişmedi); site yeniden açılıyor (çıktıyı kontrol edin)." >&2; php artisan up || true' ERR

echo "== Kod (git pull)"
git pull --ff-only

echo "== Sunucu araçları (kimlik tarama OCR, docs/23)"
# AlmaLinux / CWP: dnf (tesseract EPEL deposunda); Ubuntu: apt
if command -v dnf >/dev/null 2>&1; then
    OCR_INSTALL="root olarak: dnf install -y epel-release && dnf install -y tesseract poppler-utils ImageMagick"
else
    OCR_INSTALL="sudo apt install tesseract-ocr poppler-utils imagemagick"
fi
for tool in tesseract pdftoppm convert; do
    command -v "$tool" >/dev/null 2>&1 || echo "UYARI: $tool yok; taramalar elle eşleşir. Kurulum: $OCR_INSTALL"
done

echo "== PHP paketleri"
composer install --no-dev --optimize-autoloader --no-interaction

echo "== Veritabanı ve tanımlar"
# Denetim 10: göç başladıktan sonra hata olursa site yarım şemayla açılmaz; bakımda kalır
trap 'echo "HATA: veritabanı güncellemesi başladıktan sonra hata. Site BAKIM MODUNDA bırakıldı (yarım şemayla açılmaz)." >&2; echo "      Sebebi giderip betiği yeniden çalıştırın (göçler kaldığı yerden devam eder); gerekirse yedekten dönüş: docs/15 §15.6." >&2' ERR
php artisan migrate --force
php artisan db:seed --class=RocksHotelReferenceSeeder --force

echo "== Ekranlar"
npm ci --no-audit --no-fund
# CWP hesaplarında işlem / iş parçacığı sınırı var; Vite (rolldown) varsayılan olarak çekirdek sayısı kadar iş parçacığı açar
# ve "Resource temporarily unavailable" ile düşer. Az iş parçacığıyla derlenir, olmazsa tek iş parçacığıyla yeniden denenir.
RAYON_NUM_THREADS=2 UV_THREADPOOL_SIZE=2 npm run build || RAYON_NUM_THREADS=1 UV_THREADPOOL_SIZE=1 npm run build

echo "== Fidelio köprüsü (sürücü kuruluysa ve köprü kaynağı değiştiyse yeniden derlenir; indirme yok)"
# Başarısızlık güncellemeyi durdurmaz: Fidelio aktarımı / bağlantı denemesi "köprü eski" der, Geçiş Merkezi komutu gösterir (docs/06 §6.6)
bash scripts/fidelio-surucu.sh --derle \
    || echo "UYARI: Fidelio köprüsü derlenemedi; güncelleme sürüyor. Sonra elle: bash scripts/fidelio-surucu.sh (docs/06 §6.6)." >&2

echo "== Önbellek"
php artisan optimize:clear
php artisan optimize

echo "== Arka plan işleri (cron bir dakika içinde yeni kodla başlatır)"
pkill -u "$(id -u)" -f "pms:simphony-listen" || true
pkill -u "$(id -u)" -f "pms:interface-listen" || true
pkill -u "$(id -u)" -f "queue:work" || true

# Denetim 9: saat dilimi kesimi. Eski (UTC) yazanlar artık durdu, site henüz açılmadı, zamanlayıcı bakım modunda çalışmaz: kesim şimdi.
# Önbellek yoktuysa ve kod bu betikten önce çekildiyse yeni kod o andan beri yerel yazıyordur: kesim kodun çekildiği an (git reflog).
CUTOVER_UTC=$(date -u '+%Y-%m-%d %H:%M:%S')
if [ "$CONFIG_WAS_CACHED" -eq 0 ]; then
    PULLED=$(git reflog -1 --date=unix --format=%gd 2>/dev/null | sed -n 's/.*@{\([0-9]*\)}.*/\1/p' || true)   # HEAD'in son hareketi
    if [ -n "$PULLED" ]; then
        PULLED_UTC=$(date -u -d "@$PULLED" '+%Y-%m-%d %H:%M:%S')
        [[ "$PULLED_UTC" < "$START_UTC" ]] && CUTOVER_UTC="$PULLED_UTC"
    fi
fi
php artisan pms:timezone-shift --record-cutover="$CUTOVER_UTC" --since="$START_UTC" \
    || echo "UYARI: saat dilimi kesimi kaydedilemedi; pms:timezone-shift'e --before verin (docs/28 §28.1a)." >&2

php artisan up
echo "== Tamam: $(git log --oneline -1)"
debug_check
