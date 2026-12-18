<?php

/*
 * Yedekleme (pms:backup, pms:health; docs/15 §15.6). Değerler .env'den yalnız burada okunur (env() config dışında kullanılmaz).
 *  - path: yedek klasörü (boşsa storage/app/backups)
 *  - copy_path: ikinci kopya (ikinci disk / ağ paylaşımı); boşsa kopya alınmaz
 *  - keep_days: bu günden eski yedekler silinir
 */
return [
    'path' => env('BACKUP_PATH') ?: null,
    'copy_path' => env('BACKUP_COPY_PATH') ?: null,
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 30),
];
