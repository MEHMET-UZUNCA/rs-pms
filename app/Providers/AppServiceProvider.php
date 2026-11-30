<?php

namespace App\Providers;

use App\Domain\Core\Models\Property;
use App\Domain\Pbx\PbxObserver;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\Database\TablePrefix;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Santral (PBX): check-in / check-out / oda değişimi / yetki ve ad değişikliği kuyruğa
        Reservation::updated(fn (Reservation $r) => app(PbxObserver::class)->reservationUpdated($r));
        Profile::updated(fn (Profile $p) => app(PbxObserver::class)->profileUpdated($p));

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
