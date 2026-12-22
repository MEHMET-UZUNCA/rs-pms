<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileAnonymizer;
use App\Domain\Profiles\Services\ProfileMergeService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** KVKK: anonimleştirme, profile birleştirilmiş bütün profillerin (zincir; RS PMS'te ya da Fidelio'da) eski PMS ham verisini de siler. */
class AnonymizeMergedChainTest extends DomainTestCase
{
    /** 3001 → 3002 → 3003 RS PMS'te, 3004 → 3003 Fidelio'da birleşik; 3005 başka misafir. */
    private const CHAIN = ['3001', '3002', '3003', '3004'];

    private string $bd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->roomType('DBL', 2);
        $this->rateCode();
        $this->bd = substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);
    }

    /** @return list<array<string, mixed>> */
    private function profileRow(string $id): array
    {
        return [['PROFILE_ID' => $id, 'NAME1' => 'SOYAD'.$id, 'NAME2' => 'AD'.$id, 'PROFILE_INTERNALCATEGORY' => '4', 'ACTIVE_STATUS' => '1', 'CREATIONDATE' => '2024-01-15 10:00:00',
            'MERGEDTO_PROFILE_ID' => $id === '3004' ? '3003' : null, 'YENIKOLON' => 'PROFILNOTU'.$id]];
    }

    /** Geçmiş (çıkmış) rezervasyon: RS PMS'e alınmaz, yalnız ham kaydı yazılır. @return list<array<string, mixed>> */
    private function stayRow(string $profile): array
    {
        $day = fn (int $n) => date('Y-m-d', strtotime($this->bd." {$n} day"));

        return [['RESERVATION_ID' => '8'.$profile, 'DETAIL_ID' => '8'.$profile.'1', 'DETAIL_DATE' => $day(-30), 'ARRIVALDATE' => $day(-30), 'DEPARTUREDATE' => $day(-29),
            'ROOMTYPE' => 'DBL', 'NOOFROOMS' => 1, 'NOOFADULTS' => 1, 'RATECODE' => 'BAR', 'CURRENCY' => 'TRY', 'RATECODEAMOUNT' => '100', 'PROFILE_ID' => $profile,
            'GUESTNAME' => 'SOYAD'.$profile.' AD'.$profile, 'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => 6]];
    }

    private function import(string $entity, array $rows): array
    {
        return app(FidelioImporter::class)->importFrom($entity, $this->property, $rows, 'test');
    }

    private function profile(string $legacy): Profile
    {
        return Profile::query()->where('legacy_id', $legacy)->firstOrFail();
    }

    /** @return list<string> ham kayıt, veri farkı ve örneklerde değeri kalan Fidelio profilleri (tablo:profil) */
    private function left(): array
    {
        $out = [];
        foreach (['pms_legacy_raw_records' => 'data', 'pms_legacy_extras' => 'data', 'pms_legacy_field_gaps' => 'examples'] as $table => $column) {
            $text = DB::table($table)->pluck($column)->implode(' ');
            foreach ([...self::CHAIN, '3005'] as $id) {
                if (preg_match('/(SOYAD|PROFILNOTU)'.$id.'/', $text)) {
                    $out[] = $table.':'.$id;
                }
            }
        }

        return $out;
    }

    public function test_raw_data_of_the_whole_merge_chain_is_erased_and_does_not_come_back(): void
    {
        foreach (['3005', '3003', '3001', '3002', '3004'] as $id) {
            $this->import('profiles', $this->profileRow($id));
            $this->import('reservations', $this->stayRow($id));
        }
        $merge = app(ProfileMergeService::class);
        $merge->merge($this->profile('3002'), $this->profile('3001'), null);
        $merge->merge($this->profile('3003'), $this->profile('3002'), null);
        $this->assertSame($this->profile('3003')->id, (int) $this->profile('3004')->merged_into_id, 'Fidelio birleştirmesi');
        foreach ([...self::CHAIN, '3005'] as $id) {
            $this->assertContains('pms_legacy_raw_records:'.$id, $this->left());
            $this->assertContains('pms_legacy_extras:'.$id, $this->left());
        }
        $this->assertNotEmpty(array_filter($this->left(), fn ($l) => preg_match('/field_gaps:300[124]/', $l)), 'örnekte birleştirilmiş profilin değeri var');

        app(ProfileAnonymizer::class)->anonymize($this->profile('3003'), null);
        $keep = ['pms_legacy_raw_records:3005', 'pms_legacy_extras:3005', 'pms_legacy_field_gaps:3005'];
        $this->assertSame($keep, $this->left(), 'yalnız başka misafirin verisi kalır');
        $this->assertSame(['83005'], DB::table('pms_legacy_raw_records')->where('entity', 'reservations')->pluck('legacy_id')->map(fn ($v) => (string) $v)->all());

        // Yeniden okunan birleştirilmiş profil ve rezervasyonu ham veriyi geri getirmez
        foreach (self::CHAIN as $id) {
            $this->assertSame(1, $this->import('profiles', $this->profileRow($id))['skipped_reasons']['anonymized'] ?? 0, $id);
            $this->import('reservations', $this->stayRow($id));
        }
        $this->assertSame($keep, $this->left(), 'yeniden aktarım');
    }
}
