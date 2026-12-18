<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Domain\DomainTestCase;

/** Düşük j: doğrulama iletisinde alan adı ekrandaki etiketle aynı (yazım, büyük harf), kısa; saat biçimi okunur ("SS:DD (örn. 07:30)"). */
class ValidationWordingTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    public function test_time_format_is_shown_readably_in_both_languages(): void
    {
        $this->app->setLocale('tr');
        $this->actingAs($this->user)->post('/wake-up', ['room' => '1102', 'date' => '01.01.2030', 'time' => '7'])
            ->assertSessionHasErrors(['time' => __('pms.wakeup.time').' SS:DD (örn. 07:30) biçiminde olmalı.']);
        $this->app->setLocale('en');
        $this->assertSame('The Time field must match the format HH:MM (e.g. 07:30).',
            Validator::make(['time' => '7'], ['time' => 'date_format:H:i'], [], ['time' => 'Time'])->errors()->first('time'));
        // tanımsız biçim olduğu gibi
        $this->assertStringContainsString('d/m/Y', Validator::make(['d' => 'x'], ['d' => 'date_format:d/m/Y'])->errors()->first('d'));
    }

    public function test_labels_match_the_screen(): void
    {
        $this->app->setLocale('en');
        // cari hesap formu: ekrandaki "Payment days", "Statement e-mail", "Contracted Curr."
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'company', 'company_name' => 'Etiket Ltd',
            'display_name' => 'Etiket Ltd', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->user)->post('/accounts-receivable', ['profile_id' => $profile, 'name' => 'Etiket Ltd', 'status' => 'active',
            'payment_terms_days' => 'x', 'currency_code' => 'XXX', 'statement_email' => 'not-an-address'])
            ->assertSessionHasErrors([
                'payment_terms_days' => 'The '.__('pms.ar.terms').' field must be an integer.',
                'currency_code' => 'The selected '.__('pms.fa.currency').' is invalid.',
                'statement_email' => 'The '.__('pms.ar.statement_email').' field must be a valid email address.',
            ]);
        // genel etiket (denetleyici vermediyse): baş harf büyük, ekran adı; yıldızlı alan da adıyla ("Room", "rooms.0" değil)
        $this->assertSame('The Room field must be an integer.', Validator::make(['rooms' => ['x']], ['rooms.*' => 'integer'])->errors()->first('rooms.0'));
        $this->assertSame('The Nationality field must be a string.', Validator::make(['nationality_code' => 5], ['nationality_code' => 'string'])->errors()->first('nationality_code'));
        $this->app->setLocale('tr');
        $this->assertSame('Oda tam sayı olmalı.', Validator::make(['rooms' => ['x']], ['rooms.*' => 'integer'])->errors()->first('rooms.0'));
        // düşük k: OOO ekranındaki "Sebep" ile aynı; "Neden" diyen ekranlar (turnaway, iptal, fiyat değişikliği) kendi etiketini verir
        $this->assertSame(__('pms.ooo.reason'), __('validation.attributes.reason_code_id'));
        $this->assertSame('Seçilen Sebep geçersiz.', Validator::make(['reason_code_id' => 'x'], ['reason_code_id' => 'in:1'])->errors()->first('reason_code_id'));
        $this->assertSame('Folio text', __('pms.rates.folio_text', [], 'en'));
    }

    public function test_night_audit_settings_use_short_labels(): void
    {
        $this->app->setLocale('en');
        $this->actingAs($this->user)->post('/settings/general/night_audit', ['stale_minutes' => 'x', 'health_due_hour' => 'x', 'interface_signal' => 'nope'])
            ->assertSessionHasErrors([
                'stale_minutes' => 'The Stuck after (minutes) field must be an integer.',
                'interface_signal' => 'The selected Interface signal is invalid.',
            ]);
        $errors = session('errors')->getBag('default');
        $this->assertStringStartsWith('The Health due hour field', $errors->first('health_due_hour'));
    }
}
