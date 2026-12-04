<?php

declare(strict_types=1);

namespace MyInvoice\Service\Document;

use DateTimeImmutable;
use MyInvoice\Repository\ClientDocumentCollectionRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Mail\SupplierEmailContext;
use MyInvoice\Service\Tenant\TenantUrlResolver;
use RuntimeException;
use Throwable;

final class ClientDocumentCollectionSchedule
{
    public function __construct(
        private readonly ClientDocumentCollectionRepository $collections,
        private readonly Mailer $mailer,
        private readonly SupplierEmailContext $supplierContext,
        private readonly TenantUrlResolver $tenantUrls,
        private readonly ActivityLogger $logger,
    ) {}

    /** @return array{periods_created:int,candidates:int,sent:int,errors:int} */
    public function run(DateTimeImmutable $today, bool $dryRun): array
    {
        $report = [
            'periods_created' => $dryRun ? 0 : $this->collections->createDue($today),
            'candidates' => 0,
            'sent' => 0,
            'errors' => 0,
        ];
        $day = $today->format('Y-m-d');
        $cutoff = $today->modify('-7 days')->format('Y-m-d H:i:s');
        $candidates = $this->collections->reminderCandidates($day, $cutoff);
        $report['candidates'] = count($candidates);
        if ($dryRun || $candidates === []) return $report;

        $suppliers = array_values(array_unique(array_map('intval', array_column($candidates, 'supplier_id'))));
        $recipients = $this->collections->reminderRecipients($suppliers);
        foreach ($candidates as $candidate) {
            $supplierId = (int) $candidate['supplier_id'];
            $id = (int) $candidate['id'];
            $to = $recipients[$supplierId] ?? [];
            if ($to === [] || !$this->collections->claimReminder($supplierId, $id, $day, $cutoff)) continue;

            foreach ($to as $email) {
                try {
                    $this->send($candidate, $supplierId, $id, $email);
                    $report['sent']++;
                } catch (Throwable $e) {
                    $report['errors']++;
                    $this->logger->log('client_document_collection.reminder_failed', null, 'client_document_collection', $id, [
                        'error' => mb_substr($e->getMessage(), 0, 500),
                    ], null, null, $supplierId);
                }
            }
        }
        return $report;
    }

    private function send(array $candidate, int $supplierId, int $id, string $email): void
    {
        $supplier = $this->supplierContext->forSupplier($supplierId);
        if ($supplier === null) throw new RuntimeException('Firma pro upomínku podkladů už není dostupná.');
        $from = new DateTimeImmutable((string) $candidate['period_start']);
        $to = new DateTimeImmutable((string) $candidate['period_end']);
        $this->mailer->sendTemplate('document_request_reminder', 'cs', [$email], [
            'supplier' => $supplier,
            'supplier_name' => $supplier['display_name'] ?: $supplier['company_name'],
            'description' => 'Podklady za období ' . $from->format('j. n. Y') . ' – ' . $to->format('j. n. Y'),
            'amount' => null,
            'deadline' => $candidate['due_date'],
            'requested_days_ago' => $to->modify('+1 day')->diff(new DateTimeImmutable('today'))->days,
            'portal_link' => $this->tenantUrls->forSupplier($supplierId, 'portal', '/documents/collection?period=' . $id),
        ], subjectOverride: 'MyÚčto – připomenutí předání podkladů', templateSupplierId: $supplierId);
    }
}
