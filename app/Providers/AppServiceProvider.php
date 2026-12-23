<?php

namespace App\Providers;

use Illuminate\Database\Events\TransactionBeginning;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\ApiClientService;
use App\Domain\Pbx\PbxObserver;
use App\Domain\Pbx\PbxService;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Middleware\AuthenticateApiClient;
use App\Models\User;
use App\Support\BackgroundServices;
use App\Support\Database\TablePrefix;
use App\Support\DbTimezone;
use App\Support\Heartbeat;
use App\Support\PermissionSet;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Kuyruk işçisi hangi bağlantıyı dinliyor (Arka plan servisleri, pms:health): QUEUE_CONNECTION ile crontab satırı uyuşmazsa işler
        // hiç alınmaz, kuyruk sinyali de gelmez. İşçi her döngüde (en çok dakikada bir yazar) kendi bağlantısını kaydeder.
        // Looping "until" ile sorulur: dinleyici false dönerse işçi durur; bu yüzden hiçbir şey döndürmez.
        Event::listen(Looping::class, function (Looping $e): void {
            Heartbeat::beat(BackgroundServices::WORKER.$e->connectionName, 60);
        });
        // HATA-142: veritabanı oturumu otel yerel saatinde (TIMESTAMP çevirisi ve CURRENT_TIMESTAMP varsayılanları uygulamayla aynı)
        // SQLite transaction_mode PHP 8.4'ten önce Laravel'de etkisizdir: IMMEDIATE istenmişse (yalnız e2e) işlem boş bir yazmayla başlar
        if (PHP_VERSION_ID < 80400 && config('database.connections.sqlite.transaction_mode') === 'IMMEDIATE') {
            Event::listen(TransactionBeginning::class, function (TransactionBeginning $e) {
                if ($e->connection->getDriverName() === 'sqlite' && $e->connection->transactionLevel() === 1) {
                    $e->connection->getPdo()->exec('PRAGMA user_version = 0');
                }
            });
        }
        Event::listen(ConnectionEstablished::class, fn (ConnectionEstablished $e) => DbTimezone::apply($e->connection));
        // Düşük (a): "before:today" gibi kurallarda tarih sözcüğü kullanıcı dilinde ("bugün"); diğer değerler çerçevenin kuralıyla
        foreach (['before', 'before_or_equal', 'after', 'after_or_equal', 'date_equals'] as $rule) {
            Validator::replacer($rule, function (string $message, string $attribute, string $rule, array $parameters, $validator) {
                $value = (string) ($parameters[0] ?? '');
                $word = 'validation.date_words.'.strtolower($value);
                $date = (string) (trans()->has($word) ? __($word)
                    : (strtotime($value) ? $validator->getDisplayableValue($attribute, $value) : $validator->getDisplayableAttribute($value)));
                // Wording: TR iletisi ":date tarihi / tarihinden" der; alan adı zaten "… tarihi" ise ("Başlangıç tarihi") ikinci "tarihi" yazılmaz
                if (str_contains($message, ':date tarih') && preg_match('/^(.+\S)\s+tarihi$/iu', $date, $m)) {
                    $date = $m[1];
                }

                return str_replace(':date', $date, $message);
            });
        }
        // Düşük j: "date_format:H:i" iletisinde biçim kullanıcının okuyacağı gibi ("SS:DD (örn. 07:30)"); tanımsız biçim olduğu gibi kalır
        Validator::replacer('date_format', function (string $message, string $attribute, string $rule, array $parameters) {
            $formats = trans('validation.date_formats');
            $format = (string) ($parameters[0] ?? '');

            return str_replace(':format', is_array($formats) && isset($formats[$format]) ? $formats[$format] : $format, $message);
        });
        // Web API: sayaç istemci anahtarına bağlı (otelin web sunucusu tek IP); okuma ve yazma ayrı (HATA-44)
        // (throttle, ara katman önceliği yüzünden AuthenticateApiClient'tan önce çalışır: istemci anahtardan okunur)
        $apiKey = fn (Request $r, string $kind) => $kind.':'.(($c = AuthenticateApiClient::client($r)) ? 'client:'.$c->id : 'ip:'.$r->ip());
        RateLimiter::for('api-read', fn (Request $r) => Limit::perMinute((int) (AuthenticateApiClient::client($r)?->read_per_minute ?: ApiClientService::READ_PER_MINUTE))->by($apiKey($r, 'read')));
        RateLimiter::for('api-write', fn (Request $r) => Limit::perMinute((int) (AuthenticateApiClient::client($r)?->write_per_minute ?: ApiClientService::WRITE_PER_MINUTE))->by($apiKey($r, 'write')));

        // Santral (PBX): check-in / check-out / oda değişimi / yetki ve ad değişikliği kuyruğa
        Reservation::updated(fn (Reservation $r) => app(PbxObserver::class)->reservationUpdated($r));
        Profile::updated(fn (Profile $p) => app(PbxObserver::class)->profileUpdated($p));
        // Rezervasyonsuz hesap (Fidelio sanal oda 9000–9062, 9400 …) santrale açılır / kapanır
        Folio::created(fn ($f) => ! $f->reservation_id && ($f->status ?? 'open') === 'open' && app(PbxService::class)->hasActive((int) $f->property_id, 'pbx')
            ? app(PbxService::class)->accountOpened($f) : null);
        Folio::updated(fn ($f) => ! $f->reservation_id && $f->wasChanged('status') && app(PbxService::class)->hasActive((int) $f->property_id, 'pbx')
            ? ($f->status === 'open' ? app(PbxService::class)->accountOpened($f) : app(PbxService::class)->accountClosed($f)) : null);

        // Eski kurulumda "migrations" tablosu migrate başlamadan pms_migrations yapılır
        Event::listen(CommandStarting::class, function ($event): void {
            if (str_starts_with((string) $event->command, 'migrate') || $event->command === 'db:seed') {
                TablePrefix::ensureMigrationsTable();
            }
        });
        // Yetki: kullanıcının o anki tesisteki rolünde izin var mı (pms_user_properties → pms_role_permissions).
        // Kullanım: middleware('permission:setup.outlets'), @can('permission', 'setup.outlets')
        // HATA-49: izin kümesi istek başına bir kez okunur (istek özniteliğinde); her @can ayrı sorgu değil. Yetki değişikliği bir
        // sonraki istekte geçerli olur (HATA-40); aynı istekte rol / izin yazan servis PermissionSet::forget() çağırır.
        Gate::define('permission', fn (User $user, string $code): bool => PermissionSet::for($user)->has($code));
    }
}
