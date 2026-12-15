<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * İyimser kilit (Suite8 "kayıt başka bir kullanıcı tarafından değiştirildi"): form açılırken kaydın parmak izi gizli alana (`_lock`) yazılır;
 * kaydederken kayıt o arada değiştiyse kaydedilmez, kullanıcı girdisiyle forma döner. Alan gönderilmezse (API, eski form) kontrol yapılmaz.
 */
final class RecordLock
{
    public const FIELD = '_lock';

    /** Kaydın veritabanındaki hâlinin parmak izi. */
    public static function token(Model $model): string
    {
        $raw = $model->getRawOriginal();
        ksort($raw);

        return md5(json_encode(array_map(fn ($v) => $v === null ? null : (string) $v, $raw)));
    }

    /**
     * Kayıt form açıldıktan sonra değiştiyse ValidationException (forma geri, girdi korunur). Bir işlem (transaction) içinde çağrılırsa
     * satır kilitlenir; böylece kontrol ile kayıt arasında başka kayıt araya giremez.
     *
     * @throws ValidationException
     */
    public static function assertUnchanged(Request $request, Model $model): void
    {
        $sent = $request->input(self::FIELD);
        if (! is_string($sent) || $sent === '') {
            return;
        }
        $current = $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->first();
        if ($current && ! hash_equals(self::token($current), $sent)) {
            throw ValidationException::withMessages([self::FIELD => __('pms.common.record_changed')]);
        }
    }
}
