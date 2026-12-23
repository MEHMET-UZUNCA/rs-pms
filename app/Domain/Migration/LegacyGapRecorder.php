<?php

namespace App\Domain\Migration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Veri farkı raporu (docs/06 §6.8). Aktarılan her kayıt için Fidelio'da dolu olup RS PMS'te alana yazılmayan kolonları ve değer düzeyindeki
 * kayıpları bulur, ham değeri kayıt başına pms_legacy_extras'ta saklar, kolon başına sayacı pms_legacy_field_gaps'te tutar.
 *
 * - Yazılmayan: importer'ın o kayıtta hiç okumadığı dolu kolon (okunan kolonlar FidelioImporter::s() ile izlenir). Açıklama kolonları
 *   (*_LONGDESC, *_SHORTDESC, *_DESC) ve tam adın türevi kod tablosundan / addan türetilir, sayılmaz.
 * - Değer düzeyi: kesilen (alan uzunluğunu aşan), tanınmayan kod, çözülemeyen tarih, tek alana çok değer (e-postada iki @, telefonda ; / ,).
 * - Yeniden aktarım çift saymaz: kaydın önceki fark listesi pms_legacy_extras.issues'ta durur, sayaç yalnız farkla değişir.
 * - Şema değişikliği: view'ın kolon listesi ilk görüldüğünde saklanır; sonradan eklenen / kalkan kolon uyarı olarak yazılır.
 */
class LegacyGapRecorder
{
    public const KINDS = ['unmapped', 'truncated', 'unknown_code', 'to_verify', 'differs', 'unparseable', 'multi_value', 'schema_added', 'schema_removed', 'kept_rs_pms'];

    public const EXAMPLES = 3;

    /** Türetilen kolonlar (yazılmaz, fark sayılmaz): docs/fidelio/kolon-kolon.md */
    private const DERIVED = ['GUESTFULLNAME_BYFIRST', 'LP_ACTIVE_STATUS', 'LP_NAME1', 'LP_FORMATTEDNAME'];

    /** @var array<string, array{n: int, max: int, examples: list<string>, view: string, entity: string, column: string, kind: string}> */
    private array $delta = [];

    /** @var array<string, true> bu süreçte şeması denetlenen view'lar */
    private array $checked = [];

    private int $propertyId = 0;

    /**
     * @param  list<array<string, mixed>>  $rows  kaydın satırları (rezervasyonda gün satırları)
     * @param  array<string, true>  $touched  importer'ın okuduğu kolonlar
     * @param  list<array{0: string, 1: string, 2: string}>  $issues  importer'ın bildirdiği değer kayıpları [kolon, tür, ham değer]
     * @param  bool  $private  anonimleştirilmiş profilin kaydı (KVKK): fark sayılır, ham değer ne kayda ne örneklere yazılır
     */
    public function record(int $propertyId, string $entity, string $view, string $legacyId, array $rows, array $touched, bool $created, array $issues = [], bool $private = false): void
    {
        $this->propertyId = $propertyId;
        if (! $rows) {
            return;
        }
        $this->schema($entity, $view, array_keys($rows[0]));
        $old = DB::table('pms_legacy_extras')->where('property_id', $propertyId)->where('entity', $entity)->where('legacy_id', $legacyId)->first();
        if (! $old) {   // kayıt başına bir kez (yeni ya da rapordan önce aktarılmış): iz satırı farksız kayıtta da kalır
            $this->add($entity, $view, '*', 'seen', '', 1);
        }
        $values = [];
        foreach ($rows as $row) {
            foreach ($row as $column => $value) {
                $v = trim((string) $value);
                if ($v !== '' && Str::upper($v) !== 'NULL' && ! isset($values[$column])) {
                    $values[(string) $column] = $v;
                }
            }
        }
        $now = [];
        foreach ($values as $column => $v) {
            if (! isset($touched[$column])) {
                if (! self::derived($column)) {
                    $now[$column.'|unmapped'] = $v;
                }

                continue;
            }
            if (preg_match('/DATE$/', $column) && (str_contains($column, 'BIRTH') ? FidelioImporter::birthDate($v) : FidelioImporter::date($v)) === null) {
                $now[$column.'|unparseable'] = $v;
            } elseif ((str_contains($column, 'EMAIL') && substr_count($v, '@') > 1)
                || (preg_match('/PHONE|FAX/', $column) && preg_match('/[;,]|\s\/\s/', $v))) {
                $now[$column.'|multi_value'] = $v;
            }
        }
        foreach ($issues as [$column, $kind, $v]) {
            $now[$column.'|'.$kind] ??= $v;
        }
        if ($private) {
            $now = array_map(fn () => '', $now);
        } elseif ($view !== 'PRO_ISV_MEMBERCARDINFO') {   // ham değerde kart numarası saklanmaz, gösterilmez (üyelik kartı numarası hariç)
            $now = array_map(self::maskCards(...), $now);
        }

        $before = $old ? array_flip((array) json_decode((string) $old->issues, true)) : [];
        foreach ($now as $key => $v) {
            [$column, $kind] = explode('|', $key, 2);
            $this->add($entity, $view, $column, $kind, $v, isset($before[$key]) ? 0 : 1);
        }
        foreach (array_diff_key($before, $now) as $key => $_) {
            [$column, $kind] = explode('|', (string) $key, 2);
            $this->add($entity, $view, $column, $kind, '', -1);
        }
        $data = [];
        foreach ($now as $key => $v) {
            $data[explode('|', $key, 2)[0]] = $v;
        }
        DB::table('pms_legacy_extras')->updateOrInsert(['property_id' => $propertyId, 'entity' => $entity, 'legacy_id' => $legacyId],   // farksızda boş: "görüldü" izi
            ['data' => json_encode((object) $data, JSON_UNESCAPED_UNICODE), 'issues' => json_encode(array_keys($now)), 'updated_at' => now()]);
    }

    /** Sayaçları yazar (parti sonunda, aynı işlemde). */
    public function flush(): void
    {
        // Satırlar id sırasıyla kilitlenir: anonimleştirme de örnekleri bu sırayla temizler (ters sıra kilitlenme doğurur); yeniler sonda
        $ids = $this->delta ? DB::table('pms_legacy_field_gaps')->where('property_id', $this->propertyId)->get(['id', 'view_name', 'column_name', 'kind'])
            ->mapWithKeys(fn ($r) => [$r->view_name.'|'.$r->column_name.'|'.$r->kind => (int) $r->id])->all() : [];
        uksort($this->delta, fn ($a, $b) => ($ids[$a] ?? PHP_INT_MAX) <=> ($ids[$b] ?? PHP_INT_MAX));
        foreach ($this->delta as $d) {
            $key = ['property_id' => $this->propertyId, 'entity' => $d['entity'], 'view_name' => $d['view'], 'column_name' => $d['column'], 'kind' => $d['kind']];
            $row = DB::table('pms_legacy_field_gaps')->where($key)->lockForUpdate()->first();   // kilitle: arada temizlenen örnek geri yazılmaz
            if (! $row) {
                if ($d['n'] <= 0 && ! str_starts_with($d['kind'], 'schema_')) {
                    continue;
                }
                DB::table('pms_legacy_field_gaps')->insert($key + ['non_empty' => max(0, $d['n']), 'max_length' => $d['max'],
                    'examples' => json_encode(array_slice($d['examples'], 0, self::EXAMPLES), JSON_UNESCAPED_UNICODE), 'first_seen_at' => now(), 'last_seen_at' => now()]);

                continue;
            }
            $examples = (array) json_decode((string) $row->examples, true);
            foreach ($d['examples'] as $e) {
                if (count($examples) < self::EXAMPLES && ! in_array($e, $examples, true)) {
                    $examples[] = $e;
                }
            }
            DB::table('pms_legacy_field_gaps')->where('id', $row->id)->update(['non_empty' => max(0, (int) $row->non_empty + $d['n']),
                'max_length' => max((int) $row->max_length, $d['max']), 'examples' => json_encode($examples, JSON_UNESCAPED_UNICODE), 'last_seen_at' => now()]);
        }
        $this->delta = [];
    }

    /** 13-19 haneli (boşluk / tire ayraçlı olabilir) ve Luhn denetiminden geçen rakam dizisi: son 4 hane kalır. */
    public static function maskCards(string $value): string
    {
        return (string) preg_replace_callback('/(?<!\d)\d(?:[ -]?\d){12,18}(?!\d)/', function ($m) {
            $digits = preg_replace('/\D/', '', $m[0]);
            if (strlen($digits) < 13 || strlen($digits) > 19 || ! self::luhn($digits)) {
                return $m[0];
            }

            return str_repeat('•', strlen($digits) - 4).substr($digits, -4);
        }, $value);
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $i => $d) {
            $d = (int) $d * ($i % 2 ? 2 : 1);
            $sum += $d > 9 ? $d - 9 : $d;
        }

        return $sum % 10 === 0;
    }

    /**
     * Kişisel veri olabilecek kolon (ad, iletişim, kimlik, adres, doğum, serbest not, kullanıcı adı): raporda örnek değeri gösterilmez.
     * Kod / kimlik numarası kolonları (*_ID) ve açıklama kolonları kişisel sayılmaz. Bilinmeyen kolonda şüphede kişisel sayılmaz; liste geniş tutulur.
     */
    public static function personal(string $column): bool
    {
        $c = strtoupper($column);
        if (preg_match('/_ID$|_(LONGDESC|SHORTDESC|DESC)$|^ORIGINATED_HOTEL/', $c)) {
            return false;
        }

        return (bool) preg_match('/NAME|GREETING|BIRTH|WEDDING|STREET|CITY|ZIP|ADDRESS|ADRES|EMAIL|E_MAIL|PHONE|FAX|MOBILE|WEBSITE|TAX|DOC|TCID|TCKIMLIK|KIMLIK|'
            .'PASSPORT|OCCUPATION|HES|MEDENI|COMMUNICATION|REASON|REMARK|COMMENT|NOTE|BILLINGINFO|BOOKER|CHTEXT|PLATE|PLAKA|IBAN|CARD|USER|^ADI$|SOYADI|DOGUM|BABA|ANAADI|^ISI$|IKAMET|NUFUS/', $c);
    }

    public static function derived(string $column): bool
    {
        return in_array($column, self::DERIVED, true) || (bool) preg_match('/_(LONGDESC|SHORTDESC|DESC)$/', $column);
    }

    /** @param list<string> $columns */
    private function schema(string $entity, string $view, array $columns): void
    {
        if (isset($this->checked[$view])) {
            return;
        }
        $this->checked[$view] = true;
        $key = ['property_id' => $this->propertyId, 'entity' => $entity, 'view_name' => $view, 'column_name' => '*', 'kind' => 'columns'];
        $known = DB::table('pms_legacy_field_gaps')->where($key)->value('examples');
        if ($known === null) {
            DB::table('pms_legacy_field_gaps')->insert($key + ['examples' => json_encode(array_values($columns)), 'first_seen_at' => now(), 'last_seen_at' => now()]);

            return;
        }
        $known = (array) json_decode((string) $known, true);
        foreach (array_diff($columns, $known) as $c) {
            $this->add($entity, $view, $c, 'schema_added', '', 1);
        }
        foreach (array_diff($known, $columns) as $c) {
            $this->add($entity, $view, $c, 'schema_removed', '', 1);
        }
        if (array_diff($columns, $known) || array_diff($known, $columns)) {
            DB::table('pms_legacy_field_gaps')->where($key)->update(['examples' => json_encode(array_values($columns)), 'last_seen_at' => now()]);
        }
    }

    private function add(string $entity, string $view, string $column, string $kind, string $value, int $n): void
    {
        $k = $view.'|'.$column.'|'.$kind;
        $this->delta[$k] ??= ['n' => 0, 'max' => 0, 'examples' => [], 'view' => $view, 'entity' => $entity, 'column' => $column, 'kind' => $kind];
        $this->delta[$k]['n'] += $n;
        if ($value !== '') {
            $this->delta[$k]['max'] = max($this->delta[$k]['max'], mb_strlen($value));
            if (count($this->delta[$k]['examples']) < self::EXAMPLES && ! in_array($value, $this->delta[$k]['examples'], true)) {
                $this->delta[$k]['examples'][] = Str::limit($value, 200);
            }
        }
    }
}
