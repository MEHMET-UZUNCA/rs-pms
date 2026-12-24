<?php

namespace App\Domain\Profiles\Support;

use App\Domain\Profiles\Models\Profile;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * QA br (Düşük w, Varsayılan (Suite8)): profil seçim listeleri birleştirilmiş (düşen) ve silinmiş profili göstermez; NotMergedProfile onu
 * zaten reddeder. Kaydın bugünkü profili listede değilse (birleştirilmiş, etkin değil) seçili değer kaybolmaz: başa eklenir, `note` alanında
 * nedeni yazar (birleştirilmişse yaşayan profil). Kaydedilirse doğrulama yine uygular.
 */
final class ProfileOptions
{
    /**
     * @param  Builder|EloquentBuilder  $query  listenin tür / durum koşulları (otel dahil)
     * @param  list<string>  $columns  id ve display_name dahil
     * @return Collection<int, object>
     */
    public static function get(Builder|EloquentBuilder $query, int|string|null $keepId, array $columns): Collection
    {
        $base = $query instanceof EloquentBuilder ? $query->toBase() : clone $query;
        $rows = $base->whereNull('merged_into_id')->whereNull('deleted_at')->get($columns)->map(fn ($r) => (object) ((array) $r + ['note' => null]));
        if (! $keepId || $rows->contains(fn ($r) => (int) $r->id === (int) $keepId)) {
            return $rows;
        }
        $kept = Profile::withTrashed()->find((int) $keepId);
        if (! $kept) {
            return $rows;
        }
        $note = match (true) {
            $kept->merged_into_id !== null => __('pms.merge.list_merged', ['keep' => $kept->survivor()?->display_name ?? '#'.$kept->merged_into_id]),
            $kept->deleted_at !== null => __('pms.merge.list_deleted'),
            default => __('pms.common.inactive'),
        };

        return $rows->prepend((object) (array_intersect_key($kept->getAttributes(), array_flip($columns)) + ['note' => $note]));
    }
}
