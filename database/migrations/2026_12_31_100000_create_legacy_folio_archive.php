<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio geçmiş folyo arşivi (salt okunur, docs/06 §6.11): PRO_ISV_POSTINGS (45 kolon) → pms_legacy_postings, PRO_ISV_RESERVATIONREVENUE
 * (86 kolon) → pms_legacy_revenue. Her view kolonu tipli kolon (adı Fidelio kolonunun küçük harflisi, *_ID değerleri Fidelio kimliği);
 * tipe uymayan ya da sonradan eklenen kolon extra'da. RS PMS folyosuna, defterine, gün sonuna, istatistiğe, Logo'ya girmez; yabancı anahtar
 * yok (RS PMS tablolarına bağlanmaz). Satır milyonları bulabilir: dizinler yalnız okuma yollarına (rezervasyon, hesap, iş günü).
 * Fidelio'dan kalkan satır silinmez: removed_at ile ayrılır (misafir verisi silinmez). Ölçüm (1 milyon satır tahmini) docs/06 §6.11'de.
 */
return new class extends Migration
{
    /** Kolon tipleri: id, int, qty (14,3), money (18,4), rate (18,8), date, dt, sN (metin, N karakter) — App\Domain\Migration\LegacyFolio ile aynı */
    private const POSTINGS = [
        'posting_id' => 'id',
        'cashier_id' => 'id',
        'cashier_number' => 'int',
        'cashier_initials' => 's20',
        'posting_date' => 'date',
        'posting_pcdate' => 'dt',
        'posting_quantity' => 'qty',
        'posting_unitprice' => 'money',
        'posting_sumupamount' => 'money',
        'posting_foreignprice' => 'money',
        'posting_foreignsumupamount' => 'money',
        'posting_currency' => 's10',
        'posting_exchrate' => 'rate',
        'posting_currency_id' => 'id',
        'cdt' => 'int',
        'payment_type' => 's20',
        'posting_ledgerstatus' => 's20',
        'posting_window_id' => 'id',
        'posting_dc_description' => 's200',
        'posting_dc_number' => 's20',
        'posting_dc_id' => 'id',
        'posting_fa_id' => 'id',
        'posting_fa_longdesc' => 's200',
        'posting_fa_actvalidfrom' => 'dt',
        'posting_fa_actvaliduntil' => 'dt',
        'posting_fa_expvalidfrom' => 'dt',
        'posting_fa_expvaliduntil' => 'dt',
        'roomnumber' => 's20',
        'posting_res_id' => 'id',
        'posting_res_actarrtime' => 'dt',
        'posting_res_actdeptime' => 'dt',
        'posting_res_exparrtime' => 'dt',
        'posting_res_expdeptime' => 'dt',
        'posting_res_roomnumber' => 's20',
        'posting_profile_id' => 'id',
        'posting_org_profile_id' => 'id',
        'posting_org_res_id' => 'id',
        'posting_org_fa_id' => 'id',
        'posting_comment' => 's1000',
        'agency_name' => 's200',
        'agency_id' => 'id',
        'company_name' => 's200',
        'company_id' => 'id',
        'posting_resstatus' => 's20',
        'basecurrency' => 's10',
    ];

    private const REVENUE = [
        'reservation_id' => 'id',
        'fa_id' => 'id',
        'ddate' => 'date',
        'cday' => 'int',
        'cmonth' => 'int',
        'cyear' => 'int',
        'profile_id' => 'id',
        'detail_id' => 'id',
        'roomtype_id' => 'id',
        'roomtype' => 's20',
        'rateroomtype' => 's20',
        'roomtype_segment' => 's20',
        'rateroomtype_segment' => 's20',
        'currency' => 's10',
        'exchangerate' => 'rate',
        'guestname' => 's200',
        'arrdate' => 'date',
        'arrtime' => 's20',
        'depdate' => 'date',
        'deptime' => 's20',
        'arrivaltime' => 's20',
        'departuretime' => 's20',
        'arrivaldatetime' => 'dt',
        'departuredatetime' => 'dt',
        'reservation_status' => 'int',
        'reservationstatustext' => 's50',
        'calcstatus' => 'int',
        'calculatedstatustext' => 's50',
        'noofrooms' => 'int',
        'noofadults' => 'int',
        'children' => 'int',
        'freechild' => 'int',
        'ca1' => 'int',
        'ca2' => 'int',
        'ca3' => 'int',
        'otherca' => 'int',
        'ch' => 'int',
        'marketcode' => 's20',
        'mainmarketcode' => 's20',
        'sourcecode' => 's20',
        'channelcode' => 's20',
        'ratecode' => 's20',
        'roomnumber' => 's20',
        'agentname' => 's200',
        'companyname' => 's200',
        'sourcename' => 's200',
        'groupname' => 's200',
        'block_id' => 'id',
        'block_name' => 's100',
        'nation' => 's10',
        'nation_longdesc' => 's100',
        'vipcode' => 's20',
        'boardtype' => 's20',
        'boardtypetext' => 's100',
        'posdiscount' => 'money',
        'postamount' => 'money',
        'netpostamount' => 'money',
        'ratecodeamount' => 'money',
        'netratecodeamount' => 'money',
        'grossroom' => 'money',
        'grossfb' => 'money',
        'grossminibar' => 'money',
        'grosstelephone' => 'money',
        'grossmisc' => 'money',
        'grossbreakfast' => 'money',
        'grosslunch' => 'money',
        'grossdinner' => 'money',
        'grossallincfood' => 'money',
        'grossallincbvrg' => 'money',
        'netroom' => 'money',
        'netfb' => 'money',
        'netminibar' => 'money',
        'nettelephone' => 'money',
        'netmisc' => 'money',
        'netbreakfast' => 'money',
        'netlunch' => 'money',
        'netdinner' => 'money',
        'netallincfood' => 'money',
        'netallincbvrg' => 'money',
        'created_date' => 'dt',
        'booking_date' => 'dt',
        'created_user_id' => 'id',
        'created_user' => 's100',
        'country' => 's10',
        'country_longdesc' => 's100',
        'profile_type' => 's20',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('pms_legacy_postings')) {
            Schema::create('pms_legacy_postings', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('property_id');
                self::columns($t, self::POSTINGS);
                $t->text('extra')->nullable();
                $t->unsignedBigInteger('read_run')->nullable();   // son okunduğu pencere (imleç sayacı)
                $t->timestamp('removed_at')->nullable();   // okunan aralıkta Fidelio'da artık yok: satır silinmez, ayrılır
                $t->timestamps();
                $t->unique(['property_id', 'posting_id']);
                $t->index(['property_id', 'posting_res_id', 'posting_window_id'], 'pms_legacy_postings_res_index');
                $t->index(['property_id', 'posting_fa_id'], 'pms_legacy_postings_fa_index');
                $t->index(['property_id', 'posting_date'], 'pms_legacy_postings_date_index');
            });
        }
        if (! Schema::hasTable('pms_legacy_revenue')) {
            Schema::create('pms_legacy_revenue', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('property_id');
                $t->string('row_key', 80);   // RESERVATION_ID (ya da F + FA_ID, ya da -) | DETAIL_ID | DDATE | içerik özeti [#sıra]
                self::columns($t, self::REVENUE);
                $t->text('extra')->nullable();
                $t->unsignedBigInteger('read_run')->nullable();   // son okunduğu pencere (imleç sayacı)
                $t->timestamp('removed_at')->nullable();   // okunan aralıkta Fidelio'da artık yok: satır silinmez, ayrılır
                $t->timestamps();
                $t->unique(['property_id', 'row_key']);
                $t->index(['property_id', 'reservation_id', 'ddate'], 'pms_legacy_revenue_res_index');
                $t->index(['property_id', 'fa_id'], 'pms_legacy_revenue_fa_index');
                $t->index(['property_id', 'ddate'], 'pms_legacy_revenue_date_index');
            });
        }
    }

    /** @param array<string, string> $spec */
    private static function columns(Blueprint $t, array $spec): void
    {
        foreach ($spec as $name => $type) {
            match (true) {
                $type === 'id' => $t->bigInteger($name)->nullable(),
                $type === 'int' => $t->integer($name)->nullable(),
                $type === 'qty' => $t->decimal($name, 14, 3)->nullable(),
                $type === 'money' => $t->decimal($name, 18, 4)->nullable(),
                $type === 'rate' => $t->decimal($name, 18, 8)->nullable(),
                $type === 'date' => $t->date($name)->nullable(),
                $type === 'dt' => $t->dateTime($name)->nullable(),
                default => $t->string($name, (int) substr($type, 1))->nullable(),
            };
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_legacy_revenue');
        Schema::dropIfExists('pms_legacy_postings');
    }
};
