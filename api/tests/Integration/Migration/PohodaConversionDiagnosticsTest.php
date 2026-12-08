<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Migration;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use MyInvoice\Service\Migration\Pohoda\PohodaExport;
use MyInvoice\Service\Migration\Pohoda\PohodaImporter;
use MyInvoice\Service\Report\DphPriznaniBuilder;
use MyInvoice\Service\Report\SouhrnneHlaseniBuilder;
use MyInvoice\Tests\Fixtures\Pohoda\SyntheticPohodaExport as X;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use MyInvoice\Tests\Support\SyntheticCnbRates;

/**
 * Slabiny zkušebního převodu z POHODY: členění „nezapočítat do koeficientu" (ř. 21, 51),
 * nulové doklady bez zápisu a diagnostika rekonciliace (neúplné počáteční stavy, konečné
 * stavy bankovních účtů proti deníku, sdílená analytika, záporný stav účtu v měně).
 * Izolovaná firma, transakce s rollbackem v tearDown.
 */
#[Group('integration')]
final class PohodaConversionDiagnosticsTest extends TestCase
{
    use SyntheticCnbRates;
    private Connection $db;
    private PohodaImporter $importer;
    private string $tmp = '';
    private int $userId = 0;
    private int $anyCurrencyId = 0;
    private int $vatRateId = 0;
    private int $czId = 0;
    private bool $inTx = false;
    private int $supplierId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje - test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->useSyntheticCnbRates($container);
            $this->db = $container->get(Connection::class);
            $this->importer = $container->get(PohodaImporter::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->anyCurrencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->userId === 0 || $this->anyCurrencyId === 0 || $this->vatRateId === 0 || $this->czId === 0) {
            $this->markTestSkipped('Chybí základní data (user/currency/vat_rate/country) v DB.');
        }
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pohoda_diag_' . bin2hex(random_bytes(5));
        mkdir($this->tmp, 0755, true);
        $pdo->beginTransaction();
        $this->inTx = true;
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && !$this->db->pdo()->inTransaction()) {
            $this->purgeSyntheticCnbRates($this->db);
        }
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->tmp);
        }
    }

    /** `UKSregEU` (ř. 21, 51): doklad není koncept, jde na ř. 21 přiznání a do souhrnného hlášení. */
    public function testEuServiceOutsideCoefficientGoesToLine21AndSummaryReport(): void
    {
        [$protocol] = $this->import(static fn (string $dir) => X::withEuServiceOutsideCoefficient($dir));
        $stmt = $this->db->pdo()->prepare("SELECT id, status, vat_classification_code FROM invoices WHERE supplier_id = ? AND varsymbol = ?");
        $stmt->execute([$this->supplierId, X::EU_SERVICE_OUTSIDE_COEFFICIENT]);
        $invoice = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($invoice, $this->explain($protocol));
        self::assertNotSame('draft', $invoice['status'], $this->explain($protocol));
        self::assertSame('22', $invoice['vat_classification_code']);
        $items = $this->db->pdo()->prepare('SELECT DISTINCT vat_classification_code FROM invoice_items WHERE invoice_id = ?');
        $items->execute([(int) $invoice['id']]);
        self::assertSame(['22'], $items->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([], $this->documentMessages($protocol, 'needs_review', X::EU_SERVICE_OUTSIDE_COEFFICIENT));
        $notes = $this->messages($protocol, 'vat_outside_coefficient_not_filled');
        self::assertCount(1, $notes, $this->explain($protocol));
        self::assertStringContainsString('UKSregEU', $notes[0]['text']);
        self::assertStringContainsString('ř. 51', $notes[0]['text']);

        $container = Bootstrap::buildContainer();
        $return = new \SimpleXMLElement($container->get(DphPriznaniBuilder::class)->build($this->supplierId, X::YEAR, 2, 'monthly')['xml']);
        self::assertEqualsWithDelta(2000.0, (float) $return->DPHDP3->Veta2['pln_sluzby'], 0.001, 'Ř. 21 přiznání.');
        self::assertEqualsWithDelta(0.0, (float) $return->DPHDP3->Veta5['pln_nkf'], 0.001, 'Ř. 51 převod nevyplní.');
        $built = $container->get(SouhrnneHlaseniBuilder::class)->build($this->supplierId, X::YEAR, 2);
        $rows = (new \SimpleXMLElement($built['xml']))->xpath('//VetaR');
        $client = $this->db->pdo()->query("SELECT c.dic, co.iso2 FROM invoices i JOIN clients c ON c.id = i.client_id LEFT JOIN countries co ON co.id = c.country_id WHERE i.id = " . (int) $invoice['id'])->fetch(\PDO::FETCH_ASSOC);
        self::assertCount(1, $rows, 'Souhrnné hlášení: ' . json_encode([$built['warnings'] ?? null, $client], JSON_UNESCAPED_UNICODE));
        self::assertSame('3', (string) $rows[0]['k_pln_eu'], 'Kód plnění 3 = služba.');
        self::assertEqualsWithDelta(2000.0, (float) $rows[0]['pln_hodnota'], 0.001);
    }

    /** Nulové doklady bez zápisu: info, ne sirotci k doúčtování; opakovaný převod je nezdvojí. */
    public function testZeroDocumentsWithoutEntryAreNotOrphans(): void
    {
        [$protocol, $dir] = $this->import(static fn (string $dir) => X::withZeroDocuments($dir));
        self::assertSame(1, $this->rows('purchase_invoices', "vendor_invoice_number = 'D-" . X::ZERO_PURCHASE . "'"), $this->explain($protocol));
        self::assertSame([], $this->messages($protocol, 'orphan_documents'), $this->explain($protocol));
        self::assertNotContains(X::ZERO_PURCHASE, array_column((array) $protocol->get('orphans'), 'document_no'));
        $zero = $this->messages($protocol, 'zero_documents_without_entry');
        self::assertCount(1, $zero, $this->explain($protocol));
        self::assertStringContainsString(X::ZERO_PURCHASE, $zero[0]['text']);
        self::assertSame(1, $this->stepCount($protocol, 'link', 'zero_without_entry'));

        self::assertSame([], $this->documentMessages($protocol, 'other_item_review', X::ZERO_COMMITMENT), $this->explain($protocol));
        $item = $this->documentMessages($protocol, 'other_item_zero_amount', X::ZERO_COMMITMENT);
        self::assertCount(1, $item, $this->explain($protocol));
        self::assertSame('info', $item[0]['level'] ?? 'info');

        $again = $this->importer->run($this->supplierId, $this->userId, PohodaExport::open($dir), false);
        self::assertFalse($again->hasErrors(), $this->explain($again));
        self::assertSame(1, $this->rows('purchase_invoices', "vendor_invoice_number = 'D-" . X::ZERO_PURCHASE . "'"));
        self::assertSame([], $this->messages($again, 'orphan_documents'), $this->explain($again));
        self::assertSame(1, $this->stepCount($again, 'link', 'zero_without_entry'));
    }

    /** Rozvaha nesedí přesně o zůstatek 701: varování o neúplných počátečních stavech. */
    public function testIncompleteOpeningBalancesAreExplained(): void
    {
        [$protocol] = $this->import(static fn (string $dir) => X::withIncompleteOpening($dir), allowErrors: true);
        $warnings = $this->messages($protocol, 'opening_balances_incomplete');
        self::assertCount(1, $warnings, $this->explain($protocol));
        self::assertStringContainsString('účet 701 má zůstatek -5 000,00 Kč', $warnings[0]['text']);
        self::assertStringContainsString('PS jsou jen u účtů 211, 221, 411', $warnings[0]['text']);
        $reconciliation = (array) $protocol->get('reconciliation');
        self::assertFalse(self::check($reconciliation, 'balance_sheet_balanced'), 'K3 zůstává nesplněná.');
    }

    public function testConsistentConversionHasNoBankOrOpeningWarnings(): void
    {
        [$protocol] = $this->import(static fn (string $dir) => null);
        foreach (['opening_balances_incomplete', 'bank_balance_mismatch', 'bank_accounts_shared_analytic', 'foreign_negative_balance'] as $code) {
            self::assertSame([], $this->messages($protocol, $code), $code . ': ' . $this->explain($protocol));
        }
    }

    /** Pohyb s předkontací „Nevím": konečný stav výpisu nesedí se zůstatkem analytiky. */
    public function testBankStatementBalanceIsComparedWithLedger(): void
    {
        [$protocol] = $this->import(static fn (string $dir) => X::withBankMovementWithoutEntry($dir));
        $warnings = $this->messages($protocol, 'bank_balance_mismatch');
        self::assertCount(1, $warnings, $this->explain($protocol));
        self::assertStringContainsString('Bankovní účet BAN (analytika 221.001)', $warnings[0]['text']);
        self::assertSame(100255.0, (float) $warnings[0]['context']['statement_balance']);
        self::assertSame(100555.0, (float) $warnings[0]['context']['ledger_balance']);
        self::assertStringContainsString('rozdíl -300,00 Kč', $warnings[0]['text']);
    }

    /**
     * Uzávěrka analytiky na 702 ke dni výpisu (doklad ZAV z agendy, kterou převod nezná) se
     * nepřevede jako ruční zápis a nesoulad banky nevznikne.
     */
    public function testYearEndClosingOfBankAnalyticIsSkippedAndNotReportedAsMismatch(): void
    {
        [$protocol] = $this->import(static fn (string $dir) => X::withYearEndClosingOfBankAnalytic($dir), allowErrors: true);
        $closing = (int) $this->db->pdo()->query(
            "SELECT COUNT(*) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = {$this->supplierId} AND a.account_code LIKE '702%'"
        )->fetchColumn();
        self::assertSame(0, $closing, 'Uzávěrkový zápis na 702 se nepřebírá. ' . $this->explain($protocol));
        self::assertNotSame([], $this->messages($protocol, 'year_end_closing_skipped'), $this->explain($protocol));
        self::assertSame([], $this->messages($protocol, 'bank_balance_mismatch'), $this->explain($protocol));
    }

    public function testSharedAnalyticOfTwoBankAccountsIsReported(): void
    {
        [$protocol] = $this->import(static fn (string $dir) => X::withSharedAnalyticAccount($dir));
        $warnings = $this->messages($protocol, 'bank_accounts_shared_analytic');
        self::assertCount(1, $warnings, $this->explain($protocol));
        self::assertStringContainsString('BAN, ' . X::SHARED_ANALYTIC_ACCOUNT, $warnings[0]['text']);
        self::assertSame([], $this->messages($protocol, 'bank_balance_mismatch'), 'Sdílenou analytiku kontrola stavů nepočítá.');
    }

    public function testNegativeForeignBalanceAfterOpeningFromLedgerIsReported(): void
    {
        $this->db->pdo()->prepare("INSERT INTO exchange_rates (rate_date, currency_code, rate) VALUES (?, 'EUR', ?) ON DUPLICATE KEY UPDATE rate = VALUES(rate)")
            ->execute(['2025-12-31', 24.245]);
        [$protocol] = $this->import(static fn (string $dir) => X::withEurAccountOpeningFromLedger($dir), allowErrors: true);
        self::assertCount(1, $this->messages($protocol, 'foreign_opening_from_ledger'), $this->explain($protocol));
        $warnings = $this->messages($protocol, 'foreign_negative_balance');
        self::assertCount(1, $warnings, $this->explain($protocol));
        self::assertStringContainsString('výpis 000 k 2026-01-20 končí záporným zůstatkem -90,00 EUR', $warnings[0]['text']);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * @param callable(string):void $modify
     * @return array{0:ImportProtocol,1:string}
     */
    private function import(callable $modify, bool $allowErrors = false): array
    {
        $this->supplierId = $this->supplier();
        $dir = X::write($this->tmp);
        $modify($dir);
        $protocol = $this->importer->run($this->supplierId, $this->userId, PohodaExport::open($dir), false);
        if (!$allowErrors) {
            self::assertFalse($protocol->hasErrors(), $this->explain($protocol));
        }
        return [$protocol, $dir];
    }

    /** @return list<array<string,mixed>> */
    private function messages(ImportProtocol $protocol, string $code): array
    {
        $out = [];
        foreach ($protocol->toArray()['steps'] as $step) {
            foreach ($step['messages'] ?? [] as $m) {
                if ($m['code'] === $code) {
                    $out[] = $m;
                }
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function documentMessages(ImportProtocol $protocol, string $code, string $documentNo): array
    {
        return array_values(array_filter($this->messages($protocol, $code), static fn (array $m): bool => ($m['context']['document_no'] ?? '') === $documentNo));
    }

    private function stepCount(ImportProtocol $protocol, string $stepKey, string $name): int
    {
        foreach ($protocol->toArray()['steps'] as $step) {
            if ($step['key'] === $stepKey) {
                return (int) ($step['counts'][$name] ?? 0);
            }
        }
        return 0;
    }

    /** @param array<string,mixed> $reconciliation */
    private static function check(array $reconciliation, string $key): ?bool
    {
        foreach ((array) (($reconciliation[0] ?? $reconciliation)['checks'] ?? []) as $check) {
            if (($check['key'] ?? '') === $key) {
                return (bool) $check['ok'];
            }
        }
        return null;
    }

    private function rows(string $table, string $where): int
    {
        return (int) $this->db->pdo()->query("SELECT COUNT(*) FROM {$table} WHERE supplier_id = {$this->supplierId} AND {$where}")->fetchColumn();
    }

    private function supplier(): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, ic, dic, is_vat_payer, default_currency_id, default_vat_rate_id, accounting_mode)
             VALUES (?, "Účetní 12", "Brno", "60200", ?, "prevod@example.invalid", ?, ?, 1, ?, ?, "tax_evidence")'
        )->execute([X::NAME, $this->czId, X::ICO, 'CZ' . X::ICO, $this->anyCurrencyId, $this->vatRateId]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
             VALUES (?, 'CZK', 'CZK', 'Kč', 'Česká koruna', 'Czech Koruna', 2, 1, 1)"
        )->execute([$id]);
        $pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')->execute([(int) $pdo->lastInsertId(), $id]);
        return $id;
    }

    private function explain(ImportProtocol $protocol): string
    {
        return (string) json_encode(['steps' => $protocol->toArray()['steps'], 'reconciliation' => $protocol->get('reconciliation')], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
