<?php

namespace App\Domain\Inventory\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Tablo: pms_room_types — tasarım: docs/03-veritabani.md */
class RoomType extends Model
{
    use SoftDeletes;

    protected $table = 'pms_room_types';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_pseudo' => 'boolean',
            'is_active' => 'boolean',
            'is_bookable_online' => 'boolean',
        ];
    }

    /** Web sitesinde satılabilen oda tipleri: liste, müsaitlik ve rezervasyon uçlarının ortak kuralı. */
    public function scopeOnline(Builder $query, int $propertyId): void
    {
        $query->where('property_id', $propertyId)->where('is_active', true)->where('is_pseudo', false)->where('is_bookable_online', true);
    }

    /** Kişi sayısı oda tipine sığar mı (exceeded ile aynı kural). */
    public function fits(int $adults, int $children): bool
    {
        return self::exceeded($this, $adults, $children) === null;
    }

    /**
     * SORU-36: oda tipi kapasitesinin tek kuralı (Web API reddi, fiyat sorgusu, hızlı rezervasyon ve rezervasyon ekranı uyarısı).
     * En çok yetişkin, en çok çocuk (0: ayrı çocuk sınırı yok, toplam geçerli) ve en çok toplam kişi.
     *
     * @param  object  $type  max_adults, max_children, max_occupancy alanları olan oda tipi satırı
     * @return ?array{0: 'adults'|'children'|'total', 1: int, 2: int} aşılan sınır, izin verilen, girilen; sığıyorsa null
     */
    public static function exceeded(object $type, int $adults, int $children): ?array
    {
        $maxChildren = (int) ($type->max_children ?? 0);

        return match (true) {
            $adults > max(1, (int) $type->max_adults) => ['adults', max(1, (int) $type->max_adults), $adults],
            $maxChildren > 0 && $children > $maxChildren => ['children', $maxChildren, $children],
            $adults + $children > (int) $type->max_occupancy => ['total', (int) $type->max_occupancy, $adults + $children],
            default => null,
        };
    }

    public function roomClass(): BelongsTo
    {
        return $this->belongsTo(RoomClass::class, 'room_class_id');
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class, 'room_type_id');
    }
}
