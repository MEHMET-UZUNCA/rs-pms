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

    /** Kişi sayısı oda tipine sığar mı (en çok yetişkin ve toplam kişi). */
    public function fits(int $adults, int $children): bool
    {
        return $adults <= max(1, (int) $this->max_adults) && $adults + $children <= (int) $this->max_occupancy;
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
