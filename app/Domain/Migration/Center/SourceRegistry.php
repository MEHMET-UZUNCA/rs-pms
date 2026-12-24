<?php

namespace App\Domain\Migration\Center;

use App\Domain\Migration\Center\Adapters\FidelioSuite8Adapter;
use Illuminate\Support\Facades\DB;

/**
 * Geçiş kaynakları. PMS: eski sistemin veritabanı bağdaştırıcısı. POS: kasa sisteminin RS PMS'e ulaşma yolu
 * (IFC8 log klasörü ya da aktarıcı — eski PMS canlıyken; doğrudan bağlantı — geçişten sonra). Yeni kaynak buraya eklenir.
 */
class SourceRegistry
{
    public const DEFAULT_PMS = 'fidelio_suite8';

    public const DEFAULT_POS = 'simphony_ifc8';

    /** @var array<string, class-string<PmsSourceAdapter>> */
    public const PMS = [
        'fidelio_suite8' => FidelioSuite8Adapter::class,
    ];

    /** POS kaynağı → Simphony arayüz kaydının (pms_pos_interfaces) kaynak değeri; arayüz tesis başına tektir. */
    public const POS = [
        'simphony_ifc8' => 'ifc8_log',
        'simphony_relay' => 'relay',
        'simphony_direct' => 'direct',
    ];

    public static function pms(string $key): PmsSourceAdapter
    {
        $class = self::PMS[$key] ?? self::PMS[self::DEFAULT_PMS];

        return app($class);
    }

    /** Simphony arayüz kaydı (yoksa null). */
    public static function posInterface(int $propertyId): ?object
    {
        return DB::table('pms_pos_interfaces')->where('property_id', $propertyId)->where('system', 'simphony')->orderBy('id')->first();
    }

    /** Arayüz kaydının kaynağına göre POS kaynağı anahtarı. */
    public static function posKey(?object $interface): ?string
    {
        return $interface ? (array_search($interface->source ?? 'direct', self::POS, true) ?: null) : null;
    }
}
