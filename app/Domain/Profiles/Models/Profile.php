<?php

namespace App\Domain\Profiles\Models;

use App\Support\Audit\Audited;
use App\Support\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Tablo: pms_profiles — tasarım: docs/03-veritabani.md */
class Profile extends Model
{
    use Audited;
    use SoftDeletes;

    protected $table = 'pms_profiles';

    protected $guarded = ['id'];

    /** Medeni hal (pms_profiles.marital_status). Fidelio kimlik bildirimi yalnız E / B'yi eşler; diğer kodlar veri farkında görülünce eşlenir. */
    public const MARITAL_STATUSES = ['single', 'married', 'widowed', 'divorced'];

    protected function casts(): array
    {
        return [
            'birth_date' => DateOnly::class,
            'wedding_date' => DateOnly::class,
            'marketing_consent' => 'boolean',
            'no_mailing' => 'boolean',
            'no_emailing' => 'boolean',
            'store_private_data' => 'boolean',
            'wants_turndown' => 'boolean',
            'merged_at' => 'datetime',
            'commission_pct' => 'decimal:2',
            'marketing_consent_at' => 'datetime',
            'privacy_notice_at' => 'datetime',
        ];
    }

    public function communications(): HasMany
    {
        return $this->hasMany(ProfileCommunication::class, 'profile_id');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(ProfileAddress::class, 'profile_id');
    }

    /** Düşük w: birleştirilmiş (düşen) profilin bugün yaşayan profili (zincir izlenir); birleştirilmemişse null. */
    public function survivor(): ?self
    {
        $current = $this;
        for ($i = 0; $current->merged_into_id && $i < 20; $i++) {
            $next = self::withTrashed()->find($current->merged_into_id);
            if (! $next) {
                break;
            }
            $current = $next;
        }

        return $current->is($this) ? null : $current;
    }
}
