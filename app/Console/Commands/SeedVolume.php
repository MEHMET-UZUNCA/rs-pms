<?php

namespace App\Console\Commands;

use App\Domain\Core\Services\TaxCalculator;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Rates\Services\AvailabilityService;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * GELİŞTİRME ARACI — otel ölçeğinde hacim verisi (gece kapanışı / rapor / istatistik performans ölçümü). Ayrı, boş bir veritabanında
 * `php artisan migrate:fresh --seed` sonrası çalıştırılır: oda sayısı --rooms'a tamamlanır (eksik odalar "V001"…), --in-house oda bugün dolu,
 * --days günlük geçmiş (çıkış yapmış konaklamalar, oda / kahvaltı / F&B / minibar kayıtları, ödeme ya da cari hesaba aktarım, A/R faturaları
 * ve tahsilatları, iptaller), gelecek rezervasyonlar ve bugünkü gelişler; geçmiş günlerin toplam / oda tipi istatistiği, gelir ve defter
 * bakiyesi. Boyut istatistikleri (market, kaynak …) bilerek yazılmaz: `pms:statistics-backfill` ölçülür.
 *
 * Toplu ekleme ile yazılır (servisler çağrılmaz); misafirler ve tutarlar uydurmadır. APP_ENV=production'da çalışmaz.
 */
class SeedVolume extends Command
{
    protected $signature = 'pms:seed-volume
        {--rooms=300 : Toplam oda (eksikler eklenir)}
        {--in-house=250 : Bugün dolu oda}
        {--days=365 : Geçmiş gün sayısı}
        {--future=1500 : Gelecek rezervasyon sayısı (90 gün)}
        {--arrivals=20 : Bugün gelecek (girişi yapılmamış) rezervasyon}
        {--date= : İş günü (boşsa dün)}
        {--seed=42 : Rastgele sayı tohumu}';

    protected $description = 'Geliştirme: otel ölçeğinde hacim verisi (performans ölçümü); canlıda çalışmaz';

    private const CHUNK = 1000;

    /** @var array<string, list<array<string, mixed>>> */
    private array $buffer = [];

    /** @var array<string, int> */
    private array $ids = [];

    /** @var array<int, int> gece id => oda ücreti kaydı id */
    private array $nightPosting = [];

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('pms:seed-volume canlı sistemde (APP_ENV=production) çalışmaz.');

            return self::FAILURE;
        }
        $property = DB::table('pms_properties')->where('code', 'RCK')->first();
        if (! $property) {
            $this->error('Önce: php artisan migrate:fresh --seed (Rocks Hotel tanımları).');

            return self::FAILURE;
        }
        if (DB::table('pms_reservations')->where('legacy_system', 'volume')->exists()) {
            $this->error('Bu veritabanına hacim verisi zaten yüklenmiş; boş bir veritabanında migrate:fresh --seed ile yeniden başlayın.');

            return self::FAILURE;
        }
        mt_srand((int) $this->option('seed'));
        $started = microtime(true);
        $p = (int) $property->id;
        // iş günü: --date ya da dün (bugün gece kapanışı çalıştırılabilsin)
        $bd = $this->option('date') ? CarbonImmutable::parse((string) $this->option('date')) : CarbonImmutable::yesterday();
        if ($bd->gt(CarbonImmutable::today())) {
            $this->error('İş günü bugünden ileride olamaz.');

            return self::FAILURE;
        }
        DB::table('pms_properties')->where('id', $p)->update(['current_business_date' => $bd->toDateString()]);
        $days = max(1, (int) $this->option('days'));
        $start = $bd->subDays($days);
        $now = now()->toDateTimeString();

        foreach (['pms_profiles', 'pms_reservations', 'pms_reservation_nights', 'pms_folios', 'pms_postings', 'pms_ar_accounts', 'pms_ar_invoices',
            'pms_ar_payments', 'pms_ar_allocations', 'pms_reservation_status_logs'] as $table) {
            $this->ids[$table] = (int) DB::table($table)->max('id') + 1;
        }

        // Kodlar (Rocks Hotel tanımları)
        $id = fn (string $table, string $code) => (int) DB::table($table)->where('property_id', $p)->where('code', $code)->value('id');
        $resType = $id('pms_reservation_types', 'GTD') ?: (int) DB::table('pms_reservation_types')->where('property_id', $p)->value('id');
        $segments = array_values(array_filter([$id('pms_market_segments', 'IND'), $id('pms_market_segments', 'AGI'), $id('pms_market_segments', 'COG'),
            $id('pms_market_segments', 'FOI'), $id('pms_market_segments', 'WLK')]));
        $sources = DB::table('pms_source_codes')->where('property_id', $p)->limit(4)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $rates = array_values(array_filter([$id('pms_rate_codes', '27IND'), $id('pms_rate_codes', '27AGY'), $id('pms_rate_codes', '27BOOKING'), $id('pms_rate_codes', '27PRO')]));
        $codes = TransactionCode::query()->where('property_id', $p)->whereIn('code', ['100', '110', '320', '321', '330', '340', '350', '900', '910', '903'])->get()->keyBy('code');
        foreach (['100', '110', '320', '900', '910', '903'] as $required) {
            if (! isset($codes[$required])) {
                $this->error("Departman kodu {$required} yok (Rocks Hotel tanımları yüklenmemiş).");

                return self::FAILURE;
            }
        }
        if (! $resType || ! $segments || ! $sources || ! $rates) {
            $this->error('Rezervasyon tipi / market / kaynak / fiyat kodu tanımları eksik.');

            return self::FAILURE;
        }
        $taxes = app(TaxCalculator::class);
        $netRatio = $codes->map(fn ($c) => in_array($c->type, ['payment', 'deposit'], true) ? 1.0 : (float) $taxes->split($c, 1000, $bd)['net'] / 1000)->all();
        $buckets = $codes->map(fn ($c) => $c->revenue_bucket)->all();
        $fnbCodes = array_values(array_intersect(['320', '321', '330', '340'], $codes->keys()->all()));

        // Odalar
        $types = DB::table('pms_room_types')->where('property_id', $p)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $floors = DB::table('pms_floors')->where('property_id', $p)->pluck('id')->all();
        $existing = DB::table('pms_rooms')->where('property_id', $p)->where('is_pseudo', false)->where('is_active', true)->count();
        for ($i = 1; $existing + $i <= (int) $this->option('rooms'); $i++) {
            $this->add('pms_rooms', ['property_id' => $p, 'room_type_id' => $types[$i % count($types)], 'floor_id' => $floors ? $floors[$i % count($floors)] : null,
                'number' => 'V'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'max_occupancy' => 3, 'fo_status' => 'vacant', 'hk_status' => 'clean',
                'service_status' => 'in_service', 'is_active' => true, 'sort' => 1000 + $i, 'created_at' => $now, 'updated_at' => $now]);
        }
        $this->flush('pms_rooms');
        $rooms = DB::table('pms_rooms')->where('property_id', $p)->where('is_pseudo', false)->where('is_active', true)->orderBy('id')->get(['id', 'room_type_id'])->all();
        $this->info(count($rooms).' oda');

        // Profiller: firma, acente (cari hesaplı), misafir
        $companies = $agents = $guests = [];
        foreach (['company' => 40, 'travel_agent' => 20] as $type => $count) {
            for ($i = 1; $i <= $count; $i++) {
                $pid = $this->add('pms_profiles', ['property_id' => $p, 'type' => $type, 'company_name' => ucfirst($type)." V{$i}", 'display_name' => ucfirst($type)." V{$i}",
                    'legacy_system' => 'volume', 'created_at' => $now, 'updated_at' => $now]);
                $type === 'company' ? $companies[] = $pid : $agents[] = $pid;
            }
        }
        $nations = ['TR', 'TR', 'TR', 'GB', 'DE', 'RU', 'IL', 'IR', 'UA', 'NL', 'SE', 'FR'];
        for ($i = 1; $i <= 12000; $i++) {
            $guests[] = $this->add('pms_profiles', ['property_id' => $p, 'type' => 'individual', 'last_name' => "Misafir{$i}", 'first_name' => 'Hacim',
                'display_name' => "Misafir{$i}, Hacim", 'nationality_code' => $nations[mt_rand(0, count($nations) - 1)], 'legacy_system' => 'volume',
                'created_at' => $now, 'updated_at' => $now]);
        }
        $this->flush('pms_profiles');
        $arAccount = [];
        foreach (array_merge($companies, $agents) as $n => $pid) {
            $arAccount[$pid] = $this->add('pms_ar_accounts', ['property_id' => $p, 'account_number' => 'V'.str_pad((string) ($n + 1), 4, '0', STR_PAD_LEFT), 'profile_id' => $pid,
                'name' => 'Hacim cari '.($n + 1), 'payment_terms_days' => 30, 'currency_code' => $property->base_currency, 'created_at' => $now, 'updated_at' => $now]);
        }
        $this->flush('pms_ar_accounts');

        // İstatistik birikimi
        $stats = [];   // gün => [sold, adults, children, arrivals, departures, room_net, room_gross, buckets…]
        $typeStats = [];   // gün => tip => [sold, adults, children, net, gross]
        $revenue = [];   // gün => kod id => [count, net, tax, gross]

        // Konaklamalar: oda başına art arda; --in-house oda bugün dolu
        $inHouse = min((int) $this->option('in-house'), count($rooms));
        $occupiedRooms = [];
        foreach ($rooms as $index => $room) {
            $final = null;
            if ($index < $inHouse) {
                $final = [$bd->subDays(mt_rand(0, 6)), $bd->addDays(mt_rand(1, 6))];
            }
            $limit = $final ? $final[0] : $bd;
            $day = $start->addDays(mt_rand(0, 3));
            while ($day->lt($limit)) {
                $arrival = $day;
                $departure = $arrival->addDays($this->stayLength());
                if ($departure->gt($limit)) {
                    $departure = $limit;
                }
                $this->stay($p, $room, $arrival, $departure, $bd, false, compact('resType', 'segments', 'sources', 'rates', 'codes', 'netRatio', 'buckets',
                    'fnbCodes', 'guests', 'companies', 'agents', 'arAccount', 'now'), $stats, $typeStats, $revenue);
                $day = $departure->addDays(mt_rand(0, 9) < 3 ? mt_rand(1, 2) : 0);
            }
            if ($final) {
                $occupiedRooms[$room->id] = $this->stay($p, $room, $final[0], $final[1], $bd, true, compact('resType', 'segments', 'sources', 'rates', 'codes',
                    'netRatio', 'buckets', 'fnbCodes', 'guests', 'companies', 'agents', 'arAccount', 'now'), $stats, $typeStats, $revenue);
            }
            if ($index % 50 === 49) {
                $this->line(($index + 1).' oda geçmişi yazıldı');
            }
        }

        // Gelecek rezervasyonlar ve bugünkü gelişler (odasız, folyolu)
        $future = (int) $this->option('future');
        $arrivalsToday = (int) $this->option('arrivals');
        for ($i = 0; $i < $future + $arrivalsToday; $i++) {
            $arrival = $i < $arrivalsToday ? $bd : $bd->addDays(mt_rand(1, 90));
            $room = $rooms[mt_rand(0, count($rooms) - 1)];
            $this->booking($p, (int) $room->room_type_id, $arrival, $arrival->addDays($this->stayLength()), $resType, $segments, $sources, $rates, $guests, $now);
        }
        // İptaller (geçmiş, iptal günüyle)
        for ($i = 0; $i < (int) round($days * 3); $i++) {
            $arrival = $start->addDays(mt_rand(5, $days));
            $resId = $this->booking($p, $types[mt_rand(0, count($types) - 1)], $arrival, $arrival->addDays(2), $resType, $segments, $sources, $rates, $guests, $now, 'cancelled');
            $this->add('pms_reservation_status_logs', ['reservation_id' => $resId, 'from_status' => 'confirmed', 'to_status' => 'cancelled',
                'business_date' => $arrival->subDays(mt_rand(1, 5))->toDateString(), 'created_at' => $now]);
        }
        foreach (array_keys($this->buffer) as $table) {
            $this->flush($table);
        }
        // gecelerin oda ücreti kaydı (toplu), açık folyoların bakiyesi (kayıtların toplamı)
        foreach (array_chunk($this->nightPosting, 500, true) as $chunk) {
            $case = implode(' ', array_map(fn ($night, $posting) => 'WHEN '.(int) $night.' THEN '.(int) $posting, array_keys($chunk), $chunk));
            DB::update('UPDATE pms_reservation_nights SET posted_posting_id = CASE id '.$case.' END WHERE id IN ('.implode(',', array_map('intval', array_keys($chunk))).')');
        }
        DB::update("UPDATE pms_folios SET balance = COALESCE((SELECT SUM(p.amount) FROM pms_postings p WHERE p.folio_id = pms_folios.id), 0)
            WHERE status = 'open' AND property_id = ?", [$p]);
        foreach ($occupiedRooms as $roomId => $resId) {
            DB::table('pms_rooms')->where('id', $roomId)->update(['fo_status' => 'occupied', 'current_reservation_id' => $resId]);
        }

        // Geçmiş günlerin istatistiği, geliri, iş günleri
        $available = count($rooms);
        $roomsByType = collect($rooms)->countBy('room_type_id')->all();
        $typeCodes = DB::table('pms_room_types')->where('property_id', $p)->pluck('code', 'id')->all();
        $codeBucket = $codes->mapWithKeys(fn ($c) => [$c->id => $c->revenue_bucket])->all();
        for ($day = $start; $day->lt($bd); $day = $day->addDay()) {
            $d = $day->toDateString();
            $s = $stats[$d] ?? [];
            $sold = $s['sold'] ?? 0;
            $roomNet = round($s['room_net'] ?? 0, 2);
            $fnb = round(($s['food'] ?? 0) + ($s['beverage'] ?? 0), 2);
            $total = round($roomNet + ($s['breakfast'] ?? 0) + $fnb + ($s['minibar'] ?? 0), 2);
            $this->add('pms_daily_statistics', ['property_id' => $p, 'business_date' => $d, 'dimension' => 'total', 'dimension_key' => '',
                'rooms_available' => $available, 'rooms_sold' => $sold, 'beds_available' => $available * 2, 'adults' => $s['adults'] ?? 0, 'children' => $s['children'] ?? 0,
                'arrivals' => $s['arrivals'] ?? 0, 'departures' => $s['departures'] ?? 0, 'room_revenue' => $roomNet, 'room_revenue_gross' => round($s['room_gross'] ?? 0, 2),
                'breakfast_revenue' => round($s['breakfast'] ?? 0, 2), 'fnb_revenue' => $fnb, 'minibar_revenue' => round($s['minibar'] ?? 0, 2),
                'total_revenue' => $total, 'total_revenue_gross' => round($s['gross'] ?? 0, 2),
                'occupancy_pct' => round($sold / $available * 100, 2), 'adr' => $sold ? round($roomNet / $sold, 2) : 0, 'revpar' => round($roomNet / $available, 2),
                'created_at' => $now, 'updated_at' => $now]);
            foreach ($roomsByType as $typeId => $count) {
                $t = $typeStats[$d][$typeId] ?? [0, 0, 0, 0.0, 0.0];
                $this->add('pms_daily_statistics', ['property_id' => $p, 'business_date' => $d, 'dimension' => 'room_type',
                    'dimension_key' => (string) $typeCodes[$typeId], 'rooms_available' => $count, 'rooms_sold' => $t[0],
                    'adults' => $t[1], 'children' => $t[2], 'room_revenue' => round($t[3], 2), 'room_revenue_gross' => round($t[4], 2), 'total_revenue' => round($t[3], 2),
                    'occupancy_pct' => round($t[0] / $count * 100, 2), 'adr' => $t[0] ? round($t[3] / $t[0], 2) : 0, 'revpar' => round($t[3] / $count, 2),
                    'created_at' => $now, 'updated_at' => $now]);
            }
            foreach ($revenue[$d] ?? [] as $codeId => [$count, $net, $tax, $gross]) {
                if ($codeBucket[$codeId] ?? null) {
                    $this->add('pms_daily_revenue', ['property_id' => $p, 'business_date' => $d, 'transaction_code_id' => $codeId, 'postings_count' => $count,
                        'net_amount' => round($net, 2), 'tax_amount' => round($tax, 2), 'gross_amount' => round($gross, 2), 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            $this->add('pms_business_dates', ['property_id' => $p, 'business_date' => $d, 'status' => 'closed', 'closed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach (array_keys($this->buffer) as $table) {
            $this->flush($table);
        }
        DB::table('pms_business_dates')->updateOrInsert(['property_id' => $p, 'business_date' => $bd->toDateString()], ['status' => 'open', 'opened_at' => $now, 'updated_at' => $now]);

        $this->line('Defter bakiyeleri (pms:ledger-backfill) …');
        Artisan::call('pms:ledger-backfill', ['--property' => 'RCK']);
        $horizon = $bd->addDays(max(1, (int) GlobalSettings::value($p, 'night_audit', 'availability_forecast_days')));
        app(AvailabilityService::class)->rebuild($p, $bd, $horizon);

        $count = fn (string $t) => number_format(DB::table($t)->count(), 0, ',', '.');
        $this->table(['Tablo', 'Satır'], collect(['pms_rooms', 'pms_profiles', 'pms_reservations', 'pms_reservation_nights', 'pms_folios', 'pms_postings',
            'pms_ar_invoices', 'pms_ar_payments', 'pms_daily_statistics', 'pms_daily_revenue', 'pms_ledger_balances'])->map(fn ($t) => [$t, $count($t)])->all());
        $this->info(sprintf('Hacim verisi yüklendi (%.0f sn). İş günü %s; içeride %d oda.', microtime(true) - $started, $bd->format('d.m.Y'), count($occupiedRooms)));

        return self::SUCCESS;
    }

    private function stayLength(): int
    {
        return [1, 1, 2, 2, 2, 3, 3, 3, 4, 4, 5, 7][mt_rand(0, 11)];
    }

    /**
     * Bir konaklama: rezervasyon, folyo, geceler, geçmiş gecelerin kayıtları, çıkışta ödeme / cari aktarım. İçerideyse bugünden önceki
     * geceler yazılmış, bugün ve sonrası beklenen.
     *
     * @return int rezervasyon id
     */
    private function stay(int $p, object $room, CarbonImmutable $arrival, CarbonImmutable $departure, CarbonImmutable $bd, bool $inHouse, array $c,
        array &$stats, array &$typeStats, array &$revenue): int
    {
        $roll = mt_rand(1, 100);
        $company = $roll <= 25 ? $c['companies'][mt_rand(0, count($c['companies']) - 1)] : null;
        $agent = $roll > 25 && $roll <= 45 ? $c['agents'][mt_rand(0, count($c['agents']) - 1)] : null;
        $segment = $company ? ($c['segments'][2] ?? $c['segments'][0]) : ($agent ? ($c['segments'][1] ?? $c['segments'][0]) : $c['segments'][mt_rand(0, count($c['segments']) - 1)]);
        $rate = $c['rates'][$agent ? min(1, count($c['rates']) - 1) : mt_rand(0, count($c['rates']) - 1)];
        $adults = [1, 2, 2, 2, 3][mt_rand(0, 4)];
        $children = mt_rand(1, 10) === 1 ? 1 : 0;
        $price = (float) (mt_rand(36, 104) * 50) * ([1 => 0.8, 2 => 0.8, 3 => 0.9, 4 => 1.0, 5 => 1.1, 6 => 1.3, 7 => 1.5, 8 => 1.5, 9 => 1.2, 10 => 1.0, 11 => 0.85, 12 => 0.9][$arrival->month]);
        $price = round($price, 0);
        $breakfast = mt_rand(1, 10) <= 6;
        $nights = max(1, $arrival->diffInDays($departure));
        $resId = $this->ids['pms_reservations'];
        $folioId = $this->add('pms_folios', ['property_id' => $p, 'folio_number' => 'V'.$this->ids['pms_folios'], 'type' => 'guest', 'reservation_id' => $resId,
            'window' => 1, 'payee_profile_id' => null, 'currency_code' => 'TRY', 'status' => $inHouse ? 'open' : 'closed', 'balance' => 0,
            'opened_business_date' => $arrival->toDateString(), 'closed_business_date' => $inHouse ? null : $departure->toDateString(),
            'created_at' => $c['now'], 'updated_at' => $c['now']]);
        $this->add('pms_reservations', ['property_id' => $p, 'confirmation_number' => 'V'.$resId, 'status' => $inHouse ? 'in_house' : 'checked_out',
            'reservation_type_id' => $c['resType'], 'profile_id' => $c['guests'][mt_rand(0, count($c['guests']) - 1)], 'company_profile_id' => $company,
            'agent_profile_id' => $agent, 'arrival_date' => $arrival->toDateString(), 'departure_date' => $departure->toDateString(),
            'original_departure_date' => $departure->toDateString(), 'nights' => $nights, 'sale_date' => $arrival->subDays(mt_rand(1, 60))->toDateString(),
            'checked_in_at' => $arrival->setTime(15, 0)->toDateTimeString(), 'checked_out_at' => $inHouse ? null : $departure->setTime(11, 0)->toDateTimeString(),
            'check_in_business_date' => $arrival->toDateString(), 'check_out_business_date' => $inHouse ? null : $departure->toDateString(),
            'room_type_id' => $room->room_type_id, 'charge_room_type_id' => $room->room_type_id, 'room_id' => $room->id, 'adults' => $adults, 'children' => $children,
            'rate_code_id' => $rate, 'currency_code' => 'TRY', 'total_room_amount' => $price * $nights, 'market_segment_id' => $segment,
            'source_code_id' => $c['sources'][mt_rand(0, count($c['sources']) - 1)], 'legacy_system' => 'volume', 'created_at' => $c['now'], 'updated_at' => $c['now']]);

        $balance = 0.0;
        $post = function (string $day, string $code, float $amount, string $kind, string $source, ?int $nightId = null, ?string $stayDate = null) use ($p, $c, $folioId, $resId, $room, $segment, &$balance, &$stats, &$revenue) {
            $tc = $c['codes'][$code];
            $net = round($amount * $c['netRatio'][$code], 2);
            $id = $this->add('pms_postings', ['property_id' => $p, 'business_date' => $day, 'folio_id' => $folioId, 'reservation_id' => $resId, 'room_id' => $room->id,
                'transaction_code_id' => $tc->id, 'ledger' => 'guest', 'kind' => $kind, 'description' => $tc->name, 'quantity' => 1, 'unit_price' => $net,
                'gross_unit_price' => $amount, 'amount' => $amount, 'net_amount' => $net, 'tax_amount' => round($amount - $net, 2), 'stay_date' => $stayDate,
                'reservation_night_id' => $nightId, 'market_segment_id' => $segment, 'source' => $source, 'created_at' => $day.' 23:00:00']);
            $balance = round($balance + $amount, 2);
            if ($kind === 'charge') {
                $r = &$revenue[$day][$tc->id];
                $r = [($r[0] ?? 0) + 1, ($r[1] ?? 0) + $net, ($r[2] ?? 0) + $amount - $net, ($r[3] ?? 0) + $amount];
                $bucket = $c['buckets'][$code] ?? 'other';
                $stats[$day][$bucket === 'room' ? 'room_net' : $bucket] = ($stats[$day][$bucket === 'room' ? 'room_net' : $bucket] ?? 0) + $net;
                $stats[$day]['gross'] = ($stats[$day]['gross'] ?? 0) + $amount;
                if ($bucket === 'room') {
                    $stats[$day]['room_gross'] = ($stats[$day]['room_gross'] ?? 0) + $amount;
                }
            }

            return $id;
        };

        $a = $arrival->toDateString();
        $stats[$a]['arrivals'] = ($stats[$a]['arrivals'] ?? 0) + 1;
        for ($night = $arrival; $night->lt($departure); $night = $night->addDay()) {
            $d = $night->toDateString();
            $posted = $night->lt($bd);
            // gece önce (kayıtlar ona bağlı), oda ücreti kaydı sonra; gecenin posted_posting_id'si en sonda toplu yazılır
            $nightId = $this->add('pms_reservation_nights', ['reservation_id' => $resId, 'property_id' => $p, 'stay_date' => $d, 'room_type_id' => $room->room_type_id,
                'charge_room_type_id' => $room->room_type_id, 'room_id' => $room->id, 'rate_code_id' => $rate, 'adults' => $adults, 'children' => $children,
                'amount' => $price, 'net_amount' => round($price * $c['netRatio']['100'], 2), 'currency_code' => 'TRY', 'market_segment_id' => $segment,
                'status' => $posted ? 'posted' : 'expected', 'created_at' => $c['now']]);
            if ($posted) {
                $this->nightPosting[$nightId] = $post($d, '100', $price, 'charge', 'night_audit', $nightId, $d);
                $stats[$d]['sold'] = ($stats[$d]['sold'] ?? 0) + 1;
                $stats[$d]['adults'] = ($stats[$d]['adults'] ?? 0) + $adults;
                $stats[$d]['children'] = ($stats[$d]['children'] ?? 0) + $children;
                $t = &$typeStats[$d][$room->room_type_id];
                $t = [($t[0] ?? 0) + 1, ($t[1] ?? 0) + $adults, ($t[2] ?? 0) + $children, ($t[3] ?? 0) + round($price * $c['netRatio']['100'], 2), ($t[4] ?? 0) + $price];
                unset($t);
                if ($breakfast) {
                    $post($d, '110', 250.0 * $adults, 'charge', 'night_audit', $nightId, $d);
                }
                if (mt_rand(1, 100) <= 30 && $c['fnbCodes']) {
                    $post($d, $c['fnbCodes'][mt_rand(0, count($c['fnbCodes']) - 1)], (float) mt_rand(150, 900), 'charge', 'simphony');
                }
                if (mt_rand(1, 100) <= 8 && isset($c['codes']['350'])) {
                    $post($d, '350', (float) mt_rand(60, 400), 'charge', 'minibar');
                }
            }
        }

        if (! $inHouse) {
            $d = $departure->toDateString();
            $stats[$d]['departures'] = ($stats[$d]['departures'] ?? 0) + 1;
            $account = $company ?? $agent;
            if ($account && mt_rand(1, 10) <= 6) {   // cari hesaba aktarım (City Ledger)
                $amount = $balance;
                $post($d, '903', -$amount, 'payment', 'manual');
                $paid = $departure->lt($bd->subDays(45));
                $invoiceId = $this->add('pms_ar_invoices', ['property_id' => $p, 'ar_account_id' => $c['arAccount'][$account], 'folio_id' => $folioId, 'business_date' => $d,
                    'document_date' => $d, 'due_date' => $departure->addDays(30)->toDateString(), 'amount' => $amount, 'open_amount' => $paid ? 0 : $amount,
                    'currency_code' => 'TRY', 'status' => $paid ? 'paid' : 'open', 'reference' => 'V'.$resId, 'kind' => 'invoice', 'created_at' => $c['now'], 'updated_at' => $c['now']]);
                if ($paid) {
                    $payDay = $departure->addDays(mt_rand(15, 45))->toDateString();
                    $paymentId = $this->add('pms_ar_payments', ['property_id' => $p, 'ar_account_id' => $c['arAccount'][$account], 'business_date' => $payDay, 'payment_date' => $payDay,
                        'transaction_code_id' => $c['codes']['910']->id, 'amount' => $amount, 'unallocated_amount' => 0, 'currency_code' => 'TRY', 'created_at' => $c['now']]);
                    $this->add('pms_ar_allocations', ['ar_payment_id' => $paymentId, 'ar_invoice_id' => $invoiceId, 'amount' => $amount, 'allocated_on' => $payDay, 'created_at' => $c['now']]);
                }
            } else {
                $post($d, mt_rand(1, 10) <= 7 ? '910' : '900', -$balance, 'payment', 'manual');
            }
        }

        return $resId;
    }

    /** Odasız rezervasyon (gelecek / bugün gelecek / iptal), folyolu; geceleri beklenen ya da iptal. */
    private function booking(int $p, int $typeId, CarbonImmutable $arrival, CarbonImmutable $departure, int $resType, array $segments, array $sources, array $rates,
        array $guests, string $now, string $status = 'confirmed'): int
    {
        $resId = $this->ids['pms_reservations'];
        $rate = $rates[mt_rand(0, count($rates) - 1)];
        $segment = $segments[mt_rand(0, count($segments) - 1)];
        $price = (float) (mt_rand(36, 104) * 50);
        $this->add('pms_folios', ['property_id' => $p, 'folio_number' => 'V'.$this->ids['pms_folios'], 'type' => 'guest', 'reservation_id' => $resId, 'window' => 1,
            'currency_code' => 'TRY', 'status' => $status === 'cancelled' ? 'closed' : 'open', 'balance' => 0, 'opened_business_date' => $arrival->toDateString(),
            'created_at' => $now, 'updated_at' => $now]);
        $this->add('pms_reservations', ['property_id' => $p, 'confirmation_number' => 'V'.$resId, 'status' => $status, 'reservation_type_id' => $resType,
            'profile_id' => $guests[mt_rand(0, count($guests) - 1)], 'arrival_date' => $arrival->toDateString(), 'departure_date' => $departure->toDateString(),
            'original_departure_date' => $departure->toDateString(), 'nights' => $arrival->diffInDays($departure), 'room_type_id' => $typeId, 'charge_room_type_id' => $typeId,
            'adults' => 2, 'rate_code_id' => $rate, 'currency_code' => 'TRY', 'total_room_amount' => $price * $arrival->diffInDays($departure), 'market_segment_id' => $segment,
            'source_code_id' => $sources[mt_rand(0, count($sources) - 1)], 'cancelled_at' => $status === 'cancelled' ? $now : null, 'legacy_system' => 'volume',
            'created_at' => $now, 'updated_at' => $now]);
        for ($night = $arrival; $night->lt($departure); $night = $night->addDay()) {
            $this->add('pms_reservation_nights', ['reservation_id' => $resId, 'property_id' => $p, 'stay_date' => $night->toDateString(), 'room_type_id' => $typeId,
                'charge_room_type_id' => $typeId, 'rate_code_id' => $rate, 'adults' => 2, 'amount' => $price, 'currency_code' => 'TRY', 'market_segment_id' => $segment,
                'status' => $status === 'cancelled' ? 'cancelled' : 'expected', 'created_at' => $now]);
        }

        return $resId;
    }

    /** Satırı tampona ekler; kimlik numarası önceden verilir (ilişkiler ekleme sırasında kurulur). */
    private function add(string $table, array $row): int
    {
        if (isset($this->ids[$table])) {
            $row = ['id' => $this->ids[$table]++] + $row;
        }
        $this->buffer[$table][] = $row;
        if (count($this->buffer[$table]) >= self::CHUNK) {
            $this->flush($table);
        }

        return $row['id'] ?? 0;
    }

    private function flush(string $table): void
    {
        $rows = $this->buffer[$table] ?? [];
        if (! $rows) {
            return;
        }
        // Bağımlılık sırası: rezervasyon ve folyo, gece ve kayıtlardan önce
        foreach (['pms_profiles', 'pms_ar_accounts', 'pms_reservations', 'pms_folios', 'pms_reservation_nights', 'pms_postings', 'pms_ar_invoices', 'pms_ar_payments'] as $parent) {
            if ($parent === $table) {
                break;
            }
            if (! empty($this->buffer[$parent])) {
                $this->flush($parent);
            }
        }
        $this->buffer[$table] = [];
        // aynı sütunlu satırlar birlikte (eksik sütun tablo varsayılanını alır)
        $groups = [];
        foreach ($rows as $row) {
            $groups[implode(',', array_keys($row))][] = $row;
        }
        foreach ($groups as $group) {
            foreach (array_chunk($group, self::CHUNK) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }
    }
}
