<?php

namespace App\Domain\Migration;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\NumberSequenceService;
use App\Domain\Core\Services\TaxCalculator;
use App\Domain\Migration\Center\ManualChanges;
use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Profiles\Services\ProfileExtrasService;
use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Rates\Services\AvailabilityService;
use App\Domain\Rates\Services\RateCalculator;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\BlockService;
use App\Domain\Reservations\Support\ChildCategories;
use App\Domain\Reservations\Support\NightRows;
use App\Support\Audit\Audit;
use App\Support\Database\ColumnLengths;
use App\Support\Database\LockConflict;
use App\Support\Phone;
use App\Support\PlainData;
use App\Support\SafeError;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fidelio Suite8 → RS PMS veri aktarımı (docs/06-fidelio-gecis.md, docs/fidelio/eslesme.md).
 *
 * Kaynak: PROISV view'larının dışa aktarılmış CSV dosyaları (ilk satır kolon adları; ayraç ; , sekme ya da | kendiliğinden bulunur;
 * UTF-8 değilse Windows-1254 kabul edilir). Dosya adı view adıdır: PRO_ISV_PROFILEINFO.csv, PRO_ISV_RESERVATIONINFO.csv,
 * PRO_ISV_MULTIGUEST_LIST.csv, PRO_ISV_POSTINGS.csv. İsteğe bağlı eslesme.json Fidelio kodlarını RS PMS kodlarına çevirir.
 *
 * Aktarılanlar:
 *  1. Profiller (+ birincil adres, iletişim, kimlik belgesi), birleştirilmiş / ana kişi bağlantıları
 *  2. Kesim tarihinden sonra ayrılan rezervasyonlar (beklenen, içerideki, bekleme listesi, teklif; istenirse iptaller) + gecelik satırlar
 *  3. Ek misafirler
 *  4. İçerideki misafirlerin açık bakiyeleri: pencere başına tek "devir" kaydı (varsayılan departman kodu 879)
 *
 * Her kayıt legacy_system = 'fidelio' + legacy_id taşır; tekrar çalıştırmak çift kayıt üretmez (var olan güncellenir).
 * RS PMS'te işlem görmüş (aktarım dışı folyo kaydı olan) rezervasyonun üzerine yazılmaz.
 */
class FidelioImporter
{
    public const SYSTEM = 'fidelio';

    /** Aktarımın yazdığı değişiklik kaydının kaynağı (pms_audit_logs.source): personel işlemi (manual) sayılmaz. */
    public const AUDIT_SOURCE = 'fidelio_import';

    public const FILES = [
        'profiles' => 'PRO_ISV_PROFILEINFO',
        'reservations' => 'PRO_ISV_RESERVATIONINFO',
        'guests' => 'PRO_ISV_MULTIGUEST_LIST',
        'balances' => 'PRO_ISV_POSTINGS',
    ];

    /** Fidelio 3 harfli dil kodu → ISO 639-1. */
    private const LANGUAGES = [
        'ENG' => 'en', 'TUR' => 'tr', 'GER' => 'de', 'DEU' => 'de', 'RUS' => 'ru', 'FRE' => 'fr', 'FRA' => 'fr', 'ITA' => 'it', 'SPA' => 'es',
        'ESP' => 'es', 'HEB' => 'he', 'ARA' => 'ar', 'GRE' => 'el', 'ELL' => 'el', 'DUT' => 'nl', 'NLD' => 'nl', 'POL' => 'pl', 'UKR' => 'uk',
        'PER' => 'fa', 'FAS' => 'fa', 'AZE' => 'az', 'KAZ' => 'kk', 'SWE' => 'sv', 'NOR' => 'no', 'DAN' => 'da', 'FIN' => 'fi', 'CHI' => 'zh',
        'ZHO' => 'zh', 'JPN' => 'ja', 'KOR' => 'ko', 'POR' => 'pt', 'RUM' => 'ro', 'RON' => 'ro', 'BUL' => 'bg', 'HUN' => 'hu', 'CZE' => 'cs',
        // Otelin Fidelio'sundaki tek harfli dil kodları (PROFILELANGUAGE)
        'T' => 'tr', 'E' => 'en', 'R' => 'ru', 'G' => 'de', 'F' => 'fr', 'I' => 'it',
    ];

    /** Geçerli iki harfli dil kodları (ISO 639-1); başka iki harfli kod eksik kod olarak raporlanır */
    private const ISO_LANGUAGES = ['aa', 'ab', 'af', 'am', 'ar', 'az', 'be', 'bg', 'bn', 'bs', 'ca', 'cs', 'cy', 'da', 'de', 'el', 'en', 'eo', 'es', 'et', 'eu',
        'fa', 'fi', 'fr', 'ga', 'gl', 'he', 'hi', 'hr', 'hu', 'hy', 'id', 'is', 'it', 'ja', 'ka', 'kk', 'km', 'ko', 'ku', 'ky', 'lb', 'lt', 'lv', 'mk', 'mn',
        'ms', 'mt', 'nb', 'nl', 'nn', 'no', 'pl', 'ps', 'pt', 'ro', 'ru', 'sk', 'sl', 'sq', 'sr', 'sv', 'sw', 'ta', 'tg', 'th', 'tk', 'tr', 'uk', 'ur', 'uz', 'vi', 'zh'];

    private int $propertyId;

    private Property $property;

    private string $dir;

    /** @var array<string, mixed> */
    private array $options;

    /** storeRawOnly'nin bu partide yazdığı geçmiş konaklama satırı */
    private int $historyWritten = 0;

    /** @var array<string, array<string, string>> eslesme.json */
    private array $map = [];

    /** @var array<string, array<string, int>> tablo => kod => id */
    private array $lookups = [];

    /** @var array<string, int> Fidelio PROFILE_ID → pms_profiles.id */
    private array $profiles = [];

    /** @var array<string, list<int>> Fidelio RESERVATION_ID → pms_reservations.id (çok odalıda birden fazla) */
    private array $reservations = [];

    /** @var array<string, mixed> */
    private array $report = [];

    private ?int $userId = null;

    /**
     * Paralel dönem alan düzeyi koruma (docs/18 §3, SORU-8): personelin RS PMS'te elle değiştirdiği alan grubu eşitlemede korunur.
     * Grup → rezervasyon başlığındaki alanlar.
     */
    public const KEEP = [
        'dates' => ['arrival_date', 'departure_date', 'original_departure_date', 'nights', 'is_day_use', 'total_room_amount', 'total_package_amount', 'is_rate_overridden'],
        'room' => ['room_id'],
        'pax' => ['adults', 'children', 'free_children', 'child_band_1', 'child_band_2', 'child_band_3', 'child_other'],
        'rate' => ['rate_code_id', 'currency_code', 'is_rate_overridden', 'total_room_amount', 'total_package_amount', 'is_complimentary', 'is_house_use'],
        'status' => ['status', 'cancelled_at', 'checked_in_at', 'check_in_business_date'],
        'comments' => ['guest_comments'],
        'share' => ['share_group_id'],
    ];

    /** Gece satırında fiyat grubunun alanları. */
    private const KEEP_NIGHT_RATE = ['rate_code_id', 'package_id', 'amount', 'net_amount', 'package_amount', 'package_included_amount', 'manual_amount', 'is_overridden', 'override_source',
        'currency_code', 'exchange_rate', 'foreign_amount', 'is_complimentary', 'is_house_use', 'charge_room_type_id'];

    public function __construct(
        private readonly NumberSequenceService $numbers,
        private readonly AvailabilityService $availability,
        private readonly FolioService $folios,
        private readonly PostingService $postings,
        private readonly LegacyGapRecorder $gaps,
        private readonly LegacyChildMarks $marks,
    ) {}

    /** @var array<string, true> veri farkı: kayıt için okunan kolonlar (s() izler) */
    private array $touched = [];

    /** @var list<array{0: string, 1: string, 2: string}> veri farkı: kayıt için değer kayıpları [kolon, tür, ham değer] */
    private array $issues = [];

    /** @var array<string, array<string, array{count: int, desc: ?string, currency: ?string}>> partide görülen eksik kodlar (LegacyMissingCodes) */
    private array $missingSeen = [];

    private ?FidelioCurrency $fx = null;

    /**
     * Fidelio'nun "kod seçilmedi" yer tutucuları: kod değil, boş sayılır (eksik kod raporuna girmez). Varsayılan (Suite8): CHANNELCODE
     * " No Channel Code", GUARANTEECODE "Not selected".
     */
    public const PLACEHOLDERS = ['NO CHANNEL CODE', 'NOT SELECTED'];

    /** Veri farkı için kaydı başlatır. */
    private function track(): void
    {
        $this->touched = [];
        $this->issues = [];
        $this->read = [];
        $this->guarded = [];
        $this->kept = [];
    }

    /** @var list<string> kaydın RS PMS'te değiştiği için yazılmayan alt türleri (deneme partisi "korunan" sayar) */
    private array $guarded = [];

    /** @var list<string> izsiz (iz öncesi aktarılmış) profilde RS PMS değeri Fidelio'dan farklı olduğu için korunan türler (eski 3) */
    private array $kept = [];

    /**
     * Alt kayıt türü yazılabilir mi. İz varsa: RS PMS'teki hâl izle aynıysa. İz yoksa: ilk aktarımda ($fresh) ya da RS PMS değeri Fidelio'yla
     * aynıysa ($same: yazılır, iz benimsenir); farklıysa RS PMS değeri korunur ve veri farkı raporuna "RS PMS korundu" yazılır (eski 3).
     */
    private function childWritable(int $id, string $kind, bool $fresh, bool $same, string $column, ?string $value): bool
    {
        if ($this->marks->marked($id, $kind)) {
            if ($this->marks->writable($id, $kind)) {
                return true;
            }
            $this->guarded[] = $kind;

            return false;
        }
        if ($fresh || $same) {
            return true;
        }
        $this->kept[] = $kind;
        $this->issues[] = [$column, 'kept_rs_pms', (string) $value];

        return false;
    }

    /** @var array<string, string> okunan değer → Fidelio kolonu (kesilen değerin kaynağı veri farkı raporuna bununla yazılır) */
    private array $read = [];

    /**
     * Tek merkez: yazılacak satırdaki her metni kolonun gerçek uzunluğuna keser (ColumnLengths, MariaDB'den). Uzun değer profili ya da
     * rezervasyonu düşürmez; kesilen değer veri farkı raporuna "kesildi" olarak ham hâliyle yazılır (kaynak Fidelio kolonu, bilinmiyorsa
     * tablo.kolon).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function fit(string $table, array $values): array
    {
        $lengths = ColumnLengths::of($table);
        foreach ($values as $column => $value) {
            $max = $lengths[$column] ?? null;
            if ($max !== null && is_string($value) && mb_strlen($value) > $max) {
                $this->issues[] = [$this->read[$value] ?? $table.'.'.$column, 'truncated', $value];
                $values[$column] = mb_substr($value, 0, $max);
            }
        }

        return $values;
    }

    /** Alan uzunluğuna kesilen değer veri farkına "kesildi" olarak yazılır (ham değer saklanır). */
    private function cut(?string $value, int $length, string $column): ?string
    {
        if ($value !== null && mb_strlen($value) > $length) {
            $this->issues[] = [$column, 'truncated', $value];
        }

        return $value === null ? null : Str::limit($value, $length, '');
    }

    /**
     * @param  array{dry_run?: bool, only?: list<string>, from?: ?string, with_cancelled?: bool, balance_code?: string, ledgers?: list<string>}  $options
     * @return array<string, mixed> doğrulama raporu
     */
    public function run(int $propertyId, string $dir, array $options = [], ?int $userId = null): array
    {
        $this->propertyId = $propertyId;
        $this->property = Property::query()->findOrFail($propertyId);
        $this->dir = rtrim($dir, '/');
        $this->userId = $userId;
        $this->options = $options + ['dry_run' => false, 'only' => array_keys(self::FILES), 'from' => null, 'with_cancelled' => false,
            'balance_code' => '879', 'ledgers' => ['0']];
        $this->options['from'] ??= $this->property->current_business_date->toDateString();
        $mapFile = $this->dir.'/eslesme.json';
        $this->map = is_readable($mapFile) ? (array) json_decode((string) file_get_contents($mapFile), true) : [];
        $this->report = ['property' => $this->property->code, 'directory' => $this->dir, 'dry_run' => (bool) $this->options['dry_run'],
            'cutoff' => $this->options['from'], 'started_at' => now()->toDateTimeString(), 'entities' => [], 'missing_codes' => [], 'totals' => []];

        $this->profiles = DB::table('pms_profiles')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)->pluck('id', 'legacy_id')->map(fn ($v) => (int) $v)->all();

        DB::beginTransaction();
        try {
            Audit::withSource(self::AUDIT_SOURCE, function () {
                foreach (array_keys(self::FILES) as $entity) {
                    if (! in_array($entity, $this->options['only'], true)) {
                        continue;
                    }
                    $file = $this->file(self::FILES[$entity]);
                    if (! $file) {
                        $this->report['entities'][$entity] = ['file' => null, 'note' => self::FILES[$entity].' dosyası yok, atlandı'];

                        continue;
                    }
                    $this->{'import'.ucfirst($entity)}($file);
                }
            });
            $this->options['dry_run'] ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $this->report['finished_at'] = now()->toDateTimeString();

        return $this->report;
    }

    // ---------------------------------------------------------------- profiller

    private function importProfiles(string $file): void
    {
        $this->report['entities']['profiles'] = array_diff_key($this->importProfileRows(self::rows($file), $file), ['batch_id' => 0]);
    }

    /**
     * Doğrudan veritabanından (ODBC) okunan PROISV satırları — Ayarlar → Fidelio aktarımı, dilim dilim (FidelioSyncService).
     * CSV aktarımıyla aynı kurallar. Varlık: profiles / reservations / guests / balances.
     *
     * @param  iterable<array<string, mixed>>  $rows
     * @param  array{from?: ?string, with_cancelled?: bool, balance_code?: string, ledgers?: list<string>}  $options
     * @return array<string, mixed> istatistik (+ batch_id, missing_codes, errors)
     */
    public function importFrom(string $entity, int $propertyId, iterable $rows, string $label, array $options = [], ?int $userId = null): array
    {
        $this->propertyId = $propertyId;
        $this->property = Property::query()->findOrFail($propertyId);
        $this->userId = $userId;
        $this->dir = '';
        $this->options = array_filter($options, fn ($v) => $v !== null) + ['dry_run' => false, 'only' => [$entity], 'from' => null, 'with_cancelled' => false,
            'balance_code' => '879', 'ledgers' => ['0']];
        $this->options['from'] ??= $this->property->current_business_date->toDateString();
        $this->report = ['entities' => [], 'missing_codes' => [], 'errors' => []];
        $this->lookups = [];
        $this->reservations = [];
        // Alt view'lar (kimlik bildirimi, bağ, kart) yalnız dilimin profillerini ister: lockProfiles onları okur. Bütün eşlemeyi her dilimde
        // okumak 317 bin profilde dilim başına ~0,4 sn ve ~250 MB idi (inceleme Dev3-5).
        $this->profiles = in_array($entity, ['identities', 'links', 'cards'], true) ? []
            : DB::table('pms_profiles')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)->pluck('id', 'legacy_id')->map(fn ($v) => (int) $v)->all();
        $method = match ($entity) {
            'profiles' => 'importProfileRows', 'reservations' => 'importReservationRows', 'guests' => 'importGuestRows', 'balances' => 'importBalanceRows',
            'identities' => 'importIdentityRows', 'links' => 'importLinkRows', 'cards' => 'importCardRows', 'stats' => 'importStatRows', 'late_stays' => 'importLateStayRows',
            default => throw new \InvalidArgumentException('Bilinmeyen varlık: '.$entity),
        };

        $rows = is_array($rows) ? $rows : iterator_to_array($rows, false);
        $this->folioless = $this->lockedProfiles = [];
        $this->sliced = true;
        try {
            if ($entity === 'reservations') {
                $this->raiseConfirmation($rows);
            }
            // Aktarımın değişiklik kaydı kaynağı "Fidelio aktarımı"dır, personel değil (QA ay); eşitleme kuralları değişmez
            $result = Audit::withSource(self::AUDIT_SOURCE, fn () => DB::transaction(function () use ($method, $rows, $label, $entity) {
                $this->lockSlice($entity, $rows);

                return $this->{$method}($rows, $label) + ['missing_codes' => $this->report['missing_codes'], 'errors' => $this->report['errors']];
            }));
            Audit::withSource(self::AUDIT_SOURCE, fn () => $this->openFolios());

            return $result;
        } finally {
            $this->sliced = false;
            $this->lockedProfiles = [];
            $this->childTables = self::PROFILE_CHILDREN;
        }
    }

    /** Dilim (importFrom) içinde mi: seri numarası ve folyo açma dilim işleminin dışında yapılır. */
    private bool $sliced = false;

    private const PROFILE_CHILDREN = ['pms_profile_addresses', 'pms_profile_communications', 'pms_profile_identities', 'pms_legacy_child_marks'];

    /** @var list<string> adımın denetlediği alt tablolar: profille birlikte bunlar kilitlenir (ötekine sorgu harcanmaz) */
    private array $childTables = self::PROFILE_CHILDREN;

    /** @var array<int, bool> bu dilimde kilitlenmiş profiller (true: alt kayıtlarıyla); kilit dilim bitene dek sürer, yeniden sorulmaz */
    private array $lockedProfiles = [];

    /** @var list<int> dilimde içeride olup ilk penceresi (folyosu) olmayan rezervasyonlar */
    private array $folioless = [];

    /**
     * Dilimin bütün satır kilitleri baştan ve tek sırayla: rezervasyonlar (paylaşım grupları, oda kardeşleri) → odalar (şimdiki ve hedef) →
     * oda tipleri → profiller; her adımda id sırasıyla. Ekran işlemleri de rezervasyon → oda → oda tipi sırasıyla kilitler, bu yüzden
     * birbirini yalnız beklerler, kilitlenme (1213) olmaz. Kilitler dilim bitene dek (WRITE_CHUNK kayıt) sürer. Açık bakiyede kilit yok: ekrandaki
     * harcama gibi folyo → rezervasyon sırasıyla yazar.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function lockSlice(string $entity, array $rows): void
    {
        $values = function (string ...$columns) use ($rows): array {
            $out = [];
            foreach ($rows as $row) {
                foreach ($columns as $column) {
                    $v = trim((string) ($row[$column] ?? ''));
                    if ($v !== '' && Str::upper($v) !== 'NULL') {
                        $out[$v] = true;
                    }
                }
            }

            return array_map('strval', array_keys($out));
        };
        $this->childTables = match ($entity) {
            'identities' => ['pms_profile_identities', 'pms_profile_addresses', 'pms_profile_communications', 'pms_legacy_child_marks'],
            'cards' => ['pms_profile_memberships', 'pms_legacy_child_marks'],
            'links' => ['pms_profile_relations', 'pms_legacy_child_marks'],
            'stats', 'late_stays' => [],
            default => self::PROFILE_CHILDREN,
        };
        switch ($entity) {
            case 'profiles':
                $this->lockProfiles($values('PROFILE_ID', 'MERGEDTO_PROFILE_ID', 'PRIMARY_CONTACT_ID'), $values('PROFILE_ID'));
                break;
            case 'identities':
                // Plakanın yazılacağı rezervasyonlar profillerden önce (ortak sıra: rezervasyon → oda → oda tipi → profil; inceleme Dev3-1).
                // Gece kimliğiyle tek sorgu (pms_res_nights_legacy_idx); eşleme dilim boyunca plaka yazımında kullanılır.
                $nights = [];
                foreach ($rows as $row) {
                    $night = trim((string) ($row['YDET_ID'] ?? ''));
                    if ($night !== '' && trim((string) ($row['ARACPLAKANO'] ?? '')) !== '') {
                        $nights[$night] = true;
                    }
                }
                $this->plateReservations = $nights ? DB::table('pms_reservation_nights')->where('property_id', $this->propertyId)
                    ->whereIn('legacy_id', array_map('strval', array_keys($nights)))->pluck('reservation_id', 'legacy_id')->map(fn ($v) => (int) $v)->all() : [];
                self::lockReservations(array_values(array_unique($this->plateReservations)));
                $this->lockProfiles($legacy = $values('PROFILE_ID'), $legacy);
                break;
            case 'cards': case 'stats': case 'late_stays':
                $this->lockProfiles($legacy = $values('PROFILE_ID'), $legacy);
                break;
            case 'links':
                $this->lockProfiles($values('PROFILE_ID', 'LINKED_PROFILE_ID'), $values('PROFILE_ID'));
                break;
            case 'guests':
                self::lockReservations($this->reservationIds($values('RESERVATION_ID')));
                $this->lockProfiles($values('MULTIGUEST_PROFILE_ID'), null);
                break;
            case 'reservations':
                $ids = $this->reservationIds($values('RESERVATION_ID'));
                // Gelen paylaşım numaralarının (gece başına) RS PMS'teki gruplarının üyeleri de: grup birleşmesi onlara da yazar
                if ($shares = self::shareGroupsOf($this->propertyId, self::shareNumbers($rows))) {
                    $ids = array_merge($ids, DB::table('pms_reservations')->where('property_id', $this->propertyId)->whereIn('share_group_id', $shares)->pluck('id')->map(fn ($v) => (int) $v)->all());
                }
                $numbers = array_map(fn ($n) => Str::upper((string) ($this->map['rooms'][$n] ?? $n)), $values('ROOMNUMBER'));
                $rooms = $numbers ? DB::table('pms_rooms')->where('property_id', $this->propertyId)->pluck('id', 'number')
                    ->filter(fn ($id, $number) => in_array(Str::upper((string) $number), $numbers, true))->values()->all() : [];
                self::lockReservations($ids, $rooms);
                // Tip kilidi yazmadan önce: ekleme yabancı anahtar için tipte paylaşımlı kilit alır, sonra müsaitlikte yazma kilidine geçmek kilitlenmedir
                AvailabilityService::lockRoomTypes($this->propertyId);
                $this->lockProfiles($values('PROFILE_ID', 'COMPANYNAME_ID', 'AGENTNAME_ID'), null);
                break;
        }
    }

    /**
     * Fidelio rezervasyon kimliklerinin RS PMS'teki kayıtları, oda kardeşleri (X-2, X-3, … oda sayısı düştüğü için fazla kalanlar da) dahil.
     *
     * @param  list<string>  $legacy
     * @return list<int>
     */
    private function reservationIds(array $legacy): array
    {
        if (! $legacy) {
            return [];
        }

        // Parçalı: kimlik başına bir LIKE; 1000'lik dilim tek sorguda SQLite'ın ifade derinliği sınırını (1000) aşar, MariaDB'de de uzar
        $out = [];
        foreach (array_chunk(array_values($legacy), 200) as $part) {
            array_push($out, ...DB::table('pms_reservations')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)
                ->where(function ($q) use ($part) {
                    $q->whereIn('legacy_id', $part);
                    foreach ($part as $id) {
                        $q->orWhere('legacy_id', 'like', $id.'-%');
                    }
                })->pluck('id')->map(fn ($v) => (int) $v)->all());
        }

        return array_values(array_unique($out));
    }

    /**
     * Profil satırlarını id sırasıyla kilitler; sonraki anonimlik / elle değişiklik denetimi dilim bitene dek geçerli kalır. Birleştirilmiş
     * profilin kalan profili de kilitlenir. $full: alt kayıtlarıyla yazma kilidi alınacaklar; null: hepsi yalnız paylaşımlı kilit
     * (rezervasyon profili yalnız gösterir, profil ekranı da rezervasyona dokunmaz).
     *
     * @param  list<string>  $legacy
     * @param  list<string>|null  $full
     */
    private function lockProfiles(array $legacy, ?array $full): void
    {
        foreach (array_chunk(array_values(array_filter($legacy, fn ($l) => ! isset($this->profiles[$l]))), 500) as $part) {   // eşleme okunduktan sonra açılmış
            $this->profiles += DB::table('pms_profiles')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)
                ->whereIn('legacy_id', $part)->pluck('id', 'legacy_id')->map(fn ($v) => (int) $v)->all();
        }
        $locked = [];
        for ($round = 0; $round < 3; $round++) {   // kilit beklenirken birleştirildiyse yeni kalan profil de
            $chain = $this->chains($legacy);
            $ids = array_diff(array_unique(array_merge([], ...array_values($chain))), $locked);
            if (! $ids) {
                return;
            }
            sort($ids);
            $children = array_flip(array_merge([], ...array_values(array_intersect_key($chain, array_flip($full ?? [])))));
            foreach ($ids as $id) {
                $row = DB::table('pms_profiles')->where('id', $id);
                $full === null ? $row->sharedLock()->value('id') : $row->lockForUpdate()->value('id');
                $locked[] = $id;
                if ($full !== null) {
                    $this->lockedProfiles[$id] ??= false;
                }
            }
            foreach ($ids as $id) {
                if (isset($children[$id])) {
                    $this->lockProfile($id);
                }
            }
        }
    }

    /**
     * Fidelio kimliği → [RS PMS profili, birleştirildiği profiller …] (RS PMS'te olmayan yer almaz).
     *
     * @param  list<string>  $legacy
     * @return array<string, list<int>>
     */
    private function chains(array $legacy): array
    {
        $chain = [];
        foreach ($legacy as $l) {
            if (isset($this->profiles[$l])) {
                $chain[$l] = [$this->profiles[$l]];
            }
        }
        for ($i = 0, $open = $chain; $open && $i < 10; $i++) {
            $next = DB::table('pms_profiles')->whereIn('id', array_unique(array_map(fn (array $ids) => end($ids), $open)))->whereNotNull('merged_into_id')->pluck('merged_into_id', 'id')->all();
            $open = array_filter($open, fn ($ids) => isset($next[end($ids)]));
            foreach ($open as $l => $ids) {
                $open[$l] = $chain[$l] = [...$ids, (int) $next[end($ids)]];
            }
        }

        return $chain;
    }

    /**
     * Onay numarası serisi gelen Fidelio numaralarının üstüne, dilimden önce ve ayrı kısa işlemde taşınır: seri satırı dilim boyunca kilitli
     * kalsaydı, numarayı önce alıp oda tipini bekleyen yeni rezervasyon ekranıyla kilitlenirdi.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function raiseConfirmation(array $rows): void
    {
        $max = $this->maxConfirmation();
        foreach ($rows as $row) {
            $departure = self::date($this->s($row, 'DEPARTUREDATE'));
            if ($departure !== null && ($departure >= $this->options['from'] || in_array((int) $this->s($row, 'CALCULATEDSTATUS', '0'), [2, 3, 4, 8], true))) {
                $max = max($max, (int) $this->s($row, 'RESERVATION_ID', '0'));
            }
        }
        if ($max) {
            DB::transaction(fn () => $this->bumpConfirmation($max));
        }
    }

    private function maxConfirmation(): int
    {
        return (int) DB::table('pms_reservations')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)
            ->pluck('confirmation_number')->map(fn ($n) => (int) preg_replace('/\D.*$/', '', (string) $n))->max();
    }

    private function bumpConfirmation(int $max): void
    {
        $sequence = fn () => DB::table('pms_number_sequences')->where('property_id', $this->propertyId)->where('type', 'confirmation');
        if (! $sequence()->exists()) {
            $this->numbers->next($this->propertyId, 'confirmation');   // seri yoksa açılır
        }
        $sequence()->where('next_number', '<=', $max)->update(['next_number' => $max + 1]);
    }

    /**
     * İçeride olup folyosu olmayan rezervasyonların ilk penceresi, dilim bittikten sonra kısa işlemlerle: folyo numarası serisi dilim boyunca
     * kilitli kalırsa aynı anda harcama yazan / giriş yapan ekranla kilitlenme olur. Yarıda kalırsa rezervasyonun sonraki okunuşunda açılır.
     */
    private function openFolios(): void
    {
        foreach (array_unique($this->folioless) as $id) {
            $reservation = Reservation::query()->find($id);
            if ($reservation && ! DB::table('pms_folios')->where('reservation_id', $id)->where('window', 1)->exists()) {
                $this->folios->window($reservation, 1);
            }
        }
        $this->folioless = [];
    }

    /** @param iterable<array<string, mixed>> $rows */
    private function importProfileRows(iterable $rows, string $file): array
    {
        $batch = $this->batch('profiles', $file);
        $stats = ['read' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'protected' => 0, 'truncated' => 0, 'by_type' => [], 'skipped_reasons' => []];
        $links = [];
        foreach ($rows as $row) {
            $stats['read']++;
            $legacy = $this->s($row, 'PROFILE_ID');
            if ($legacy === null) {
                $stats['skipped']++;

                continue;
            }
            try {
                $this->track();
                $this->touched['PROFILE_ID'] = true;
                $known = $this->profiles[$legacy] ?? $this->existingProfile($legacy);
                if ($known !== null) {
                    $this->profiles[$legacy] = $known;
                    $this->lockWithSurvivor($known);   // önce kilit, sonra anonimlik denetimi, sonra ham kayıt ve yazma
                    $this->lockProfile($known);
                }
                if ($known !== null && $this->anonymized([$known])) {
                    $stats['skipped']++;   // KVKK: anonimleştirilmiş profil yeniden doldurulmaz
                    $stats['skipped_reasons']['anonymized'] = ($stats['skipped_reasons']['anonymized'] ?? 0) + 1;

                    continue;
                }
                $manual = $known !== null && $this->mergedInPms($known, $legacy);   // ham kayıt yenilenmeden önce
                if ($known !== null && ! $manual && $this->unlinkFidelioMerge($known, $legacy, $target = $this->s($row, 'MERGEDTO_PROFILE_ID'), $this->s($row, 'MERGETIME'))) {
                    $stats['unmerged'] = ($stats['unmerged'] ?? 0) + 1;
                    if ($target !== null && $target !== $legacy) {
                        $links[] = [$known, 'merged_into_id', $target];   // profil RS PMS'te değişmiş diye yazılmasa da yeni hedef
                    }
                }
                // Ham kayıt her okumada güncellenir: kayıt RS PMS'teki değişiklik yüzünden yazılmasa da
                LegacyRawRecords::store($this->propertyId, 'profiles', 'PRO_ISV_PROFILEINFO', $legacy, [$row]);
                [$id, $created] = DB::transaction(fn () => $this->saveProfile($legacy, $row, $manual));
                if ($created === null) {   // RS PMS'te elle değiştirilmiş ya da birleştirilmiş: üzerine yazılmaz
                    $stats['skipped']++;
                    $stats['skipped_reasons']['changed_in_rs_pms'] = ($stats['skipped_reasons']['changed_in_rs_pms'] ?? 0) + 1;

                    continue;
                }
                $stats[$created ? 'created' : 'updated']++;
                $stats['protected'] += $this->guarded || $this->kept ? 1 : 0;   // alt kaydı RS PMS'te değişmiş / izsiz farklı, o kısım yazılmadı
                $stats['kept_unmarked'] = ($stats['kept_unmarked'] ?? 0) + ($this->kept ? 1 : 0);
                $stats['truncated'] += in_array('truncated', array_column($this->issues, 1), true) ? 1 : 0;
                $type = DB::table('pms_profiles')->where('id', $id)->value('type');
                $stats['by_type'][$type] = ($stats['by_type'][$type] ?? 0) + 1;
                foreach (['merged_into_id' => 'MERGEDTO_PROFILE_ID', 'primary_contact_profile_id' => 'PRIMARY_CONTACT_ID'] as $column => $source) {
                    if (($target = $this->s($row, $source)) !== null && $target !== $legacy) {
                        $links[] = [$id, $column, $target];
                    }
                }
                $this->gaps->record($this->propertyId, 'profiles', 'PRO_ISV_PROFILEINFO', $legacy, [$row], $this->touched, $created, $this->issues);
            } catch (Throwable $e) {
                LockConflict::rethrow($e);   // 1205 / 1213: kayıt hatası değil, parti geri alınır ve yeniden denenir
                if (isset($this->profiles[$legacy]) && ! DB::table('pms_profiles')->where('id', $this->profiles[$legacy])->exists()) {
                    unset($this->profiles[$legacy]);   // geri alınan yeni kayıt
                }
                $stats['failed']++;
                $this->error($batch, $legacy, SafeError::of($e));
            }
        }
        // İkinci geçiş: birleştirilmiş profilin hedefi, şirketin ana kişisi (hedef bu dosyada / dilimde ya da daha önce aktarılmışsa)
        $linked = 0;
        foreach ($links as [$id, $column, $target]) {
            if (isset($this->profiles[$target])) {
                if ($column === 'merged_into_id' && ! $this->mergeable((int) $id, $target)) {
                    continue;
                }
                DB::table('pms_profiles')->where('id', $id)->update([$column => $this->profiles[$target]]);
                $linked++;
            }
        }
        $stats['links'] = $linked;
        $this->gaps->flush();
        $this->finish($batch, $stats);
        $stats['batch_id'] = $batch;

        return $stats;
    }

    /** @return array{0: int, 1: ?bool} profil id, yeni mi (null: RS PMS'te işlem görmüş, yazılmadı) */
    private function saveProfile(string $legacy, array $row, bool $manual = false): array
    {
        $existing = $this->profiles[$legacy] ?? $this->existingProfile($legacy);   // eşleme okunduktan sonra (canlı eşitleme) açılmış olabilir
        if ($existing !== null) {
            $this->lockProfile($existing);   // A2: önce kilit, sonra denetim, sonra yazma
        }
        if ($existing !== null && ($manual || $this->changedInPms($existing, $this->s($row, 'MERGEDTO_PROFILE_ID') !== null))) {
            return [$existing, null];
        }
        $category = (int) $this->s($row, 'PROFILE_INTERNALCATEGORY');
        $type = match ($category) {
            1, 5, 6 => 'company', 2 => 'travel_agent', 3 => 'source', 4 => 'individual',
            default => (int) $this->s($row, 'PROFILE_TYPE') === 1 ? 'company' : 'individual',
        };
        $individual = $type === 'individual';
        $name1 = $this->s($row, 'NAME1');
        // Suite8 PROISV'de ad çoğunlukla NAME3'te, NAME2 boş (Node-RED raporu); NAME2 doluysa NAME3 ikinci ad
        $name3 = $this->s($row, 'NAME3');
        $name2 = $this->s($row, 'NAME2') ?? $name3;
        $middle = $this->s($row, 'NAME2') !== null ? $name3 : null;
        $full = $this->s($row, 'GUESTFULLNAME');
        $display = $individual ? trim(($name1 ?? '').($name2 ? ', '.$name2 : ''), ', ') : ($name1 ?? $full ?? '');
        if ($display === '') {
            $display = $full ?? $legacy;
        }
        $sex = (int) $this->s($row, 'SEX');
        $status = match ((int) $this->s($row, 'ACTIVE_STATUS', '1')) {
            0 => 'inactive', 3 => 'terminated', 4 => 'merged', default => 'active',
        };

        $data = [
            'property_id' => $this->propertyId, 'type' => $type, 'status' => $status,
            'last_name' => $individual ? $this->cut($name1, 100, 'NAME1') : null,
            'first_name' => $individual ? $name2 : null,
            'middle_name' => $individual ? $middle : null,
            'company_name' => $individual ? null : $this->cut($display, 150, 'NAME1'),
            'display_name' => $display,   // uzunsa fit() keser ve "kesildi" raporlar (sessiz kısaltma yok)
            'salutation' => $this->s($row, 'ADDRESSGREETING'),
            'letter_greeting' => $this->s($row, 'LETTERGREETING'),
            'gender' => $sex === 1 ? 'male' : ($sex === 2 ? 'female' : null),
            'language_code' => $this->language($this->s($row, 'PROFILELANGUAGE')),
            'birth_date' => self::birthDate($this->s($row, 'BIRTHDATE')),
            'wedding_date' => self::date($this->s($row, 'WEDDINGDAY')),
            'nationality_code' => $this->country($this->s($row, 'NATION')),
            'vip_level_id' => $this->lookup('vip_levels', 'pms_vip_levels', $this->s($row, 'VIPCODE'), false),
            'tax_office' => $this->s($row, 'TAXOFFICE'),
            'tax_number' => $this->s($row, 'TAXNUMBER'),
            'occupation' => $this->s($row, 'OCCUPATION'),
            'no_mailing' => self::bool($this->s($row, 'NOMAILING')),
            'no_emailing' => self::bool($this->s($row, 'NOEMAILING')),
            'store_private_data' => self::bool($this->s($row, 'STOREPRIVATEDATA'), true),
            'origin_hotel_name' => $this->s($row, 'ORIGINATED_HOTEL_NAME'),
            'origin_hotel_legacy_id' => $this->s($row, 'ORIGINATED_HOTEL_ID'),
            'merged_at' => self::dateTime($this->s($row, 'MERGETIME')),
            'legacy_system' => self::SYSTEM, 'legacy_id' => $legacy,
            'legacy_global_id' => $this->s($row, 'PROFILE_GLOBALID'),
            'legacy_created_by' => $this->s($row, 'CREATED_USER'),
            'legacy_updated_by' => $this->s($row, 'LASTUPDATEUSERNAME') ?? $this->s($row, 'LASTUPDATEUSER'),
            'updated_at' => self::dateTime($this->s($row, 'LASTUPDATETIME')) ?? now(),
        ];

        $data = $this->fit('pms_profiles', $data);
        $id = $existing;
        $created = $id === null;
        if ($created) {
            try {
                $id = (int) DB::table('pms_profiles')->insertGetId($data + ['created_at' => self::dateTime($this->s($row, 'CREATIONDATE')) ?? now(), 'created_by' => $this->userId]);
            } catch (UniqueConstraintViolationException) {   // (tesis, sistem, eski kimlik) tekil: yarışta var olan satır kullanılır
                $id = (int) $this->existingProfile($legacy);
                $created = false;
                DB::table('pms_profiles')->where('id', $id)->update($data);
            }
            $this->profiles[$legacy] = $id;
        } else {
            $this->profiles[$legacy] = $id;
            DB::table('pms_profiles')->where('id', $id)->update($data);
        }

        // Birincil adres
        $address = array_filter([
            'line1' => $this->s($row, 'STREET1'), 'line2' => $this->s($row, 'STREET2'), 'line3' => $this->s($row, 'STREET3'),
            'city' => $this->s($row, 'CITY'), 'postal_code' => $this->s($row, 'ZIPCODE'), 'state' => $this->s($row, 'STATE_SHORTDESC'),
            'country_code' => $this->country($this->s($row, 'COUNTRY')),
        ], fn ($v) => $v !== null);
        // Alt kayıtlar yalnız RS PMS'te değişmemişse yazılır (LegacyChildMarks: personel, tarama, birleştirme, API değişikliği korunur)
        $address = $this->fit('pms_profile_addresses', $address);
        $ours = $address && ! $created ? (array) DB::table('pms_profile_addresses')->where('profile_id', $id)->where('is_primary', true)->first() : [];
        $same = $ours && array_filter($address, fn ($v, $k) => (string) ($ours[$k] ?? '') !== (string) $v, ARRAY_FILTER_USE_BOTH) === [];
        if ($address && $this->childWritable($id, 'address', $created, $same, 'STREET1', implode(', ', $address))) {
            $existing = DB::table('pms_profile_addresses')->where('profile_id', $id)->where('is_primary', true)->value('id');
            $existing
                ? DB::table('pms_profile_addresses')->where('id', $existing)->update($address + ['updated_at' => now()])
                : DB::table('pms_profile_addresses')->insert($address + ['profile_id' => $id, 'type' => $individual ? 'home' : 'business', 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->marks->save($id, 'address');
        }

        // İletişim: her tür için birincil kayıt
        foreach (['email' => 'EMAIL', 'phone' => 'TELEPHONE', 'mobile' => 'MOBILETELEPHONE', 'fax' => 'FAX', 'web' => 'WEBSITE'] as $kind => $column) {
            $value = $this->s($row, $column);
            if ($value === null) {
                continue;
            }
            $values = ['value' => $this->cut($value, 150, $column), 'value_normalized' => in_array($kind, ['email', 'web'], true) ? Str::lower($value) : Phone::normalize($value, $this->propertyId),
                'is_primary' => true, 'updated_at' => now()];
            $same = ! $created && DB::table('pms_profile_communications')->where('profile_id', $id)->where('type', $kind)->orderByDesc('is_primary')->value('value_normalized') === $values['value_normalized'];
            if (! $this->childWritable($id, 'comm_'.$kind, $created, $same, $column, $value)) {
                continue;
            }
            $values = $this->fit('pms_profile_communications', $values);
            $existing = DB::table('pms_profile_communications')->where('profile_id', $id)->where('type', $kind)->orderByDesc('is_primary')->value('id');
            $existing
                ? DB::table('pms_profile_communications')->where('id', $existing)->update($values)
                : DB::table('pms_profile_communications')->insert($values + ['profile_id' => $id, 'type' => $kind, 'created_at' => now()]);
            $this->marks->save($id, 'comm_'.$kind);
        }

        // Kimlik belgeleri (düz, docs/27 §27.9; aynı numara ikinci kez eklenmez, özetle bulunur)
        $documents = [];
        if ($number = $this->s($row, 'PERSONAL_DOC_NUMBER')) {
            $documents[] = [$this->documentType($this->s($row, 'PERSONAL_DOC_TYPE'), $data['nationality_code'], $number), $number];
        }
        if (($number = $this->s($row, 'TCIDNO')) && ! in_array($number, array_column($documents, 1), true)) {   // IDC ile aynı TC iki kez yazılmaz
            $documents[] = ['tc_id', $number];
        }
        $same = ! $created && $documents && (count($documents) === DB::table('pms_profile_identities')->where('profile_id', $id)
            ->whereIn('document_number_hash', array_map(fn ($d) => ProfileService::documentHash($d[1]), $documents))->distinct()->count('document_number_hash')
            || DB::table('pms_profile_identities')->where('profile_id', $id)->pluck('document_number')->contains(fn ($n) => PlainData::unreadable($n)));   // okunamayan numara onarılır
        if ($documents && $this->childWritable($id, 'documents', $created, $same, 'PERSONAL_DOC_NUMBER', implode(', ', array_column($documents, 1)))) {
            foreach ($documents as [$docType, $number]) {   // okunamayan eski numara yenisiyle değişir
                $country = match ($docType) {
                    'tc_id' => 'TR', 'kktc_id' => 'KK', default => $data['nationality_code']
                };
                if ($docType !== 'id_card') {   // ae: tanınmayan koddan kimlik kartı yazılmış belge, kod eşlenince yeniden okumada doğru türe geçer
                    DB::table('pms_profile_identities')->where('profile_id', $id)->where('document_number_hash', ProfileService::documentHash($number))
                        ->where('document_type', 'id_card')->update(['document_type' => $docType, 'issuing_country' => $country, 'updated_at' => now()]);
                }
                ProfileService::storeDocument($id, $docType, $number, ['issuing_country' => $country]);
            }
            $this->marks->save($id, 'documents');
        }
        foreach (array_merge(['address', 'documents', 'memberships', 'relations'], array_map(fn ($k) => 'comm_'.$k, ['email', 'phone', 'mobile', 'fax', 'web'])) as $kind) {
            // Bağ ve kartı profil satırı bilmez: izsiz eski profilde onların izi kendi adımında (Fidelio'yla karşılaştırılarak) konur
            if (! in_array($kind, $this->kept, true) && ($created || ! in_array($kind, ['relations', 'memberships'], true))) {
                $this->marks->init($id, $kind, $created);   // Fidelio'da boş tür de izlenir: sonradan RS PMS'te eklenen korunur
            }
        }

        return [$id, $created];
    }

    /**
     * Profil ve alt kayıtlarının satır kilidi (profil → adres → iletişim → belge → iz sırası; kart ve bağ kendi adımlarında; ekrandan kayıt da profil
     * satırını önce kilitler). Kilit dilim işleminin sonuna dek sürer.
     * Denetim (elle değişiklik, iz) bu kilitten sonra okunur: arada personelin kaydettiği değişiklik görülür, ezilmez (inceleme A2).
     */
    private function lockProfile(int $id): void
    {
        if ($this->lockedProfiles[$id] ?? false) {
            return;
        }
        if (! isset($this->lockedProfiles[$id])) {
            DB::table('pms_profiles')->where('id', $id)->lockForUpdate()->value('id');
        }
        foreach ($this->childTables as $table) {
            DB::table($table)->where('profile_id', $id)->orderBy('id')->lockForUpdate()->pluck('id');
        }
        if ($this->sliced) {
            $this->lockedProfiles[$id] = true;
        }
    }

    /**
     * Profil ve birleştirildiği profil(ler) tek sorguyla, id sırasıyla (birleştirmeyle aynı sıra). Kilit beklenirken
     * başka profile birleştirildiyse yeni kalan profil de (en çok 3 tur). Dilimde lockSlice zaten kilitlemiştir.
     */
    private function lockWithSurvivor(int $id): void
    {
        $locked = [];
        for ($round = 0; $round < 3; $round++) {
            $ids = array_values(array_diff([$id, ...$this->survivorsOf($id)], $locked, array_keys($this->lockedProfiles)));
            if (! $ids) {
                return;
            }
            sort($ids);
            DB::table('pms_profiles')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
            array_push($locked, ...$ids);
        }
    }

    /** @return list<int> birleştirildiği profil(ler), sonuncusu kalan profil */
    private function survivorsOf(int $id): array
    {
        $out = [];
        while (($next = DB::table('pms_profiles')->where('id', $id)->value('merged_into_id')) !== null && ! in_array((int) $next, $out, true)) {
            $out[] = $id = (int) $next;
        }

        return $out;
    }

    /**
     * Fidelio'da birleştirme geri alındı ya da hedefi değişti (MERGEDTO_PROFILE_ID): aktarımın kurduğu bağ kaldırılır, yeni hedef varsa
     * ikinci geçişte bağlanır. Yalnız kaynağı kesinse: önceki okumanın ham kaydındaki MERGEDTO bugünkü bağın hedefi. Çağıran RS PMS'te
     * birleştirilmediğini denetlemiştir (mergedInPms). Elle yapılan ya da kaynağı belirsiz bağa dokunulmaz.
     */
    private function unlinkFidelioMerge(int $id, string $legacy, ?string $target, ?string $mergeTime): bool
    {
        $linked = DB::table('pms_profiles')->where('id', $id)->value('merged_into_id');
        if ($linked === null) {
            return false;
        }
        $before = trim((string) (LegacyRawRecords::get($this->propertyId, 'profiles', $legacy)['common']['MERGEDTO_PROFILE_ID'] ?? ''));
        if ($before === '' || $before === (string) $target || ($this->profiles[$before] ?? $this->existingProfile($before)) !== (int) $linked) {
            return false;
        }
        $survivors = $this->survivorsOf($id);
        DB::table('pms_profiles')->where('id', $id)->update(['merged_into_id' => null, 'merged_at' => self::dateTime($mergeTime)]);
        DB::table('pms_profiles')->where('id', $id)->where('status', 'merged')->update(['status' => 'active']);
        // Fidelio geçmiş konaklamaları: zincir izlenerek eski kalan profile yazılmış satırlar bu profile döner (kendisinin ve ona
        // birleştirilmişlerin Fidelio numaralarıyla); yeni hedefe bağlanırsa kart okuma anında izler (ProfileHistory). Satır silinmez.
        if ($survivors && ($numbers = LegacyStays::legacyIdsOf($id))) {
            DB::table(LegacyStays::TABLE)->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)->whereIn('profile_legacy_id', $numbers)
                ->whereIn('profile_id', $survivors)->update(['profile_id' => $id, 'updated_at' => now()]);
        }
        // Özetler ayrılır: eski kalan profilden düşer, profilin kendisine döner
        if (DB::table('pms_legacy_profile_stats')->where('profile_id', $id)->exists() || DB::table('pms_legacy_late_stays')->where('profile_id', $id)->exists()) {
            $this->restat((int) end($survivors));
            $this->restat($id);
        }

        return true;
    }

    /**
     * RS PMS ekranında birleştirilmiş mi. Kalıcı işaret merged_at: ekran birleştirme anını, aktarım Fidelio'nun MERGETIME değerini (boşsa boş)
     * yazar; önceki ham kayıttaki MERGETIME'dan farklıysa birleştirme RS PMS'indir. Değişiklik kaydı da bakılır, ama saklama süresi dolunca
     * silinir (DailyHousekeeping).
     */
    private function mergedInPms(int $id, string $legacy): bool
    {
        $profile = DB::table('pms_profiles')->where('id', $id)->first(['merged_into_id', 'merged_at']);
        if ($profile?->merged_into_id === null) {
            return false;
        }
        $fidelio = self::dateTime(LegacyRawRecords::get($this->propertyId, 'profiles', $legacy)['common']['MERGETIME'] ?? null);
        if ($profile->merged_at !== null && self::dateTime((string) $profile->merged_at) !== $fidelio) {
            return true;
        }

        return DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('auditable_id', $id)->where('new_values', 'like', '%"merged_into_id"%')->exists();
    }

    /** Fidelio birleştirmesi bağlanabilir mi: var olan bağ (ör. RS PMS'te elle) ezilmez. */
    private function mergeable(int $id, string $target): bool
    {
        $to = $this->profiles[$target];
        $this->lockWithSurvivor($to);   // CSV yolunda hedef kilitli değil: ekranda süren birleştirmenin bitmesi beklenir
        $linked = DB::table('pms_profiles')->where('id', $id)->value('merged_into_id');

        return $linked === null || (int) $linked === $to;
    }

    /**
     * Ortak kilit sırası (ekran işlemleriyle aynı): rezervasyonlar ve paylaşım gruplarının bütün üyeleri id sırasıyla, sonra odaları id
     * sırasıyla. Yalnız tek satırı kilitlemek paylaşımlı odada ekranla ters sıra (1213) doğurur.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $rooms  ek (hedef) odalar
     */
    public static function lockReservations(array $ids, array $rooms = []): void
    {
        $groups = ! $ids ? [] : DB::table('pms_reservations')->whereIn('id', $ids)->whereNotNull('share_group_id')->distinct()->pluck('share_group_id')->all();
        $all = $groups ? array_merge($ids, DB::table('pms_reservations')->whereIn('share_group_id', $groups)->pluck('id')->all()) : $ids;
        $all = array_unique(array_map('intval', $all));
        sort($all);
        foreach ($all as $id) {
            $rooms[] = DB::table('pms_reservations')->where('id', $id)->lockForUpdate()->value('room_id');
        }
        $rooms = array_unique(array_map('intval', array_filter($rooms)));
        sort($rooms);
        foreach ($rooms as $room) {
            DB::table('pms_rooms')->where('id', $room)->lockForUpdate()->value('id');
        }
    }

    private function existingProfile(string $legacy): ?int
    {
        $id = DB::table('pms_profiles')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)->where('legacy_id', $legacy)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Listeden anonimleştirilmiş profiller (KVKK: hiçbir aktarım yolu yeniden doldurmaz).
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function anonymized(array $ids): array
    {
        return DB::table('pms_profiles')->whereIn('id', $ids)->whereNotNull('anonymized_at')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * RS PMS'e rezervasyon olarak alınmayanların (kesimden önce ayrılmış, çıkmış 5/6/9, no-show 13, alınmayan iptal) ham kaydı, gece
     * satırlarıyla: Fidelio bu kayıtlar için yeniden okunmaz, parti geçmişe doğru boşuna ilerlemez. Rezervasyon listesine, müsaitliğe,
     * istatistiğe girmez. KVKK: misafiri anonim olanın ham kaydı yazılmaz (anonimleştirmede misafir profilinden bulunup silinir).
     *
     * @param  array<string, list<array<string, mixed>>>  $past
     */
    private function storeRawOnly(array $past): int
    {
        if (! $past) {
            return 0;
        }
        // KVKK denetimi profil başına bir kez (birleştirilmiş profil kalan profile izlenir); RS PMS'te daha önce aktarılmış olanlar ayrıca
        // bağlı profilleriyle (anonymizedReservation)
        $anonymous = [];
        foreach (array_unique(array_map(fn ($rows) => (string) $this->s($rows[0], 'PROFILE_ID'), $past)) as $profile) {
            $current = $profile !== '' ? $this->current($profile) : null;
            $anonymous[$profile] = $current !== null && $this->anonymizedLocked([$current]) !== [];
        }
        $known = [];
        foreach (array_chunk(array_map('strval', array_keys($past)), 500) as $part) {
            foreach (DB::table('pms_reservations')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)->whereIn('legacy_id', $part)
                ->pluck('legacy_id') as $legacy) {
                $known[(string) $legacy] = true;
            }
        }
        $n = 0;
        foreach ($past as $legacy => $rows) {
            $profile = (string) $this->s($rows[0], 'PROFILE_ID');
            if ($anonymous[$profile] || (isset($known[(string) $legacy]) && $this->anonymizedReservation((string) $legacy, $profile))) {
                continue;
            }
            usort($rows, fn ($a, $b) => strcmp((string) self::date($this->s($a, 'DETAIL_DATE')), (string) self::date($this->s($b, 'DETAIL_DATE'))));
            LegacyRawRecords::store($this->propertyId, 'reservations', 'PRO_ISV_RESERVATIONINFO', (string) $legacy, $rows);
            // Geçmiş konaklama (salt okunur, profil kartında): RS PMS'te rezervasyonu varsa o kazanır, yazılmaz
            if (! isset($known[(string) $legacy]) && ($stay = LegacyStays::values($this->propertyId, (string) $legacy, $rows, $this->property->base_currency))) {
                LegacyStays::store($stay, $this->current($profile));
                $this->historyWritten++;
            }
            $n++;
        }

        return $n;
    }

    /**
     * Fidelio paylaşım numarası (SHARENUMBER) → RS PMS paylaşım grubu.
     *
     * - Fidelio numarayı GECEYE verir (oda-gecesi kimliği; canlı veri 22.12.2026: iki ortak konaklamada her gece ayrı numara). Bir
     *   rezervasyonun bütün gecelerindeki numaralar okunur; herhangi bir numarası ortak olanlar aynı gruptur (geliş günleri farklı olsa da).
     *   Numara → grup eşlemesi pms_legacy_share_numbers'ta: sonraki partide gelen ilk gelenin grubuna katılır, zincir (A–B, B–C) birleşir.
     * - Grup numarası ayrı aralıkta (SHARE_OFFSET + ilk numara): RS PMS'te elle kurulan grup en küçük rezervasyon id'sini alır
     *   (ReservationService::share); aynı sayı olsa ilgisiz rezervasyonlar birleşirdi.
     */
    public const SHARE_OFFSET = 9_000_000_000;

    public const SHARE_TABLE = 'pms_legacy_share_numbers';

    /**
     * Rezervasyonun etkin Fidelio durumu: durum metninde NO SHOW → 13; RESERVATIONSTATUS 3 ya da metinde CANCEL → 12 (Fidelio iptal);
     * yoksa CALCULATEDSTATUS. Aktarım ve geçmiş konaklama (LegacyStays) aynı kuralı kullanır.
     */
    public static function statusCalc(?string $calc, ?string $text, ?string $reservationStatus): int
    {
        $text = Str::upper(trim((string) $text));
        if (preg_match('/NO[\s_-]?SHOW/', $text)) {
            return 13;
        }
        $rs = trim((string) $reservationStatus);
        if (($rs !== '' && (int) $rs === 3) || str_contains($text, 'CANCEL')) {
            return 12;
        }

        return (int) trim((string) $calc);
    }

    /** Günübirlik: Fidelio CALCULATEDSTATUS 7 / 8 ya da geliş = ayrılış. */
    public static function dayUse(int $calc, ?string $arrival, ?string $departure): bool
    {
        return in_array($calc, [7, 8], true) || ($arrival !== null && $arrival === $departure);
    }

    /** @param list<array<string, mixed>> $rows gece satırları @return list<int> */
    public static function shareNumbers(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $v = trim((string) ($row['SHARENUMBER'] ?? ''));
            if (ctype_digit($v) && (int) $v > 0) {
                $out[(int) $v] = true;
            }
        }
        $out = array_keys($out);
        sort($out);

        return $out;
    }

    /**
     * Numaraların RS PMS'teki grupları (yazmaz).
     *
     * @param  list<int>  $numbers
     * @return list<int>
     */
    public static function shareGroupsOf(int $propertyId, array $numbers, string $system = self::SYSTEM): array
    {
        $out = [];
        foreach (array_chunk($numbers, 500) as $part) {
            array_push($out, ...DB::table(self::SHARE_TABLE)->where('property_id', $propertyId)->where('legacy_system', $system)->whereIn('share_number', $part)
                ->pluck('share_group_id')->map(fn ($v) => (int) $v)->all());
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /** Satırların paylaşım grubu, yazmadan (canlı eşitlemede oda doluluk denetimi): var olan grup ya da yazılınca alacağı numara. */
    public static function shareGroupFor(int $propertyId, array $rows, string $system = self::SYSTEM): ?int
    {
        $numbers = self::shareNumbers($rows);

        return $numbers ? (self::shareGroupsOf($propertyId, $numbers, $system)[0] ?? self::SHARE_OFFSET + $numbers[0]) : null;
    }

    /**
     * Grubu bulur / açar ve eşlemeyi yazar; birden çok grup birleşiyorsa (zincir) en küçüğünde toplanır, öteki grupların rezervasyonları
     * da taşınır (dilimde lockSlice bunları baştan kilitler).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function claimShareGroup(array $rows): ?int
    {
        $numbers = self::shareNumbers($rows);
        if (! $numbers) {
            return null;
        }
        $groups = self::shareGroupsOf($this->propertyId, $numbers);
        $group = $groups[0] ?? self::SHARE_OFFSET + $numbers[0];
        if ($merge = array_values(array_diff($groups, [$group]))) {
            DB::table('pms_reservations')->where('property_id', $this->propertyId)->whereIn('share_group_id', $merge)->update(['share_group_id' => $group, 'updated_at' => now()]);
            DB::table(self::SHARE_TABLE)->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)->whereIn('share_group_id', $merge)
                ->update(['share_group_id' => $group]);
        }
        $known = [];
        foreach (array_chunk($numbers, 500) as $part) {
            foreach (DB::table(self::SHARE_TABLE)->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)->whereIn('share_number', $part)->pluck('share_number') as $n) {
                $known[(int) $n] = true;
            }
        }
        $new = array_map(fn ($n) => ['property_id' => $this->propertyId, 'legacy_system' => self::SYSTEM, 'share_number' => $n, 'share_group_id' => $group],
            array_values(array_filter($numbers, fn ($n) => ! isset($known[$n]))));
        foreach (array_chunk($new, 500) as $part) {
            DB::table(self::SHARE_TABLE)->insert($part);
        }

        return $group;
    }

    /** Folyo satırının işaretli tutarı (harcama +, ödeme −). CDT yoksa (PRO_ISV_POSTINGS): 900 ve üstü ödeme kodları alacak. */
    private function signedBalance(array $row): float
    {
        $amount = self::number($this->s($row, 'POSTING_SUMUPAMOUNT')) ?? 0.0;
        $cdt = $this->s($row, 'CDT');

        return $cdt !== null ? ((int) $cdt === 5 ? -$amount : $amount) : ((int) $this->s($row, 'POSTING_DC_NUMBER', '0') >= 900 ? -abs($amount) : $amount);
    }

    /** Rezervasyonun misafiri anonim mi: Fidelio profili ya da daha önce aktarılmış rezervasyonun bağlı profili. */
    private function anonymizedReservation(string $legacy, ?string $profileLegacy): bool
    {
        $ids = DB::table('pms_reservations')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)->where('legacy_id', $legacy)
            ->whereNotNull('profile_id')->pluck('profile_id')->map(fn ($v) => (int) $v)->all();
        if ($profileLegacy !== null && ($current = $this->current($profileLegacy)) !== null) {
            $ids[] = $current;
        }

        return $ids !== [] && $this->anonymizedLocked($ids) !== [];
    }

    /**
     * Ham kayıt için anonimlik denetimi kilitten sonra (booker_name gibi): profil satırı paylaşımlı kilitlenir, okuma ile ham kaydın yazımı
     * arasında anonimleştirme araya giremez. Dilimde bu profiller lockSlice'ta zaten kilitlidir (kilit yeniden alınmaz).
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function anonymizedLocked(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $free = array_values(array_filter($ids, fn ($id) => ! isset($this->lockedProfiles[$id])));
        if ($free) {
            sort($free);
            DB::table('pms_profiles')->whereIn('id', $free)->orderBy('id')->sharedLock()->pluck('id');
        }

        return $this->anonymized($ids);
    }

    /**
     * Profil RS PMS'te işlem gördü mü: personel düzenlemesi / birleştirme (değişiklik kaydı, kaynak elle) ya da Fidelio'da değil RS PMS'te
     * başka profile birleştirilmiş. Öyleyse yeniden aktarım üzerine yazmaz (Varsayılan (Suite8): canlı sistemdeki iş korunur).
     */
    private function changedInPms(int $profileId, bool $mergedInFidelio): bool
    {
        if (! $mergedInFidelio && DB::table('pms_profiles')->where('id', $profileId)->whereNotNull('merged_into_id')->exists()) {
            return true;
        }

        return DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('auditable_id', $profileId)
            ->whereNotIn('action', ['created', 'row_deleted'])   // silinen alt satırın izi (DeletedRows) profil alanı değişikliği değildir
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', 'manual'))->whereNotNull('user_id')->exists();
    }

    /**
     * PRO_GIYKIMBIL (giriş kimlik bildirimi): profil başına en son geliş kaydındaki TC kimlik no ve uyruk; RS PMS'te boş olan kimlik
     * ayrıntıları da (proisv-tam): baba / ana adı, doğum yeri ve tarihi, medeni hal, meslek (profil), seri no ve nüfus kaydı (TC belgesi),
     * ikamet adresi, telefon ve cep (alt kayıt izi yazılabilirse), araç plakası (o gecenin rezervasyonu). Dolu değerin üstüne yazılmaz.
     * Satırlar PROFILE_ID, GELISTARIHI2 DESC sıralı gelir; profilin ilk satırı kullanılır, plaka her satırın gecesine. Profilin bütün
     * bildirim satırları ham kayıtta (pms_legacy_raw_records, entity identities) ve veri farkında kalır.
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    private function importIdentityRows(iterable $rows, string $file): array
    {
        $stats = ['read' => 0, 'profiles' => 0, 'tc_added' => 0, 'nationality_set' => 0, 'unknown_profile' => 0, 'filled' => 0];
        $groups = [];
        foreach ($rows as $row) {
            $stats['read']++;
            $legacy = trim((string) ($row['PROFILE_ID'] ?? ''));
            if ($legacy !== '' && Str::upper($legacy) !== 'NULL') {
                $groups[$legacy][] = $row;
            }
        }
        foreach ($groups as $legacy => $list) {
            $legacy = (string) $legacy;
            $this->track();
            $row = $list[0];
            $this->s($row, 'PROFILE_ID');
            $id = $this->lockCurrent($legacy);
            if ($id !== null && $this->anonymized([$id])) {   // kilitten sonra: anonimleştirme beklenirken bitmiş olabilir; ham kayıt da yazılmaz
                $stats['anonymized'] = ($stats['anonymized'] ?? 0) + 1;

                continue;
            }
            if ($id === null) {
                $stats['unknown_profile']++;
            } else {
                $stats['profiles']++;
                $this->storeTcAndNation($id, $row, $stats);
                $stats['filled'] += $this->fillFromKbs($id, $list);
            }
            foreach (self::KBS_COMPARED as $column) {   // gösterim / türetilen kolonlar: profilde ya da rezervasyonda var, fark sayılmaz
                $this->touched[$column] = true;
            }
            LegacyRawRecords::store($this->propertyId, 'identities', 'PRO_GIYKIMBIL', $legacy, $list);
            $this->gaps->record($this->propertyId, 'identities', 'PRO_GIYKIMBIL', $legacy, $list, $this->touched, false, $this->issues);
        }
        $this->gaps->flush();

        return $stats + ['batch_id' => null];
    }

    /** @var array<string, int> kimlik bildirimi diliminde gece kimliği → plakası yazılacak rezervasyon (lockSlice) */
    private array $plateReservations = [];

    /** GIYKIMBIL'de RS PMS'te başka yerden gelen ya da türetilen kolonlar (docs/fidelio/kolon-kolon.md): veri farkında "saklanmıyor" sayılmaz. */
    private const KBS_COMPARED = ['DOGUMTARIHI', 'SIRANO', 'SOYADI', 'ADI', 'XCMS_XCOU_ID_NATION', 'UYRUK_KODU', 'GELISTARIHI', 'GELISTARIHI2',
        'AYRILISTARIHI', 'AYRILISTARIHI2', 'VERILENODANO', 'RESORT', 'YCAD_ID', 'YCAD_LONGDESC'];

    /** KBS medeni hali (RS PMS'in kendi PROISV view'ı gibi: E evli, B bekâr); tanınmayan değer veri farkına "tanınmayan kod" yazılır. */
    private function kbsMarital(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $v = Str::upper(Str::ascii($raw));
        $code = ['E' => 'married', 'B' => 'single'][$v] ?? null;   // dul / boşanmış kodu tahmin edilmez: gerçek kod veri farkında görülünce eşlenir
        if ($code === null) {
            $this->issues[] = ['MEDENIHALI', 'unknown_code', $raw];
        }

        return $code;
    }

    /** KBS cinsiyeti (E / ERKEK, K / KADIN; RS PMS'in PROISV view'ı da E / K yazar); tanınmayan değer veri farkına "tanınmayan kod" yazılır. */
    private function kbsGender(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $v = Str::upper(Str::ascii($raw));
        if (in_array($v, ['E', 'ERKEK', 'M', 'MALE'], true)) {
            return 'male';
        }
        if (in_array($v, ['K', 'KADIN', 'F', 'FEMALE'], true)) {
            return 'female';
        }
        $this->issues[] = ['CINSIYET', 'unknown_code', $raw];

        return null;
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $stats */
    private function storeTcAndNation(int $id, array $row, array &$stats): void
    {
        $tc = preg_replace('/\D/', '', (string) $this->s($row, 'TCKIMLIKNO', ''));
        $marked = $this->marks->marked($id, 'documents');
        $has = strlen($tc) === 11 && (DB::table('pms_profile_identities')->where('profile_id', $id)->where('document_number_hash', ProfileService::documentHash($tc))->exists()
            || DB::table('pms_profile_identities')->where('profile_id', $id)->where('document_type', 'tc_id')->pluck('document_number')
                ->contains(fn ($n) => PlainData::unreadable($n)));   // okunamayan (anahtarı kayıp) numara: RS PMS değeri yok sayılır, onarılır
        if (strlen($tc) === 11 && $tc[0] !== '0' && ! $marked && ! $has) {   // izsiz profil (eski 3): RS PMS'te yoksa eklenmez, raporlanır
            $stats['kept_unmarked'] = ($stats['kept_unmarked'] ?? 0) + 1;
        } elseif (strlen($tc) === 11 && $tc[0] !== '0' && $this->marks->writable($id, 'documents')) {
            if (ProfileService::storeDocument($id, 'tc_id', $tc, ['issuing_country' => 'TR'])) {
                $stats['tc_added']++;
            }
            $this->marks->save($id, 'documents');
        }
        $nation = $this->s($row, 'UYRUGU');
        if ($nation !== null && preg_match('/^(T\.?C\.?|TÜRK|TURK|TÜRKİYE|TURKIYE)$/u', Str::upper($nation))) {
            $nation = 'TR';
        }
        $code = $this->country($nation);
        if ($code !== null) {
            $stats['nationality_set'] += DB::table('pms_profiles')->where('id', $id)->whereNull('nationality_code')->update(['nationality_code' => $code, 'updated_at' => now()]);
        }
    }

    /**
     * Kimlik bildiriminden RS PMS'te boş olan alanlar (proisv-tam). Profil alanı yalnız boşsa; TC belgesinin seri no / nüfus kaydı yalnız
     * boşsa; adres / telefon yalnız o tür hiç yoksa ve alt kayıt izi yazılabilirse (silinen geri gelmez); plaka yalnız rezervasyonda boşsa.
     *
     * @param  list<array<string, mixed>>  $list  profilin bildirim satırları, en yeni önce
     * @return int doldurulan alan sayısı
     */
    private function fillFromKbs(int $id, array $list): int
    {
        $row = $list[0];
        $n = 0;
        $profile = array_filter([
            'father_name' => $this->s($row, 'BABAADI'), 'mother_name' => $this->s($row, 'ANAADI'), 'birth_place' => $this->s($row, 'DOGUMYERI'),
            'birth_date' => self::birthDate($this->s($row, 'DOGUMTARIHI2')) ?? self::birthDate($this->s($row, 'DOGUMTARIHI')), 'gender' => $this->kbsGender($this->s($row, 'CINSIYET')),
            'marital_status' => $this->kbsMarital($this->s($row, 'MEDENIHALI')), 'occupation' => $this->s($row, 'ISI'),
        ], fn ($v) => $v !== null);
        foreach ($this->fit('pms_profiles', $profile) as $column => $value) {
            // Tarih kolonu boş metinle karşılaştırılmaz (MariaDB katı kipte UPDATE'te 1292 verir)
            $n += DB::table('pms_profiles')->where('id', $id)->where(fn ($q) => $column === 'birth_date' ? $q->whereNull($column) : $q->whereNull($column)->orWhere($column, ''))
                ->update([$column => $value]);
        }

        // TC belgesi: seri no ve nüfus kaydı (yalnız boşsa)
        $tc = preg_replace('/\D/', '', (string) $this->s($row, 'TCKIMLIKNO', ''));
        $doc = strlen($tc) === 11 ? DB::table('pms_profile_identities')->where('profile_id', $id)->where('document_number_hash', ProfileService::documentHash($tc))->first(['id', 'serial_number', 'registry']) : null;
        if ($doc) {
            $registry = array_filter(['il' => $this->s($row, 'NUFUSAKAYITLIOLDUGUIL'), 'ilce' => $this->s($row, 'NUFUSAKAYITLIOLDUGUILCE'),
                'mahalle' => $this->s($row, 'NUFUSAKAYITLIOLDUGUMAHALLE'), 'cilt' => $this->s($row, 'NUFUSCILT'), 'aile_sira' => $this->s($row, 'NUFUSAILESIRA'),
                'sira_no' => $this->s($row, 'NUFUSSIRANO'), 'hes_code' => $this->s($row, 'HES_CODE')], fn ($v) => $v !== null);
            $serial = $this->s($row, 'KIMLIKSERINO');
            $values = array_filter(['serial_number' => $doc->serial_number === null || $doc->serial_number === '' ? $serial : null,
                'registry' => $registry && ($doc->registry === null || $doc->registry === '' || $doc->registry === '[]' || $doc->registry === '{}')
                    ? json_encode($registry, JSON_UNESCAPED_UNICODE) : null], fn ($v) => $v !== null);
            if ($values) {
                $n += count($values);
                DB::table('pms_profile_identities')->where('id', $doc->id)->update($this->fit('pms_profile_identities', $values) + ['updated_at' => now()]);
            }
        } else {
            $this->s($row, 'KIMLIKSERINO');   // TC belgesi yoksa yeri belirsiz: ham kayıtta kalır
        }

        // İkamet adresi: profilin hiç adresi yoksa ev adresi
        if (($address = $this->s($row, 'IKAMETADRESI')) !== null && $this->marks->marked($id, 'address') && $this->marks->writable($id, 'address')
            && ! DB::table('pms_profile_addresses')->where('profile_id', $id)->exists()) {
            DB::table('pms_profile_addresses')->insert($this->fit('pms_profile_addresses', ['line1' => $address]) + ['profile_id' => $id, 'type' => 'home', 'is_primary' => true,
                'created_at' => now(), 'updated_at' => now()]);
            $this->marks->save($id, 'address');
            $n++;
        }
        // Telefon ve cep: o tür hiç yoksa
        foreach (['phone' => 'TELEPHONE', 'mobile' => 'MOBILETELEPHONE'] as $kind => $column) {
            $value = $this->s($row, $column);
            if ($value === null || ! $this->marks->marked($id, 'comm_'.$kind) || ! $this->marks->writable($id, 'comm_'.$kind)
                || DB::table('pms_profile_communications')->where('profile_id', $id)->where('type', $kind)->exists()) {
                continue;
            }
            DB::table('pms_profile_communications')->insert($this->fit('pms_profile_communications', ['value' => $value, 'value_normalized' => Phone::normalize($value, $this->propertyId)])
                + ['profile_id' => $id, 'type' => $kind, 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->marks->save($id, 'comm_'.$kind);
            $n++;
        }
        // Araç plakası: bildirimin gecesinin (YDET_ID) rezervasyonunda boşsa
        foreach ($list as $r) {
            $plate = $this->s($r, 'ARACPLAKANO');
            $night = $this->s($r, 'YDET_ID');
            if ($plate === null || $night === null) {
                continue;
            }
            $reservation = $this->plateReservations[$night] ?? null;   // lockSlice'ta kilitlenen (dilimin geceleri)
            if ($reservation !== null) {
                $n += DB::table('pms_reservations')->where('id', $reservation)->where(fn ($q) => $q->whereNull('vehicle_plate')->orWhere('vehicle_plate', ''))
                    ->update($this->fit('pms_reservations', ['vehicle_plate' => $plate]));
            }
        }

        return $n;
    }

    /**
     * PRO_ISV_IND_FAM_LINKS: profil bağları (pms_profile_relations). LINK_TYPE değer listesi Fidelio'da serbest; metinden tanınır, tanınmayan
     * Varsayılan (Suite8) "family" olur ve ham değer sayılır (veri farkı raporu). Bağlı profil RS PMS'te yoksa (önce getirilmeliydi) atlanır.
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    private function importLinkRows(iterable $rows, string $file): array
    {
        $stats = ['read' => 0, 'added' => 0, 'existing' => 0, 'unknown_profile' => 0, 'types' => []];
        $all = [];
        foreach ($rows as $row) {
            $all[] = $row;
            $stats['read']++;
            [$from, $to] = [$this->lockCurrent((string) $this->s($row, 'PROFILE_ID', '')), $this->lockCurrent((string) $this->s($row, 'LINKED_PROFILE_ID', ''))];
            if (! $from || ! $to || $from === $to) {
                $stats['unknown_profile']++;

                continue;
            }
            if ($this->anonymized([$from, $to])) {   // KVKK: anonim profile bağ kurulmaz
                $stats['anonymized'] = ($stats['anonymized'] ?? 0) + 1;

                continue;
            }
            $raw = (string) $this->s($row, 'LINK_TYPE', '');
            $relation = self::linkType($raw);
            if (in_array($relation, ProfileExtrasService::FIRM_RELATIONS, true)
                && in_array(DB::table('pms_profiles')->where('id', $to)->value('type'), ProfileService::PERSON_TYPES, true)) {
                $relation = 'family';   // firma bağı yalnız firmaya (RS PMS kuralı); kişi ↔ kişi bağı aile sayılır
            }
            $stats['types'][$raw === '' ? '—' : $raw] = ($stats['types'][$raw === '' ? '—' : $raw] ?? 0) + 1;
            if (! $this->marks->writable($from, 'relations')) {   // RS PMS'te değişmiş (silinen bağ geri gelmez)
                $stats['protected'] = ($stats['protected'] ?? 0) + 1;

                continue;
            }
            if (! $this->marks->marked($from, 'relations')) {   // izsiz (iz öncesi aktarılmış) profil: silinmiş bağ geri eklenmez, raporlanır (eski 3)
                if (DB::table('pms_profile_relations')->where('profile_id', $from)->where('related_profile_id', $to)->where('relation', $relation)->exists()) {
                    $stats['existing']++;
                    $this->marks->save($from, 'relations');   // aynı: iz benimsenir
                } else {
                    $stats['protected'] = ($stats['protected'] ?? 0) + 1;
                    $stats['kept_unmarked'] = ($stats['kept_unmarked'] ?? 0) + 1;
                }

                continue;
            }
            $added = DB::table('pms_profile_relations')->insertOrIgnore(['profile_id' => $from, 'related_profile_id' => $to, 'relation' => $relation,
                'created_at' => now(), 'updated_at' => now()]);
            $stats[$added ? 'added' : 'existing']++;
            $this->marks->save($from, 'relations');
        }
        $this->storeChildRaw('links', 'PRO_ISV_IND_FAM_LINKS', $all, ['PROFILE_ID', 'PROFILE_GLOBAL_ID', 'LINKED_PROFILE_ID', 'LINKED_PROFILE_GLOBAL_ID', 'LINK_TYPE',
            'LP_NAME1', 'LP_FORMATTEDNAME', 'LP_ACTIVE_STATUS']);   // bağlı profilin adı / durumu türetilir: ham kayıtta durur, fark sayılmaz

        return $stats + ['batch_id' => null];
    }

    /**
     * Profile bağlı view'ın (bağ, kart) satırları, bütün kolonlarıyla, profil başına ham kayda ve veri farkına (proisv-tam): yeni kolon ya da
     * okunmayan dolu kolon kaybolmaz.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $used  RS PMS'e yazılan ya da türetilen kolonlar
     */
    private function storeChildRaw(string $entity, string $view, array $rows, array $used): void
    {
        $groups = [];
        foreach ($rows as $row) {
            $legacy = trim((string) ($row['PROFILE_ID'] ?? ''));
            if ($legacy !== '' && Str::upper($legacy) !== 'NULL') {
                $groups[$legacy][] = $row;
            }
        }
        foreach ($groups as $legacy => $list) {
            $id = $this->current((string) $legacy);
            if ($id !== null && $this->anonymized([$id])) {   // daha önce anonimleştirilmiş profil: ham kaydı yazılmaz
                continue;
            }
            LegacyRawRecords::store($this->propertyId, $entity, $view, (string) $legacy, $list);
            $this->gaps->record($this->propertyId, $entity, $view, (string) $legacy, $list, array_fill_keys($used, true), false);
        }
        $this->gaps->flush();
    }

    public static function linkType(string $raw): string
    {
        $v = Str::upper($raw);

        $is = fn (string $words) => (bool) preg_match('/(^|[^\\p{L}])('.$words.')([^\\p{L}]|$)/u', $v);

        return match (true) {
            $is('SPOUSE|WIFE|HUSBAND|EŞ|EŞİ') => 'spouse',
            $is('CHILD|SON|DAUGHTER|ÇOCUK|ÇOCUĞU|OĞLU|KIZI') => 'child',
            $is('ASSISTANT|ASİSTAN|SEKRETER|SECRETARY') => 'assistant',
            $is('BOOKER') => 'booker_for',
            $is('EMPLOYEE|EMPLOYER|CONTACT|ÇALIŞAN') => 'employee_of',
            default => 'family',
        };
    }

    /**
     * PRO_ISV_MEMBERCARDINFO: üyelik kartları (pms_profile_memberships). CARDROLE 1 A/R no, 2 IATA, 3 vergi no, 4 sadakat, 5 firma no.
     * Kart tipi SHORTDESC ile bulunur, yoksa açılır. IATA ve vergi no profilde boşsa oraya da yazılır. Aynı tipte aynı numara başka profildeyse
     * eklenmez, sayılır (RS PMS kuralı: kart tekil).
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    private function importCardRows(iterable $rows, string $file): array
    {
        $stats = ['read' => 0, 'added' => 0, 'existing' => 0, 'taken' => 0, 'unknown_profile' => 0, 'iata_set' => 0, 'tax_set' => 0];
        $roles = [1 => 'ar_number', 2 => 'iata', 3 => 'vat', 4 => 'loyalty', 5 => 'corporate_id'];
        $all = [];
        foreach ($rows as $row) {
            $all[] = $row;
            $stats['read']++;
            $id = $this->lockCurrent((string) $this->s($row, 'PROFILE_ID', ''));
            $number = ProfileExtrasService::normalizeMembership((string) $this->s($row, 'CARDVALUE', ''));
            if (! $id || $number === '') {
                $stats['unknown_profile'] += $id ? 0 : 1;

                continue;
            }
            if ($this->anonymized([$id])) {
                $stats['anonymized'] = ($stats['anonymized'] ?? 0) + 1;

                continue;
            }
            $role = $roles[(int) $this->s($row, 'CARDROLE', '0')] ?? 'other';
            // Uzun değer kesilir ve sayılır (kart numarası ham hâliyle rapora yazılmaz: yalnız kolon ve sayı)
            $cut = function (string $value, int $length, string $column) use (&$stats): string {
                if (mb_strlen($value) > $length) {
                    $stats['truncated'][$column] = ($stats['truncated'][$column] ?? 0) + 1;
                }

                return mb_substr($value, 0, $length);
            };
            $code = Str::upper($cut((string) ($this->s($row, 'SHORTDESC') ?? $role), 3, 'SHORTDESC'));
            $typeId = DB::table('pms_membership_types')->where('property_id', $this->propertyId)->where('code', $code)->value('id')
                ?? DB::table('pms_membership_types')->insertGetId(['property_id' => $this->propertyId, 'code' => $code,
                    'name' => $cut((string) ($this->s($row, 'LONGDESC') ?? $code), 100, 'LONGDESC'), 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
            $number = $cut($number, 100, 'CARDVALUE');
            if (! $this->marks->writable($id, 'memberships')) {   // RS PMS'te değişmiş (silinen kart geri gelmez)
                $stats['protected'] = ($stats['protected'] ?? 0) + 1;

                continue;
            }
            if (! $this->marks->marked($id, 'memberships')) {   // izsiz profil: silinmiş kart geri eklenmez, raporlanır (eski 3)
                if (DB::table('pms_profile_memberships')->where('profile_id', $id)->where('membership_type_id', $typeId)->where('number', $number)->exists()) {
                    $stats['existing']++;
                    $this->marks->save($id, 'memberships');
                } else {
                    $stats['protected'] = ($stats['protected'] ?? 0) + 1;
                    $stats['kept_unmarked'] = ($stats['kept_unmarked'] ?? 0) + 1;
                }

                continue;
            }
            $owner = DB::table('pms_profile_memberships')->where('membership_type_id', $typeId)->where('number', $number)->value('profile_id');
            if ($owner !== null) {
                $stats[(int) $owner === $id ? 'existing' : 'taken']++;
            } else {
                DB::table('pms_profile_memberships')->insert(['profile_id' => $id, 'membership_type_id' => $typeId, 'number' => $number,
                    'created_at' => now(), 'updated_at' => now()]);
                $stats['added']++;
                $this->marks->save($id, 'memberships');
            }
            if ($role === 'iata') {
                $stats['iata_set'] += DB::table('pms_profiles')->where('id', $id)->whereNull('iata_code')->update(['iata_code' => $cut($number, 20, 'CARDVALUE:iata_code')]);
            } elseif ($role === 'vat') {
                $stats['tax_set'] += DB::table('pms_profiles')->where('id', $id)->whereNull('tax_number')->update(['tax_number' => $cut($number, 30, 'CARDVALUE:tax_number')]);
            }
        }
        $this->storeChildRaw('cards', 'PRO_ISV_MEMBERCARDINFO', $all, ['PROFILE_ID', 'CARDROLE', 'SHORTDESC', 'LONGDESC', 'CARDVALUE']);

        return $stats + ['batch_id' => null];
    }

    /**
     * Fidelio konaklama / gelir özeti → pms_profile_stats (yalnız Fidelio geçmişi: kesimden önce ayrılanlar). Profil istatistiği
     * (ProfileStatistics) bunu RS PMS'teki konaklamalara ekler. Yeniden aktarımda üzerine yazılır (çift sayım yok).
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    private function importStatRows(iterable $rows, string $file): array
    {
        $stats = ['read' => 0, 'profiles' => 0, 'unknown_profile' => 0];
        foreach ($rows as $row) {
            $stats['read']++;
            $source = $this->profiles[(string) $this->s($row, 'PROFILE_ID', '')] ?? null;
            if (! $source) {
                $stats['unknown_profile']++;

                continue;
            }
            // Kaynak profil başına saklanır; kalan profilin özeti kendisine birleşen bütün kaynakların toplamıdır (yeniden aktarım aynı toplamı verir)
            DB::table('pms_legacy_profile_stats')->updateOrInsert(['profile_id' => $source], [
                'first_stay_date' => self::date($this->s($row, 'FIRST_STAY')), 'last_stay_date' => self::date($this->s($row, 'LAST_STAY')),
                'stays' => (int) $this->s($row, 'STAYS', '0'), 'nights' => (int) $this->s($row, 'NIGHTS', '0'),
                'room_revenue' => round(self::number($this->s($row, 'ROOM_REVENUE')) ?? 0.0, 2),
                'other_revenue' => round(self::number($this->s($row, 'OTHER_REVENUE')) ?? 0.0, 2), 'updated_at' => now(),
            ]);
            $this->restat($this->current((string) $this->s($row, 'PROFILE_ID', '')));
            $stats['profiles']++;
        }

        return $stats + ['batch_id' => null];
    }

    /**
     * İstatistik kesiminden sonra Fidelio'da çıkış yapmış, RS PMS'e gelmemiş konaklamalar (inceleme Y8): rezervasyon başına saklanır,
     * kalan profilin özetine eklenir (restat). Yeniden aktarım aynı satırı günceller.
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    private function importLateStayRows(iterable $rows, string $file): array
    {
        $stats = ['read' => 0, 'stays' => 0, 'unknown_profile' => 0];
        $targets = [];
        foreach ($rows as $row) {
            $stats['read']++;
            $legacy = (string) $this->s($row, 'PROFILE_ID', '');
            $source = $this->profiles[$legacy] ?? null;
            $res = (string) $this->s($row, 'RESERVATION_ID', '');
            if (! $source || $res === '') {
                $stats['unknown_profile']++;

                continue;
            }
            DB::table('pms_legacy_late_stays')->updateOrInsert(['property_id' => $this->propertyId, 'reservation_legacy_id' => $res], [
                'profile_id' => $source, 'nights' => (int) $this->s($row, 'NIGHTS', '0'),
                'arrival_date' => self::date($this->s($row, 'FIRST_STAY')), 'departure_date' => self::date($this->s($row, 'LAST_STAY')),
                'room_revenue' => round(self::number($this->s($row, 'ROOM_REVENUE')) ?? 0.0, 2),
                'other_revenue' => round(self::number($this->s($row, 'OTHER_REVENUE')) ?? 0.0, 2), 'updated_at' => now(),
            ]);
            $targets[$this->current($legacy)] = true;
            $stats['stays']++;
        }
        foreach (array_keys($targets) as $t) {
            $this->restat((int) $t);
        }

        return $stats + ['batch_id' => null];
    }

    /** Rezervasyon RS PMS'e geldi: geç konaklama satırı düşer, profilin özeti yeniden kurulur (çift sayım yok, inceleme A5). */
    private function dropLateStay(string $legacy): void
    {
        $late = DB::table('pms_legacy_late_stays')->where('property_id', $this->propertyId)->where('reservation_legacy_id', $legacy)->get(['id', 'profile_id']);
        foreach ($late as $l) {
            DB::table('pms_legacy_late_stays')->where('id', $l->id)->delete();
            $target = (int) $l->profile_id;
            for ($i = 0; $i < 10 && ($next = DB::table('pms_profiles')->where('id', $target)->value('merged_into_id')) !== null; $i++) {
                $target = (int) $next;
            }
            $this->restat($target);
        }
    }

    /**
     * Kalan profilin Fidelio özeti = kendisi ve ona birleşmiş profillerin kaynak satırlarının toplamı; birleşmiş profillerde satır kalmaz.
     * Kesimden sonra ayrılıp RS PMS'e gelmemiş konaklamalar (pms_legacy_late_stays, ayrılışı geçerli kesimden sonra olanlar) eklenir.
     */
    private function restat(int $target): void
    {
        $members = [$target];
        for ($i = 0, $level = [$target]; $level && $i < 10; $i++) {
            $level = DB::table('pms_profiles')->whereIn('merged_into_id', $level)->pluck('id')->map(fn ($v) => (int) $v)->all();
            $members = array_merge($members, $level);
        }
        $rows = DB::table('pms_legacy_profile_stats')->whereIn('profile_id', $members)->get();
        $cutoff = DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->propertyId)->where('entity', 'profiles')->value('stats_cutoff');
        $late = DB::table('pms_legacy_late_stays')->whereIn('profile_id', $members)
            ->when($cutoff, fn ($q) => $q->where('departure_date', '>=', substr((string) $cutoff, 0, 10)))   // kesimden öncesi özetin içinde
            ->whereNotExists(fn ($q) => $q->from('pms_reservations as r')->whereColumn('r.property_id', 'pms_legacy_late_stays.property_id')
                ->where('r.legacy_system', self::SYSTEM)->whereColumn('r.legacy_id', 'pms_legacy_late_stays.reservation_legacy_id'))   // RS PMS'te: orada sayılır
            ->get()->map(fn ($l) => (object) ['stays' => 1, 'nights' => $l->nights, 'first_stay_date' => $l->arrival_date, 'last_stay_date' => $l->departure_date,
                'room_revenue' => $l->room_revenue, 'other_revenue' => $l->other_revenue]);
        $rows = $rows->concat($late);
        $room = round((float) $rows->sum('room_revenue'), 2);
        $other = round((float) $rows->sum('other_revenue'), 2);
        $old = DB::table('pms_profile_stats')->where('profile_id', $target)->first();
        DB::table('pms_profile_stats')->updateOrInsert(['profile_id' => $target], [
            'first_stay_date' => $rows->pluck('first_stay_date')->filter()->min(), 'last_stay_date' => $rows->pluck('last_stay_date')->filter()->max(),
            'stays' => (int) $rows->sum('stays'), 'nights' => (int) $rows->sum('nights'),
            'room_revenue' => $room, 'other_revenue' => $other, 'total_revenue' => round($room + $other, 2),
            'cancellations' => (int) ($old->cancellations ?? 0), 'no_shows' => (int) ($old->no_shows ?? 0), 'updated_at' => now(),
        ]);
        DB::table('pms_profile_stats')->whereIn('profile_id', array_diff($members, [$target]))->delete();
    }

    /**
     * Fidelio belge türü (PERSONAL_DOC_TYPE: IDC, PAS …) → RS PMS türü. Kimlik kartı (IDC) uyruğa göre ayrılır: KKTC uyruklu → KKTC
     * kimliği; Türk uyruklu ve geçerli 11 haneli TC kimlik numarası → TC kimliği; başkası kimlik kartı.
     */
    private function documentType(?string $value, ?string $nationality = null, ?string $number = null): string
    {
        $raw = trim((string) $value);
        $v = Str::upper((string) ($this->map['document_types'][$raw] ?? $raw));   // eslesme.json: XX → PAS (ya da doğrudan passport)
        if (in_array(Str::lower($v), self::DOCUMENT_TYPES, true)) {
            return Str::lower($v);
        }
        if ($v === 'IDC' || $v === 'ID') {
            return match (true) {
                $nationality === 'KK' => 'kktc_id',
                $nationality === 'TR' && self::validTc((string) $number) => 'tc_id',
                default => 'id_card',
            };
        }

        return match (true) {
            str_contains($v, 'PAS') => 'passport',
            str_contains($v, 'EHL') || str_contains($v, 'DRIV') => 'driving_license',
            str_contains($v, 'KKTC') => 'kktc_id',
            str_contains($v, 'TC') => 'tc_id',
            default => $this->unknownDocumentType($raw),
        };
    }

    /** RS PMS belge türleri (pms_profile_identities.document_type) */
    private const DOCUMENT_TYPES = ['passport', 'id_card', 'tc_id', 'kktc_id', 'driving_license'];

    /**
     * Tanınmayan belge türü kodu (test bulgusu ae): kayıt yine kimlik kartı olarak yazılır, ama sessizce değil: veri farkına "tanınmayan kod"
     * olarak Fidelio'nun ham koduyla düşer. eslesme.json `document_types` ile eşlenince yeniden okumada belge doğru türe geçer, fark kalkar.
     */
    private function unknownDocumentType(string $raw): string
    {
        if ($raw !== '') {   // ham kayda Fidelio'nun ham kodu (eşlenmiş olsa da)
            $this->issues[] = ['PERSONAL_DOC_TYPE', 'unknown_code', $raw];
        }

        return 'id_card';
    }

    /** TC kimlik numarası denetimi (11 hane, ilk hane 0 değil, 10. ve 11. hane sağlaması). */
    public static function validTc(string $n): bool
    {
        if (! preg_match('/^[1-9]\d{10}$/', $n)) {
            return false;
        }
        $d = array_map('intval', str_split($n));
        $odd = $d[0] + $d[2] + $d[4] + $d[6] + $d[8];
        $even = $d[1] + $d[3] + $d[5] + $d[7];

        return (($odd * 7 - $even) % 10 + 10) % 10 === $d[9] && array_sum(array_slice($d, 0, 10)) % 10 === $d[10];
    }

    // ---------------------------------------------------------------- rezervasyonlar

    private function importReservations(string $file): void
    {
        $this->report['entities']['reservations'] = array_diff_key($this->importReservationRows(self::rows($file), $file), ['batch_id' => 0]);
    }

    /** @param iterable<array<string, mixed>> $rows */
    private function importReservationRows(iterable $rows, string $file): array
    {
        $batch = $this->batch('reservations', $file);
        $stats = ['read_rows' => 0, 'reservations' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0,
            'by_status' => [], 'nights' => 0, 'room_amount' => [], 'skipped_reasons' => [], 'double_booked' => 0, 'double_booked_list' => []];
        $saved = [];   // room_amount: para birimi → tutar (karışık toplam yok)
        $cutoff = $this->options['from'];

        // Rezervasyon × gün satırlarını grupla; kesimden önce ayrılanlar (geçmiş) rezervasyon olarak yazılmaz, yalnız ham kaydı yazılır.
        $groups = $past = [];
        foreach ($rows as $row) {
            $stats['read_rows']++;
            $id = $this->s($row, 'RESERVATION_ID');
            $calc = (int) $this->s($row, 'CALCULATEDSTATUS', '0');
            $departure = self::date($this->s($row, 'DEPARTUREDATE'));
            if ($id === null || $departure === null) {
                continue;
            }
            $inHouse = in_array($calc, [2, 3, 4, 8], true);
            if (! $inHouse && $departure < $cutoff) {
                $past[$id][] = $row;   // geçmiş: yalnız ham kayıt

                continue;
            }
            $groups[$id][] = $row;
        }

        $min = $max = null;
        foreach ($groups as $legacy => $rows) {
            $stats['reservations']++;
            $this->track();
            usort($rows, fn ($a, $b) => strcmp((string) self::date($this->s($a, 'DETAIL_DATE')), (string) self::date($this->s($b, 'DETAIL_DATE'))));
            $head = $rows[0];
            $calc = self::statusCalc($this->s($head, 'CALCULATEDSTATUS'), $this->s($head, 'CALCULATEDSTATUSTEXT'), $this->s($head, 'RESERVATIONSTATUS'));
            $status = match ($calc) {
                0, 1, 7 => (int) $this->s($head, 'RESERVATIONSTATUS', '1') === 0 ? 'tentative' : 'confirmed',
                2, 3, 4, 8 => 'in_house',
                10 => 'waitlist',
                11 => 'inquiry',
                12 => 'cancelled',
                default => null,   // 5, 6, 9 çıkmış · 13 no-show: aktarılmaz (arşiv)
            };
            // İptal varsayılan aktarılmaz; ama daha önce aktarılmış rezervasyon (ve kardeşleri) Fidelio'da iptal edildiyse iptal işlenir
            $known = $status === 'cancelled' && ! $this->options['with_cancelled'] && DB::table('pms_reservations')->where('property_id', $this->propertyId)
                ->where('legacy_system', self::SYSTEM)->where('legacy_id', (string) $legacy)->exists();
            if ($status === null || ($status === 'cancelled' && ! $this->options['with_cancelled'] && ! $known)) {
                $stats['skipped']++;
                $reason = $status === 'cancelled' ? 'cancelled' : ($calc === 13 ? 'no_show' : 'status_'.$calc);
                $stats['skipped_reasons'][$reason] = ($stats['skipped_reasons'][$reason] ?? 0) + 1;
                $past[$legacy] = $rows;   // çıkmış, no-show, alınmayan iptal: yalnız ham kayıt

                continue;
            }
            try {
                // Ham kayıt (LegacyRawRecords, profille aynı biçim): bütün okunan kolonlar, gece gece değişenler ayrı. Her okumada güncellenir,
                // rezervasyon hatalı ya da RS PMS'te değiştirildiği için yazılmasa da. KVKK: anonim profilin rezervasyonunda yazılmaz.
                if (! $this->anonymizedReservation((string) $legacy, $this->s($rows[0], 'PROFILE_ID'))) {
                    LegacyRawRecords::store($this->propertyId, 'reservations', 'PRO_ISV_RESERVATIONINFO', (string) $legacy, $rows);
                }
                $result = DB::transaction(fn () => $this->saveReservation((string) $legacy, $rows, $status, $calc));
                if ($result === null) {
                    $stats['skipped']++;
                    $stats['skipped_reasons']['changed_in_rs_pms'] = ($stats['skipped_reasons']['changed_in_rs_pms'] ?? 0) + 1;

                    continue;
                }
                [$ids, $created, $nights, $amount, $from, $to, $currency] = $result;
                $this->gaps->record($this->propertyId, 'reservations', 'PRO_ISV_RESERVATIONINFO', (string) $legacy, $rows,
                    $this->touched + ['RESERVATION_ID' => true, 'DEPARTUREDATE' => true, 'CALCULATEDSTATUS' => true], $created, $this->issues,
                    (bool) $this->anonymized(DB::table('pms_reservations')->whereIn('id', $ids)->whereNotNull('profile_id')->pluck('profile_id')->map(fn ($v) => (int) $v)->all()));   // KVKK: ham ad yazılmaz
                $stats[$created ? 'created' : 'updated'] += count($ids);
                array_push($saved, ...$ids);
                $stats['by_status'][$status] = ($stats['by_status'][$status] ?? 0) + count($ids);
                $stats['nights'] += $nights;
                $stats['room_amount'][$currency] = round(($stats['room_amount'][$currency] ?? 0.0) + $amount, 2);
                $min = $min === null || $from < $min ? $from : $min;
                $max = $max === null || $to > $max ? $to : $max;
            } catch (Throwable $e) {
                LockConflict::rethrow($e);   // 1205 / 1213: kayıt hatası değil, parti geri alınır ve yeniden denenir
                $stats['failed']++;
                $this->error($batch, (string) $legacy, SafeError::of($e), ['RATECODE' => $this->s($head, 'RATECODE'), 'ROOMTYPE' => $this->s($head, 'ROOMTYPE'),
                    'MARKETCODE' => $this->s($head, 'MARKETCODE'), 'SOURCECODE' => $this->s($head, 'SOURCECODE'), 'GUARANTEECODE' => $this->s($head, 'GUARANTEECODE'),
                    'CURRENCY' => $this->s($head, 'CURRENCY')]);
            }
        }

        $this->historyWritten = 0;
        $stats['raw_only'] = $this->storeRawOnly($past);
        $stats['history'] = $this->historyWritten;
        // Aynı oda / aynı gece iki konaklayan (SHARENUMBER yok): yazılır ama uyarılır; liste mutabakatta (DoubleOccupancy)
        $double = DoubleOccupancy::find($this->propertyId, $this->property->current_business_date->toDateString(), $saved);
        $stats['double_booked'] = count($double);
        $stats['double_booked_list'] = array_slice($double, 0, 20);

        // Onay numarası serisi aktarılan Fidelio numaralarının üstünden devam eder (dilimde: dilimden önce, raiseConfirmation)
        if ($maxNumber = $this->maxConfirmation()) {
            if (! $this->sliced) {
                $this->bumpConfirmation($maxNumber);
            }
            $stats['confirmation_sequence_next'] = (int) DB::table('pms_number_sequences')->where('property_id', $this->propertyId)->where('type', 'confirmation')->value('next_number');
        }
        if ($min !== null) {
            // Bloğa bağlanmış Fidelio rezervasyonu değiştiyse bloğun "alınan" sayısı da yenilenir (tip → kota sırası)
            $blocks = collect($saved)->chunk(1000)->flatMap(fn ($ids) => DB::table('pms_reservations')->whereIn('id', $ids)->whereNotNull('block_id')->distinct()->pluck('block_id'))
                ->unique()->sort();
            if ($blocks->isNotEmpty()) {
                AvailabilityService::lockRoomTypes($this->propertyId);
                $blocks->each(fn ($id) => BlockService::recount((int) $id, true));
            }
            $this->availability->rebuild($this->propertyId, CarbonImmutable::parse($min), CarbonImmutable::parse($max));
        }
        $this->gaps->flush();
        $this->finish($batch, $stats + ['total' => $stats['reservations']]);
        $stats['batch_id'] = $batch;

        return $stats;
    }

    /**
     * @param  list<array<string, string>>  $rows  aynı rezervasyonun gün satırları (tarih sıralı)
     * @return array{0: list<int>, 1: bool, 2: int, 3: float, 4: string, 5: string}|null
     */
    private function saveReservation(string $legacy, array $rows, string $status, int $calc): ?array
    {
        $head = $rows[0];
        $arrival = self::date($this->s($head, 'ARRIVALDATE')) ?? self::date($this->s($head, 'DETAIL_DATE'));
        $departure = self::date($this->s($head, 'DEPARTUREDATE'));
        $dayUse = self::dayUse($calc, $arrival, $departure);
        $profileLegacy = $this->s($head, 'PROFILE_ID');
        $profileId = $this->current($profileLegacy);
        if (! $profileId) {
            throw new \RuntimeException(MigrationNote::make('pms.migration.profile_missing', ['id' => (string) $profileLegacy]));
        }
        $base = $this->property->base_currency;
        // Para birimi (FidelioCurrency): TRL yerel (TRY); bilinmeyen kod tahmin edilmez, rezervasyon aktarılmaz, rapora yazılır
        $rawCurrency = $this->s($head, 'CURRENCY');
        $currency = $rawCurrency === null ? $base : $this->currency($rawCurrency);
        // Zorunlu kodlar (oda tipi, fiyat, pazar, kaynak) önce hepsi aranır, gece satırları da okunur; eksik olan varsa rezervasyon yazılmadan
        // durur. Böylece bir rezervasyonun bütün eksik kodları (VIP, gece fiyat kodu dahil) tek turda Geçiş Merkezi listesine düşer.
        $required = ['room_types' => 'ROOMTYPE', 'rate_codes' => 'RATECODE', 'market_segments' => 'MARKETCODE', 'source_codes' => 'SOURCECODE'];
        $roomTypeId = $this->lookup('room_types', 'pms_room_types', $this->s($head, 'ROOMTYPE'), false, 'code', $this->s($head, 'ROOMTYPE_LONGDESC'));
        $chargeRoomTypeId = $this->lookup('room_types', 'pms_room_types', $this->s($head, 'RATEROOMTYPE'), false, 'code', $this->s($head, 'RATEROOMTYPE_LONGDESC')) ?? $roomTypeId;
        $rateCodeId = $this->lookup('rate_codes', 'pms_rate_codes', $this->s($head, 'RATECODE'), false, 'code', null, $currency);
        $marketId = $this->lookup('market_segments', 'pms_market_segments', $this->s($head, 'MARKETCODE'), false, 'code', $this->s($head, 'MARKETCODE_LONG'));
        $sourceId = $this->lookup('source_codes', 'pms_source_codes', $this->s($head, 'SOURCECODE'), false);
        $vipId = $this->lookup('vip_levels', 'pms_vip_levels', $this->s($head, 'VIPCODE'), false);
        $channelId = $this->lookup('channel_codes', 'pms_channel_codes', $this->code($head, 'CHANNELCODE'), false);
        $typeId = $this->lookup('reservation_types', 'pms_reservation_types', $this->code($head, 'GUARANTEECODE'), false)
            ?? $this->defaultReservationType($status === 'tentative');
        $rooms = max(1, (int) $this->s($head, 'NOOFROOMS', '1'));
        $current = $this->property->current_business_date->toDateString();

        // Gecelik satırlar (Fidelio DETAIL_DATE); günübirlikte tek satır
        $nightRows = [];
        foreach ($rows as $r) {
            $date = self::date($this->s($r, 'DETAIL_DATE')) ?? $arrival;
            if (! $dayUse && ($date < $arrival || $date >= $departure)) {
                continue;
            }
            $foreign = $currency !== $base;
            $manual = self::number($this->s($r, $foreign ? 'FOREIGNRATEMANUAL' : 'RATEMANUAL'));
            $amount = $manual ?? self::number($this->s($r, $foreign ? 'FOREIGNRATECODEAMOUNT' : 'RATECODEAMOUNT')) ?? 0.0;
            $nightRate = $this->lookup('rate_codes', 'pms_rate_codes', $this->s($r, 'RATECODE'), false, 'code', null, $currency) ?? $rateCodeId;
            // Geçiş Merkezi'nden açılan (fiyatsız) fiyat kodu: gece tutarı Fidelio'dan, "eski PMS fiyatı"; fiyat motoru yeniden hesaplamaz
            $legacyPrice = $manual !== null || $this->legacyRate($nightRate);
            $ch = (int) $this->s($r, 'CH', '0');
            $chText = Str::upper((string) $this->s($r, 'CHTEXT', ''));
            $ch = $ch ?: (str_contains($chText, 'COMPLIMENT') ? 1 : (str_contains($chText, 'HOUSE') ? 2 : 0));
            // Kategorisi yazılmamış çocuk Other CA; toplam her zaman kategorilerin toplamı (docs/06)
            $bands = ChildCategories::complete([1 => $this->s($r, 'CA1', '0'), 2 => $this->s($r, 'CA2', '0'), 3 => $this->s($r, 'CA3', '0'),
                ChildCategories::OTHER => $this->s($r, 'OTHERCA', '0')], (int) $this->s($r, 'CHILDREN', '0'));
            $nightRows[$date] = [
                'stay_date' => $date,
                'room_type_id' => $this->lookup('room_types', 'pms_room_types', $this->s($r, 'ROOMTYPE'), false) ?? $roomTypeId,
                'charge_room_type_id' => $this->lookup('room_types', 'pms_room_types', $this->s($r, 'RATEROOMTYPE'), false) ?? $chargeRoomTypeId,
                'room_id' => $this->lookup('rooms', 'pms_rooms', $this->s($r, 'ROOMNUMBER'), false, 'number'),
                'rate_code_id' => $nightRate,
                // Multiboard: gecenin pansiyonu = gecenin fiyat kodunun pansiyonu (Suite8 gece pansiyonu ayrıca aktarılmıyor)
                'package_id' => $this->ratePackage($nightRate),
                'market_segment_id' => $this->lookup('market_segments', 'pms_market_segments', $this->s($r, 'MARKETCODE'), false, 'code', $this->s($r, 'MARKETCODE_LONG')) ?? $marketId,
                'adults' => (int) $this->s($r, 'NOOFADULTS', '1'),
                'children' => array_sum($bands), 'free_children' => (int) $this->s($r, 'FREECHILD', '0'), ...ChildCategories::columns($bands),
                'amount' => round($amount, 2),
                'net_amount' => round(self::number($this->s($r, $foreign ? 'FOREIGNNETRATECODEAMOUNT' : 'NETRATECODEAMOUNT')) ?? $amount, 2),
                'package_amount' => self::number($this->s($r, $foreign ? 'PACKAGEFOREIGNAMOUNT' : 'PACKAGEAMOUNT')) ?? 0,
                'package_included_amount' => self::number($this->s($r, $foreign ? 'PACKAGEFOREIGNAMOUNT_INCLUDED' : 'PACKAGEAMOUNT_INCLUDED')) ?? 0,
                'manual_amount' => $manual, 'is_overridden' => $legacyPrice, 'override_source' => $legacyPrice ? 'legacy' : null,
                'currency_code' => $currency,
                'exchange_rate' => self::number($this->s($r, 'EXCHANGERATE')),   // kur rezervasyonun kendisinden (gece satırı)
                'foreign_amount' => $foreign ? round($amount, 2) : null,
                'is_complimentary' => $ch === 1, 'is_house_use' => $ch === 2,
                'status' => $status === 'cancelled' ? 'cancelled' : 'expected',
                'legacy_id' => $this->s($r, 'DETAIL_ID'),
            ];
        }
        if ($currency === null) {
            throw new \RuntimeException(MigrationNote::make('pms.migration.currency_unknown', ['code' => (string) $rawCurrency]));
        }
        $absent = [];
        foreach (['room_types' => $roomTypeId, 'rate_codes' => $rateCodeId, 'market_segments' => $marketId, 'source_codes' => $sourceId] as $kind => $found) {
            if ($found === null) {
                $code = $this->s($head, $required[$kind]);
                $absent[] = $code === null ? self::codeNote($kind, null) : self::codeNote($kind, (string) ($this->map[$kind][$code] ?? $code), $code);   // eslesme.json: AAA → BBB
            }
        }
        if ($absent) {
            throw new \RuntimeException(implode('; ', $absent));
        }
        if (! $nightRows) {
            throw new \RuntimeException('Gece satırı yok');
        }
        $nightRows = array_values($nightRows);
        $first = $nightRows[0];
        $currentNight = collect($nightRows)->firstWhere('stay_date', $current) ?? $first;

        $header = [
            'property_id' => $this->propertyId, 'status' => $status, 'reservation_type_id' => $typeId, 'profile_id' => $profileId,
            'company_profile_id' => $this->linkedProfile($this->s($head, 'COMPANYNAME_ID')),
            'agent_profile_id' => $this->linkedProfile($this->s($head, 'AGENTNAME_ID')),
            'source_profile_id' => $this->namedProfile('source', $this->s($head, 'SOURCENAME')),
            'share_group_id' => null,   // kilitten sonra: claimShareGroup
            'booker_name' => $this->s($head, 'BOOKER'),
            'arrival_date' => $arrival, 'departure_date' => $departure,
            'original_departure_date' => self::date($this->s($head, 'ORIGINAL_DEPARTUREDATE')) ?? $departure,
            'nights' => $dayUse ? 0 : count($nightRows),
            'sale_date' => self::date($this->s($head, 'SALEDATE')),
            'eta' => self::time($this->s($head, 'EXPECTED_ARRIVALTIME') ?? $this->s($head, 'ARRIVALTIME')),
            'etd' => self::time($this->s($head, 'EXPECTED_DEPARTURETIME') ?? $this->s($head, 'DEPARTURETIME')),
            'checked_in_at' => $status === 'in_house' ? (self::dateTime($this->s($head, 'ACTUAL_ARRIVALTIME')) ?? $arrival.' 14:00:00') : null,
            'check_in_business_date' => $status === 'in_house' ? $arrival : null,
            'room_type_id' => $currentNight['room_type_id'], 'charge_room_type_id' => $currentNight['charge_room_type_id'],
            'room_id' => $currentNight['room_id'],
            'adults' => $first['adults'], 'children' => $first['children'], 'free_children' => $first['free_children'],
            'child_band_1' => $first['child_band_1'], 'child_band_2' => $first['child_band_2'], 'child_band_3' => $first['child_band_3'], 'child_other' => $first['child_other'],
            'rate_code_id' => $first['rate_code_id'], 'currency_code' => $currency,
            'is_rate_overridden' => collect($nightRows)->contains('is_overridden', true),
            'total_room_amount' => round(collect($nightRows)->sum('amount'), 2), 'total_package_amount' => round(collect($nightRows)->sum('package_amount'), 2),
            'is_complimentary' => $first['is_complimentary'], 'is_house_use' => $first['is_house_use'],
            'market_segment_id' => $first['market_segment_id'], 'source_code_id' => $sourceId,
            'channel_code_id' => $channelId,
            'vip_level_id' => $vipId,
            'credit_limit' => self::number($this->s($head, 'CREDITLIMIT')),
            'payment_instructions' => $this->cut($this->s($head, 'BILLINGINFO'), 500, 'BILLINGINFO'),
            'pos_discount_code' => $this->s($head, 'POSDISCOUNT'),
            'external_reference' => $this->s($head, 'CRSRESNR'),
            'guest_comments' => $this->s($head, 'REMARKS'),
            'is_day_use' => $dayUse,
            'cancelled_at' => $status === 'cancelled' ? (self::dateTime($this->s($head, 'LASTUPDATETIME')) ?? now()) : null,
            'legacy_system' => self::SYSTEM,
            'legacy_created_by' => $this->s($head, 'CREATED_USERNAME') ?? $this->s($head, 'CREATED_USER'),
            'legacy_updated_by' => $this->s($head, 'LASTUPDATE_USERNAME') ?? $this->s($head, 'LASTUPDATE_USER'),
            'updated_at' => now(),
        ];
        $header = $this->fit('pms_reservations', $header);

        // Fidelio'da çok odalı satır: oda sayısı kadar rezervasyon, ortak booking
        $keys = [$legacy];
        for ($i = 2; $i <= $rooms; $i++) {
            $keys[] = $legacy.'-'.$i;
        }
        // A1 / A2: önce satır kilidi (rezervasyon → oda → … sırası; kimlik sırasıyla), sonra denetim, sonra yazma; hepsi bu işlemde.
        // Oracle okuması bitmişken personelin yaptığı değişiklik (iptal, kişi sayısı) kilitten sonra görülür, ezilmez.
        $existing = DB::table('pms_reservations')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)
            ->whereIn('legacy_id', $keys)->pluck('id', 'legacy_id')->all();
        self::lockReservations($this->reservationIds([$legacy]), array_filter([$header['room_id']]));
        DB::table('pms_profiles')->where('id', $profileId)->sharedLock()->value('id');
        if ($this->anonymized([$profileId])) {   // KVKK; kilitten sonra
            $header['booker_name'] = null;
        }
        if ($existing && DB::table('pms_postings')->whereIn('reservation_id', array_values($existing))->where('source', '<>', 'import')->exists()) {
            return null;   // RS PMS'te işlem görmüş: üzerine yazılmaz
        }
        // Personelin elle yaptığı değişiklikler (canlı eşitlemeyle ortak kural, ManualChanges): kilitten sonra, her kayıt için yeniden bulunur;
        // çağıranın okuma öncesi hesapladığı liste (canlı eşitleme) bunun üstüne eklenir, yerine geçmez (A1).
        // Elle iptal / giriş / çıkış / no-show yapılmışsa rezervasyona hiç dokunulmaz; elle kesinleşen opsiyonda durum korunur.
        $manualKeep = [];
        foreach ($existing ? DB::table('pms_reservations')->whereIn('id', array_values($existing))->get(['id', 'legacy_id', 'status', 'room_assigned_by']) : [] as $r) {
            $groups = array_values(array_unique(array_merge((array) ($this->options['keep'][$legacy] ?? []),
                ManualChanges::keep((int) $r->id, $r->room_assigned_by !== null ? (int) $r->room_assigned_by : null))));
            if (in_array('status', $groups, true) && ! in_array($r->status, ['tentative', 'confirmed', 'waitlist', 'inquiry'], true)) {
                return null;
            }
            $manualKeep[(string) $r->legacy_id] = array_values(array_intersect($groups, array_keys(self::KEEP)));
        }
        // Gecelerdeki SHARENUMBER'lar: kilitten ve "işlem görmüş / elle durum" dönüşlerinden sonra (atlanan kayıt eşleme yazmaz, grup birleştirmez)
        $header['share_group_id'] = $this->claimShareGroup($rows);
        // Önceki tarihler: tarih değişirse eski geceler de envanterde yeniden sayılır (denetim bulgu 6)
        $old = $existing ? DB::table('pms_reservations')->whereIn('id', array_values($existing))->selectRaw('MIN(arrival_date) AS a, MAX(departure_date) AS d')->first() : null;
        // Oda sayısı düştüyse fazla kardeşler (X-k, k > oda sayısı) iptal edilir (denetim bulgu 3)
        $dropped = DB::table('pms_reservations')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)
            ->where('legacy_id', 'like', $legacy.'-%')->whereNotIn('legacy_id', $keys)->get(['id', 'legacy_id', 'status', 'arrival_date', 'departure_date'])
            ->filter(fn ($r) => preg_match('/^'.preg_quote($legacy, '/').'-\d+$/', (string) $r->legacy_id));
        foreach ($dropped as $r) {
            if (in_array($r->status, ['tentative', 'confirmed', 'waitlist', 'inquiry'], true)) {
                DB::table('pms_reservations')->where('id', $r->id)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'room_id' => null, 'updated_at' => now()]);
                DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->update(['status' => 'cancelled', 'room_id' => null, 'updated_at' => now()]);
                DB::table('pms_reservation_status_logs')->insert(['reservation_id' => $r->id, 'from_status' => $r->status, 'to_status' => 'cancelled',
                    'business_date' => $this->property->current_business_date->toDateString(), 'user_id' => $this->userId, 'created_at' => now()]);
            }
        }
        $bookingId = null;
        if ($rooms > 1) {
            $bookingId = DB::table('pms_reservations')->whereIn('id', array_values($existing) ?: [0])->value('booking_id')
                ?? DB::table('pms_bookings')->insertGetId($this->fit('pms_bookings', ['property_id' => $this->propertyId, 'booking_number' => $this->numbers->next($this->propertyId, 'booking'),
                    'name' => $this->s($head, 'PARTY_LONGDESC') ?? DB::table('pms_profiles')->where('id', $profileId)->value('display_name'),
                    'booker_name' => $header['booker_name'], 'legacy_id' => $legacy, 'created_at' => now(), 'updated_at' => now()]));
        }

        $ids = [];
        foreach ($keys as $i => $key) {
            $values = $header + ['booking_id' => $bookingId, 'legacy_id' => $key];
            if ($i > 0) {
                $values['room_id'] = null;   // ek odalara oda RS PMS'te atanır
            }
            $nights = array_map(fn ($night) => array_merge($night, ['room_id' => $i === 0 ? $night['room_id'] : null, 'legacy_id' => $i === 0 ? $night['legacy_id'] : null]), $nightRows);
            $keep = isset($existing[$key]) ? ($manualKeep[$key] ?? []) : [];
            if (isset($existing[$key]) && $keep) {
                $id = (int) $existing[$key];
                [$values, $nights] = $this->keepManual($id, $values, $nights, $keep);
                DB::table('pms_reservations')->where('id', $id)->update($values);
                if ($nights !== null) {
                    $this->syncNights($id, $nights);
                }
                $nights = null;
            } elseif (isset($existing[$key])) {
                $id = (int) $existing[$key];
                DB::table('pms_reservations')->where('id', $id)->update($values);
                $this->syncNights($id, $nights);
                $nights = null;
            } else {
                $id = (int) DB::table('pms_reservations')->insertGetId($values + [
                    'confirmation_number' => $i === 0 ? $legacy : $key,
                    'created_at' => self::dateTime($this->s($head, 'CREATED_DATE')) ?? now(), 'created_by' => $this->userId,
                ]);
                DB::table('pms_reservation_status_logs')->insert(['reservation_id' => $id, 'from_status' => null, 'to_status' => $status,
                    'business_date' => $this->property->current_business_date->toDateString(), 'user_id' => $this->userId, 'created_at' => now()]);
            }
            foreach ($nights ?? [] as $night) {
                DB::table('pms_reservation_nights')->insert(array_merge($night, ['reservation_id' => $id, 'property_id' => $this->propertyId,
                    'created_at' => now(), 'updated_at' => now()]));
            }
            if ($status === 'in_house') {
                if ($values['room_id']) {
                    // Odanın şimdiki misafiri: odada içeride konaklayan varken günübirlik onun yerine geçmez (aynı oda / aynı gün, docs/06)
                    $current = DB::table('pms_rooms')->where('id', $values['room_id'])->value('current_reservation_id');
                    $keep = $current && (int) $current !== $id && ! empty($values['is_day_use'])
                        && DB::table('pms_reservations')->where('id', $current)->where('status', 'in_house')->where('room_id', $values['room_id'])->exists();
                    DB::table('pms_rooms')->where('id', $values['room_id'])->update(['fo_status' => 'occupied'] + ($keep ? [] : ['current_reservation_id' => $id]));
                }
                // Var olan folyo kilitlenmez: harcama yazan ekran folyoyu tutup rezervasyonu bekler (kilitlenme)
                if (! DB::table('pms_folios')->where('reservation_id', $id)->where('window', 1)->exists()) {
                    $this->sliced ? $this->folioless[] = $id : $this->folios->window(Reservation::query()->findOrFail($id), 1);
                }
            }
            $ids[] = $id;
        }
        $this->reservations[$legacy] = $ids;
        $to = $dayUse ? $arrival : CarbonImmutable::parse($departure)->subDay()->toDateString();
        if (array_filter($manualKeep)) {   // korunan tarihler müsaitlik aralığına girsin
            $range = DB::table('pms_reservations')->whereIn('id', $ids)->selectRaw('MIN(arrival_date) AS a, MAX(departure_date) AS d')->first();
            $arrival = min($arrival, substr((string) $range->a, 0, 10));
            $to = max($to, CarbonImmutable::parse(substr((string) $range->d, 0, 10))->subDay()->toDateString());
        }
        foreach (array_merge($old && $old->a ? [$old] : [], $dropped->map(fn ($r) => (object) ['a' => $r->arrival_date, 'd' => $r->departure_date])->all()) as $range) {
            $arrival = min($arrival, substr((string) $range->a, 0, 10));   // eski tarihler / iptal edilen kardeşler de yeniden sayılır
            $to = max($to, substr((string) $range->d, 0, 10));
        }

        $this->dropLateStay($legacy);   // konaklama artık RS PMS'te sayılır (inceleme A5)

        return [$ids, ! $existing, count($nightRows) * count($ids), (float) $header['total_room_amount'] * count($ids), $arrival, max($arrival, $to),
            (string) ($header['currency_code'] ?? $this->property->base_currency)];
    }

    /**
     * Var olan rezervasyonun gecelerini kaynağa fark ile uydurur (HATA-50): değişen gece güncellenir, eksik eklenir, fazla izi yazılarak silinir.
     * Değişmeyen geceye dokunulmaz (eskiden her turda hepsi silinip yeniden yazılıyordu).
     *
     * @param  list<array<string, mixed>>  $nights
     */
    private function syncNights(int $id, array $nights): void
    {
        $old = DB::table('pms_reservation_nights')->where('reservation_id', $id)->get()->keyBy(fn ($n) => substr((string) $n->stay_date, 0, 10));
        $same = function ($a, $b): bool {
            if ($a === null || $b === null) {
                return $a === $b || (string) $a === (string) $b;
            }
            if (is_bool($b)) {
                return (bool) $a === $b;
            }
            if (is_numeric($a) && is_numeric($b)) {
                return abs((float) $a - (float) $b) < 0.000001;
            }

            return (string) $a === (string) $b || substr((string) $a, 0, 10) === (string) $b && strlen((string) $b) === 10;
        };
        $seen = [];
        foreach ($nights as $night) {
            $date = substr((string) $night['stay_date'], 0, 10);
            $seen[$date] = true;
            $was = $old[$date] ?? null;
            if (! $was) {
                DB::table('pms_reservation_nights')->insert(array_merge($night, ['reservation_id' => $id, 'property_id' => $this->propertyId,
                    'created_at' => now(), 'updated_at' => now()]));

                continue;
            }
            $changed = array_filter($night, fn ($v, $k) => ! property_exists($was, $k) || ! $same($was->{$k}, $v), ARRAY_FILTER_USE_BOTH);
            if (array_key_exists('legacy_id', $changed) && $was->legacy_id !== null) {
                NightRows::relinked($id, $this->propertyId, $was, $changed['legacy_id'] !== null ? (string) $changed['legacy_id'] : null);   // HATA-150
            }
            if ($changed) {
                DB::table('pms_reservation_nights')->where('id', $was->id)->update($changed + ['updated_at' => now()]);
            }
        }
        $gone = $old->filter(fn ($n, $date) => ! isset($seen[$date]))->pluck('id')->all();
        NightRows::delete($id, $this->propertyId, array_map('intval', $gone));   // HATA-150: iz bırakarak
    }

    /**
     * Korunan alan gruplarını RS PMS'teki değerlerle bırakır. Tarihler korunuyorsa gece satırlarına dokunulmaz (null döner);
     * yoksa kaynağın geceleri korunan oda / kişi / fiyat alanları RS PMS'teki geceden (yoksa başlıktan) alınarak yazılır.
     *
     * @param  array<string, mixed>  $values
     * @param  list<array<string, mixed>>  $nights
     * @param  list<string>  $keep
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>|null}
     */
    private function keepManual(int $id, array $values, array $nights, array $keep): array
    {
        $current = (array) DB::table('pms_reservations')->where('id', $id)->first();
        foreach ($keep as $group) {
            foreach (self::KEEP[$group] as $column) {
                unset($values[$column]);
            }
        }
        $old = DB::table('pms_reservation_nights')->where('reservation_id', $id)->get()->keyBy(fn ($n) => substr((string) $n->stay_date, 0, 10));
        if (in_array('dates', $keep, true)) {
            // Geceler RS PMS tarihlerinde kalır; korunmayan oda gecelere de yansır
            if (! in_array('room', $keep, true) && array_key_exists('room_id', $values)) {
                DB::table('pms_reservation_nights')->where('reservation_id', $id)->where('stay_date', '>=', $this->property->current_business_date->toDateString())
                    ->update(['room_id' => $values['room_id']]);
            }

            return [$this->followKeptDates($id, $current, $values, $nights, $keep, $old), null];
        }
        foreach ($nights as &$night) {
            $was = $old[$night['stay_date']] ?? null;
            if (in_array('status', $keep, true)) {   // elle kesinleşen / iptal edilen: gecenin durumu RS PMS'teki gibi
                $night['status'] = $was->status ?? ($current['status'] === 'cancelled' ? 'cancelled' : 'expected');
            }
            if (in_array('room', $keep, true)) {
                $night['room_id'] = $current['room_id'];
            }
            if (in_array('pax', $keep, true)) {
                foreach (self::KEEP['pax'] as $column) {   // personelin girdiği kişi sayısı bütün gecelere
                    $night[$column] = $current[$column];
                }
            }
            if (in_array('rate', $keep, true)) {
                if ($was) {
                    foreach (self::KEEP_NIGHT_RATE as $column) {
                        $night[$column] = $was->{$column};
                    }
                } else {   // yeni gece: kaynağın tutarı, RS PMS'teki fiyat kodu
                    $night['rate_code_id'] = $current['rate_code_id'];
                    $night['package_id'] = $this->ratePackage((int) $current['rate_code_id']);
                }
            }
        }
        unset($night);
        if (in_array('rate', $keep, true)) {
            $values['total_room_amount'] = round(collect($nights)->sum('amount'), 2);
            $values['total_package_amount'] = round(collect($nights)->sum('package_amount'), 2);
            $values['is_rate_overridden'] = collect($nights)->contains(fn ($n) => (bool) $n['is_overridden']);
        }

        return [$values, $nights];
    }

    /**
     * HATA-154: tarihleri RS PMS'te elle değişmiş rezervasyonun korunan gecelerine Fidelio'nun elle değişmeyen alanları yazılır; başlık ile
     * geceler ayrışmaz. Oda tipi her gecede başlığınki (ortak gecede Fidelio gecesininki). Kişi korunmuyorsa ortak gecede Fidelio gecesinin,
     * yalnız RS PMS'te olan gecede başlığın kişi sayısı. Fiyat korunmuyorsa ortak gecede Fidelio gecesinin fiyat alanları (kod, tutar, döviz),
     * yalnız RS PMS'te olan gecede yeni fiyat koduna göre RS PMS fiyatı (fiyat kodunun o güne fiyatı yoksa son Fidelio gecesinin tutarı,
     * "eski PMS fiyatı"). Elle fiyatlı gecenin (kart / gece fiyatı; Fidelio fiyatı değil) fiyat alanları ve folyoya işlenmiş gece değişmez.
     * Başlığın toplamları iptal olmayan gecelerden.
     *
     * @param  array<string, mixed>  $current  RS PMS'teki başlık
     * @param  array<string, mixed>  $values  yazılacak başlık (korunanlar çıkarılmış)
     * @param  list<array<string, mixed>>  $nights  Fidelio geceleri
     * @param  list<string>  $keep
     * @param  Collection<string, object>  $old  RS PMS geceleri (tarih → satır)
     * @return array<string, mixed> başlık değerleri
     */
    private function followKeptDates(int $id, array $current, array $values, array $nights, array $keep, $old): array
    {
        $header = array_merge($current, $values);
        $fidelio = collect($nights)->keyBy(fn ($n) => substr((string) $n['stay_date'], 0, 10));
        $keepPax = in_array('pax', $keep, true);
        $keepRate = in_array('rate', $keep, true);
        $lastFidelio = $fidelio->sortKeys()->last();
        $today = $this->property->current_business_date->toDateString();
        $rateCode = $keepRate ? null : RateCode::query()->with('package', 'roomTransactionCode')->find($header['rate_code_id']);
        foreach ($old as $date => $was) {
            if ($was->status === 'cancelled' || $was->posted_posting_id !== null) {
                continue;   // iptal gece toplama girmez; folyoya işlenmiş gece değişmez
            }
            $f = $fidelio[$date] ?? null;
            if ($f === null && $date < $today) {
                continue;   // yalnız RS PMS'te olan geçmiş gece olduğu gibi kalır: yeniden fiyatlanmaz, oda tipi / kişi değişmez
            }
            $set = ['room_type_id' => $f['room_type_id'] ?? $header['room_type_id']];
            if (! $keepPax) {
                foreach (self::KEEP['pax'] as $column) {
                    $set[$column] = $f[$column] ?? $header[$column];
                }
            }
            $manual = (bool) $was->is_overridden && $was->override_source !== null && $was->override_source !== 'legacy';
            if (! $keepRate && ! $manual) {
                if ($f !== null) {
                    foreach (self::KEEP_NIGHT_RATE as $column) {
                        $set[$column] = $f[$column];
                    }
                } else {
                    $set += $this->rsNightPrice($rateCode, $header, $set + (array) $was, $date, $lastFidelio);
                }
            }
            DB::table('pms_reservation_nights')->where('id', $was->id)->update($set + $this->staleForeign($was, $set) + ['updated_at' => now()]);
        }
        $active = DB::table('pms_reservation_nights')->where('reservation_id', $id)->where('status', '<>', 'cancelled');
        $values['total_room_amount'] = round((float) (clone $active)->sum('amount'), 2);
        $values['total_package_amount'] = round((float) (clone $active)->sum('package_amount'), 2);
        if (! $keepRate) {
            $values['is_rate_overridden'] = (clone $active)->where('is_overridden', true)->exists();
        }

        return $values;
    }

    /**
     * Gecenin yazılmayan döviz alanları: para birimi değiştiyse kur ve bütün döviz tutarları, değişmediyse yalnız TL karşılığı değişenlerin
     * döviz tutarı boşalır (ReservationService::staleForeign ile aynı kural); eski kur / döviz tutarı gecede kalmaz.
     *
     * @param  array<string, mixed>  $set
     * @return array<string, null>
     */
    private function staleForeign(object $was, array $set): array
    {
        $currency = array_key_exists('currency_code', $set) && $set['currency_code'] !== $was->currency_code;
        $pairs = ['foreign_amount' => 'amount', 'foreign_net_amount' => 'net_amount', 'package_foreign_amount' => 'package_amount',
            'package_included_foreign_amount' => 'package_included_amount', 'manual_foreign_amount' => 'manual_amount'];
        $stale = array_filter($pairs, fn ($base, $foreign) => ! array_key_exists($foreign, $set) && ($currency || (array_key_exists($base, $set)
            && (($was->{$base} === null) !== ($set[$base] === null) || abs((float) $was->{$base} - (float) $set[$base]) >= 0.005))), ARRAY_FILTER_USE_BOTH);

        return array_fill_keys(array_keys($stale), null) + ($currency && ! array_key_exists('exchange_rate', $set) ? ['exchange_rate' => null] : []);
    }

    /**
     * Yalnız RS PMS'te olan gece: başlığın fiyat koduna göre RS PMS fiyatı (fiyat motoru). Fiyat kodunun o güne fiyatı yoksa (Geçiş
     * Merkezi'nden açılmış fiyatsız kod) son Fidelio gecesinin tutarı "eski PMS fiyatı" olarak.
     *
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $night  gecenin güncel alanları
     * @param  array<string, mixed>|null  $lastFidelio
     * @return array<string, mixed>
     */
    private function rsNightPrice(?RateCode $rateCode, array $header, array $night, string $date, ?array $lastFidelio): array
    {
        $chargeType = (int) ($header['charge_room_type_id'] ?? $header['room_type_id']);
        $set = ['rate_code_id' => $header['rate_code_id'], 'package_id' => $this->ratePackage((int) $header['rate_code_id']), 'charge_room_type_id' => $chargeType,
            'currency_code' => $header['currency_code'] ?? $night['currency_code'] ?? null];
        $bands = [];
        foreach (ChildCategories::FIELDS as $band => $column) {
            $bands[$band] = (int) ($night[$column] ?? 0);
        }
        $quote = $rateCode ? app(RateCalculator::class)->quote($rateCode, $chargeType, CarbonImmutable::parse($date), (int) $night['adults'], $bands) : null;
        if ($quote !== null && $quote->amount !== null) {
            $amount = round((float) $quote->amount, 2);
            $foreign = $set['currency_code'] !== null && $set['currency_code'] !== $this->property->base_currency;

            return $set + ['amount' => $amount, 'net_amount' => round((float) app(TaxCalculator::class)->split($rateCode->roomTransactionCode, $amount, CarbonImmutable::parse($date))['net'], 2),
                'package_amount' => $quote->packageAmount, 'package_included_amount' => $rateCode->package?->is_included_in_rate ? $quote->packageAmount : 0,
                'manual_amount' => null, 'is_overridden' => false, 'override_source' => null, 'foreign_amount' => $foreign ? $amount : null,
                'is_complimentary' => (bool) ($header['is_complimentary'] ?? false), 'is_house_use' => (bool) ($header['is_house_use'] ?? false)];
        }
        if ($lastFidelio === null) {
            return [];
        }
        $legacy = array_intersect_key($lastFidelio, array_flip(self::KEEP_NIGHT_RATE));

        return array_merge($legacy, ['is_overridden' => true, 'override_source' => 'legacy', 'manual_amount' => $lastFidelio['amount']]);
    }

    private function defaultReservationType(bool $tentative): int
    {
        $query = DB::table('pms_reservation_types')->where('property_id', $this->propertyId)->orderBy('id');

        return (int) ((clone $query)->where('is_guaranteed', ! $tentative)->value('id') ?? $query->value('id'));
    }

    private function linkedProfile(?string $legacy): ?int
    {
        return $this->current($legacy);
    }

    /**
     * Fidelio kimliğinin RS PMS'teki güncel profili: RS PMS'te (ya da Fidelio'da) birleştirildiyse kalan profil (merged_into_id zinciri).
     * Alt okumalar (kimlik bildirimi, bağ, kart, istatistik) ve rezervasyonlar buna yazılır; birleşmiş profil yeniden dolmaz.
     */
    private function current(?string $legacy): ?int
    {
        $id = $legacy !== null && $legacy !== '' ? ($this->profiles[$legacy] ?? null) : null;
        for ($i = 0; $id !== null && $i < 10; $i++) {
            $next = DB::table('pms_profiles')->where('id', $id)->value('merged_into_id');
            if ($next === null) {
                break;
            }
            $id = (int) $next;
        }

        return $id;
    }

    /** current(), satır kilidiyle (dilimde zaten alınmıştır, lockSlice): anonimlik ve elle değişiklik denetimi bundan sonra yapılır. */
    private function lockCurrent(string $legacy): ?int
    {
        $id = $this->current($legacy);
        if ($id !== null && ! isset($this->lockedProfiles[$id])) {
            DB::table('pms_profiles')->where('id', $id)->lockForUpdate()->value('id');
            if (($now = $this->current($legacy)) !== $id) {   // kilit beklenirken birleştirildi
                DB::table('pms_profiles')->where('id', $id = $now)->lockForUpdate()->value('id');
            }
        }

        return $id;
    }

    private function namedProfile(string $type, ?string $name): ?int
    {
        if ($name === null) {
            return null;
        }
        $key = 'profile:'.$type;
        $this->lookups[$key] ??= DB::table('pms_profiles')->where('type', $type)->whereNull('deleted_at')->pluck('id', 'display_name')
            ->mapWithKeys(fn ($id, $n) => [Str::upper((string) $n) => (int) $id])->all();

        return $this->lookups[$key][Str::upper($name)] ?? null;
    }

    // ---------------------------------------------------------------- ek misafirler

    private function importGuests(string $file): void
    {
        $this->report['entities']['guests'] = array_diff_key($this->importGuestRows(self::rows($file), $file), ['batch_id' => 0]);
    }

    /** @param iterable<array<string, mixed>> $rows */
    private function importGuestRows(iterable $rows, string $file): array
    {
        $batch = $this->batch('guests', $file);
        $stats = ['read' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0];
        $this->loadReservationMap();
        // Ek misafir satırları rezervasyon başına ham kayıtta (inceleme Dev4): geçmiş konaklama tablosu yeniden kurulunca
        // (pms:legacy-stays) ek misafirler de buradan döner, Fidelio'ya gidilmez. Satırda yalnız iki numara var, kişisel veri yok.
        $rows = is_array($rows) ? $rows : iterator_to_array($rows, false);
        $byReservation = [];
        foreach ($rows as $row) {
            $byReservation[(string) $this->s($row, 'RESERVATION_ID', '')][] = $row;
        }
        foreach ($byReservation as $legacy => $list) {
            if ($legacy !== '') {
                LegacyRawRecords::store($this->propertyId, 'guests', self::FILES['guests'], $legacy, $list);
            }
        }
        foreach ($rows as $row) {
            $stats['read']++;
            $resIds = $this->reservations[(string) $this->s($row, 'RESERVATION_ID')] ?? [];
            $profileId = $this->current((string) $this->s($row, 'MULTIGUEST_PROFILE_ID'));
            if (! $resIds && $profileId && ! $this->anonymized([$profileId])
                && LegacyStays::accompany($this->propertyId, (string) $this->s($row, 'RESERVATION_ID'), (string) $this->s($row, 'MULTIGUEST_PROFILE_ID'), $profileId)) {
                $stats['history'] = ($stats['history'] ?? 0) + 1;   // RS PMS'te olmayan geçmiş konaklamanın ek misafiri: profil kartında geçmişi

                continue;
            }
            if (! $resIds || ! $profileId) {
                $stats['skipped']++;

                continue;
            }
            $resId = $resIds[0];
            if (DB::table('pms_reservations')->where('id', $resId)->value('profile_id') == $profileId
                || DB::table('pms_reservation_guests')->where('reservation_id', $resId)->where('profile_id', $profileId)->exists()) {
                $stats['skipped']++;

                continue;
            }
            DB::table('pms_reservation_guests')->insert(['reservation_id' => $resId, 'profile_id' => $profileId, 'role' => 'accompanying', 'created_at' => now(), 'updated_at' => now()]);
            $stats['created']++;
        }
        $this->finish($batch, $stats);
        $stats['batch_id'] = $batch;

        return $stats;
    }

    // ---------------------------------------------------------------- açık bakiyeler

    private function importBalances(string $file): void
    {
        $this->report['entities']['balances'] = array_diff_key($this->importBalanceRows(self::rows($file), $file), ['batch_id' => 0]);
    }

    /** @param iterable<array<string, mixed>> $rows */
    private function importBalanceRows(iterable $rows, string $file): array
    {
        $batch = $this->batch('balances', $file);
        $stats = ['read' => 0, 'used' => 0, 'windows' => 0, 'posted' => 0, 'already' => 0, 'mismatch' => 0, 'skipped_ledger' => 0, 'not_in_house' => 0, 'failed' => 0,
            'currency_skipped' => 0, 'fidelio_balance' => 0.0, 'imported_balance' => 0.0, 'skipped_reservations' => 0, 'skipped_posted_before' => 0, 'fidelio_balance_skipped' => []];
        $badBase = $badAmount = [];
        $this->loadReservationMap();
        $code = TransactionCode::query()->where('property_id', $this->propertyId)->where('code', $this->options['balance_code'])->first();
        if (! $code) {
            throw new \RuntimeException("Devir departman kodu bulunamadı: {$this->options['balance_code']}");
        }
        $inHouse = DB::table('pms_reservations')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)
            ->where('status', 'in_house')->pluck('id', 'legacy_id')->all();

        // rezervasyon → pencere → bakiye (harcama +, ödeme −)
        $balances = [];
        foreach ($rows as $row) {
            $stats['read']++;
            $res = (string) $this->s($row, 'POSTING_RES_ID');
            if (! isset($inHouse[$res])) {
                $stats['not_in_house']++;

                continue;
            }
            if (! in_array((string) $this->s($row, 'POSTING_LEDGERSTATUS', '0'), $this->options['ledgers'], true)) {
                $stats['skipped_ledger']++;

                continue;
            }
            // Tutar (POSTING_SUMUPAMOUNT) Fidelio'nun yerel para biriminde (BASECURRENCY, TRL → TRY). Yerel birim bilinmiyor ya da otelinkinden
            // farklıysa tutar kullanılamaz: satır rapora, rezervasyon devir almaz (tahmin yok). Kaydın kendi dövizi (POSTING_CURRENCY) yalnız
            // denetlenir: bilinmeyen kod eksik kod raporuna yazılır, yerel tutar yine kullanılır.
            if (($rawBase = $this->s($row, 'BASECURRENCY')) !== null && $this->currency($rawBase) !== $this->property->base_currency) {
                $stats['currency_skipped']++;
                $badBase[$res] = $rawBase;
                $badAmount[$res][$rawBase] = ($badAmount[$res][$rawBase] ?? 0.0) + $this->signedBalance($row);

                continue;
            }
            if (($rawPosting = $this->s($row, 'POSTING_CURRENCY')) !== null) {
                $this->currency($rawPosting);
            }
            $signed = $this->signedBalance($row);
            $window = (string) ($this->s($row, 'POSTING_WINDOW_ID') ?? $this->s($row, 'POSTING_FA_ID') ?? '0');
            $posting = (int) $this->s($row, 'POSTING_ID', '0');
            $balances[$res][$window] ??= ['amount' => 0.0, 'first' => $posting];
            $balances[$res][$window]['amount'] += $signed;
            $balances[$res][$window]['first'] = min($balances[$res][$window]['first'], $posting);
            $stats['used']++;
        }

        // Yerel birimi tutmayan rezervasyonun devri yazılmaz (eksik devir yanlış devirden iyidir). Atlanan tutar para birimine göre ayrı
        // toplamda ve sayısıyla raporlanır: "Fidelio = aktarılan" eşitliği atlananı gizlemesin (inceleme bulgusu 1). Aynı rezervasyonun yerel
        // birimli satırları da atlanır, yerel birimde sayılır.
        $skipped = [];
        foreach ($badAmount as $res => $byCode) {
            foreach ($byCode as $raw => $amount) {
                $skipped[$raw] = ($skipped[$raw] ?? 0.0) + $amount;
            }
            foreach ($balances[$res] ?? [] as $w) {
                $skipped[$this->property->base_currency] = ($skipped[$this->property->base_currency] ?? 0.0) + $w['amount'];
            }
        }
        ksort($skipped);
        $stats['fidelio_balance_skipped'] = array_map(fn ($v) => round($v, 2), $skipped);
        $stats['skipped_reservations'] = count($badBase);
        foreach ($badBase as $res => $raw) {
            unset($balances[$res]);
            $stats['failed']++;
            // Önceki aktarımda devri yazılmış (folyoda duruyor), şimdi birim uyuşmuyor: "aktarılmadı" değil, ayrı sayılır (kontrol edilmeli)
            if (DB::table('pms_postings')->where('idempotency_key', 'like', 'fidelio-balance-'.$res.'-%')->whereNull('reversed_by_id')->exists()) {
                $stats['skipped_posted_before']++;
            }
            $this->error($batch, (string) $res, MigrationNote::make('pms.migration.base_currency_mismatch', ['code' => $raw, 'base' => $this->property->base_currency]),
                ['BASECURRENCY' => $raw]);
        }
        foreach ($balances as $res => $windows) {
            uasort($windows, fn ($a, $b) => $a['first'] <=> $b['first']);
            $number = 0;
            foreach ($windows as $windowId => $w) {
                $number = min(8, $number + 1);
                $amount = round($w['amount'], 2);
                $stats['windows']++;
                $stats['fidelio_balance'] = round($stats['fidelio_balance'] + $amount, 2);
                if (abs($amount) < 0.005) {
                    continue;
                }
                // Yeniden çalıştırma (denetim bulgu 5): devir kaydı bir kez yazılır. Varsa yazılmaz; bakiye değiştiyse fark raporlanır,
                // folyodaki gerçek tutar toplanır (yanlış toplam gösterilmez). Fark elle düzeltilir (docs/06 §6.6).
                $previous = DB::table('pms_postings')->where('idempotency_key', 'fidelio-balance-'.$res.'-'.$windowId)->first(['id', 'amount', 'reversed_by_id']);
                if ($previous) {
                    $onFolio = $previous->reversed_by_id ? 0.0 : round((float) $previous->amount, 2);
                    $stats['imported_balance'] = round($stats['imported_balance'] + $onFolio, 2);
                    if (abs($onFolio - $amount) < 0.005) {
                        $stats['already']++;
                    } else {
                        $stats['mismatch']++;
                        $this->error($batch, $res.'/'.$windowId, MigrationNote::make('pms.migration.balance_mismatch',
                            ['folio' => number_format($onFolio, 2, '.', ''), 'source' => number_format($amount, 2, '.', '')]));
                    }

                    continue;
                }
                try {
                    $reservation = Reservation::query()->findOrFail((int) $inHouse[$res]);
                    $folio = $this->folios->window($reservation, $number);
                    Folio::query()->whereKey($folio->id)->update(['legacy_id' => (string) $windowId]);
                    $this->postings->charge($folio, $code, $amount, 1, 'Fidelio devir bakiyesi', [
                        'amount_is_gross' => true,
                        'source' => 'import', 'legacy_id' => 'BAL-'.$res.'-'.$windowId, 'idempotency_key' => 'fidelio-balance-'.$res.'-'.$windowId,
                        'posted_by' => $this->userId, 'note' => 'Fidelio pencere '.$windowId,
                    ]);
                    $stats['posted']++;
                    $stats['imported_balance'] = round($stats['imported_balance'] + $amount, 2);
                } catch (Throwable $e) {
                    LockConflict::rethrow($e);   // 1205 / 1213: kayıt hatası değil, parti geri alınır ve yeniden denenir
                    $stats['failed']++;
                    $this->error($batch, $res.'/'.$windowId, SafeError::of($e));
                }
            }
        }
        $this->finish($batch, $stats + ['total' => $stats['windows'], 'imported' => $stats['posted']]);
        $stats['batch_id'] = $batch;

        return $stats;
    }

    private function loadReservationMap(): void
    {
        if ($this->reservations) {
            return;
        }
        foreach (DB::table('pms_reservations')->where('property_id', $this->propertyId)->where('legacy_system', self::SYSTEM)->get(['id', 'legacy_id']) as $r) {
            $this->reservations[preg_replace('/-\d+$/', '', (string) $r->legacy_id)][] = (int) $r->id;
        }
    }

    // ---------------------------------------------------------------- yardımcılar

    /**
     * Eksik / boş kod notu (MigrationNote: ekranın dilinde, kod görünür). Serbest metin "'KOD' RS PMS'te yok" SafeError'da tırnak içi
     * kişisel veri sayılıp "'…'" olarak maskeleniyordu; hata listesinde hangi kodun eksik olduğu görünmüyordu (prova bulgusu).
     */
    /** Eksik kod notu; eslesme.json ile çevrilmişse aranan (RS PMS) kod ve Fidelio kodu birlikte: "AAA → BBB" */
    private static function codeNote(string $kind, ?string $code, ?string $source = null): string
    {
        return $code === null ? MigrationNote::make('pms.migration.code_empty', ['kind' => $kind])
            : MigrationNote::make('pms.migration.code_missing', ['kind' => $kind, 'code' => self::mappedLabel($code, $source)]);
    }

    /** Eslesme.json ile çevrilmiş kodun gösterimi: "AAA → BBB" (Fidelio → RS PMS); çevrilmemişse kod. */
    public static function mappedLabel(string $code, ?string $source): string
    {
        return $source !== null && $source !== '' && Str::upper($source) !== Str::upper($code) ? $source.' → '.$code : $code;
    }

    /** Kod → id; eslesme.json çevirisi uygulanır. Bulunamayan zorunlu kod hata, isteğe bağlı kod rapora "eksik kod" olarak yazılır. */
    private function lookup(string $kind, string $table, ?string $code, bool $required = true, string $column = 'code', ?string $desc = null, ?string $currency = null): ?int
    {
        if ($code === null) {
            if ($required) {
                throw new \RuntimeException(self::codeNote($kind, null));
            }

            return null;
        }
        $mapped = (string) ($this->map[$kind][$code] ?? $code);
        if (! isset($this->lookups[$table])) {
            $query = DB::table($table);
            if (Schema::hasColumn($table, 'property_id')) {
                $query->where('property_id', $this->propertyId);
            }
            $this->lookups[$table] = $query->pluck('id', $column)->mapWithKeys(fn ($id, $c) => [Str::upper((string) $c) => (int) $id])->all();
        }
        $id = $this->lookups[$table][Str::upper($mapped)] ?? null;
        if ($id === null) {
            // Eksik olan eşlenmiş (RS PMS'te aranan) koddur: liste, "Tanımı aç" ve pending() onu kullanır; Fidelio kodu yanında gösterilir
            $label = self::mappedLabel($mapped, $code);
            $this->report['missing_codes'][$kind][$label] = ($this->report['missing_codes'][$kind][$label] ?? 0) + 1;
            $this->issues[] = [$kind, 'unknown_code', $code];   // ham kayda Fidelio'nun ham değeri; "AAA → BBB" yalnız rapor / ekran
            $this->seen($kind, $mapped, $desc, $currency, $mapped !== $code ? $code : null);
            if ($required) {
                throw new \RuntimeException(self::codeNote($kind, $mapped, $code));
            }
        }

        return $id;
    }

    private function seen(string $kind, string $code, ?string $desc = null, ?string $currency = null, ?string $source = null): void
    {
        $s = $this->missingSeen[$kind][$code] ?? ['count' => 0, 'desc' => null, 'currency' => null, 'source' => null];
        $this->missingSeen[$kind][$code] = ['count' => $s['count'] + 1, 'desc' => $s['desc'] ?? $desc, 'currency' => $s['currency'] ?? $currency,
            'source' => $s['source'] ?? $source];
    }

    /**
     * Fidelio para birimi → RS PMS (FidelioCurrency: TRL → TRY, SFR → CHF, CDN → CAD; EUP / USP kendi kodlarıyla). Bilinmeyen kod tahmin
     * edilmez: null, eksik kod raporuna ve Geçiş Merkezi listesine yazılır.
     */
    private function currency(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $this->fx ??= new FidelioCurrency;
        $code = $this->fx->code($raw);
        if ($code === null) {
            $this->report['missing_codes']['currencies'][$raw] = ($this->report['missing_codes']['currencies'][$raw] ?? 0) + 1;
            $this->issues[] = ['currencies', 'unknown_code', $raw];
            $this->seen('currencies', $raw);
        }

        return $code;
    }

    /** Kod kolonu; Fidelio'nun "seçilmedi" yer tutucusu (PLACEHOLDERS) boş sayılır. */
    private function code(array $row, string $column): ?string
    {
        $v = $this->s($row, $column);

        return $v !== null && in_array(Str::upper((string) preg_replace('/\s+/', ' ', $v)), self::PLACEHOLDERS, true) ? null : $v;
    }

    /** Geçiş Merkezi'nden açılmış (Fidelio'dan açıldı) fiyat kodları: fiyatsız, gece tutarı Fidelio'dan, fiyat motoru yeniden hesaplamaz */
    private function legacyRate(?int $rateCodeId): bool
    {
        $this->lookups['legacy_rates'] ??= array_fill_keys(DB::table('pms_rate_codes')->where('property_id', $this->propertyId)
            ->whereNotNull('legacy_opened_at')->pluck('id')->map(fn ($v) => (int) $v)->all(), 0);

        return $rateCodeId !== null && isset($this->lookups['legacy_rates'][$rateCodeId]);
    }

    private function country(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }
        $this->lookups['countries'] ??= DB::table('pms_countries')->get(['code', 'iso3', 'fidelio_code'])
            ->flatMap(fn ($c) => array_filter([$c->code => $c->code, (string) $c->iso3 => $c->code, (string) $c->fidelio_code => $c->code], fn ($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH))->all();
        $mapped = (string) ($this->map['countries'][$code] ?? $code);
        $found = $this->lookups['countries'][Str::upper($mapped)] ?? null;
        if ($found === null) {
            $label = self::mappedLabel($mapped, $code);
            $this->report['missing_codes']['countries'][$label] = ($this->report['missing_codes']['countries'][$label] ?? 0) + 1;
            $this->issues[] = ['countries', 'unknown_code', $code];   // ham kayda Fidelio'nun ham değeri; "AAA → BBB" yalnız rapor / ekran
        }

        return $found;
    }

    /**
     * Fidelio dil kodu → iki harfli dil: eslesme.json `languages` önce, sonra tek / üç harfli kodlar ve geçerli iki harfli kod.
     * Bilinmeyen kod boş kalır ve eksik kod olarak raporlanır (kod eklenip yeniden okununca dolar).
     */
    private function language(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }
        $mapped = Str::upper((string) ($this->map['languages'][$code] ?? $code));
        $found = self::LANGUAGES[$mapped] ?? (in_array(Str::lower($mapped), self::ISO_LANGUAGES, true) ? Str::lower($mapped) : null);
        if ($found === null) {
            $label = self::mappedLabel($mapped, $code);
            $this->report['missing_codes']['languages'][$label] = ($this->report['missing_codes']['languages'][$label] ?? 0) + 1;
            $this->issues[] = ['languages', 'unknown_code', $code];   // ham kayda Fidelio'nun ham değeri; "AAA → BBB" yalnız rapor / ekran
        }

        return $found;
    }

    /** Satırdan değer (boş → $default). */
    private function s(array $row, string $column, ?string $default = null): ?string
    {
        $this->touched[$column] = true;
        $v = isset($row[$column]) ? trim((string) $row[$column]) : '';
        if (strlen($v) > 20) {
            $this->read[$v] = $column;
        }

        return $v === '' || Str::upper($v) === 'NULL' ? $default : $v;
    }

    private function file(string $view): ?string
    {
        foreach (glob($this->dir.'/*') ?: [] as $path) {
            if (preg_match('/^'.preg_quote($view, '/').'\.(csv|txt|tsv)$/i', basename($path))) {
                return $path;
            }
        }

        return null;
    }

    private function batch(string $entity, string $file): int
    {
        return (int) DB::table('pms_legacy_import_batches')->insertGetId(['entity' => $entity, 'source' => self::SYSTEM,
            'parameters' => json_encode(['file' => basename($file)] + array_intersect_key($this->options, array_flip(['from', 'with_cancelled', 'balance_code', 'ledgers', 'dry_run']))),
            'started_at' => now(), 'run_by' => $this->userId]);
    }

    /** @param array<string, mixed> $stats */
    private function finish(int $batch, array $stats): void
    {
        if ($this->missingSeen) {   // eksik kodlar Geçiş Merkezi listesine (kayıt işlemleri dışında; geri alınan kaydın kodu da görülmüştür)
            LegacyMissingCodes::record($this->propertyId, $this->missingSeen);
            $this->missingSeen = [];
        }
        DB::table('pms_legacy_import_batches')->where('id', $batch)->update([
            'finished_at' => now(), 'total' => (int) ($stats['total'] ?? $stats['read'] ?? 0),
            'imported' => (int) ($stats['imported'] ?? (($stats['created'] ?? 0) + ($stats['updated'] ?? 0))),
            'skipped' => (int) ($stats['skipped'] ?? 0), 'failed' => (int) ($stats['failed'] ?? 0),
        ]);
    }

    /** Hata kaydı. Kişisel veri yazılmaz; yalnız kodlar. */
    private function error(int $batch, string $legacy, string $message, ?array $payload = null): void
    {
        DB::table('pms_legacy_import_errors')->insert(['batch_id' => $batch, 'legacy_id' => Str::limit($legacy, 50, ''), 'error' => Str::limit($message, 500, ''),
            'payload' => $payload ? json_encode($payload) : null, 'created_at' => now()]);
        $this->report['errors'][] = $legacy.': '.$message;
    }

    /**
     * CSV satırları (başlık → değer). Ayraç ilk satırdan bulunur; UTF-8 değilse Windows-1254'ten çevrilir.
     *
     * @return \Generator<int, array<string, string>>
     */
    public static function rows(string $path): \Generator
    {
        $handle = fopen($path, 'r');
        $sample = (string) fread($handle, 65536);
        rewind($handle);
        $convert = ! mb_check_encoding(substr($sample, 0, strrpos($sample, "\n") ?: strlen($sample)), 'UTF-8');
        $firstLine = strtok($sample, "\n") ?: '';
        $delimiter = collect([';', ',', "\t", '|'])->sortByDesc(fn ($d) => substr_count($firstLine, $d))->first();
        $header = null;
        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($cells === [null]) {
                continue;
            }
            if ($convert) {
                $cells = array_map(fn ($c) => mb_convert_encoding((string) $c, 'UTF-8', 'Windows-1254'), $cells);
            }
            if ($header === null) {
                $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cells[0]);
                $header = array_map(fn ($h) => Str::upper(trim((string) $h, " \"\r")), $cells);

                continue;
            }
            $cells = array_pad(array_slice($cells, 0, count($header)), count($header), '');
            yield array_combine($header, array_map(fn ($c) => rtrim((string) $c, "\r"), $cells));
        }
        fclose($handle);
    }

    public static function date(?string $value): ?string
    {
        $dt = self::parseDate($value);

        return $dt?->toDateString();
    }

    /**
     * Doğum tarihi: iki haneli yılın yüzyılı belirsizse (20yy bugünden ileri değilse, ör. "15.03.15") okunmaz: boş kalır, ham değer veri
     * farkında. 20yy ilerideyse 19yy'dir ("15.03.80" → 1980, "15-MAR-45" → 1945). Tireli biçimde yalnız harfli ay (DD-MON-YY) iki haneli
     * yıldır; "80-12-31" (yy-aa-gg) tarih okumasının sonucunu alır.
     */
    public static function birthDate(?string $value): ?string
    {
        $date = self::date($value);
        if ($date === null || ! preg_match('/^\d{1,2}(?:[.\/]\d{1,2}[.\/]|-[A-Za-z]{3}-)(\d{2})(?:$|[ T])/', trim((string) $value), $m)) {
            return $date;
        }

        return 2000 + (int) $m[1] <= (int) now()->year ? null : (1900 + (int) $m[1]).substr($date, 4);
    }

    public static function dateTime(?string $value): ?string
    {
        return self::parseDate($value)?->toDateTimeString();
    }

    public static function time(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('/(?:^|\D)(\d{1,2})[:.](\d{2})(?:[:.](\d{2}))?\s*$/', trim($value), $m)) {
            return sprintf('%02d:%02d:00', (int) $m[1], (int) $m[2]);
        }

        return null;
    }

    private static function parseDate(?string $value): ?CarbonImmutable
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        // Gece yarısı "24:00": gün kaybolmaz, o günün tarihi (ham değer çağıranda / ham kayıtta kalır)
        if (preg_match('/^(.+?)[ T]24[:.]00(?:[:.]00)?(?:\.0+)?$/', $value, $m)) {
            return self::parseDate($m[1])?->startOfDay();
        }
        // İki haneli yıl (01.02.25, 01/02/25 23:10): Oracle'ın DD-MON-YY kuralı, 00–69 → 20yy, 70–99 → 19yy (doğum tarihi: birthDate)
        if (preg_match('/^(\d{1,2})([.\/])(\d{1,2})\2(\d{2})((?:[ T].*)?)$/', $value, $m)) {
            $value = $m[1].$m[2].$m[3].$m[2].((int) $m[4] < 70 ? '20' : '19').$m[4].$m[5];
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s', 'Y-m-d', 'd.m.Y H:i:s', 'd.m.Y H:i', 'd.m.Y', 'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y',
            'd-M-y H.i.s', 'd-M-y', 'd-M-Y H:i:s', 'd-M-Y'] as $format) {
            $dt = \DateTimeImmutable::createFromFormat('!'.$format, preg_replace('/\.\d+$/', '', $value));
            if ($dt !== false && \DateTimeImmutable::getLastErrors() === false && (int) $dt->format('Y') >= 1000) {
                return CarbonImmutable::instance($dt);
            }
        }
        // Takvimde olmayan gün (31.02.2025) strtotime'da sessizce sonraki aya kayar; yalnız saat ya da yıl ("12:30", "2025") bugüne düşer:
        // ikisi de okunamaz sayılır (boş kalır, ham değer veri farkında)
        $parsed = date_parse($value);
        if ($parsed['error_count'] > 0 || $parsed['warning_count'] > 0 || $parsed['year'] === false || $parsed['month'] === false || $parsed['day'] === false) {
            return null;
        }
        $ts = strtotime($value);

        return $ts !== false ? CarbonImmutable::createFromTimestamp($ts, date_default_timezone_get()) : null;
    }

    /** "1.234,56" / "1,234.56" / "1234,56" / "1234.56" → float. */
    public static function number(?string $value): ?float
    {
        $v = str_replace([' ', "\u{00A0}"], '', trim((string) $value));
        if ($v === '' || ! preg_match('/\d/', $v)) {
            return null;
        }
        $comma = strrpos($v, ',');
        $dot = strrpos($v, '.');
        if ($comma !== false && $dot !== false) {
            $v = $comma > $dot ? str_replace(',', '.', str_replace('.', '', $v)) : str_replace(',', '', $v);
        } elseif ($comma !== false) {
            $v = str_replace(',', '.', $v);
        }

        return is_numeric($v) ? (float) $v : null;
    }

    private static function bool(?string $value, bool $default = false): bool
    {
        if ($value === null) {
            return $default;
        }

        return in_array(Str::upper($value), ['1', 'Y', 'YES', 'T', 'TRUE', 'E', 'EVET'], true);
    }

    /** @var array<int, ?int> fiyat kodu → pansiyon */
    private array $ratePackages = [];

    private function ratePackage(?int $rateCodeId): ?int
    {
        if (! $rateCodeId) {
            return null;
        }
        if (! array_key_exists($rateCodeId, $this->ratePackages)) {
            $id = DB::table('pms_rate_codes')->where('id', $rateCodeId)->value('package_id');
            $this->ratePackages[$rateCodeId] = $id !== null ? (int) $id : null;
        }

        return $this->ratePackages[$rateCodeId];
    }
}
