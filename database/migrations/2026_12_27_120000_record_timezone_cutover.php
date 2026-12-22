<?php

use App\Console\Commands\TimezoneShift;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

/**
 * Denetim 9 / HATA-142: saat dilimi kesiminin (cut-over) YEDEK kaydı. Asıl kaydı scripts/guncelle.sh, eski dinleyiciler durduktan sonra
 * yapar (--record-cutover; bu kaydın yerine geçer). Bu göç, güncellemeyi canlıdaki eski betik yaptığında da bir kesim bulunsun diye vardır.
 *
 * Hangi an:
 *  - Yapılandırma önbellekliyse: şimdi. Yeni kod önbellekteki eski app.timezone (UTC) ile çalışır. Bu yüzden burada app.timezone'a
 *    bakılmaz; o an hâlâ UTC görünebilir.
 *  - Önbellek yoksa: kodun çekildiği an (git reflog: HEAD'in son hareketi). Yeni kod o andan beri yerel yazıyor olabilir. Betikle
 *    güncellemede composer install önbelleği siler, bu yol seçilir; betik sonra kendi kesimiyle bu kaydın yerine geçer.
 *
 * Kaydetmez: çevirme yapılmış ya da kesim kayıtlıysa, ya da yeni kod daha önce yazmışsa (yerel farklı kalp atışı, UTC'ye göre gelecekte
 * kayıt). Kesim bilinmiyorsa komut --before ister. Boş veritabanında (yeni kurulum) kayıt zararsızdır: bütün satırlar kesimden sonradır.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pms_settings')) {
            return;
        }
        $exists = fn (string $key) => DB::table('pms_settings')->whereNull('property_id')->where('key', $key)->exists();
        if ($exists(TimezoneShift::MARK) || $exists(TimezoneShift::CUTOVER) || TimezoneShift::mixedDataSigns() !== []) {
            return;
        }
        $at = now()->utc();
        if (! app()->configurationIsCached()) {
            // %gd: reflog kaydının zamanı (HEAD@{unix}); %ct commit'in tarihidir, çekildiği an değil
            $moved = rescue(fn () => Process::path(base_path())->run(['git', 'reflog', '-1', '--date=unix', '--format=%gd']), null, false);
            $ts = $moved?->successful() && preg_match('/@\{(\d+)\}/', $moved->output(), $m) ? (int) $m[1] : 0;
            if ($ts > 0 && $ts < $at->getTimestamp()) {
                $at = $at->setTimestamp($ts);
            }
        }
        DB::table('pms_settings')->insert(['property_id' => null, 'key' => TimezoneShift::CUTOVER, 'created_at' => now(), 'updated_at' => now(),
            'value' => json_encode(['utc' => $at->format('Y-m-d H:i:s'), 'source' => 'migration', 'recorded_at' => now()->utc()->format('Y-m-d H:i:s')])]);
    }

    public function down(): void
    {
        DB::table('pms_settings')->whereNull('property_id')->where('key', TimezoneShift::CUTOVER)->delete();
    }
};
