<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting\Closing;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxPeriodRecordRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftQueryService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PeriodRecordService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceGroupKey;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Rozhodnutí daňového posouzení uložená k období (#402 bod 8); jen přihlášená relace.
 *
 *   GET  …/nonprofit-tax/period-records                             platné záznamy období, `state=cancelled` zrušené
 *   GET  …/nonprofit-tax/period-records/{recordId}/history          verze jednoho záznamu
 *   POST …/nonprofit-tax/period-records/cancel                      zrušení (koncept není potřeba)
 *   POST …/nonprofit-tax/drafts/{draftId}/period-records/{mode}-plan  krok náhledu uložení nebo použití
 *   POST …/nonprofit-tax/drafts/{draftId}/period-records/{mode}       zápis jednoho kroku
 *   GET  …/nonprofit-tax/drafts/{draftId}/period-records/vanished   uložené záznamy, které v podkladech už nejsou
 */
final class J6PeriodRecordAction
{
    use AccountingActionSupport;

    private const int NOTE_MAX = 500;

    public function __construct(
        private readonly J6PeriodRecordService $service,
        private readonly NonprofitTaxPeriodRecordRepository $records,
        private readonly J6AssessmentDraftQueryService $queries,
        private readonly AccountingPeriodRepository $periods,
    ) {}

    public function list(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function (int $supplier) use ($request, $args): array {
            $period = $this->period($supplier, $args);
            $limit = self::queryInt($request, 'limit', 100, 1, 500);
            $kind = $request->getQueryParams()['kind'] ?? null;
            if ($kind !== null && !is_string($kind)) throw new \InvalidArgumentException('Record kind is invalid.');
            $state = $request->getQueryParams()['state'] ?? 'active';
            if (!in_array($state, ['active', 'cancelled'], true)) throw new \InvalidArgumentException('Record state is invalid.');
            $posture = self::filter($request, 'posture');
            $group = self::filter($request, 'group');
            if ($group !== null) {
                J6SourceGroupKey::decode($group);
                if ($kind === 'activity') throw new \InvalidArgumentException('Activities have no source group.');
            }
            // Stav období před řádky: novější stav, než jaký nesou řádky, by dovolil přepsat neviděnou změnu.
            $head = $this->records->head($supplier, $period);
            $rows = $this->records->page($supplier, $period, $posture, $kind, self::queryInt($request, 'after', 0, 0, PHP_INT_MAX), $limit, $group, $state);
            return ['head' => $head, 'rows' => $this->service->views($supplier, $period, $rows),
                'next' => count($rows) === $limit ? $rows[array_key_last($rows)]['id'] : null];
        });
    }

    public function history(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, fn (int $supplier): array => ['versions' => array_map(J6PeriodRecordService::view(...),
            $this->records->history($supplier, $this->period($supplier, $args), self::positive((int) $args['recordId'])))]);
    }

    public function cancel(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier) use ($request, $args): array {
            $body = self::body($request, ['ids', 'note', 'expected_head'], ['ids', 'note', 'expected_head']);
            $note = $body['note'];
            if (!is_string($note) || trim($note) === '' || mb_strlen(trim($note)) > self::NOTE_MAX) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_period_record_note', 'Uveďte důvod zrušení, nejvýše 500 znaků.', 422, 'note');
            }
            if (!is_array($body['ids']) || !array_is_list($body['ids'])) throw new \InvalidArgumentException('Record ids are invalid.');
            return ['head' => $this->service->cancel($supplier, (int) $args['periodId'], array_map(self::positive(...), $body['ids']), trim($note),
                self::head($body['expected_head']), $this->actor($request))];
        });
    }

    public function plan(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier) use ($request, $args): array {
            $body = self::body($request, ['revision', 'group', 'source_ids', 'after', 'replace', 'expected_head'], ['revision']);
            return self::translated($this->service->plan($args['mode'], $this->context($request, $supplier, $args, $body['revision']), self::scope($body),
                self::after($body), self::flag($body), isset($body['expected_head']) ? self::head($body['expected_head']) : null));
        });
    }

    public function write(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier) use ($request, $args): array {
            $body = self::body($request, ['revision', 'group', 'source_ids', 'after', 'replace', 'expected_head', 'check'], ['revision', 'expected_head', 'check']);
            if (!is_string($body['check'])) throw new \InvalidArgumentException('Source check is invalid.');
            return self::translated($this->service->write($args['mode'], $this->context($request, $supplier, $args, $body['revision']), self::scope($body),
                self::after($body), self::flag($body), self::head($body['expected_head']), $body['check']));
        });
    }

    public function vanished(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function (int $supplier) use ($request, $args): array {
            $context = $this->context($request, $supplier, $args, null);
            $check = $request->getQueryParams()['check'] ?? null;
            if ($check !== null && !is_string($check)) throw new \InvalidArgumentException('Source check is invalid.');
            $head = $this->records->head($supplier, $context->periodId);
            return $this->service->vanished($context, self::queryInt($request, 'after', 0, 0, PHP_INT_MAX), self::queryInt($request, 'limit', 500, 1, 500), $check) + ['head' => $head];
        });
    }

    private function context(Request $request, int $supplier, array $args, mixed $revision): J6DraftContext
    {
        $draft = $this->queries->get($supplier, (int) $args['periodId'], (int) $args['draftId'], $this->actor($request));
        if ($revision !== null && self::positive($revision) !== $draft['revision_no']) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_changed', 'Koncept posouzení se změnil. Načtěte jej znovu.', 409);
        }
        return new J6DraftContext($supplier, $draft['period_id'], $draft['id'], $draft['revision_no'], $this->actor($request), $draft['source_input_hash']);
    }

    private static function filter(Request $request, string $name): ?string
    {
        $value = $request->getQueryParams()[$name] ?? null;
        if ($value !== null && (!is_string($value) || preg_match('/^[\x21-\x7e]{1,500}$/D', $value) !== 1)) throw new \InvalidArgumentException('Period record filter is invalid.');
        return $value;
    }

    private function period(int $supplier, array $args): int
    {
        if ($this->periods->findById($supplier, (int) $args['periodId']) === null) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_period_not_found', 'Účetní období nebylo nalezeno.', 404);
        }
        return (int) $args['periodId'];
    }

    /** Hlášky odmítnutých řádků jdou v odpovědi 200, ne přes Json::error: přeloží se stejně jako chyba náhledu. */
    private static function translated(array $result): array
    {
        foreach ($result['items'] as &$item) {
            if ($item['error'] !== null) $item['error']['message'] = ErrorCatalog::lookup($item['error']['message'], Locale::current());
        }
        return $result;
    }

    /** @return array{group:?string, source_ids:?list<string>} */
    private static function scope(array $body): array
    {
        $group = $body['group'] ?? null;
        $ids = $body['source_ids'] ?? null;
        if (($group !== null && !is_string($group)) || ($ids !== null && !is_array($ids))) throw new \InvalidArgumentException('Period record scope is invalid.');
        return ['group' => $group, 'source_ids' => $ids];
    }

    private static function after(array $body): ?int
    {
        $after = $body['after'] ?? null;
        return $after === null || is_int($after) ? $after : throw new \InvalidArgumentException('Cursor is invalid.');
    }

    private static function flag(array $body): bool
    {
        $value = $body['replace'] ?? false;
        return is_bool($value) ? $value : throw new \InvalidArgumentException('Replace flag is invalid.');
    }

    private static function head(mixed $value): int
    {
        return is_int($value) && $value >= 0 ? $value : throw new \InvalidArgumentException('Expected head is invalid.');
    }

    private static function positive(mixed $value): int
    {
        return is_int($value) && $value > 0 ? $value : throw new \InvalidArgumentException('Positive integer is required.');
    }

    private static function queryInt(Request $request, string $key, int $default, int $minimum, int $maximum): int
    {
        $value = $request->getQueryParams()[$key] ?? $default;
        if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value) === 1) $value = filter_var($value, FILTER_VALIDATE_INT);
        return is_int($value) && $value >= $minimum && $value <= $maximum ? $value : throw new \InvalidArgumentException('Page bounds are invalid.');
    }

    private static function body(Request $request, array $allowed, array $required): array
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || array_diff(array_keys($body), $allowed) !== [] || array_any($required, static fn (string $field): bool => !isset($body[$field]))) {
            throw new \InvalidArgumentException('Request fields are invalid.');
        }
        return $body;
    }

    private function actor(Request $request): int
    {
        return self::positive($this->userId($request));
    }

    private function handle(Request $request, Response $response, bool $write, callable $work): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::error($response, 'nonprofit_tax_session_only', 'Koncept daňového posouzení vyžaduje přihlášenou relaci.', 403);
        }
        if (!($write ? $this->requireClose($request, $response, $error) : $this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $error))) return $error;
        try {
            return Json::ok($response, $work($this->currentSupplierId($request)))
                ->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Content-Type-Options', 'nosniff');
        } catch (NonprofitTaxAssessmentException | TaxReturnException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus,
                $error instanceof NonprofitTaxAssessmentException ? $error->details() : []);
        } catch (\InvalidArgumentException) {
            return Json::error($response, 'invalid_input', 'Požadavek na daňové posouzení není platný.', 400);
        }
    }
}
