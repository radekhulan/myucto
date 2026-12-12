<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Bank;

use MyInvoice\Service\Accounting\EntryForm\EntryFormService;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceRenumberService;
use MyInvoice\Service\Renumber\PaymentLineTexts;
use MyInvoice\Service\Renumber\PurchaseDocumentSeriesRenumberService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Hromadná bankovní úhrada v jednoduché formě zápisu nese číslo dokladu v textu řádku
 * („Úhrada FP …"). Přečíslování ho musí přepsat spolu s číslem dokladu, i když jeden
 * zápis hradí oba doklady, jejichž čísla se prohodí.
 */
#[Group('integration')]
final class RenumberPaymentLineTextTest extends BankPostingTestCase
{
    protected function tearDown(): void
    {
        EntryFormService::forgetShared($this->supplierId);
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        yield 'výchozí režim' => ['default'];
        yield 'režim řad' => ['series'];
    }

    #[DataProvider('modes')]
    public function testSwappedNumbersAreRewrittenInSharedPaymentLines(string $mode): void
    {
        [$first, $second, $entryId] = $this->sharedPaymentOfSwappedPair();

        if ($mode === 'default') {
            $this->container->get(PurchaseInvoiceRenumberService::class)
                ->renumber($this->supplierId, self::YEAR . '-06', $this->userId, 'issue');
        } else {
            $this->container->get(PurchaseDocumentSeriesRenumberService::class)
                ->renumber($this->supplierId, self::YEAR . '-06', ['period_to' => self::YEAR . '-06', 'date_basis' => 'issue'], $this->userId);
        }

        $numbers = $this->db->pdo()->query("SELECT id, varsymbol FROM purchase_invoices WHERE id IN ({$first}, {$second})")
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame('PF9906002', $numbers[$first]);
        self::assertSame('PF9906001', $numbers[$second]);
        $texts = $this->lineTexts($entryId);
        self::assertSame('Úhrada FP PF9906002', $texts['1000.00'] ?? null, 'Text úhrady nese nové číslo dokladu #' . $first);
        self::assertSame('Úhrada FP PF9906001', $texts['500.00'] ?? null, 'Text úhrady nese nové číslo dokladu #' . $second);
    }

    /** Číslo se přepisuje jen jako celé slovo a jen v úhradách přečíslovaného dokladu. */
    public function testOnlyWholeNumberOfOwnPaymentIsRewritten(): void
    {
        [$first, , $entryId] = $this->sharedPaymentOfSwappedPair();
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE journal_entry_lines SET line_text = 'Úhrada FP PF99060010' WHERE entry_id = ? AND ROUND(amount, 2) = 500.00")
            ->execute([$entryId]);

        $this->container->get(PaymentLineTexts::class)->rewrite($this->supplierId, 'purchase_invoice', [
            ['id' => $first, 'old' => 'PF9906001', 'new' => 'PF9906777'],
        ]);

        $texts = $this->lineTexts($entryId);
        self::assertSame('Úhrada FP PF9906777', $texts['1000.00'] ?? null);
        self::assertSame('Úhrada FP PF99060010', $texts['500.00'] ?? null, 'Delší číslo s týmž začátkem zůstává.');
    }

    /**
     * Vystavená zálohová faktura uhrazená hromadnou platbou a převedená na fakturu dostane
     * nové číslo i v textu řádku úhrady; text druhé faktury téže platby zůstane.
     */
    public function testIssuedTypeChangeRewritesPaymentLineText(): void
    {
        $pdo = $this->db->pdo();
        $this->singleEntryForm();
        $client = $this->client('Odběratel textu úhrad');
        $pdo->prepare("UPDATE supplier SET invoice_number_format = 'T{YYYY}{CCCC}', proforma_number_format = 'Z{YYYY}{CCCC}',
                              invoice_number_period = 'year' WHERE id = ?")->execute([$this->supplierId]);
        $proforma = $this->saleInvoice('Z20990007', $client, 300.00, 'proforma');
        $other = $this->saleInvoice('T20990001', $client, 200.00);
        $this->postPredpis('invoice', $other, '311', '602', 200.00);
        $txId = $this->transaction($this->statement(), 500.00, ['match_status' => 'manual']);
        $this->invoicePayment($proforma, $txId, 300.00);
        $this->invoicePayment($other, $txId, 200.00);
        $result = $this->service->handleTransaction($txId, $this->userId);
        self::assertSame('posted', $result['action'] ?? null, (string) json_encode($result));
        $entryId = (int) $result['entry_id'];
        self::assertSame('Úhrada FV Z20990007', $this->lineTexts($entryId)['300.00'] ?? null, 'Předpoklad: text nese číslo zálohy.');

        $vatRate = (int) $pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())
            ->createServerRequest('PUT', '/api/invoices/' . $proforma)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withQueryParams(['force' => '1'])
            ->withParsedBody([
                'invoice_type' => 'invoice', 'client_id' => $client, 'currency_id' => $this->currencyId,
                'issue_date' => self::YEAR . '-06-10', 'due_date' => self::YEAR . '-06-24', 'tax_date' => self::YEAR . '-06-10',
                'items' => [['description' => 'Položka', 'quantity' => 1, 'unit' => 'ks', 'unit_price_without_vat' => 300, 'vat_rate_id' => $vatRate]],
            ]);
        $response = ($this->container->get(\MyInvoice\Action\Invoice\UpdateInvoiceAction::class))($request, new \Slim\Psr7\Response(), ['id' => (string) $proforma]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $newNumber = (string) $pdo->query("SELECT varsymbol FROM invoices WHERE id = {$proforma}")->fetchColumn();
        self::assertSame('T20990002', $newNumber);
        $texts = $this->lineTexts($entryId);
        self::assertSame('Úhrada FV T20990002', $texts['300.00'] ?? null);
        self::assertSame('Úhrada FV T20990001', $texts['200.00'] ?? null);
    }

    private function singleEntryForm(): void
    {
        $this->db->pdo()->prepare('INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, ?, ?)
                       ON DUPLICATE KEY UPDATE entry_form = VALUES(entry_form)')
            ->execute([$this->supplierId, self::YEAR . '-01-01', 'single']);
        EntryFormService::forgetShared($this->supplierId);
    }

    /** @return array{int, int, int} [doklad s pozdějším datem, doklad s dřívějším datem, zápis úhrady] */
    private function sharedPaymentOfSwappedPair(): array
    {
        $pdo = $this->db->pdo();
        $this->singleEntryForm();
        $pdo->prepare("UPDATE supplier SET purchase_invoice_number_format = NULL, purchase_invoice_numbering = 'shared',
                              purchase_numbering_date_basis = 'issue' WHERE id = ?")->execute([$this->supplierId]);
        $vendor = $this->client('Dodavatel textu úhrad');
        $first = $this->purchaseInvoice('DOD-1', $vendor, 1000.00);
        $second = $this->purchaseInvoice('DOD-2', $vendor, 500.00);
        // Pozdější doklad má nižší číslo, přečíslování čísla prohodí.
        $pdo->prepare("UPDATE purchase_invoices SET varsymbol = 'PF9906001', issue_date = '2099-06-20' WHERE id = ?")->execute([$first]);
        $pdo->prepare("UPDATE purchase_invoices SET varsymbol = 'PF9906002', issue_date = '2099-06-05' WHERE id = ?")->execute([$second]);
        $this->postPredpis('purchase_invoice', $first, '518', '321', 1000.00);
        $this->postPredpis('purchase_invoice', $second, '518', '321', 500.00);
        $txId = $this->transaction($this->statement(), -1500.00, ['match_status' => 'manual']);
        $this->paymentMatch($txId, $first, 1000.00);
        $this->paymentMatch($txId, $second, 500.00);
        $entryId = (int) $this->service->postMatched($this->supplierId, $txId, $this->userId);
        $texts = $this->lineTexts($entryId);
        self::assertSame('Úhrada FP PF9906001', $texts['1000.00'] ?? null, 'Předpoklad: hromadná úhrada nese čísla dokladů.');
        return [$first, $second, $entryId];
    }

    /** @return array<string, string> částka => text řádku */
    private function lineTexts(int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT FORMAT(amount, 2, \'en_US\') AS a, line_text FROM journal_entry_lines WHERE entry_id = ? AND line_text IS NOT NULL'
        );
        $stmt->execute([$entryId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[str_replace(',', '', (string) $row['a'])] = (string) $row['line_text'];
        }
        return $out;
    }
}
