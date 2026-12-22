<?php

declare(strict_types=1);

namespace MyInvoice\Service\Export;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Service\Vat\CounterpartyDic;
use MyInvoice\Support\PaymentMethods;

/**
 * Vydané doklady pro import do ABRA Flexi (dříve FlexiBee), evidence `faktura-vydana`.
 *
 * Formát: https://podpora.flexibee.eu/cs/collections/2592813-dokumentace-rest-api
 * Schéma evidence: `/c/<firma>/faktura-vydana/schema-import.xsd` na serveru Flexi.
 *
 * Mapování invoice_type → typ dokladu Flexi (typy zakládá sám soubor, viz DOCUMENT_TYPES):
 *   invoice, payment_calendar, penalty → typDokladu.faktura
 *   proforma                           → typDokladu.zalohFaktura
 *   credit_note                        → typDokladu.dobropis
 *   tax_document                       → typDokladu.zdd
 *   cancellation, rent_calendar, advance_calendar → přeskakuje se (interní storno a rozpisy
 *   plateb, které nejsou pohledávkou ani daňovým dokladem)
 *
 * OPAKOVANÝ IMPORT: `update="ignore"` u typů i dokladů, takže doklad, který už Flexi má,
 * zůstane beze změny i s úpravami účetní.
 *
 * ČÁSTKY: součty řádků se posílají vedle jednotkové ceny. Flexi je převezme, kdežto vlastním
 * dopočtem by se mohla o haléř lišit od vystaveného dokladu.
 *
 * ČLENĚNÍ DPH A ŘÁDEK KONTROLNÍHO HLÁŠENÍ se posílá u každé položky. Položce bez členění dá
 * Flexi `01-02` (i u nulové sazby) a řádek kontrolního hlášení nedoplňuje vůbec.
 *
 * ZAOKROUHLENÍ: doklad nese zaokrouhlení jako vlastní položku a ve Flexi ho má vypnuté.
 * Jinak by Flexi u hotovosti a dobírky zaokrouhlilo celkovou částku na celé jednotky.
 *
 * DOBROPIS: Flexi vyžaduje záporné množství. Řádek, který dobropis zmenšuje (kladné
 * zaokrouhlení, vrácený odpočet zálohy), má proto záporné množství i cenu.
 *
 * ZÁLOHY: úhrada zálohy odečtená v hlavičce (`advance_paid_amount`) jde do `odpocty-zaloh`.
 * Flexi doklad odmítne, když odkazovanou zálohu nezná, proto jsou zálohy v souboru první
 * a chybějící záloha se přibalí. Odpočet zdaněné zálohy (§ 37a) je na faktuře zápornými
 * řádky a přenáší se jako ostatní položky.
 *
 * OSS: doklad v režimu OSS export odmítne, stejně jako {@see PohodaXmlExporter}.
 */
final class AbraFlexiXmlExporter
{
    /** @var array<string, array{name:string, kind:string, accounted:bool}> kód typu dokladu ve Flexi */
    private const DOCUMENT_TYPES = [
        'MYUCTO_FAKTURA' => ['name' => 'Faktura z MyÚčto', 'kind' => 'typDokladu.faktura', 'accounted' => true],
        'MYUCTO_ZALOHA' => ['name' => 'Zálohová faktura z MyÚčto', 'kind' => 'typDokladu.zalohFaktura', 'accounted' => false],
        'MYUCTO_DOBROPIS' => ['name' => 'Opravný daňový doklad z MyÚčto', 'kind' => 'typDokladu.dobropis', 'accounted' => true],
        'MYUCTO_DDPP' => ['name' => 'Daňový doklad k platbě z MyÚčto', 'kind' => 'typDokladu.zdd', 'accounted' => true],
    ];

    private const SKIPPED_TYPES = ['cancellation', 'rent_calendar', 'advance_calendar'];

    /** Stavy dokladů, které se exportují (shodně s výběrem v ExportAction). */
    private const EXPORTABLE_STATUSES = ['issued', 'sent', 'reminded', 'paid'];

    /** Inkaso a „jiná“ ve Flexi výchozí formu úhrady nemají, prvek se vynechá. */
    private const PAYMENT_FORMS = [
        'bank_transfer' => 'PREVOD',
        'cash' => 'HOTOVE',
        'card' => 'KARTA',
        'card_online' => 'KARTA',
        'cash_on_delivery' => 'DOBIRKA',
        'offset' => 'ZAPOCET',
    ];

    /** Řádek přiznání k DPH → kód členění DPH ve Flexi. */
    private const VAT_CODE_BY_RETURN_LINE = [
        '1' => '01-02',
        '2' => '01-02',
        '20' => '20',
        '21' => '21',
        '22' => '22',
        '23' => '23',
        '24' => '24',
        '25' => '25',
        '26' => '26',
        '31' => '31',
        '50' => '50',
    ];

    private const VAT_CODE_OUTSIDE_VAT = '000U';

    private const CONTROL_STATEMENT_NONE = '0.0.';
    private const CONTROL_STATEMENT_REVERSE_CHARGE = 'A.1.';
    /** Flexi mezi A.4 a A.5 rozhodne podle částky a DIČ při sestavení hlášení. */
    private const CONTROL_STATEMENT_DOMESTIC = 'A.4-5.AUTO';
    private const CONTROL_STATEMENT_ABOVE_LIMIT = 'A.4.-0';
    private const CONTROL_STATEMENT_BELOW_LIMIT = 'A.5.';

    private const TEXT_LIMIT = 255;
    private const ID_NUMBER_LIMIT = 20;

    private readonly InvoiceExportDataResolver $dataResolver;

    public function __construct(
        private readonly InvoiceRepository $repo,
        private readonly Connection $db,
        private readonly TaxConstantsRepository $taxConstants,
        ?InvoiceExportDataResolver $dataResolver = null,
    ) {
        $this->dataResolver = $dataResolver ?? new InvoiceExportDataResolver($db);
    }

    /**
     * @param int[] $invoiceIds
     * @return array{filename:string, content:string, mime:string}
     */
    public function export(array $invoiceIds, int $supplierId, string $periodLabel): array
    {
        $invoices = [];
        foreach ($invoiceIds as $id) {
            $invoice = $this->repo->find((int) $id);
            if ($invoice !== null && !in_array($invoice['invoice_type'], self::SKIPPED_TYPES, true)) {
                $invoices[(int) $id] = $invoice;
            }
        }
        if ($invoices === []) {
            throw new \InvalidArgumentException('Žádné doklady k exportu (storna a splátkové kalendáře se přeskakují).');
        }

        $classifications = VatLedgerService::classificationMapFor($this->db->pdo(), $supplierId);

        return [
            'filename' => "abra-flexi-$periodLabel.xml",
            'content' => $this->buildXml($this->withDeductedAdvances($invoices, $supplierId), $classifications),
            'mime' => 'application/xml',
        ];
    }

    /**
     * @param array<array<string,mixed>> $invoices doklady z InvoiceRepository::find()
     * @param array<string, array<string,mixed>> $classifications mapa z VatLedgerService::classificationMapFor()
     */
    public function buildXml(array $invoices, array $classifications): string
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $root = $dom->createElement('winstrom');
        $root->setAttribute('version', '1.0');
        // Chybný doklad se přeskočí a Flexi ho vypíše, ostatní se naimportují.
        $root->setAttribute('atomic', 'false');
        $dom->appendChild($root);

        foreach (self::DOCUMENT_TYPES as $code => $type) {
            $this->appendDocumentType($root, $code, $type);
        }

        $isAdvance = static fn (array $invoice): bool => $invoice['invoice_type'] === 'proforma';
        $advances = array_filter($invoices, $isAdvance);
        $others = array_filter($invoices, static fn (array $invoice): bool => !$isAdvance($invoice));
        foreach ([...$advances, ...$others] as $invoice) {
            $this->appendInvoice($root, $invoice, $classifications);
        }

        return (string) $dom->saveXML();
    }

    /**
     * Doplní zálohy odečtené v hlavičce faktur, které do výběru samy nespadly.
     *
     * @param array<int, array<string,mixed>> $invoices
     * @return array<int, array<string,mixed>>
     */
    private function withDeductedAdvances(array $invoices, int $supplierId): array
    {
        foreach ($invoices as $invoice) {
            $advanceId = self::deductsAdvance($invoice) ? (int) $invoice['parent_invoice']['id'] : 0;
            if ($advanceId === 0 || isset($invoices[$advanceId])) {
                continue;
            }
            $advance = $this->repo->find($advanceId);
            if ($advance !== null && (int) $advance['supplier_id'] === $supplierId) {
                $invoices[$advanceId] = $advance;
            }
        }
        return $invoices;
    }

    /** @param array{name:string, kind:string, accounted:bool} $type */
    private function appendDocumentType(\DOMElement $root, string $code, array $type): void
    {
        $el = $this->child($root, 'typ-faktury-vydane');
        $el->setAttribute('update', 'ignore');
        $this->el($el, 'id', "code:$code");
        $this->el($el, 'kod', $code);
        $this->el($el, 'nazev', $type['name']);
        $this->el($el, 'ucetni', $type['accounted'] ? 'true' : 'false');
        $this->el($el, 'typDoklK', $type['kind']);
        $this->el($el, 'zaokrJakSumK', 'zaokrJak.matem');
        $this->el($el, 'zaokrNaSumK', 'zaokrNa.zadne');
    }

    /**
     * @param array<string,mixed> $invoice
     * @param array<string, array<string,mixed>> $classifications
     */
    private function appendInvoice(\DOMElement $root, array $invoice, array $classifications): void
    {
        $this->assertNotOss($invoice);

        $number = trim((string) ($invoice['varsymbol'] ?? ''));
        if ($number === '') {
            throw new \InvalidArgumentException("Doklad #{$invoice['id']} nemá číslo, do ABRA Flexi ho nelze exportovat.");
        }
        $taxDate = (string) (($invoice['tax_date'] ?? null) ?: $invoice['issue_date']);
        $client = $this->dataResolver->client($invoice);
        $currency = (string) ($invoice['currency'] ?? 'CZK');

        $el = $this->child($root, 'faktura-vydana');
        $el->setAttribute('update', 'ignore');
        $this->el($el, 'id', "code:$number");
        $this->el($el, 'id', "ext:myucto:{$invoice['id']}");
        $this->el($el, 'kod', $number);
        $this->optionalText($el, 'varSym', VariableSymbolNormalizer::forInvoicePayment($invoice));
        $this->optionalText($el, 'cisObj', ($invoice['supplier_order_number'] ?? null) ?: ($invoice['project_number'] ?? null));
        $this->el($el, 'datVyst', (string) $invoice['issue_date']);
        $this->el($el, 'duzpPuv', $taxDate);
        $this->el($el, 'duzpUcto', $taxDate);
        $this->el($el, 'datSplat', (string) $invoice['due_date']);
        $this->optionalText($el, 'poznam', $this->note($invoice));
        $this->optionalText($el, 'uvodTxt', $invoice['note_above_items'] ?? null);
        $this->optionalText($el, 'zavTxt', $invoice['note_below_items'] ?? null);
        if ($currency !== 'CZK' && !empty($invoice['exchange_rate'])) {
            $this->el($el, 'kurz', self::decimal((float) $invoice['exchange_rate']));
        }
        $this->optionalText($el, 'nazFirmy', $client['company_name'] ?? null, self::TEXT_LIMIT);
        $this->optionalText($el, 'ulice', $client['street'] ?? null, self::TEXT_LIMIT);
        $this->optionalText($el, 'mesto', $client['city'] ?? null, self::TEXT_LIMIT);
        $this->optionalText($el, 'psc', $client['zip'] ?? null, self::TEXT_LIMIT);
        $this->optionalText($el, 'ic', $client['ic'] ?? null, self::ID_NUMBER_LIMIT);
        $this->optionalText($el, 'dic', $client['dic'] ?? null, self::ID_NUMBER_LIMIT);
        $this->el($el, 'datUcto', $taxDate);
        $this->el($el, 'zaokrJakSumK', 'zaokrJak.matem');
        $this->el($el, 'zaokrNaSumK', 'zaokrNa.zadne');
        $this->el($el, 'typDokl', 'code:' . self::documentTypeCode((string) $invoice['invoice_type']));
        $this->el($el, 'mena', "code:$currency");
        $country = strtoupper(trim((string) ($client['country_iso2'] ?? '')));
        if ($country !== '') {
            $this->el($el, 'stat', "code:$country");
        }
        // Bez státu DPH ho Flexi bere z odběratele a u členského státu EU čeká režim OSS.
        $this->el($el, 'statDph', 'code:CZ');
        $paymentForm = self::PAYMENT_FORMS[PaymentMethods::normalize($invoice['payment_method'] ?? null)] ?? null;
        if ($paymentForm !== null) {
            $this->codeIfExists($el, 'formaUhradyCis', $paymentForm);
        }

        $this->appendItems($el, $invoice, $classifications);

        if (self::deductsAdvance($invoice)) {
            $this->appendAdvanceDeduction($el, $invoice);
        }
    }

    /**
     * @param array<string,mixed> $invoice
     * @param array<string, array<string,mixed>> $classifications
     */
    private function appendItems(\DOMElement $invoiceEl, array $invoice, array $classifications): void
    {
        $supplier = $this->dataResolver->supplier($invoice);
        $isOutsideVat = $invoice['invoice_type'] === 'penalty' || empty($supplier['is_vat_payer']);

        $items = $this->child($invoiceEl, 'polozkyFaktury');
        foreach ($invoice['items'] ?? [] as $item) {
            $quantity = round(TimeBillingExport::quantity($item), 6);
            $isEmpty = $quantity == 0.0 && (float) ($item['total_without_vat'] ?? 0) == 0.0;
            // Nulové množství Flexi u běžné položky odmítne, řádek bez částky je proto textový.
            if (InvoiceItemKind::isText($item) || $isEmpty) {
                $row = $this->child($items, 'faktura-vydana-polozka');
                $this->el($row, 'nazev', self::limited((string) ($item['description'] ?? ''), self::TEXT_LIMIT));
                $this->el($row, 'typPolozkyK', 'typPolozky.text');
                $this->appendFullName($row, (string) ($item['description'] ?? ''));
                continue;
            }
            $classification = $isOutsideVat ? null : $this->classification($invoice, $item, $classifications);
            $this->appendAmountItem($items, $invoice, [
                'name' => (string) ($item['description'] ?? ''),
                'quantity' => $quantity,
                'unit_price' => (float) $item['unit_price_without_vat'],
                'rate' => !empty($invoice['reverse_charge']) ? 0.0 : (float) ($item['vat_rate_snapshot'] ?? 0),
                'base' => (float) ($item['total_without_vat'] ?? 0),
                'vat' => (float) ($item['total_vat'] ?? 0),
                'unit' => (string) ($item['unit'] ?? ''),
            ], $classification);
        }

        $rounding = round((float) ($invoice['rounding'] ?? 0), 2);
        if ($rounding != 0.0) {
            $this->appendAmountItem($items, $invoice, [
                'name' => 'Zaokrouhlení',
                'quantity' => 1.0,
                'unit_price' => $rounding,
                'rate' => 0.0,
                'base' => $rounding,
                'vat' => 0.0,
                'unit' => '',
            ], null);
        }
    }

    /**
     * @param array<string,mixed> $invoice
     * @param array{name:string, quantity:float, unit_price:float, rate:float, base:float, vat:float, unit:string} $line
     * @param array<string,mixed>|null $classification null = mimo DPH
     */
    private function appendAmountItem(\DOMElement $items, array $invoice, array $line, ?array $classification): void
    {
        $isFlipped = $invoice['invoice_type'] === 'credit_note' && $line['quantity'] > 0;
        $sign = $isFlipped ? -1 : 1;
        $currencySuffix = (string) ($invoice['currency'] ?? 'CZK') === 'CZK' ? '' : 'Men';

        $row = $this->child($items, 'faktura-vydana-polozka');
        $this->el($row, 'nazev', self::limited($line['name'], self::TEXT_LIMIT));
        $this->el($row, 'typPolozkyK', 'typPolozky.obecny');
        $this->el($row, 'mnozMj', self::decimal($sign * $line['quantity']));
        $this->el($row, 'typCenyDphK', !empty($invoice['prices_include_vat']) ? 'typCeny.sDph' : 'typCeny.bezDph');
        $this->el($row, 'typSzbDphK', $this->rateLevel($line['rate'], $invoice));
        $this->el($row, 'szbDph', self::decimal($line['rate']));
        $this->el($row, 'cenaMj', self::decimal($sign * $line['unit_price']));
        $this->el($row, "sumZkl$currencySuffix", self::fmt($line['base']));
        $this->el($row, "sumDph$currencySuffix", self::fmt($line['vat']));
        $this->el($row, "sumCelkem$currencySuffix", self::fmt($line['base'] + $line['vat']));
        $this->appendFullName($row, $line['name']);
        $this->el($row, 'kopClenDph', 'false');
        $this->el($row, 'clenDph', 'code:' . $this->vatCode($classification, $invoice));
        if ($classification !== null && $classification['dphdp3_line'] === '25' && !empty($classification['kod_pred_pl'])) {
            $this->el($row, 'dphPren', "code:{$classification['kod_pred_pl']}");
        }
        $unit = mb_strtoupper(trim($line['unit']));
        if ($unit !== '') {
            $this->codeIfExists($row, 'mj', $unit);
        }
        $controlStatementLine = $this->controlStatementLine($classification, $invoice);
        if ($controlStatementLine !== null) {
            $this->el($row, 'clenKonVykDph', "code:$controlStatementLine");
            $this->el($row, 'kopClenKonVykDph', 'false');
        }
    }

    /** Název delší než limit Flexi zůstane celý v poznámce položky. */
    private function appendFullName(\DOMElement $row, string $name): void
    {
        if (mb_strlen($name) > self::TEXT_LIMIT) {
            $this->el($row, 'poznam', $name);
        }
    }

    /** @param array<string,mixed> $invoice */
    private function appendAdvanceDeduction(\DOMElement $invoiceEl, array $invoice): void
    {
        $advance = $invoice['parent_invoice'];
        $deduction = $this->child($this->child($invoiceEl, 'odpocty-zaloh'), 'odpocet');
        $this->el($deduction, 'castkaMen', self::fmt((float) $invoice['advance_paid_amount']));
        $this->el($deduction, 'doklad', "code:{$advance['varsymbol']}");
        $this->el($deduction, 'id', "ext:myucto:odpocet-{$invoice['id']}-{$advance['id']}");
    }

    /**
     * Odečítá faktura v hlavičce úhradu známé vystavené zálohy? Daňový doklad k platbě nese
     * v `advance_paid_amount` celou přijatou platbu, odpočtem zálohy není.
     *
     * @param array<string,mixed> $invoice
     */
    private static function deductsAdvance(array $invoice): bool
    {
        $parent = $invoice['parent_invoice'] ?? null;
        return $invoice['invoice_type'] === 'invoice'
            && round((float) ($invoice['advance_paid_amount'] ?? 0), 2) > 0.0
            && ($parent['invoice_type'] ?? null) === 'proforma'
            && in_array($parent['status'], self::EXPORTABLE_STATUSES, true)
            && trim((string) ($parent['varsymbol'] ?? '')) !== '';
    }

    /**
     * Vazby, které Flexi v importu nedostane strukturovaně.
     *
     * @param array<string,mixed> $invoice
     */
    private function note(array $invoice): string
    {
        if ($invoice['invoice_type'] === 'credit_note' && !empty($invoice['parent_invoice']['varsymbol'])) {
            return "Oprava dokladu {$invoice['parent_invoice']['varsymbol']}";
        }
        $advancePaid = round((float) ($invoice['advance_paid_amount'] ?? 0), 2);
        if ($invoice['invoice_type'] === 'invoice' && $advancePaid > 0.0 && !self::deductsAdvance($invoice)) {
            return sprintf('Uhrazeno zálohou: %s %s', self::fmt($advancePaid), $invoice['currency'] ?? 'CZK');
        }
        return '';
    }

    private static function documentTypeCode(string $invoiceType): string
    {
        return match ($invoiceType) {
            'proforma' => 'MYUCTO_ZALOHA',
            'credit_note' => 'MYUCTO_DOBROPIS',
            'tax_document' => 'MYUCTO_DDPP',
            default => 'MYUCTO_FAKTURA',
        };
    }

    /**
     * Klasifikace položky: vlastní kód, jinak kód hlavičky, jinak společný výchozí kód.
     * Null = řádek mimo přiznání: bez klasifikace, nebo s nulovou sazbou na tuzemském kódu
     * ({@see VatLedgerService::isZeroRateOnRateLine()}).
     *
     * @param array<string,mixed> $invoice
     * @param array<string,mixed> $item
     * @param array<string, array<string,mixed>> $classifications
     * @return array<string,mixed>|null
     */
    private function classification(array $invoice, array $item, array $classifications): ?array
    {
        $isReverseCharge = !empty($invoice['reverse_charge']);
        $code = trim((string) ($item['vat_classification_code'] ?? ''))
            ?: trim((string) ($invoice['vat_classification_code'] ?? ''))
            ?: InvoiceRepository::defaultSaleClassificationCode(
                $isReverseCharge ? 0.0 : (float) ($item['vat_rate_snapshot'] ?? 0),
                $isReverseCharge,
                (string) (($this->dataResolver->client($invoice)['country_iso2'] ?? null) ?: 'CZ'),
                (string) ($item['unit'] ?? ''),
                $this->taxConstants->vatRateStandard(self::taxYear($invoice)),
            );
        if ($code === null) {
            return null;
        }
        $classification = $classifications[$code] ?? throw new \InvalidArgumentException(sprintf(
            'Doklad %s má neznámou nebo archivovanou klasifikaci DPH „%s“, do ABRA Flexi ji nelze převést.',
            $invoice['varsymbol'],
            $code,
        ));

        $isOutsideReturn = VatLedgerService::isZeroRateOnRateLine(
            $classification['dphdp3_line'],
            (float) ($item['vat_rate_snapshot'] ?? 0),
            (float) ($item['total_vat'] ?? 0),
            !empty($classification['is_reverse_charge']),
        );

        return $isOutsideReturn ? null : $classification;
    }

    /**
     * @param array<string,mixed>|null $classification
     * @param array<string,mixed> $invoice
     */
    private function vatCode(?array $classification, array $invoice): string
    {
        $line = (string) ($classification['dphdp3_line'] ?? '');
        if ($line === '') {
            return self::VAT_CODE_OUTSIDE_VAT;
        }
        $code = self::VAT_CODE_BY_RETURN_LINE[$line] ?? throw new \InvalidArgumentException(sprintf(
            'Doklad %s je zařazený na ř. %s přiznání k DPH, který pro ABRA Flexi nemá převod.',
            $invoice['varsymbol'],
            $line,
        ));

        // Plnění mimo koeficient § 76 odst. 4 má ve Flexi vlastní kód členění.
        return match ((string) ($classification['dphdp3_line_secondary'] ?? '')) {
            '51' => "$code, 51 SN",
            '51b' => "$code, 51 BN",
            default => $code,
        };
    }

    /**
     * Řádek kontrolního hlášení. Zvláštní režimy § 89 a § 90 a jiné oddíly (např. A.3) se
     * nepřevádějí, řádek zůstane prázdný a doplní ho účetní.
     *
     * Faktura s odečtenou zálohou nese A.4 nebo A.5 rovnou podle celé částky dokladu
     * ({@see KontrolniHlaseniBuilder::reportedIndividually()}): ve Flexi je odpočet položkou
     * faktury a snižuje její celkovou částku.
     *
     * @param array<string,mixed>|null $classification
     * @param array<string,mixed> $invoice
     */
    private function controlStatementLine(?array $classification, array $invoice): ?string
    {
        $section = (string) ($classification['kh_section'] ?? '');
        if ($section === '') {
            return self::CONTROL_STATEMENT_NONE;
        }
        if ($section === 'A.1') {
            return self::CONTROL_STATEMENT_REVERSE_CHARGE;
        }
        $isDomestic = in_array($section, ['A.4', 'A.5'], true)
            && in_array((string) ($classification['kh_regime_code'] ?? ''), ['', '0'], true);
        if (!$isDomestic) {
            return null;
        }
        if (!self::deductsAdvance($invoice)) {
            return self::CONTROL_STATEMENT_DOMESTIC;
        }

        $exchangeRate = (string) ($invoice['currency'] ?? 'CZK') === 'CZK' ? 1.0 : (float) ($invoice['exchange_rate'] ?? 1.0);
        $isIndividual = KontrolniHlaseniBuilder::reportedIndividually(
            (float) $invoice['total_with_vat'] * $exchangeRate,
            CounterpartyDic::khDic($this->dataResolver->client($invoice)['dic'] ?? null),
            null,
            $this->taxConstants->khItemThreshold(self::taxYear($invoice)),
        );
        return $isIndividual ? self::CONTROL_STATEMENT_ABOVE_LIMIT : self::CONTROL_STATEMENT_BELOW_LIMIT;
    }

    /** @param array<string,mixed> $invoice */
    private function rateLevel(float $rate, array $invoice): string
    {
        return match (true) {
            $rate >= $this->taxConstants->vatBucketThreshold(self::taxYear($invoice)) => 'typSzbDph.dphZakl',
            // Středy historických snížených sazeb 15/12 a 10 %, stejně jako v exportu do Pohody.
            $rate >= 11.5 => 'typSzbDph.dphSniz',
            $rate >= 9.5 => 'typSzbDph.dphSniz2',
            default => 'typSzbDph.dphOsv',
        };
    }

    /** @param array<string,mixed> $invoice */
    private static function taxYear(array $invoice): int
    {
        return (int) substr((string) (($invoice['tax_date'] ?? null) ?: $invoice['issue_date']), 0, 4);
    }

    /** @param array<string,mixed> $invoice */
    private function assertNotOss(array $invoice): void
    {
        foreach ($invoice['items'] ?? [] as $item) {
            if (!empty($item['oss_applicable'])) {
                throw new \InvalidArgumentException(sprintf(
                    'Export do ABRA Flexi nepodporuje OSS plnění (doklad %s), zahraniční sazba by dorazila'
                    . ' jako česká. Řádky v režimu OSS vykažte přes Daně → OSS přiznání.',
                    $invoice['varsymbol'] ?? "#{$invoice['id']}",
                ));
            }
        }
    }

    private function child(\DOMElement $parent, string $name): \DOMElement
    {
        $el = $parent->ownerDocument->createElement($name);
        $parent->appendChild($el);
        return $el;
    }

    private function el(\DOMElement $parent, string $name, string $value): \DOMElement
    {
        $el = $this->child($parent, $name);
        $el->appendChild($parent->ownerDocument->createTextNode(self::xmlSafe($value)));
        return $el;
    }

    private function optionalText(\DOMElement $parent, string $name, mixed $value, ?int $limit = null): void
    {
        $text = trim((string) ($value ?? ''));
        if ($text !== '') {
            $this->el($parent, $name, $limit === null ? $text : self::limited($text, $limit));
        }
    }

    /** Odkaz do uživatelského číselníku: kód, který ve firmě chybí, Flexi vynechá a doklad přijme. */
    private function codeIfExists(\DOMElement $parent, string $name, string $code): void
    {
        $this->el($parent, $name, "code:$code")->setAttribute('if-not-found', 'null');
    }

    /** Řídicí znaky, které XML 1.0 nepřipouští (typicky vložené z jiného programu). */
    private static function xmlSafe(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
    }

    private static function limited(string $value, int $limit): string
    {
        return mb_substr($value, 0, $limit);
    }

    private static function fmt(float $value): string
    {
        return number_format(round($value, 2) + 0.0, 2, '.', '');
    }

    /** Až 6 desetinných míst (přesnost množství a ceny ve Flexi) bez koncových nul. */
    private static function decimal(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }
}
