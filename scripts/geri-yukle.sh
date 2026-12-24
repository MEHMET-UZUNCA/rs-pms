#!/usr/bin/env bash
# Yedekten geri yükleme (docs/15 §15.6 ve §15.11). pms kullanıcısıyla, proje klasöründen çalıştırılır.
#
# Deneme (geri yükleme testi; canlıya dokunmaz):
#   bash scripts/geri-yukle.sh --db /var/backups/rs-pms/rs-pms_mysql_2026-12-01_041500.sql.gz \
#        --dosyalar /var/backups/rs-pms/rs-pms_files_2026-12-01_041500.tar.gz --hedef-db rs_pms_deneme
#   Veritabanı rs_pms_deneme'ye (içi önce boşaltılır), dosyalar geçici bir klasöre (--dosya-hedef ile değişir) açılır, sonra doğrulanır.
#
# Gerçek geri dönüş (felaket; canlı veritabanı ve storage/app/private DEĞİŞİR):
#   bash scripts/geri-yukle.sh --db … --dosyalar … --canli
#   Sırası: onay ("GERI YUKLE" yazılır; --evet ile sorulmaz) → bakım modu → dinleyiciler, kuyruk ve arka plan işleri durdurulur,
#   cron kilitleri betik bitene kadar tutulur (cron yeniden başlatamaz) → şimdiki durumun yedeği (pms:backup --files) →
#   veritabanı boşaltılıp yüklenir → storage/app/private yedekteki ile değişir (eskisi private.onceki-{zaman} olarak kalır) →
#   migrate → önbellek temizliği → doğrulama → site açılır; kilitler bırakılır, cron servisleri bir dakika içinde başlatır.
#
# Döküm tam mı: sonda "-- Dump completed" satırı aranır (pms:backup --comments ile alır). Yorumsuz alınmış (skip-comments) eski / dış
# dökümde bu satır olmaz: son satırı oturum ayarını geri alan "/*!… SET … */;" ise kabul edilir; o da yoksa (--compact) yalnız
# --sonu-denetlenmeden ile, bilerek yüklenir.
#
# Kimlik bilgisi bu dosyada yoktur: DB_HOST / DB_PORT / DB_DATABASE / DB_USERNAME / DB_PASSWORD .env'den okunur; parola komut satırına değil,
# yalnız sahibinin okuyabildiği geçici bir seçenek dosyasına yazılır ve çıkışta silinir.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT=$(pwd)

usage() {
    sed -n '2,/^set -e/p' "$0" | grep '^#' | sed 's/^# \{0,1\}//'
    exit 2
}

DB_FILE="" FILES_FILE="" TARGET_DB="" FILES_TARGET="" LIVE=0 YES=0 UNCHECKED_END=0
while [ $# -gt 0 ]; do
    case "$1" in
        --db) DB_FILE="${2:-}"; shift 2 ;;
        --dosyalar) FILES_FILE="${2:-}"; shift 2 ;;
        --hedef-db) TARGET_DB="${2:-}"; shift 2 ;;
        --dosya-hedef) FILES_TARGET="${2:-}"; shift 2 ;;
        --canli) LIVE=1; shift ;;
        --evet) YES=1; shift ;;
        --sonu-denetlenmeden) UNCHECKED_END=1; shift ;;
        -h|--help) usage ;;
        *) echo "Bilinmeyen seçenek: $1" >&2; usage ;;
    esac
done

if [ "$(id -u)" -eq 0 ]; then
    echo "Root olarak çalıştırmayın. Önce: su -s /bin/bash - pms" >&2
    exit 1
fi
[ -f .env ] || { echo "HATA: .env yok ($ROOT)." >&2; exit 1; }
[ -n "$DB_FILE" ] || { echo "HATA: --db <yedek.sql.gz> gerekli." >&2; usage; }
[ -f "$DB_FILE" ] || { echo "HATA: veritabanı yedeği yok: $DB_FILE" >&2; exit 1; }
[ -z "$FILES_FILE" ] || [ -f "$FILES_FILE" ] || { echo "HATA: dosya yedeği yok: $FILES_FILE" >&2; exit 1; }

# .env'den tek değer (source edilmez: .env kabuk betiği değildir). Tırnaklar atılır.
env_get() {
    local line
    line=$(grep -E "^[[:space:]]*$1[[:space:]]*=" .env | tail -n 1 || true)
    line="${line#*=}"
    line="${line#"${line%%[![:space:]]*}"}"
    line="${line%"${line##*[![:space:]]}"}"
    if [[ "$line" == \"*\" ]] || [[ "$line" == \'*\' ]]; then
        line="${line:1:${#line}-2}"
    fi
    printf '%s' "$line"
}

DRIVER=$(env_get DB_CONNECTION)
case "$DRIVER" in mysql|mariadb) ;; *) echo "HATA: yalnız MySQL / MariaDB (DB_CONNECTION=$DRIVER)." >&2; exit 1 ;; esac
LIVE_DB=$(env_get DB_DATABASE)
HOST=$(env_get DB_HOST); PORT=$(env_get DB_PORT)

if [ "$LIVE" -eq 1 ]; then
    [ -z "$TARGET_DB" ] || [ "$TARGET_DB" = "$LIVE_DB" ] || { echo "HATA: --canli ile --hedef-db verilmez (canlı veritabanı: $LIVE_DB)." >&2; exit 1; }
    TARGET_DB="$LIVE_DB"
else
    [ -n "$TARGET_DB" ] || { echo "HATA: deneme için --hedef-db <ad> verin; canlıya yüklemek için --canli." >&2; exit 1; }
    [ "$TARGET_DB" != "$LIVE_DB" ] || { echo "HATA: --hedef-db canlı veritabanı ($LIVE_DB). Canlıya yükleme yalnız --canli ile." >&2; exit 1; }
fi
[[ "$TARGET_DB" =~ ^[A-Za-z0-9_]+$ ]] || { echo "HATA: geçersiz veritabanı adı: $TARGET_DB" >&2; exit 1; }

CLIENT=$(command -v mariadb || command -v mysql || true)
[ -n "$CLIENT" ] || { echo "HATA: mysql / mariadb istemcisi yok." >&2; exit 1; }

CNF=$(mktemp)
WORK=""
cleanup() { rm -f "$CNF"; }
trap cleanup EXIT
chmod 600 "$CNF"
{
    echo "[client]"
    echo "user=\"$(env_get DB_USERNAME)\""
    echo "password=\"$(env_get DB_PASSWORD)\""
    echo "host=\"${HOST:-127.0.0.1}\""
    echo "port=\"${PORT:-3306}\""
    echo "default-character-set=utf8mb4"
} > "$CNF"
sql() { "$CLIENT" --defaults-extra-file="$CNF" "$@"; }

# Denetim 11: Simphony / santral / TV dinleyicileri ve kuyruk işçisi bakım modunu dinlemez; cron (flock -n, docs/15 §15.9) da her
# dakika yeniden başlatır. Geri yüklemede önce bunlar durdurulur ve cron'un kilit dosyaları betik bitene kadar bu betikte tutulur:
# güvenlik yedeğinden sonra hiçbir Simphony çeki ya da yazma kaybolmaz. Kilitler betik çıkınca (hata dahil) kendiliğinden bırakılır.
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
        exit 1
    fi
    sleep 1
    for p in $SERVICES; do
        if pgrep -u "$(id -u)" -f "$p" > /dev/null; then
            echo "HATA: $p hâlâ çalışıyor (Supervisor / systemd yeniden başlatmış olabilir; docs/15 §15.5)." >&2
            echo "      Önce durdurun: sudo supervisorctl stop rs-pms-simphony rs-pms-queue — sonra betiği yeniden çalıştırın. Veritabanına dokunulmadı." >&2
            exit 1
        fi
    done
    echo "Servisler durdu; cron kilitleri geri yükleme bitene kadar tutuluyor ($LOCK_DIR/.{simphony,pbx,tv,queue}.lock)."
}

echo "== Yedek dosyaları"
gzip -t "$DB_FILE" || { echo "HATA: veritabanı yedeği bozuk (gzip -t)." >&2; exit 1; }
# Denetim 1: yarıda kesilmiş döküm de geçerli gzip'tir; mysqldump'ın son satırı yoksa hiçbir tablo silinmeden durulur
DUMP_HEAD=$( { gunzip -c "$DB_FILE" 2>/dev/null || true; } | head -c 1024 || true)
DUMP_LAST=$(gunzip -c "$DB_FILE" | tail -c 4096 | grep -v '^[[:space:]]*$' | tail -n 1 || true)
if gunzip -c "$DB_FILE" | tail -c 4096 | grep -q '^-- Dump completed'; then
    :
elif printf '%s\n' "$DUMP_HEAD" | grep -qE '^-- (MySQL|MariaDB) dump'; then
    # yorumlu döküm ama son satırı yok: yarıda kesilmiş
    echo "HATA: veritabanı yedeği tamamlanmamış (sonunda \"-- Dump completed\" satırı yok); bu dosyayla yükleme yapılmaz." >&2
    exit 1
elif printf '%s\n' "$DUMP_LAST" | grep -qE '^/\*![0-9]+ SET .*\*/;$'; then
    echo "Not: yorumsuz döküm (skip-comments); son satır oturum ayarını geri alıyor, döküm tam sayıldı."
elif [ "$UNCHECKED_END" -eq 1 ]; then
    echo "UYARI: dökümün tam olduğu denetlenemedi (yorumsuz / --compact); --sonu-denetlenmeden ile yükleniyor." >&2
else
    echo "HATA: dökümün tam olduğu denetlenemiyor (yorumsuz / --compact döküm, son satır bilinmiyor). Dosyadan eminseniz --sonu-denetlenmeden ekleyin." >&2
    exit 1
fi
echo "Veritabanı: $DB_FILE ($(du -h "$DB_FILE" | cut -f1))"
if [ -n "$FILES_FILE" ]; then
    tar -tzf "$FILES_FILE" > /dev/null || { echo "HATA: dosya yedeği bozuk (tar -t)." >&2; exit 1; }
    echo "Dosyalar:   $FILES_FILE ($(du -h "$FILES_FILE" | cut -f1))"
fi
echo "Hedef veritabanı: $TARGET_DB$([ "$LIVE" -eq 1 ] && echo ' (CANLI)')"

if [ "$LIVE" -eq 1 ] && [ "$YES" -ne 1 ]; then
    echo ""
    echo "DİKKAT: canlı veritabanı ($TARGET_DB)$([ -n "$FILES_FILE" ] && echo ' ve storage/app/private') yedekteki hâline döner."
    echo "Yedekten sonra girilen her şey kaybolur (binlog ile ileri sarma: docs/15 §15.6)."
    read -r -p "Devam etmek için GERI YUKLE yazın: " answer
    [ "$answer" = "GERI YUKLE" ] || { echo "Vazgeçildi."; exit 1; }
fi

if [ "$LIVE" -eq 1 ]; then
    echo "== Bakım modu"
    php artisan down --retry=60 || true
    trap 'cleanup; echo "HATA: geri yükleme yarıda kaldı; site BAKIM MODUNDA bırakıldı. Çıktıyı kontrol edin; az önce alınan yedekle tekrar deneyebilirsiniz." >&2' EXIT
    echo "== Arka plan servisleri durduruluyor"
    hold_services
    echo "== Şimdiki durumun yedeği (geri dönüş için; servisler durmuşken)"
    php artisan pms:backup --files
fi

echo "== Veritabanı"
sql -e "CREATE DATABASE IF NOT EXISTS \`$TARGET_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" 2>/dev/null \
    || sql -e "USE \`$TARGET_DB\`" \
    || { echo "HATA: $TARGET_DB yok ve oluşturulamadı. root ile oluşturup bu kullanıcıya yetki verin (docs/15 §15.11)." >&2; exit 1; }
TABLES=$(sql -N -B -e "SELECT GROUP_CONCAT(CONCAT('\`', table_name, '\`')) FROM information_schema.tables WHERE table_schema = '$TARGET_DB' AND table_type = 'BASE TABLE'")
VIEWS=$(sql -N -B -e "SELECT GROUP_CONCAT(CONCAT('\`', table_name, '\`')) FROM information_schema.tables WHERE table_schema = '$TARGET_DB' AND table_type = 'VIEW'")
if [ -n "$VIEWS" ] && [ "$VIEWS" != "NULL" ]; then
    sql "$TARGET_DB" -e "DROP VIEW IF EXISTS $VIEWS"
fi
if [ -n "$TABLES" ] && [ "$TABLES" != "NULL" ]; then
    echo "Hedefteki tablolar siliniyor…"
    sql "$TARGET_DB" -e "SET FOREIGN_KEY_CHECKS = 0; DROP TABLE IF EXISTS $TABLES; SET FOREIGN_KEY_CHECKS = 1"
fi
start=$(date +%s)
gunzip -c "$DB_FILE" | sql "$TARGET_DB"
echo "Yüklendi ($(( $(date +%s) - start )) sn)."

FILES_ROOT=""
if [ -n "$FILES_FILE" ]; then
    echo "== Dosyalar"
    if [ "$LIVE" -eq 1 ]; then
        stamp=$(date +%Y-%m-%d_%H%M%S)
        WORK=$(mktemp -d "$ROOT/storage/app/.geri-yukle-XXXXXX")
        tar -xzf "$FILES_FILE" -C "$WORK"
        [ -d "$WORK/private" ] || { echo "HATA: dosya yedeğinde private/ klasörü yok." >&2; exit 1; }
        if [ -d storage/app/private ]; then
            mv storage/app/private "storage/app/private.onceki-$stamp"
            echo "Eski klasör: storage/app/private.onceki-$stamp (kontrol ettikten sonra silin)"
        fi
        mv "$WORK/private" storage/app/private
        rmdir "$WORK"
        mkdir -p storage/app/private/tmp
        FILES_ROOT="$ROOT/storage/app/private"
    else
        target="${FILES_TARGET:-$(mktemp -d "${TMPDIR:-/tmp}/rs-pms-geri-yukleme-XXXXXX")}"
        case "$(cd "$target" 2>/dev/null && pwd || echo "$target")" in
            "$ROOT"/storage/app|"$ROOT"/storage/app/private*) echo "HATA: deneme dosyaları canlı storage klasörüne açılmaz." >&2; exit 1 ;;
        esac
        mkdir -p "$target"
        tar -xzf "$FILES_FILE" -C "$target"
        FILES_ROOT="$target/private"
        echo "Açıldı: $FILES_ROOT"
    fi
fi

if [ "$LIVE" -eq 1 ]; then
    echo "== Veritabanı göçleri ve önbellek"
    php artisan migrate --force
    php artisan optimize:clear
    php artisan optimize
fi

echo "== Doğrulama"
q() { sql -N -B "$TARGET_DB" -e "$1" 2>/dev/null || echo "?"; }
printf '%-34s %s\n' "Rezervasyon" "$(q 'SELECT COUNT(*) FROM pms_reservations')"
printf '%-34s %s\n' "Folyo kaydı" "$(q 'SELECT COUNT(*) FROM pms_postings')"
printf '%-34s %s\n' "Ek (silinmemiş)" "$(q 'SELECT COUNT(*) FROM pms_attachments WHERE deleted_at IS NULL')"
printf '%-34s %s\n' "İş günü (tesis)" "$(q "SELECT GROUP_CONCAT(CONCAT(code, ' ', current_business_date) SEPARATOR ', ') FROM pms_properties")"
printf '%-34s %s\n' "Son gece kapanışı" "$(q "SELECT CONCAT(business_date, ' ', status, ' ', COALESCE(finished_at, started_at)) FROM pms_night_audit_runs ORDER BY id DESC LIMIT 1")"
printf '%-34s %s\n' "Son folyo kaydı" "$(q 'SELECT MAX(created_at) FROM pms_postings')"
missing=0
if [ -n "$FILES_ROOT" ]; then
    total=0
    while IFS= read -r path; do
        [ -n "$path" ] || continue
        total=$((total + 1))
        if [ ! -f "$FILES_ROOT/$path" ]; then
            missing=$((missing + 1))
            [ "$missing" -le 10 ] && echo "  eksik: $path"
        fi
    done < <(sql -N -B "$TARGET_DB" -e "SELECT file_path FROM pms_attachments WHERE deleted_at IS NULL")
    printf '%-34s %s\n' "Ek dosyası (bulunan / kayıt)" "$((total - missing)) / $total"
fi

if [ "$LIVE" -eq 1 ]; then
    trap cleanup EXIT
    php artisan up
    echo "Site açıldı. Arka plan servisleri cron ile bir dakika içinde başlar (Supervisor kullanılıyorsa: sudo supervisorctl start rs-pms-simphony rs-pms-queue). Sonra: php artisan pms:health."
else
    echo "Deneme bitti. Kontrol: yukarıdaki sayılar yedeğin alındığı günle tutuyor mu (docs/15 §15.11). Sonra:"
    echo "  mysql -u root -e 'DROP DATABASE $TARGET_DB'$([ -n "$FILES_ROOT" ] && echo "; rm -rf $(dirname "$FILES_ROOT")")"
fi
[ "$missing" -eq 0 ] || { echo "UYARI: $missing ek dosyası yedekte yok." >&2; exit 3; }
