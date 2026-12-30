<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPaymentsService;
use MyInvoice\Service\Accounting\Reports\SaldoService;
use MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Stav úhrady v balíčku podkladů u vlastních faktur se zálohou, které zaúčtovala sama aplikace
 * (#356). Odpočet na 314 nesmí stav doložených záloh změnit, ať je částka na 314 jakákoli:
 * přeplacená záloha, čerpání po částech, DDKP, platba kartou v jiném kurzu.
 */
#[Group('integration')]
final class PackagePaymentsPostedAdvancesTest extends BankPostingTestCase
{
    private const SUMMARY = JournalDocumentPaymentsService::EVIDENCE_SUMMARY;
    private const MISSING = JournalDocumentPaymentsService::EVIDENCE_MISSING;

    private int $vendor = 0;
    private int $eurId = 0;
    private int $vatRateId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vatRateId = (int) $this->db->pdo()->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $this->vendor = $this->client('Dodavatel záloh balíčku');
        $this->eurId = (int) ($this->db->pdo()->query("SELECT id FROM currencies WHERE code = 'EUR' ORDER BY id LIMIT 1")->fetchColumn() ?: 0)
            ?: $this->currencyRow($this->supplierId, 'EUR');
    }

    public function testHeaderAdvance(): void
    {
        // zaplaceno na zálohu, částka faktury, čerpáno na 314, stav
        foreach ([
            'přesně'               => [1000.0, 1000.0, 1000.0, 'Uhrazeno zálohou', self::SUMMARY],
            'přeplacená záloha'    => [1200.0, 5000.0, 1200.0, 'Uhrazeno částečně (1 200,00 z 5 000,00 CZK)', self::MISSING],
            'záloha nad fakturu'   => [1000.0, 600.0, 600.0, 'Uhrazeno zálohou', self::SUMMARY],
        ] as $case => [$paid, $total, $drawn, $state, $evidence]) {
            $advance = $this->document($case . ' ZF', 'advance', [[1000.0, 0.0]]);
            $this->payAdvance($advance, $paid);
            $final = $this->document($case, 'invoice', [[$total, 0.0]]);
            $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
            $this->assertPostingKeepsState($final, $drawn, $state, $evidence, $case);
        }
    }

    /** Částku doplněnou propojením srovná pozdější úhrada zálohy, balíček ukazuje aktuální. */
    public function testLinkedAmountFollowsLaterAdvancePayment(): void
    {
        $advance = $this->document('ZF-PŘEPOČET', 'advance', [[1000.0, 0.0]]);
        $this->payAdvance($advance, 400.0);
        $final = $this->document('PF-PŘEPOČET', 'invoice', [[5000.0, 0.0]]);
        $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
        $this->payAdvance($advance, 600.0);
        $this->assertPostingKeepsState($final, 1000.0, 'Uhrazeno částečně (1 000,00 z 5 000,00 CZK)', self::MISSING, 'přepočtená záloha');
    }

    private function linkWithoutOrigin(int $final, int $advance): void
    {
        $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_paid_amount_source = NULL WHERE id = ?')->execute([$final]);
    }

    /** Starší vazba bez původu částky: hlavička nese stav z okamžiku navázání, zaúčtování odečte, co je na zálohu zaplaceno. */
    public function testAdvanceOrInvoiceChangedAfterLinking(): void
    {
        $advance = $this->document('ZF-NADVAKRÁT', 'advance', [[1000.0, 0.0]]);
        $this->payAdvance($advance, 400.0);
        $final = $this->document('PF-NADVAKRÁT', 'invoice', [[5000.0, 0.0]]);
        $this->linkWithoutOrigin($final, $advance);
        $this->payAdvance($advance, 600.0);
        $this->assertPostingKeepsState($final, 1000.0, 'Uhrazeno částečně (400,00 z 5 000,00 CZK)', self::MISSING, 'doplacená záloha');

        $big = $this->document('ZF-VELKÁ', 'advance', [[5000.0, 0.0]]);
        $this->payAdvance($big, 400.0);
        $small = $this->document('PF-MENŠÍ', 'invoice', [[2000.0, 0.0]]);
        $this->linkWithoutOrigin($small, $big);
        $this->payAdvance($big, 4600.0);
        $this->assertPostingKeepsState($small, 2000.0, 'Uhrazeno částečně (400,00 z 2 000,00 CZK)', self::MISSING, 'záloha doplacená nad fakturu');

        $shared = $this->document('ZF-SDÍLENÁ-NADVAKRÁT', 'advance', [[1000.0, 0.0]]);
        $this->payAdvance($shared, 500.0);
        $first = $this->document('PF-A', 'invoice', [[5000.0, 0.0]]);
        $this->linkWithoutOrigin($first, $shared);
        $this->payAdvance($shared, 500.0);
        $second = $this->document('PF-B', 'invoice', [[300.0, 0.0]]);
        (new PurchaseAdvanceLinks($this->db))->append($this->supplierId, $second, $shared, $this->userId);
        $this->assertPostingKeepsState($first, 700.0, 'Uhrazeno částečně (500,00 z 5 000,00 CZK)', self::MISSING, 'sdílená doplacená záloha');

        $whole = $this->document('ZF-ZMĚNA', 'advance', [[1000.0, 0.0]]);
        $this->payAdvance($whole, 1000.0);
        $changed = $this->document('PF-ZMĚNA', 'invoice', [[800.0, 0.0]]);
        $this->linkWithoutOrigin($changed, $whole);
        $this->db->pdo()->prepare('UPDATE purchase_invoice_items SET unit_price_without_vat = 2000, total_without_vat = 2000, total_with_vat = 2000 WHERE purchase_invoice_id = ?')->execute([$changed]);
        $this->db->pdo()->prepare('UPDATE purchase_invoices SET total_without_vat = 2000, total_with_vat = 2000 WHERE id = ?')->execute([$changed]);
        $this->assertPostingKeepsState($changed, 1000.0, 'Uhrazeno částečně (800,00 z 2 000,00 CZK)', self::MISSING, 'zvýšená faktura');
    }

    /** Zápis odpovídá stavu v den zaúčtování, pozdější platby a další faktury ho nezpochybní. */
    public function testChangesAfterPosting(): void
    {
        $advance = $this->document('ZF-POZDĚJI', 'advance', [[1000.0, 0.0]]);
        $this->payAdvance($advance, 500.0);
        $final = $this->document('PF-POZDĚJI', 'invoice', [[5000.0, 0.0]]);
        $this->linkWithoutOrigin($final, $advance);
        $this->payAdvance($advance, 500.0);
        $this->payFinal($final, 4500.0);
        $this->assertPostingKeepsState($final, 1000.0, 'Uhrazeno', self::SUMMARY, 'doplaceno před zaúčtováním');
        $other = $this->document('PF-DALŠÍ', 'invoice', [[300.0, 0.0]]);
        (new PurchaseAdvanceLinks($this->db))->append($this->supplierId, $other, $advance, $this->userId);
        self::assertSame(['Uhrazeno', self::SUMMARY], $this->state($final), 'další faktura na téže záloze');

        $parts = $this->document('ZF-SPLÁTKY', 'advance', [[1000.0, 0.0]]);
        $this->payAdvance($parts, 300.0);
        $inParts = $this->document('PF-SPLÁTKY', 'invoice', [[5000.0, 0.0]]);
        $this->linkWithoutOrigin($inParts, $parts);
        $this->payAdvance($parts, 300.0);
        $this->payFinal($inParts, 4700.0);
        $this->assertPostingKeepsState($inParts, 600.0, 'Uhrazeno', self::SUMMARY, 'druhá splátka');
        $this->payAdvance($parts, 400.0);
        self::assertSame(['Uhrazeno', self::SUMMARY], $this->state($inParts), 'třetí splátka po zaúčtování');
    }

    /** Převzatá faktura nese jen doplatek, zálohu odečetl už zdroj: úhrada zálohy spárovaná po převodu doplatek nekryje. */
    public function testAdvanceOfTakenOverInvoicePaidLater(): void
    {
        foreach ([500.0, 0.0] as $paid) {
            $advance = $this->document('ZF-PŘEVOD-' . $paid, 'advance', [[1210.0, 0.0]]);
            $final = $this->document('PF-PŘEVOD-' . $paid, 'invoice', [[500.0, 0.0]]);
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_purchase_invoice_id = ? WHERE id = ?')->execute([$advance, $final]);
            if ($paid > 0.0) $this->payFinal($final, $paid);
            $map = $this->accounts->codeToIdMap($this->supplierId);
            $entry = $this->journal->insert([
                'supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-06-10',
                'document_no' => 'PREVOD-' . $final, 'description' => 'Převzatý zápis', 'source_type' => 'purchase_invoice', 'source_id' => $final,
                'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
            ], array_map(static fn (array $l): array => ['account_id' => $map[$l[0]]['id'], 'side' => $l[1], 'amount' => $l[2]],
                [['518', 'debit', 1500.0], ['321', 'credit', 500.0], ['314', 'credit', 1000.0]]));
            $this->db->pdo()->prepare("INSERT INTO money_s3_import_map (supplier_id, kind, money_key, target_id) VALUES (?, 'journal_entry', ?, ?)")
                ->execute([$this->supplierId, 'UHRADY-' . $entry, $entry]);
            self::assertStringStartsWith('Záloha neuhrazena', $this->state($final)[0]);

            $this->payAdvance($advance, 1210.0);
            $this->container->get(AdvanceCoveredPaidStatus::class)->afterPaymentsChanged($this->supplierId, [$advance]);
            self::assertSame($paid > 0.0 ? ['Uhrazeno', self::SUMMARY] : ['Záloha uhrazena; na faktuře uhrazeno 0,00 z 500,00 CZK', self::MISSING],
                $this->state($final));
        }
    }

    /** Záloha navázaná až po zaúčtování a záloha na účtence: závazek v deníku zůstává, dokud ho účetní nevyrovná. */
    public function testAdvanceMissingInPostingIsNotDocumented(): void
    {
        foreach (['navázaná po zaúčtování' => ['invoice', true], 'účtenka' => ['receipt', false]] as $case => [$kind, $postFirst]) {
            $advance = $this->document($case . ' ZF', 'advance', [[1210.0, 0.0]]);
            $this->payAdvance($advance, 1210.0);
            $final = $this->document($case, $kind, [[1210.0, 0.0]]);
            if ($postFirst) $this->post($final);
            if ($kind === 'invoice') {
                $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
            } else {
                // Účtenku už se zálohou propojit nejde, starší data takovou vazbu ale mají.
                $this->db->pdo()->prepare('UPDATE purchase_invoices SET advance_purchase_invoice_id = ?, advance_paid_amount = 1210 WHERE id = ?')->execute([$advance, $final]);
            }
            if (!$postFirst) {
                self::assertSame(['Uhrazeno zálohou', self::SUMMARY], $this->state($final), $case . ' před zaúčtováním');
                self::assertArrayNotHasKey('314', $this->linesByAccountCode($this->post($final)));
            }
            self::assertSame(1210.0, $this->openPayable($final), $case);
            self::assertSame(['Odpočet zálohy zápis nedokládá; na faktuře uhrazeno 0,00 z 0,00 CZK', self::MISSING], $this->state($final), $case);

            $entry = $this->insertEntry([['321', 'debit', 1210.0], ['314', 'credit', 1210.0]]);
            $this->db->pdo()->prepare("INSERT INTO journal_settlement_allocations (supplier_id, entry_id, line_no, account_id, side, doc_type, doc_id, amount, kind)
                    SELECT supplier_id, entry_id, line_no, account_id, side, 'purchase_invoice', ?, amount, 'settlement' FROM journal_entry_lines WHERE entry_id = ? AND side = 'debit'")
                ->execute([$final, $entry]);
            self::assertSame(0.0, $this->openPayable($final), $case . ' vyrovnaná');
            self::assertSame(['Uhrazeno zálohou', self::SUMMARY], $this->state($final), $case . ' vyrovnaná ručním zápisem');
        }
    }

    /** Druhá záloha uhrazená až po zaúčtování: doklad ji odečítá, zápis jen první. Malá záloha v EUR není kurzový rozdíl. */
    public function testPostingDeductingOnlySomeAdvancesIsNotDocumented(): void
    {
        foreach (['CZK' => [null, null, 1.0, 500.0], 'EUR' => [$this->eurId, 25.0, 25.0, 200.0]] as $currency => [$currencyId, $rate, $czk, $later]) {
            $first = $this->document('ZF-A' . $currency, 'advance', [[1000.0, 0.0]], null, $currencyId, $rate);
            $second = $this->document('ZF-B' . $currency, 'advance', [[$later, 0.0]], null, $currencyId, $rate);
            $this->payAdvance($first, 1000.0 * $czk);
            $final = $this->document('PF-AB' . $currency, 'invoice', [[1000.0 + $later, 0.0]], null, $currencyId, $rate);
            $this->link($final, [$first, $second]);
            self::assertSame(1000.0 * $czk, $this->linesByAccountCode($this->post($final))['314']['credit']);
            // Úhrada z pozdějšího období zápis nedorovná, doklad ji odečte.
            $tx = $this->transaction($this->statement(), -$later * $czk, ['match_status' => 'manual']);
            $this->paymentMatch($tx, $second, $later * $czk);
            $this->insertEntry([['314', 'debit', $later * $czk], ['221', 'credit', $later * $czk]], 'bank', $tx);
            (new PurchaseAdvanceLinks($this->db))->sync($this->supplierId, $final);
            self::assertSame($later * $czk, $this->openPayable($final), $currency);
            self::assertSame(['Odpočet zálohy zápis nedokládá; na faktuře uhrazeno 0,00 z 0,00 ' . $currency, self::MISSING], $this->state($final));
        }
    }

    /** Zálohy z eurového účtu ocenil deník kurzem dne platby: rozdíl proti kurzu faktury odpočet nezpochybní. */
    public function testAdvancesPaidFromForeignAccountStayDocumented(): void
    {
        foreach (['vlastní zálohy' => false, 'sdílená záloha' => true] as $case => $shared) {
            $first = $this->document('ZF-DEN-1' . $case, 'advance', [[$shared ? 1500.0 : 1000.0, 0.0]], null, $this->eurId, 25.0);
            $second = $this->document('ZF-DEN-2' . $case, 'advance', [[200.0, 0.0]], null, $this->eurId, 25.0);
            $this->payForeign($first, $shared ? 1500.0 : 1000.0, 24.5);
            $this->payForeign($second, 200.0, 24.5);
            if ($shared) {
                $other = $this->document('PF-DEN-0', 'invoice', [[500.0, 0.0]], null, $this->eurId, 25.0);
                $this->link($other, [$first]);
                $this->post($other);
            }
            $final = $this->document('PF-DEN' . $case, 'invoice', [[1200.0, 0.0]], null, $this->eurId, 25.0);
            if ($shared) {
                foreach ([$first, $second] as $advance) {
                    (new PurchaseAdvanceLinks($this->db))->append($this->supplierId, $final, $advance, $this->userId);
                }
            } else {
                $this->link($final, [$first, $second]);
            }
            $this->assertPostingKeepsState($final, 29400.0, 'Uhrazeno zálohou', self::SUMMARY, $case);
        }
    }

    /** Doplatek zálohy z pozdějšího období zápis neodečítá: neschová ho kurzový rozdíl v zápisu ani jiný kurz zálohové faktury. */
    #[DataProvider('advanceRates')]
    public function testRateDifferenceDoesNotHideMissingDeduction(string $form, float $advanceRate, float $paidRate): void
    {
        $this->db->pdo()->prepare("INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE entry_form = VALUES(entry_form)")
            ->execute([$this->supplierId, self::YEAR . '-01-01', $form]);
        $advance = $this->document('ZF-DOPL', 'advance', [[1030.0, 0.0]], null, $this->eurId, $advanceRate);
        $this->payForeign($advance, 1000.0, $paidRate);
        $final = $this->document('PF-DOPL', 'invoice', [[1030.0, 0.0]], null, $this->eurId, 25.0);
        $this->link($final, [$advance]);
        $lines = $this->linesByAccountCode($this->post($final));
        self::assertSame([1000.0 * $paidRate, 1000.0 * (25.0 - $paidRate)], [$lines['314']['credit'], $lines['663']['credit'] ?? 0.0]);
        // Úhrada z pozdějšího období zápis nedorovná, doklad ji odečte.
        $tx = $this->transaction($this->statement(), -30.0, ['match_status' => 'manual', 'currency' => 'EUR']);
        $this->paymentMatch($tx, $advance, 30.0);
        $entry = $this->insertEntry([['314', 'debit', 30.0 * $paidRate], ['221', 'credit', 30.0 * $paidRate]], 'bank', $tx);
        $this->db->pdo()->exec("UPDATE journal_entry_lines SET currency_code = 'EUR', amount_foreign = 30, fx_rate = {$paidRate} WHERE entry_id = {$entry}");
        $this->db->pdo()->exec("UPDATE purchase_invoices SET advance_paid_amount = 1030 WHERE id = {$final}");
        self::assertSame(750.0, $this->openPayable($final));
        self::assertSame(self::MISSING, $this->state($final)[1]);
    }

    /** @return iterable<string, array{string, float, float}> */
    public static function advanceRates(): iterable
    {
        foreach (['složený zápis' => 'composite', 'jednoduchý zápis' => 'single'] as $name => $form) {
            yield $name . ', rozdíl v zápisu' => [$form, 25.0, 24.0];
            yield $name . ', jiný kurz zálohové faktury' => [$form, 24.0, 25.0];
        }
    }

    /** Platba záloh v dolarech: kurz se bere z účtu zálohy, ne z dolarové částky. */
    #[DataProvider('dollarPayments')]
    public function testAdvancePaidInThirdCurrencyDoesNotHideMissingDeduction(bool $card, ?string $trace): void
    {
        $first = $this->document('ZF-USD', 'advance', [[1000.0, 0.0]], null, $this->eurId, 25.0);
        $tx = $this->transaction($this->statement(), -1080.0, ['match_status' => 'manual', 'currency' => 'USD']);
        $this->paymentMatch($tx, $first, 1080.0);
        $bank = $this->insertEntry([[$card ? '378' : '314', 'debit', 24000.0], ['221', 'credit', 24000.0]], 'bank', $tx);
        if ($card || $trace !== null) {
            $this->db->pdo()->exec("UPDATE journal_entry_lines SET currency_code = 'USD', amount_foreign = 1080 WHERE entry_id = {$bank}");
        }
        if ($card) {
            $settled = $this->insertEntry([['314', 'debit', 24000.0], ['378', 'credit', 24000.0]], 'card_settlement', $tx);
            $this->db->pdo()->exec("UPDATE journal_entry_lines SET currency_code = 'EUR', amount_foreign = 1000 WHERE entry_id = {$settled} AND side = 'debit'");
        }
        $second = $this->document('ZF-POZDNI', 'advance', [[200.0, 0.0]], null, $this->eurId, 25.0);
        $final = $this->document('PF-USD', 'invoice', [[1200.0, 0.0]], null, $this->eurId, 25.0);
        $this->link($final, [$first, $second]);
        $this->insertEntry([['518', 'debit', 30000.0], ['321', 'credit', 30000.0], ['321', 'debit', 24000.0], ['314', 'credit', 24000.0]], 'purchase_invoice', $final);
        // Druhá záloha uhrazená v dalším období: doklad ji odečte, zápis ne.
        $later = $this->transaction($this->statement(), -200.0, ['match_status' => 'manual', 'currency' => 'EUR']);
        $this->paymentMatch($later, $second, 200.0);
        $entry = $this->insertEntry([['314', 'debit', 5000.0], ['221', 'credit', 5000.0]], 'bank', $later);
        $this->db->pdo()->exec("UPDATE journal_entry_lines SET currency_code = 'EUR', amount_foreign = 200 WHERE entry_id = {$entry}");
        $this->db->pdo()->exec("UPDATE purchase_advance_deductions SET amount = IF(advance_invoice_id = {$second}, 200, 1000), amount_foreign = IF(advance_invoice_id = {$second}, 200, 1000) WHERE final_invoice_id = {$final}");
        $this->db->pdo()->exec("UPDATE purchase_invoices SET advance_paid_amount = 1200 WHERE id = {$final}");
        self::assertSame(self::MISSING, $this->state($final)[1]);
    }

    /** @return iterable<string, array{bool, ?string}> */
    public static function dollarPayments(): iterable
    {
        yield 'karta přes mezičlen' => [true, 'EUR'];
        yield 'ručně zaúčtovaný převod' => [false, 'USD'];
        yield 'ručně rozúčtovaný převod' => [false, null];
    }

    /** Karta bez vypořádání na účet zálohy: platbu nejde ocenit, chybějící odpočet proto nic neschová. */
    public function testUnsettledForeignCardDoesNotHideMissingDeduction(): void
    {
        $final = $this->document('PF-NEVYP', 'invoice', [[1000.0, 0.0]], null, $this->eurId, 25.0);
        $this->insertEntry([['518', 'debit', 25000.0], ['321', 'credit', 25000.0]], 'purchase_invoice', $final);
        $advance = $this->document('ZF-NEVYP', 'advance', [[1000.0, 0.0]], null, $this->eurId, 25.0);
        $tx = $this->transaction($this->statement(), -1080.0, ['match_status' => 'manual', 'currency' => 'USD']);
        $this->paymentMatch($tx, $advance, 1080.0);
        $entry = $this->insertEntry([['378', 'debit', 24000.0], ['221', 'credit', 24000.0]], 'bank', $tx);
        $this->db->pdo()->exec("UPDATE journal_entry_lines SET currency_code = 'USD', amount_foreign = 1080 WHERE entry_id = {$entry}");
        $this->link($final, [$advance]);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET advance_paid_amount = 1000 WHERE id = {$final}");
        self::assertSame(self::MISSING, $this->state($final)[1]);
    }

    /** Skoro celá vrácená záloha: vratka oceněná jiným kurzem než platba nesmí dát záporný kurz a schovat chybějící odpočet. */
    public function testNearlyRefundedAdvanceDoesNotHideMissingDeduction(): void
    {
        $refunded = $this->document('ZF-990', 'advance', [[1000.0, 0.0]], null, $this->eurId, 25.0);
        foreach ([[-1000.0, 24.0], [990.0, 25.0]] as [$amount, $rate]) {
            $tx = $this->transaction($this->statement(), $amount, ['match_status' => 'manual', 'currency' => 'EUR']);
            $this->paymentMatch($tx, $refunded, abs($amount));
            $czk = abs($amount) * $rate;
            $entry = $this->insertEntry([[$amount < 0 ? '314' : '221', 'debit', $czk], [$amount < 0 ? '221' : '314', 'credit', $czk]], 'bank', $tx);
            $this->db->pdo()->exec("UPDATE journal_entry_lines SET currency_code = 'EUR', amount_foreign = " . abs($amount) . " WHERE entry_id = {$entry}");
        }
        $second = $this->document('ZF-200', 'advance', [[200.0, 0.0]], null, $this->eurId, 25.0);
        $this->payForeign($second, 200.0, 25.0);
        $final = $this->document('PF-990', 'invoice', [[210.0, 0.0]], null, $this->eurId, 25.0);
        $this->link($final, [$second, $refunded]);
        $this->insertEntry([['518', 'debit', 5250.0], ['321', 'credit', 5250.0], ['321', 'debit', 5000.0], ['314', 'credit', 5000.0]], 'purchase_invoice', $final);
        $this->db->pdo()->exec("UPDATE purchase_advance_deductions SET amount = IF(advance_invoice_id = {$second}, 200, 10), amount_foreign = IF(advance_invoice_id = {$second}, 200, 10) WHERE final_invoice_id = {$final}");
        $this->db->pdo()->exec("UPDATE purchase_invoices SET advance_paid_amount = 210 WHERE id = {$final}");
        self::assertSame(self::MISSING, $this->state($final)[1]);
    }

    /** Jedna korunová platba dvou záloh v eurech: každá má svůj kurz podle své částky. */
    public function testOnePaymentOfTwoForeignAdvancesKeepsOwnRates(): void
    {
        $first = $this->document('ZF-SPOL-1', 'advance', [[1000.0, 0.0]], null, $this->eurId, 24.0);
        $second = $this->document('ZF-SPOL-2', 'advance', [[1000.0, 0.0]], null, $this->eurId, 25.0);
        $tx = $this->transaction($this->statement(), -49000.0, ['match_status' => 'manual']);
        $this->paymentMatch($tx, $first, 24000.0);
        $this->paymentMatch($tx, $second, 25000.0);
        $entry = $this->insertEntry([['314', 'debit', 24000.0], ['314', 'debit', 25000.0], ['221', 'credit', 49000.0]], 'bank', $tx);
        $this->db->pdo()->exec("UPDATE journal_entry_lines SET currency_code = 'EUR', amount_foreign = 1000 WHERE entry_id = {$entry} AND side = 'debit'");
        $final = $this->document('PF-SPOL', 'invoice', [[1000.0, 0.0]], null, $this->eurId, 25.0);
        $this->link($final, [$first]);
        $this->insertEntry([['518', 'debit', 25000.0], ['321', 'credit', 25000.0], ['321', 'debit', 24000.0], ['314', 'credit', 24000.0]], 'purchase_invoice', $final);
        self::assertSame(['Uhrazeno zálohou', self::SUMMARY], $this->state($final));
    }

    /** Zčásti vrácená záloha v cizí měně: vratka snižuje částku i koruny. */
    public function testPartlyRefundedCashAdvanceStaysDocumented(): void
    {
        $advance = $this->document('ZF-VRATKA', 'advance', [[1000.0, 0.0]], null, $this->eurId, 25.0);
        $this->db->pdo()->prepare("INSERT INTO cash_registers (supplier_id, name) VALUES (?, 'Pokladna vratek')")->execute([$this->supplierId]);
        $register = (int) $this->db->pdo()->lastInsertId();
        foreach ([['out', 1000.0, '314', '211'], ['in', 200.0, '211', '314']] as [$type, $amount, $debit, $credit]) {
            $this->db->pdo()->prepare("INSERT INTO cash_documents (supplier_id, register_id, doc_type, doc_number, issue_date, purpose, description, total_amount, settled_document_amount, status, purchase_invoice_id)
                    VALUES (?, ?, ?, ?, ?, 'purchase_payment', 'Záloha', ?, ?, 'posted', ?)")
                ->execute([$this->supplierId, $register, $type, 'POKL-' . $type, self::YEAR . '-06-12', $amount * 24.0, $amount, $advance]);
            $this->insertEntry([[$debit, 'debit', $amount * 24.0], [$credit, 'credit', $amount * 24.0]], 'cash', (int) $this->db->pdo()->lastInsertId());
        }
        $final = $this->document('PF-VRATKA', 'invoice', [[800.0, 0.0]], null, $this->eurId, 25.0);
        $this->link($final, [$advance]);
        self::assertSame(19200.0, $this->linesByAccountCode($this->post($final))['314']['credit']);
        self::assertSame(['Uhrazeno zálohou', self::SUMMARY], $this->state($final));
    }

    /** Úhrada zálohy z eurového účtu při kurzu dne `$rate`, zaúčtovaná aplikací. */
    private function payForeign(int $advance, float $amount, float $rate): void
    {
        $this->db->pdo()->prepare('INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES (?, "EUR", ?) ON DUPLICATE KEY UPDATE rate = VALUES(rate)')->execute([self::YEAR . '-06-15', $rate]);
        $tx = $this->transaction($this->statement(), -$amount, ['match_status' => 'manual', 'currency' => 'EUR']);
        $this->paymentMatch($tx, $advance, $amount);
        $posted = $this->service->handleTransaction($tx, $this->userId);
        self::assertSame('posted', $posted['action'], json_encode($posted, JSON_UNESCAPED_UNICODE));
    }

    /** Dvojici přeúčtovanou v uzavřeném období nevidí saldokonto, balíček s ním zůstává ve shodě. */
    public function testRepostedDeductionFollowsOpenItems(): void
    {
        $advance = $this->document('ZF-PŘEÚČTOVANÁ', 'advance', [[1210.0, 0.0]]);
        $this->payAdvance($advance, 1210.0);
        $final = $this->document('PF-PŘEÚČTOVANÁ', 'invoice', [[1210.0, 0.0]]);
        $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
        $this->assertPostingKeepsState($final, 1210.0, 'Uhrazeno zálohou', self::SUMMARY, 'před přeúčtováním');
        $entry = (int) $this->db->pdo()->query("SELECT id FROM journal_entries WHERE source_type = 'purchase_invoice' AND source_id = {$final}")->fetchColumn();
        $correction = $this->insertEntry([['321', 'credit', 1210.0], ['314', 'debit', 1210.0], ['548', 'debit', 1210.0], ['314', 'credit', 1210.0]]);
        $this->db->pdo()->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no, replacement_pair_no) VALUES (?, ?, 1, ?, 1, 2)')
            ->execute([$this->supplierId, $entry, $correction]);
        self::assertSame([0.0, ['Uhrazeno zálohou', self::SUMMARY]], [$this->openPayable($final), $this->state($final)]);
    }

    /** Záloha nad fakturu zadaná ručně: zápis odečte jen fakturu, na závazku nic nezbývá. */
    public function testManualAdvanceAboveInvoiceStaysDocumented(): void
    {
        $advance = $this->document('ZF-NAD', 'advance', [[1000.0, 0.0]]);
        $this->payAdvance($advance, 1000.0);
        $final = $this->document('PF-NAD', 'invoice', [[800.0, 0.0]]);
        $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET advance_paid_amount = 1000, advance_paid_amount_source = 'manual' WHERE id = ?")->execute([$final]);
        [$state, $evidence] = $this->state($final);
        self::assertSame(self::SUMMARY, $evidence, $state);
        $this->assertPostingKeepsState($final, 800.0, $state, $evidence, 'ruční záloha nad fakturu');
    }

    /** Záloha placená přímo na závazek odpočet na 314 nemá, ani když firma předkontaci později změní. */
    public function testAdvanceKeptOnPayableStaysDocumented(): void
    {
        $rule = $this->db->pdo()->prepare('INSERT INTO posting_rules (supplier_id, rule_key, description, debit_account_code, credit_account_code, priority, is_active)
             VALUES (?, ?, "Záloha", ?, ?, 0, 1)
             ON DUPLICATE KEY UPDATE debit_account_code = VALUES(debit_account_code), credit_account_code = VALUES(credit_account_code)');
        $rule->execute([$this->supplierId, 'advance.paid.payment', '321', '221']);
        $rule->execute([$this->supplierId, 'advance.paid.settlement', '321', '321']);
        $advance = $this->document('ZF-321', 'advance', [[1210.0, 0.0]]);
        $this->payAdvance($advance, 1210.0);
        $final = $this->document('PF-321', 'invoice', [[1210.0, 0.0]]);
        $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
        $this->assertPostingKeepsState($final, 0.0, 'Uhrazeno zálohou', self::SUMMARY, 'záloha na závazku');
        $rule->execute([$this->supplierId, 'advance.paid.settlement', '321', '314']);
        self::assertSame(['Uhrazeno zálohou', self::SUMMARY], $this->state($final), 'změněná předkontace');
        $rule->execute([$this->supplierId, 'advance.paid.settlement', '321', '321']);

        foreach (['cash', 'settlement', 'offset', 'card_settlement'] as $channel) {
            $advance = $this->document('ZF-321-' . $channel, 'advance', [[1210.0, 0.0]]);
            if ($channel === 'card_settlement') {
                $source = $this->transaction($this->statement(), -1210.0, ['match_status' => 'manual']);
                $this->paymentMatch($source, $advance, 1210.0);
                $this->insertEntry([['378', 'debit', 1210.0], ['221', 'credit', 1210.0]], 'bank', $source);
            } elseif ($channel === 'offset') {
                $this->db->pdo()->prepare("INSERT INTO offset_agreements (supplier_id, partner_id, agreement_date, document_no, status) VALUES (?, ?, ?, 'ZD-321', 'confirmed')")
                    ->execute([$this->supplierId, $this->vendor, self::YEAR . '-06-12']);
                $source = (int) $this->db->pdo()->lastInsertId();
                $this->db->pdo()->prepare("INSERT INTO offset_agreement_items (agreement_id, supplier_id, doc_type, doc_id, amount) VALUES (?, ?, 'purchase_invoice', ?, 1210)")
                    ->execute([$source, $this->supplierId, $advance]);
            } elseif ($channel === 'cash') {
                $this->db->pdo()->prepare("INSERT INTO cash_registers (supplier_id, name) VALUES (?, 'Pokladna záloh')")->execute([$this->supplierId]);
                $this->db->pdo()->prepare("INSERT INTO cash_documents (supplier_id, register_id, doc_type, doc_number, issue_date, purpose, description, total_amount, status, purchase_invoice_id)
                        VALUES (?, ?, 'out', 'VPD-321', ?, 'purchase_payment', 'Záloha', 1210, 'posted', ?)")
                    ->execute([$this->supplierId, (int) $this->db->pdo()->lastInsertId(), self::YEAR . '-06-12', $advance]);
            } else {
                $this->db->pdo()->prepare("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, account_id, settled_on, amount, status) VALUES (?, 'purchase_invoice', ?, ?, ?, 1210, 'confirmed')")
                    ->execute([$this->supplierId, $advance, $this->accounts->codeToIdMap($this->supplierId)['221']['id'], self::YEAR . '-06-12']);
            }
            $source ??= (int) $this->db->pdo()->lastInsertId();
            $this->insertEntry([['321', 'debit', 1210.0], ['221', 'credit', 1210.0]], $channel, $source);
            $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'paid', paid_at = ? WHERE id = ?")->execute([self::YEAR . '-06-12', $advance]);
            $final = $this->document('PF-321-' . $channel, 'invoice', [[1210.0, 0.0]]);
            $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
            $this->assertPostingKeepsState($final, 0.0, 'Uhrazeno zálohou', self::SUMMARY, 'záloha na závazku: ' . $channel);
            unset($source);
        }
    }

    /** @param list<array{0:string, 1:string, 2:float}> $lines */
    private function insertEntry(array $lines, string $type = 'manual', ?int $source = null): int
    {
        $map = $this->accounts->codeToIdMap($this->supplierId);
        return $this->journal->insert(['supplier_id' => $this->supplierId, 'period_id' => $this->periodId, 'entry_date' => self::YEAR . '-12-20',
            'document_no' => 'ID-' . uniqid(), 'description' => 'Zúčtování zálohy', 'source_type' => $type, 'source_id' => $source,
            'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
        ], array_map(static fn (array $l): array => ['account_id' => $map[$l[0]]['id'], 'side' => $l[1], 'amount' => $l[2]], $lines));
    }

    /** Otevřený závazek dokladu v saldokontu, v Kč. */
    private function openPayable(int $final): float
    {
        $open = 0.0;
        foreach ($this->container->get(SaldoService::class)->build($this->supplierId, $this->periodId, self::YEAR . '-12-31', '321')['accounts'] as $account) {
            foreach (array_merge(...array_column($account['partners'], 'items')) as $item) {
                $open += $item['doc_type'] === 'purchase_invoice' && (int) $item['doc_id'] === $final ? (float) $item['remaining_czk'] : 0.0;
            }
        }
        return round($open, 2);
    }

    public function testAdvanceSharedByTwoFinals(): void
    {
        $advance = $this->document('ZF-SDÍLENÁ', 'advance', [[1000.0, 0.0]]);
        $this->payAdvance($advance, 1000.0);
        $first = $this->document('PF-1', 'invoice', [[600.0, 0.0]]);
        $this->link($first, [$advance]);
        $this->assertPostingKeepsState($first, 600.0, 'Uhrazeno zálohou', self::SUMMARY, 'první');
        $second = $this->document('PF-2', 'invoice', [[400.0, 0.0]]);
        (new PurchaseAdvanceLinks($this->db))->append($this->supplierId, $second, $advance, $this->userId);
        $this->assertPostingKeepsState($second, 400.0, 'Uhrazeno zálohou', self::SUMMARY, 'druhá');
    }

    public function testSeveralAdvancesWithAndWithoutTaxDocument(): void
    {
        $vat = $this->document('ZF-DDKP', 'advance', [[1210.0, 0.0]]);
        $this->payAdvance($vat, 1210.0);
        $this->post($this->document('DDKP', 'tax_document', [[1000.0, 210.0]], $vat));
        $plain = $this->document('ZF-BEZ', 'advance', [[800.0, 0.0]]);
        $plainTx = $this->payAdvance($plain, 800.0);

        $final = $this->document('PF-VÍC', 'invoice', [[1800.0, 210.0], [-1000.0, -210.0, $vat]]);
        $this->link($final, [$vat, $plain]);
        $this->assertPostingKeepsState($final, 1800.0, 'Uhrazeno zálohou', self::SUMMARY, 'víc záloh');

        // Zrušené párování zálohy po zaúčtování: vazba na zálohu trvá, chybí její úhrada.
        $this->db->pdo()->prepare('DELETE FROM payment_matches WHERE bank_transaction_id = ?')->execute([$plainTx]);
        (new PurchaseAdvanceLinks($this->db))->sync($this->supplierId, $final);
        self::assertStringStartsWith('Záloha neuhrazena', $this->state($final)[0]);
        self::assertSame(self::MISSING, $this->state($final)[1]);
    }

    /** Banka strhla za zálohu v EUR jinou částku než kurz dokladu, na 314 jde skutečně zaplacená. */
    public function testForeignAdvancePaidInCrowns(): void
    {
        foreach (['nižší kurz platby' => 2400.0, 'v toleranci převodu' => 2550.0, 'karta s přirážkou' => 2630.0, 'vlastní částka banky' => 2900.0] as $case => $czk) {
            $advance = $this->document($case . ' ZF', 'advance', [[100.0, 0.0]], null, $this->eurId, 25.0);
            $tx = $this->transaction($this->statement(), -$czk, ['match_status' => 'manual']);
            $this->db->pdo()->prepare('UPDATE bank_transactions SET card_last4 = ?, original_amount = ?, original_currency = ? WHERE id = ?')
                ->execute($czk > 2650 ? ['4321', -100.0, 'EUR', $tx] : ['4321', null, null, $tx]);
            $this->paymentMatch($tx, $advance, $czk);
            $this->service->handleTransaction($tx, $this->userId);
            $final = $this->document($case, 'invoice', [[100.0, 0.0]], null, $this->eurId, 25.0);
            $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId);
            $this->assertPostingKeepsState($final, $czk, 'Uhrazeno zálohou', self::SUMMARY, $case);
        }

        // Druhá faktura sdílené zálohy má vazbu řádkem čerpání, 314 odúčtuje taky v kurzu platby.
        $advance = $this->document('ZF-EUR-SDÍLENÁ', 'advance', [[100.0, 0.0]], null, $this->eurId, 25.0);
        $this->payAdvance($advance, 2875.0, ['card_last4' => '4321', 'original_amount' => -100.0, 'original_currency' => 'EUR']);
        $first = $this->document('PF-EUR-1', 'invoice', [[80.0, 0.0]], null, $this->eurId, 25.0);
        $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($first, $advance, $this->supplierId);
        $this->assertPostingKeepsState($first, 2300.0, 'Uhrazeno zálohou', self::SUMMARY, 'EUR první');
        $second = $this->document('PF-EUR-2', 'invoice', [[20.0, 0.0]], null, $this->eurId, 25.0);
        (new PurchaseAdvanceLinks($this->db))->append($this->supplierId, $second, $advance, $this->userId);
        $this->assertPostingKeepsState($second, 575.0, 'Uhrazeno zálohou', self::SUMMARY, 'EUR druhá');
    }

    private function assertPostingKeepsState(int $final, float $drawn, string $state, string $evidence, string $case): void
    {
        self::assertSame([$state, $evidence], $this->state($final), $case . ' před zaúčtováním');
        $lines = $this->linesByAccountCode($this->post($final));
        self::assertEqualsWithDelta($drawn, $lines['314']['credit'] ?? 0.0, 0.001, $case . ': ' . json_encode($lines));
        self::assertSame([$state, $evidence], $this->state($final), $case . ' po zaúčtování');
    }

    /** @return list<string> */
    private function state(int $id): array
    {
        return array_values($this->container->get(JournalDocumentPaymentsService::class)->build($this->supplierId,
            [['doc_kind' => 'purchase_invoice', 'doc_id' => $id, 'our_no' => '']], ['purchase_invoices' => true], 'Firma')['columns'][0]);
    }

    /** @param list<int> $advances */
    private function link(int $final, array $advances): void
    {
        foreach ($advances as $i => $advance) {
            $i === 0
                ? $this->container->get(PurchaseInvoiceRepository::class)->linkAdvance($final, $advance, $this->supplierId)
                : (new PurchaseAdvanceLinks($this->db))->append($this->supplierId, $final, $advance, $this->userId);
        }
    }

    /** @param array<string,mixed> $columns */
    private function payAdvance(int $advance, float $amount, array $columns = []): int
    {
        $tx = $this->transaction($this->statement(), -$amount, ['match_status' => 'manual']);
        foreach ($columns as $column => $value) {
            $this->db->pdo()->prepare("UPDATE bank_transactions SET {$column} = ? WHERE id = ?")->execute([$value, $tx]);
        }
        $this->paymentMatch($tx, $advance, $amount);
        self::assertSame('posted', $this->service->handleTransaction($tx, $this->userId)['action']);
        return $tx;
    }

    /** Spárovaný doplatek; zaúčtuje se až po předpisu faktury. */
    private function payFinal(int $final, float $amount): void
    {
        $this->paymentMatch($this->transaction($this->statement(), -$amount, ['match_status' => 'manual']), $final, $amount);
    }

    private function post(int $id): int
    {
        return $this->posting->postDocument($this->supplierId, 'purchase_invoice', $id,
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $id), ['entry_date' => self::YEAR . '-12-15', 'posted' => true]);
    }

    /** @param list<array{0:float, 1:float, 2?:int}> $items základ, daň, odečítaná záloha */
    private function document(string $number, string $kind, array $items, ?int $parent = null, ?int $currency = null, ?float $rate = null): int
    {
        $base = round(array_sum(array_column($items, 0)), 2);
        $vat = round(array_sum(array_column($items, 1)), 2);
        $date = self::YEAR . '-06-10';
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, parent_purchase_invoice_id, vat_deduction, issue_date, tax_date,
                 due_date, received_at, currency_id, exchange_rate, reverse_charge, is_fixed_asset, total_without_vat, total_vat, total_with_vat,
                 status, vat_classification_code, created_by)
             VALUES (?, ?, ?, '{}', ?, ?, 'full', ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, 'received', ?, ?)")
            ->execute([$this->supplierId, $this->vendor, $number, $kind, $parent, $date, $date, $date, $date, $currency ?? $this->currencyId, $rate,
                $base, $vat, round($base + $vat, 2), $kind === 'advance' ? null : '40', $this->userId]);
        $id = (int) $pdo->lastInsertId();
        foreach ($items as $i => $item) {
            $pdo->prepare("INSERT INTO purchase_invoice_items (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                    vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index, advance_purchase_invoice_id)
                 VALUES (?, 'Položka', 1, 'ks', ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$id, $item[0], $this->vatRateId, abs($item[1]) > 0 ? 21 : 0, $item[0], $item[1], round($item[0] + $item[1], 2), $i, $item[2] ?? null]);
        }
        return $id;
    }
}
