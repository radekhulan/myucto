<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Eet\EetPolicyDecision;
use MyInvoice\Service\Eet\EetPolicyInput;
use MyInvoice\Service\Eet\EetRecordingPolicy;
use MyInvoice\Service\Eet\EetSettingsService;
use MyInvoice\Service\Eet\EetValues;
use Psr\Clock\ClockInterface;

/**
 * Vydaná faktura uhrazená vystavením podle formy úhrady (`supplier.paid_on_issue_methods`).
 *
 * Totéž, co ruční „Uhradit" hned po vystavení: platba na zbývající částku se zdrojem
 * `mark_paid`, kterou jde stejně zrušit. Převod a inkaso mezi volby nepatří, u nich peníze
 * dorazí až na účet a doklad uzavírá bankovní párování.
 *
 * Firma s aktivní EET musí u hotovosti a karty na terminálu říct, jak platba proběhla.
 * Takový doklad zůstane neuhrazený a uzavře ho „Přijmout platbu"; samy se označí jen
 * platby, které evidenci nepodléhají (platební brána, dobírka).
 */
final class PaidOnIssueService
{
    /** @var list<string> */
    public const METHODS = ['card', 'card_online', 'cash', 'cash_on_delivery', 'offset', 'other'];

    /** Forma úhrady → [kanál, okolnosti] pro pravidla EET. Ostatní formy okolnosti neznají. */
    private const EET_CHANNELS = [
        'cash' => ['cash', 'unknown'],
        'card' => ['card_terminal', 'unknown'],
        'card_online' => ['card_online', 'remote'],
        'cash_on_delivery' => ['cash_on_delivery', 'remote'],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly InvoicePaymentService $payments,
        private readonly EetSettingsService $eetSettings,
        private readonly EetRecordingPolicy $eetPolicy,
        private readonly ActivityLogger $activity,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * Uložená hodnota sloupce na seznam pro API; neznámé formy vynechá.
     *
     * @return list<string>
     */
    public static function methods(mixed $stored): array
    {
        return array_values(array_intersect(self::METHODS, explode(',', (string) $stored)));
    }

    /** Měkká brána: chyba úhrady nesmí shodit vystavení, doklad jen zůstane neuhrazený. */
    public function maybePay(int $supplierId, int $invoiceId, ?int $userId, ?string $ip = null, ?string $userAgent = null): void
    {
        try {
            $this->pay($supplierId, $invoiceId, $userId, $ip, $userAgent);
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction() && TransactionFailure::aborted($e)) {
                throw $e;
            }
            $this->activity->log('invoice.paid_on_issue_failed', $userId, 'invoice', $invoiceId,
                ['error' => $e->getMessage()], $ip, $userAgent, $supplierId);
        }
    }

    private function pay(int $supplierId, int $invoiceId, ?int $userId, ?string $ip, ?string $userAgent): void
    {
        if (!$this->db->hasColumn('supplier', 'paid_on_issue_methods')) {
            return;
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.payment_method, i.issue_date, i.amount_to_pay - i.paid_total AS remaining, s.paid_on_issue_methods
               FROM invoices i
               JOIN supplier s ON s.id = i.supplier_id
              WHERE i.supplier_id = ? AND i.id = ? AND i.invoice_type = 'invoice' AND i.status = 'issued'"
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $invoice = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($invoice === false
            || (float) $invoice['remaining'] <= 0
            || !in_array($invoice['payment_method'], self::methods($invoice['paid_on_issue_methods']), true)
            || !$this->allowedByEet($supplierId, (string) $invoice['payment_method'])
        ) {
            return;
        }

        $this->payments->recordPayment($invoiceId, (float) $invoice['remaining'], (string) $invoice['issue_date'], [
            'source' => 'mark_paid',
            'created_by' => $userId,
        ]);
        $this->activity->log('invoice.paid', $userId, 'invoice', $invoiceId,
            ['paid_at' => $invoice['issue_date'], 'trigger' => 'paid_on_issue'], $ip, $userAgent, $supplierId);
    }

    private function allowedByEet(int $supplierId, string $paymentMethod): bool
    {
        [$channel, $context] = self::EET_CHANNELS[$paymentMethod] ?? ['other', 'unknown'];
        $decision = $this->eetPolicy->evaluate(new EetPolicyInput(
            $this->eetSettings->get($supplierId), EetValues::local($this->clock->now()), $channel, $context,
            origin: 'invoice_payment',
        ));

        return in_array($decision->decision, [EetPolicyDecision::INACTIVE, EetPolicyDecision::NOT_SUBJECT], true);
    }
}
