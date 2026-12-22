<?php

namespace Database\Seeders;

use App\Domain\Rates\Services\FidelioDepartmentCodeImporter;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Support\Defaults\ArrangementCodes;
use App\Support\Defaults\MarketCodes;
use App\Support\Defaults\VipLevels;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Rocks Hotel tanım verileri — Fidelio'nun departman kodlarının tamamı, outlet'ler, vergiler, yetkiler (docs/fidelio/eslesme.md §15).
 * Kod numaraları ve adları Fidelio ile aynıdır. Vergi oranları, Simphony RVC numaraları ve Logo hesap kodları
 * otelden alınınca ayrıca girilecek (burada uydurulmaz).
 *
 * Canlıda her güncellemede çalışır (scripts/guncelle.sh): YALNIZ EKSİK OLANI EKLER. Otelin ekrandan değiştirdiği oda tipi, oda, outlet,
 * kod, rol vb. korunur; sınıflandırma (gelir kovası, ödeme türü, vergi) yalnız bu çalıştırmada yeni açılan departman kodlarına uygulanır.
 * Yetki rollere (admin dahil) yalnız yetki sisteme ilk kez eklendiğinde verilir; otelin rolden kaldırdığı yetki geri gelmez.
 */
class RocksHotelReferenceSeeder extends Seeder
{
    /** Kayıt yoksa ekler, varsa dokunmaz. Yeni eklendiyse true. @param array<string, mixed> $key @param array<string, mixed> $values */
    private function ensure(string $table, array $key, array $values = []): bool
    {
        if (DB::table($table)->where($key)->exists()) {
            return false;
        }
        DB::table($table)->insert($key + $values + ['created_at' => now(), 'updated_at' => now()]);

        return true;
    }

    public function run(): void
    {
        foreach ([['TRY', 'TL', 'Türk Lirası', '₺', 1], ['EUR', 'EUR', 'Euro', '€', 2], ['USD', 'USD', 'ABD Doları', '$', 3], ['GBP', 'GBP', 'İngiliz Sterlini', '£', 4],
            ['CHF', 'CHF', 'İsviçre Frangı', 'Fr', 5], ['SEK', 'SEK', 'İsveç Kronu', 'kr', 6], ['CAD', 'CAD', 'Kanada Doları', '$', 7], ['NOK', 'NOK', 'Norveç Kronu', 'kr', 8],
            ['JPY', 'JPY', 'Japon Yeni', '¥', 9], ['SAR', 'SAR', 'Suudi Arabistan Riyali', 'SR', 10], ['KWD', 'KWD', 'Kuveyt Dinarı', 'KD', 11],
            ['AUD', 'AUD', 'Avustralya Doları', '$', 12], ['DKK', 'DKK', 'Danimarka Kronu', 'kr', 13],
            // Otelin Fidelio ödeme dövizleri (EUR / USD'ye çevrilmez; dış çıktıda kur kuralındaki karşılık): migration 2026_12_28_240000
            ['EUP', 'EUP', 'Pay Euro', '€', 14], ['USP', 'USP', 'Pay US Dollar', '$', 15]] as [$code, $short, $name, $symbol, $sort]) {
            $this->ensure('pms_currencies', ['code' => $code], ['short_code' => $short, 'name' => $name, 'symbol' => $symbol, 'decimals' => 2, 'is_active' => true, 'sort' => $sort]);
        }
        foreach ([['CY', 'CYP', 'Kıbrıs', 'Cyprus', 'Kıbrıslı', '+90'], ['TR', 'TUR', 'Türkiye', 'Turkey', 'Türk', '+90'], ['GB', 'GBR', 'Birleşik Krallık', 'United Kingdom', 'İngiliz', '+44'],
            ['DE', 'DEU', 'Almanya', 'Germany', 'Alman', '+49'], ['RU', 'RUS', 'Rusya', 'Russia', 'Rus', '+7'], ['IL', 'ISR', 'İsrail', 'Israel', 'İsrailli', '+972']] as [$code, $iso3, $tr, $en, $nat, $phone]) {
            $this->ensure('pms_countries', ['code' => $code], ['iso3' => $iso3, 'name_tr' => $tr, 'name_en' => $en, 'nationality_tr' => $nat, 'phone_prefix' => $phone]);
        }
        // KKTC: Fidelio kodu KK (ISO'da yok, Kıbrıs CY değildir); migration 2026_12_28_210000 ile aynı satır
        $this->ensure('pms_countries', ['code' => 'KK'], ['iso3' => null, 'fidelio_code' => 'KK', 'name_tr' => 'Kuzey Kıbrıs Türk Cumhuriyeti',
            'name_en' => 'Turkish Republic of Northern Cyprus', 'nationality_tr' => 'KKTC', 'phone_prefix' => '+90']);

        // Bütün ülkeler (ISO 3166: 2 ve 3 harf, İngilizce / Türkçe ad — database/data/countries.tsv, ICU verisinden); yukarıdakiler korunur
        $countries = array_map(fn ($l) => explode("\t", $l), array_slice(file(database_path('data/countries.tsv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1));
        $existing = DB::table('pms_countries')->pluck('code')->flip();
        foreach ($countries as [$code, $iso3, $en, $tr]) {
            if (! isset($existing[$code])) {
                DB::table('pms_countries')->insert(['code' => $code, 'iso3' => $iso3, 'name_en' => $en, 'name_tr' => $tr, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $this->ensure('pms_properties', ['code' => 'RCK'], [
            'name' => 'Rocks Hotel', 'country_code' => 'CY', 'base_currency' => 'TRY', 'timezone' => 'Asia/Nicosia',
            'current_business_date' => now()->toDateString(), 'is_active' => true,
        ]);
        $propertyId = (int) DB::table('pms_properties')->where('code', 'RCK')->value('id');

        // Fidelio departman kodu grupları. Adlar geçicidir (kodların içeriğinden verildi); Fidelio "Department Code Groups"
        // ekranındaki adlarla ekrandan değiştirilebilir. [kod => [ad, tip]]
        $groups = [
            '10' => ['Room Revenue', 'revenue'], '11' => ['Room Revenue', 'revenue'],   // Fidelio'daki ad (100 ve 107 kod pencerelerinden) '12' => ['Dragon Rest', 'revenue'],
            '15' => ['Pansiyon', 'revenue'], '16' => ['Bireysel pansiyon', 'revenue'], '20' => ['Yiyecek', 'revenue'],
            '30' => ['İçecek', 'revenue'], '40' => ['Telefon ve internet', 'revenue'], '50' => ['Diğer gelirler', 'revenue'],
            '55' => ['KDV indirimi', 'revenue'], '60' => ['Çamaşırhane', 'revenue'], '75' => ['Paket farkları', 'revenue'],
            '80' => ['Paid-out', 'non_revenue'], '90' => ['Ödemeler', 'payment'], '95' => ['Döviz ödemeleri', 'payment'],
            'GEN' => ['Sistem kodları', 'non_revenue'], 'PAY' => ['Sistem ödeme kodları', 'payment'],
        ];
        foreach ($groups as $code => [$name, $type]) {
            $this->ensure('pms_transaction_code_groups', ['property_id' => $propertyId, 'code' => (string) $code], ['name' => $name, 'type' => $type]);
        }

        // Fidelio "Department Codes" listesinin tamamı (database/data/fidelio/department-codes.tsv) — hepsi kullanımda. Var olan koda
        // dokunulmaz (ad, grup, elle kayıt ekrandan); aşağıdaki sınıflandırma yalnız bu çalıştırmada açılan kodlara uygulanır.
        $codesBefore = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->pluck('id')->all();
        (new FidelioDepartmentCodeImporter)->import($propertyId, FidelioDepartmentCodeImporter::parse(
            file_get_contents(database_path('data/fidelio/department-codes.tsv'))
        ), updateExisting: false);
        ReservationOptionsService::ensureDepositAppliedCode($propertyId);   // HATA-55: 905 depozitodan mahsup
        // Fidelio "Interface Dept. Code - Currency Links": casino gelirleri Simphony'den USD gelir (günün kuruyla çevrilir). Döviz boşsa atanır.
        $newCodeIds = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->whereNotIn('id', $codesBefore)->pluck('id')->all();
        $codeQuery = fn (array|string $codes) => DB::table('pms_transaction_codes')->where('property_id', $propertyId)->whereIn('code', (array) $codes);
        $newCodes = fn (array|string $codes) => $codeQuery($codes)->whereIn('id', $newCodeIds);
        $newCodes(['670', '671', '672', '680', '681', '682', '690', '691', '692'])->whereNull('currency_code')->update(['currency_code' => 'USD']);

        $groupId = fn (string $code) => (int) DB::table('pms_transaction_code_groups')->where('property_id', $propertyId)->where('code', $code)->value('id');

        // Gelir kovası ve yiyecek/içecek ayrımı gruba göre (istatistik ve Logo için)
        $newCodes(['100', '102', '103', '105', '106', '107', '108', '109', '115', '116', '200', '201', '202'])->update(['revenue_bucket' => 'room']);
        foreach (['20' => 'food', '12' => 'food', '30' => 'beverage'] as $group => $kind) {
            DB::table('pms_transaction_codes')->where('group_id', $groupId($group))->whereIn('id', $newCodeIds)->update(['revenue_bucket' => $kind, 'food_beverage' => $kind]);
        }
        foreach (['50', '40', '55', '60', '75'] as $group) {
            DB::table('pms_transaction_codes')->where('group_id', $groupId($group))->whereIn('id', $newCodeIds)->whereNull('food_beverage')->update(['food_beverage' => 'other']);
        }
        $newCodes(['105', '115'])->update(['is_no_show' => true]);
        $newCodes(['100', '107'])->update(['arrangement_code' => 'ACC', 'revenue_bucket' => 'room']);   // Fidelio: ACC Accommodation Expense

        // Gelir dışı kodların tipi
        $newCodes('800')->update(['type' => 'paid_out', 'revenue_bucket' => null]);
        $newCodes(['879', '980', '990', '991', '993'])->update(['type' => 'internal', 'revenue_bucket' => null]);
        $newCodes(['904', '992'])->update(['type' => 'deposit', 'revenue_bucket' => null]);

        // Ödeme kodları: ödeme türü ve döviz
        foreach ([
            'cash' => [['900'], ['902']], 'cheque' => [['901']], 'city_ledger' => [['903']],
            'card' => [['910'], ['911'], ['912'], ['913'], ['914'], ['915'], ['994', 'EUR'], ['995', 'USD'], ['996', 'GBP']],
            'bank_transfer' => [['920'], ['921', 'EUR'], ['922', 'USD'], ['923', 'GBP']],
            'foreign_cash' => [['950', 'USD'], ['951', 'EUR'], ['952', 'CHF'], ['953', 'SEK'], ['954', 'CAD'], ['955', 'NOK'], ['956', 'JPY'],
                ['957', 'SAR'], ['958', 'KWD'], ['959', 'AUD'], ['960', 'DKK'], ['961', 'GBP'], ['963', 'USD'], ['964', null], ['965', 'USD'],
                ['966', 'EUR'], ['967', 'GBP'], ['968', null]],
        ] as $kind => $list) {
            foreach ($list as $item) {
                $newCodes($item[0])->update(['type' => 'payment', 'payment_kind' => $kind, 'currency_code' => $item[1] ?? null, 'revenue_bucket' => null, 'food_beverage' => null]);
            }
        }

        // Outlet'ler: Simphony EMC → Revenue Centers listesi (sıra = Simphony RVC numarası "#"). Dragon Rest Simphony'de yok (elle kayıt).
        // [outlet kodu, ad, tip, Simphony RVC no, departman kodları]. İlk kod varsayılan koddur.
        $range = fn (int $from, int $to) => array_map('strval', range($from, $to));
        $outlets = [
            ['HABE', 'La Habenera', 'restaurant', 1, ['395', '397', '398', '399', ...$range(544, 546), ...$range(440, 442), ...$range(500, 502), ...$range(610, 612), ...$range(620, 622)]],
            ['HIRO', "L'Hirondelle", 'restaurant', 2, [...$range(385, 388), ...$range(450, 452), '543']],
            ['CAFE', 'Cafe Rocks', 'restaurant', 3, $range(320, 328)],
            ['POOL', 'Pool Bar', 'bar', 4, $range(330, 338)],
            ['MINI', 'Minibar', 'minibar', 5, $range(350, 358)],
            ['RSVC', 'Room Service', 'room_service', 6, $range(340, 348)],
            ['BANQ', 'Banket', 'banquet', 7, $range(370, 378)],
            ['SPA', 'Spa Center', 'spa', 8, [...$range(513, 515), ...$range(526, 528), ...$range(547, 549)]],
            ['LAUN', 'Laundry', 'other', 9, $range(510, 512)],
            ['CASI', 'Casino', 'bar', 10, $range(670, 692)],
            ['KUAF', 'Kuaför', 'other', 11, $range(640, 642)],
            ['CTCH', 'Catch Seafood', 'restaurant', 12, $range(650, 661)],
            ['ONYX', 'Onyx', 'bar', 13, $range(480, 488)],
            ['BYBL', 'Byblos', 'restaurant', 14, $range(700, 722)],
            ['PATI', 'Rocks Pattiserie', 'restaurant', 15, $range(820, 832)],
            ['SIRA', 'Sıralı Et', 'restaurant', 16, $range(490, 495)],
            ['LYRA', 'Lyra', 'restaurant', 17, [...$range(810, 818), ...$range(117, 119)]],
            ['DRAG', 'Dragon Rest', 'restaurant', null, ['410', '411']],
        ];
        $newOutlets = [];
        foreach ($outlets as $i => [$code, $name, $type, $rvc, $codes]) {
            $created = $this->ensure('pms_outlets', ['property_id' => $propertyId, 'code' => $code], [
                'name' => $name, 'type' => $type, 'source_system' => $rvc ? 'simphony' : 'manual', 'simphony_rvc_number' => $rvc,
                'sort' => $i + 1, 'is_active' => true,
            ]);
            $outletId = (int) DB::table('pms_outlets')->where('property_id', $propertyId)->where('code', $code)->value('id');
            // Yeni outlet'e boştaki kodları, var olan outlet'e yalnız yeni açılan kodları bağlar; otelin bağladığı koda dokunmaz
            ($created ? $codeQuery($codes) : $newCodes($codes))->whereNull('outlet_id')->update(['outlet_id' => $outletId]);
            if ($created) {
                $newOutlets[$code] = true;
                DB::table('pms_outlets')->where('id', $outletId)->update(['default_transaction_code_id' => $codeQuery($codes[0])->value('id')]);
            }
        }

        // Simphony satış kalemleri (EMC → Descriptors → Sales Itemizers): 1 YIYECEK, 2 ICECEK, 3 ALK.ICECEK, 4 DIGER, 5 TOBACCO, 6 SPA,
        // 7 LAUNDRY, 8 KUAFOR. Departman kodu: yiyecek / içecek outlet'in FOOD / BVRG kodu (Fidelio 24.11.2026 kayıtları), alkollü içecek
        // BVRG koduna (Fidelio'da ayrı alkol kodu yok), diğer outlet'in "Other" koduna (yoksa outlet'in varsayılan kodu), tobacco 470
        // (Byblos 720), spa 513, laundry 510, kuaför 640. İndirimler kodun düzeltme koduna (Adjustment Dept) gider.
        $itemizers = [1 => 'Yiyecek', 2 => 'İçecek', 3 => 'Alkollü içecek', 4 => 'Diğer', 5 => 'Tobacco', 6 => 'Spa', 7 => 'Laundry', 8 => 'Kuaför'];
        // outlet => [yiyecek, içecek, diğer]
        $outletCodes = ['HABE' => ['395', '544', '398'], 'HIRO' => ['385', '386', '450'], 'CAFE' => ['320', '321', '326'], 'POOL' => ['330', '331', '336'],
            'MINI' => ['350', '351', '356'], 'RSVC' => ['340', '341', '346'], 'BANQ' => ['370', '371', '376'], 'CASI' => ['670', '680', null],
            'CTCH' => ['650', '660', null], 'ONYX' => ['480', '483', '486'], 'BYBL' => ['700', '710', null], 'PATI' => ['820', '830', null],
            'SIRA' => ['490', '493', null], 'LYRA' => ['810', '813', '816'], 'SPA' => [null, null, null], 'LAUN' => [null, null, null], 'KUAF' => [null, null, null]];
        foreach ($outletCodes as $outletCode => [$food, $bev, $other]) {
            if (! isset($newOutlets[$outletCode])) {   // eşlemeler yalnız yeni outlet'e; ekrandan değiştirilen / silinen eşleme korunur
                continue;
            }
            $outletId = (int) DB::table('pms_outlets')->where('property_id', $propertyId)->where('code', $outletCode)->value('id');
            $codes = [1 => $food, 2 => $bev, 3 => $bev, 4 => $other, 5 => $outletCode === 'BYBL' ? '720' : '470', 6 => '513', 7 => '510', 8 => '640'];
            foreach ($codes as $i => $no) {
                $key = ['property_id' => $propertyId, 'outlet_id' => $outletId, 'source_type' => 'sales_itemizer', 'source_code' => (string) $i];
                if ($no === null) {   // eşleme yok: outlet'in varsayılan koduna yazılır
                    continue;
                }
                $this->ensure('pms_pos_revenue_mappings', $key, ['source_name' => $itemizers[$i], 'transaction_code_id' => $codeQuery($no)->value('id')]);
            }
        }

        // Oda hesabı dışındaki ödemeler: Fidelio'daki sanal odalar (rezervasyonsuz hesap) ve ödeme kodları (IFC8 logu + 24.11.2026 kayıtları).
        $today = DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date');
        $fa = function (string $no, string $name) use ($propertyId, $today) {
            if (! DB::table('pms_folios')->where('property_id', $propertyId)->where('folio_number', $no)->exists()) {
                DB::table('pms_folios')->insert(['property_id' => $propertyId, 'folio_number' => $no, 'type' => 'pseudo_room', 'name' => $name,
                    'window' => 1, 'opened_business_date' => $today, 'notes' => 'Simphony oda dışı ödemeleri (Fidelio sanal oda '.$no.')',
                    'created_at' => now(), 'updated_at' => now()]);
            }

            return (int) DB::table('pms_folios')->where('property_id', $propertyId)->where('folio_number', $no)->value('id');
        };
        foreach ([
            [601, 'Oda Hesabi', 'room_charge', null, null],
            [131, 'Nakit', 'cash', '900', ['9901', 'POS CASH']],
            [231, 'Kredi Karti', 'card', '910', ['9902', 'POS']],
            [402, 'Kart (402)', 'card', '910', ['9902', 'POS']],
            [404, 'Room Service Nakit', 'cash', '900', ['9903', 'ROOM SERVICE CASH']],
            [401, 'Personel Cari', 'city_ledger', '903', ['9401', 'PERSONEL CARI']],
        ] as [$number, $name, $kind, $payCode, $target]) {
            if (DB::table('pms_pos_tender_mappings')->where('property_id', $propertyId)->whereNull('outlet_id')->where('tender_number', $number)->exists()) {
                continue;   // ekrandan değiştirilen ödeme eşlemesine dokunulmaz
            }
            DB::table('pms_pos_tender_mappings')->insert(['property_id' => $propertyId, 'outlet_id' => null, 'tender_number' => $number,
                'tender_name' => $name, 'kind' => $kind, 'transaction_code_id' => $payCode ? $codeQuery($payCode)->value('id') : null,
                'target_folio_id' => $target ? $fa($target[0], $target[1]) : null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Simphony arayüzü (MF_ENH). Bugün Simphony #101 kaydı IFC8'e (192.168.200.11:5010) bağlı; RS PMS aynı portu dinler.
        // Paralel denemede Simphony'de ikinci kayıt (#102) açılır ve bu adresi gösterir (docs/04-simphony.md §4.1). Başta kapalıdır.
        if (! DB::table('pms_pos_interfaces')->where('property_id', $propertyId)->where('system', 'simphony')->exists()) {
            DB::table('pms_pos_interfaces')->insert([
                'property_id' => $propertyId, 'name' => 'Simphony MF_ENH', 'system' => 'simphony', 'protocol' => 'simphony_enhanced',
                'listen_host' => '0.0.0.0', 'listen_port' => 5010, 'allowed_ips' => json_encode(['192.168.200.9']), 'is_active' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Odalar — Fidelio Room Sections / Room Types / Rooms / Room Features (database/data/fidelio/*.tsv).
        // Blok: oda numarasının ilk hanesi (1xxx = A BLOK Deluxe, 2xxx = B BLOK Superior) — otel onayladı.
        $tsv = function (string $file): array {
            $rows = [];
            foreach (file(database_path("data/fidelio/{$file}"), FILE_IGNORE_NEW_LINES) as $i => $line) {
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                $rows[] = explode("\t", $line);
            }
            array_shift($rows);   // başlık

            return $rows;
        };
        foreach ([['A', 'A BLOK'], ['B', 'B BLOK']] as [$code, $name]) {
            $this->ensure('pms_buildings', ['property_id' => $propertyId, 'code' => $code], ['name' => $name]);
        }
        $buildings = DB::table('pms_buildings')->where('property_id', $propertyId)->pluck('id', 'code');
        foreach (range(1, 7) as $floor) {
            $this->ensure('pms_floors', ['property_id' => $propertyId, 'code' => (string) $floor], ['name' => "{$floor}. kat", 'sort' => $floor]);
        }
        $floors = DB::table('pms_floors')->where('property_id', $propertyId)->pluck('id', 'code');
        foreach ($tsv('room-types.tsv') as $i => [$code, $name, $quantity, $persons]) {
            $this->ensure('pms_room_types', ['property_id' => $propertyId, 'code' => $code], [
                'name' => $name, 'short_name' => $code, 'max_occupancy' => (int) $persons, 'max_adults' => (int) $persons,
                'default_adults' => min(2, (int) $persons), 'beds' => (int) $persons, 'sort' => $i + 1, 'is_active' => true,
            ]);
        }
        $types = DB::table('pms_room_types')->where('property_id', $propertyId)->pluck('id', 'code');
        foreach ($tsv('room-features.tsv') as [$code, $name]) {
            $this->ensure('pms_room_features', ['property_id' => $propertyId, 'code' => $code], ['name' => $name]);
        }
        $features = DB::table('pms_room_features')->where('property_id', $propertyId)->pluck('id', 'code');
        $featureRules = ['SV' => '/deniz/iu', 'MV' => '/dağ/iu', 'FB' => '/french|frc|fench/iu', 'TB' => '/twin/iu', 'NS' => '/no?n?smk|nonsmoking|nonsmke|nosmk/iu',
            'CN' => '/\\bcon(n)?\\b|conn/iu', 'EN' => '/engelli/iu'];
        $today = now()->toDateString();
        foreach ($tsv('rooms.tsv') as $i => [$number, $floor, $type, $description, $persons, $from, $until]) {
            // Var olan odaya (tip, kat, özellik, sigara, etkinlik ekrandan) dokunulmaz; özellikler yalnız yeni odaya bağlanır
            if (! isset($types[$type]) || ! $this->ensure('pms_rooms', ['property_id' => $propertyId, 'number' => $number], [
                'room_type_id' => $types[$type], 'floor_id' => $floors[$floor] ?? null, 'building_id' => $buildings[['1' => 'A', '2' => 'B'][$number[0]] ?? ''] ?? null,
                'description' => trim($description), 'max_occupancy' => (int) $persons, 'is_accessible' => (bool) preg_match('/engelli/iu', $description),
                'is_smoking' => false, 'sort' => $i + 1, 'is_active' => $until >= $today && $from <= $today,
            ])) {
                continue;
            }
            $roomId = DB::table('pms_rooms')->where('property_id', $propertyId)->where('number', $number)->value('id');
            foreach ($featureRules as $feature => $pattern) {
                if (isset($features[$feature]) && preg_match($pattern, $description)) {
                    DB::table('pms_room_feature_room')->insertOrIgnore(['room_id' => $roomId, 'room_feature_id' => $features[$feature]]);
                }
            }
        }

        // Fidelio "Housekeeping" kodları: temizlik durumu (oda hk_status'una karşılık) ve işaretler (oda hk_flag).
        foreach ([['INS', 'Inspected', 'status', 'inspected'], ['CL', 'Clean', 'status', 'clean'], ['DI', 'Dirty', 'status', 'dirty'],
            ['TU', 'Touch Up', 'status', 'pickup'], ['DND', 'DND', 'flag', null], ['NL', 'No Luggage', 'flag', null], ['SO', 'Sleep Out', 'flag', null],
            ['NS', 'No Service', 'flag', null], ['DBL', 'Double Lock', 'flag', null]] as $i => [$code, $name, $kind, $mapsTo]) {
            // Yalnız eksik kod eklenir; ad, sıra ve etkinlik Ayarlar → Kod tablolarından değiştirilir, seeder üzerine yazmaz
            if (! DB::table('pms_hk_status_codes')->where('property_id', $propertyId)->where('code', $code)->exists()) {
                DB::table('pms_hk_status_codes')->insert(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'kind' => $kind, 'maps_to' => $mapsTo,
                    'sort' => $i + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // Eski seed değerlerinin düzeltmeleri (TU adı, çocuk yaş aralığı, OOO / OOS sebepleri) yalnız bir kez; otel sonra geri alırsa korunur
        $legacyFixed = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', 'reference.legacy_fixes')->exists();
        if (! $legacyFixed) {
            DB::table('pms_hk_status_codes')->where('property_id', $propertyId)->where('code', 'TU')->where('name', 'T.U')->update(['name' => 'Touch Up', 'updated_at' => now()]);
        }
        // Döviz kuru kuralları (Fidelio Exchange Rates, 26.11.2026): Rate = KKTC Merkez Bankası döviz satış, Cash Rate = Rate − %5, Ratecode Rate = Rate.
        // Ekrandan değiştirilen kurala dokunulmaz.
        foreach (['EUR', 'USD', 'GBP', 'CHF', 'SEK', 'CAD', 'NOK', 'JPY', 'SAR', 'KWD', 'AUD', 'DKK'] as $currency) {
            DB::table('pms_exchange_rate_rules')->insertOrIgnore(['property_id' => $propertyId, 'currency_code' => $currency, 'base' => 'forex_sell',
                'rate_margin_pct' => 0, 'cash_margin_pct' => -5, 'ratecode_margin_pct' => 0, 'is_auto' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        // Fidelio'nun ödeme dövizleri: EUP / USP = bankanın EUR / USD satış kuru, 2 ondalığa yuvarlı. Para birimi satırı yoksa kural açılmaz.
        // EUP / USP kuralının tek yeri burası; 1. yayında elle açılmış kuralı 2026_12_29_120000 göçü otomatiğe çevirir.
        foreach (['EUP' => 'EUR', 'USP' => 'USD'] as $currency => $bank) {
            if (DB::table('pms_currencies')->where('code', $currency)->exists()) {
                DB::table('pms_exchange_rate_rules')->insertOrIgnore(['property_id' => $propertyId, 'currency_code' => $currency, 'source_currency_code' => $bank, 'base' => 'forex_sell',
                    'rate_margin_pct' => 0, 'cash_margin_pct' => 0, 'ratecode_margin_pct' => 0, 'round_decimals' => 2, 'is_auto' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        // Fiyat tanımları (Fidelio Rates, 26.11.2026). Pansiyon tipleri (Board type): No Board = paket yok.
        // Öğünler: B kahvaltı, L öğle, D akşam (Multiboard öğün sayıları buna göre)
        foreach ([['BB', 'Breakfast', 1, 0, 0], ['HBD', 'Half Board Dinner', 1, 0, 1], ['HBL', 'Half Board Lunch', 1, 1, 0], ['FB', 'Full Board', 1, 1, 1],
            ['ALL', 'All Inclusive', 1, 1, 1]] as [$code, $name, $b, $l, $d]) {
            $this->ensure('pms_packages', ['property_id' => $propertyId, 'code' => $code], ['name' => $name, 'type' => 'board',
                'includes_breakfast' => $b, 'includes_lunch' => $l, 'includes_dinner' => $d]);
        }
        // Çocuk yaş kategorileri: Fidelio Reservations → Child Age Categories (CA1 Baby ücretsiz). Fidelio'da CA2 2–18 ile CA3 13–17 çakışıyordu;
        // otelin onayıyla çakışmasız: CA1 0–2, CA2 3–12, CA3 13–17. Önceki varsayılan (adı "CA1" / "CA2" ya da Fidelio'daki çakışan aralık) düzeltilir.
        foreach ([[1, 'CA1', 'Baby', 0, 2, true], [2, 'CA2', 'Child', 3, 12, false], [3, 'CA3', 'Teenager', 13, 17, false]] as [$band, $code, $name, $from, $to, $free]) {
            $row = DB::table('pms_child_age_bands')->where('property_id', $propertyId)->where('band', $band)->first();
            $values = ['code' => $code, 'name' => $name, 'age_from' => $from, 'age_to' => $to, 'free_of_charge' => $free, 'updated_at' => now()];
            if (! $row) {
                DB::table('pms_child_age_bands')->insert($values + ['property_id' => $propertyId, 'band' => $band, 'is_active' => true, 'created_at' => now()]);
            } elseif (! $legacyFixed && ($row->name === $code || ($band === 2 && (int) $row->age_from === 2 && (int) $row->age_to === 18))) {
                DB::table('pms_child_age_bands')->where('id', $row->id)->update($values);
            }
        }
        // Block status: Fidelio Reservations → Block Status
        foreach ([['INI', 'Initial', 'none', 1, 0], ['OPT', 'Option / Blocked', 'tentative', 1, 0], ['OFF', 'Offer', 'none', 1, 0],
            ['TEN', 'Open for tentative Pickup', 'tentative', 1, 1], ['DEF', 'Open for definitive Pickup', 'definite', 0, 1], ['CXL', 'Cancelled', 'cancelled', 0, 0]] as $i => [$code, $name, $status, $start, $pickup]) {
            DB::table('pms_block_statuses')->insertOrIgnore(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'reservation_status' => $status,
                'can_start' => (bool) $start, 'open_for_pickup' => (bool) $pickup, 'sort' => $i + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        // Trace tipleri: Fidelio Reservations → Trace Types (etkin olanlar)
        foreach ([['RE5', 'ODEME CEKELIM', 'front_office'], ['TRA', 'TRANSFER TALEBI', 'front_office'], ['HSK', 'Ekstra yatak konulacak', 'housekeeping'],
            ['HSK', 'Baby Cote', 'housekeeping'], ['RES', 'Trace', 'reservations'], ['ACC', 'Odeme durumu takip edilecek', 'accounting'],
            ['ACC', 'Fiyat ayarlamasi yapildi', 'accounting'], ['HSK', 'Çiçek Konulacak', 'housekeeping'], ['TA', 'Tasks & Activities', 'housekeeping'],
            ['NS', 'NO SMOKE', 'housekeeping']] as $i => [$code, $name, $department]) {
            DB::table('pms_trace_types')->insertOrIgnore(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'department' => $department,
                'sort' => $i + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        // Pazar grupları ve kodları: otelin Fidelio listesi (App\Support\Defaults\MarketCodes); yalnız eksikler eklenir
        MarketCodes::seed($propertyId);
        foreach ([['DIR', 'DIRECTLY'], ['OC', 'ON CALL'], ['MAI', 'MAILING'], ['DAR', 'Darren Vudali'], ['CRP', 'CORPORATE'], ['PM', 'Pseudo Room'],
            ['HOT', 'Hotel Staff'], ['EMP', 'CASINO Staff']] as $i => [$code, $name]) {
            DB::table('pms_source_codes')->insertOrIgnore(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'sort' => $i + 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $source = fn (string $c) => DB::table('pms_source_codes')->where('property_id', $propertyId)->where('code', $c)->value('id');
        foreach ([['RACK', 'Rack Rates', 1], ['AGENT', 'Agent Rates', 2], ['Y2026', '2026 FIYATLARI', 3], ['Y2027', '2027 FIYATLARI', 4]] as [$code, $name, $sort]) {
            $this->ensure('pms_rate_categories', ['property_id' => $propertyId, 'code' => $code], ['name' => $name, 'sort' => $sort]);
        }
        // 2027 fiyat kodları (başlıklar; fiyatlar otelden gelince girilecek). Ekrandan değiştirilen koda dokunulmaz.
        $room100 = (int) DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('code', '100')->value('id');
        $y2027 = (int) DB::table('pms_rate_categories')->where('property_id', $propertyId)->where('code', 'Y2027')->value('id');
        $segment = fn (string $c) => DB::table('pms_market_segments')->where('property_id', $propertyId)->where('code', $c)->value('id');
        foreach ([
            ['27COMP', '2027 COMPLIMENTARY', ['folio_text' => 'COMP', 'default_market_segment_id' => $segment('CMP'), 'complimentary_type' => 'comp',
                'default_source_code_id' => $source('DIR'),
                'valid_from' => '2025-01-07', 'valid_to' => '2026-12-31', 'weekend_days' => 127]],
            ['27PRO', '2027 PROMOSYON', []], ['27AGY', '2027 AGENCY', []], ['27IND', '2027 IND', []], ['27BOOKING', '2027 BOOKING', []],
            ['27AGY/A', '2027 AGENCY %15', []],
            ['27IND/A', '2027 IND %15', ['folio_text' => 'HB', 'default_market_segment_id' => $segment('IND'), 'default_source_code_id' => $source('DIR'),
                'valid_from' => '2024-05-15', 'valid_to' => '2027-12-29', 'weekend_transaction_code_id' => $room100]],
        ] as $i => [$code, $name, $extra]) {
            DB::table('pms_rate_codes')->insertOrIgnore(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'rate_category_id' => $y2027,
                'currency_code' => 'TRY', 'room_transaction_code_id' => $room100, 'sort' => $i + 1, 'created_at' => now(), 'updated_at' => now()] + $extra);
        }

        // Rezervasyon tipleri (Fidelio Reservation Types / Guarantee codes): kartta zorunlu. Yalnız eksik olan eklenir;
        // ad ve ayarlar Ayarlar → Kod tabloları → Rezervasyon tiplerinden değiştirilir.
        foreach ([['GTD', 'Guaranteed', true, true, null, 1], ['NGT', 'Non guaranteed (18:00)', true, false, '18:00', 2], ['OPT', 'Option / tentative', false, false, null, 3]] as [$code, $name, $deducts, $guaranteed, $release, $sort]) {
            if (! DB::table('pms_reservation_types')->where('property_id', $propertyId)->where('code', $code)->exists()) {
                DB::table('pms_reservation_types')->insert(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'deducts_inventory' => $deducts,
                    'is_guaranteed' => $guaranteed, 'requires_deposit' => false, 'release_hour' => $release, 'sort' => $sort, 'is_active' => true,
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }

        // VIP kodları: Fidelio'daki etkin 1–6, her biri ayrı renk (App\Support\Defaults\VipLevels); yalnız eksikler eklenir
        VipLevels::seed($propertyId);

        // Cashiering kodları (Fidelio Arrangement Codes, Article Groups, Billing Instruction Codes); yalnız eksikler eklenir.
        $missing = fn (string $table, string $code) => ! DB::table($table)->where('property_id', $propertyId)->where('code', $code)->exists();
        foreach ([['ACC', 'Accommodation Expenses'], ['EXT', 'Extra Expenses'], ['CC', 'Credit Card'], ['CAS', 'Cash'], ['CL', 'City Ledger'],
            ['BNK', 'Bank Payment'], ['CHE', 'Cheque']] as $i => [$code, $name]) {
            if ($missing('pms_arrangement_codes', $code)) {
                DB::table('pms_arrangement_codes')->insert(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'sort' => $i + 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach ([['MIN', 'Minibar'], ['MAS', 'Vücut Masajlar'], ['QMA', 'Quick Vücut Masajlar'], ['KUA', 'Kuaför']] as [$code, $name]) {
            if ($missing('pms_article_groups', $code)) {
                DB::table('pms_article_groups')->insert(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // HATA-90: çamaşırhane ürünleri (Suite8 Articles). Simphony çamaşırhane RVC 9 (outlet LAUN) çeki satış kalemi 7 "LAUNDRY" ile 510'a
        // yazılır; bu ürünler elle kayıt ve raporda ayrım içindir. Hepsi 510 Laundry departman kodunda (KDV %16 kodun vergisinden), fiyat 0 = tutar
        // girilir. Kodlar departman kodundan türetilir (510 + sıra); yalnız eksikler eklenir.
        if ($missing('pms_article_groups', 'LAU')) {
            DB::table('pms_article_groups')->insert(['property_id' => $propertyId, 'code' => 'LAU', 'name' => 'Laundry', 'created_at' => now(), 'updated_at' => now()]);
        }
        $laundryCode = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('code', '510')->value('id');
        $laundryGroup = DB::table('pms_article_groups')->where('property_id', $propertyId)->where('code', 'LAU')->value('id');
        foreach ([['5101', 'Laundry'], ['5102', 'Dry cleaning'], ['5103', 'Pressing (Ütü)']] as [$code, $name]) {
            if ($laundryCode && $missing('pms_articles', $code)) {
                DB::table('pms_articles')->insert(['property_id' => $propertyId, 'article_group_id' => $laundryGroup, 'transaction_code_id' => $laundryCode,
                    'code' => $code, 'name' => $name, 'price' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach ([['A', 'All', '*'], ['TE', 'Telephone', '402, 401, 400'], ['FP', 'FULL BOARD PLUS', '140, 130, 120, 110, 100'], ['HB', 'Half Board', '130, 110, 100'],
            ['RB', 'Rocks BB', '210, 200'], ['FB', 'FULL BOARD', '130, 120, 110, 100'], ['BB', 'Bed and Breakfast', '110, 100'], ['LA', 'Laundry', '512, 511, 510']] as [$code, $name, $departments]) {
            if ($missing('pms_billing_instruction_codes', $code)) {
                DB::table('pms_billing_instruction_codes')->insert(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'department_codes' => $departments,
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }

        // Petty Cash kodları, A/R hesap tipleri, Oracle (Micros) indirimleri — Fidelio listeleri
        foreach (['pms_petty_cash_codes' => [['RES', 'Restaurant'], ['SPA', 'SPA'], ['HK', 'Housekeeping'], ['MAI', 'Maintenance'], ['REC', 'Reception'],
            ['CAS', 'Casino'], ['MUH', 'Muhasebe'], ['IK', 'İnsan Kaynakları'], ['SA', 'Satınalma'], ['SP', 'Satış Pazarlama'], ['HO', 'Hasan Örek'], ['RB', 'Roxannes Bar']],
            'pms_pos_discounts' => [['503', 'BB'], ['505', 'HB'], ['507', 'FB'], ['511', 'CASINO'], ['513', 'COMP'], ['509', 'MARKETING']]] as $table => $rows) {
            foreach ($rows as $i => [$code, $name]) {
                if ($missing($table, $code)) {
                    DB::table($table)->insert(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'sort' => $i + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
        foreach ([['CMP', 'Company'], ['AGT', 'Agency'], ['IND', 'Individual']] as [$code, $name]) {
            if ($missing('pms_ar_account_types', $code)) {
                DB::table('pms_ar_account_types')->insert(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        // Profil tipleri (Fidelio CRM → Profile Types)
        foreach ([['I', 'Individual', 'individual'], ['C', 'Company', 'company'], ['T', 'Travel Agent', 'travel_agent'], ['S', 'Source', 'source'],
            ['V', 'Vendor', 'vendor'], ['M', 'Meeting Planner', 'meeting_planner'], ['B', 'Booker', 'booker'], ['CON', 'Contact', 'contact']] as $i => [$code, $name, $kind]) {
            if ($missing('pms_profile_types', $code)) {
                DB::table('pms_profile_types')->insert(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'kind' => $kind, 'sort' => $i + 1,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        // Santral (LG-Ericsson iPECS eMG800) — Fidelio Interface Rights → LG ERICSSON: Rights (COS), Message Light, Do Not Disturb.
        // IFC değerleri FIAS'ın CS / ML / DN alanına gider; santraldeki sınıf numaralarına göre Kod tabloları → Santral yetkilerinden düzeltilir.
        foreach ([['cos', 'HOT', 'HOTEL ONLY', '0'], ['cos', 'LOC', 'LOCAL CALLS', '1'], ['cos', 'NAC', 'NATIONAL CALLS', '2'], ['cos', 'NOR', 'NO RESTRICTIONS', '3'],
            ['ml', 'ON', 'Message light on', 'Y'], ['ml', 'OFF', 'Message light off', 'N'], ['dnd', 'ON', 'Do not disturb on', 'Y'], ['dnd', 'OFF', 'Do not disturb off', 'N'],
            // Interface Room Status: santralden gelen RS değeri (IFC değeri) → kat hizmetleri kodu (kod = kat hizmetleri kodu + RS numarası, ör. CL3)
            ['rs', 'DI1', 'Dirty / Vacant', '1'], ['rs', 'DI2', 'Dirty / Occupied', '2'], ['rs', 'CL3', 'Clean / Vacant', '3'], ['rs', 'CL4', 'Clean / Occupied', '4'],
            ['rs', 'INS5', 'Inspected / Vacant', '5'], ['rs', 'INS6', 'Inspected / Occupied', '6']] as $i => [$kind, $code, $name, $value]) {
            if (! DB::table('pms_pbx_rights')->where('property_id', $propertyId)->where('kind', $kind)->where('code', $code)->exists()) {
                DB::table('pms_pbx_rights')->insert(['property_id' => $propertyId, 'kind' => $kind, 'code' => $code, 'name' => $name, 'ifc_value' => $value, 'sort' => $i + 1,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // Arayüzler kapalı başlar; Ayarlar → Arayüzler'den açılır. Her biri ayrı servis: pms:interface-listen --kind=pbx / --kind=tv
        $code = fn (string $c) => DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('code', $c)->value('id');
        foreach ([['pbx', 'LG-Ericsson iPECS eMG800', 5020, $code('400'), $code('356'), 'NOR', 'HOT'], ['tv', 'Playroom IPTV', 5021, null, null, null, null]] as [$kind, $name, $port, $charges, $minibar, $in, $out]) {
            if (! DB::table('pms_pbx_interfaces')->where('property_id', $propertyId)->where('kind', $kind)->exists()) {
                DB::table('pms_pbx_interfaces')->insert(['property_id' => $propertyId, 'kind' => $kind, 'name' => $name, 'protocol' => 'fias', 'mode' => 'server',
                    'host' => '0.0.0.0', 'port' => $port, 'transaction_code_id' => $charges, 'minibar_transaction_code_id' => $minibar,
                    'checkin_right' => $in, 'checkout_right' => $out, 'send_names' => true, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        // Zamanlanmış görevler: Fidelio Scheduled tasks listesinin karşılığı (bir kez eklenir; sonra ekrandan yönetilir).
        // E-posta görevleri kapalı başlar (sunucuda SMTP ayarı yapılınca açılır); kapanış sonrası dosya görevleri açık.
        if (! DB::table('pms_settings')->where('property_id', $propertyId)->where('key', 'scheduled_tasks.seeded')->exists()) {
            $task = fn (string $name, string $report, array $extra) => DB::table('pms_scheduled_tasks')->insert(array_merge(['property_id' => $propertyId, 'name' => $name,
                'report' => $report, 'date_mode' => 'business_date', 'format' => 'excel', 'destination' => 'email', 'recipients' => 'v8report@rockshotel.com',
                'file_name' => strtolower(str_replace(' ', '-', $name)), 'rhythm' => 'daily', 'is_active' => false, 'created_at' => now(), 'updated_at' => now()], $extra));
            foreach (['08:00', '12:00', '16:00', '23:59'] as $time) {
                $task('C4401-freerooms-'.str_replace(':', '', $time), 'free_rooms', ['run_time' => $time, 'date_mode' => 'today', 'range_days' => 14]);
            }
            $task('P4001-inhouse-0800', 'in_house', ['run_time' => '08:00']);
            foreach ([['C4504 Payment journal', 'cashier'], ['C4506 Cancellations', 'cancellations'], ['C4514 City ledger', 'open_balances'],
                ['C4700 Trial balance', 'department_totals'], ['C8900 NA 1st page', 'manager'], ['P4001 Guest in house', 'in_house'], ['P4002 Arrivals', 'arrivals'],
                ['P4520 Revenue', 'daily_revenue'], ['P4706 Manager report', 'manager'], ['P4707 Nationality statistic', 'nationality']] as [$name, $report]) {
                $task($name, $report, ['rhythm' => 'after_audit', 'date_mode' => 'closed_day', 'destination' => 'file', 'recipients' => null, 'format' => 'both', 'is_active' => true]);
            }
            DB::table('pms_settings')->insert(['property_id' => $propertyId, 'key' => 'scheduled_tasks.seeded', 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
        }

        ArrangementCodes::infer($propertyId);   // boş arrangement kodları: konaklama ACC, diğer gelir EXT, ödemeler türüne göre (ödeme türleri atandıktan sonra)

        // OOO / OOS sebepleri: Fidelio "Room Status Reason" listesi (tür OOO / OOS ayrıca seçilir). Yalnız eksikler eklenir;
        // Ayarlar → Kod tabloları → Sebep kodlarından değiştirilir. Eski "OOO / OOS" sebepleri türün tekrarıydı: adları değiştirilmediyse pasif yapılır.
        foreach ([['AMP', 'Elektrik/Ampuller'], ['SIG', 'Elektrik/Odaici Sigortalar'], ['KAB', 'Elektrik/Kablolama'], ['KEY', 'Elektrik/Anahtar'],
            ['KLI', 'Isitma/Klima problemi'], ['SKG', 'Isitma/Sicaksu Klima giris-cik'], ['KEP', 'Isitma/Klima Elektrik'], ['SWI', 'Isitma/Kapi Switchleri'],
            ['ORO', 'Oda ici Boya/Rotus'], ['OKO', 'Oda ici Boya/Kabarma'], ['OLE', 'Oda ici Boya/Leke'], ['AKA', 'Ahsap Dograma/Kapi'],
            ['APE', 'Ahsap Dograma/Pervas ve Kapi k'], ['AME', 'Ahsap Dograma/Mentese'], ['SSG', 'Sicak Su/Kasan boylerinden su'],
            ['SSP', 'Sicak Su/Sirkulesyon Pompalari'], ['SBA', 'Sicak Su/Bataryalar'], ['SAH', 'Soguk Su/Ana Hidrofor'], ['BAT', 'Soguk Su/Bataryalar'],
            ['KAP', 'Klozet/Kapalar'], ['REZ', 'Klozet/Rezavour'], ['RES', 'Klozet/Rezavour Su'], ['HAV', 'Banyo Aks/Havluluk'],
            ['PAR', 'Banyo Aks/Paradus ayarlari'], ['DEV', 'Banyo Aks/Devayna'], ['AYN', 'Banyo Aks/Ayna'], ['HAT', 'Telefon/Hat problemi'],
            ['TEL', 'Telefon/Cihaz Problemi'], ['JAN', 'Jaluzi/Anahtar'], ['JIP', 'Jaluzi/Ip'], ['JMO', 'Jaluzi/Motor'], ['MIS', 'Minibar/Sogutma'],
            ['MID', 'Minibar/Dolap'], ['JEM', 'Jaccuzi/elektrik Motor'], ['JSW', 'Jaccuzi/Switchler'], ['KUS', 'Kapi Ustu Spot'], ['MPN', 'Maymun Pano'],
            ['BFK', 'Balkon Ferforje Koltuk Seti'], ['TVK', 'TV - Kumanda'], ['KPM', 'Koltuk/Puf/Minder'], ['ZBK', 'Zebra Koltuk'], ['OEH', 'Diger']] as [$code, $name]) {
            if (! DB::table('pms_reason_codes')->where('property_id', $propertyId)->where('category', 'room_status')->where('code', $code)->exists()) {
                DB::table('pms_reason_codes')->insert(['property_id' => $propertyId, 'category' => 'room_status', 'code' => $code, 'name' => $name,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        if (! $legacyFixed) {
            DB::table('pms_reason_codes')->where('property_id', $propertyId)->where('category', 'room_status')
                ->where(fn ($q) => $q->where(fn ($w) => $w->where('code', 'OOO')->where('name', 'Out of Order'))->orWhere(fn ($w) => $w->where('code', 'OOS')->where('name', 'Out of Service')))
                ->update(['is_active' => false, 'updated_at' => now()]);
            DB::table('pms_settings')->insert(['property_id' => $propertyId, 'key' => 'reference.legacy_fixes', 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
        }

        // Yetkiler ve sistem yöneticisi rolü. Yalnız bu çalıştırmada sisteme eklenen yetki rollere verilir ($newPermissions).
        $permissionsBefore = DB::table('pms_permissions')->pluck('code')->all();
        foreach ([['setup.outlets', 'Outlet tanımları', 'setup'], ['setup.transaction_codes', 'Departman kodları', 'setup'],
            ['reservations.view', 'Rezervasyon Navigatörü', 'reservations'], ['reservations.checkin', 'Giriş (check-in)', 'reservations'],
            ['reservations.edit', 'Rezervasyon açma ve düzenleme', 'reservations'], ['reservations.checkout', 'Çıkış (check-out)', 'reservations'],
            ['cashiering.billing', 'Folyo görüntüleme', 'cashiering'], ['cashiering.post', 'Kayıt, ödeme ve transfer', 'cashiering'],
            ['cashiering.reverse', 'Düzeltme (ters kayıt)', 'cashiering'],
            ['night_audit.view', 'Gece kapanışı ekranı', 'night_audit'], ['night_audit.run', 'Gece kapanışını çalıştırma', 'night_audit'],
            ['night_audit.override', 'Gece kapanışı kontrollerini amir onayıyla geçme', 'night_audit'],
            ['housekeeping.view', 'Kat hizmetleri ekranı', 'housekeeping'], ['housekeeping.status', 'Oda durumu değiştirme', 'housekeeping'],
            ['housekeeping.outage', 'Arızalı / hizmet dışı oda (OOO/OOS)', 'housekeeping'],
            ['setup.users', 'Kullanıcılar ve roller', 'setup'], ['cashiering.accounts', 'Rezervasyonsuz hesap (PM hesabı) açma', 'cashiering'], ['setup.options', 'Rezervasyon seçenekleri', 'setup'], ['setup.exchange_rates', 'Döviz kurları', 'setup'], ['setup.rates', 'Fiyat kodları', 'setup'], ['front_office.lost_found', 'Kayıp eşya (Lost & Found)', 'front_office'], ['profiles.view', 'Profil görüntüleme', 'profiles'], ['profiles.edit', 'Profil açma ve düzenleme', 'profiles'], ['cashiering.shifts', 'Bütün kasiyerlerin vardiyaları', 'cashiering'], ['front_office.requests', 'Misafir istekleri ve şikâyetler', 'front_office'], ['reservations.overbooking', 'Overbooking sınırı ve sınır üstü kayıt', 'reservations'], ['setup.audit', 'Değişiklik kaydı', 'setup'], ['reports.front_office', 'Raporlar: ön büro ve fiyat', 'reports'], ['reports.housekeeping', 'Raporlar: odalar ve kat hizmetleri', 'reports'], ['reports.occupancy', 'Raporlar: doluluk ve yönetim', 'reports'], ['reports.finance', 'Raporlar: finans', 'reports'], ['setup.rooms', 'Oda tipleri ve odalar', 'setup'], ['setup.interfaces', 'Arayüzler (santral)', 'setup'], ['cashiering.ar', 'Cari hesaplar (A/R)', 'cashiering']] as [$code, $name, $group]) {
            $this->ensure('pms_permissions', ['code' => $code], ['name' => $name, 'group' => $group]);
        }
        $newPermissions = array_flip(array_diff(DB::table('pms_permissions')->pluck('code')->all(), $permissionsBefore));
        $adminCreated = $this->ensure('pms_roles', ['code' => 'admin'], ['name' => 'Sistem yöneticisi']);
        $adminRole = (int) DB::table('pms_roles')->where('code', 'admin')->value('id');
        foreach (DB::table('pms_permissions')->pluck('id', 'code') as $permissionCode => $permissionId) {
            if ($adminCreated || isset($newPermissions[$permissionCode])) {
                DB::table('pms_role_permissions')->insertOrIgnore(['role_id' => $adminRole, 'permission_id' => $permissionId]);
            }
        }

        // Fidelio "User Groups" → roller. Yetkiler görev tanımına göre BAŞLANGIÇ ÖNERİSİDİR; rol ekranından değiştirilebilir.
        // Rol yalnız ilk açıldığında bu yetkileri alır; var olan rolün adı ve yetkileri ekrandan yönetilir.
        $front = ['reservations.view', 'reservations.edit', 'reservations.checkin', 'reservations.checkout', 'cashiering.billing', 'cashiering.post',
            'housekeeping.view', 'housekeeping.status'];
        $all = DB::table('pms_permissions')->pluck('code')->all();
        $groups = [
            'SUP' => ['Supervisor', $all], 'IT1' => ['IT Manager', $all],
            'FOM' => ['Front Office Manager', array_merge($front, ['cashiering.reverse', 'night_audit.view', 'night_audit.run', 'night_audit.override', 'setup.outlets', 'setup.transaction_codes'])],
            'FOS' => ['Front Office Supervisor', array_merge($front, ['cashiering.reverse', 'night_audit.view', 'night_audit.run', 'night_audit.override'])],
            'FOA' => ['Front Office Agent', $front], 'FOG' => ['Front Office Guest Relations', ['reservations.view', 'reservations.edit']],
            'HKS' => ['Housekeeping Supervisor', ['reservations.view', 'housekeeping.view', 'housekeeping.status', 'housekeeping.outage']],
            // Tablet kullanıcıları: girişte doğrudan kat hizmetleri tablet ekranı açılır (rezervasyon yetkisi yok)
            'HKT' => ['Housekeeping Floor Supervisor (tablet)', ['housekeeping.view', 'housekeeping.status', 'housekeeping.outage', 'front_office.requests']],
            'HKA' => ['Housekeeping Attendant (tablet)', ['housekeeping.view', 'housekeeping.status', 'front_office.requests']], 'REA' => ['Reservations Agent', ['reservations.view', 'reservations.edit']],
            'RPT' => ['Reports Access Only', ['reservations.view', 'night_audit.view']], 'GMH' => ['Management', ['reservations.view', 'cashiering.billing', 'night_audit.view']],
            'SLM' => ['Sales Manager', ['reservations.view', 'reservations.edit']],
            'ACC' => ['Accounting', ['reservations.view', 'cashiering.billing', 'cashiering.post', 'cashiering.reverse', 'night_audit.view', 'setup.transaction_codes']],
            'AUD' => ['Night Auditor', array_merge($front, ['cashiering.reverse', 'night_audit.view', 'night_audit.run', 'night_audit.override'])],
            'IFC' => ['Fidelio Interface Group', []], 'SPA' => ['Spa Reception', ['reservations.view', 'cashiering.billing', 'cashiering.post']],
        ];
        $permissionIds = DB::table('pms_permissions')->pluck('id', 'code');
        // Rezervasyonsuz hesap grupları (Fidelio Financial Account Groups) — diğer gruplar otelden gelince eklenecek
        $this->ensure('pms_folio_groups', ['property_id' => $propertyId, 'code' => 'PM'], ['name' => 'PM Accounts']);
        foreach ($groups as $code => [$name, $permissions]) {
            $created = $this->ensure('pms_roles', ['code' => $code], ['name' => $name]);
            $roleId = (int) DB::table('pms_roles')->where('code', $code)->value('id');
            if ($created) {
                foreach (array_unique($permissions) as $permission) {
                    DB::table('pms_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionIds[$permission]]);
                }
            }
        }
        // Sonradan eklenen yetkiler: yalnız yetki sisteme ilk kez eklendiğinde rollere verilir (ilk kurulumda hepsi yeni).
        // Otelin rolden kaldırdığı yetki sonraki güncellemede geri gelmez.
        $grant = function (string $permission, array $roles) use ($newPermissions, $permissionIds) {
            if (! isset($newPermissions[$permission])) {
                return;
            }
            foreach (DB::table('pms_roles')->whereIn('code', $roles)->pluck('id') as $roleId) {
                DB::table('pms_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionIds[$permission]]);
            }
        };
        // Kullanıcı ve rol yönetimi: Supervisor ve IT Manager (sonradan eklenen yetki; mevcut rollere de verilir)
        $grant('setup.users', ['SUP', 'IT1']);
        $grant('setup.interfaces', ['SUP', 'IT1']);
        $grant('cashiering.ar', ['SUP', 'IT1', 'ACC', 'FOM', 'AUD', 'GMH']);
        $grant('setup.options', ['SUP', 'IT1', 'FOM']);
        $grant('setup.rates', ['SUP', 'IT1', 'FOM', 'SLM']);
        $grant('setup.exchange_rates', ['SUP', 'IT1', 'FOM', 'ACC', 'AUD']);
        $grant('front_office.lost_found', ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'FOG', 'AUD', 'HKS']);
        $grant('cashiering.shifts', ['SUP', 'IT1', 'FOM', 'FOS', 'ACC', 'AUD']);
        $grant('setup.audit', ['SUP', 'IT1', 'FOM', 'ACC', 'GMH']);
        $grant('setup.rooms', ['SUP', 'IT1', 'FOM']);
        // Raporlar: grup başına yetki (sonradan eklendi; mevcut rollere de verilir)
        foreach (['reports.front_office' => ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'FOG', 'REA', 'SLM', 'RPT', 'GMH', 'ACC', 'AUD'],
            // SORU-34, Varsayılan (Suite8): kat hizmetleri kullanıcıları (amir, kat amiri tablet, oda görevlisi) yalnız HK rapor grubunu görür
            'reports.housekeeping' => ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'HKS', 'HKT', 'HKA', 'RPT', 'GMH', 'AUD'],
            'reports.occupancy' => ['SUP', 'IT1', 'FOM', 'FOS', 'REA', 'SLM', 'RPT', 'GMH', 'ACC', 'AUD'],
            'reports.finance' => ['SUP', 'IT1', 'FOM', 'RPT', 'GMH', 'ACC', 'AUD']] as $permission => $roles) {
            $grant($permission, $roles);
        }
        $grant('reservations.overbooking', ['SUP', 'IT1', 'FOM', 'FOS', 'REA']);
        $grant('front_office.requests', ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'FOG', 'AUD', 'HKS', 'GMH', 'REA', 'SPA']);
        foreach (['profiles.view' => ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'FOG', 'REA', 'SLM', 'GMH', 'ACC', 'AUD', 'SPA'],
            'profiles.edit' => ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'FOG', 'REA', 'SLM']] as $permission => $roles) {
            $grant($permission, $roles);
        }
        // Kayıp eşya grupları ve ortak alanlar (başlangıç listesi; otel değiştirebilir)
        // Kayıp eşya grupları: Fidelio Lost & Found → Groups (saklama 180 gün)
        foreach ([['UND', 'Underwear'], ['WAT', 'Watch'], ['RIN', 'Ring'], ['CLO', 'Cloth (in general)'], ['SHO', 'Shoes'], ['COS', 'Cosmetic articles'],
            ['MON', 'Money'], ['KEY', 'Keys'], ['PHC', 'Phone Charger'], ['OTH', 'Other']] as [$code, $name]) {
            DB::table('pms_reason_codes')->insertOrIgnore(['property_id' => $propertyId, 'category' => 'lost_found_group', 'code' => $code, 'name' => $name,
                'keep_days' => 180, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        // Kayıp eşya hareket kategorileri: Fidelio Lost & Found → Action Categories
        foreach ([['CLA', 'Item claimed as lost', 1, 0, 0], ['SEA', 'HSK searched for Item', 1, 0, 0], ['FAT', 'Found by Room Attendant', 0, 1, 0],
            ['FAS', 'Found by HSK Assistant', 0, 1, 0], ['FGU', 'Found by other Guest', 0, 1, 0], ['MAI', 'Guest informed by Mail', 0, 0, 1],
            ['LET', 'Guest informed by Letter', 0, 0, 1], ['TEL', 'Guest informed by Telephone', 0, 0, 1], ['SEN', 'Item sent to Guest', 0, 0, 1]] as $i => [$code, $name, $lost, $found, $both]) {
            DB::table('pms_lost_found_categories')->insertOrIgnore(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'for_lost' => (bool) $lost,
                'for_found' => (bool) $found, 'for_both' => (bool) $both, 'sort' => $i + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([['public_place', [['LOBBY', 'Lobi / Lobby'], ['REST', 'Restoran / Restaurant'], ['BAR', 'Bar'], ['POOL', 'Havuz / Pool'], ['CASINO', 'Casino'],
            ['SPA', 'Spa'], ['GYM', 'Spor salonu / Gym'], ['BEACH', 'Plaj / Beach'], ['PARK', 'Otopark / Parking'], ['CONF', 'Toplantı salonu / Meeting room']]],
            ['room_move', [['GUEST', 'Misafir isteği / Guest request'], ['UPG', 'Upgrade'], ['MAINT', 'Arıza / Maintenance'], ['NOISE', 'Gürültü / Noise'],
                ['HOTEL', 'Otel kararı / Hotel decision'], ['OTHER', 'Diğer / Other']]],
            // İptal sebepleri: Fidelio Cancellation & Reinstate Reasons
            ['cancellation', [['HEA', 'Health Problems'], ['WEA', 'Weather Conditions'], ['HOU', 'House Full'], ['NOT', 'Not confirmed'], ['NO', 'No reason given'],
                ['TRA', 'Travel Cancelled'], ['CON', 'Contract Cancelled'], ['WCC', 'Cancellation via WebConnect']]]] as [$category, $items]) {
            foreach ($items as [$code, $name]) {
                DB::table('pms_reason_codes')->insertOrIgnore(['property_id' => $propertyId, 'category' => $category, 'code' => $code, 'name' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // PM hesabı açma: ön büro yönetimi, gece müdürü ve muhasebe
        $grant('cashiering.accounts', ['SUP', 'IT1', 'FOM', 'FOS', 'AUD', 'ACC']);

        // Fidelio "Tax Details" (Rocks Hotel&Casino, Girne). Oran formülden alınır; Fidelio'daki ad bazı satırlarda formülle
        // uyuşmuyor (ör. "VAT 18 %" formülü x*(5/100)) — hesap formülle yapıldığı için formül esas, eski ad legacy_name'de saklanır.
        // [kod, oran, sıra, Fidelio adı, Fidelio departmanı, sıfır kaydet]
        foreach ([
            ['VAT0', 0, 3, 'VAT 0 %', 'VAT 0 %', true], ['VAT1', 1, 5, 'VAT 1 %', 'VAT 1 %', false], ['VAT5', 5, 1, 'VAT 18 %', 'VAT 5 %', false],
            ['VAT20', 20, null, 'VAT 20 %', 'VAT 20 %', false], ['VAT10', 10, 2, 'VAT 26 %', 'VAT 10 %', false], ['VAT16', 16, 4, 'VAT 8 %', 'VAT 16 %', false],
        ] as [$code, $rate, $sort, $legacyName, $department, $postZero]) {
            if (! DB::table('pms_taxes')->where('property_id', $propertyId)->where('code', $code)->exists()) {
                DB::table('pms_taxes')->insert([
                    'property_id' => $propertyId, 'code' => $code, 'name' => "KDV %{$rate}", 'calc_type' => 'percent', 'rate' => $rate,
                    'is_inclusive' => true, 'valid_from' => '2001-01-01', 'source' => 'fidelio', 'sort' => $sort, 'print_separately' => false,
                    'post_zero' => $postZero, 'legacy_name' => $legacyName, 'legacy_department' => $department, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        // Departman kodu → vergi. Fidelio'da her kodun penceresinde tarihli vergi var (ör. 100 Room, 107 Room Supplement:
        // "1.01.2001 – … VAT 5 %"). Kodların tamamı tek tek alınamadığı için otelin kararıyla: bütün gelir kodları %5;
        // adında oran yazan kodlar ("Others %0", "Others %16", "Others %20") o oranla. Spa, kuaför ve çamaşırhane kodları da %5
        // verildi, teyit edilecek (docs/fidelio/eslesme.md). Çamaşırhane ve transfer P4556 raporundan %16. Gelir dışı kodlar (ödeme, paid-out, iç, depozito, kur farkı) vergisizdir.
        // Daha önce vergisi bağlanmış koda dokunulmaz (ekrandan yapılan değişiklik korunur).
        $taxIds = DB::table('pms_taxes')->where('property_id', $propertyId)->whereNull('valid_to')->pluck('id', 'code');
        // Fidelio raporu P4556 "Department code totals … with tax group" (25.11.2026): 510 Laundry ve 520 Transfer → VAT 16 %.
        $byName = ['552' => 'VAT16', '553' => 'VAT16', '554' => 'VAT16', '555' => 'VAT20', '556' => 'VAT20', '557' => 'VAT20',
            '580' => 'VAT0', '581' => 'VAT0', '582' => 'VAT0',
            '510' => 'VAT16', '511' => 'VAT16', '512' => 'VAT16', '520' => 'VAT16', '521' => 'VAT16', '522' => 'VAT16'];
        $untaxed = ['550', '551', '880'];   // kur farkı
        $linked = DB::table('pms_transaction_code_taxes')->pluck('transaction_code_id')->all();
        $revenue = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('type', 'revenue')->whereIn('id', $newCodeIds)
            ->whereNotIn('code', $untaxed)->whereNotIn('id', $linked)->get(['id', 'code']);
        foreach ($revenue as $code) {
            DB::table('pms_transaction_code_taxes')->insert([
                'transaction_code_id' => $code->id, 'tax_id' => $taxIds[$byName[$code->code] ?? 'VAT5'], 'sequence' => 1, 'calc_base' => 'net',
                'valid_from' => '2001-01-01',   // Fidelio: "1.01.2001 – …"
            ]);
        }

        // Fidelio "Adjustment Dept": asıl kodun düzeltme kodu = ona bağlı ilk "DISC" (DIS kategorili) indirim kodu (100 → 102, 107 → 108).
        foreach (DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('is_discount', true)
            ->whereNotNull('discount_of_transaction_code_id')->whereIn('id', $newCodeIds)->orderByRaw('CAST(code AS UNSIGNED)')->get(['id', 'category', 'name', 'discount_of_transaction_code_id']) as $discount) {
            if (! str_starts_with(strtoupper($discount->name), 'REB') && ! str_contains(strtoupper($discount->name), 'REB.')) {
                DB::table('pms_transaction_codes')->where('id', $discount->discount_of_transaction_code_id)->whereNull('adjustment_transaction_code_id')
                    ->update(['adjustment_transaction_code_id' => $discount->id]);
            }
        }

        DB::table('pms_properties')->where('id', $propertyId)->whereNull('exchange_diff_transaction_code_id')->update([
            'exchange_diff_transaction_code_id' => DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('code', '550')->value('id'),
        ]);

        $this->call(ModuleDefaultsSeeder::class);
    }
}
