<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Service\Bank\Match\MatchSuggestionException;
use MyInvoice\Service\Bank\Match\MatchSuggestionService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Dvě stejně vysoké platby navrhují tutéž fakturu: druhé potvrzení ji nesmí uhradit znovu. */
#[Group('integration')]
final class StaleMatchSuggestionTest extends BankPostingTestCase
{
    public function testSecondPaymentCannotBeAcceptedForInvoicePaidByTheFirst(): void
    {
        $pdo = $this->db->pdo();
        $vendor = $this->client('Reklama');
        $first = $this->purchaseInvoice('PF-373-1', $vendor, 373.00);
        $second = $this->purchaseInvoice('PF-373-2', $vendor, 373.00);
        $statement = $this->statement();
        $candidate = static fn (int $id): array => ['type' => 'purchase_invoice', 'purchase_invoice_id' => $id, 'score' => 0.35,
            'signals' => ['amount_remaining' => 0.3], 'flags' => [], 'display' => ['amount' => 373.0, 'currency' => 'CZK']];
        // accept() otevírá vlastní transakci, kterou test v transakci vnořit nemůže.
        $service = $this->container->get(MatchSuggestionService::class);
        $apply = new \ReflectionMethod($service, 'applyCandidate');
        $accept = fn (int $tx, int $purchase): array => $apply->invoke($service, $this->supplierId,
            ['supplier_id' => $this->supplierId, 'currency' => 'CZK'] + $pdo->query('SELECT * FROM bank_transactions WHERE id = ' . $tx)->fetch(\PDO::FETCH_ASSOC),
            $candidate($purchase), $this->userId, true);
        $matches = static fn (int $purchase): int => (int) $pdo->query('SELECT COUNT(*) FROM payment_matches WHERE purchase_invoice_id = ' . $purchase)->fetchColumn();
        $tx1 = $this->transaction($statement, -373.00);
        $tx2 = $this->transaction($statement, -373.00);

        self::assertTrue($accept($tx1, $first)['matched']);
        try {
            $accept($tx2, $first);
            self::fail('Fakturu uhrazenou první platbou nejde uhradit podruhé.');
        } catch (MatchSuggestionException $e) {
            self::assertSame(['candidate_stale', 409], [$e->errorCode, $e->httpStatus]);
        }
        self::assertSame(1, $matches($first));
        self::assertTrue($accept($tx2, $second)['matched']);
        self::assertSame(1, $matches($second));
    }
}
