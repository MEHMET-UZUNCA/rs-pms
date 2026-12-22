<?php

namespace App\Domain\Reservations\Support;

use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Çocuk yaş kategorileri (Fidelio Child Age Categories): CA1, CA2, CA3 (`pms_child_age_bands`) ve Other CA. Kod içinde dağılım
 * [1 => CA1, 2 => CA2, 3 => CA3, 4 => Other CA] dizisidir; toplam çocuk bunların toplamıdır. Other CA kişi sayısına girer, fiyat kodunda
 * tutarı olmadığından ücreti 0'dır (RateCalculator yalnız 1–3'ü fiyatlar).
 */
class ChildCategories
{
    public const OTHER = 4;

    /** Kategori → rezervasyon / gece kolonu ve form alanı */
    public const FIELDS = [1 => 'child_band_1', 2 => 'child_band_2', 3 => 'child_band_3', self::OTHER => 'child_other'];

    /** Öneride bu yaştan itibaren yetişkin (kategori aralığı kapsasa da) */
    private const ADULT_AGE = 18;

    /** @return array{1: int, 2: int, 3: int, 4: int} */
    public static function normalize(array $bands): array
    {
        return array_map(fn ($band) => max(0, (int) ($bands[$band] ?? 0)), array_combine(array_keys(self::FIELDS), array_keys(self::FIELDS)));
    }

    /** Kategorisi yazılmamış çocuk (toplam > kategoriler) Other CA sayılır, kaybolmaz. @return array{1: int, 2: int, 3: int, 4: int} */
    public static function complete(array $bands, int $children): array
    {
        $bands = self::normalize($bands);
        $bands[self::OTHER] = max($bands[self::OTHER], $children - $bands[1] - $bands[2] - $bands[3]);

        return $bands;
    }

    /** @return array<string, int> kolon => sayı */
    public static function columns(array $bands): array
    {
        return array_combine(self::FIELDS, self::normalize($bands));
    }

    /**
     * İstekteki dağılım (kart, sorgu ekranları). Kategori alanı yoksa null: yalnız `children` gönderen eski istek ya da bağlantı.
     * Ekranda gösterilmeyen (pasif, boş) kategori $current değerini korur.
     *
     * @return array<int, int>|null
     */
    public static function fromInput(array $input, array $current = []): ?array
    {
        if (! array_intersect_key(array_flip(self::FIELDS), $input)) {
            return null;
        }
        $current = self::normalize($current);
        foreach (self::FIELDS as $band => $field) {
            $current[$band] = array_key_exists($field, $input) ? max(0, (int) $input[$field]) : $current[$band];
        }

        return $current;
    }

    /** Sorgu ekranlarının adresindeki dağılım (kategori başına en çok 9); yalnız `children` varsa hepsi CA1 (eski bağlantılar). */
    public static function fromQuery(Request $request): array
    {
        $bands = self::fromInput(array_filter($request->only(array_values(self::FIELDS)), 'is_scalar')) ?? [1 => (int) $request->query('children', 0)];

        return array_map(fn ($n) => min(9, $n), self::normalize($bands));
    }

    /** @return Collection<int, object> band => kategori (yaş kategorisi satırları, pasifler dahil) */
    public static function bands(int $propertyId): Collection
    {
        return DB::table('pms_child_age_bands')->where('property_id', $propertyId)->whereBetween('band', [1, 3])->orderBy('band')->get()->keyBy('band');
    }

    /**
     * Ekrandaki alanlar: etkin kategoriler, dolu pasif kategoriler ve Other CA.
     *
     * @return list<object{band: int, field: string, label: string, hint: string, count: int}>
     */
    public static function inputs(int $propertyId, array $counts): array
    {
        $counts = self::normalize($counts);
        $out = [];
        foreach (self::bands($propertyId) as $band => $row) {
            if ($row->is_active || $counts[$band] > 0) {
                $out[] = (object) ['band' => (int) $band, 'field' => self::FIELDS[$band], 'label' => $row->code ?: 'CA'.$band, 'hint' => "{$row->name} {$row->age_from}–{$row->age_to}", 'count' => $counts[$band]];
            }
        }
        foreach ([1, 2, 3] as $band) {   // tanımı olmayan ama dolu kategori kaybolmaz
            if ($counts[$band] > 0 && ! in_array($band, array_column($out, 'band'), true)) {
                $out[] = (object) ['band' => $band, 'field' => self::FIELDS[$band], 'label' => 'CA'.$band, 'hint' => '', 'count' => $counts[$band]];
            }
        }
        $out[] = (object) ['band' => self::OTHER, 'field' => self::FIELDS[self::OTHER], 'label' => __('pms.child.other'), 'hint' => __('pms.child.other_hint'), 'count' => $counts[self::OTHER]];

        return $out;
    }

    /** Dolu kategoriler: "CA2 1 · Other CA 1" */
    public static function label(int $propertyId, array $counts): string
    {
        $codes = self::bands($propertyId);

        return collect(self::normalize($counts))->filter()
            ->map(fn ($n, $band) => ($band === self::OTHER ? __('pms.child.other') : ($codes[$band]->code ?? 'CA'.$band)).' '.$n)->implode(' · ');
    }

    /** Web API: çocuk yaşları → dağılım. Kategorisi olmayan yaş en büyük kategoriye sayılır. */
    public static function fromAges(int $propertyId, array $ages): array
    {
        $bands = self::bands($propertyId);
        $counts = [];
        foreach ($ages as $age) {
            $band = $bands->first(fn ($b) => $age >= $b->age_from && $age <= $b->age_to)?->band ?? $bands->last()?->band ?? 1;
            $counts[$band] = ($counts[$band] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Misafir ve refakatçilerin doğum tarihine (geliş tarihindeki yaş), doğum tarihi yoksa refakatçiye elle yazılan yaşa göre önerilen
     * dağılım. Yaşı bilinmeyen çocuklar şimdiki kategorilerinde kalır. Yaşı bilinen çocuk yoksa ya da dağılım zaten uyuyorsa null.
     *
     * @return array<string, int>|null alan => sayı
     */
    public static function suggest(Reservation $reservation): ?array
    {
        if (! $reservation->exists || ! $reservation->arrival_date) {
            return null;
        }
        $active = self::bands((int) $reservation->property_id)->filter(fn ($b) => $b->is_active);
        $arrival = CarbonImmutable::parse($reservation->arrival_date);
        $ages = DB::table('pms_reservation_guests')->where('reservation_id', $reservation->id)->pluck('age', 'profile_id');   // profil başına tek satır
        $known = self::normalize([]);
        foreach (DB::table('pms_profiles')->whereIn('id', $ages->keys()->push($reservation->profile_id)->filter()->unique())->pluck('birth_date', 'id') as $id => $birth) {
            $age = $ages[$id] ?? null;
            if ($birth !== null) {   // doğum tarihi elle yazılan yaştan üstün
                $birth = CarbonImmutable::parse($birth);
                $age = $birth->gt($arrival) ? null : (int) $birth->diffInYears($arrival);
            }
            if ($age === null || $age >= self::ADULT_AGE) {
                continue;
            }
            $band = $active->first(fn ($b) => $age >= $b->age_from && $age <= $b->age_to)?->band ?? self::OTHER;
            $known[(int) $band]++;
        }
        $current = $reservation->childBands();
        if (array_sum($known) === 0) {
            return null;
        }
        $rest = max(0, array_sum($current) - array_sum($known));   // yaşı bilinmeyenler
        $suggested = $known;
        foreach ($current as $band => $count) {
            $keep = min($rest, max(0, $count - $known[$band]));
            $suggested[$band] += $keep;
            $rest -= $keep;
        }

        return $suggested === $current ? null : self::columns($suggested);
    }
}
