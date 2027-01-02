<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Service\Integration\InvoiceWebhookEvents;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Accounting\DocumentAutoPoster;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Mail\InvoiceEmailVarsBuilder;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Mail\RecipientResolver;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Pdf\PdfArchiveService;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Service\Stock\StockIssueService;
use MyInvoice\Service\Validation\InvoiceAmountPolicy;

/**
 * Po schválení výkazu klientem (nebo manuálním přepnutí na 'approved'):
 *  1. Pokud je faktura draft → vystaví ji (varsymbol + snapshots + status='issued')
 *  2. Vyrenderuje PDF
 *  3. Pošle email se standardní šablonou invoice_send na příjemce z resolveRecipients()
 *  4. Status posune na 'sent'
 *  5. Loguje invoice.issued (jen pokud byla draft) + invoice.sent
 *
 * Vrací sumář pro audit/payload caller akcí.
 *
 * @phpstan-type Result array{issued: bool, sent_to: list<string>, varsymbol: string|null}
 */
final class AutoIssueAndSendService
{
    public function __construct(
        private readonly InvoiceRepository $repo,
        private readonly Connection $db,
        private readonly VarsymbolGenerator $varsymbol,
        private readonly SnapshotBuilder $snapshots,
        private readonly InvoicePdfRenderer $renderer,
        private readonly Mailer $mailer,
        private readonly InvoiceEmailVarsBuilder $varsBuilder,
        private readonly ActivityLogger $logger,
        private readonly StatsRecomputer $stats,
        private readonly PdfArchiveService $pdfArchive,
        private readonly RecipientResolver $recipients,
        private readonly StockIssueService $stockIssue,
        private readonly DocumentAutoPoster $autoPoster,
        private readonly ClientRepository $clients,
        private readonly InvoicePaymentService $payments,
        private readonly \MyInvoice\Service\WorkReport\WorkReportBillingService $billing,
        private readonly InvoiceIssueTaxGate $taxGate,
        private readonly CreditNoteLimit $creditNoteLimit,
        private readonly \MyInvoice\Service\Bank\IssuedBankRematch $bankRematch,
        private readonly \MyInvoice\Service\Accounting\AssetSale\InvoiceAssetSaleService $assetSale,
    ) {}

    /**
     * @param int      $invoiceId
     * @param ?int     $userId   user, který akci spustil (může být null pro public approval)
     * @param bool     $userIsIssuer false = $userId je jen auditní (pravidelná fakturace z cronu
     *                 dosazuje autora šablony); doklad pak vystavitele nemá ({@see InvoiceIssuer})
     * @param string   $ip       IP pro audit log
     * @param string   $ua       User-Agent pro audit log
     * @return array{issued: bool, sent_to: list<string>, varsymbol: string|null}
     */
    public function run(int $invoiceId, ?int $userId, string $ip, string $ua, bool $userIsIssuer = true): array
    {
        $invoice = $this->repo->find($invoiceId);
        if ($invoice === null) {
            throw new \RuntimeException("Invoice #$invoiceId not found");
        }

        $issued = false;
        // 1. Vystavit pokud draft
        if ($invoice['status'] === 'draft') {
            $this->billing->assertCurrent($invoiceId, (int) $invoice['supplier_id']);
            if (InvoiceAmountPolicy::hasMissingManualPrice((array) ($invoice['items'] ?? []))) {
                throw new \DomainException(InvoiceAmountPolicy::MANUAL_PRICE_MISSING_MESSAGE);
            }
            $zeroInvoice = InvoiceAmountPolicy::isZeroInvoice($invoice)
                && ($invoice['approval_status'] ?? null) === 'approved';
            if (
                InvoiceAmountPolicy::requiresPositiveDraftAmountToPay(
                    (string) ($invoice['invoice_type'] ?? 'invoice'),
                    InvoiceAmountPolicy::advanceLinkId($invoice),
                )
                && !InvoiceAmountPolicy::hasPositiveAmountToPay($invoice)
                && !(InvoiceAmountPolicy::isAllowedRefundInvoice($invoice)
                    && $this->repo->refundInvoicesEnabled((int) $invoice['supplier_id']))
                && !$zeroInvoice
            ) {
                throw new \DomainException(InvoiceAmountPolicy::NON_POSITIVE_DRAFT_MESSAGE);
            }
            if (($rejected = $this->taxGate->simplifiedOnlyClientRejection($invoice)
                ?? $this->taxGate->simplifiedInvoiceRejection($invoice)) !== null) {
                throw new \DomainException($rejected['message']);
            }
            // VS + snapshoty — pokud už nebyly alokované předem (request-approval flow),
            // alokuj teď.
            $invoice = $this->allocateVarsymbolAndSnapshots($invoiceId);
            $supplierId = (int) $invoice['supplier_id'];
            $stockEnabled = $this->stockIssue->isStockEnabled($supplierId);
            $pdo = $this->db->pdo();
            $ownTransaction = $stockEnabled || !$pdo->inTransaction();
            if ($stockEnabled && $ownTransaction) $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            if ($ownTransaction) $pdo->beginTransaction();
            try {
                $billingLock = $pdo->prepare('SELECT amount_to_pay FROM invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
                $billingLock->execute([$supplierId, $invoiceId]);
                $lockedAmount = $billingLock->fetchColumn();
                if ($lockedAmount === false || (float) $lockedAmount !== (float) $invoice['amount_to_pay']) {
                    throw new \DomainException('Částka se změnila. Načtěte fakturu znovu.');
                }
                // Stejně jako ruční vystavení (IssueInvoiceAction): hned po zámku dobropisu.
                if (($invoice['invoice_type'] ?? '') === 'credit_note'
                    && ($rejected = $this->creditNoteLimit->rejection($supplierId, $invoiceId)) !== null) {
                    throw new \DomainException($rejected['message']);
                }
                $this->billing->assertCurrent($invoiceId, $supplierId);
                $issue = $pdo->prepare(
                    'UPDATE invoices SET status = "issued" WHERE id = ? AND status = "draft"'
                );
                $issue->execute([$invoiceId]);
                if ($issue->rowCount() === 0) {
                    throw new \RuntimeException('Faktura byla mezitím změněna.');
                }
                InvoiceWebhookEvents::publish($pdo, $invoiceId, InvoiceWebhookEvents::ISSUED);
                // I dříve otevřený koncept může mít platby; PDF/statistiky obnoví stávající tok po commitu.
                $this->payments->recompute($invoiceId, refreshOutputs: false);
                if ($zeroInvoice) $this->payments->setSettledStatus($invoiceId, $supplierId, (string) $invoice['issue_date'], null);
                InvoiceIssuer::record($pdo, $invoiceId, $userIsIssuer ? $userId : null);
                if ($stockEnabled) $this->stockIssue->issueForInvoice($supplierId, $invoice, $userId);
                $this->clients->markAsCustomer((int) $invoice['client_id'], $supplierId);
                if ($ownTransaction) $pdo->commit();
            } catch (\Throwable $e) {
                // Typicky StockException insufficient_stock — rollback nechá
                // fakturu v draftu, chybu si ošetří volající (approval flow /
                // RecurringInvoiceGenerator).
                if ($pdo->inTransaction()) {
                    if ($ownTransaction) $pdo->rollBack();
                }
                throw $e;
            }
            $issued = true;
            $this->logger->log('invoice.issued', $userId, 'invoice', $invoiceId, [
                'varsymbol'   => $invoice['varsymbol'],
                'auto_reason' => 'work_report_approved',
            ], $ip, $ua);
            // Re-invalidate i po flipu na 'issued' — kdyby si někdo mezi alokací VS
            // a tímto blokem vyrenderoval Faktura-VS.pdf jako draft (bez "issued"
            // metadat), nahradíme ho čerstvým renderem.
            $this->renderer->invalidate($invoiceId, 'invalidate_issue');

            // Auto-post hook (A2) — stejný kontrakt jako IssueInvoiceAction: automaticky
            // vystavená faktura musí být zaúčtovaná stejně jako ta z UI. Chyba se jen
            // zaloguje (DocumentAutoPoster ji spolkne), odeslání emailu tím neblokujeme.
            $this->autoPoster->maybeAutoPost($supplierId, 'invoice', $invoiceId, $userId, $ip, $ua);
            $this->bankRematch->afterIssued($supplierId, [$invoiceId], $userId);
            // Prodej majetku jako při ručním vystavení. Neuzavřenou kartu hlásí audit a detail faktury.
            $this->assetSale->applyForIssuedInvoice($supplierId, $invoiceId, ['user_id' => $userId, 'ip' => $ip, 'user_agent' => $ua]);
            // Cache statistik až za zaúčtováním; její chyba vystavení ani odeslání neshodí.
            $this->stats->recomputeAfterCommit($invoiceId);

            $invoice = $this->repo->find($invoiceId);
        }

        // 2. PDF
        $pdfPath = $this->renderer->render($invoiceId, false, $userId);

        // 3. Příjemci — jednotný resolver (#86), účel `documents`, včetně kopie
        //    dodavateli (supplier.self_copy / cfg smtp.cc_supplier_on_send).
        $r = $this->recipients->resolve(RecipientResolver::TYPE_DOCUMENTS, $invoice);
        $to = $r['to'];
        $bcc = $r['bcc'];
        $cc = $r['cc'];

        if (empty($to)) {
            // Faktura je vystavená, ale nemá komu poslat — vrátit info, caller rozhodne co dál
            return ['issued' => $issued, 'sent_to' => [], 'varsymbol' => $invoice['varsymbol'] ?? null];
        }

        $locale = (string) ($invoice['language'] ?? 'cs');
        $vars = $this->varsBuilder->build($invoice, false, $locale);

        try {
            $this->mailer->sendTemplate(
                'invoice_send',
                $locale,
                $to,
                $vars,
                null,
                $cc,
                $bcc,
                [$this->varsBuilder->pdfAttachment($invoice, $pdfPath)],
                $userId,
                templateSupplierId: (int) $invoice['supplier_id'],
            );
        } catch (\Throwable $e) {
            // Auto-send po schválení výkazu — selhání zalogujeme do přehledu e-mailů
            // a propustíme dál (caller v approval flow si ho ošetří).
            $this->logger->log('invoice.send_failed', $userId, 'invoice', $invoiceId, [
                'to' => $to, 'cc' => $cc,
                'auto_reason' => 'work_report_approved',
                'error' => mb_substr($e->getMessage(), 0, 500),
            ], $ip, $ua);
            throw $e;
        }

        $newStatus = $invoice['status'] === 'issued' ? 'sent' : $invoice['status'];
        $this->db->pdo()->prepare('UPDATE invoices SET status = ?, sent_at = NOW() WHERE id = ?')
            ->execute([$newStatus, $invoiceId]);

        // Archivuj kopii PDF jako 'sent' verzi — viz SendEmailAction
        $sentToAll = array_values(array_unique(array_merge($to, $cc, $bcc)));
        $archiveId = $this->pdfArchive->archiveCopy($invoiceId, $pdfPath, 'sent', wasSent: true, sentTo: $sentToAll);

        $this->logger->log('invoice.sent', $userId, 'invoice', $invoiceId, [
            'to' => $to, 'cc' => $cc, 'bcc' => $bcc,
            'resolved_recipients' => $r['resolved'],
            'pdf_path' => basename($pdfPath),
            'pdf_archive_id' => $archiveId,
            'auto_reason' => 'work_report_approved',
        ], $ip, $ua);

        return ['issued' => $issued, 'sent_to' => $to, 'varsymbol' => $invoice['varsymbol'] ?? null];
    }

    /**
     * Alokuje varsymbol + zafixuje supplier/client/bank snapshoty na faktuře, pokud
     * ještě neexistují. Status zůstává 'draft'.
     *
     * Volá se ze dvou míst:
     *  - RequestApprovalAction: před odesláním žádosti o schválení, aby Vykaz-XYZ.pdf
     *    obsahoval reálný varsymbol (ne "draft-NN") a aby snapshoty odpovídaly stavu
     *    v okamžiku, kdy klient schvaluje (kdyby se mezitím editoval supplier/klient).
     *  - run() (níže): pokud schválení proběhlo bez prior request-approval (např.
     *    admin manuálně klikl "Schváleno"), alokuj teď.
     *
     * Idempotentní: pokud má faktura už VS, vrátí ji beze změny.
     *
     * @return array  čerstvá faktura (post-alokace)
     */
    public function allocateVarsymbolAndSnapshots(int $invoiceId): array
    {
        $invoice = $this->repo->find($invoiceId);
        if ($invoice === null) {
            throw new \RuntimeException("Invoice #$invoiceId not found");
        }
        if (!empty($invoice['varsymbol'])) {
            return $invoice;
        }
        if ($invoice['status'] !== 'draft') {
            // Non-draft bez VS by neměl existovat; nic nealokujeme, vrať jak je.
            return $invoice;
        }

        $issueDate  = new \DateTimeImmutable($invoice['issue_date']);
        $supplierId = (int) $invoice['supplier_id'];
        $snapshots  = $this->snapshots->build(
            (int) $invoice['client_id'],
            (int) $invoice['currency_id'],
            $supplierId,
            isset($invoice['branding_profile_id']) ? (int) $invoice['branding_profile_id'] : null,
            (string) (($invoice['tax_date'] ?? null) ?: $invoice['issue_date']),
        );

        // Číslo se přiděluje ve stejné transakci, která ho zapíše na koncept. Když zápis
        // neprojde (koncept mezitím vystavil nebo očísloval někdo jiný), rollback vrátí
        // číslo do řady. Běží-li už transakce volajícího, vrací ho releaseIfLatest().
        $pdo = $this->db->pdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            // Viz NumberSeriesGapGuard: zámek počítadla pod REPEATABLE READ by po
            // souběžném vystavení skončil chybou 1020.
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
        }
        try {
            [$varsymbol, $usedSeriesId] = $this->varsymbol->nextForInvoice($supplierId, $invoice, $issueDate);
            $stmt = $pdo->prepare(
                'UPDATE invoices SET
                    varsymbol         = ?,
                    client_snapshot   = ?,
                    supplier_snapshot = ?,
                    bank_snapshot     = ?
                 WHERE id = ? AND status = "draft" AND varsymbol IS NULL'
            );
            $stmt->execute([
                $varsymbol,
                json_encode($snapshots['client'],   JSON_UNESCAPED_UNICODE),
                json_encode($snapshots['supplier'], JSON_UNESCAPED_UNICODE),
                $snapshots['bank'] !== null ? json_encode($snapshots['bank'], JSON_UNESCAPED_UNICODE) : null,
                $invoiceId,
            ]);
            if ($stmt->rowCount() === 0) {
                if ($ownTransaction) {
                    $pdo->rollBack();
                } else {
                    $this->varsymbol->releaseIfLatest(
                        $supplierId,
                        VarsymbolGenerator::seriesTypeFor($invoice),
                        $varsymbol,
                        $issueDate,
                        (int) $invoice['client_id'],
                        (int) ($invoice['revenue_category_id'] ?? 0),
                        $usedSeriesId,
                    );
                }
                return $this->repo->find($invoiceId) ?? $invoice;
            }
            $this->varsymbol->recordSeries($invoiceId, $invoice, $usedSeriesId);
            if ($ownTransaction) $pdo->commit();
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        // Cache invalidace: dosavadní pdf_path mířil na "Faktura-draft-NN.pdf",
        // nový cachePath bude "Faktura-VS.pdf". Stará kopie je jen draft preview
        // (žádný odeslaný doklad) — smaž ji bez archive entry, ať historie
        // neobsahuje šum.
        $this->renderer->invalidate($invoiceId, 'invalidate_allocate', archive: false);

        return $this->repo->find($invoiceId);
    }
}
