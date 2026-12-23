<?php

namespace App\Domain\Core\Services;

use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Web API istemcileri (pms_api_clients): anahtar üretme, ad / istek sınırı değiştirme, iptal. Ayarlar → Web API anahtarları ekranı ve
 * pms:api-client komutu aynı kuralları kullanır. Anahtarın kendisi yalnız create() dönüşünde vardır: veritabanında SHA-256 özeti durur,
 * değişiklik kaydına ve günlüğe ne anahtar ne özeti yazılır. İstemci satırı silinmez, kapatılır; kapatılan anahtar yeniden açılmaz.
 */
class ApiClientService
{
    /** web: web sitesi (oda tipi, fiyat, müsaitlik, rezervasyon); rooms: oda otomasyonu / KNX */
    public const SCOPES = ['web', 'rooms'];

    /** Geçerlilik (gün); 0 = süresiz (G-5) */
    public const DEFAULT_DAYS = 365;

    public const MAX_DAYS = 3650;

    /** İstemcide sınır boşsa dakikadaki istek sayısı (HATA-44) */
    public const READ_PER_MINUTE = 120;

    public const WRITE_PER_MINUTE = 30;

    /** Ekrandan girilebilecek en büyük sınır */
    public const MAX_PER_MINUTE = 6000;

    /**
     * @param  list<string>  $scopes
     * @param  array{read_per_minute?: ?int, write_per_minute?: ?int}  $limits
     * @return array{id: int, token: string}
     */
    public function create(int $propertyId, string $name, array $scopes, int $days = self::DEFAULT_DAYS, array $limits = []): array
    {
        $scopes = array_values(array_intersect(self::SCOPES, $scopes));
        if ($scopes === [] || $days < 0 || $days > self::MAX_DAYS) {
            throw new \InvalidArgumentException('Geçersiz kapsam ya da geçerlilik süresi.');
        }
        $token = 'rspms_'.Str::random(40);
        $row = ['name' => $name, 'scopes' => implode(',', $scopes), 'token_prefix' => substr($token, 0, 8), 'expires_at' => $days > 0 ? now()->addDays($days)->toDateTimeString() : null,
            'read_per_minute' => $limits['read_per_minute'] ?? null, 'write_per_minute' => $limits['write_per_minute'] ?? null];
        $id = DB::transaction(function () use ($propertyId, $row, $token) {
            $id = DB::table('pms_api_clients')->insertGetId($row + ['property_id' => $propertyId, 'token_hash' => hash('sha256', $token), 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('api_client', $id, 'created', null, $row, null, $propertyId);

            return $id;
        });

        return ['id' => $id, 'token' => $token];
    }

    /** Ad ve istek sınırı (kapsam ve süre değişmez: yeni anahtar açılır). @param array{name: string, read_per_minute: ?int, write_per_minute: ?int} $data */
    public function update(object $client, array $data): void
    {
        $old = array_intersect_key((array) $client, $data);
        $changed = array_filter($data, fn ($v, $k) => (string) $v !== (string) $old[$k], ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return;
        }
        DB::table('pms_api_clients')->where('id', $client->id)->update($changed + ['updated_at' => now()]);
        Audit::record('api_client', (int) $client->id, 'updated', array_intersect_key($old, $changed), $changed, null, (int) $client->property_id);
    }

    /** Anahtarı kapatır; zaten kapalıysa false. */
    public function revoke(object $client): bool
    {
        $done = DB::table('pms_api_clients')->where('id', $client->id)->where('is_active', true)->update(['is_active' => false, 'updated_at' => now()]) > 0;
        if ($done) {
            Audit::record('api_client', (int) $client->id, 'revoked', ['is_active' => true], ['name' => $client->name, 'token_prefix' => $client->token_prefix, 'is_active' => false],
                null, (int) $client->property_id);
        }

        return $done;
    }
}
