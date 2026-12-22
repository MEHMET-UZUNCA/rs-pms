<?php

use App\Console\Commands\TimezoneShift;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Denetim 9 / HATA-142: saat dilimi kesimi (cut-over). Eski (UTC) koddan yerel saatli koda geçen güncellemede bu göç, bakım modunda ve
 * servisler yeni kodla yeniden başlamadan çalışır; o an "timezone_shift.cutover" olarak saklanır ve pms:timezone-shift bundan sonra
 * yazılan satırı çevirmez. (Güncellemeyi canlıdaki ESKİ scripts/guncelle.sh yaptığı için kesim betikte değil burada kaydedilir.)
 *
 * Kaydetmez: uygulama UTC ise, çevirme yapılmış ya da kesim kayıtlıysa, yeni kod bu veritabanına daha önce yazmışsa (yerel farklı kalp
 * atışı ya da UTC'ye göre gelecekte kayıt — kesim bilinmiyor; komut --before ister). Boş veritabanında (yeni kurulum) kayıt zararsızdır:
 * bütün satırlar kesimden sonradır, hiçbiri çevrilmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(strtoupper((string) config('app.timezone')), ['UTC', 'Z', '+00:00'], true) || ! Schema::hasTable('pms_settings')) {
            return;
        }
        $exists = fn (string $key) => DB::table('pms_settings')->whereNull('property_id')->where('key', $key)->exists();
        if ($exists(TimezoneShift::MARK) || $exists(TimezoneShift::CUTOVER) || TimezoneShift::mixedDataSigns() !== []) {
            return;
        }
        DB::table('pms_settings')->insert(['property_id' => null, 'key' => TimezoneShift::CUTOVER, 'created_at' => now(), 'updated_at' => now(),
            'value' => json_encode(['utc' => now()->utc()->format('Y-m-d H:i:s'), 'source' => 'migration'])]);
    }

    public function down(): void
    {
        DB::table('pms_settings')->whereNull('property_id')->where('key', TimezoneShift::CUTOVER)->delete();
    }
};
