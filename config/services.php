<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Fidelio aktarımının ayrı süreçleri (docs/06 §6.6): boşsa PHP yolu PhpExecutableFinder ile bulunur (PHP-FPM'in değil, CLI'nin yolu)
    'fidelio_sync' => [
        'php_binary' => env('PMS_PHP_BINARY'),
        // JDBC köprüsü (scripts/fidelio-surucu.sh kurar): Java yolu (boşsa PATH), sürücü klasörü (boşsa storage/app/fidelio; depoya girmez)
        'java_binary' => env('PMS_JAVA_BINARY'),
        'driver_dir' => env('PMS_FIDELIO_DRIVER_DIR'),
        // Sorgu zaman aşımı (köprü uygular, sn), bağlantı zaman aşımı (sn), satır okuma paketi (fetch size)
        'query_timeout' => (int) env('PMS_FIDELIO_QUERY_TIMEOUT', 300),
        'login_timeout' => (int) env('PMS_FIDELIO_LOGIN_TIMEOUT', 20),
        'fetch_size' => (int) env('PMS_FIDELIO_FETCH_SIZE', 500),
    ],

    // Simphony aktarıcısının dosyaları (docs/04 §4.8); scripts/simphony-aktarici.php'nin varsayılanıyla aynı
    'simphony_relay' => ['dir' => storage_path('app/simphony-relay')],

];
