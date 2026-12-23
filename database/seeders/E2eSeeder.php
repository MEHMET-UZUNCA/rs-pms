<?php

namespace Database\Seeders;

use App\Domain\Core\Models\Property;
use App\Domain\Inventory\Models\Room;
use App\Domain\Logo\LogoMappings;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Tarayıcı duman testi (tests/e2e, `npm run e2e`) için atılabilir veri: Rocks Hotel tanımları + örnek rezervasyonlar (DemoDataSeeder),
 * iş günü dün (gece kapanışı hemen yapılabilsin), BAR fiyatı, açık Turndown, günübirlik misafir, paket harcama hakkı (kalan misafire
 * alacak) olan çıkış misafiri, Fidelio'dan gelmiş rezervasyon (Fidelio kaydı: promosyon, sanal numara, kimliksiz satır), bütün Logo
 * eşlemeleri ve test kullanıcısı.
 * Kullanıcı şifresi E2E_PASSWORD'den gelir, yoksa rastgele üretilir; gerçek kimlik bilgisi yoktur. Canlıda (APP_ENV=production) çalışmaz.
 */
class E2eSeeder extends Seeder
{
    public const USER = 'E2E';

    public function run(ReservationService $reservations): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('E2E verisi canlı sistemde yüklenmez.');
        }
        $this->call(RocksHotelReferenceSeeder::class);
        $p = (int) DB::table('pms_properties')->where('code', 'RCK')->value('id');
        $bd = CarbonImmutable::now('Europe/Nicosia')->subDay()->startOfDay();
        DB::table('pms_properties')->where('id', $p)->update(['current_business_date' => $bd->toDateString()]);
        $this->call(DemoDataSeeder::class);

        $id = fn (string $table, string $code) => (int) DB::table($table)->where('property_id', $p)->where('code', $code)->value('id');

        // Fiyat sorgusu (Quick Reservation) bütün oda tiplerinde fiyat göstersin
        $bar = $id('pms_rate_codes', 'BAR');
        foreach (DB::table('pms_room_types')->where('property_id', $p)->pluck('id') as $type) {
            DB::table('pms_rate_amounts')->insert(['rate_code_id' => $bar, 'room_type_id' => $type, 'date_from' => $bd->subDays(30)->toDateString(),
                'date_to' => $bd->addYear()->toDateString(), 'price_1' => 4000, 'price_2' => 4000, 'price_3' => 4500, 'price_4' => 5000]);
        }

        // Kullanıcı: admin rolü, ilk girişte şifre değiştirmez
        $password = (string) (getenv('E2E_PASSWORD') ?: Str::password(20));
        $user = User::create(['username' => self::USER, 'name' => 'E2E Test', 'email' => 'e2e@rocks.test', 'password' => $password, 'is_active' => true, 'locale' => 'en']);   // akışlar İngilizce metinleri denetler
        $user->forceFill(['must_change_password' => false])->save();
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $p, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);

        // Turndown açık; içerideki bir misafir istiyor
        GlobalSettings::save($p, 'housekeeping', ['turndown_enabled' => true], $user->id);
        $inHouse = fn (string $room) => DB::table('pms_reservations as r')->join('pms_rooms as m', 'm.id', '=', 'r.room_id')
            ->where('r.property_id', $p)->where('m.number', $room)->where('r.status', 'in_house')->value('r.id');
        DB::table('pms_reservations')->where('id', $inHouse('1102'))->update(['wants_turndown' => true]);

        // Günübirlik misafir: bugün gelir, bugün çıkar (çıkışta oda ücreti yazılır)
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $p, 'type' => 'individual', 'display_name' => 'Gunubirlik, E2E',
            'last_name' => 'Gunubirlik', 'first_name' => 'E2E', 'nationality_code' => 'TR', 'created_at' => now(), 'updated_at' => now()]);
        $dayUse = $reservations->create([
            'property_id' => $p, 'profile_id' => $profile, 'room_type_id' => (int) Room::query()->where('number', '1111')->value('room_type_id'),
            'rate_code_id' => $bar, 'arrival_date' => $bd->toDateString(), 'departure_date' => $bd->toDateString(), 'adults' => 1, 'is_day_use' => true,
            'reservation_type_id' => $id('pms_reservation_types', 'GTD'), 'market_segment_id' => $id('pms_market_segments', 'IND'),
            'source_code_id' => $id('pms_source_codes', 'DIR'),
        ]);
        $reservations->assignRoom($dayUse, Room::query()->where('number', '1111')->firstOrFail());
        $reservations->checkIn($dayUse->fresh());

        // Paket harcama hakkı: bugün çıkacak 1103 misafirine 300 TL hak; kullanılmayanı çıkışta misafire alacak yazılır
        $outlet = (int) DB::table('pms_outlets')->where('property_id', $p)->where('simphony_rvc_number', 15)->value('id');
        $package = DB::table('pms_packages')->insertGetId(['property_id' => $p, 'code' => 'ALW', 'name' => 'Harcama hakkı', 'type' => 'board',
            'posting_rhythm' => 'every_night', 'is_included_in_rate' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_package_elements')->insert(['package_id' => $package, 'transaction_code_id' => $id('pms_transaction_codes', '820'), 'calc' => 'per_room',
            'amount_adult' => 300, 'amount_child' => 0, 'is_allowance' => true, 'outlet_id' => $outlet ?: null, 'allowance_unused' => 'credit']);
        $night = ReservationNight::query()->where('reservation_id', $inHouse('1103'))->where('stay_date', $bd->subDay()->toDateString())->firstOrFail();
        $night->update(['package_id' => $package, 'status' => 'expected', 'posted_posting_id' => null]);
        DB::table('pms_properties')->where('id', $p)->update(['current_business_date' => $bd->subDay()->toDateString()]);
        app(NightAuditService::class)->postNight(Property::query()->findOrFail($p), $night->fresh(), $user->id);
        DB::table('pms_properties')->where('id', $p)->update(['current_business_date' => $bd->toDateString()]);

        // Fidelio'dan gelmiş rezervasyon: "Fidelio kaydı" ekranı (gece promosyonları, sanal numara) ve Veri farkı'ndaki kimliksiz satır (uydurma veri)
        $guest = DB::table('pms_profiles')->insertGetId(['property_id' => $p, 'type' => 'individual', 'display_name' => 'Fideliokaydi, E2E',
            'last_name' => 'Fideliokaydi', 'first_name' => 'E2E', 'nationality_code' => 'TR', 'legacy_system' => 'fidelio', 'legacy_id' => '99001', 'created_at' => now(), 'updated_at' => now()]);
        $legacy = $reservations->create([
            'property_id' => $p, 'profile_id' => $guest, 'room_type_id' => (int) Room::query()->where('number', '1111')->value('room_type_id'),
            'rate_code_id' => $bar, 'arrival_date' => $bd->addDays(10)->toDateString(), 'departure_date' => $bd->addDays(12)->toDateString(), 'adults' => 2,
            'reservation_type_id' => $id('pms_reservation_types', 'GTD'), 'market_segment_id' => $id('pms_market_segments', 'IND'),
            'source_code_id' => $id('pms_source_codes', 'DIR'),
        ]);
        DB::table('pms_reservations')->where('id', $legacy->id)->update(['legacy_system' => 'fidelio', 'legacy_id' => '99100']);
        $details = [];
        foreach (DB::table('pms_reservation_nights')->where('reservation_id', $legacy->id)->orderBy('stay_date')->get(['id', 'stay_date']) as $i => $n) {
            DB::table('pms_reservation_nights')->where('id', $n->id)->update(['legacy_id' => (string) (991000 + $i)]);
            $details[] = ['RESERVATION_ID' => '99100', 'DETAIL_ID' => (string) (991000 + $i), 'DETAIL_DATE' => $n->stay_date, 'PROFILE_ID' => '99001', 'GUESTNAME' => 'Fideliokaydi, E2E'];
            LegacyRawRecords::store($p, 'promotions', 'PRO_ISV_PROMOTIONS', (string) (991000 + $i), [['RESDETAIL_ID' => (string) (991000 + $i), 'RESDETAIL_DATE' => $n->stay_date,
                'PROM_SHORTDESC' => 'EARLY', 'RULE_SHORTDESC' => 'R1', 'RULE_TYPE' => '2', 'LOCAL_AMOUNT' => '400']]);
        }
        LegacyRawRecords::store($p, 'reservations', 'PRO_ISV_RESERVATIONINFO', '99100', $details);
        LegacyRawRecords::store($p, 'virtual_numbers', 'PRO_ISV_VIRTUALNUMBERS', '99100', [['RESERVATION_ID' => '99100', 'VIRTUALNUMBER' => '7001', 'ISINUSE' => '1']]);
        LegacyRawRecords::store($p, 'promotions', 'PRO_ISV_PROMOTIONS', 'bos:00e2e00e2e00e2e0', [['RESDETAIL_ID' => '', 'PROM_SHORTDESC' => 'EARLY', 'LOCAL_AMOUNT' => '50']]);

        // A/R: şirket hesabı (hesap ve ekstre ekranları)
        $company = DB::table('pms_profiles')->insertGetId(['property_id' => $p, 'type' => 'company', 'display_name' => 'E2E Seyahat Ltd',
            'company_name' => 'E2E Seyahat Ltd', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_ar_accounts')->insert(['property_id' => $p, 'account_number' => 'E2E01', 'profile_id' => $company, 'name' => 'E2E Seyahat Ltd',
            'ar_account_type_id' => DB::table('pms_ar_account_types')->where('property_id', $p)->value('id'), 'currency_code' => 'TRY',
            'created_at' => now(), 'updated_at' => now()]);

        // Logo: bütün kalemler eşlenmiş (parti indirilebilir)
        foreach (LogoMappings::rows($p) as $type => $rows) {
            foreach ($rows as $row) {
                LogoMappings::save($p, $type, $row->key, '600.01.'.str_pad((string) crc32($type.$row->key) % 1000, 3, '0', STR_PAD_LEFT), null);
            }
        }
    }
}
