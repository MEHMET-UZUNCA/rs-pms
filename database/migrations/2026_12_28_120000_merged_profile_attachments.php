<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Birleştirilmiş (merged) profilde kalmış dosyalar kalan profile taşınır; zincirleme birleştirmede son profile. Yeniden çalıştırılabilir. */
return new class extends Migration
{
    public function up(): void
    {
        $into = DB::table('pms_profiles')->whereNotNull('merged_into_id')->pluck('merged_into_id', 'id');
        $stuck = DB::table('pms_attachments as a')->join('pms_profiles as p', 'p.id', '=', 'a.attachable_id')->where('a.attachable_type', 'profile')
            ->whereNotNull('p.merged_into_id')->distinct()->pluck('a.attachable_id');
        foreach ($stuck as $id) {
            [$target, $seen] = [(int) $id, []];
            while (isset($into[$target]) && ! isset($seen[$target])) {
                $seen[$target] = true;
                $target = (int) $into[$target];
            }
            if ($target !== (int) $id && ! isset($into[$target])) {
                DB::table('pms_attachments')->where('attachable_type', 'profile')->where('attachable_id', $id)->update(['attachable_id' => $target]);
            }
        }
    }

    public function down(): void {}
};
