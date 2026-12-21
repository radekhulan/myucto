<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Export\CsvWriter;
use MyInvoice\Service\Stock\StockAcquisitionCases;
use MyInvoice\Service\Stock\StockAcquisitionReview;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;

final class StockAcquisitionCaseAction
{
    use AccountingActionSupport;
    use GuardsStockEnabled;

    public function __construct(private readonly Connection $db, private readonly StockAcquisitionCases $cases,
        private readonly StockAcquisitionReview $review) {}

    public function review(Request $request, Response $response): Response
    {
        return $this->run($request, $response, function (int $tenant) use ($request, $response): Response {
            $q = $request->getQueryParams();
            return Json::ok($response, $this->review->read(
                $tenant, self::date($q['date'] ?? date('Y-m-d')), self::string($q['kind'] ?? 'cost'),
                self::id($q['page'] ?? 1), isset($q['adjustment_id']) ? self::id($q['adjustment_id']) : null,
            ));
        });
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->run($request, $response, function (int $tenant) use ($request, $response): Response {
            $q = $request->getQueryParams();
            return Json::ok($response, $this->cases->overview(
                $tenant, self::date($q['date'] ?? date('Y-m-d')), self::id($q['page'] ?? 1),
            ));
        });
    }

    public function quote(Request $request, Response $response): Response
    {
        return $this->run($request, $response, function (int $tenant) use ($request, $response): Response {
            $q = $request->getQueryParams();
            return Json::ok($response, $this->cases->quote(
                $tenant, self::string($q['kind'] ?? null), self::id($q['line_id'] ?? null),
                self::date($q['date'] ?? date('Y-m-d')), isset($q['quantity']) ? self::string($q['quantity']) : null,
            ));
        });
    }

    public function detail(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, fn (int $tenant): Response => Json::ok($response, $this->cases->detail(
            $tenant, self::id($args['id']), self::date($request->getQueryParams()['date'] ?? date('Y-m-d')),
        )));
    }

    public function save(Request $request, Response $response): Response
    {
        return $this->run($request, $response, function (int $tenant) use ($request, $response): Response {
            $b = (array) ($request->getParsedBody() ?? []);
            return Json::ok($response, $this->cases->createDraft(
                $tenant, self::string($b['kind'] ?? null), self::id($b['line_id'] ?? null),
                self::date($b['date'] ?? null), isset($b['quantity']) ? self::string($b['quantity']) : null,
                self::string($b['evidence'] ?? null), isset($b['expected_on']) ? self::date($b['expected_on']) : null,
                isset($b['responsible_user_id']) ? self::id($b['responsible_user_id']) : null, $this->userId($request),
            ), 201);
        }, write: true);
    }

    public function confirm(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, function (int $tenant) use ($request, $response, $args): Response {
            $b = (array) ($request->getParsedBody() ?? []);
            return Json::ok($response, $this->cases->confirm(
                $tenant, self::id($args['id']), isset($b['journal_entry_id']) ? self::id($b['journal_entry_id']) : null,
                $this->userId($request),
            ));
        }, write: true);
    }

    public function recordReview(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, fn (int $tenant): Response => Json::ok($response, $this->cases->recordReview(
            $tenant, self::id($args['id']), (array) ($request->getParsedBody() ?? []), $this->userId($request),
        ), 201), write: true);
    }

    public function release(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, function (int $tenant) use ($request, $response, $args): Response {
            $b = (array) ($request->getParsedBody() ?? []);
            return Json::ok($response, $this->cases->release(
                $tenant, self::id($args['id']), self::string($b['proof_kind'] ?? null), self::id($b['proof_id'] ?? null),
                self::date($b['date'] ?? null), $this->userId($request),
            ), 201);
        }, write: true);
    }

    public function cancel(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, function (int $tenant) use ($request, $response, $args): Response {
            $b = (array) ($request->getParsedBody() ?? []);
            return Json::ok($response, $this->cases->cancel(
                $tenant, self::id($args['id']), isset($b['event_id']) ? self::id($b['event_id']) : null,
                self::date($b['date'] ?? null), $this->userId($request),
            ));
        }, write: true);
    }

    public function export(Request $request, Response $response): Response
    {
        return $this->run($request, $response, function (int $tenant) use ($request, $response): Response {
            $date = self::date($request->getQueryParams()['date'] ?? date('Y-m-d'));
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, [
                'Druh', 'Doklad', 'Rozhodné datum', 'Stáří', 'Položka', 'Dodavatel',
                'Zbývající množství', 'Zbývající Kč', 'Účet pořízení', 'Očekávaný termín',
                'Odpovědná osoba', 'Měna', 'Kurz', 'Stav',
            ], ';', '"', '');
            foreach ($this->cases->exportRows($tenant, $date) as $row) {
                fputcsv($stream, array_map(CsvWriter::safe(...), $row), ';', '"', '');
            }
            rewind($stream);
            return $response->withBody(new Stream($stream))->withHeader('Content-Type', 'text/csv; charset=utf-8')
                ->withHeader('Content-Disposition', 'attachment; filename="porizeni-zasob-' . $date . '.csv"');
        });
    }

    private function run(Request $request, Response $response, callable $work, bool $write = false): Response
    {
        $tenant = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $tenant, $response, $err)
            || !$this->requirePermission($request, $response, 'stock', AccessLevel::READ, $err)
            || !$this->requirePermission($request, $response, 'purchase_invoices', AccessLevel::READ, $err)
            || !$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $err)
            || ($write && !$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $err))) {
            return $err;
        }
        try {
            return $work($tenant);
        } catch (StockException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
    }

    private static function date(mixed $value): string
    {
        if (!is_string($value) || !IsoDate::isValid($value)) {
            throw new StockException('validation_failed', 'Zadejte platné datum ve formátu RRRR-MM-DD.', 422);
        }
        return $value;
    }

    private static function id(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new StockException('validation_failed', 'Vyberte platný záznam.', 422);
        }
        return $id;
    }

    private static function string(mixed $value): string
    {
        if (!is_string($value)) {
            throw new StockException('validation_failed', 'Zadejte požadované údaje o pořízení.', 422);
        }
        return $value;
    }
}
