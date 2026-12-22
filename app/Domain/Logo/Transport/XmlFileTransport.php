<?php

namespace App\Domain\Logo\Transport;

use App\Domain\Migration\FidelioCurrency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use XMLWriter;

/**
 * Logo Tiger 3 mahsup fişi XML'i (muhasebe Logo'da "Dışarıdan veri aktarımı → XML" ile içe aktarır).
 *
 * Varsayımlar — otelin Logo'sunda doğrulanacak (docs/05 §5.6):
 *  - Kök GL_VOUCHERS, fiş GL_VOUCHER DBOP="INS"; TYPE fiş tipi (4 = mahsup, ayar), NUMBER "~" (numarayı Logo verir), DATE gg.aa.yyyy.
 *  - Satır TRANSACTIONS/TRANSACTION: GL_CODE hesap kodu, OHP_CODE masraf merkezi, SIGN 0 borç / 1 alacak, DEBIT / CREDIT tutar,
 *    LINENO, DESCRIPTION; dövizli satırda CURR_TRANS (döviz), TC_XRATE (kur), TC_AMOUNT (döviz tutarı).
 *  - Başlıkta DIVISION (iş yeri), DEPARTMENT (bölüm), firma / dönem dosya adında (Logo içe aktarımda firma seçilir).
 *  - Ondalık ayırıcı nokta, UTF-8.
 */
class XmlFileTransport implements LogoTransport
{
    public function key(): string
    {
        return 'xml';
    }

    public function export(object $batch, Collection $lines, array $settings): array
    {
        $date = CarbonImmutable::parse($batch->business_date);
        $x = new XMLWriter;
        $x->openMemory();
        $x->setIndent(true);
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('GL_VOUCHERS');
        $x->startElement('GL_VOUCHER');
        $x->writeAttribute('DBOP', 'INS');
        $el = fn (string $name, string|int|float|null $value) => $value === null || $value === '' ? null : $x->writeElement($name, (string) $value);
        $el('TYPE', (int) ($settings['slip_type'] ?? 4));
        $el('NUMBER', '~');
        $el('DATE', $date->format('d.m.Y'));
        $el('DIVISION', $settings['division'] ?? null);
        $el('DEPARTMENT', $settings['department'] ?? null);
        $el('NOTES1', mb_substr('RS PMS '.$batch->type.' '.$date->format('d.m.Y').' #'.$batch->id, 0, 50));
        $el('DOC_NUMBER', 'PMS-'.$batch->id);
        $el('TOTAL_DEBIT', self::money($batch->total_debit));
        $el('TOTAL_CREDIT', self::money($batch->total_credit));
        $x->startElement('TRANSACTIONS');
        foreach ($lines as $l) {
            $x->startElement('TRANSACTION');
            $el('GL_CODE', $l->account_code);
            $el('OHP_CODE', $l->cost_center);
            $el('SIGN', (float) $l->debit > 0 ? 0 : 1);
            $el('DEBIT', self::money($l->debit));
            $el('CREDIT', self::money($l->credit));
            $el('LINENO', (int) $l->line_no);
            $el('DESCRIPTION', mb_substr((string) $l->description, 0, 50));
            if ($l->foreign_amount !== null && $l->currency_code !== ($settings['base_currency'] ?? null)) {
                // Logo ISO kod ister: otelin ayrı kurlu birimi (EUP / USP) kur kuralındaki bankadaki karşılığıyla (EUR / USD) yazılır
                $el('CURR_TRANS', isset($batch->property_id) ? FidelioCurrency::iso((string) $l->currency_code, (int) $batch->property_id) : $l->currency_code);
                $el('TC_XRATE', $l->exchange_rate !== null ? rtrim(rtrim(number_format((float) $l->exchange_rate, 6, '.', ''), '0'), '.') : null);
                $el('TC_AMOUNT', self::money(abs((float) $l->foreign_amount)));
            }
            $x->endElement();
        }
        $x->endElement();
        $x->endElement();
        $x->endElement();
        $x->endDocument();
        $firm = trim((string) ($settings['firm_no'] ?? '')) ?: 'FIRMA';

        return ['file_name' => sprintf('logo_%s_%s_%s_%d.xml', $firm, $date->format('Ymd'), $batch->type, $batch->id), 'content' => $x->outputMemory()];
    }

    private static function money(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }
}
