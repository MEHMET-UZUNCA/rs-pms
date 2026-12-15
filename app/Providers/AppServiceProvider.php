<?php

namespace App\Providers;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Core\Models\Property;
use App\Domain\Pbx\PbxObserver;
use App\Domain\Pbx\PbxService;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Middleware\AuthenticateApiClient;
use App\Models\User;
use App\Support\Database\TablePrefix;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Web API: sayaç istemci anahtarına bağlı (otelin web sunucusu tek IP); okuma ve yazma ayrı (HATA-44)
        // (throttle, ara katman önceliği yüzünden AuthenticateApiClient'tan önce çalışır: istemci anahtardan okunur)
        $apiKey = fn (Request $r, string $kind) => $kind.':'.(($c = AuthenticateApiClient::client($r)) ? 'client:'.$c->id : 'ip:'.$r->ip());
        RateLimiter::for('api-read', fn (Request $r) => Limit::perMinute((int) (AuthenticateApiClient::client($r)?->read_per_minute ?: 120))->by($apiKey($r, 'read')));
        RateLimiter::for('api-write', fn (Request $r) => Limit::perMinute((int) (AuthenticateApiClient::client($r)?->write_per_minute ?: 30))->by($apiKey($r, 'write')));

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
        Gate::define('permission', function (User $user, string $code): bool {
            $propertyId = app()->bound(Property::class) ? app(Property::class)->id : null;

            return DB::table('pms_user_properties as up')
                ->join('pms_role_permissions as rp', 'rp.role_id', '=', 'up.role_id')
                ->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('up.user_id', $user->id)->when($propertyId, fn ($q) => $q->where('up.property_id', $propertyId))
                ->where('p.code', $code)->exists();
        });
    }
}
