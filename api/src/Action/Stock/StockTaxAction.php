<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\Tax\StockTaxAssessmentService;
use MyInvoice\Service\Stock\Tax\StockTaxGuard;
use MyInvoice\Service\Stock\Tax\StockTaxNormReclassification;
use MyInvoice\Service\Stock\Tax\StockTaxGiftReview;
use MyInvoice\Service\Stock\Tax\StockTaxRegister;
use MyInvoice\Service\Stock\Tax\StockTaxVatReview;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockTaxAction
{
    public function __construct(
        private readonly StockTaxAssessmentService $assessment,
        private readonly StockTaxRegister $register,
        private readonly StockTaxVatReview $review,
        private readonly StockTaxNormReclassification $reclassification,
        private readonly StockTaxGiftReview $giftReview,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, false, function (int $supplier) use ($request): array {
            $input = $request->getQueryParams();
            $from = StockTaxGuard::date($input['from'] ?? date('Y-01-01'));
            $to = StockTaxGuard::date($input['to'] ?? date('Y-12-31'));
            $offset = filter_var($input['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 50000]]);
            if ($offset === false || $from > $to || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 730) StockTaxGuard::invalid();
            return $this->assessment->documents($supplier, $from, $to, $offset, ($input['revalued_gifts'] ?? null) === '1');
        });
    }

    public function document(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, fn (int $supplier): array =>
            $this->assessment->document($supplier, (int) $args['id']));
    }

    public function previewVat(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, fn (int $supplier, array $body): array =>
            $this->assessment->previewVat($supplier, (int) $args['id'], $body));
    }

    public function approve(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier, array $body, int $actor) use ($request, $args): array {
            if (($body['vat_treatment'] ?? null) === 'section77'
                && !RequestAuthorization::allows($request, 'accounting.journal.post', AccessLevel::WRITE)) {
                throw new StockException('forbidden', 'K vyrovnání odpočtu potřebujete oprávnění zaúčtovat do deníku.', 403);
            }
            return ['id' => $this->assessment->approve($supplier, (int) $args['id'], $body, $actor)];
        });
    }

    public function cancel(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier, array $body, int $actor) use ($request, $args): array {
            $this->assessment->cancel($supplier, (int) $args['id'], StockTaxGuard::text($body['reason'] ?? null), $actor,
                RequestAuthorization::allows($request, 'accounting.journal.post', AccessLevel::WRITE));
            return ['cancelled' => true];
        });
    }

    public function reviewVat(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier, array $body, int $actor) use ($request, $args): array {
            if (isset($body['journal_entry_id']) && !RequestAuthorization::allows($request, 'accounting.journal.post', AccessLevel::WRITE)) {
                throw new StockException('forbidden', 'Potvrzení opravného zápisu vyžaduje oprávnění zaúčtovat do deníku.', 403);
            }
            return ['id' => $this->review->record($supplier, (int) $args['id'], $body, $actor)];
        });
    }

    public function recordReclassification(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier, array $body, int $actor) use ($request, $args): array {
            if (!RequestAuthorization::allows($request, 'accounting.journal.post', AccessLevel::WRITE)) {
                throw new StockException('forbidden', 'Potvrzení přeúčtování vyžaduje oprávnění zaúčtovat do deníku.', 403);
            }
            return ['id' => $this->reclassification->record($supplier, (int) $args['id'], $body, $actor)];
        });
    }

    public function recordGiftReview(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, fn (int $supplier, array $body, int $actor): array =>
            ['id' => $this->giftReview->record($supplier, (int) $args['id'], $body, $actor)]);
    }

    public function approveRecovery(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, fn (int $supplier, array $body, int $actor): array =>
            ['id' => $this->assessment->approveRecovery($supplier, (int) $args['id'], $body, $actor)]);
    }

    public function cancelRecovery(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier, array $body, int $actor) use ($args): array {
            $this->assessment->cancelRecovery($supplier, (int) $args['id'], StockTaxGuard::text($body['reason'] ?? null), $actor);
            return ['cancelled' => true];
        });
    }

    public function norms(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, false, fn (int $supplier): array =>
            $this->register->norms($supplier, StockTaxGuard::date($request->getQueryParams()['date'] ?? date('Y-m-d'))));
    }

    public function approveNorm(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, true, fn (int $supplier, array $body, int $actor): array =>
            ['id' => $this->register->createNorm($supplier, $body, $actor)]);
    }

    public function allowances(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, false, fn (int $supplier): array =>
            $this->register->allowances($supplier, StockTaxGuard::date($request->getQueryParams()['date'] ?? date('Y-m-d'))));
    }

    public function approveAllowance(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::allows($request, 'accounting.journal.post', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'K zaúčtování opravné položky zásob potřebujete oprávnění zaúčtovat do deníku.', 403);
        }
        return $this->handle($request, $response, true, fn (int $supplier, array $body, int $actor): array =>
            ['id' => $this->register->postAllowance($supplier, $body, $actor)]);
    }

    private function handle(Request $request, Response $response, bool $write, callable $work): Response
    {
        if (!RequestAuthorization::canAccessStockTax($request, $write ? AccessLevel::WRITE : AccessLevel::READ)) {
            return Json::error($response, 'forbidden', 'K daňovému posouzení zásob potřebujete oprávnění ke skladu a účetnictví.', 403);
        }
        $supplier = SupplierGuard::currentId($request);
        if ($supplier <= 0) return Json::error($response, 'supplier_required', 'Vyberte firmu.', 400);
        $body = (array) $request->getParsedBody();
        if ($write && ($body['supplier_id'] ?? null) !== $supplier) {
            return Json::error($response, 'supplier_context_changed', 'Při práci s daňovým posouzením se změnila firma.', 409);
        }
        $actor = (int) ($request->getAttribute(AuthMiddleware::ATTR_USER, [])['id'] ?? 0);
        try {
            return Json::ok($response, $work($supplier, $body, $actor));
        } catch (StockException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus, $error->details);
        } catch (PostingException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus, $error->context);
        } catch (\PDOException $error) {
            if (TransactionFailure::lockConflict($error) || (int) ($error->errorInfo[1] ?? 0) === 1062) {
                return Json::error($response, 'stock_tax_conflict', 'Údaje mezitím změnila jiná operace. Obnovte přehled a zkontrolujte podklady.', 409);
            }
            throw $error;
        }
    }
}
