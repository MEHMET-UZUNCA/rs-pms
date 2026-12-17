<?php

namespace App\Console\Commands;

use App\Domain\Migration\FidelioRateImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fidelio fiyatlarını rezervasyon gecelerinden yükler (docs/06-fidelio-gecis.md §6.5).
 *   php artisan pms:import-fidelio-rates storage/app/private/imports/fiyat-2026.csv --dry-run
 *   php artisan pms:import-fidelio-rates fiyat-2026.csv --to-year=2027 --map=26IND:27IND --increase=10 --round=50 --replace
 *   Türetilmiş kod: --derive=27NRF:27BAR:-10% (yüzde) / --derive=27HB:27BB:+500 (tutar) / --derive=27NRF:27BAR:-10%:10 (10'a yuvarla);
 *   --suggest-derived gece fiyatlarından önerileri listeler, --derive-suggested önerileri uygular (elle verilen kural önce gelir).
 */
class ImportFidelioRates extends Command
{
    protected $signature = 'pms:import-fidelio-rates {file : PROISV sorgusunun CSV çıktısı}
        {--dry-run : Yazmadan ne yükleneceğini göster}
        {--to-year= : Tarihleri bu yıla taşı (ör. 2026 fiyatları 2027 için)}
        {--map=* : Kod eşleme KAYNAK:HEDEF (ör. 26IND:27IND)}
        {--increase=0 : Yüzde artış (ör. 10)}
        {--round=0 : Yuvarlama adımı (ör. 50 → 50 TL katları)}
        {--only=* : Yalnız bu (hedef) fiyat kodları}
        {--exclude=* : Bu kodları alma (ör. "DAV CASINO")}
        {--codes : Yalnız kod listesini göster (eşleme için)}
        {--replace : Kodun aynı tarihlerdeki eski tutarlarını sil}
        {--derive=* : Türetilmiş kod ALT:ÜST:DEĞER[%][:YUVARLAMA] (ör. 27NRF:27BAR:-10%)}
        {--suggest-derived : Gece fiyatlarından türetilmiş kod önerilerini göster}
        {--derive-suggested : Önerilen türetmeleri de uygula}
        {--property= : Tesis kodu (boşsa ilk tesis)}';

    protected $description = 'Fidelio rezervasyon gecelerinden fiyat kodu tutarlarını çıkarır ve yükler';

    public function handle(FidelioRateImporter $importer): int
    {
        $file = $this->argument('file');
        $path = is_file($file) ? $file : storage_path('app/private/imports/'.$file);
        if (! is_file($path)) {
            $this->error("Dosya yok: {$file}");

            return self::FAILURE;
        }
        if ($this->option('codes')) {
            $rows = [];
            foreach ($importer->summary((string) file_get_contents($path)) as $code => $c) {
                $rows[] = [$code, $c['currency'], $c['nights'], $c['first'], $c['last']];
            }
            $this->table(['Fidelio kodu', 'Para', 'Gece', 'İlk', 'Son'], $rows);

            return self::SUCCESS;
        }
        $map = [];
        foreach ((array) $this->option('map') as $pair) {
            [$from, $to] = array_map(fn ($v) => strtoupper(trim($v)), explode(':', $pair, 2) + [1 => '']);
            if ($from !== '' && $to !== '') {
                $map[$from] = $to;
            }
        }
        $plan = $importer->plan((string) file_get_contents($path), ['to_year' => $this->option('to-year') ? (int) $this->option('to-year') : null, 'map' => $map,
            'increase' => (float) $this->option('increase'), 'round' => (int) $this->option('round'), 'only' => array_map('strtoupper', (array) $this->option('only')),
            'exclude' => array_map('strtoupper', (array) $this->option('exclude'))]);
        foreach ($importer->warnings as $w) {
            $this->warn($w);
        }
        $this->table(['Kod', 'Para', 'Oda tipi', 'Günler', 'Başlangıç', 'Bitiş', '1 kişi', '2 kişi', '3 kişi', '4 kişi'], array_map(fn ($r) => [$r['rate'], $importer->currencies[$r['rate']] ?? 'TRY', $r['room_type'],
            $r['weekdays'] === FidelioRateImporter::WEEKEND ? 'Cuma–Cmt' : 'Hafta içi', $r['from'], $r['to'],
            ...array_map(fn ($n) => isset($r['prices'][$n]) ? number_format($r['prices'][$n], 2, ',', '.') : '', range(1, 4))], $plan));
        $this->info(count($plan).' fiyat satırı, '.count(array_unique(array_column($plan, 'rate'))).' fiyat kodu.');
        $derive = [];
        foreach ((array) $this->option('derive') as $rule) {
            if (! preg_match('/^\s*([^:]+):([^:]+):([+-]?\d+(?:[.,]\d+)?)(%?)(?::(1|5|10))?\s*$/', (string) $rule, $m)) {
                $this->error("Türetme kuralı okunamadı: {$rule} (ALT:ÜST:DEĞER[%][:YUVARLAMA])");

                return self::FAILURE;
            }
            $derive[strtoupper(trim($m[1]))] = ['child' => strtoupper(trim($m[1])), 'parent' => strtoupper(trim($m[2])), 'type' => $m[4] === '%' ? 'percent' : 'amount',
                'value' => (float) str_replace(',', '.', $m[3]), 'rounding' => $m[5] ?? null];
        }
        if ($this->option('suggest-derived') || $this->option('derive-suggested')) {
            $suggested = $importer->derivations($plan, max(1.0, (float) $this->option('round')));
            $this->table(['Türetilen', 'Üst kod', 'Tür', 'Değer', 'Karşılaştırma'], array_map(fn ($d) => [$d['child'], $d['parent'], $d['type'] === 'percent' ? 'Yüzde' : 'Tutar',
                ($d['value'] > 0 ? '+' : '').number_format($d['value'], 2, ',', '.').($d['type'] === 'percent' ? '%' : ''), $d['checked']], $suggested));
            if ($this->option('derive-suggested')) {
                foreach ($suggested as $d) {
                    $derive[$d['child']] ??= $d;
                }
            }
        }
        if ($this->option('dry-run')) {
            $this->comment('Deneme: hiçbir şey yazılmadı.');

            return self::SUCCESS;
        }
        $property = DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->orderBy('id')->value('id');
        $result = $importer->apply((int) $property, $plan, (bool) $this->option('replace'), null, array_values($derive));
        foreach ($importer->warnings as $w) {
            if (str_contains($w, 'türetme atlandı')) {
                $this->warn($w);
            }
        }
        if ($result['derived']) {
            $this->info('Türetilmiş kod olarak bağlanan (kendi tutarı yazılmadı): '.implode(', ', $result['derived']));
        }
        $this->info("Yazıldı: {$result['amounts']} tutar satırı, {$result['rates']} fiyat kodu.");
        if ($result['created_codes']) {
            $this->warn('Yeni açılan fiyat kodu başlıkları (Ayarlar → Fiyat kodları\'ndan tamamlayın): '.implode(', ', $result['created_codes']));
        }
        if ($result['skipped']) {
            $this->warn('Oda tipi bulunamadığı için atlanan: '.implode(', ', $result['skipped']));
        }

        return self::SUCCESS;
    }
}
