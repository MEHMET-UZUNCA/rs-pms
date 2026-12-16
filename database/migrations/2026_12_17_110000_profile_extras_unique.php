<?php

use App\Domain\Profiles\Services\ProfileExtrasService;
use App\Support\Audit\Audit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HATA-60 / HATA-63 / SORU-12:
 *  - profil tercihleri: profil başına özel istek kodu bir kez (birleştirmede yineleniyordu);
 *  - üyelik kartı numarası normalleştirilir (boşluksuz, büyük harf) ve üyelik tipinde tekildir (iki profilde aynı kart olamaz);
 *  - anlaşmalı fiyatlara gösterim sırası (öneri sırası).
 * Yinelenen satırlardan en eskisi (birleştirilmemiş profildeki) kalır; silinenler denetim kaydına yazılır.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dupPrefs = DB::table('pms_profile_preferences')->select('profile_id', 'special_request_id')->groupBy('profile_id', 'special_request_id')
            ->havingRaw('COUNT(*) > 1')->get();
        foreach ($dupPrefs as $d) {
            $rows = DB::table('pms_profile_preferences')->where('profile_id', $d->profile_id)->where('special_request_id', $d->special_request_id)->orderBy('id')->get();
            $keep = $rows->first(fn ($r) => trim((string) $r->note) !== '') ?? $rows->first();
            DB::table('pms_profile_preferences')->whereIn('id', $rows->pluck('id')->reject(fn ($id) => $id === $keep->id))->delete();
        }
        Schema::table('pms_profile_preferences', function (Blueprint $table) {
            $table->unique(['profile_id', 'special_request_id'], 'pms_profile_pref_unique');
        });

        foreach (DB::table('pms_profile_memberships')->orderBy('id')->get(['id', 'number']) as $m) {
            $normalized = ProfileExtrasService::normalizeMembership((string) $m->number);
            if ($normalized !== $m->number) {
                DB::table('pms_profile_memberships')->where('id', $m->id)->update(['number' => $normalized]);
            }
        }
        $dupCards = DB::table('pms_profile_memberships')->select('membership_type_id', 'number')->groupBy('membership_type_id', 'number')->havingRaw('COUNT(*) > 1')->get();
        foreach ($dupCards as $d) {
            $rows = DB::table('pms_profile_memberships as m')->join('pms_profiles as p', 'p.id', '=', 'm.profile_id')
                ->where('m.membership_type_id', $d->membership_type_id)->where('m.number', $d->number)
                ->orderByRaw('CASE WHEN p.merged_into_id IS NULL THEN 0 ELSE 1 END')->orderBy('m.id')->get(['m.*', 'p.property_id']);
            foreach ($rows->slice(1) as $row) {
                DB::table('pms_profile_memberships')->where('id', $row->id)->delete();
                Audit::record('profile', (int) $row->profile_id, 'membership_removed', (array) $row, null, 'HATA-63: yinelenen üyelik kartı (profil '.$rows->first()->profile_id.' üzerinde kaldı)', (int) $row->property_id);
            }
        }
        Schema::table('pms_profile_memberships', function (Blueprint $table) {
            $table->unique(['membership_type_id', 'number'], 'pms_profile_membership_unique');
        });

        Schema::table('pms_profile_negotiated_rates', function (Blueprint $table) {
            $table->unsignedSmallInteger('sort')->default(0)->after('valid_to');
        });
    }

    public function down(): void
    {
        Schema::table('pms_profile_negotiated_rates', function (Blueprint $table) {
            $table->dropColumn('sort');
        });
        // MariaDB, yabancı anahtarın kendi dizinini tekil dizin kapsadığında kaldırır: önce düz dizin geri eklenir
        foreach ([['pms_profile_memberships', 'membership_type_id', 'pms_profile_membership_unique'], ['pms_profile_preferences', 'profile_id', 'pms_profile_pref_unique']] as [$t, $col, $unique]) {
            $plain = collect(Schema::getIndexes($t))->contains(fn ($i) => $i['name'] !== $unique && ($i['columns'][0] ?? null) === $col);
            Schema::table($t, function (Blueprint $table) use ($col, $unique, $plain) {
                if (! $plain) {
                    $table->index($col);
                }
            });
            Schema::table($t, fn (Blueprint $table) => $table->dropUnique($unique));
        }
    }
};
