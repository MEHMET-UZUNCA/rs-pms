<?php

namespace App\Support;

use App\Domain\Core\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Kullanıcının o anki tesisteki izin kodları (pms_user_properties → pms_role_permissions), istek başına bir kez okunur (HATA-49).
 * Önbellek istek nesnesinin özniteliğinde durur: her HTTP isteği veritabanından yeniden okur, böylece rol / izin değişikliği ve
 * kullanıcının tesisten çıkarılması bir sonraki istekte geçerlidir (HATA-40). Aynı istekte yetki yazan kod forget() çağırır.
 */
final class PermissionSet
{
    private const ATTRIBUTE = '_pms_permission_sets';

    /** @param array<string, true> $codes */
    private function __construct(private readonly array $codes) {}

    public static function for(User $user): self
    {
        $propertyId = app()->bound(Property::class) ? app(Property::class)->id : null;
        $key = $user->id.'|'.($propertyId ?? '*');
        $request = request();
        $sets = (array) $request->attributes->get(self::ATTRIBUTE, []);
        if (! isset($sets[$key])) {
            $codes = DB::table('pms_user_properties as up')
                ->join('pms_role_permissions as rp', 'rp.role_id', '=', 'up.role_id')
                ->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('up.user_id', $user->id)->when($propertyId, fn ($q) => $q->where('up.property_id', $propertyId))
                ->distinct()->pluck('p.code')->all();
            $sets[$key] = new self(array_fill_keys(array_map('strval', $codes), true));
            $request->attributes->set(self::ATTRIBUTE, $sets);
        }

        return $sets[$key];
    }

    public static function forget(): void
    {
        request()->attributes->remove(self::ATTRIBUTE);
    }

    public function has(string $code): bool
    {
        return isset($this->codes[$code]);
    }
}
