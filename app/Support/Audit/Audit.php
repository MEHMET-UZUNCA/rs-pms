<?php

namespace App\Support\Audit;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\Center\SyncContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Değişiklik kaydı (pms_audit_logs): kim, ne zaman, hangi kayıtta neyi neyden neye değiştirdi. Eloquent modelleri Audited trait'iyle
 * kendiliğinden yazar; DB::table ile yapılan önemli işlemler (rol yetkileri, overbooking, profil birleştirme …) Audit::record ile yazılır.
 * Kayıt başarısız olursa asıl işlem durmaz (denetim kaydı yan iştir).
 */
class Audit
{
    /** Kaydı tutulmayan alanlar (gürültü). */
    public const IGNORE = ['updated_at', 'created_at', 'updated_by', 'remember_token', 'last_login_at', 'balance', 'password', 'preferences', 'token', 'token_hash', 'pin_hash'];

    /** Silinen satırın izine de yazılmayan alanlar: parola, erişim anahtarı ve garanti kartı (pms_payment_tokens) bilgileri. */
    public const SECRET = ['password', 'remember_token', 'token', 'token_hash', 'pin_hash', 'brand', 'last4', 'expiry_month', 'expiry_year', 'holder_name'];

    /** Toplu aktarımın kaynağı (Audit::withSource): yalnız kaydın "kaynak" sütununa yazılır, eşitleme kurallarını (SyncContext) gevşetmez. */
    private static ?string $as = null;

    /**
     * Callback içinde yazılan kayıtların kaynağı (ör. Fidelio aktarımı: "fidelio_import"); personel işlemi "manual" sayılmaz (QA ay).
     * Canlı eşitleme (SyncContext) içindeyse onun kaynağı geçerlidir.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    public static function withSource(string $source, \Closure $callback): mixed
    {
        $previous = self::$as;
        self::$as = $source;
        try {
            return $callback();
        } finally {
            self::$as = $previous;
        }
    }

    /** Yazılacak kaynak: açık verilen, canlı eşitleme, toplu aktarım, yoksa "manual". */
    public static function source(): string
    {
        return SyncContext::syncing() ? SyncContext::source() : (self::$as ?? SyncContext::source());
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    public static function record(string $type, int $id, string $action, ?array $old = null, ?array $new = null, ?string $note = null, ?int $propertyId = null, ?string $source = null): void
    {
        try {
            self::recordOrFail($type, $id, $action, $old, $new, $note, $propertyId, $source);
        } catch (Throwable $e) {
            report($e);   // canlıda işlem düşmez
            if (app()->runningUnitTests()) {
                throw $e;   // testte gizli kalmasın (ör. MariaDB'de action VARCHAR(30) taşması)
            }
        }
    }

    /**
     * record ile aynı, ama kayıt yazılamazsa istisna yükselir: silinen verinin tek kopyası buradaysa (DeletedRows) çağıranın işlemi geri alınır.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    public static function recordOrFail(string $type, int $id, string $action, ?array $old = null, ?array $new = null, ?string $note = null, ?int $propertyId = null, ?string $source = null): void
    {
        $property = $propertyId ?? (app()->bound(Property::class) ? app(Property::class)->id : null);
        $request = app()->runningInConsole() ? null : request();
        $json = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
        DB::table('pms_audit_logs')->insert([
            'property_id' => $property, 'user_id' => auth()->id(), 'auditable_type' => $type, 'auditable_id' => $id, 'action' => $action, 'source' => $source ?? self::source(),
            'old_values' => $old ? json_encode($old, $json) : null, 'new_values' => $new ? json_encode($new, $json) : null,
            'note' => $note ? mb_substr($note, 0, 500) : null,
            'business_date' => $property ? DB::table('pms_properties')->where('id', $property)->value('current_business_date') : null,
            'ip' => $request?->ip(), 'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null, 'created_at' => now(),
        ]);
    }

    /** Kısa tip adı (App\Domain\Reservations\Models\Reservation → reservation). */
    public static function typeOf(object|string $model): string
    {
        return Str::snake(class_basename($model));
    }
}
