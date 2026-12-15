<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Http\Json;
use MyInvoice\Http\OtherItemListFilters;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\OtherItemBankMatchService;
use MyInvoice\Service\Accounting\OtherItemException;
use MyInvoice\Service\Accounting\OtherItemService;
use MyInvoice\Service\Accounting\Obligations\ExistingObligationSourceService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class OtherItemAction
{
    use AccountingActionSupport;

    public function __construct(
        private readonly OtherItemService $service,
        private readonly OtherItemBankMatchService $bankMatch,
        private readonly ExistingObligationSourceService $sources,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::READ, $err)) return $err;
        $parsed = OtherItemListFilters::fromRequest($request);
        if (isset($parsed['error'])) {
            return Json::error($response, $parsed['error'], $parsed['message'], 422);
        }
        $q = $request->getQueryParams();
        $filters = $parsed['filters'];
        $from = $parsed['window_from'];
        $to = $parsed['window_to'];
        $result = $this->service->list(
            $this->currentSupplierId($request), $filters,
            (int) ($q['page'] ?? 1), (int) ($q['per_page'] ?? 50),
        );
        // Počet připojených dokumentů jen tomu, kdo smí dokumenty číst.
        if (!RequestAuthorization::allows($request, 'documents', AccessLevel::READ)) {
            $result['items'] = array_map(static function (array $item): array {
                unset($item['document_count']);
                return $item;
            }, $result['items']);
        }
        $derived = [];
        $sid = $this->currentSupplierId($request);
        $forecastFrom = max($from, date('Y-m-d'));
        $forecastTo = min($to, date('Y-m-d', strtotime('+90 days')));
        if (RequestAuthorization::allows($request, 'reports', AccessLevel::READ)) {
            $derived = $this->sources->taxAdvances($sid, $from, $to);
            if ($forecastFrom <= $forecastTo) {
                array_push($derived, ...$this->sources->taxForecasts($sid, $forecastFrom, $forecastTo));
            }
        }
        if (RequestAuthorization::allows($request, 'payroll.payments', AccessLevel::READ)) {
            array_push($derived, ...$this->sources->payrollLiabilities($sid, $from, $to));
            if ($forecastFrom <= $forecastTo) {
                array_push($derived, ...$this->sources->payrollForecasts($sid, $forecastFrom, $forecastTo));
            }
        }
        $result['sources'] = array_values(array_map(
            static function (array $row): array {
                $row['remaining_amount'] = $row['remaining'];
                unset($row['remaining']);
                return $row;
            },
            array_filter($derived, static fn (array $row): bool =>
                (!isset($filters['status']) || $filters['status'] === 'all' || (float) $row['remaining'] > 0)
                && (!isset($filters['side']) || $row['side'] === $filters['side'])
                && !isset($filters['kind_id'])
                && (!isset($filters['kind']) || $row['kind'] === $filters['kind'])
                && (!isset($filters['status']) || $filters['status'] === 'all'
                    || $filters['status'] === 'open' && $row['status'] !== 'paid'
                    || $row['status'] === $filters['status'])
                && (!isset($filters['q']) || stripos((string) $row['title'], $filters['q']) !== false)
            ),
        ));
        return Json::ok($response, $result);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::READ, $err)) return $err;
        return $this->run($response, function () use ($request, $args): array {
            $supplierId = $this->currentSupplierId($request);
            $item = $this->service->get($supplierId, (int) $args['id']);
            if ($item['status'] === 'posted' && $item['journal_entry_id'] !== null) {
                $item['posted_deletion'] = $this->service->postedDeletion($supplierId, $item);
            }
            return $item;
        });
    }

    public function create(Request $request, Response $response): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request) {
            $item = $this->service->create($this->currentSupplierId($request), (array) ($request->getParsedBody() ?? []), $this->userId($request));
            $this->log($request, 'other_item.created', (int) $item['id'], $this->overridesContext($request, $item));
            return $item;
        }, 201);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $this->assertSessionForAutoPostDraft($request, $id, 'Upravit');
            $item = $this->service->update($this->currentSupplierId($request), $id, (array) ($request->getParsedBody() ?? []), $this->userId($request));
            $this->log($request, 'other_item.updated', $id, $this->overridesContext($request, $item));
            return $item;
        });
    }

    /**
     * Změna účtu protistrany u potvrzeného nebo zaúčtovaného dokladu (párování úhrad).
     * API token ho nesmí (ApiScopeMiddleware), token a MCP upravují jen koncepty.
     */
    public function updateCounterpartyAccount(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $supplierId = $this->currentSupplierId($request);
            $result = $this->service->updateCounterpartyAccount($supplierId, $id, (array) ($request->getParsedBody() ?? []));
            if ($result['before'] !== $result['after']) {
                $this->logger->log('other_item.counterparty_account_changed', $this->userId($request), 'other_item', $id,
                    ['before' => $result['before'], 'after' => $result['after']],
                    $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                    $request->getHeaderLine('User-Agent'), $supplierId);
            }
            return $result['item'];
        });
    }

    /** Variabilní symbol potvrzeného či zaúčtovaného dokladu (párování a platební příkaz), s auditem před a po. */
    public function updateVariableSymbol(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $supplierId = $this->currentSupplierId($request);
            $result = $this->service->updateVariableSymbol($supplierId, $id, (array) ($request->getParsedBody() ?? []));
            if ($result['before'] !== $result['after']) {
                $this->logger->log('other_item.variable_symbol_changed', $this->userId($request), 'other_item', $id,
                    ['before' => $result['before'], 'after' => $result['after']],
                    $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                    $request->getHeaderLine('User-Agent'), $supplierId);
            }
            return $result['item'];
        });
    }

    /**
     * Poznámka vystaveného dokladu (popisný údaj mimo účetnictví), s auditem před a po.
     * API token ji nemění (ApiScopeMiddleware), token upravuje jen koncepty.
     */
    public function updateText(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $body = (array) ($request->getParsedBody() ?? []);
            if (!array_key_exists('note', $body)) {
                throw new OtherItemException('validation_failed', 'Chybí pole note.');
            }
            $result = $this->service->updateNote($this->currentSupplierId($request), $id, $body['note'], $this->userId($request));
            if ($result['before'] !== $result['after']) {
                $this->log($request, 'other_item.text_updated', $id,
                    ['note' => ['before' => $result['before'], 'after' => $result['after']]]);
            }
            return $result['item'];
        });
    }

    /**
     * Období časového rozlišení zaúčtované pohledávky (výnos) či závazku (náklad) (`accrual_from`, `accrual_to`).
     * Zápis v deníku se nemění, období čte uzávěrka.
     */
    public function updateAccrual(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $body = (array) ($request->getParsedBody() ?? []);
            if (!array_key_exists('accrual_from', $body) && !array_key_exists('accrual_to', $body)) {
                throw new OtherItemException('validation_failed', 'Chybí pole accrual_from nebo accrual_to.');
            }
            $result = $this->service->updateAccrual($this->currentSupplierId($request), $id, $body, $this->userId($request));
            if ($result['before'] !== $result['after']) {
                $this->log($request, 'other_item.accrual_changed', $id, [
                    'accrual_from' => ['before' => $result['before'][0], 'after' => $result['after'][0]],
                    'accrual_to' => ['before' => $result['before'][1], 'after' => $result['after'][1]],
                ]);
            }
            return $result['item'];
        });
    }

    /**
     * Smazání zaúčtovaného dokladu i s jeho zápisem v deníku, bez storna. Práva jako
     * mazání zápisu ostatní položky v deníku (JournalAction::delete): `other_items`,
     * `accounting`, `accounting.journal.write` a `accounting.journal.post`.
     */
    public function deletePosted(Request $request, Response $response, array $args): Response
    {
        foreach (['other_items', 'accounting', 'accounting.journal.write', 'accounting.journal.post'] as $permission) {
            if (!$this->requirePermission($request, $response, $permission, AccessLevel::WRITE, $err)) return $err;
        }
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $result = $this->service->deletePosted($this->currentSupplierId($request), $id, $this->auditMeta($request),
                RequestAuthorization::acknowledgesLockedPeriod($request));
            $item = $result['item'];
            $this->log($request, 'other_item.deleted_posted', $id, [
                'document_no' => $item['document_no'],
                'title' => $item['title'],
                'amount' => $item['amount'],
                'journal_entry_id' => $result['entry_id'],
                'result_status' => $result['result_status'],
                'locked_override' => $result['locked_override'],
            ]);
            return ['deleted' => true, 'journal_entry_id' => $result['entry_id'], 'status' => $result['result_status']];
        });
    }

    /**
     * Vlastní kontace úhrad potvrzené nebo zaúčtované položky (koncept ji nese v úpravě).
     * Platí pro budoucí úhrady; webové rozhraní, token ji nemění.
     */
    public function setPostingOverrides(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $body = (array) ($request->getParsedBody() ?? []);
            $result = $this->service->setPostingOverrides($this->currentSupplierId($request), $id,
                $body['posting_overrides'] ?? $body, $this->userId($request));
            $this->log($request, 'other_item.posting_overrides_updated', $id,
                ['before' => $result['before'], 'after' => $result['after']]);
            return $result['item'];
        });
    }

    /**
     * Audit změny vlastní kontace úhrad v těle založení či úpravy konceptu.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private function overridesContext(Request $request, array $item): array
    {
        $body = (array) ($request->getParsedBody() ?? []);
        return array_key_exists('posting_overrides', $body)
            ? ['posting_overrides' => $item['posting_overrides'] ?? null] : [];
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $this->assertSessionForAutoPostDraft($request, $id, 'Smazat');
            $this->service->deleteDraft($this->currentSupplierId($request), $id);
            $this->log($request, 'other_item.deleted', $id);
            return ['deleted' => true];
        });
    }

    public function post(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if ($this->service->isDoubleEntry($supplierId)
            && !$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args, $supplierId) {
            $id = (int) $args['id'];
            $item = $this->service->post($supplierId, $id, $this->userId($request));
            $this->log($request, 'other_item.posted', $id);
            return $item;
        });
    }

    public function reverse(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        return $this->run($response, function () use ($request, $args, $supplierId, $response) {
            $id = (int) $args['id'];
            $existing = $this->service->get($supplierId, $id);
            if ($existing['journal_entry_id'] !== null
                && !$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $err)) {
                throw new OtherItemException('forbidden', 'Pro storno zaúčtovaného dokladu nemáte oprávnění.', 403);
            }
            // Položka ze zůstatku nese předpis v řádku zápisu; storno mění saldokonto stejně
            // jako zrušení rozpadu zápisu, proto potřebuje i právo zápisu do deníku.
            if ($existing['journal_entry_id'] === null && $this->service->hasJournalOrigin($supplierId, $id)
                && !$this->requirePermission($request, $response, 'accounting.journal.write', AccessLevel::WRITE, $err)) {
                throw new OtherItemException('forbidden', 'Pro storno položky ze zůstatku zápisu nemáte oprávnění.', 403);
            }
            $body = (array) ($request->getParsedBody() ?? []);
            $item = $this->service->reverse($supplierId, $id, (string) ($body['reason'] ?? ''),
                $this->userId($request), isset($body['entry_date']) && $body['entry_date'] !== '' ? (string) $body['entry_date'] : null);
            $this->log($request, 'other_item.reversed', $id);
            return $item;
        });
    }

    public function repost(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        if (!$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $item = $this->service->repost($this->currentSupplierId($request), $id,
                (array) ($request->getParsedBody() ?? []), $this->userId($request));
            $this->log($request, 'other_item.reposted', $id);
            return $item;
        });
    }

    public function allocations(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::READ, $err)) return $err;
        return $this->run($response, function () use ($request, $args): array {
            $canReadBank = RequestAuthorization::allows($request, 'bank', AccessLevel::READ);
            $canReadCash = RequestAuthorization::allows($request, 'cash', AccessLevel::READ);
            $canReadJournal = RequestAuthorization::allows($request, 'accounting', AccessLevel::READ);
            $rows = $this->service->allocations($this->currentSupplierId($request), (int) $args['id']);
            // Úhradu vidí, kdo smí číst její zdroj: banku, pokladnu, u zápočtu deník (migrace 2351).
            $visible = array_filter($rows, static fn (array $row): bool => match (true) {
                $row['journal_allocation_id'] !== null => $canReadJournal,
                $row['bank_transaction_id'] !== null => $canReadBank,
                default => $canReadCash,
            });
            // Odkaz do deníku jen tomu, kdo deník smí číst.
            return ['items' => array_values(array_map(static fn (array $row): array =>
                $canReadJournal ? $row : ['journal_entry_id' => null] + $row, $visible))];
        });
    }

    public function paymentCandidates(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::READ, $err)) return $err;
        $canReadBank = RequestAuthorization::allows($request, 'bank', AccessLevel::READ);
        $canReadCash = RequestAuthorization::allows($request, 'cash', AccessLevel::READ);
        if (!$canReadBank && !$canReadCash) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        $q = $request->getQueryParams();
        return $this->run($response, function () use ($request, $args, $q, $canReadBank, $canReadCash): array {
            return ['items' => $this->service->paymentCandidates(
                $this->currentSupplierId($request), (int) $args['id'],
                (string) ($q['q'] ?? ''), (int) ($q['limit'] ?? 20), $canReadBank, $canReadCash)];
        });
    }

    /** Otevřené ostatní položky pro dialog „Spárovat" u bankovního pohybu. */
    public function bankMatchCandidates(Request $request, Response $response): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::READ, $err)) return $err;
        if (RequestAuthorization::isClientType($request)
            || !RequestAuthorization::allows($request, 'bank', AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        $q = $request->getQueryParams();
        $txId = (int) ($q['bank_transaction_id'] ?? 0);
        if ($txId <= 0) {
            return Json::error($response, 'validation_failed', 'Chybí bankovní pohyb.', 422);
        }
        $search = is_string($q['q'] ?? null) ? mb_substr(trim($q['q']), 0, 100) : '';
        return $this->run($response, fn (): array => ['candidates' => $this->bankMatch->candidates(
            $this->currentSupplierId($request), $txId, $search, (int) ($q['limit'] ?? 25))]);
    }

    /** Přiřadí bankovní pohyb položce; nezaúčtovaný pohyb zároveň zaúčtuje proti jejímu účtu. */
    public function matchBankTransaction(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        if (RequestAuthorization::isClientType($request) || !$this->canManagePayment($request, 'bank')) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $txId = (int) ($body['bank_transaction_id'] ?? 0);
        $components = array_intersect_key($body, array_fill_keys(['principal_amount', 'interest_amount', 'fee_amount'], true));
        if ($txId <= 0) {
            return Json::error($response, 'validation_failed', 'Chybí bankovní pohyb.', 422);
        }
        return $this->run($response, function () use ($request, $args, $txId, $components, $body) {
            $id = (int) $args['id'];
            $item = $this->bankMatch->match($this->currentSupplierId($request), $txId, $id,
                $this->userId($request), $this->auditMeta($request),
                // Stejná práva jako ruční zaúčtování pohybu (POST /bank-transactions/{id}/post).
                RequestAuthorization::allows($request, 'bank.post', AccessLevel::WRITE)
                    && RequestAuthorization::allows($request, 'accounting', AccessLevel::WRITE),
                $components !== [] ? $components : null, $body['foreign_amount'] ?? null, $body['items'] ?? null);
            $additional = is_array($body['items'] ?? null)
                ? array_values(array_filter(array_map(static fn (mixed $row): int => is_array($row) ? (int) ($row['other_item_id'] ?? 0) : 0, $body['items'])))
                : [];
            $this->logger->log('other_item.payment_allocated', $this->userId($request), 'other_item', $id,
                ['bank_transaction_id' => $txId] + ($additional !== [] ? ['other_item_ids' => $additional] : []),
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
                $request->getHeaderLine('User-Agent'), $this->currentSupplierId($request));
            return $item;
        });
    }

    public function allocate(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        $body = (array) ($request->getParsedBody() ?? []);
        $bankId = (int) ($body['bank_transaction_id'] ?? 0);
        $cashId = (int) ($body['cash_document_id'] ?? 0);
        if (($bankId > 0 && $cashId <= 0 && !$this->canManagePayment($request, 'bank'))
            || ($cashId > 0 && $bankId <= 0 && !$this->canManagePayment($request, 'cash'))) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
        }
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $item = $this->service->allocate($this->currentSupplierId($request), $id,
                (array) ($request->getParsedBody() ?? []), $this->userId($request));
            $this->log($request, 'other_item.payment_allocated', $id);
            return $item;
        });
    }

    public function unallocate(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        return $this->run($response, function () use ($request, $args) {
            $id = (int) $args['id'];
            $supplierId = $this->currentSupplierId($request);
            $allocationId = (int) $args['allocation_id'];
            $allocation = null;
            foreach ($this->service->allocations($supplierId, $id) as $row) {
                if ((int) $row['id'] === $allocationId) {
                    $allocation = $row;
                    break;
                }
            }
            if ($allocation === null) {
                throw new OtherItemException('payment_not_found', 'Úhrada nebyla nalezena.', 404);
            }
            $source = $allocation['bank_transaction_id'] !== null ? 'bank' : 'cash';
            if (!$this->canManagePayment($request, $source)) {
                throw new OtherItemException('forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
            }
            if ($allocation['principal_czk'] !== null
                && (!RequestAuthorization::allows($request, 'bank.post', AccessLevel::WRITE)
                    || !RequestAuthorization::allows($request, 'accounting', AccessLevel::WRITE))) {
                throw new OtherItemException('forbidden', 'Ke stornu eurové úhrady potřebujete právo účtovat banku.', 403);
            }
            $item = $this->service->unallocate($supplierId, $id, $allocationId, $this->userId($request));
            $this->log($request, 'other_item.payment_unallocated', $id);
            return $item;
        });
    }

    /**
     * Koncept z opakování s automatickým účtováním zaúčtuje cron bez dalšího
     * potvrzení. Kdyby ho upravil token, zaúčtoval by se obsah, který žádný
     * člověk neviděl; kdyby ho token smazal, tiše by zmizelo jeho zaúčtování.
     * Obojí proto necháváme webovému rozhraní. Vypnout automatiku (pozastavit
     * nebo přepnout rozvrh bez auto_post) token smí, tím účtování jen zastaví.
     */
    private function assertSessionForAutoPostDraft(Request $request, int $id, string $action): void
    {
        if (!RequestAuthorization::actsAsSession($request)
            && $this->service->belongsToAutoPostSchedule($this->currentSupplierId($request), $id)) {
            throw new OtherItemException('auto_post_session_only',
                'Koncept patří do opakování s automatickým účtováním. ' . $action . ' ho lze jen ve webovém rozhraní.', 403);
        }
    }

    private function canManagePayment(Request $request, string $source): bool
    {
        if ($source === 'bank') {
            return RequestAuthorization::allows($request, 'bank', AccessLevel::READ)
                && RequestAuthorization::allows($request, 'bank.match', AccessLevel::WRITE);
        }
        return RequestAuthorization::allows($request, 'cash', AccessLevel::READ)
            && RequestAuthorization::allows($request, 'cash.document.write', AccessLevel::WRITE);
    }

    private function run(Response $response, callable $call, int $status = 200): Response
    {
        try {
            return Json::ok($response, $call(), $status);
        } catch (OtherItemException $e) {
            return Json::error($response, 'other_items.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (ClosingException $e) {
            return Json::error($response, 'other_items.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\Throwable $e) {
            return $this->mapPostingError($response, $e);
        }
    }

    /** @param array<string,mixed> $context */
    private function log(Request $request, string $action, int $id, array $context = []): void
    {
        $this->logger->log($action, $this->userId($request), 'other_item', $id, $context,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'), $this->currentSupplierId($request));
    }
}
