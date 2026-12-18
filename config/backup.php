<?php

/*
 * pms:backup (docs/15 §15.6). Canlıda `php artisan optimize` yapılandırmayı önbelleğe aldığı için komut .env'i env() ile okuyamaz;
 * değerler buradan gelir.
 */
return [
    'path' => env('BACKUP_PATH') ?: storage_path('app/backups'),
    'copy_path' => env('BACKUP_COPY_PATH'),
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 30),
];
