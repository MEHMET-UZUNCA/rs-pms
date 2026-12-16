<?php

namespace App\Domain\Migration\Center;

use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;

/**
 * SORU-12: eski PMS'in anlaşmalı fiyatları (Suite8 Negotiated Rates) CSV dışa aktarımından alınır — V8LIVE'a erişim gerekmez.
 * Sütunlar (sırayla; başlık satırı varsa atlanır): profil eski no (PROFILE_ID), fiyat kodu, geçerlilik başı, geçerlilik sonu, sıra.
 * Ayraç `;` ya da `,`; tarih `YYYY-MM-DD`, `GG.AA.YYYY` ya da `GG/AA/YYYY`, boş = sınırsız.
 * Yeniden yüklenebilir: aynı profil + kod + aralık varsa yalnız sıra güncellenir; çakışan başka aralık varsa satır atlanır.
 */
class NegotiatedRateImport
{
    /** @return array{imported: int, updated: int, skipped: list<string>} */
    public function run(int $propertyId, string $path, ?int $userId): array
    {
        $handle = fopen($path, 'r');
        $first = (string) fgets($handle);
        $delimiter = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
        rewind($handle);
        $result = ['imported' => 0, 'updated' => 0, 'skipped' => []];
        $line = 0;
        while (($cols = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $line++;
            $cols = array_map(fn ($v) => trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $v)), $cols);
            if ($cols === [''] || $cols === []) {
                continue;
            }
            if ($line === 1 && ! preg_match('/^\d+$/', $cols[0] ?? '')) {   // başlık satırı
                continue;
            }
            [$legacy, $rateCode, $from, $to, $sort] = array_pad($cols, 5, '');
            try {
                $from = $this->date($from);
                $to = $this->date($to);
            } catch (\InvalidArgumentException) {
                $result['skipped'][] = __('pms.migration.neg_bad_date', ['line' => $line]);

                continue;
            }
            $profileId = $this->profile($propertyId, $legacy);
            $rateId = DB::table('pms_rate_codes')->where('property_id', $propertyId)->where('code', mb_strtoupper($rateCode))->whereNull('deleted_at')->value('id');
            if (! $profileId || ! $rateId) {
                $result['skipped'][] = __($profileId ? 'pms.migration.neg_no_rate' : 'pms.migration.neg_no_profile', ['line' => $line, 'value' => $profileId ? $rateCode : $legacy]);

                continue;
            }
            if ($from && $to && $from > $to) {
                $result['skipped'][] = __('pms.migration.neg_bad_date', ['line' => $line]);

                continue;
            }
            $sort = max(0, min(999, (int) $sort));
            $same = DB::table('pms_profile_negotiated_rates')->where('profile_id', $profileId)->where('rate_code_id', $rateId)
                ->where(fn ($q) => $from ? $q->where('valid_from', $from) : $q->whereNull('valid_from'))
                ->where(fn ($q) => $to ? $q->where('valid_to', $to) : $q->whereNull('valid_to'))->first();
            if ($same) {
                if ((int) $same->sort !== $sort) {
                    DB::table('pms_profile_negotiated_rates')->where('id', $same->id)->update(['sort' => $sort, 'updated_at' => now()]);
                    $result['updated']++;
                }

                continue;
            }
            $overlap = DB::table('pms_profile_negotiated_rates')->where('profile_id', $profileId)->where('rate_code_id', $rateId)
                ->when($from, fn ($q) => $q->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $from)))
                ->when($to, fn ($q) => $q->where(fn ($w) => $w->whereNull('valid_from')->orWhere('valid_from', '<=', $to)))->exists();
            if ($overlap) {
                $result['skipped'][] = __('pms.migration.neg_overlap', ['line' => $line, 'value' => $rateCode]);

                continue;
            }
            $id = DB::table('pms_profile_negotiated_rates')->insertGetId(['profile_id' => $profileId, 'property_id' => $propertyId, 'rate_code_id' => $rateId,
                'valid_from' => $from, 'valid_to' => $to, 'sort' => $sort, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('profile', $profileId, 'negotiated_rate_added', null, ['id' => $id, 'rate_code_id' => $rateId, 'from' => $from, 'to' => $to, 'sort' => $sort],
                'CSV (Geçiş Merkezi)', $propertyId);
            $result['imported']++;
        }
        fclose($handle);
        if ($userId !== null) {
            Audit::record('migration', $propertyId, 'negotiated_rates_imported', null, ['imported' => $result['imported'], 'updated' => $result['updated'],
                'skipped' => count($result['skipped'])], null, $propertyId);
        }

        return $result;
    }

    /** Eski profil no → profil (birleştirilmişse kalan profil). */
    private function profile(int $propertyId, string $legacy): ?int
    {
        if ($legacy === '') {
            return null;
        }
        $row = DB::table('pms_profiles')->where('property_id', $propertyId)->where('legacy_id', $legacy)->first(['id', 'merged_into_id']);
        for ($i = 0; $row && $row->merged_into_id && $i < 5; $i++) {
            $row = DB::table('pms_profiles')->where('id', $row->merged_into_id)->first(['id', 'merged_into_id']);
        }

        return $row ? (int) $row->id : null;
    }

    private function date(string $value): ?string
    {
        $value = trim(substr($value, 0, 19));
        if ($value === '') {
            return null;
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d', 'd.m.Y', 'd/m/Y'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($d && $d->format($format) === $value) {
                return $d->format('Y-m-d');
            }
        }
        throw new \InvalidArgumentException($value);
    }
}
