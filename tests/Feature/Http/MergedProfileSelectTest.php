<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Reservations\Models\Block;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/**
 * QA br (Düşük w): blok formu ve hesap (FA) ödeyici listesi birleştirilmiş profili göstermez; kaydın profili birleştirilmişse seçili değer
 * kaybolmaz (yaşayan profil adıyla belirtilir) ve kaydedilirse NotMergedProfile reddeder.
 */
class MergedProfileSelectTest extends ReservationFixtureTestCase
{
    private function company(string $name): int
    {
        return DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'company', 'display_name' => $name, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function merge(int $drop, int $keep): void
    {
        DB::table('pms_profiles')->where('id', $drop)->update(['merged_into_id' => $keep, 'merged_at' => now()]);
    }

    /** @return array<string, string> option değeri => metni */
    private function selectOptions(string $html, string $select): array
    {
        preg_match('/<select[^>]*name="'.$select.'".*?<\/select>/s', $html, $m);
        preg_match_all('/<option value="(\d*)"[^>]*>(.*?)<\/option>/s', $m[0] ?? '', $o, PREG_SET_ORDER);

        return collect($o)->mapWithKeys(fn ($x) => [$x[1] => trim(html_entity_decode(strip_tags($x[2])))])->all();
    }

    public function test_block_form_hides_merged_profiles_and_keeps_the_saved_one(): void
    {
        $this->actingAs($this->user());
        $keep = $this->company('Kalan Firma');
        $drop = $this->company('Düşen Firma');
        $old = $this->company('Eski Firma');
        $this->merge($drop, $keep);

        $new = $this->selectOptions($this->get('/blocks/new')->assertOk()->getContent(), 'profile_id');
        $this->assertArrayHasKey((string) $keep, $new);
        $this->assertArrayNotHasKey((string) $drop, $new);

        $member = $this->book('2026-12-01', '2026-12-03');
        $block = Block::create(['profile_id' => $old, 'market_segment_id' => $member->market_segment_id, 'source_code_id' => $member->source_code_id,
            'property_id' => $this->property, 'code' => 'GRP', 'name' => 'Grup', 'type' => 'group', 'status' => 'tentative',
            'start_date' => '2026-12-01', 'end_date' => '2026-12-03', 'rate_code_id' => $this->rate]);
        $this->merge($old, $keep);
        $html = $this->get("/blocks/{$block->id}/edit")->assertOk()->getContent();
        $edit = $this->selectOptions($html, 'profile_id');
        $this->assertStringContainsString(__('pms.merge.list_merged', ['keep' => 'Kalan Firma']), $edit[(string) $old] ?? '');
        $this->assertMatchesRegularExpression('/<option value="'.$old.'"[^>]*selected/', $html);
        $this->assertArrayNotHasKey((string) $drop, $edit);
    }

    public function test_financial_account_payee_list_hides_merged_profiles_and_keeps_the_saved_one(): void
    {
        $this->actingAs($this->user());
        $keep = $this->company('Kalan Firma');
        $drop = $this->company('Düşen Firma');
        $payee = $this->company('Ödeyici Firma');
        $this->merge($drop, $keep);
        $this->assertArrayNotHasKey((string) $drop, $this->selectOptions($this->get('/financial-accounts/new')->assertOk()->getContent(), 'payee_profile_id'));

        $this->post('/financial-accounts', ['valid_from' => 't', 'name' => 'Hesap', 'payee_profile_id' => $payee])->assertSessionHasNoErrors();
        $fa = Folio::where('name', 'Hesap')->firstOrFail();
        $this->merge($payee, $keep);
        $html = $this->get("/financial-accounts/{$fa->id}/edit")->assertOk()->getContent();
        $this->assertStringContainsString(__('pms.merge.list_merged', ['keep' => 'Kalan Firma']), $this->selectOptions($html, 'payee_profile_id')[(string) $payee] ?? '');
        $this->assertMatchesRegularExpression('/<option value="'.$payee.'"[^>]*selected/', $html);
        $this->put("/financial-accounts/{$fa->id}", ['valid_from' => 't', 'name' => 'Hesap', 'payee_profile_id' => $payee])->assertSessionHasErrors('payee_profile_id');
    }
}
