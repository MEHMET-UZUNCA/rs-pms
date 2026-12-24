#!/usr/bin/env bash
# Veritabanını SIFIRDAN kurar; aynı klasör ve .env kalır (docs/15 §15.14). pms kullanıcısıyla, proje klasöründen çalıştırılır:
#   cd /home/pms/rs-pms && bash scripts/sifirla.sh --yonetici MU --ad "M.U" --eposta kullanici@ornek.com
# Korunur: .env (APP_KEY, veritabanı parolası), storage/app/private (ekler, taramalar, personel dosyaları, yüklenen logo ve giriş fotoğrafı), kod ve derlenmiş ekranlar.
# Silinir: veritabanındaki her şey (tablolar, görünümler, tetikleyiciler); kullanıcılar, ayarlar ve ekrandan değiştirilen tanımlar dahil.
# Sırası: gerçek kayıt denetimi (rezervasyon, folyo kaydı, fatura, profil, gece kapanışı; varsa sayılar gösterilir ve açık onay istenir)
#   → onay → bakım modu → servisler durur, cron kilitleri tutulur → yedek (pms:backup --files; alınamazsa durur, veritabanına dokunulmaz,
#   site açılır) → veritabanı boşaltılır → migrate → tanımlar (RocksHotelReferenceSeeder; demo veri yazılmaz) → ilk yönetici (şifre
#   sorulur) → önbellek → site açılır; kilitler bırakılır, cron servisleri bir dakika içinde başlatır.
# İlk iş günü: tanımlar yazılırken otelin o günkü tarihi (Europe/Nicosia); yalnız gece kapanışı ilerletir (docs/15 §15.14).
# Boşaltmadan sonraki bir adım hata verirse site BAKIM MODUNDA kalır; betik yeniden çalıştırılabilir ya da az önce alınan yedek
# scripts/geri-yukle.sh --canli ile geri yüklenir.
# Seçenekler:
#   --yonetici KULLANICI --ad "AD SOYAD" --eposta E-POSTA   ilk yönetici (zorunlu; rol admin)
#   --evet   gerçek kayıt yoksa onay sormaz (gerçek kayıt varsa yine sorar)
set -euo pipefail
cd "$(dirname "$0")/.."

ADMIN="" NAME="" EMAIL="" YES=0
while [ $# -gt 0 ]; do
    case "$1" in
        --yonetici) ADMIN="${2:-}"; shift 2 ;;
        --ad) NAME="${2:-}"; shift 2 ;;
        --eposta) EMAIL="${2:-}"; shift 2 ;;
        --evet) YES=1; shift ;;
        -h|--help) sed -n '2,/^set -e/p' "$0" | grep '^#' | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Bilinmeyen seçenek: $1 (bash scripts/sifirla.sh --help)" >&2; exit 2 ;;
    esac
done

if [ "$(id -u)" -eq 0 ]; then
    echo "Root olarak çalıştırmayın (dosyalar pms kullanıcısında kalmalı). Önce: su -s /bin/bash - pms" >&2
    exit 1
fi
if [ ! -f .env ]; then
    echo "HATA: .env yok ($(pwd)). Sıfırdan kurulum için docs/15 §15.14 (yeni klasör); bu betik var olan kurulumun veritabanını sıfırlar." >&2
    exit 1
fi
if [ -z "$ADMIN" ] || [ -z "$NAME" ] || [ -z "$EMAIL" ]; then
    echo "HATA: ilk yönetici gerekli: --yonetici KULLANICI --ad \"AD SOYAD\" --eposta E-POSTA (veritabanındaki kullanıcılar da silinir)." >&2
    exit 2
fi

echo "== Veritabanındaki gerçek kayıtlar"
set +e
php artisan pms:real-records
REAL=$?
set -e
case "$REAL" in
    0)
        echo ""
        echo "Veritabanındaki her şey silinir: kullanıcılar, ayarlar, ekrandan değiştirilen tanımlar. .env ve storage/app/private korunur."
        if [ "$YES" -ne 1 ]; then
            read -r -p "Devam etmek için SIFIRLA yazın: " answer
            [ "$answer" = "SIFIRLA" ] || { echo "Vazgeçildi; hiçbir şey değişmedi."; exit 1; }
        fi
        ;;
    2)
        echo "" >&2
        echo "DİKKAT: veritabanında otelin GERÇEK KAYITLARI var (sayılar yukarıda). Sıfırlama bunları siler; yalnız yedekten geri gelir." >&2
        read -r -p "Bilerek silmek için KAYITLARI SIL yazın: " answer
        [ "$answer" = "KAYITLARI SIL" ] || { echo "Vazgeçildi; hiçbir şey değişmedi."; exit 1; }
        ;;
    *)
        echo "HATA: veritabanına ulaşılamadı (.env DB_*). Hiçbir şey değişmedi." >&2
        exit 1
        ;;
esac

# Simphony / santral / TV dinleyicileri ve kuyruk işçisi bakım modunu dinlemez; cron (flock -n, docs/15 §15.9) her dakika yeniden
# başlatır. Önce bunlar durdurulur ve cron'un kilit dosyaları betik bitene kadar burada tutulur (scripts/geri-yukle.sh ile aynı).
LOCK_DIR="${RS_PMS_LOCK_DIR:-$HOME}"
SERVICES="pms:simphony-listen pms:interface-listen queue:work pms:simphony-ifc8-import pms:simphony-relay-import pms:migration-live pms:fidelio-sync pms:scan-inbox pms:scheduled-tasks"
hold_services() {
    local name fd entry p
    local fds=()
    for name in simphony pbx tv queue; do
        exec {fd}>>"$LOCK_DIR/.$name.lock"
        fds+=("$fd:$name")
    done
    local held=() try
    for try in $(seq 1 60); do   # cron arada yeniden başlatırsa tekrar durdurulur
        for p in $SERVICES; do pkill -u "$(id -u)" -f "$p" || true; done
        for entry in "${fds[@]}"; do
            case " ${held[*]} " in *" $entry "*) continue ;; esac
            flock -n "${entry%%:*}" && held+=("$entry")
        done
        [ "${#held[@]}" -lt "${#fds[@]}" ] || break
        sleep 1
    done
    if [ "${#held[@]}" -lt "${#fds[@]}" ]; then
        echo "HATA: servisler 60 sn içinde durmadı (kilitler: $LOCK_DIR/.{simphony,pbx,tv,queue}.lock); veritabanına dokunulmadı." >&2
        return 1
    fi
    sleep 1
    for p in $SERVICES; do
        if pgrep -u "$(id -u)" -f "$p" > /dev/null; then
            echo "HATA: $p hâlâ çalışıyor (Supervisor / systemd yeniden başlatmış olabilir; docs/15 §15.5)." >&2
            echo "      Önce durdurun: sudo supervisorctl stop rs-pms-simphony rs-pms-queue. Veritabanına dokunulmadı." >&2
            return 1
        fi
    done
    echo "Servisler durdu; cron kilitleri sıfırlama bitene kadar tutuluyor ($LOCK_DIR/.{simphony,pbx,tv,queue}.lock)."
}

echo "== Bakım modu"
php artisan down --retry=60 || true
# Veritabanına dokunulmadan önceki hata: site açılır (hiçbir şey değişmedi)
trap 'echo "HATA: sıfırlama başlamadan durdu; veritabanı değişmedi, site açılıyor." >&2; php artisan up || true' EXIT

echo "== Arka plan servisleri durduruluyor"
hold_services

echo "== Yedek (sıfırlamadan önceki hâl; servisler durmuşken)"
BACKUP_OUT=$(php artisan pms:backup --files 2>&1) || {
    printf '%s\n' "$BACKUP_OUT" >&2
    echo "HATA: yedek alınamadı (BACKUP_PATH, mysqldump, disk alanı). Veritabanına dokunulmadı." >&2
    exit 1
}
printf '%s\n' "$BACKUP_OUT"
BACKUP_DB=$(printf '%s\n' "$BACKUP_OUT" | sed -n 's/^Yedek: \([^ ]*\).*/\1/p' | head -n 1)
BACKUP_FILES=$(printf '%s\n' "$BACKUP_OUT" | sed -n 's/^Dosya yedeği: \([^ ]*\).*/\1/p' | head -n 1)

# Bundan sonra veritabanı değişir: hata olursa site yarım veritabanıyla açılmaz
trap 'echo "HATA: sıfırlama yarıda kaldı; site BAKIM MODUNDA. Sebebi giderip betiği yeniden çalıştırın ya da yedeği geri yükleyin:" >&2; echo "      bash scripts/geri-yukle.sh --canli --db ${BACKUP_DB:-<yedek>}${BACKUP_FILES:+ --dosyalar $BACKUP_FILES}" >&2' EXIT

echo "== Veritabanı boşaltılıyor (tablolar, görünümler, tetikleyiciler)"
php artisan db:wipe --force --drop-views

echo "== Veritabanı ve tanımlar"
php artisan migrate --force
php artisan db:seed --class=RocksHotelReferenceSeeder --force

echo "== İlk yönetici ($ADMIN)"
created=0
for try in 1 2 3; do
    if php artisan pms:create-user "$ADMIN" "$NAME" "$EMAIL" --role=admin; then
        created=1
        break
    fi
done
[ "$created" -eq 1 ] || echo "UYARI: yönetici açılamadı. Site açıldıktan sonra: php artisan pms:create-user $ADMIN \"$NAME\" $EMAIL --role=admin" >&2

echo "== Önbellek"
php artisan optimize:clear
php artisan optimize

trap - EXIT
php artisan up
echo ""
echo "Sıfırlama bitti. Yedek: ${BACKUP_DB:-?}${BACKUP_FILES:+ ve $BACKUP_FILES}"
echo "Arka plan servisleri cron ile bir dakika içinde başlar (Supervisor kullanılıyorsa: sudo supervisorctl start rs-pms-simphony rs-pms-queue)."
echo "Sonra: php artisan pms:health (iş günü, servisler, yedek)."
