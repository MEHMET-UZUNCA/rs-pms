<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Rules\NonZeroAmount;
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
        $this->assertSame('Time must match the format HH:MM (e.g. 07:30).',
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
                'payment_terms_days' => __('pms.ar.terms').' must be an integer.',
                'currency_code' => __('pms.fa.currency').' is not a valid choice.',
                'statement_email' => __('pms.ar.statement_email').' must be a valid email address.',
            ]);
        // genel etiket (denetleyici vermediyse): baş harf büyük, ekran adı; yıldızlı alan da adıyla ("Room", "rooms.0" değil)
        $this->assertSame('Room must be an integer.', Validator::make(['rooms' => ['x']], ['rooms.*' => 'integer'])->errors()->first('rooms.0'));
        $this->assertSame('Nationality must be a string.', Validator::make(['nationality_code' => 5], ['nationality_code' => 'string'])->errors()->first('nationality_code'));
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
                'stale_minutes' => 'Stuck after (minutes) must be an integer.',
                'interface_signal' => 'Interface signal is not a valid choice.',
            ]);
        $errors = session('errors')->getBag('default');
        $this->assertStringStartsWith('Health due hour ', $errors->first('health_due_hour'));
    }

    public function test_english_messages_start_with_the_field_label(): void
    {
        // Düşük l: "The Adjustment reason field …" değil "Adjustment reason is required." — alan adı cümle başında, ekrandaki gibi
        $this->app->setLocale('en');
        $bad = [];
        $all = trans('validation');
        array_walk_recursive($all, function ($v, $k) use (&$bad) {
            if (is_string($v) && str_contains(strtolower($v), ':attribute') && ! str_starts_with($v, ':Attribute')) {
                $bad[] = $k.': '.$v;
            }
        });
        $this->assertSame([], $bad);
        $this->assertSame('Adjustment reason is required.', Validator::make(['r' => ''], ['r' => 'required'], [], ['r' => 'Adjustment reason'])->errors()->first('r'));
        $this->assertSame('Amount cannot be zero.', Validator::make(['a' => '0'], ['a' => [new NonZeroAmount]], [], ['a' => 'Amount'])->errors()->first('a'));
    }

    /** Wording: tarih karşılaştırma iletisinde alan adı "… tarihi" ise "tarihi" iki kez yazılmaz (yönlendirme, fiyat tarihleri; HATA-138 çiftleri). */
    public function test_date_comparison_message_does_not_repeat_the_word_date(): void
    {
        $pair = fn (string $rule) => Validator::make(['date_from' => '2026-01-02', 'date_to' => '2026-01-01'], ['date_to' => $rule.':date_from'])->errors()->first('date_to');
        app()->setLocale('tr');
        $this->assertSame('Bitiş tarihi Başlangıç tarihi ya da sonrası olmalı.', $pair('after_or_equal'));
        $this->assertSame('Bitiş tarihi Başlangıç tarihinden sonra olmalı.', $pair('after'));
        $this->assertSame('Bitiş Başlangıç tarihi ya da sonrası olmalı.', Validator::make(['valid_from' => '2026-01-02', 'valid_to' => '2026-01-01'],
            ['valid_to' => 'after_or_equal:valid_from'], [], ['valid_from' => __('pms.ooo.from'), 'valid_to' => __('pms.ooo.to')])->errors()->first('valid_to'));
        $this->assertSame('Konaklama bitişi Konaklama başlangıcı tarihi ya da sonrası olmalı.', Validator::make(['stay_from' => '2026-01-02', 'stay_to' => '2026-01-01'],
            ['stay_to' => 'after_or_equal:stay_from'])->errors()->first('stay_to'));
        app()->setLocale('en');
        $this->assertSame('End date must be on or after Start date.', $pair('after_or_equal'));
        $this->assertSame('End date must be after Start date.', $pair('after'));
    }
}
