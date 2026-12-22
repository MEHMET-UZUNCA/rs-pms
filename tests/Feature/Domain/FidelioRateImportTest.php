<?php

namespace Tests\Feature\Domain;

use App\Domain\Migration\FidelioRateImporter;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Services\RateCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Fidelio rezervasyon gecelerinden fiyat çıkarma (§6.5): en çok kullanılan tutar, hafta içi / Cuma–Cmt, aralık birleştirme, yıl taşıma, eşleme. */
class FidelioRateImportTest extends DomainTestCase
{
    private function csv(): string
    {
        // 27IND YMT 2 kişi: hafta içi 20.000, Cuma–Cmt 22.000; 18.01'den itibaren hafta içi 21.000; bir gece elle 15.000 (az kullanılan → elenir)
        $rows = ['RATECODE;ROOMTYPE;NOOFADULTS;CHILDREN;CURRENCY;GECE;TUTAR;ADET'];
        foreach (['2026-01-05' => 20000, '2026-01-06' => 20000, '2026-01-08' => 20000, '2026-01-09' => 22000, '2026-01-10' => 22000, '2026-01-11' => 20000,
            '2026-01-18' => 21000, '2026-01-19' => 21000, '2026-01-23' => 22000] as $date => $amount) {
            $rows[] = "26IND;YMT;2;0;TRL;{$date};{$amount}.00;3";
        }
        $rows[] = '26IND;YMT;2;0;TRL;2026-01-06;15000.00;1';
        $rows[] = '26IND;YMT;1;0;TRL;2026-01-05;15000.00;2';
        $rows[] = '26IND;YMT;3;1;TRL;2026-01-05;30000.00;1';   // çocuklu: alınmaz

        return implode("\n", $rows);
    }

    public function test_plan_detects_weekday_weekend_and_seasons_and_shifts_to_2027(): void
    {
        $plan = (new FidelioRateImporter)->plan($this->csv(), ['to_year' => 2027, 'map' => ['26IND' => '27IND'], 'increase' => 10, 'round' => 50]);
        $weekday = array_values(array_filter($plan, fn ($r) => $r['weekdays'] === FidelioRateImporter::WEEKDAY));
        $weekend = array_values(array_filter($plan, fn ($r) => $r['weekdays'] === FidelioRateImporter::WEEKEND));
        // 2027 eksiksiz: hafta içi 01.01–17.01 ve 18.01–31.12, Cuma–Cmt tüm yıl; +%10, 50'ye yuvarlı
        $this->assertSame('27IND', $weekday[0]['rate']);
        $this->assertSame(['2027-01-01', '2027-01-17', 22000.0, 16500.0], [$weekday[0]['from'], $weekday[0]['to'], $weekday[0]['prices'][2], $weekday[0]['prices'][1]]);
        $this->assertSame(['2027-01-18', '2027-12-31', 23100.0], [$weekday[1]['from'], $weekday[1]['to'], $weekday[1]['prices'][2]]);   // 21.000 × 1,10
        $this->assertCount(2, $weekday);
        $this->assertSame(['2027-01-01', '2027-12-31', 24200.0], [$weekend[0]['from'], $weekend[0]['to'], $weekend[0]['prices'][2]]);
        $this->assertSame(17850.0, $weekend[0]['prices'][1]);   // 1 kişi hafta sonu görülmedi: 16.500 × (Cuma–Cmt ort. 24.200 / hafta içi ort. 22.366,67), 50'ye yuvarlı
        $this->assertArrayNotHasKey(3, $weekday[0]['prices']);   // çocuklu satır alınmadı
    }

    public function test_command_dry_run_and_apply(): void
    {
        $file = storage_path('framework/testing-fiyat.csv');
        file_put_contents($file, $this->csv());
        $before = DB::table('pms_rate_amounts')->count();
        $this->artisan('pms:import-fidelio-rates', ['file' => $file, '--dry-run' => true])->assertSuccessful();
        $this->assertSame($before, DB::table('pms_rate_amounts')->count());
        $this->artisan('pms:import-fidelio-rates', ['file' => $file, '--to-year' => 2027, '--map' => ['26IND:27IND'], '--replace' => true])->assertSuccessful();
        $rate = DB::table('pms_rate_codes')->where('code', '27IND')->value('id');
        $rows = DB::table('pms_rate_amounts')->where('rate_code_id', $rate)->orderBy('date_from')->get();
        $this->assertCount(3, $rows);   // hafta içi iki sezon + Cuma–Cmt
        $weekday = $rows->firstWhere('weekdays', 127 - 16 - 32);
        $this->assertSame(['2027-01-01', 20000.0, 15000.0], [(string) $weekday->date_from, (float) $weekday->price_2, (float) $weekday->price_1]);
        $this->assertSame('2027-12-31', (string) $rows->max('date_to'));
        @unlink($file);
    }

    public function test_headerless_tab_paste_and_usd_pegged_codes(): void
    {
        // Tek para birimi eşlemesi (FidelioCurrency): TRL yerel, USP otelin ayrı kurlu birimi (EUR / USD'ye çevrilmez), bilinmeyen atlanır
        DB::table('pms_currencies')->updateOrInsert(['code' => 'USP'], ['name' => 'Pay Dollar']);
        // Oracle çıktısından yapıştırılan (başlıksız, sekmeli) satırlar; BRIANKATZ USP: dövizli tutar 9. kolonda
        $paste = implode("\n", [
            "AGHBNEW\tYMF\t2\t0\tTRL\t2026-01-04\t24000.00\t2",
            "AGHBNEW\tYMF\t2\t0\tTRL\t2026-01-05\t24000.00\t2",
            "BRIANKATZ\tYSF\t2\t0\tUSP\t2026-04-29\t14416.00\t3\t340.00",
            "BRIANKATZ\tYSF\t2\t0\tUSP\t2026-05-19\t14550.40\t1\t340.00",
            "XRATE\tYSF\t2\t0\tXYZ\t2026-05-19\t100.00\t1\t10.00",
        ]);
        $importer = new FidelioRateImporter;
        $summary = $importer->summary($paste);
        $this->assertSame(['TRY', 'USP', 'XYZ'], [$summary['AGHBNEW']['currency'], $summary['BRIANKATZ']['currency'], $summary['XRATE']['currency']]);
        $plan = $importer->plan($paste, ['to_year' => 2027]);
        $this->assertSame([], collect($plan)->where('rate', 'XRATE')->all());   // bilinmeyen para birimi: tahmin yok
        $this->assertArrayHasKey('XRATE:currency', $importer->warnings);
        $brian = collect($plan)->where('rate', 'BRIANKATZ')->firstWhere('weekdays', FidelioRateImporter::WEEKDAY);
        $this->assertSame(340.0, $brian['prices'][2]);   // kur hareketi sezon üretmez: dolar fiyatı tek
        $this->assertCount(1, collect($plan)->where('rate', 'BRIANKATZ')->where('weekdays', FidelioRateImporter::WEEKDAY));
        $this->assertSame('USP', $importer->currencies['BRIANKATZ']);
        $result = $importer->apply($this->property, $plan, true, null);
        $this->assertContains('BRIANKATZ', $result['created_codes']);
        $this->assertSame('USP', DB::table('pms_rate_codes')->where('code', 'BRIANKATZ')->value('currency_code'));
    }

    /** Türetilmiş kodlar: gece fiyatlarından öneri (yüzde / tutar), uygulanınca üst kod bağlanır, kendi tutarı yazılmaz, hesap üst koddan. */
    public function test_derived_codes_are_suggested_and_linked_to_parent(): void
    {
        $rows = ['RATECODE;ROOMTYPE;NOOFADULTS;CHILDREN;CURRENCY;GECE;TUTAR;ADET'];
        foreach (['2026-01-05' => 20000, '2026-01-09' => 22000, '2026-01-19' => 21000] as $date => $bar) {
            foreach ([1 => $bar * 0.75, 2 => $bar] as $adults => $price) {
                $rows[] = "27BAR;YMT;{$adults};0;TRL;{$date};{$price}.00;3";
                $rows[] = "27NRF;YMT;{$adults};0;TRL;{$date};".($price * 0.9).'.00;2';
                $rows[] = "27HB;YMT;{$adults};0;TRL;{$date};".($price + 500).'.00;2';
            }
        }
        $file = storage_path('framework/testing-turetilmis.csv');
        file_put_contents($file, implode("\n", $rows));
        $importer = new FidelioRateImporter;
        $plan = $importer->plan((string) file_get_contents($file));
        $s = collect($importer->derivations($plan))->keyBy('child');
        $this->assertSame(['27BAR', 'percent', -10.0], [$s['27NRF']['parent'], $s['27NRF']['type'], $s['27NRF']['value']]);
        $this->assertSame(['27BAR', 'amount', 500.0], [$s['27HB']['parent'], $s['27HB']['type'], $s['27HB']['value']]);
        $this->assertArrayNotHasKey('27BAR', $s->all());

        $this->artisan('pms:import-fidelio-rates', ['file' => $file, '--suggest-derived' => true, '--dry-run' => true])->assertSuccessful();
        $this->artisan('pms:import-fidelio-rates', ['file' => $file, '--derive-suggested' => true, '--derive' => ['27HB:27BAR:+450:10'], '--replace' => true])->assertSuccessful();
        $rate = fn (string $code) => RateCode::query()->where('property_id', $this->property)->where('code', $code)->firstOrFail();
        $bar = $rate('27BAR');
        $nrf = $rate('27NRF');
        $hb = $rate('27HB');
        $this->assertSame([(int) $bar->id, 'percent', -10.0], [(int) $nrf->parent_rate_code_id, $nrf->derive_type, (float) $nrf->derive_value]);
        $this->assertSame([(int) $bar->id, 'amount', 450.0, '10'], [(int) $hb->parent_rate_code_id, $hb->derive_type, (float) $hb->derive_value, $hb->rounding]);   // elle verilen kural öneriden önce
        $this->assertSame(0, DB::table('pms_rate_amounts')->whereIn('rate_code_id', [$nrf->id, $hb->id])->count());
        $this->assertGreaterThan(0, DB::table('pms_rate_amounts')->where('rate_code_id', $bar->id)->count());
        $type = (int) DB::table('pms_room_types')->where('property_id', $this->property)->where('code', 'YMT')->value('id');
        $this->assertTrue(DB::table('pms_rate_code_room_types')->where('rate_code_id', $nrf->id)->where('room_type_id', $type)->exists());
        $quote = app(RateCalculator::class)->quote($nrf, $type, CarbonImmutable::parse('2026-01-05'), 2);
        $this->assertSame([18000.0, 'derived'], [$quote->amount, $quote->source]);

        // döngü kurulmaz: üst kod alt koddan türetilemez
        $this->artisan('pms:import-fidelio-rates', ['file' => $file, '--derive' => ['27BAR:27NRF:+10%']])->assertSuccessful();
        $this->assertNull($bar->fresh()->parent_rate_code_id);
        @unlink($file);
    }
}
