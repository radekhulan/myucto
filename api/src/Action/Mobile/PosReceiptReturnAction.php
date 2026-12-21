<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Action\Invoice\IssueInvoiceAction;
use MyInvoice\Action\Invoice\MarkPaidAction;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Cash\CashSettlementService;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Eet\EetCommandException;
use MyInvoice\Service\Eet\EetCorrectionService;
use MyInvoice\Service\Eet\EetDeviceRepository;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Eet\IdempotencyConflictException;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Mobile\PosReceiptReturns;
use MyInvoice\Service\Mobile\QuickReceiptException;
use MyInvoice\Service\Pos\PosTerminalReversal;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as ActionResponse;

final class PosReceiptReturnAction
{
    public function __construct(
        private readonly PosReceiptReturns $returns,
        private readonly IssueInvoiceAction $issue,
        private readonly MarkPaidAction $markPaid,
        private readonly CashSettlementService $cash,
        private readonly EetCorrectionService $corrections,
        private readonly EetDeviceRepository $devices,
        private readonly ClockInterface $clock,
        private readonly IpMatcher $ipMatcher,
        private readonly PosTerminalReversal $reversals,
        private readonly DocumentLockService $documentLocks,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        if (RequestAuthorization::isClientType($request) || RequestAuthorization::isBearerAuth($request)) {
            return self::forbidden($response);
        }
        $query = $request->getQueryParams();
        $search = is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 60) : '';
        $deviceId = filter_var($query['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (array_key_exists('device_id', $query) && $deviceId === false) {
            return Json::error($response, 'validation', 'Neplatné pokladní zařízení.', 422);
        }
        if (isset($query['return_view'])) {
            if (!self::mayReturn($request) || !RequestAuthorization::allows($request, 'invoices', AccessLevel::READ)) {
                return self::forbidden($response);
            }
            $cursor = [];
            foreach (['before_receipt', 'before_credit'] as $field) {
                if (isset($query[$field])) {
                    $cursor[$field] = filter_var($query[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                }
            }
            if (!in_array($query['return_view'], ['open', 'paid'], true) || count($cursor) === 1 || in_array(false, $cursor, true)) {
                return Json::error($response, 'validation', 'Neplatný výběr vratek nebo stránka.', 422);
            }
            $history = $this->returns->returnHistory(SupplierGuard::currentId($request), $search, $deviceId ?: null,
                $query['return_view'] === 'paid', $cursor['before_receipt'] ?? null, $cursor['before_credit'] ?? null);
            $history['items'] = $this->withEet($request, $history['items']);
            return Json::ok($response, $history);
        }
        return Json::ok($response, ['items' => $this->returns->list(
            SupplierGuard::currentId($request), $search, $deviceId ?: null,
        )]);
    }

    public function detail(Request $request, Response $response, array $args): Response
    {
        if (RequestAuthorization::isClientType($request) || RequestAuthorization::isBearerAuth($request)) {
            return self::forbidden($response);
        }
        try {
            $data = $this->returns->detail(SupplierGuard::currentId($request), (int) $args['id']);
            $data['allow_return'] = $data['allow_return'] && self::mayReturn($request)
                && !$this->reversals->blocksManual(SupplierGuard::currentId($request), (int) $args['id']);
            $data['cash_available'] = $data['cash_available'] && self::mayPayCash($request);
            $data['requires_eet_device'] = $this->requiresEetDevice(SupplierGuard::currentId($request), $data['invoice_id']);
            $data['may_correct_eet'] = RequestAuthorization::allows($request, 'eet.correct', AccessLevel::WRITE);
            foreach ($data['returns'] as &$return) {
                if ($return['status'] !== 'paid') {
                    $plan = $this->reversals->plan(SupplierGuard::currentId($request), (int) $args['id'], $return['invoice_id']);
                    if ($plan !== null) {
                        $return['terminal_reversal'] = $plan['state'];
                    }
                }
            }
            unset($return);
            $data['returns'] = $this->withEet($request, $data['returns']);
            return Json::ok($response, $data);
        } catch (QuickReceiptException $e) {
            return self::failure($response, $e);
        }
    }

    public function prepare(Request $request, Response $response, array $args): Response
    {
        if (!self::mayReturn($request)) {
            return self::forbidden($response);
        }
        $body = (array) $request->getParsedBody();
        if (($body['channel'] ?? null) === 'cash' && !self::mayPayCash($request)) {
            return self::forbidden($response);
        }
        try {
            $supplierId = SupplierGuard::currentId($request);
            $today = EetValues::local($this->clock->now())->format('Y-m-d');
            $result = $this->returns->prepare($supplierId, self::userId($request),
                (int) $args['id'], $request->getHeaderLine('Idempotency-Key'), $body, $today);
            if (($result['status'] ?? null) !== 'paid') {
                $this->preflight($request, $supplierId, (int) $args['id'], (int) $result['invoice_id'], $body, $today);
            }
            return Json::ok($response, $result);
        } catch (QuickReceiptException | EetCommandException $e) {
            return self::failure($response, $e);
        } catch (IdempotencyConflictException $e) {
            return Json::error($response, 'idempotency_conflict', $e->getMessage(), 409);
        }
    }

    public function complete(Request $request, Response $response, array $args): Response
    {
        if (!self::mayReturn($request)) {
            return self::forbidden($response);
        }
        try {
            return $this->returns->synchronized((int) $args['id'], fn (): Response => $this->completeLocked(
                $request, $response, (int) $args['id'], (int) $args['credit'],
            ));
        } catch (QuickReceiptException | EetCommandException $e) {
            return self::failure($response, $e);
        }
    }

    private function completeLocked(Request $request, Response $response, int $receiptId, int $creditId): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        $prepared = $this->returns->prepared($supplierId, $receiptId, $creditId);
        $channel = $prepared['channel'];
        if ($channel === 'cash' && !self::mayPayCash($request)) {
            return self::forbidden($response);
        }
        if ($prepared['status'] === 'paid') {
            return Json::ok($response, $this->present($request, $prepared));
        }

        $now = EetValues::local($this->clock->now());
        $body = (array) $request->getParsedBody();
        $terminalAction = $body['terminal_action'] ?? null;
        if ($terminalAction !== null && !in_array($terminalAction, ['start', 'verify'], true)) {
            throw QuickReceiptException::validation('Neplatný postup storna.', 'terminal_action');
        }
        if ($terminalAction === null) {
            if ($this->reversals->blocksManual($supplierId, $receiptId)) {
                throw new QuickReceiptException('pos_reversal_manual_blocked', 'Nejdřív dořešte storno původní terminálové platby.', 409);
            }
        } else {
            if ($channel !== 'card_terminal') {
                throw QuickReceiptException::validation('Storno lze provést jen u vratky kartou.', 'terminal_action');
            }
            $plan = $this->reversals->plan($supplierId, $receiptId, $creditId);
            if ($terminalAction === 'start' && ($plan['state'] ?? null) === 'available') {
                $this->deviceId($request, $supplierId, $receiptId, $channel, ['device_id' => $plan['device_id']], $now->format('Y-m-d'));
                $this->assertOpenDate($supplierId, $now->format('Y-m-d'));
            }
            $plan = $this->reversals->settle($supplierId, $receiptId, $creditId, self::userId($request), $terminalAction === 'start');
            if (($plan['state'] ?? null) !== 'confirmed') {
                return Json::ok($response, $this->present($request, $prepared) + ['terminal_reversal' => $plan['state'] ?? null]);
            }
            $prepared = $this->returns->prepared($supplierId, $receiptId, $creditId);
            if ($prepared['status'] === 'paid') {
                return Json::ok($response, $this->present($request, $prepared));
            }
            // Peníze už se na kartu vrátily: dokončení nesmí znovu odmítnout zařízení ani oprávnění,
            // která platila při spuštění storna na terminálu.
            $now = EetValues::local($this->clock->now());
            $settledDevice = isset($plan['device_id']) ? (int) $plan['device_id'] : null;
        }

        $deviceId = isset($settledDevice)
            ? ($this->requiresEetDevice($supplierId, $this->returns->detail($supplierId, $receiptId)['invoice_id']) ? $settledDevice : null)
            : $this->deviceId($request, $supplierId, $receiptId, $channel, $body, $now->format('Y-m-d'));
        if ($channel === 'cash' && $deviceId !== null) {
            $mapped = $this->devices->find($supplierId, $deviceId)['cash_register_id'] ?? null;
            if ($mapped !== null && $mapped !== (int) $prepared['cash_register_id']) {
                throw QuickReceiptException::validation('Vybrané zařízení EET používá jinou účetní pokladnu než vratka.', 'device_id');
            }
        }
        $internal = new ActionResponse();
        $cashDocumentId = null;
        if ($prepared['status'] === 'draft') {
            $this->returns->useCurrentDraftDate($supplierId, $creditId, $now->format('Y-m-d'));
            $issued = ($this->issue)($request->withAttribute(IssueInvoiceAction::CASH_SETTLEMENT_EET_DEVICE_ID, $deviceId),
                $internal, ['id' => $creditId]);
            if ($issued->getStatusCode() >= 400) {
                return $issued;
            }
            $data = json_decode((string) $issued->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $cashDocumentId = $data['_cash_settlement']['cash_document_id'] ?? null;
            $prepared = $this->returns->prepared($supplierId, $receiptId, $creditId);
            if ($prepared['status'] === 'paid') {
                return Json::ok($response, $this->present($request, $prepared) + ['cash_document_id' => $cashDocumentId]);
            }
        }

        if ($channel === 'cash') {
            $settlement = $this->cash->maybeSettle($supplierId, 'invoice', $creditId, self::userId($request),
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $deviceId, $now->format('Y-m-d'));
            $cashDocumentId = $settlement['cash_document_id'];
            if (!in_array($settlement['status'], [CashSettlementService::CREATED, CashSettlementService::UNCHANGED], true)) {
                return Json::error($response, 'pos_return_cash_incomplete',
                    'Dobropis je vystavený, výdaj z pokladny se nepodařilo zapsat. Neopakujte fyzické vyplacení.',
                    409, ['credit_note_id' => $creditId, 'reason' => $settlement['reason']]);
            }
        } else {
            $paymentBody = $channel === 'bank_transfer'
                ? ['eet_context' => 'remote_transfer']
                : ['channel' => 'card_terminal', 'contact_context' => 'in_person', 'eet_device_id' => $deviceId];
            $paid = ($this->markPaid)($request->withParsedBody($paymentBody + ['paid_at' => $now->format('Y-m-d')]),
                new ActionResponse(), ['id' => $creditId]);
            if ($paid->getStatusCode() >= 400) {
                return $paid;
            }
        }
        $result = $this->returns->prepared($supplierId, $receiptId, $creditId);
        return Json::ok($response, $this->present($request, $result) + ['cash_document_id' => $cashDocumentId]);
    }

    /**
     * Stejné kontroly jako při dokončení, ale ještě před fyzickým vyplacením peněz: zařízení
     * a oprávnění k opravě EET, pokladna a povolené vyplacení a otevřené období. Vratku kartou
     * přes terminál kontroluje krok `start` před spuštěním storna na terminálu.
     */
    private function preflight(Request $request, int $supplierId, int $receiptId, int $creditId, array $body, string $today): void
    {
        $prepared = $this->returns->prepared($supplierId, $receiptId, $creditId);
        if ($prepared['status'] === 'paid' || ($prepared['channel'] === 'card_terminal'
            && $this->reversals->plan($supplierId, $receiptId, $creditId) !== null)) {
            return;
        }
        $this->assertOpenDate($supplierId, $today);
        if (isset($body['device_id'])) {
            $this->deviceId($request, $supplierId, $receiptId, $prepared['channel'], $body, $today);
        } elseif ($prepared['channel'] !== 'bank_transfer'
            && $this->requiresEetDevice($supplierId, $this->returns->detail($supplierId, $receiptId)['invoice_id'])
            && !RequestAuthorization::allows($request, 'eet.correct', AccessLevel::WRITE)) {
            throw new QuickReceiptException('forbidden', 'K vrácení evidované tržby chybí oprávnění oprav EET.', 403);
        }
    }

    private function deviceId(Request $request, int $supplierId, int $receiptId, string $channel, array $body, string $today): ?int
    {
        if ($channel === 'bank_transfer') {
            return null;
        }
        $original = $this->returns->detail($supplierId, $receiptId);
        if (!$this->requiresEetDevice($supplierId, $original['invoice_id'])) {
            return null;
        }
        if (!RequestAuthorization::allows($request, 'eet.correct', AccessLevel::WRITE)) {
            throw new QuickReceiptException('forbidden', 'K vrácení evidované tržby chybí oprávnění oprav EET.', 403);
        }
        $id = filter_var($body['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $device = $id ? $this->devices->find($supplierId, $id) : null;
        if ($device === null || !$device['active'] || ($device['pos_profile'] ?? null) === \MyInvoice\Service\Pos\PosDeviceProfile::Kitchen->value
            || $device['unit_number'] <= 0 || $device['unit_valid_from'] > $today
            || ($device['unit_valid_to'] !== null && $device['unit_valid_to'] < $today)) {
            throw QuickReceiptException::validation('Vyberte platné pokladní zařízení EET pro vratku.', 'device_id');
        }
        return $id;
    }

    private function assertOpenDate(int $supplierId, string $day): void
    {
        $lock = $this->documentLocks->forDate($supplierId, $day);
        if ($lock->inClosedPeriod || $lock->inClosingPeriod || $lock->dateLocked) {
            throw new QuickReceiptException('period_closed', 'Pro tento den je účetní období uzamčené.', 409);
        }
    }

    private function requiresEetDevice(int $supplierId, int $originalId): bool
    {
        $refundable = $this->corrections->refundableForInvoice($supplierId, $originalId);
        return EetValues::toCents((string) $refundable['remaining_czk']) > 0;
    }

    private function present(Request $request, array $prepared): array
    {
        return $this->withEet($request, [PosReceiptReturns::present($prepared)])[0];
    }

    private function withEet(Request $request, array $rows): array
    {
        if (!RequestAuthorization::allows($request, 'eet', AccessLevel::READ)
            || !RequestAuthorization::allows($request, 'invoices', AccessLevel::READ)) {
            return $rows;
        }
        return $this->returns->withEetCorrections(SupplierGuard::currentId($request), $rows);
    }

    private static function userId(Request $request): int
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        return (int) ($user['id'] ?? 0);
    }

    private static function mayReturn(Request $request): bool
    {
        return !RequestAuthorization::isBearerAuth($request) && RequestAuthorization::canIssueQuickReceipt($request)
            && RequestAuthorization::allows($request, 'invoices.cancel', AccessLevel::WRITE);
    }

    private static function mayPayCash(Request $request): bool
    {
        return RequestAuthorization::allows($request, 'cash.document.write', AccessLevel::WRITE);
    }

    private static function forbidden(Response $response): Response
    {
        return Json::error($response, 'forbidden', 'K vratce chybí potřebné oprávnění.', 403);
    }

    private static function failure(Response $response, QuickReceiptException|EetCommandException $e): Response
    {
        return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
    }
}
