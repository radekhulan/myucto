<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting\Closing;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftQueryService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6FundingTakeover;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PeriodFundingService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Fondy a vazby financování uložené k období (#402 bod 8); jen přihlášená relace. Seznam, historie a zrušení jsou společné
 * s rozhodnutími ({@see J6PeriodRecordAction}).
 *
 *   POST …/nonprofit-tax/drafts/{draftId}/period-funding/{pool|link}/{save|apply}-plan  náhled uložení nebo použití
 *   POST …/nonprofit-tax/drafts/{draftId}/period-funding/{pool|link}/{save|apply}       zápis další dávky
 *   POST …/nonprofit-tax/drafts/{draftId}/period-funding/take-plan                      změny od uložení před převzetím k úpravě
 *   POST …/nonprofit-tax/drafts/{draftId}/period-funding/take                           převzetí k úpravě
 *   POST …/nonprofit-tax/drafts/{draftId}/funding-takeover-plan                         náhled převzetí průběžného čerpání z Grantů
 *   POST …/nonprofit-tax/drafts/{draftId}/funding-takeover                              zápis převzetí do konceptu
 *   GET  …/nonprofit-tax/drafts/{draftId}/period-funding/missing                        uložené, které koncept platně nepoužívá
 */
final class J6PeriodFundingAction
{
    use AccountingActionSupport;

    private const array KEYS = ['pool' => '/^(revenue|expense)\|line:[1-9][0-9]{0,17}$/D', 'link' => '/^line:[1-9][0-9]{0,17}\|line:[1-9][0-9]{0,17}$/D'];

    public function __construct(
        private readonly J6PeriodFundingService $service,
        private readonly J6AssessmentDraftQueryService $queries,
        private readonly J6FundingTakeover $takeover,
    ) {}

    public function plan(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier) use ($request, $args): array {
            $body = self::body($request, ['revision', 'replace', 'key', 'offset'], ['revision']);
            return self::translated($this->service->plan($args['kind'], $args['mode'], $this->context($request, $supplier, $args, $body['revision'])[0],
                self::flag($body), self::key($args['kind'], $body), self::count($body['offset'] ?? 0)));
        });
    }

    public function write(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier) use ($request, $args): array {
            $body = self::body($request, ['revision', 'replace', 'key', 'expected_head', 'check'], ['revision', 'expected_head', 'check']);
            if (!is_string($body['check'])) throw new \InvalidArgumentException('Source check is invalid.');
            return self::translated($this->service->write($args['kind'], $args['mode'], $this->context($request, $supplier, $args, $body['revision'])[0],
                self::flag($body), self::count($body['expected_head']), $body['check'], self::key($args['kind'], $body)));
        });
    }

    public function takePlan(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier) use ($request, $args): array {
            $body = self::body($request, ['revision', 'record_id', 'offset'], ['revision', 'record_id']);
            return $this->service->takePlan($this->context($request, $supplier, $args, $body['revision'])[0], self::positive($body['record_id']), self::count($body['offset'] ?? 0));
        });
    }

    public function take(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier) use ($request, $args): array {
            $body = self::body($request, ['revision', 'record_id', 'replace', 'expected_head'], ['revision', 'record_id', 'expected_head']);
            return $this->service->take($this->context($request, $supplier, $args, $body['revision'])[0], self::positive($body['record_id']),
                self::flag($body), self::count($body['expected_head']));
        });
    }

    public function takeoverPlan(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier) use ($request, $args): array {
            $body = self::body($request, ['revision', 'sources', 'choices'], ['revision', 'sources']);
            return $this->takeover->plan($this->context($request, $supplier, $args, $body['revision'])[0], self::ids($body['sources'], true), self::choices($body['choices'] ?? []));
        });
    }

    public function takeover(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function (int $supplier) use ($request, $args): array {
            $body = self::body($request, ['revision', 'sources', 'choices', 'hash'], ['revision', 'sources', 'hash']);
            if (!is_string($body['hash'])) throw new \InvalidArgumentException('Takeover hash is invalid.');
            return $this->takeover->write($this->context($request, $supplier, $args, $body['revision'])[0], self::ids($body['sources'], true), self::choices($body['choices'] ?? []), $body['hash']);
        });
    }

    public function missing(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function (int $supplier) use ($request, $args): array {
            $offset = $request->getQueryParams()['offset'] ?? '0';
            if (!is_string($offset) || preg_match('/^(0|[1-9][0-9]{0,8})$/D', $offset) !== 1) throw new \InvalidArgumentException('Page bounds are invalid.');
            [$context, $draft] = $this->context($request, $supplier, $args, null);
            return $this->service->missingPage($context, $draft, $this->service->missing($context, $draft, false), (int) $offset);
        });
    }

    /** @return array{0:J6DraftContext, 1:array<string,mixed>} */
    private function context(Request $request, int $supplier, array $args, mixed $revision): array
    {
        $actor = self::positive($this->userId($request));
        $draft = $this->queries->get($supplier, (int) $args['periodId'], (int) $args['draftId'], $actor);
        if ($revision !== null && self::positive($revision) !== $draft['revision_no']) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_changed', 'Koncept posouzení se změnil. Načtěte jej znovu.', 409);
        }
        return [new J6DraftContext($supplier, $draft['period_id'], $draft['id'], $draft['revision_no'], $actor, $draft['source_input_hash']), $draft];
    }

    /** Hlášky odmítnutých záznamů jdou v odpovědi 200, ne přes Json::error: přeloží se stejně jako chyba náhledu. */
    private static function translated(array $result): array
    {
        foreach ($result['items'] as &$item) {
            if ($item['error'] !== null) $item['error']['message'] = ErrorCatalog::lookup($item['error']['message'], Locale::current());
        }
        return $result;
    }

    /** @return list<int> */
    private static function ids(mixed $ids, bool $required): array
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 50 || ($required && $ids === []) || count(array_unique($ids, SORT_REGULAR)) !== count($ids)) throw new \InvalidArgumentException('Funding sources are invalid.');
        return array_map(self::positive(...), $ids);
    }

    /** @return array{links:array<string,string>,sources:array<int,string>,pools:list<int>} */
    private static function choices(mixed $choices): array
    {
        if (!is_array($choices) || array_diff(array_keys($choices), ['links', 'sources', 'pools']) !== []) throw new \InvalidArgumentException('Takeover choices are invalid.');
        $choices += ['links' => [], 'sources' => [], 'pools' => []];
        foreach (['links' => self::KEYS['link'], 'sources' => '/^[1-9][0-9]{0,17}$/D'] as $field => $pattern) {
            if (!is_array($choices[$field])) throw new \InvalidArgumentException('Takeover choices are invalid.');
            foreach ($choices[$field] as $key => $choice) if (preg_match($pattern, (string) $key) !== 1 || !in_array($choice, J6FundingTakeover::CHOICES, true)) throw new \InvalidArgumentException('Takeover choices are invalid.');
        }
        return ['pools' => self::ids($choices['pools'], false)] + $choices;
    }

    private static function key(string $kind, array $body): ?string
    {
        $key = $body['key'] ?? null;
        if ($key !== null && (!is_string($key) || preg_match(self::KEYS[$kind], $key) !== 1)) throw new \InvalidArgumentException('Period funding key is invalid.');
        return $key;
    }

    private static function flag(array $body): bool
    {
        $value = $body['replace'] ?? false;
        return is_bool($value) ? $value : throw new \InvalidArgumentException('Replace flag is invalid.');
    }

    private static function count(mixed $value): int
    {
        return is_int($value) && $value >= 0 ? $value : throw new \InvalidArgumentException('Non-negative integer is required.');
    }

    private static function positive(mixed $value): int
    {
        return is_int($value) && $value > 0 ? $value : throw new \InvalidArgumentException('Positive integer is required.');
    }

    private static function body(Request $request, array $allowed, array $required): array
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || array_diff(array_keys($body), $allowed) !== [] || array_any($required, static fn (string $field): bool => !isset($body[$field]))) {
            throw new \InvalidArgumentException('Request fields are invalid.');
        }
        return $body;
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
