<?php

namespace App\Domain\Rates\Services;

use App\Domain\Core\Models\Property;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * HATA-159: paket kurulum denetimi (Ayarlar → Paketler).
 *  - rates(): pakete bağlı fiyat kodlarında paketin 1 ve 2 yetişkinlik değeri ile en düşük fiyat; dahil paket fiyata eşit ya da üstündeyse uyarı.
 *  - affected(): para birimi seçilmemiş (alan gelmeden önceki) elemanı olup dövizli fiyat kodunda ya da dövizli rezervasyonda kullanılan paketler;
 *    bunların tutarı fiyatın dövizinde sayılır. Yalnız gösterir, hiçbir kaydı değiştirmez.
 */
class PackageRateCheck
{
    public function __construct(private readonly Property $property) {}

    private function date(): string
    {
        return $this->property->current_business_date->toDateString();
    }

    /** @return Collection<int, object{code: string, currency: string, legacy: bool, no_rate: bool, over: bool, pax: array<int, array{price: float, package: float}>}> */
    public function rates(int $packageId): Collection
    {
        $package = DB::table('pms_packages')->where('id', $packageId)->where('property_id', $this->property->id)->first();
        $elements = DB::table('pms_package_elements')->where('package_id', $packageId)->get();
        $codes = DB::table('pms_rate_codes')->where('property_id', $this->property->id)->where('package_id', $packageId)->where('is_active', true)
            ->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'currency_code']);
        // Yetişkin sayısının en düşük geçerli fiyatı (hafta sonu fiyatı dahil); kişi fiyatı yoksa "Default"
        $prices = DB::table('pms_rate_amounts')->whereIn('rate_code_id', $codes->pluck('id')->all() ?: [0])->where('date_to', '>=', $this->date())
            ->get(['rate_code_id', 'price_default', 'price_1', 'price_2', 'weekend_price_default', 'weekend_price_1', 'weekend_price_2'])->groupBy('rate_code_id');

        return $codes->map(function ($c) use ($elements, $package, $prices) {
            $pax = [];
            $missing = false;
            foreach ([1, 2] as $n) {
                $price = ($prices[$c->id] ?? collect())->flatMap(fn ($p) => [$p->{'price_'.$n} ?? $p->price_default, $p->{'weekend_price_'.$n} ?? $p->weekend_price_default])
                    ->reject(fn ($v) => $v === null)->min();
                $value = PackagePosting::value($elements, $n, 0, $c->currency_code, (int) $this->property->id, $this->date());
                $missing = $missing || $value === null;
                if ($price !== null && $value !== null) {
                    $pax[$n] = ['price' => (float) $price, 'package' => $value];
                }
            }

            return (object) ['code' => $c->code, 'currency' => $c->currency_code, 'no_rate' => $missing, 'pax' => $pax,
                'legacy' => $c->currency_code !== $this->property->base_currency && $elements->whereNull('currency_code')->isNotEmpty(),
                'over' => $package?->is_included_in_rate && (bool) array_filter($pax, fn ($p) => $p['package'] > 0 && $p['package'] >= $p['price'])];
        });
    }

    /** @return Collection<int, object{id: int, code: string, name: string, rates: string, nights: int}> */
    public function affected(): Collection
    {
        [$p, $base] = [$this->property->id, $this->property->base_currency];
        $packages = DB::table('pms_packages as k')->where('k.property_id', $p)->whereNull('k.deleted_at')
            ->whereExists(fn ($q) => $q->from('pms_package_elements as e')->whereColumn('e.package_id', 'k.id')->whereNull('e.currency_code'))
            ->orderBy('k.code')->get(['k.id', 'k.code', 'k.name']);
        if ($packages->isEmpty()) {
            return collect();
        }
        $ids = $packages->pluck('id')->all();
        $rates = DB::table('pms_rate_codes')->where('property_id', $p)->whereIn('package_id', $ids)->whereNull('deleted_at')->where('is_active', true)
            ->where('currency_code', '<>', $base)->orderBy('code')->get(['package_id', 'code', 'currency_code'])->groupBy('package_id');
        // Henüz yazılmamış dövizli geceler: pansiyon olarak ve ek paket olarak
        $open = fn () => DB::table('pms_reservation_nights as n')->where('n.property_id', $p)->where('n.status', 'expected')
            ->where('n.stay_date', '>=', $this->date())->where('n.currency_code', '<>', $base);
        $boards = $open()->whereIn('n.package_id', $ids)->groupBy('n.package_id')->selectRaw('n.package_id, COUNT(*) AS c')->pluck('c', 'package_id');
        $addons = $open()->join('pms_reservation_packages as rp', 'rp.reservation_id', '=', 'n.reservation_id')->whereIn('rp.package_id', $ids)
            ->whereColumn('rp.date_from', '<=', 'n.stay_date')->whereColumn('rp.date_to', '>=', 'n.stay_date')
            ->groupBy('rp.package_id')->selectRaw('rp.package_id, COUNT(*) AS c')->pluck('c', 'package_id');

        return $packages->map(fn ($k) => (object) ['id' => (int) $k->id, 'code' => $k->code, 'name' => $k->name,
            'rates' => ($rates[$k->id] ?? collect())->map(fn ($r) => $r->code.' ('.$r->currency_code.')')->implode(', '),
            'nights' => (int) ($boards[$k->id] ?? 0) + (int) ($addons[$k->id] ?? 0)])
            ->filter(fn ($k) => $k->rates !== '' || $k->nights > 0)->values();
    }
}
