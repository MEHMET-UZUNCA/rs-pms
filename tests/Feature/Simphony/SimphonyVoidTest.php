<?php

namespace Tests\Feature\Simphony;

use App\Domain\Pos\Simphony\Frame;
use App\Domain\Pos\Simphony\Ifc8LogImporter;
use App\Domain\Pos\Simphony\MessageHandler;
use App\Domain\Reservations\Models\Reservation;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Simphony iptalleri (void): kalem iptali, odaya yazılmış çekin iptali, error correct, bölünmüş ödemenin iptali, oda dışı ödemenin iptali.
 * Simphony iptali ayrı bir IFC_CHG_PST / PostRequest olarak eksi tutarla gönderir; folyoya eksi kayıt düşer, çift kayıt olmaz.
 * Hem doğrudan bağlantı (MessageHandler) hem IFC8 log yolu.
 */
class SimphonyVoidTest extends DomainTestCase
{
    private const SRC = '000000006MF_ENH          ';

    private int $interface;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->interface = (int) DB::table('pms_pos_interfaces')->where('system', 'simphony')->value('id');
    }

    private function send(array $fields): Frame
    {
        $seq = str_pad((string) (++$this->seq % 100), 2, '0', STR_PAD_LEFT);
        $raw = (new Frame(self::SRC, $seq, false, 'IFC_CHG_PST', $fields))->encode();

        return Frame::decode(app(MessageHandler::class)->handleRaw($this->interface, $raw));
    }

    private static function body(array $sales, array $discounts, string $check, int $rvc, float $amount, int $covers = 2, string $previous = '0.00'): array
    {
        $pad = fn (array $v, int $n) => array_map(fn ($i) => number_format((float) ($v[$i] ?? 0), 2, '.', ''), range(1, $n));

        return [number_format($amount, 2, '.', ''), '16', ...$pad($sales, 16), '16', ...$pad($discounts, 16), '14', ...$pad([], 14),
            '63', ...$pad([1 => array_sum($sales) + array_sum($discounts)], 63), $check, '1010', '1', (string) $rvc, (string) $covers, '20261201', '11:36:46', $previous];
    }

    private function room(array $sales, array $discounts, string $check, float $amount, int $covers = 2, int $rvc = 15): Frame
    {
        return $this->send(['1102', str_pad('1102/YILMAZ', 40), 'S1', '601', ...self::body($sales, $discounts, $check, $rvc, $amount, $covers)]);
    }

    private function guest(): Reservation
    {
        return Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->firstOrFail();
    }

    private function balance(): float
    {
        return round((float) $this->guest()->folios()->sum('balance'), 2);
    }

    /** @return list<array{0:string,1:float}> */
    private function lines(string $check): array
    {
        return DB::table('pms_postings as p')->join('pms_transaction_codes as tc', 'tc.id', '=', 'p.transaction_code_id')
            ->where('p.pos_check_number', $check)->orderBy('p.id')->get(['tc.code', 'p.amount'])->map(fn ($l) => [$l->code, (float) $l->amount])->all();
    }

    public function test_item_void_on_posted_check_posts_negative_item(): void
    {
        $before = $this->balance();
        $this->room([1 => 670], [1 => -70], '8101', 600);
        // Kapanmış çek yeniden açılır, 200 TL'lik kalem iptal edilir: Simphony farkı eksi olarak aynı odaya gönderir
        $void = $this->room([1 => -200], [], '8101', -200);
        $this->assertSame(['N', 'P'], array_slice($void->fields, 0, 2));
        $this->assertSame('-200.00', $void->fields[3]);
        $this->assertSame([['820', 670.0], ['821', -70.0], ['820', -200.0]], $this->lines('8101'));
        $this->assertSame(round($before + 400, 2), $this->balance());
    }

    public function test_void_of_check_posted_to_room_reverses_every_line(): void
    {
        $before = $this->balance();
        $this->room([1 => 670], [1 => -70], '8102', 600);
        $void = $this->room([1 => -670], [1 => 70], '8102', -600, covers: -2);
        $this->assertSame(['N', 'P'], array_slice($void->fields, 0, 2));
        $this->assertSame([['820', 670.0], ['821', -70.0], ['820', -670.0], ['821', 70.0]], $this->lines('8102'));
        $this->assertSame($before, $this->balance());
        $this->assertSame([2, -2], DB::table('pms_pos_postings')->where('check_number', '8102')->orderBy('id')->pluck('covers')->map(fn ($c) => (int) $c)->all());
        $this->assertSame([600.0, -600.0], DB::table('pms_pos_postings')->where('check_number', '8102')->orderBy('id')->pluck('total_amount')->map(fn ($c) => (float) $c)->all());
    }

    public function test_error_correct_then_repost_same_amount_is_not_taken_as_duplicate(): void
    {
        $before = $this->balance();
        $this->room([2 => 180], [], '8103', 180, rvc: 4);
        $this->room([2 => -180], [], '8103', -180, rvc: 4);    // error correct
        $again = $this->room([2 => 180], [], '8103', 180, rvc: 4);   // aynı tutar yeniden odaya
        $this->assertSame(['N', 'P'], array_slice($again->fields, 0, 2));
        $this->assertSame([180.0, -180.0, 180.0], array_column($this->lines('8103'), 1));
        $this->assertSame(3, DB::table('pms_pos_postings')->where('check_number', '8103')->count());
        $this->assertSame(round($before + 180, 2), $this->balance());

        // Aynı son istek bir kez daha gelirse (bağlantı koptu, yeni sıra no) çift kayıt olmaz
        $this->room([2 => 180], [], '8103', 180, rvc: 4);
        $this->assertSame(3, DB::table('pms_pos_postings')->where('check_number', '8103')->count());
        $this->assertSame(round($before + 180, 2), $this->balance());
    }

    public function test_void_of_split_payment_is_prorated_negative(): void
    {
        $before = $this->balance();
        $this->room([1 => 600, 2 => 400], [], '8104', 400, rvc: 3);
        $this->room([1 => -600, 2 => -400], [], '8104', -400, rvc: 3);
        $this->assertSame([240.0, 160.0, -240.0, -160.0], array_column($this->lines('8104'), 1));
        $this->assertSame($before, $this->balance());
    }

    public function test_void_through_non_room_tender_reverses_sale_and_payment(): void
    {
        $this->send([' ', ' ', '231', ...self::body([1 => 200], [1 => -30], '8105', 15, 170)]);
        $void = $this->send([' ', ' ', '231', ...self::body([1 => -200], [1 => 30], '8105', 15, -170, -2)]);
        $this->assertSame(['N', 'P'], array_slice($void->fields, 0, 2));
        $this->assertSame([['820', 200.0], ['821', -30.0], ['910', -170.0], ['820', -200.0], ['821', 30.0], ['910', 170.0]], $this->lines('8105'));
        $this->assertSame(0.0, (float) DB::table('pms_folios')->where('folio_number', '9902')->value('balance'));
    }

    public function test_ifc8_log_voids_post_negative_lines_once(): void
    {
        $dir = storage_path('framework/testing/ifc8-void-'.getmypid());
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir);
        DB::table('pms_pos_interfaces')->where('id', $this->interface)->update(['source' => 'ifc8_log', 'log_path' => $dir, 'is_active' => true, 'log_post_to_folio' => true]);
        $before = $this->balance();
        $n = 0;
        $req = function (string $check, string $tender, int $total, array $attrs, int $covers = 2, string $room = '1102') use (&$n) {
            $n++;
            $post = str_pad((string) $n, 2, '0', STR_PAD_LEFT).' ';
            $stamp = sprintf('12.01/12:%02d:00', $n);
            $roomAttrs = $room !== '' ? "RoomNum=\"{$room}\" GuestName=\"YILMAZ\" PostInformation=\"{$room}\" PostListItemNum=\"1\" RequestType=\"15\"" : 'RequestType="1"';
            $extra = implode(' ', array_map(fn ($k, $v) => "{$k}=\"{$v}\"", array_keys($attrs), $attrs));
            $answerRoom = $room !== '' ? "RoomNum=\"{$room}\" GuestNum=\"400001\" GuestName=\"YILMAZ\"" : 'RoomNum="9902" GuestNum="586119" GuestName="POS"';

            return "\\par [{$stamp}]#0/1 <= <PostRequest xmlns=\"x-schema:PostRequestSchema_I\" {$roomAttrs} CreditlimitOverride=\"N\" TotalAmount=\"{$total}\" PaymentMethod=\"{$tender}\" Covers=\"{$covers}\" SalesOutlet=\"15\" ServingTime=\"1\" CheckNum=\"{$check}\" PostNum=\"{$post}\" {$extra} PostRoute=\"{$tender}\" PostType=\"C\" UserID=\"1010\" WSNum=\"000000006\" Date=\"261201\" Time=\"113646\"/>\\cf1 \r\n"
                ."\\par [{$stamp}]#1/0 => <PostAnswer xmlns=\"x-schema:PostAnswerSchema_O\" {$answerRoom} AnswerStat=\"OK\" ClearText=\"Command or request successful\" PostNum=\"{$post}\" PathId=\"1\" UserID=\"1010\" WSNum=\"000000006\"/>\\cf2 \r\n";
        };
        $body = $req('8201', '601', 60000, ['Subtotal1' => 67000, 'Discount1' => -7000])
            .$req('8201', '601', -20000, ['Subtotal1' => -20000], 0)                       // kalem iptali
            .$req('8202', '601', 18000, ['Subtotal2' => 18000])
            .$req('8202', '601', -18000, ['Subtotal2' => -18000], -2)                      // çek iptali / error correct
            .$req('8202', '601', 18000, ['Subtotal2' => 18000])                            // yeniden aynı tutar
            .$req('8203', '601', 40000, ['Subtotal1' => 60000, 'Subtotal2' => 40000])      // bölünmüş ödeme
            .$req('8203', '601', -40000, ['Subtotal1' => -60000, 'Subtotal2' => -40000], -2)
            .$req('8204', '231', 17000, ['Subtotal1' => 20000, 'Discount1' => -3000], 2, '')
            .$req('8204', '231', -17000, ['Subtotal1' => -20000, 'Discount1' => 3000], -2, '')
            ."\\par [12.01/12:59:59]#0/0 -> \\'01000000006MF_ENH          \\'02\\'1c01 FO_FI_VERSION\\'03ABCD\\'04\\cf4 \r\n";
        $head = "{\\rtf1\\ansi\\ansicpg1252\\deff0\\deflang1033{\\fonttbl{\\f0\\fnil Arial Unicode MS;}}\r\n\\viewkind4\\uc1\\pard\\cf1\\f0\\fs16 \r\n";
        file_put_contents($dir.'/M87POS_SPH_IFC1_12.01.RTF', $head.$body."\\cf0\\f1\\fs17 \r\n\\par }\r\n\0");
        $importer = fn () => app(Ifc8LogImporter::class)->run(DB::table('pms_pos_interfaces')->where('id', $this->interface)->first());

        $stats = $importer();
        $this->assertSame([9, 9], [$stats['accepted'], $stats['posted']]);
        $this->assertSame([670.0, -70.0, -200.0], array_column($this->lines('8201'), 1));
        $this->assertSame([180.0, -180.0, 180.0], array_column($this->lines('8202'), 1));
        $this->assertSame([240.0, 160.0, -240.0, -160.0], array_column($this->lines('8203'), 1));
        $this->assertSame([['820', 200.0], ['821', -30.0], ['910', -170.0], ['820', -200.0], ['821', 30.0], ['910', 170.0]], $this->lines('8204'));
        $this->assertSame(round($before + 400 + 180, 2), $this->balance());
        $this->assertSame(0.0, (float) DB::table('pms_folios')->where('folio_number', '9902')->value('balance'));

        // Dosya baştan okunursa (IFC8 yeniden başladı) çift kayıt yok
        DB::table('pms_settings')->where('key', Ifc8LogImporter::STATE)->delete();
        $again = $importer();
        $this->assertSame([0, 0], [$again['accepted'], $again['posted']]);
        $this->assertSame(9, DB::table('pms_pos_postings')->count());
        File::deleteDirectory($dir);
    }

    /**
     * Otel kararı (SORU-1, 15.12.2026): çıkış yapmış misafirin çekine gelen iptal reddedilir ("Guest not found"). Kapanmış folyo değişmez;
     * kasiyer iptali Simphony'de başka bir ödeme tipiyle kapatır, muhasebe elle düzeltir. docs/04-simphony.md.
     */
    public function test_void_after_checkout_is_rejected_and_closed_folio_is_untouched(): void
    {
        $this->room([1 => 670], [1 => -70], '8199', 600);
        $res = $this->guest();
        DB::table('pms_folios')->where('reservation_id', $res->id)->update(['status' => 'closed']);
        DB::table('pms_reservations')->where('id', $res->id)->update(['status' => 'checked_out']);
        $closed = round((float) DB::table('pms_folios')->where('reservation_id', $res->id)->sum('balance'), 2);

        $void = $this->room([1 => -670], [1 => 70], '8199', -600, covers: -2);
        $this->assertSame(['N', 'D'], array_slice($void->fields, 0, 2));
        $this->assertSame('Guest not found', trim($void->fields[2]));
        $this->assertSame([['820', 670.0], ['821', -70.0]], $this->lines('8199'));
        $this->assertSame($closed, round((float) DB::table('pms_folios')->where('reservation_id', $res->id)->sum('balance'), 2));
        $this->assertSame(['accepted', 'rejected'], DB::table('pms_pos_postings')->where('check_number', '8199')->orderBy('id')->pluck('status')->all());
        $this->assertSame('room_not_found', DB::table('pms_pos_postings')->where('check_number', '8199')->orderByDesc('id')->value('reject_reason'));
    }

    /**
     * HATA-10: aynı istek aynı anda iki dinleyiciye gelir; ikisi de "işlendi mi" kontrolünü geçer, ikincisi idempotency anahtarında takılır.
     * Hata yerine ilk kaydın cevabı ("P") döner; tek kayıt, folyoya bir kez.
     */
    public function test_concurrent_duplicate_request_gets_first_reply_not_error(): void
    {
        $before = $this->balance();
        $first = $this->room([1 => 670], [1 => -70], '8201', 600);
        $this->assertSame(['N', 'P'], array_slice($first->fields, 0, 2));

        $racer = new class(app(\App\Domain\Cashiering\Services\PostingService::class), app(\App\Domain\Core\Services\ExchangeRateService::class)) extends MessageHandler
        {
            public int $blind = 1;   // ilk kontrol, kayıt henüz yokmuş gibi (öteki süreç aynı anda yazıyor)

            protected function previous(int $propertyId, \App\Domain\Pos\Simphony\ChargeRequest $req): ?object
            {
                return $this->blind-- > 0 ? null : parent::previous($propertyId, $req);
            }
        };
        $raw = (new Frame(self::SRC, '77', false, 'IFC_CHG_PST', ['1102', str_pad('1102/YILMAZ', 40), 'S1', '601', ...self::body([1 => 670], [1 => -70], '8201', 15, 600)]))->encode();
        $reply = Frame::decode($racer->handleRaw($this->interface, $raw));

        $this->assertSame(['N', 'P'], array_slice($reply->fields, 0, 2));
        $this->assertSame('600.00', $reply->fields[3]);
        $this->assertSame(1, DB::table('pms_pos_postings')->where('check_number', '8201')->count());
        $this->assertSame([['820', 670.0], ['821', -70.0]], $this->lines('8201'));
        $this->assertSame(round($before + 600, 2), $this->balance());
    }
}
