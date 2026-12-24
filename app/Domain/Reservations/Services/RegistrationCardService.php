<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Models\Reservation;
use App\Support\GlobalSettings;
use App\Support\PlainData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * EKSIK-68: kayıt kartı (Suite8 Registration Card). Kartın üst kısmı sabit (misafir, belge, konaklama bilgileri); alt metin
 * pms_document_templates (type = registration_card) şablonundan gelir: düz metin, {alan} yer tutucuları, satır sonları korunur.
 * Şablon seçimi: misafir dilinin varsayılanı → misafir dilinin ilki → otel dilinin (tr) varsayılanı → yerleşik metin (pms.regc.default_body).
 */
class RegistrationCardService
{
    public const TYPE = 'registration_card';

    /** Şablonda kullanılabilen alanlar (ayar ekranında listelenir). */
    public const FIELDS = ['guest_name', 'first_name', 'last_name', 'confirmation_number', 'arrival_date', 'departure_date', 'nights', 'room', 'room_type',
        'adults', 'children', 'rate_code', 'company', 'agent', 'hotel', 'business_date',
        'hotel_zip', 'hotel_mobile', 'hotel_fax', 'bank_name', 'bank_account', 'bank_clearing', 'bank_iban', 'bank_bic'];   // Genel ayarlar → Otel bilgileri

    /** @return array<string, mixed> yazdırma görünümünün bir kartlık verisi */
    public function card(Reservation $r, ?string $lang = null): array
    {
        $r->loadMissing(['profile', 'roomType', 'room', 'rateCode']);
        $profile = $r->profile;
        $lang = $lang ?: ($profile?->language_code ?: 'tr');
        $vars = $this->vars($r);
        $mask = (bool) GlobalSettings::value((int) $r->property_id, 'registration_card', 'mask_document_no');

        return [
            'r' => $r, 'p' => $profile, 'lang' => $lang, 'vars' => $vars,
            'address' => $profile ? DB::table('pms_profile_addresses')->where('profile_id', $profile->id)->orderByDesc('is_primary')->orderBy('id')->first() : null,
            'document' => $profile ? $this->documentOf((int) $profile->id, $mask) : null,
            'phone' => $profile ? DB::table('pms_profile_communications')->where('profile_id', $profile->id)->whereIn('type', ['mobile', 'phone'])->orderByDesc('is_primary')->orderBy('id')->value('value') : null,
            'email' => $profile ? DB::table('pms_profile_communications')->where('profile_id', $profile->id)->where('type', 'email')->orderByDesc('is_primary')->orderBy('id')->value('value') : null,
            'nationality' => $profile?->nationality_code ? (($c = DB::table('pms_countries')->where('code', $profile->nationality_code)->first()) ? ($lang === 'tr' ? ($c->nationality_tr ?: $c->name_tr) : $c->name_en) : $profile->nationality_code) : null,
            'companions' => DB::table('pms_reservation_guests as g')->join('pms_profiles as pr', 'pr.id', '=', 'g.profile_id')->where('g.reservation_id', $r->id)
                ->where('g.profile_id', '!=', (int) $r->profile_id)->orderBy('g.id')->get(['pr.id', 'pr.display_name', 'pr.birth_date', 'pr.nationality_code', 'g.role'])
                ->each(fn ($g) => $g->document = $this->documentOf((int) $g->id, $mask)),
            'body' => $this->render($this->template((int) $r->property_id, $lang), $vars),
        ];
    }

    /** Şablon metni (yoksa yerleşik metin). Bilgi faturası (information_folio) da aynı şablon düzenini kullanır. */
    public function template(int $propertyId, string $lang, string $type = self::TYPE): string
    {
        $q = fn (string $l) => DB::table('pms_document_templates')->where('property_id', $propertyId)->where('type', $type)->where('language_code', $l)
            ->orderByDesc('is_default')->orderBy('id')->value('body');

        return $q($lang) ?? $q('tr') ?? (string) __($type === self::TYPE ? 'pms.regc.default_body' : 'pms.proforma.default_body', [], $lang);
    }

    /** Yer tutucuları doldurur; metin ve değerler kaçışlanır, satır sonları <br> olur (şablonda HTML çalışmaz). Bilinmeyen {alan} boş basılır. */
    public function render(string $body, array $vars): HtmlString
    {
        $html = e($body);
        foreach ($vars as $key => $value) {
            $html = str_replace('{'.$key.'}', e((string) $value), $html);
        }
        $html = (string) preg_replace('/\{[A-Za-z0-9_]+\}/', '', $html);

        return new HtmlString(nl2br($html, false));
    }

    /** @return array<string, string> */
    public function vars(Reservation $r): array
    {
        $profile = $r->profile;
        $name = fn (?int $id) => $id ? (string) Profile::whereKey($id)->value('display_name') : '';
        $property = DB::table('pms_properties')->where('id', $r->property_id)->first(['name', 'current_business_date']);
        $hotel = GlobalSettings::get((int) $r->property_id, 'generic');

        return [
            'guest_name' => (string) $profile?->display_name, 'first_name' => (string) $profile?->first_name, 'last_name' => (string) $profile?->last_name,
            'confirmation_number' => (string) $r->confirmation_number,
            'arrival_date' => $r->arrival_date?->format('d.m.Y') ?? '', 'departure_date' => $r->departure_date?->format('d.m.Y') ?? '',
            'nights' => (string) ($r->arrival_date && $r->departure_date ? $r->arrival_date->diffInDays($r->departure_date) : ''),
            'room' => (string) $r->room?->number, 'room_type' => (string) $r->roomType?->code,
            'adults' => (string) $r->adults, 'children' => (string) ((int) $r->children + (int) $r->infants), 'rate_code' => (string) $r->rateCode?->code,
            'company' => $name($r->company_profile_id), 'agent' => $name($r->agent_profile_id),
            'hotel' => (string) $property?->name, 'business_date' => $property?->current_business_date ? date('d.m.Y', strtotime($property->current_business_date)) : '',
            'hotel_zip' => (string) $hotel['zip'], 'hotel_mobile' => (string) $hotel['mobile'], 'hotel_fax' => (string) $hotel['fax'],
        ] + array_map('strval', array_intersect_key($hotel, array_flip(['bank_name', 'bank_account', 'bank_clearing', 'bank_iban', 'bank_bic'])));
    }

    /**
     * İlk kimlik belgesi. SORU-30, Varsayılan (Suite8): basılı kartta numara tam (polis formu); Genel ayarlar → Kayıt kartı
     * `mask_document_no` açıksa yalnız son 4 hane.
     */
    private function documentOf(int $profileId, bool $mask): ?object
    {
        $d = DB::table('pms_profile_identities')->where('profile_id', $profileId)->orderBy('id')->first(['document_type', 'document_number', 'issuing_country', 'expiry_date']);
        if (! $d) {
            return null;
        }
        $number = PlainData::read($d->document_number);
        $d->number = $mask && $number !== '' ? str_repeat('•', max(0, mb_strlen($number) - 4)).mb_substr($number, -4) : $number;
        $d->unreadable = PlainData::unreadable($d->document_number);   // kartta "okunamadı" yazar, boş basılmaz
        unset($d->document_number);

        return $d;
    }
}
