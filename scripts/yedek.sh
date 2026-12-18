#!/usr/bin/env bash
# Tam yedek (docs/15 §15.6): veritabanı + storage/app/private (ekler, kimlik taramaları, aktarım dosyaları).
# pms kullanıcısıyla, proje klasöründen çalıştırılır:
#   cd /home/pms/rs-pms && bash scripts/yedek.sh
# Kimlik bilgisi bu dosyada yoktur: veritabanı bağlantısı ve BACKUP_PATH / BACKUP_COPY_PATH / BACKUP_KEEP_DAYS .env'den okunur
# (php artisan pms:backup --files). Çıktı: BACKUP_PATH/rs-pms_mysql_{zaman}.sql.gz ve rs-pms_files_{zaman}.tar.gz.
# Gece 04:15'te zamanlayıcı aynısını kendisi yapar; bu betik elle (ör. büyük bir değişiklikten önce) almak içindir.
set -euo pipefail
cd "$(dirname "$0")/.."

if [ "$(id -u)" -eq 0 ]; then
    echo "Root olarak çalıştırmayın (dosyalar www-data / pms sahipliğinde kalmalı). Önce: su -s /bin/bash - pms" >&2
    exit 1
fi
if [ ! -f .env ]; then
    echo "HATA: .env yok ($(pwd)). Proje klasöründen çalıştırın." >&2
    exit 1
fi

php artisan pms:backup --files "$@"
