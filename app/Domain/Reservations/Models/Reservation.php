<?php

namespace App\Domain\Reservations\Models;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Codes\Models\ReservationType;
use App\Domain\Inventory\Models\Room;
use App\Domain\Inventory\Models\RoomType;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Rates\Models\RateCode;
use App\Support\Audit\Audited;
use App\Support\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use App\Domain\Reservations\Support\ChildCategories;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Tablo: pms_reservations — tasarım: docs/03-veritabani.md */
class Reservation extends Model
{
    use Audited;

    protected $table = 'pms_reservations';

    protected $guarded = ['id'];

    /** @var list<string> */
    protected array $auditExclude = ['legacy_hash'];

    protected static function booted(): void
    {
        // HATA-50: RS PMS'te elle değişen rezervasyonun kaynak özeti silinir; sonraki eşitleme turu onu yeniden değerlendirir.
        static::saving(function (self $r) {
            if ($r->exists && $r->legacy_hash !== null && ! $r->isDirty('legacy_hash') && $r->isDirty() && ! \App\Domain\Migration\Center\SyncContext::syncing()) {
                $r->legacy_hash = null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'total_room_amount' => 'decimal:2',
            'total_package_amount' => 'decimal:2',
            'deposit_required' => 'decimal:2',
            'credit_limit' => 'decimal:2', 'credit_limit_unlimited' => 'boolean',
            'arrival_date' => DateOnly::class,
            'departure_date' => DateOnly::class,
            'original_departure_date' => DateOnly::class,
            'planned_departure_date' => DateOnly::class,
            'deposit_due_date' => DateOnly::class,
            'sale_date' => DateOnly::class,
            'option_date' => DateOnly::class,
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'queued_at' => 'datetime',
            'room_assigned_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'no_show_at' => 'datetime',
            'check_in_business_date' => DateOnly::class,
            'check_out_business_date' => DateOnly::class,
            'is_room_locked' => 'boolean',
            'is_complimentary' => 'boolean',
            'is_house_use' => 'boolean',
            'uses_block_rate' => 'boolean',
            'is_walk_in' => 'boolean',
            'is_day_use' => 'boolean',
            'share_rate_together' => 'boolean',
            'wants_turndown' => 'boolean',
            'room_charges_allowed' => 'boolean',
            'child_ages' => 'array',
        ];
    }

    /**
     * Çocuk dağılımı [1 => CA1, 2 => CA2, 3 => CA3, 4 => Other CA]. Kategorisi yazılmamış çocuk (eski kayıt, aktarım: toplam > kategoriler)
     * Other CA sayılır, kaybolmaz.
     *
     * @return array{1: int, 2: int, 3: int, 4: int}
     */
    public function childBands(): array
    {
        return ChildCategories::complete([1 => $this->child_band_1, 2 => $this->child_band_2, 3 => $this->child_band_3, ChildCategories::OTHER => $this->child_other],
            (int) $this->children);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'profile_id');
    }

    /** Gece satırları ("nights" kolonu gece sayısıdır, ilişki adı onunla çakışmasın diye nightRows). */
    public function nightRows(): HasMany
    {
        return $this->hasMany(ReservationNight::class, 'reservation_id');
    }

    /**
     * HATA-102: konaklamaya ait (iptal edilmemiş) geceler. Kısaltma / erken çıkışta ön faturalı geceler silinmez, "cancelled" kalır
     * (mali kayıtlar ona bağlı); doluluk, müsaitlik, fiyat ve rapor hesapları yalnız bunları saymalı (bkz. ReservationNight::scopeActive).
     */
    public function activeNights(): HasMany
    {
        return $this->nightRows()->where('status', '<>', 'cancelled');
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class, 'room_type_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    public function rateCode(): BelongsTo
    {
        return $this->belongsTo(RateCode::class, 'rate_code_id');
    }

    public function reservationType(): BelongsTo
    {
        return $this->belongsTo(ReservationType::class, 'reservation_type_id');
    }

    public function folios(): HasMany
    {
        return $this->hasMany(Folio::class, 'reservation_id');
    }
}
