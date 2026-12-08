<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting;

use MyInvoice\Service\Accounting\JournalDescriptionBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Popis zápisu je jediné, podle čeho účetní v deníku pozná účetní případ (§13 ZoÚ).
 * Tahle brána drží čtyři vlastnosti, jejichž ztráta se pozná až na produkci, kde
 * stojí za sebou desítky řádků se shodným textem:
 *
 *  1. identifikace dokladu (číslo) a protistrana jsou v popisu VŽDY, ne jen volný
 *     text dokladu,
 *  2. chybějící údaj segment vynechá — nikdy nevznikne „— — ",
 *  3. ořez na šířku sloupce jde na hranici slova,
 *  4. skládání je idempotentní: už složený popis vrácený zpět jako detail dá týž
 *     výsledek (na tom stojí opakované spuštění rebuild-journal-descriptions.php).
 *
 * Data jsou syntetická (repo je veřejné).
 */
final class JournalDescriptionBuilderTest extends TestCase
{
    // ── skládání segmentů ───────────────────────────────────────────────────────

    public function testComposeJoinsNonEmptyPartsWithSeparator(): void
    {
        self::assertSame(
            'FV 2099000123 — Odběratel s.r.o. — pronájem místa',
            B::composeParts(['FV 2099000123', 'Odběratel s.r.o.', 'pronájem místa']),
        );
    }

    /** Chybějící protistrana (nespárovaná platba) nesmí nechat v popisu prázdný segment. */
    public function testMissingPartsLeaveNoEmptySegments(): void
    {
        $out = B::composeParts(['Banka 2099/004', null, '', '   ', 'příchozí platba']);
        self::assertSame('Banka 2099/004 — příchozí platba', $out);
        self::assertStringNotContainsString('—  —', $out);
        self::assertStringNotContainsString('— —', $out);
    }

    public function testEverythingEmptyGivesEmptyStringNotSeparators(): void
    {
        self::assertSame('', B::composeParts([null, '', '  ']));
    }

    /** Detail shodný s už umístěným segmentem se zahodí (nezdvojuje se protistrana). */
    public function testDuplicatePartsAreDropped(): void
    {
        self::assertSame(
            'Banka 2099/004 — příchozí platba — Odběratel s.r.o.',
            B::composeParts(['Banka 2099/004', 'příchozí platba', 'Odběratel s.r.o.', 'Odběratel s.r.o.']),
        );
    }

    /** Dedup nerozlišuje velikost písmen ani zdvojené mezery. */
    public function testDuplicateDetectionIgnoresCaseAndWhitespace(): void
    {
        self::assertSame(
            'FV 2099000123 — Odběratel s.r.o.',
            B::composeParts(['FV 2099000123', 'Odběratel s.r.o.', "odběratel   s.r.o.\n"]),
        );
    }

    /** Složený detail se rozpadne na segmenty, takže dedup funguje i na celém popisu. */
    public function testComposedDetailIsSplitAndDeduplicated(): void
    {
        self::assertSame(
            'FV 2099000123 — Odběratel s.r.o. — pronájem místa',
            B::composeParts([
                'FV 2099000123',
                'Odběratel s.r.o.',
                'FV 2099000123 — Odběratel s.r.o. — pronájem místa',
            ]),
        );
    }

    /**
     * IDEMPOTENCE: popis poslaný zpátky jako detail dá TÝŽ text. Bez toho by
     * opakované dogenerování popisů (CLI, dokončení převodu) pokaždé zápis znovu
     * přepsalo a bumplo row_version.
     */
    public function testComposingIsIdempotentEvenWhenTruncated(): void
    {
        $long = str_repeat('velmi dlouhý popis účetního případu ', 12);
        $head = ['FV 2099000123', 'Odběratel s.r.o. a synové a dcery v likvidaci'];

        $first  = B::composeParts([...$head, $long]);
        $second = B::composeParts([...$head, $first]);
        $third  = B::composeParts([...$head, $second]);

        self::assertSame($first, $second, 'Druhý průchod musí dát týž popis.');
        self::assertSame($second, $third, 'A třetí taky.');
    }

    /** Zástupné texty z převodů nenesou informaci a do popisu nepatří. */
    public function testNoiseTextIsDropped(): void
    {
        self::assertSame(
            'FV 2099000123',
            B::composeParts(['FV 2099000123', 'Účetní zápis z Pohody']),
        );
    }

    // ── ořez ────────────────────────────────────────────────────────────────────

    public function testShortTextIsNotTruncated(): void
    {
        self::assertSame('krátký popis', B::truncate('krátký popis'));
    }

    public function testTruncateRespectsColumnWidth(): void
    {
        $out = B::truncate(str_repeat('slovo ', 200));
        self::assertLessThanOrEqual(B::MAX_LENGTH, mb_strlen($out));
        self::assertSame(255, B::MAX_LENGTH, 'journal_entries.description je VARCHAR(255).');
    }

    /** Ořez jde na hranici slova — uříznuté slovo vypadá jako poškozený zápis. */
    public function testTruncateCutsOnWordBoundary(): void
    {
        $out = B::truncate('alfa beta gama delta epsilon', 14);
        self::assertSame('alfa beta…', $out);
    }

    /** Text bez mezer se ořezává tvrdě — ořez „na slově" by z popisu nenechal nic. */
    public function testTruncateFallsBackToHardCutWithoutSpaces(): void
    {
        $out = B::truncate(str_repeat('X', 40), 10);
        self::assertSame(str_repeat('X', 9) . '…', $out);
    }

    /** Za výpustkou nesmí zůstat viset pomlčka ani čárka z oddělovače segmentů. */
    public function testTruncateTrimsTrailingPunctuation(): void
    {
        $out = B::truncate('Odběratel s.r.o. — dlouhý text', 20);
        self::assertStringEndsWith('…', $out);
        self::assertStringNotContainsString('—…', $out);
        self::assertStringNotContainsString(' …', $out);
    }

    public function testMultibyteTextIsCountedInCharactersNotBytes(): void
    {
        $out = B::truncate(str_repeat('ěščřž', 100));
        self::assertLessThanOrEqual(B::MAX_LENGTH, mb_strlen($out));
    }

    // ── banka ───────────────────────────────────────────────────────────────────

    public function testBankIncomingPaymentNamesStatementDirectionPartnerAndSymbol(): void
    {
        self::assertSame(
            'Banka 2099/004 — příchozí platba — Odběratel s.r.o. (VS 2099000123) — Platba faktury',
            B::forBankRow([
                'id'                => 1,
                'amount'            => 1210.00,
                'variable_symbol'   => '2099000123',
                'counterparty_name' => 'Odběratel s.r.o.',
                'description'       => 'Platba faktury',
                'statement_number'  => '2099/004',
            ]),
        );
    }

    public function testOwnTransferNamesTheOtherOwnAccountAndSurvivesCompactJournalView(): void
    {
        $out = B::forOwnTransferRow([
            'id' => 10, 'amount' => -250000.00, 'account_number' => '1000000005', 'bank_code' => '2250',
            'counterparty_account' => '0000002000000018', 'counterparty_bank' => '2250',
            'counterparty_name' => 'Syntetická s.r.o.',
        ]);
        $in = B::forOwnTransferRow([
            'id' => 11, 'amount' => 250000.00, 'account_number' => '2000000018', 'bank_code' => '2250',
            'counterparty_account' => '19-1000000005', 'counterparty_bank' => '2250',
            'counterparty_name' => 'Syntetická s.r.o.', 'description' => 'Spoření',
        ]);

        self::assertSame('Banka 1000000005/2250 — odchozí platba — Syntetická s.r.o. — Převod na vlastní účet 2000000018/2250', $out);
        self::assertSame('Banka 2000000018/2250 — příchozí platba — Syntetická s.r.o. — Převod z vlastního účtu 19-1000000005/2250 — Spoření', $in);
        $parts = B::parts($out, 'bank', ['partner_name' => 'Syntetická s.r.o.', 'counterparty_account' => '0000002000000018']);
        self::assertSame('Převod na vlastní účet 2000000018/2250', $parts['text']);
    }

    public function testBankOutgoingPaymentIsLabelledAsOutgoing(): void
    {
        self::assertStringContainsString('odchozí platba', B::forBankRow([
            'id'                => 2,
            'amount'            => -1210.00,
            'counterparty_name' => 'Dodavatel a.s.',
            'statement_number'  => '2099/004',
        ]));
    }

    /**
     * JÁDRO NÁLEZU: dvě platby od TÉŽE protistrany se stejnou zprávou se dřív
     * v deníku nedaly rozlišit — popis byl „protistrana — zpráva" a u obou stejný.
     */
    public function testTwoPaymentsFromSamePartnerDifferByVariableSymbol(): void
    {
        $tx = [
            'id' => 3, 'amount' => 1210.00, 'counterparty_name' => 'Odběratel s.r.o.',
            'description' => 'Platba', 'statement_number' => '2099/004',
        ];
        $a = B::forBankRow(array_merge($tx, ['variable_symbol' => '2099000123']));
        $b = B::forBankRow(array_merge($tx, ['id' => 4, 'variable_symbol' => '2099000124']));

        self::assertNotSame($a, $b, 'Zápisy se musí dát od sebe odlišit.');
    }

    /** Nespárovaná platba bez názvu protistrany: aspoň protiúčet a zpráva pro příjemce. */
    public function testUnmatchedPaymentFallsBackToCounterpartyAccount(): void
    {
        self::assertSame(
            'Banka 2099/004 — příchozí platba — 1000000005/0100 — Vratka přeplatku',
            B::forBankRow([
                'id'                   => 5,
                'amount'               => 500.00,
                'counterparty_account' => '1000000005',
                'counterparty_bank'    => '0100',
                'description'          => 'Vratka přeplatku',
                'statement_number'     => '2099/004',
            ]),
        );
    }

    /** Pohyb úplně bez údajů nesmí skončit na zástupném „BANK-123" jako dřív. */
    public function testBankRowWithoutAnyDetailStillIdentifiesDirection(): void
    {
        self::assertSame('Banka — odchozí platba', B::forBankRow(['id' => 6, 'amount' => -10.0]));
    }

    /** Popis z pravidla automatiky je věcný obsah, ne náhrada identifikace pohybu. */
    public function testRuleDescriptionBecomesTrailingDetail(): void
    {
        self::assertSame(
            'Banka 2099/004 — odchozí platba — Finanční úřad (VS 1234567890) — Záloha na daň z příjmů',
            B::forBankRow([
                'id'                => 7,
                'amount'            => -30000.00,
                'variable_symbol'   => '1234567890',
                'counterparty_name' => 'Finanční úřad',
                'description'       => 'Finanční úřad',
                'statement_number'  => '2099/004',
            ], 'Záloha na daň z příjmů'),
        );
    }

    /**
     * Pravidlo bez vlastního popisu posílá PRÁZDNÝ řetězec, ne null. Nesmí tím
     * umlčet zprávu pro příjemce — právě ta u nespárovaného pohybu nese obsah.
     */
    public function testEmptyDetailFallsBackToTransactionMessage(): void
    {
        self::assertSame(
            'Banka 2099/004 — odchozí platba — Dodavatel a.s. — Nájemné kancelář 3/2099',
            B::forBankRow([
                'id'                => 8,
                'amount'            => -12000.00,
                'counterparty_name' => 'Dodavatel a.s.',
                'description'       => 'Nájemné kancelář 3/2099',
                'statement_number'  => '2099/004',
            ], ''),
        );
    }

    // ── pokladna ────────────────────────────────────────────────────────────────

    public function testCashDocumentNamesNumberRegisterPartnerAndContent(): void
    {
        self::assertSame(
            'PPD-2099-0042 — Pokladna Hlavní — Jan Novák — nákup kancelářských potřeb',
            B::forCashRow([
                'id'           => 42,
                'doc_type'     => 'in',
                'doc_number'   => 'PPD-2099-0042',
                'register_name' => 'Pokladna Hlavní',
                'partner_name' => 'Jan Novák',
                'description'  => 'nákup kancelářských potřeb',
            ]),
        );
    }

    /**
     * JÁDRO NÁLEZU u pokladny: `cash_documents.description` je u celé řady dokladů
     * shodné („Tržba v hotovosti"), takže z něj samotného zápisy rozlišit nešlo.
     */
    public function testTwoCashDocumentsWithSameTextDifferByNumber(): void
    {
        $doc = ['doc_type' => 'in', 'register_name' => 'Pokladna Hlavní', 'description' => 'Tržba v hotovosti'];
        $a = B::forCashRow(array_merge($doc, ['id' => 1, 'doc_number' => 'PPD-2099-0001']));
        $b = B::forCashRow(array_merge($doc, ['id' => 2, 'doc_number' => 'PPD-2099-0002']));

        self::assertNotSame($a, $b);
    }

    /** Koncept ještě číslo nemá — popis nesmí začínat pomlčkou. */
    public function testDraftCashDocumentUsesPlaceholderNumber(): void
    {
        self::assertSame(
            'VPD #9 — Pokladna Hlavní — výběr hotovosti',
            B::forCashRow([
                'id'            => 9,
                'doc_type'      => 'out',
                'doc_number'    => null,
                'register_name' => 'Pokladna Hlavní',
                'description'   => 'výběr hotovosti',
            ]),
        );
    }

    // ── popisky typů dokladů ────────────────────────────────────────────────────

    public function testIssuedLabelsCoverEveryInvoiceType(): void
    {
        self::assertSame('FV', B::issuedLabel('invoice'));
        self::assertSame('Dobropis FV', B::issuedLabel('credit_note'));
        self::assertSame('Storno FV', B::issuedLabel('cancellation'));
        self::assertSame('Proforma', B::issuedLabel('proforma'));
        self::assertSame('DD k platbě', B::issuedLabel('tax_document'));
        self::assertSame('Penalizační FV', B::issuedLabel('penalty'));
        self::assertSame('Splátkový kalendář', B::issuedLabel('payment_calendar'));
        self::assertSame('FV', B::issuedLabel('cosi_noveho'), 'Neznámý typ nesmí popis rozbít.');
    }

    public function testReceivedLabelsCoverEveryDocumentKind(): void
    {
        self::assertSame('PF', B::receivedLabel('invoice'));
        self::assertSame('Dobropis PF', B::receivedLabel('credit_note'));
        self::assertSame('Účtenka', B::receivedLabel('receipt'));
        self::assertSame('Záloha PF', B::receivedLabel('advance'));
        self::assertSame('DD k platbě', B::receivedLabel('tax_document'));
        self::assertSame('PF', B::receivedLabel('cosi_noveho'));
    }

    // ── kontrakt s okolím ───────────────────────────────────────────────────────

    /** Builder skládá popis jen tam, kde má z čeho — jinde si text tvoří zdroj sám. */
    public function testBuildableTypesAreExactlyTheDocumentSources(): void
    {
        self::assertSame(['invoice', 'purchase_invoice', 'bank', 'cash'], B::BUILDABLE);
    }

    /** @return iterable<string, array{string, string, array<string,string>, array<string,?string>}> */
    public static function partsCases(): iterable
    {
        yield 'přijatá faktura' => [
            'PF PF-2099-0008 / dod. DOD-77 — Ukázka s.r.o. — Vývojářské licence', 'purchase_invoice',
            ['source_ref' => 'PF-2099-0008', 'document_no' => 'DOD-77', 'partner_name' => 'Ukázka s.r.o.'],
            ['kind' => null, 'partner' => 'Ukázka s.r.o.', 'vs' => null, 'text' => 'Vývojářské licence'],
        ];
        yield 'převzatá přijatá faktura opakuje číslo' => [
            'PF 99FP00013 / dod. 1784 — Dodavatel a.s. — PF 99FP00013 — tiskárna', 'purchase_invoice',
            ['source_ref' => '99FP00013', 'partner_name' => 'Dodavatel a.s.'],
            ['kind' => null, 'partner' => 'Dodavatel a.s.', 'vs' => null, 'text' => 'tiskárna'],
        ];
        yield 'dobropis nese druh' => [
            'Dobropis FV 2099005 — Odběratel s.r.o. — vrácení', 'invoice',
            ['source_ref' => '2099005', 'partner_name' => 'Odběratel s.r.o.'],
            ['kind' => 'Dobropis FV', 'partner' => 'Odběratel s.r.o.', 'vs' => null, 'text' => 'vrácení'],
        ];
        yield 'banka s VS' => [
            'Banka CSOB 017/2099 — odchozí platba — Dodavatel a.s. (VS 4028931144) — Banka CSOB0170001 — Úhrada FP č. 99FP0001', 'bank',
            ['document_no' => 'CSOB0170001', 'partner_name' => 'Dodavatel a.s.', 'variable_symbol' => '4028931144'],
            ['kind' => null, 'partner' => 'Dodavatel a.s.', 'vs' => '4028931144', 'text' => 'Úhrada FP č. 99FP0001'],
        ];
        yield 'banka jen s protiúčtem' => [
            'Banka 1000000005/0100 — odchozí platba — 2000000003/0300 (VS 102099) — úklid', 'bank',
            ['counterparty_account' => '2000000003/0300', 'variable_symbol' => '102099'],
            ['kind' => null, 'partner' => '2000000003/0300', 'vs' => '102099', 'text' => 'úklid'],
        ];
        yield 'pokladna' => [
            '99HV00006 — Hlavní pokladna — Obchod s.r.o. — Pokladna 99HV00006 — vybavení', 'cash',
            ['source_ref' => '99HV00006', 'partner_name' => 'Obchod s.r.o.'],
            ['kind' => null, 'partner' => 'Obchod s.r.o.', 'vs' => null, 'text' => 'vybavení'],
        ];
        yield 'interní doklad' => [
            'Interní doklady 99IN00067 — Přiznání DPH z poskytnutí služby ze státu EU', 'manual',
            ['document_no' => '99IN00067'],
            ['kind' => null, 'partner' => null, 'vs' => null, 'text' => 'Přiznání DPH z poskytnutí služby ze státu EU'],
        ];
        yield 'ruční popis zůstane celý' => [
            'Účetní odpis - M00002', 'manual', ['document_no' => 'ID-1'],
            ['kind' => null, 'partner' => null, 'vs' => null, 'text' => 'Účetní odpis - M00002'],
        ];
        yield 'faktura bez textu' => [
            'FV 2099008 — Odběratel s.r.o.', 'invoice', ['source_ref' => '2099008', 'partner_name' => 'Odběratel s.r.o.'],
            ['kind' => null, 'partner' => 'Odběratel s.r.o.', 'vs' => null, 'text' => null],
        ];
    }

    /**
     * @param array<string,string> $facts
     * @param array<string,?string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('partsCases')]
    public function testPartsSplitDescriptionIntoColumnsAndText(string $description, string $type, array $facts, array $expected): void
    {
        self::assertSame($expected, B::parts($description, $type, $facts));
    }

    /**
     * Rozpis hlavní knihy má číslo dokladu ve vlastním sloupci, popis proto nese jen
     * věcný text jako deník (pokladna a protistrana pryč), druh dokladu zůstává.
     */
    public function testWithoutDocumentHeadKeepsKindAndTextLikeJournal(): void
    {
        $cash = 'VPD-2099-0001 — Pokladna Hlavní — Jan Novák — 2099012 - Úhrada faktury přijaté';
        self::assertSame('2099012 - Úhrada faktury přijaté', B::withoutDocumentHead($cash,
            B::parts($cash, 'cash', ['source_doc_number' => 'VPD-2099-0001', 'partner_name' => 'Jan Novák'])));

        $credit = 'Dobropis PF 2099-0007 — Dodavatel a.s. — vrácení zboží';
        self::assertSame('Dobropis PF — vrácení zboží', B::withoutDocumentHead($credit,
            B::parts($credit, 'purchase_invoice', ['source_ref' => '2099-0007', 'partner_name' => 'Dodavatel a.s.'])));

        $bank = 'Banka 2099/004 — příchozí platba — Odběratel s.r.o. (VS 2099000123) — platba za služby';
        self::assertSame('platba za služby', B::withoutDocumentHead($bank, B::parts($bank, 'bank', [])));
    }

    /**
     * Sestava nemá sloupec Firma, stav ani tooltip: kde by zkrácení něco ztratilo (popis bez
     * věcného textu, ručně přepsaný popis, storno), zůstane uložený popis celý.
     */
    public function testWithoutDocumentHeadKeepsFullDescriptionWhenShorteningWouldLoseIt(): void
    {
        $invoice = 'FV 2099000123 — Odběratel s.r.o.';
        self::assertSame($invoice, B::withoutDocumentHead($invoice,
            B::parts($invoice, 'invoice', ['source_ref' => '2099000123', 'partner_name' => 'Odběratel s.r.o.'])));

        $rewritten = 'Oprava zaokrouhlení';
        self::assertSame($rewritten, B::withoutDocumentHead($rewritten,
            B::parts($rewritten, 'invoice', ['source_ref' => '2099000123', 'partner_name' => 'Odběratel s.r.o.'])));

        $storno = 'Storno VPD-2099-0001: chyba — duplicita';
        self::assertSame($storno, B::withoutDocumentHead($storno,
            B::parts($storno, 'cash', ['source_doc_number' => 'VPD-2099-0001'])));

        self::assertSame('Ruční přeúčtování nákladů', B::withoutDocumentHead('Ruční přeúčtování nákladů',
            B::parts('Ruční přeúčtování nákladů', 'manual', [])));
    }

    /**
     * Bankovní pohyb bez věcného textu: hlavičku a směr platby rozklad pozná spolehlivě,
     * zbylá protistrana je popis pohybu (u úroků jediný). U jiného zdroje zůstane celý popis.
     */
    public function testWithoutDocumentHeadKeepsBankCounterpartyWhenThereIsNoText(): void
    {
        $bank = 'Banka 2099/004 — příchozí platba — Odběratel s.r.o. (VS 2099000123)';
        self::assertSame('Odběratel s.r.o. (VS 2099000123)', B::withoutDocumentHead($bank, B::parts($bank, 'bank', []), 'bank'));

        $interest = 'Banka 2099/004 — příchozí platba — Připsaný úrok';
        self::assertSame('Připsaný úrok', B::withoutDocumentHead($interest,
            B::parts($interest, 'bank', ['partner_name' => 'Připsaný úrok']), 'bank'));

        $vsOnly = 'Banka 2099/004 — příchozí platba — VS 2099000123';
        self::assertSame('VS 2099000123', B::withoutDocumentHead($vsOnly, B::parts($vsOnly, 'bank', []), 'bank'));

        // Bez protistrany i VS zůstane celý popis.
        $bare = 'Banka 2099/004 — příchozí platba';
        self::assertSame($bare, B::withoutDocumentHead($bare, B::parts($bare, 'bank', []), 'bank'));

        $invoice = 'FV 2099000123 — Odběratel s.r.o.';
        self::assertSame($invoice, B::withoutDocumentHead($invoice,
            B::parts($invoice, 'invoice', ['source_ref' => '2099000123', 'partner_name' => 'Odběratel s.r.o.']), 'invoice'));
    }

    // ── platby kartou a spárované doklady ───────────────────────────────────────

    /** Pohyb kartou, jak ho posílá banka, která se uvádí jako protistrana (vydavatel karty). */
    private static function cardTx(array $override = []): array
    {
        return array_merge([
            'id'                => 21,
            'amount'            => -250.0,
            'recipient_account' => '1000000005',
            'recipient_bank'    => '2250',
            'counterparty_name' => 'Banka Creditas',
            'card_last4'        => '1234',
            'description'       => "OBCHOD *AB12CD\nPraha CZE\nPK: 535499******1234",
        ], $override);
    }

    /** @return array<string,mixed> spárovaná přijatá faktura ve tvaru matchedDocuments() */
    private static function purchaseDoc(array $override = []): array
    {
        return array_merge([
            'doc_type'              => 'purchase_invoice',
            'id'                    => 7,
            'varsymbol'             => 'PF-2099-0007',
            'vendor_invoice_number' => 'VF-2099-88',
            'document_kind'         => 'invoice',
            'invoice_type'          => null,
            'partner_snapshot'      => null,
            'company_name'          => 'Dodavatel a.s.',
            'payment_vs'            => null,
            'first_item'            => 'Licence vývojářských nástrojů',
        ], $override);
    }

    /**
     * Vydavatel karty jako protistrana do popisu nepatří, obchodník je v prvním řádku zprávy
     * a místo ve druhém. Maskované číslo karty („PK: …“) se do popisu nedostane.
     */
    public function testCardPaymentNamesMerchantFromMessageInsteadOfCardIssuer(): void
    {
        $description = B::forBankRow(self::cardTx());

        self::assertSame('Banka 1000000005/2250 — Platba kartou •1234 — OBCHOD *AB12CD, Praha CZE', $description);
        self::assertStringNotContainsString('Creditas', $description);
        self::assertStringNotContainsString('PK:', $description);
    }

    /** Výpis přes API: bez jména a zprávy, protiúčet je vnitřní účet vydavatele u téže banky. */
    public function testCardPaymentDropsIssuerInternalAccountOfTheSameBank(): void
    {
        $description = B::forBankRow(self::cardTx([
            'counterparty_name'    => null,
            'counterparty_account' => '0000000019',
            'counterparty_bank'    => '2250',
            'description'          => "\nOBCHOD *AB12CD\nPraha CZE",
        ]));

        self::assertSame('Banka 1000000005/2250 — Platba kartou •1234 — OBCHOD *AB12CD, Praha CZE', $description);
    }

    /** Banka, která do protistrany dává obchodníka, ho v popisu nechá. */
    public function testCardPaymentKeepsMerchantGivenAsCounterparty(): void
    {
        $description = B::forBankRow(self::cardTx([
            'recipient_bank'    => '0100',
            'counterparty_name' => 'Obchod Ukázka s.r.o.',
            'description'       => 'Nákup kartou',
        ]));

        self::assertSame('Banka 1000000005/0100 — Platba kartou •1234 — Obchod Ukázka s.r.o. — Nákup kartou', $description);
    }

    public function testCardIssuerIsRecognisedByStatementBankNotByFixedName(): void
    {
        self::assertTrue(B::isCardIssuer(self::cardTx(['counterparty_name' => 'BANKA CREDITAS a.s.'])));
        self::assertFalse(B::isCardIssuer(self::cardTx(['counterparty_name' => 'Obchod Ukázka s.r.o.'])));
        // Jiná banka výpisu: jméno Creditas už vydavatelem není.
        self::assertFalse(B::isCardIssuer(self::cardTx(['recipient_bank' => '0100'])));
    }

    /**
     * Spárovaná platba kartou nese číslo dokladu, dodavatele a předmět faktury; bez popisu
     * z banky se předmět vezme z první položky faktury.
     */
    public function testMatchedCardPaymentCarriesDocumentPartnerAndFirstItem(): void
    {
        $description = B::forBankRow(self::cardTx(), null, [self::purchaseDoc()]);

        self::assertSame(
            'Banka 1000000005/2250 — Úhrada PF PF-2099-0007 / dod. VF-2099-88 kartou •1234 — Dodavatel a.s. — Licence vývojářských nástrojů',
            $description,
        );
    }

    /** Faktura bez položky: zůstane obchodník z pohybu. */
    public function testMatchedPaymentWithoutInvoiceTextFallsBackToMerchant(): void
    {
        $description = B::forBankRow(self::cardTx(), null, [self::purchaseDoc(['first_item' => null])]);

        self::assertStringEndsWith('Dodavatel a.s. — OBCHOD *AB12CD, Praha CZE', $description);
    }

    /** Banka bez jména i zprávy (API): popis přesto nese doklad, partnera a VS dokladu. */
    public function testMatchedTransferWithoutBankDataUsesDocument(): void
    {
        $description = B::forBankRow([
            'id' => 22, 'amount' => 1210.0, 'recipient_account' => '1000000005', 'recipient_bank' => '0100',
            'counterparty_account' => '19', 'counterparty_bank' => '0800',
        ], null, [[
            'doc_type' => 'invoice', 'id' => 5, 'varsymbol' => '2099000123', 'invoice_type' => 'invoice',
            'company_name' => 'Odběratel s.r.o.', 'payment_vs' => null, 'first_item' => 'Pronájem místa',
        ]]);

        self::assertSame('Banka 1000000005/0100 — Úhrada FV 2099000123 — Odběratel s.r.o. — Pronájem místa', $description);
        $parts = B::parts($description, 'bank', ['partner_name' => 'Odběratel s.r.o.', 'variable_symbol' => '2099000123']);
        self::assertSame('Úhrada FV 2099000123 — Pronájem místa', $parts['text'], 'v seznamu po skrytí Firmy zůstane doklad');
    }

    public function testPaymentOfSeveralDocumentsListsThemShortly(): void
    {
        $description = B::forBankRow(self::cardTx(), null, [
            self::purchaseDoc(),
            self::purchaseDoc(['id' => 8, 'varsymbol' => 'PF-2099-0008', 'vendor_invoice_number' => null]),
            self::purchaseDoc(['id' => 9, 'varsymbol' => 'PF-2099-0009', 'vendor_invoice_number' => null, 'company_name' => 'Jiný dodavatel s.r.o.']),
        ]);

        self::assertStringStartsWith('Banka 1000000005/2250 — Úhrada 3 dokladů: PF PF-2099-0007 / dod. VF-2099-88, PF PF-2099-0008', $description);
        self::assertStringNotContainsString('Dodavatel a.s.', $description, 'různí partneři: žádný se neuvede');
        self::assertStringEndsWith('OBCHOD *AB12CD, Praha CZE', $description);
    }

    /** Popis pravidla (detail) má přednost před textem dokladu i zprávou z banky. */
    public function testRuleDetailWinsOverDocumentText(): void
    {
        self::assertStringEndsWith(' — Dodavatel a.s. — Předplatné', B::forBankRow(self::cardTx(), 'Předplatné', [self::purchaseDoc()]));
    }
}
