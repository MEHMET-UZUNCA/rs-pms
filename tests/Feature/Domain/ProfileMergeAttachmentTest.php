<?php

namespace Tests\Feature\Domain;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileMergeService;
use Illuminate\Support\Facades\DB;

/** Birleştirmede dosyalar kalan profile geçer; eskiden takılı kalanlar göçle taşınır. */
class ProfileMergeAttachmentTest extends DomainTestCase
{
    private function profile(string $name): Profile
    {
        return Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => $name, 'display_name' => $name]);
    }

    private function attach(string $type, int $id): int
    {
        return DB::table('pms_attachments')->insertGetId(['property_id' => $this->property, 'attachable_type' => $type, 'attachable_id' => $id, 'category' => 'identity',
            'file_name' => 'p.pdf', 'file_path' => 'x', 'mime' => 'application/pdf', 'size' => 1, 'created_at' => now()]);
    }

    public function test_attachments_follow_the_merge(): void
    {
        [$a, $b, $c] = [$this->profile('A'), $this->profile('B'), $this->profile('C')];
        [$file, $other] = [$this->attach('profile', $b->id), $this->attach('reservation', $b->id)];
        $on = fn (int $id) => (int) DB::table('pms_attachments')->where('id', $id)->value('attachable_id');
        app(ProfileMergeService::class)->merge($a->fresh(), $b->fresh(), null);
        $this->assertSame([$a->id, $b->id], [$on($file), $on($other)]);   // aynı kimlikli rezervasyonun dosyası değişmez

        // Göç: b → a → c zinciri, dosya b'de kalmış
        app(ProfileMergeService::class)->merge($c->fresh(), $a->fresh(), null);
        DB::table('pms_attachments')->where('id', $file)->update(['attachable_id' => $b->id]);
        (require database_path('migrations/2026_12_28_120000_merged_profile_attachments.php'))->up();
        $this->assertSame([$c->id, $b->id], [$on($file), $on($other)]);
    }
}
