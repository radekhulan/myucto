<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Service\Integration\InvoiceWebhookEvents;
use MyInvoice\Http\GuardsDocumentLock;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\WorkReportRepository;
use MyInvoice\Service\Accounting\AssetSale\InvoiceAssetSaleService;
use MyInvoice\Service\Accounting\Cash\CashSettlementService;
use MyInvoice\Service\Accounting\DocumentAutoPoster;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Invoice\AdvanceCycleLock;
use MyInvoice\Service\Invoice\CalendarInstalmentService;
use MyInvoice\Service\Invoice\InvoiceCalendar;
use MyInvoice\Service\Invoice\InvoiceIssuer;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\Invoice\SnapshotBuilder;
use MyInvoice\Service\Invoice\VarsymbolGenerator;
use MyInvoice\Service\NumberSeries\NumberSeriesException;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Invoice\InvoiceIssueTaxGate;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockIssueService;
use MyInvoice\Service\Validation\InvoiceAmountPolicy;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use MyInvoice\Support\Sql\AdvanceDrawSql;

/**
 * Přechod draft → issued:
 *  1. Vygeneruje varsymbol (atomicky)
 *  2. Zapíše snapshots (client, supplier, bank)
 *  3. Status = issued
 *
 * Po issued už faktura nelze editovat — jen storno/dobropis/mark-paid.
 */
final class IssueInvoiceAction
{
    use HandlesVarsymbolDuplicate;
    use GuardsDocumentLock;

    public const CASH_SETTLEMENT_EET_DEVICE_ID = 'invoice.cash_settlement_eet_device_id';

    public function __construct(
        private readonly InvoiceRepository $repo,
        private readonly Connection $db,
        private readonly VarsymbolGenerator $varsymbol,
        private readonly SnapshotBuilder $snapshots,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly StatsRecomputer $stats,
        private readonly WorkReportRepository $workReports,
        // § 31/31a — rozpis plateb kalendáře; bez něj kalendář není daňovým dokladem.
        private readonly \MyInvoice\Repository\PaymentScheduleRepository $paymentSchedule,
        private readonly CalendarInstalmentService $calendarInstalments,
        private readonly InvoicePdfRenderer $pdfRenderer,
        private readonly DocumentLockService $locks,
        private readonly StockIssueService $stockIssue,
        private readonly DocumentAutoPoster $autoPoster,
        private readonly AdvanceCycleLock $cycleLock,
        private readonly InvoiceAssetSaleService $assetSale,
        private readonly CashSettlementService $cashSettlement,
        private readonly InvoiceIssueTaxGate $taxGate,
        private readonly ClientRepository $clients,
        private readonly \MyInvoice\Service\Invoice\CreditNoteOffsetService $creditNoteOffsets,
        private readonly \MyInvoice\Service\Invoice\InvoicePaymentService $payments,
        private readonly \MyInvoice\Service\WorkReport\WorkReportBillingService $billing,
        private readonly \MyInvoice\Service\Invoice\InvoiceOtherItemLinkService $otherItemLink,
        private readonly \MyInvoice\Service\Invoice\CreditNoteLimit $creditNoteLimit,
        private readonly \MyInvoice\Service\Bank\IssuedBankRematch $bankRematch,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $invoice = $this->repo->find($id);
        if (SupplierGuard::owns($request, $invoice) && ($invoice['invoice_type'] ?? '') === 'tax_document') {
            $proformaId = !empty($invoice['parent_invoice_id']) ? (int) $invoice['parent_invoice_id'] : 0;
            if ($proformaId === 0) {
                $payment = $this->db->pdo()->prepare(
                    'SELECT invoice_id FROM invoice_payments WHERE tax_document_invoice_id = ? LIMIT 1'
                );
                $payment->execute([$id]);
                $proformaId = (int) ($payment->fetchColumn() ?: 0);
            }
            if ($proformaId > 0) {
                return $this->cycleLock->synchronized(
                    $proformaId,
                    fn (): Response => $this->invokeUnlocked($request, $response, $args),
                );
            }
        }

        return $this->invokeUnlocked($request, $response, $args);
    }

    private function invokeUnlocked(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $invoice = $this->repo->find($id);
        if (!SupplierGuard::owns($request, $invoice)) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }
        if ($invoice['status'] !== 'draft') {
            return Json::error($response, 'not_draft', 'Lze vystavit jen draft fakturu.', 409);
        }

        try {
            $this->billing->assertCurrent($id, (int) $invoice['supplier_id']);
        } catch (\MyInvoice\Service\WorkReport\WorkReportBillingConflict $e) {
            return Json::error($response, 'billing_stale', $e->getMessage(), 409);
        }

        // Zámek dokladu (Epic F6, H1): issue přiděluje varsymbol/číslo řady k issue/tax
        // date — datum v uzavřeném období nesmí projít (client 403, účetní 409, admin force).
        if ($deny = $this->denyIfLocked($request, $response, $this->locks->forInvoice($invoice), 'invoice', $id)) {
            return $deny;
        }
        // Textové řádky (InvoiceItemKind::TEXT) nejsou plnění: doklad jen z nich se nevystaví.
        if (!InvoiceItemKind::hasAmountLine((array) $invoice['items'])) {
            return Json::error($response, 'no_items', 'Faktura musí obsahovat alespoň jednu položku.', 422);
        }
        if (InvoiceAmountPolicy::hasMissingManualPrice((array) $invoice['items'])) {
            return Json::error($response, 'manual_price_missing', InvoiceAmountPolicy::MANUAL_PRICE_MISSING_MESSAGE, 422);
        }
        $zeroInvoice = InvoiceAmountPolicy::isZeroInvoice($invoice);
        if ($zeroInvoice && (((array) $request->getParsedBody())['confirm_zero_invoice'] ?? false) !== true) {
            return Json::error($response, 'zero_invoice_confirmation_required', InvoiceAmountPolicy::ZERO_CONFIRMATION_MESSAGE, 409);
        }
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
            return Json::error($response, 'invalid_amount', InvoiceAmountPolicy::NON_POSITIVE_DRAFT_MESSAGE, 409);
        }
        // Pozastávka (migrace 2409) musí nechat kladnou část k úhradě „nyní". Koncept ji smí
        // mít dočasně vyšší (položky se doplňují postupně), vystavit se tak ale nedá.
        if (\MyInvoice\Service\Invoice\InvoiceRetention::has($invoice)
            && ($violation = \MyInvoice\Service\Invoice\InvoiceRetention::amountViolation(
                \MyInvoice\Service\Invoice\InvoiceRetention::amount($invoice),
                (float) $invoice['amount_to_pay'],
            )) !== null) {
            return Json::error($response, 'retention_invalid', $violation, 422);
        }
        if ($invoice['invoice_type'] === 'cancellation') {
            return Json::error($response, 'invalid_type', 'Storno nedostává varsymbol.', 422);
        }
        // Daňový doklad k přijaté platbě nelze vystavit, když už k proformě existuje
        // (nestornovaný) finál — jeho § 37a odpočty jsou zafixované a stejná úplata
        // by se zdanila podruhé. Draft DD smaž, nebo nejdřív stornuj finál.
        if ($invoice['invoice_type'] === 'tax_document' && (int) ($invoice['parent_invoice_id'] ?? 0) > 0) {
            $fin = $this->db->pdo()->prepare(
                'SELECT 1 FROM (' . AdvanceDrawSql::finalIds('?', '?') . ") fx
                   JOIN invoices i ON i.id = fx.id
                  WHERE i.status <> 'cancelled'
                  LIMIT 1"
            );
            $supplierId = (int) $invoice['supplier_id'];
            $proformaId = (int) $invoice['parent_invoice_id'];
            $fin->execute([$supplierId, $proformaId, $proformaId, $supplierId]);
            if ($fin->fetchColumn() !== false) {
                return Json::error(
                    $response,
                    'final_exists',
                    'K zálohové faktuře už existuje finální doklad — daňový doklad k platbě by úplatu zdanil podruhé. Smaž tento koncept.',
                    409,
                );
            }
        }

        // § 29 odst. 2 ZDPH — doklad v režimu přenesené daňové povinnosti musí nést DIČ
        // odběratele. Blokuje se až TADY, při vystavení: koncept smí být neúplný, vystavený
        // daňový doklad ne.
        //
        // Dosud se na to jen upozorňovalo ve výkazu, tedy AŽ PO odeslání dokladu. A v KH
        // takový řádek vůbec nevznikne (`cleanDic() === ''` ho vyřadí), takže plnění z KH
        // tiše vypadne a nesedí na přiznání — varování v tu chvíli přichází pozdě, doklad
        // je u odběratele.
        if (($rejected = $this->taxGate->reverseChargeRejection($invoice)) !== null) {
            return Json::error($response, $rejected['code'], $rejected['message'], $rejected['status']);
        }

        // § 31 / § 31a ZDPH — kalendář je daňovým dokladem jen tehdy, obsahuje-li ROZPIS
        // PLATEB na předem stanovené období. Bez rozpisu nejde o daňový doklad a odběratel
        // z něj nemůže uplatnit odpočet — vystavit ho prázdný je horší než ho nevystavit,
        // protože obě strany se pak spoléhají na doklad, který jím není.
        //
        // Součet rozpisu musí sedět na celkovou částku: rozejde-li se, není z čeho určit,
        // kolik vlastně bylo sjednáno.
        if (($invoice['invoice_type'] ?? '') === InvoiceCalendar::LEGACY) {
            return Json::error(
                $response,
                'calendar_type_required',
                'Vyberte typ dokladu: splátkový kalendář (§ 31 ZDPH, nájem), nebo platební kalendář (§ 31a ZDPH, zálohy).',
                422,
            );
        }
        if (InvoiceCalendar::isCalendar($invoice['invoice_type'] ?? null)
            && ($rejected = $this->calendarInstalments->issueRejection($invoice)) !== null) {
            return Json::error($response, $rejected['code'], $rejected['message'], 422);
        }

        // Drobný zákazník bez adresy (#310): jen zjednodušený doklad a jen do limitu § 30.
        // Před obecnou kontrolou limitu, ať odmítnutí nabídne doplnění karty.
        if (($rejected = $this->taxGate->simplifiedOnlyClientRejection($invoice)) !== null) {
            return Json::error($response, $rejected['code'], $rejected['message'], $rejected['status']);
        }

        // Koncový zákazník bez údajů smí být odběratelem jen zjednodušeného dokladu (§ 30).
        // Běžný daňový doklad musí nést jméno a adresu odběratele (§ 29 odst. 1 písm. c).
        if (($rejected = $this->taxGate->walkInRejection($invoice)) !== null) {
            return Json::error($response, $rejected['code'], $rejected['message'], $rejected['status']);
        }

        // § 30 odst. 1 a 2 ZDPH — zjednodušený daňový doklad. Blokuje se stejně jako
        // § 29 až TADY: koncept smí být rozpracovaný, vystavený doklad ne.
        //
        // Výjimky nejsou formalita. U dodání do JČS a u přenesené daňové povinnosti
        // odběratel své identifikační údaje na dokladu POTŘEBUJE — bez nich se plnění
        // nedá vykázat v souhrnném ani kontrolním hlášení, takže špatně zvolený
        // zjednodušený doklad rozbije výkazy, ne jen náležitosti dokladu.
        if (($rejected = $this->taxGate->simplifiedInvoiceRejection($invoice)) !== null) {
            return Json::error($response, $rejected['code'], $rejected['message'], $rejected['status']);
        }

        // Pokud projekt vyžaduje schválení výkazu A faktura má výkaz, musí být approved.
        // Faktury bez výkazu (např. fixní paušál) lze vystavit i u projektu s requires_approval.
        if (!empty($invoice['project_requires_approval'])
            && ($invoice['approval_status'] ?? 'none') !== 'approved'
            && $this->workReports->findByInvoice($id, (int) $invoice['supplier_id']) !== null
        ) {
            return Json::error(
                $response,
                'approval_required',
                'Tato zakázka vyžaduje schválení výkazu zákazníkem před vystavením faktury.',
                409,
            );
        }

        $issueDate = new \DateTimeImmutable($invoice['issue_date']);

        $supplierId = (int) $invoice['supplier_id'];

        // Rozhodné datum dokladu pro plátcovství DPH: DUZP (tax_date), jinak issue_date.
        // U dobropisu se tax_date při vystavení přepisuje datem doručení (§ 42 odst. 3,
        // UPDATE níže) — rozhodné datum ho musí zohlednit už teď.
        $vatStatusDate = InvoiceIssueTaxGate::vatStatusDate($invoice);

        // Neplátce nesmí vystavit doklad s DPH (§ 108 odst. 4 ZDPH: uvedená daň by se
        // musela odvést). Rozhoduje stav K ROZHODNÉMU DATU dokladu, ne dnešní cache —
        // firma, která k 30. 6. přestala být plátcem, smí v srpnu doúčtovat červnové
        // plnění s DPH, ale červencové už ne. Reverse charge se nekontroluje: RC řádky
        // daň nenesou a identifikovaná osoba (§ 6g–6l) RC doklad vystavit smí.
        if (($rejected = $this->taxGate->vatPayerRejection($invoice)) !== null) {
            return Json::error($response, $rejected['code'], $rejected['message'], $rejected['status']);
        }

        // Sklad (§5.1): předběžná kontrola dostupnosti PŘED přidělením varsymbolu —
        // deterministický nedostatek → 409 bez propáleného čísla řady FV (test #3).
        // Autoritativní kontrolu pod zámky dělá až transakce níže.
        if ($this->stockIssue->isStockEnabled($supplierId)) {
            try {
                $this->stockIssue->assertAvailableForInvoice($supplierId, $invoice);
            } catch (StockException $e) {
                return Json::error(
                    $response,
                    'stock.error.' . $e->errorCode,
                    $e->getMessage(),
                    $e->httpStatus,
                    ['items' => $e->details],
                );
            }
        }

        // Pokud byl draft ručně očíslován (varsymbol zadaný v editoru), respektuj override
        // a NEinkremenetuj counter. Jen ověříme unikátnost v rámci supplier scope.
        $manualVarsymbol = trim((string) ($invoice['varsymbol'] ?? ''));
        if ($manualVarsymbol !== '') {
            $dup = $this->db->pdo()->prepare(
                'SELECT id FROM invoices WHERE supplier_id = ? AND varsymbol = ? AND id != ? LIMIT 1'
            );
            $dup->execute([$supplierId, $manualVarsymbol, $id]);
            if ($dup->fetchColumn()) {
                return Json::error(
                    $response,
                    'varsymbol_duplicate',
                    "Číslo '{$manualVarsymbol}' už existuje u jiné faktury tohoto dodavatele.",
                    409,
                );
            }
            $varsymbol = $manualVarsymbol;
        } else {
            // Číslo z řady se přidělí až v transakci vystavení níž. Každé odmítnutí
            // mezi tím (souběh, sklad, duplicita) by jinak nechalo v řadě díru.
            $varsymbol = null;
        }

        try {
            $snapshots = $this->snapshots->build(
                (int) $invoice['client_id'],
                (int) $invoice['currency_id'],
                $supplierId,
                isset($invoice['branding_profile_id']) ? (int) $invoice['branding_profile_id'] : null,
                $vatStatusDate,
            );
        } catch (\RuntimeException $e) {
            return Json::internalError($response, 'snapshot_failed', $e->getMessage(), 500);
        }

        // Finální daňový doklad plně pokrytý zálohou (amount_to_pay <= 0) je fakticky
        // zaplacený už při vystavení — záloha dorazila dřív. Označíme ho rovnou jako
        // 'paid' (paid_at = issue_date dokladu, datum se váže na daňový doklad, ne na
        // proformu), jinak by zbytečně visel jako nezaplacený/po splatnosti a reálné
        // inkaso by chybělo v kasových reportech (cash-flow, limit paušální daně), které
        // sčítají daňové doklady, ne proformy. Detail podmínky viz InvoiceAmountPolicy.
        // Na nulové faktuře není co platit, uhrazená je taky hned.
        $autoPaid = $zeroInvoice || InvoiceAmountPolicy::shouldAutoMarkPaidOnIssue($invoice);

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'UPDATE invoices SET
                varsymbol         = ?,
                client_snapshot   = ?,
                supplier_snapshot = ?,
                bank_snapshot     = ?,
                status            = ?,
                paid_at           = ?,
                -- § 42 odst. 3: u dobropisu určuje období opravy DEN DORUČENÍ opravného
                -- dokladu. `effective_tax_date` je generovaný z `tax_date`, takže se
                -- musí přepsat právě ten; datum doručení zůstává v samostatném sloupci,
                -- aby šlo doložit, proč doklad spadl do daného období.
                tax_date          = COALESCE(?, tax_date)
             WHERE id = ? AND status = "draft"'
        );
        $issueParams = [
            $varsymbol,
            json_encode($snapshots['client'],   JSON_UNESCAPED_UNICODE),
            json_encode($snapshots['supplier'], JSON_UNESCAPED_UNICODE),
            $snapshots['bank'] !== null ? json_encode($snapshots['bank'], JSON_UNESCAPED_UNICODE) : null,
            $autoPaid ? 'paid' : 'issued',
            // Daňový doklad k přijaté platbě: paid_at = den přijetí úplaty (tax_date/DUZP),
            // ne den vystavení dokladu — kasové reporty mají vidět skutečné inkaso.
            $autoPaid
                ? ($invoice['invoice_type'] === 'tax_document'
                    ? ($invoice['tax_date'] ?? $invoice['issue_date'])
                    : $invoice['issue_date'])
                : null,
            $invoice['invoice_type'] === 'credit_note'
                ? ($invoice['corrective_delivered_on'] ?? null)
                : null,
            $id,
        ];

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);

        // Doklad, který skladem nehýbe (záloha, daňový doklad k platbě), skladovou transakci
        // nepotřebuje a smí běžet v transakci volajícího (zálohy z bankovních plateb).
        $stockEnabled = $this->stockIssue->isStockEnabled($supplierId)
            && StockIssueService::invoiceTypeMovesStock((string) $invoice['invoice_type']);
        $ownTransaction = $stockEnabled || !$pdo->inTransaction();
        // READ COMMITTED i bez skladu: v téhle transakci se přiděluje číslo z řady a pod
        // REPEATABLE READ by zámek počítadla po souběžném vystavení skončil chybou 1020
        // (snapshot isolation MariaDB), viz NumberSeriesGapGuard.
        if ($ownTransaction) $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        if ($ownTransaction) $pdo->beginTransaction();
        // Ve vlastní transakci vrátí číslo do řady rollback. V cizí by zůstalo
        // spotřebované, proto ho odmítnutí vrací ručně.
        $allocated = false;
        $usedSeriesId = null;
        $releaseAllocated = function () use (&$allocated, &$varsymbol, &$usedSeriesId, $ownTransaction, $supplierId, $invoice, $issueDate): void {
            if ($allocated && !$ownTransaction) {
                $this->varsymbol->releaseIfLatest(
                    $supplierId,
                    VarsymbolGenerator::seriesTypeFor($invoice),
                    (string) $varsymbol,
                    $issueDate,
                    (int) $invoice['client_id'],
                    (int) ($invoice['revenue_category_id'] ?? 0),
                    $usedSeriesId,
                );
            }
        };
        try {
            $billingLock = $pdo->prepare('SELECT amount_to_pay FROM invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
            $billingLock->execute([$supplierId, $id]);
            $lockedAmount = $billingLock->fetchColumn();
            if ($lockedAmount === false || (float) $lockedAmount !== (float) $invoice['amount_to_pay']) {
                if ($ownTransaction) $pdo->rollBack();
                return Json::error($response, 'invoice_changed', 'Částka se změnila. Načtěte fakturu znovu.', 409);
            }
            // Dobropisy nesmí přesáhnout opravovaný doklad. Hned po zámku dobropisu a před
            // přidělením čísla: zamkne opravovaný doklad, souběžné dobropisy k němu projdou postupně.
            if ($invoice['invoice_type'] === 'credit_note'
                && ($rejected = $this->creditNoteLimit->rejection($supplierId, $id)) !== null) {
                if ($ownTransaction) $pdo->rollBack();
                return Json::error($response, $rejected['code'], $rejected['message'], $rejected['status']);
            }
            $this->billing->assertCurrent($id, $supplierId);
            if ($varsymbol === null) {
                try {
                    // Řada z číselníku (volba na konceptu nebo výchozí řada druhu); zjednodušený
                    // doklad má vlastní řadu, je-li ve firmě nastavená.
                    [$varsymbol, $usedSeriesId] = $this->varsymbol->nextForInvoice($supplierId, $invoice, $issueDate);
                } catch (NumberSeriesException $e) {
                    if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
                    return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    if (TransactionFailure::rollbackIfAborted($pdo, $e)) throw $e;
                    if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
                    return Json::internalError($response, 'varsymbol_failed', $e->getMessage(), 500);
                }
                $allocated = true;
                $issueParams[0] = $varsymbol;
            }
            $stmt->execute($issueParams);
            if ($stmt->rowCount() === 0) {
                if ($ownTransaction) $pdo->rollBack();
                $releaseAllocated();
                return Json::error($response, 'race_condition', 'Faktura byla mezitím změněna.', 409);
            }
            $this->varsymbol->recordSeries($id, $invoice, $usedSeriesId);
            InvoiceWebhookEvents::publish($pdo, $id, InvoiceWebhookEvents::ISSUED);
            if ($autoPaid && !$zeroInvoice && $invoice['invoice_type'] === 'invoice') {
                InvoiceWebhookEvents::publish($pdo, $id, InvoiceWebhookEvents::PAID, InvoiceWebhookEvents::ADVANCE);
            }
            // Koncept může mít úhrady už před potvrzením. Výstupy obnoví běžná větev po commitu.
            if (!$autoPaid) $this->payments->recompute($id, refreshOutputs: false);
            InvoiceIssuer::record($pdo, $id, isset($user['id']) ? (int) $user['id'] : null);
            if (InvoiceCalendar::isCalendar($invoice['invoice_type'] ?? null)) {
                $this->calendarInstalments->createInstalments($invoice, (string) $varsymbol);
                $calendarInstalmentIds = array_column($this->paymentSchedule->forInvoice($supplierId, $id), 'instalment_invoice_id');
            }
            if ($stockEnabled) $this->stockIssue->issueForInvoice(
                $supplierId,
                array_merge($invoice, ['varsymbol' => $varsymbol]),
                isset($user['id']) ? (int) $user['id'] : null,
            );
            $this->clients->markAsCustomer((int) $invoice['client_id'], $supplierId);
            if ($ownTransaction) $pdo->commit();
        } catch (\MyInvoice\Service\WorkReport\WorkReportBillingConflict $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            $releaseAllocated();
            return Json::error($response, 'billing_stale', $e->getMessage(), 409);
        } catch (StockException $e) {
            // Typicky insufficient_stock (409 + výčet chybějících položek) —
            // rollback vrátí fakturu do draftu, nic se nevystavilo.
            if ($ownTransaction) $pdo->rollBack();
            $releaseAllocated();
            return Json::error(
                $response,
                'stock.error.' . $e->errorCode,
                $e->getMessage(),
                $e->httpStatus,
                ['items' => $e->details],
            );
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                if ($ownTransaction) $pdo->rollBack();
            }
            // Zachovaná pojistka proti porušení unique indexu (supplier_id, varsymbol).
            // Duplicitní číslo drží jiný doklad, do řady se nevrací.
            if ($dupMsg = self::varsymbolDuplicateMessage($e, $varsymbol)) {
                return Json::error($response, 'varsymbol_duplicate', $dupMsg, 409);
            }
            $releaseAllocated();
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                if ($ownTransaction) $pdo->rollBack();
            }
            $releaseAllocated();
            throw $e;
        }

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('invoice.issued', $user['id'] ?? null, 'invoice', $id, [
            'varsymbol' => $varsymbol,
            'type'      => $invoice['invoice_type'],
            'total'     => $invoice['total_with_vat'],
            'currency'  => $invoice['currency'],
        ], $ip, $request->getHeaderLine('User-Agent'));

        if ($autoPaid) {
            $this->logger->log('invoice.paid', $user['id'] ?? null, 'invoice', $id, [
                'paid_at' => $invoice['issue_date'],
                'trigger' => $zeroInvoice ? 'zero_amount' : 'advance_fully_covered',
            ], $ip, $request->getHeaderLine('User-Agent'));
        }

        // Smaž cached draft PDF (Faktura-draft-NN.pdf) — po vystavení má faktura nový
        // varsymbol a snapshoty, takže staré cached PDF už neodpovídá.
        $this->pdfRenderer->invalidate($id, 'invalidate_issue');

        // Koncept navázaný na ostatní pohledávku (migrace 2246): po vystavení převezme její
        // úhrady a auto-post ho vynechá. Koncept, který podmínky vazby už nesplňuje, se
        // odpojí a zaúčtuje jako každá faktura. Chyba nesmí shodit vystavení.
        $otherItemLink = ['status' => 'none'];
        try {
            $otherItemLink = $this->otherItemLink->afterIssue($supplierId, $id, isset($user['id']) ? (int) $user['id'] : null);
        } catch (\Throwable $e) {
            $this->logger->log('invoice.other_item_link_failed', $user['id'] ?? null, 'invoice', $id, [
                'error' => $e->getMessage(),
            ], $ip, $request->getHeaderLine('User-Agent'));
        }
        if ($otherItemLink['status'] === 'unlinked') {
            $this->logger->log('invoice.other_item_unlinked', $user['id'] ?? null, 'invoice', $id, [
                'trigger' => 'issue',
                'reason' => $otherItemLink['reason'] ?? null,
            ], $ip, $request->getHeaderLine('User-Agent'));
        }

        // Auto-post hook (A2): má-li firma zapnutý auto_post_invoices a běží v podvojném
        // účetnictví, zaúčtuj vystavenou fakturu hned. Chyba zaúčtování NESMÍ zablokovat
        // vystavení — DocumentAutoPoster ji jen zaloguje (faktura zůstane vystavená
        // nezaúčtovaná, uživatel ji dožene ručně). Storno/proforma DocumentAutoPoster
        // odmítne (document_not_postable) — taky jen warning.
        // Kalendář se neúčtuje, předpis nesou doklady splátek.
        foreach ($calendarInstalmentIds ?? [$id] as $postedId) {
            $this->autoPoster->maybeAutoPost(
                $supplierId,
                'invoice',
                (int) $postedId,
                isset($user['id']) ? (int) $user['id'] : null,
                $ip,
                $request->getHeaderLine('User-Agent'),
            );
        }

        // Platba na fakturu už mohla dorazit s dřívějším výpisem; po zaúčtování se dohledá.
        $this->bankRematch->afterIssued(
            $supplierId,
            array_map('intval', $calendarInstalmentIds ?? [$id]),
            isset($user['id']) ? (int) $user['id'] : null,
        );

        // Prodej majetku (1177): řádky navázané na kartu ji uzavřou — drobný majetek přejde na
        // 'sold', dlouhodobý se vyřadí (541/08x + 08x/02x). Až PO auto-postu, aby v deníku
        // seděla chronologie doklad → vyřazení. Chyby si service polyká do audit warningu ze
        // stejného důvodu jako auto-post: faktura je vystavená a zákazník ji má.
        $assetSaleWarnings = $this->assetSale->applyForIssuedInvoice($supplierId, $id, [
            'user_id'    => isset($user['id']) ? (int) $user['id'] : null,
            'ip'         => $ip,
            'user_agent' => $request->getHeaderLine('User-Agent'),
        ]);

        // Hotovostní vyrovnání (migrace 1327): draft se inkasovat nedá, takže volbu
        // „přijmout hotově do pokladny" uplatní až vystavení — vznikne příjmový pokladní
        // doklad a faktura je rovnou uhrazená. Až ZA auto-postem a prodejem majetku, ať
        // v deníku sedí chronologie doklad → úhrada. Měkká brána: chyba pokladny
        // NESMÍ shodit vystavení (zákazník už doklad má), jen se ohlásí.
        $settlement = $this->cashSettlement->maybeSettle(
            $supplierId,
            'invoice',
            $id,
            isset($user['id']) ? (int) $user['id'] : null,
            $ip,
            $request->getHeaderLine('User-Agent'),
            $request->getAttribute(self::CASH_SETTLEMENT_EET_DEVICE_ID),
        );

        // Dobropis navázaný na nezaplacenou fakturu se s ní hned započte — faktuře klesne
        // „Zbývá uhradit" a odběratel platí rozdíl (issue #140). Až za hotovostním
        // vyrovnáním: dobropis vrácený z pokladny už zápočet nepotřebuje. Měkce, dobropis
        // je vystavený a nezapočtený se dá vyřídit z detailu. Automaticky jen v daňové
        // evidenci, v podvojném účetnictví jen s volbou `supplier.credit_note_auto_offset`
        // (jinak ruční akcí).
        if (($invoice['invoice_type'] ?? '') === 'credit_note') {
            try {
                $this->creditNoteOffsets->autoApplyForInvoice(
                    $supplierId,
                    $id,
                    isset($user['id']) ? (int) $user['id'] : null,
                );
            } catch (\Throwable $e) {
                $this->logger->log('invoice.credit_note_offset_failed', $user['id'] ?? null, 'invoice', $id, [
                    'error' => $e->getMessage(),
                ], $ip, $request->getHeaderLine('User-Agent'));
            }
        }

        // Cache statistik až za zaúčtováním a úhradami: její chyba (deadlock při souběžném
        // vystavování) nesmí přeskočit auto-post ani změnit výsledek vystavení.
        $this->stats->recomputeAfterCommit($id);

        $issued = $this->repo->find($id);
        if ($settlement['status'] !== CashSettlementService::NOOP) {
            $issued['_cash_settlement'] = $settlement;
        }
        if ($settlement['status'] === CashSettlementService::FAILED) {
            $issued['warnings'] = array_merge(
                is_array($issued['warnings'] ?? null) ? $issued['warnings'] : [],
                [CashSettlementService::WARNING],
            );
        }

        // Karta majetku, kterou se nepodařilo uzavřít (zavřené období, nedoúčtovaný odpis
        // minulého roku, daňová evidence). Faktura je platná a zaúčtovaná, ale uživatel to
        // musí vidět hned — jinak se o neuzavřené kartě dozví až při inventarizaci.
        if ($assetSaleWarnings !== []) {
            $issued['asset_sale_warnings'] = $assetSaleWarnings;
        }

        // § 42 odst. 3 — bez data doručení zůstává obdobím opravy `tax_date` z okamžiku
        // vytvoření dobropisu. Přes přelom měsíce to bývá JINÉ zdaňovací období, než do
        // kterého oprava patří, a systém by o tom mlčel.
        if (($invoice['invoice_type'] ?? '') === 'credit_note'
            && empty($invoice['corrective_delivered_on'])
        ) {
            $issued['warnings'] = array_merge(
                is_array($issued['warnings'] ?? null) ? $issued['warnings'] : [],
                ['credit_note_delivery_date_missing'],
            );
        }

        return Json::ok($response, $issued);
    }
}
