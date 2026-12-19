<?php

namespace App\Rules;

use App\Domain\Profiles\Models\Profile;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Düşük w (Varsayılan (Suite8)): birleştirilmiş (düşen) profil rezervasyona, bloğa, cari hesaba, folyo ödeyicisine ya da kasa hareketine
 * bağlanamaz; ileti yaşayan profili adıyla gösterir. Varlık / tesis denetimi ayrı kuralda (exists).
 */
class NotMergedProfile implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_numeric($value)) {
            return;
        }
        $profile = Profile::withTrashed()->find((int) $value);
        if ($profile?->merged_into_id) {
            $fail(__('pms.merge.err_merged', ['name' => $profile->display_name, 'keep' => $profile->survivor()?->display_name ?? '#'.$profile->merged_into_id]));
        }
    }
}
