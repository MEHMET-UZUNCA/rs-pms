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
# Bütün çıktı storage/logs/guncelleme-YYYYAAGG-SSDDss.log'a da yazılır (gizli değer yazılmaz); yarıda kalırsa en sonda duran adım, sitenin
# durumu ve yapılacak komut kutu içinde yazar. SSH bağlantısı koparsa betik durmaz (SIGHUP yok sayılır), günlüğe yazmayı sürdürür.
# git pull sonrası adımlar çekilen (yeni) betikten çalışır (--cekildi; kendi kendini yeniden başlatır): yeni sürümün adımları ilk
# güncellemede de uygulanır. Betiğin gövdesi bir işlevdir: dosya çalışırken değişse de bash okuduğunu çalıştırır.
set -euo pipefail
cd "$(dirname "$0")/.."

main() {
    local SKIP_BACKUP=0 PULLED_ALREADY=0 arg
    for arg in "$@"; do
        case "$arg" in
            --yedeksiz) SKIP_BACKUP=1 ;;
            --cekildi) PULLED_ALREADY=1 ;;   # iç kullanım: git pull yapıldı, bakım modu açık; bu (yeni) betik kalan adımları yürütür
            -h|--help) sed -n '2,/^set -e/p' "$0" | grep '^#' | sed 's/^# \{0,1\}//'; exit 0 ;;
            *) echo "Bilinmeyen seçenek: $arg (yalnız --yedeksiz)" >&2; exit 2 ;;
        esac
    done

    if [ "$(id -u)" -eq 0 ]; then
        echo "Root olarak çalıştırmayın. Önce: su -s /bin/bash - pms" >&2
        exit 1
    fi

    # Günlük: ilk çağrıda açılır; --cekildi ile yeniden başlayan betik aynı günlüğe (miras aldığı çıktıya) yazar
    if [ -z "${GUNCELLE_LOG:-}" ]; then
        mkdir -p storage/logs
        GUNCELLE_LOG="storage/logs/guncelleme-$(date '+%Y%m%d-%H%M%S').log"
        export GUNCELLE_LOG
        (umask 077; : > "$GUNCELLE_LOG")
        trap '' HUP   # SSH koparsa güncelleme yarıda kalmaz (alt süreçler de yok sayar); çıktı günlükte sürer
        exec > >(tee --output-error=warn -a "$GUNCELLE_LOG") 2>&1
        echo "== Güncelleme başladı $(date '+%Y-%m-%d %H:%M:%S') — günlük: $GUNCELLE_LOG"
    fi

    # Durum: hangi adımda, site ne halde, yarıda kalırsa ne yapılacak (EXIT tuzağı en sonda kutu içinde yazar)
    STEP="başlangıç"
    STEP_CMD=""
    PHASE="open"   # open: site açık, hiçbir şey değişmedi | pre_db: bakımda, veritabanı değişmedi | db: göç başladı | done
    [ "$PULLED_ALREADY" -eq 1 ] && PHASE="pre_db"
    trap finish EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM

    # Denetim 9: güncelleme başlarken yapılandırma önbellekli miydi (canlı: evet). Önbellekliyse elle "git pull" yapılmış olsa da yeni kod
    # eski önbellekteki saat dilimiyle (UTC) yazar; yerel saat aşağıdaki optimize adımından sonra başlar. Yeniden başlayan betik ilk
    # çağrının değerlerini kullanır.
    START_UTC=${GUNCELLE_START_UTC:-$(date -u '+%Y-%m-%d %H:%M:%S')}
    if [ -n "${GUNCELLE_CONFIG_WAS_CACHED:-}" ]; then
        CONFIG_WAS_CACHED=$GUNCELLE_CONFIG_WAS_CACHED
    else
        CONFIG_WAS_CACHED=0
        [ -f bootstrap/cache/config.php ] && CONFIG_WAS_CACHED=1
    fi

    if [ "$PULLED_ALREADY" -eq 0 ]; then
        debug_check

        step "Yedek" "php artisan pms:backup"
        if ! php artisan pms:backup; then
            if [ "$SKIP_BACKUP" -eq 1 ]; then
                echo "UYARI: yedek alınamadı; --yedeksiz verildiği için YEDEKSİZ devam ediliyor." >&2
            else
                STEP_CMD="sebebi giderip: bash scripts/guncelle.sh (bilerek yedeksiz: bash scripts/guncelle.sh --yedeksiz)"
                echo "HATA: yedek alınamadı (BACKUP_PATH, mysqldump, disk alanı). Hiçbir şey değişmedi, site açık." >&2
                echo "      Sebebi giderip yeniden çalıştırın; bilerek yedeksiz güncellemek için: bash scripts/guncelle.sh --yedeksiz" >&2
                exit 1
            fi
        fi

        step "Bakım modu" "php artisan down --retry=30"
        php artisan down --retry=30 || true
        PHASE="pre_db"

        step "Kod (git pull)" "git status; git pull --ff-only"
        git pull --ff-only
        # Kalan adımlar çekilen betikten: yeni sürümün adımları bu güncellemede de çalışır (tuzak kalkar, yeni süreç kendi tuzağını kurar)
        trap - EXIT
        export GUNCELLE_START_UTC="$START_UTC" GUNCELLE_CONFIG_WAS_CACHED="$CONFIG_WAS_CACHED"
        exec bash scripts/guncelle.sh --cekildi
    fi

    step "Sunucu araçları (kimlik tarama OCR, docs/23)" ""
    # AlmaLinux / CWP: dnf (tesseract EPEL deposunda); Ubuntu: apt
    local OCR_INSTALL tool
    if command -v dnf >/dev/null 2>&1; then
        OCR_INSTALL="root olarak: dnf install -y epel-release && dnf install -y tesseract poppler-utils ImageMagick"
    else
        OCR_INSTALL="sudo apt install tesseract-ocr poppler-utils imagemagick"
    fi
    for tool in tesseract pdftoppm convert; do
        command -v "$tool" >/dev/null 2>&1 || echo "UYARI: $tool yok; taramalar elle eşleşir. Kurulum: $OCR_INSTALL"
    done

    step "PHP paketleri" "composer install --no-dev --optimize-autoloader --no-interaction"
    composer install --no-dev --optimize-autoloader --no-interaction

    # Denetim 10: göç başladıktan sonra hata olursa site yarım şemayla açılmaz; bakımda kalır
    step "Veritabanı" "php artisan migrate --force"
    PHASE="db"
    php artisan migrate --force
    step "Tanımlar" "php artisan db:seed --class=RocksHotelReferenceSeeder --force"
    php artisan db:seed --class=RocksHotelReferenceSeeder --force

    # Eski işçiler durur: hesabın işlem / iş parçacığı sınırında derlemeye yer açılır (bakım modunda işleri yok; cron yeniden başlatır)
    stop_workers
    # CWP hesaplarında işlem / iş parçacığı sınırı var; Vite'ın derleyicisi (rolldown: rayon + tokio) ve Node varsayılan olarak çekirdek
    # sayısı kadar iş parçacığı açar ve "Resource temporarily unavailable" ile düşer (çıkış 134; canlıda 24.12.2026). Hepsi bire indirilir,
    # yine olmazsa sınırdaki geçici işlemler (cron) bitsin diye beklenip yeniden denenir. Süre farkı bir saniyenin altındadır.
    local BUILD_ENV="RAYON_NUM_THREADS=1 TOKIO_WORKER_THREADS=1 ROLLDOWN_WORKER_THREADS=1 ROLLDOWN_MAX_BLOCKING_THREADS=1 UV_THREADPOOL_SIZE=1 NODE_OPTIONS=--v8-pool-size=1"
    step "Ekranlar" "npm ci --no-audit --no-fund && $BUILD_ENV npm run build"
    local try
    for try in 1 2 3; do
        # shellcheck disable=SC2086
        if env UV_THREADPOOL_SIZE=1 npm ci --no-audit --no-fund && env $BUILD_ENV npm run build; then
            break
        fi
        if [ "$try" -eq 3 ]; then
            echo "HATA: ekranlar derlenemedi. İşlem sınırı: $(ulimit -u), hesabın çalışan iş parçacığı: $(ps -L -u "$(id -u)" --no-headers 2>/dev/null | wc -l)" >&2
            exit 1
        fi
        echo "UYARI: ekranlar derlenemedi ($try. deneme); 20 sn sonra yeniden denenecek." >&2
        sleep "${GUNCELLE_BEKLE:-20}"
    done

    step "Fidelio köprüsü (sürücü kuruluysa ve köprü kaynağı değiştiyse yeniden derlenir; indirme yok)" ""
    # Başarısızlık güncellemeyi durdurmaz: Fidelio aktarımı / bağlantı denemesi "köprü eski" der, Geçiş Merkezi komutu gösterir (docs/06 §6.6)
    bash scripts/fidelio-surucu.sh --derle \
        || echo "UYARI: Fidelio köprüsü derlenemedi; güncelleme sürüyor. Sonra elle: bash scripts/fidelio-surucu.sh (docs/06 §6.6)." >&2

    step "Önbellek" "php artisan optimize:clear && php artisan optimize"
    php artisan optimize:clear
    php artisan optimize

    step "Arka plan işleri (cron bir dakika içinde yeni kodla başlatır)" ""
    stop_workers

    # Denetim 9: saat dilimi kesimi. Eski (UTC) yazanlar artık durdu, site henüz açılmadı, zamanlayıcı bakım modunda çalışmaz: kesim şimdi.
    # Önbellek yoktuysa ve kod bu betikten önce çekildiyse yeni kod o andan beri yerel yazıyordur: kesim kodun çekildiği an (git reflog).
    step "Saat dilimi kesimi" ""
    local CUTOVER_UTC PULLED PULLED_UTC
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

    step "Site açılıyor" "php artisan up"
    php artisan up
    PHASE="done"
    echo "== Tamam: $(git log --oneline -1) — günlük: $GUNCELLE_LOG"
    debug_check
}

# Sürekli çalışan arka plan işleri (dinleyiciler, kuyruk işçisi)
stop_workers() {
    pkill -u "$(id -u)" -f "pms:simphony-listen" || true
    pkill -u "$(id -u)" -f "pms:interface-listen" || true
    pkill -u "$(id -u)" -f "queue:work" || true
}

# Adımın adı ve yarıda kalırsa elle çalıştırılacak komutu
step() {
    STEP="$1"
    STEP_CMD="$2"
    echo "== $1"
}

# Yarıda kalınca (hata, Ctrl+C, sonlandırma): sitenin durumu, duran adım ve yapılacak komut en sonda, kutu içinde
finish() {
    local code=$?
    trap - EXIT
    [ "$code" -eq 0 ] && return 0
    local site next
    case "$PHASE" in
        open)
            site="AÇIK — hiçbir şey değişmedi"
            next="sebebi giderip: bash scripts/guncelle.sh" ;;
        pre_db)
            # Göçten önce: veritabanı değişmedi; site önceki derlenmiş ekranlarla yeniden açılır
            php artisan up >/dev/null 2>&1 || true
            site="AÇILDI — veritabanı değişmedi (yeni kod, önceki ekranlar)"
            next="sebebi giderip: bash scripts/guncelle.sh" ;;
        db)
            site="BAKIM MODUNDA (503) — veritabanı güncellemesi başladı, yarım şemayla açılmaz"
            next="sebebi giderip: bash scripts/guncelle.sh (göçler kaldığı yerden sürer); gerekirse yedekten dönüş: docs/15 §15.6" ;;
        *)
            site="?"
            next="bash scripts/guncelle.sh" ;;
    esac
    {
        echo ""
        echo "########################################################################"
        echo "##  GÜNCELLEME YARIDA KALDI (çıkış kodu $code)"
        echo "##  Duran adım : $STEP"
        [ -n "$STEP_CMD" ] && echo "##  Adımın komutu: $STEP_CMD"
        echo "##  Site       : $site"
        echo "##  Yapılacak  : $next"
        echo "##  Günlük     : ${GUNCELLE_LOG:-?} (hata mesajı kutunun hemen üstünde)"
        echo "##  Durum      : php artisan pms:health (bakım modu açıksa HATA satırı)"
        echo "########################################################################"
    } >&2
    sleep 0.2   # tee günlüğe yazsın
    return "$code"
}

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

main "$@"
exit $?
