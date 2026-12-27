<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\Accounting\Cash\CashReceiptConversionService;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseInvoiceApprovalService;

final class CashIntakeService
{
    public function __construct(
        private readonly Connection $db,
        private readonly CashIntakeSettings $settings,
        private readonly CashIntakeRecommendationService $recommendations,
        private readonly CashReceiptConversionService $conversion,
        private readonly CashDocumentService $documents,
        private readonly PurchaseInvoiceRepository $invoices,
        private readonly PurchaseInvoiceReceiver $receiver,
        private readonly PurchaseInvoiceApprovalService $approvals,
        private readonly ActivityLogger $logger,
        private readonly DocumentLockService $locks,
        private readonly DimensionPeriodGuard $periods,
    ) {}

    private function validate(array $input): int
    {
        $id = $input['invoice_id'] ?? null;
        $date = $input['date'] ?? null;
        $code = $input['expense_account_code'] ?? null;
        if (!is_int($id) || $id <= 0
            || array_diff(array_keys($input), ['invoice_id','action','date','cash_register_id','expense_account_code','dimensions','issue','token','automatic','from_cash'])
            || !in_array($input['action'] ?? 'suggest', ['suggest','receipt','settle','keep'], true)
            || (isset($input['cash_register_id']) && !is_int($input['cash_register_id']))
            || ($date !== null && (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8), (int) $date)))
            || ($code !== null && (!is_string($code) || strlen($code) > 40))
            || !is_array($input['dimensions'] ?? []) || !is_bool($input['issue'] ?? true)
            || !is_bool($input['from_cash'] ?? false) || !is_bool($input['automatic'] ?? false)) {
            throw new CashException('intake_input', 'Zkontrolujte údaje pro pokladnu.');
        }
        foreach ($input['dimensions'] ?? [] as $type => $value) {
            if (!is_int($type) || $type < 1 || !is_int($value) || $value < 1) {
                throw new CashException('intake_dimensions', 'Zkontrolujte přiřazení dimenzí.');
            }
        }
        return $id;
    }

    private function column(string $sql, int $sid, int $id): mixed
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$sid, $id]);
        return $stmt->fetchColumn();
    }

    private function held(int $sid, int $id): bool
    {
        return (bool) $this->column('SELECT hold_payment FROM purchase_approval_workflow_runs
            WHERE supplier_id=? AND purchase_invoice_id=? ORDER BY round DESC LIMIT 1', $sid, $id);
    }

    private function check(int $sid, array $pf, array &$row, bool $flow, bool $issue, bool $attach): void
    {
        $id = $row['invoice_id'];
        if (!in_array($pf['status'], ['draft','received','booked'], true)
            || !in_array($pf['document_kind'], ['receipt','invoice','advance'], true)
            || $row['total_czk'] <= 0 || $row['amount'] <= 0) {
            throw new CashException('intake_unpayable', 'Tento doklad nelze uhradit nebo už nemá kladný zůstatek.');
        }
        if ($row['duplicate']) {
            throw new CashException('intake_duplicate', 'Možná duplicita. Nejdříve ověřte původní doklad.');
        }
        if (in_array($row['kind'], ['card','bank','employee','refund'], true)
            || in_array($pf['payment_method'], ['card','direct_debit','offset'], true)) {
            throw new CashException('intake_method', 'Doklad neodpovídá hotovostnímu nákupu. Ověřte způsob platby v přijatém dokladu.');
        }
        if ((!empty($pf['pdf_path']) || $row['has_original']) && !$attach) {
            throw new CashException('intake_documents', 'Pro připojení originálu je třeba oprávnění k dokumentům, nahrávání a propojení.', 403);
        }
        if (in_array($pf['approval_status'] ?? '', ['pending','rejected'], true) || $this->held($sid, $id)) {
            throw new CashException('intake_flow', 'Nejdříve dořešte schválení dokladu a způsob úhrady ve Flow.');
        }
        if ($this->column('SELECT 1 FROM payment_order_items i JOIN payment_orders o ON o.id=i.payment_order_id
            WHERE o.supplier_id=? AND i.purchase_invoice_id=? AND o.archived_at IS NULL LIMIT 1', $sid, $id)) {
            throw new CashException('intake_order', 'Faktura je v aktivním příkazu k úhradě. Nejprve ověřte platbu v bance.');
        }
        if ($pf['status'] === 'draft') {
            if (!empty($pf['items']) && !InvoiceItemKind::hasAmountLine($pf['items'])) {
                throw new CashException('intake_items', 'Doplňte položky dokladu.');
            }
            if (!empty($pf['cash_register_id'])) {
                throw new CashException('intake_configured', 'U konceptu je už nastavená úhrada z pokladny. Dokončete ji v přijaté faktuře.');
            }
            $lock = $this->locks->forPurchaseInvoice($pf);
            if ($lock->posted || $lock->booked || $lock->inClosedPeriod || $lock->inClosingPeriod || $lock->dateLocked) {
                throw new CashException('intake_locked', 'Koncept je zaúčtovaný nebo v uzamčeném období.');
            }
        }
        if ($row['action'] === 'receipt' && $flow) {
            throw new CashException('intake_flow', 'Kvůli schvalování ponechte nákup v přijatých dokladech a zvolte úhradu z pokladny.');
        }
        if (!$row['date']) {
            throw new CashException('intake_date', 'Doplňte datum dokladu.');
        }
        $lock = $this->locks->forDate($sid, $row['date']);
        if ($lock->inClosedPeriod || $lock->inClosingPeriod || $lock->dateLocked) {
            throw new CashException('intake_locked', 'Datum výdaje je v uzamčeném nebo uzavíraném období.');
        }
        $this->settings->validateRegister($sid, $row['cash_register_id']);
        if ($row['action'] === 'receipt') {
            $effective = $this->conversion->preview($sid, $id, $this->options($row, $issue));
            $row = $effective + $row;
        } elseif ($pf['currency'] !== 'CZK' && ($pf['document_kind'] === 'advance'
            || (float) $pf['exchange_rate'] <= 0 || abs($row['amount'] - (float) $pf['amount_to_pay']) > 0.001)) {
            throw new CashException('intake_fx', 'Cizoměnovou fakturu lze takto uhradit jen v celé výši s platným kurzem.');
        }
    }

    private function options(array $row, bool $issue): array
    {
        return array_intersect_key($row, array_flip(['cash_register_id','date','expense_account_code','dimensions'])) + ['issue' => $issue];
    }

    public function preview(int $sid, array $input, bool $attach): array
    {
        $id = $this->validate($input);
        $this->locks->reset();
        $pf = $this->invoices->find($id, $sid);
        if (!$pf) {
            throw new CashException('invoice_not_found', 'Přijatý doklad nenalezen.', 404);
        }
        $cfg = $this->settings->get($sid);
        $hint = $this->recommendations->recommend($sid, $id);
        if (!$hint) throw new CashException('intake_vendor', 'Zkontrolujte dodavatele a měnu dokladu.');
        $flow = $this->approvals->managedFor($sid) || $this->approvals->workflowEnabledFor($sid)
            || $this->approvals->enabledFor($sid) || ($pf['approval_status'] ?? 'none') !== 'none';
        $suggest = 'keep';
        if (in_array($hint['kind'], ['cash_receipt','cash_invoice'], true)) {
            $receipt = $hint['kind'] === 'cash_receipt' && ($cfg['mode'] !== 'invoice' || !empty($input['from_cash']));
            if ($receipt && $pf['status'] === 'draft'
                && $pf['currency'] === 'CZK' && !$flow) {
                $suggest = 'receipt';
            } elseif ($cfg['settle_invoices'] || ($receipt && $flow)) {
                $suggest = 'settle';
            }
        }
        $action = $input['action'] ?? 'suggest';
        if ($action === 'suggest') $action = $suggest;
        $issue = $action === 'settle' || ($input['issue'] ?? true);
        $amount = $this->documents->purchaseRemaining($sid, $id, includingRounding: CashDocumentService::usesPurchaseCashRounding($pf));
        $account = $cfg['suggest_accounts'] ? $hint['expense_account_code'] : null;
        $dimensions = $cfg['suggest_dimensions'] ? $hint['dimensions'] : [];
        $row = [
            'invoice_id' => $id, 'number' => (string) ($pf['vendor_invoice_number'] ?: $pf['varsymbol'] ?: $id),
            'vendor' => (string) ($pf['vendor_company_name'] ?? ''), 'amount' => $amount, 'currency' => $pf['currency'],
            'date' => (string) ($action === 'receipt' ? $pf['issue_date'] : ($input['date'] ?? $pf['issue_date'])),
            'issue_date' => (string) $pf['issue_date'], 'total_czk' => $pf['currency'] === 'CZK' ? $amount
                : FxPaymentSettlement::expectedLocalAmount($amount, (float) $pf['exchange_rate']),
            'kind' => $hint['kind'], 'duplicate' => $hint['duplicate'], 'reason' => $hint['reason'],
            'expense_account_code' => array_key_exists('expense_account_code', $input) ? $input['expense_account_code'] : $account,
            'dimensions' => $input['dimensions'] ?? $dimensions, 'has_original' => $hint['has_original'],
            'action' => $action, 'cash_register_id' => $input['cash_register_id'] ?? $cfg['cash_register_id'],
            'blocked' => null, 'status' => $pf['status'],
        ];
        if ($action !== 'receipt') {
            $row['expense_account_code'] = null;
            $row['dimensions'] = [];
        }
        if ($flow && $action === 'settle' && $pf['status'] === 'draft') {
            $row['reason'] = 'Před úhradou proběhne kontrola schvalování. Pokud je třeba schválení, doklad zůstane bez úhrady.';
        }
        if ($action !== 'keep') {
            try {
                if (!empty($hint['hard_block'])) throw new CashException('intake_payment', $hint['reason']);
                $this->check($sid, $pf, $row, $flow, $issue, $attach);
            } catch (CashException $e) {
                $row['blocked'] = $e->getMessage();
            }
        }
        $row['auto_ready'] = !$row['blocked'] && $action === 'receipt' && $action === $suggest && $cfg['mode'] === 'auto'
            && $cfg['auto_issue'] && empty($input['from_cash']) && $issue && $hint['auto_eligible'] && $row['has_original']
            && !empty($pf['import_batch_id']) && !empty($hint['explicit_account'])
            && !empty($pf['items']) && $row['date'] === $pf['issue_date'] && $row['date'] <= date('Y-m-d')
            && $row['cash_register_id'] === $cfg['cash_register_id'] && $row['dimensions'] === $dimensions
            && $row['expense_account_code'] === $account && $account !== null;
        $prior = $this->column('SELECT cash_document_id FROM purchase_cash_intake WHERE supplier_id=? AND purchase_invoice_id=?', $sid, $id);
        $row['token'] = hash('sha256', json_encode([$sid, $pf, $cfg, $flow, $prior, $issue, $row], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        return $row;
    }

    public function process(int $sid, int $uid, array $input, bool $attach): array
    {
        $id = $this->validate($input);
        if (!is_string($input['token'] ?? null) || strlen($input['token']) !== 64) {
            throw new CashException('intake_preview', 'Nejdříve obnovte náhled.');
        }
        return TransactionFailure::retrying($this->db->pdo(), fn () => $this->periods->transaction(
            function () use ($sid, $id, $uid, $input, $attach): array {
                $this->periods->lockPeriods($sid);
                if (!$this->column('SELECT id FROM purchase_invoices WHERE supplier_id=? AND id=? FOR UPDATE', $sid, $id)) {
                    throw new CashException('invoice_not_found', 'Přijatý doklad nenalezen.', 404);
                }
                $existing = $this->column("SELECT i.cash_document_id FROM purchase_cash_intake i
                    JOIN cash_documents c ON c.supplier_id=i.supplier_id AND c.id=i.cash_document_id
                    WHERE i.supplier_id=? AND i.purchase_invoice_id=? AND (i.action='receipt' OR c.status<>'reversed') FOR UPDATE", $sid, $id);
                if ($existing) return ['status' => 'already_done', 'cash_document_id' => (int) $existing];
                $row = $this->preview($sid, $input, $attach);
                if (!hash_equals($row['token'], $input['token'])) {
                    throw new CashException('intake_changed', 'Doklad nebo nastavení se změnily. Obnovte náhled.', 409);
                }
                if ($row['blocked'] || (!empty($input['automatic']) && !$row['auto_ready'])) {
                    throw new CashException('intake_blocked', $row['blocked'] ?? 'Doklad vyžaduje ruční kontrolu.', 409);
                }
                if ($row['action'] === 'keep') return ['status' => 'kept', 'cash_document_id' => null];
                $issue = $row['action'] === 'settle' || ($input['issue'] ?? true);
                if ($row['action'] === 'receipt') {
                    $cashId = $this->conversion->convert($sid, $id, $this->options($row, $issue), $uid);
                } else {
                    if ($row['status'] === 'draft' && !$this->receive($sid, $id, $uid)) {
                        return ['status' => 'approval', 'cash_document_id' => null];
                    }
                    $doc = $this->documents->create($sid, [
                        'register_id' => $row['cash_register_id'], 'doc_type' => 'out', 'purpose' => 'purchase_payment',
                        'issue_date' => $row['date'], 'description' => 'Úhrada přijatého dokladu ' . $row['number'],
                        'partner_name' => $row['vendor'], 'total_amount' => $row['total_czk'], 'purchase_invoice_id' => $id,
                        'post' => true,
                    ], $uid);
                    $cashId = (int) $doc['id'];
                    $this->logger->log('cash.document_posted', $uid, 'cash_document', $cashId, ['doc_number' => $doc['doc_number']], supplierId: $sid);
                    if ($row['has_original']) $this->conversion->attachOriginal($sid, $id, $cashId, $uid);
                }
                $pdo = $this->db->pdo();
                $pdo->prepare("DELETE FROM purchase_cash_intake WHERE supplier_id=? AND purchase_invoice_id=? AND action='settle'")
                    ->execute([$sid, $id]);
                $pdo->prepare('INSERT INTO purchase_cash_intake (supplier_id,purchase_invoice_id,cash_document_id,action,created_by)
                    VALUES (?,?,?,?,?)')->execute([$sid, $id, $cashId, $row['action'], $uid]);
                $this->logger->log('cash.intake', $uid, 'cash_document', $cashId, [
                    'purchase_invoice_id' => $id, 'action' => $row['action'], 'automatic' => !empty($input['automatic']),
                    'issue' => $issue, 'amount' => $row['total_czk'],
                ], supplierId: $sid);
                return ['status' => $issue ? 'issued' : 'draft', 'cash_document_id' => $cashId];
            },
        ));
    }

    private function receive(int $sid, int $id, int $uid): bool
    {
        $mark = function () use ($sid, $id, $uid): void {
            if (!$this->receiver->markDraftReceived($sid, $id, $uid)) {
                throw new CashException('intake_changed', 'Stav dokladu se změnil.', 409);
            }
        };
        $gate = $this->approvals->gateReceive($sid, $id, $uid, null, null, $mark);
        if (!empty($gate['approval_requested'])) return false;
        if (empty($gate['approval_received'])) $mark();
        if ($this->held($sid, $id)) {
            throw new CashException('intake_flow', 'Platbu je nutné zpracovat ve Flow.', 409);
        }
        $this->receiver->afterReceived($sid, $id, $uid, cashPaymentPending: true);
        return true;
    }
}
