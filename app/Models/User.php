<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Audit\Audited;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'username', 'initials', 'title', 'email', 'password', 'must_change_password', 'password_changed_at', 'phone', 'locale', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** Bütün tablolar pms_ önekli (2026_11_30_100000_prefix_laravel_tables). */
    protected $table = 'pms_users';

    use Audited;

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** Şifre değişince "beni hatırla" çerezleri geçersiz olur (HATA-41); açık oturumları EnsureActiveSession kapatır. */
    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if ($user->exists && $user->isDirty('password')) {
                $user->setRememberToken(Str::random(60));
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'locked_at' => 'datetime',
            'failed_login_count' => 'integer',
        ];
    }
}
