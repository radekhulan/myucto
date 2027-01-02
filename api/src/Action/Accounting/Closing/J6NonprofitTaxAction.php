<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting\Closing;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxPeriodRecordRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentConfirmationService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDocumentRenderer;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftQueryService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentReadService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentWithdrawalService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftSourceStaleness;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftAvailability;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftGate;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftRestorePlanner;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6GroupTemplateCheck;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6HttpCursor;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6LegacyAssessmentConversionService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6LegalProfileMatch;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PeriodFundingService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PeriodRecordService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReceiptCandidates;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFindingService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilter;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilterScan;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceGroupKey;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceGroupScan;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourcePageContext;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxDecisionSchema;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxTitleSuggestion;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotCursor;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Stream;

final class J6NonprofitTaxAction
{
    use AccountingActionSupport;

    private const COLLECTIONS = ['decisions' => 'decisionPage', 'activities' => 'activityPage',
        'funding-pools' => 'fundingPoolPage', 'funding-links' => 'fundingLinkPage'];
    private const PATCHES = ['decisions' => 'patchDecisions', 'activities' => 'patchActivities',
        'funding-pools' => 'patchFundingPools', 'funding-links' => 'patchFundingLinks'];
    /** Sloupce stránky kolekce s identifikátory řádků deníku, ke kterým odpověď přidá mapu `lines`. */
    private const COLLECTION_LINES = ['decisions' => ['source_id'], 'funding-pools' => ['anchor'], 'funding-links' => ['source_id', 'cost_id']];
    /**
     * Stránky náhledu a zmrazeného posouzení s mapou `lines` a jejich sloupce s identifikátory řádků deníku:
     * rozhodnutí (zdroj, fond, člen, vazba), pokrytí (zdroj), čerpání a historie fondu (kotva, člen) a reference
     * financování (řádek podkladu dřívějšího období, `id`).
     */
    private const LINE_COLUMNS = ['decision' => ['source_id', 'anchor', 'member_id', 'cost_id'], 'coverage' => ['source_id'],
        'usage' => ['anchor', 'member_id'], 'funding_history' => ['anchor', 'member_id'], 'funding_reference' => ['id']];
    /** Stránky náhledu s mapou `assessments` a sloupec s id posouzení dřívějšího období (zmrazené stránky tyto druhy nevystavují). */
    private const ASSESSMENT_COLUMNS = ['funding_reference' => 'reference_assessment_id', 'funding_history' => 'assessment_id'];
    /** Zmrazené stránky s mapou `lines` (jen relace). */
    private const FROZEN_LINE_KINDS = ['decision', 'coverage', 'usage'];
    private const PREVIEW_KINDS = ['decision', 'result', 'coverage', 'usage', 'funding_reference', 'funding_history', 'activity'];

    public function __construct(
        private readonly J6AssessmentDraftService $drafts,
        private readonly J6AssessmentDraftQueryService $queries,
        private readonly J6AssessmentPreviewService $previews,
        private readonly J6AssessmentConfirmationService $confirmation,
        private readonly J6AssessmentReadService $assessments,
        private readonly J6HttpCursor $cursors,
        private readonly AccountingPeriodRepository $periods,
        private readonly J6AssessmentWithdrawalService $withdrawal,
        private readonly J6LegacyAssessmentConversionService $conversion,
        private readonly J6AssessmentDocumentRenderer $documents,
        private readonly J6SourceFindingService $findings,
        private readonly J6LegalProfileMatch $legalProfiles,
        private readonly J6DraftGate $gate,
        private readonly J6DraftSourceStaleness $staleness,
        private readonly J6SourcePageContext $sourceContext,
        private readonly J6SourceFilterScan $filterScan,
        private readonly J6SourceGroupScan $groupScan,
        private readonly J6GroupTemplateCheck $groupCheck,
        private readonly J6ReceiptCandidates $receiptCandidates,
        private readonly J6PeriodFundingService $periodFunding,
        private readonly NonprofitTaxPeriodRecordRepository $periodRecords,
        private readonly \MyInvoice\Infrastructure\Database\Connection $db,
        private readonly ActivityLogger $activity,
        private readonly IpMatcher $ipMatcher,
        private readonly LoggerInterface $log,
    ) {}

    public function source(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, fn(int $supplier): array =>
            $this->assessments->currentSourceHeader($supplier, (int) $args['periodId']));
    }

    /** Souhrn zjištění podkladů období po účtu a kódu; jeden průchod podkladů na vyžádání. */
    public function sourceFindings(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function(int $supplier) use ($args): array {
            $period = (int) $args['periodId'];
            $this->period($supplier, $period);
            return $this->findings->summary($supplier, $period);
        }, true);
    }

    /** Stránkovaný seznam řádků podkladů se zjištěním, volitelně jen pro jeden kód a účet. */
    public function sourceFindingLines(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $period = (int) $args['periodId'];
            $this->period($supplier, $period);
            $query = $request->getQueryParams();
            $code = $this->filter($query, 'code', '/^[a-z_]{1,64}$/D');
            $account = $this->filter($query, 'account', '#^[0-9A-Za-z._/-]{1,32}$#D');
            $limit = $this->queryInt($request, 'limit', 50, 1, 200);
            // Kurzor patří k filtru: s jiným kódem, účtem nebo velikostí stránky by přeskočil řádky.
            $binding = ['actor_id' => $this->actor($request), 'supplier_id' => $supplier, 'period_id' => $period,
                'kind' => 'source_findings', 'filter' => ['code' => $code, 'account' => $account], 'limit' => $limit];
            $position = $this->after($request, $binding);
            if ($position !== null && !is_array($position)) throw new \InvalidArgumentException('Finding cursor is invalid.');
            $page = $this->findings->lines($supplier, $period, $code, $account, SnapshotCursor::fromArray($position), $limit);
            return ['rows' => $page['rows'], 'after' => $page['next_cursor'] === null ? null : $this->cursors->encode($binding, $page['next_cursor'])];
        }, true);
    }

    public function open(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, true, function(int $supplier) use ($request, $args): array {
            // Postavení v těle je volitelné: s potvrzeným profilem DPPO se převezme z něj.
            $body = $this->body($request, ['profile', 'method'], []);
            $this->profile($body);
            $draft = $this->drafts->openCurrent($supplier, (int) $args['periodId'], $body['profile'] ?? null, $body['method'] ?? null, $this->actor($request));
            return $this->envelope($request, $draft);
        });
    }

    public function currentDraft(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $period = (int) $args['periodId'];
            $hint = $this->currentInputHash($request);
            $draft = $this->queries->current($supplier, $period, $this->actor($request));
            return $draft === null ? ['draft' => null, 'capabilities' => null,
                'actions' => J6DraftAvailability::evaluate($this->gate->state($supplier, $period, null, $this->canEdit($request), false)),
                'legal_profile' => $this->legalState(null, $supplier, $period), 'decision_schema' => null] : $this->envelope($request, $draft, $this->sourceStale($draft, $hint));
        });
    }

    public function getDraft(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $hint = $this->currentInputHash($request);
            $draft = $this->draft($request, $supplier, $args);
            return $this->envelope($request, $draft, $this->sourceStale($draft, $hint));
        });
    }

    /** Náhled obnovy konceptu (#451): plán převzetí do aktuálních podkladů a postavení, do DB nezapisuje. */
    public function restorePreview(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->body($request, ['expected_revision', 'profile', 'method'], ['expected_revision']);
            $this->profile($body);
            return $this->drafts->restorePreview($supplier, (int) $args['periodId'], (int) $args['draftId'],
                $this->positive($body['expected_revision']), $body['profile'] ?? null, $body['method'] ?? null, $this->actor($request));
        });
    }

    public function restorePreviewPage(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $page = $this->queryInt($request, 'page', 0, 0, PHP_INT_MAX);
            $result = $this->drafts->restorePreviewPage($supplier, (int) $args['periodId'], (int) $args['draftId'],
                $this->actor($request), (string) $args['token'], (string) $args['kind'], $page);
            return ['kind' => (string) $args['kind']] + $result + $this->restoreContext($request, $supplier, $result['rows']);
        });
    }

    /** Obnova konceptu podle náhledu; plan_hash musí odpovídat plánu spočítanému pod zámkem. */
    public function restore(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->body($request, ['expected_revision', 'plan_hash', 'profile', 'method'], ['expected_revision', 'plan_hash']);
            $this->profile($body);
            if (!is_string($body['plan_hash'])) throw new \InvalidArgumentException('Restore plan hash is invalid.');
            $draft = $this->drafts->restore($supplier, (int) $args['periodId'], (int) $args['draftId'], $this->positive($body['expected_revision']),
                $body['plan_hash'], $body['profile'] ?? null, $body['method'] ?? null, $this->actor($request));
            $this->audit($request, 'nonprofit_tax.draft_restored', $draft, $body['expected_revision'], ['counts' => $draft['restore_counts']]);
            return $this->envelope($request, $draft);
        });
    }

    public function proposals(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $draft = $this->draft($request, $supplier, $args);
            $limit = $this->limit($request, 200);
            $binding = $this->binding($request, $draft, 'draft', 'proposals', $limit);
            $after = $this->after($request, $binding);
            if ($after !== null && !is_array($after)) throw new \InvalidArgumentException('Proposal cursor is invalid.');
            $page = $this->queries->proposalPage($this->context($request, $draft), $after, $limit);
            return $this->page($page, $binding) + $this->restoreContext($request, $supplier, self::proposalKeys($page['rows']));
        });
    }

    /** Vyřízení návrhů přenosu: použít (zapíše původní obsah do konceptu) nebo zahodit. */
    public function resolveProposals(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->body($request, ['expected_revision', 'apply', 'dismiss'], ['expected_revision']);
            $apply = $body['apply'] ?? [];
            $dismiss = $body['dismiss'] ?? [];
            if (!is_array($apply) || !array_is_list($apply) || !is_array($dismiss) || !array_is_list($dismiss)
                || count($apply) + count($dismiss) > 500) throw new \InvalidArgumentException('Proposal resolution exceeds its bound.');
            $draft = $this->drafts->resolveProposals($supplier, (int) $args['periodId'], (int) $args['draftId'],
                $this->positive($body['expected_revision']), $apply, $dismiss, $this->actor($request));
            return $this->envelope($request, $draft);
        });
    }

    public function reset(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->body($request, ['expected_revision', 'profile', 'method'], ['expected_revision']);
            $this->profile($body);
            $draft = $this->drafts->resetCurrent($supplier, (int) $args['periodId'], (int) $args['draftId'],
                $this->positive($body['expected_revision']), $body['profile'] ?? null, $body['method'] ?? null, $this->actor($request));
            $this->audit($request, 'nonprofit_tax.draft_reset', $draft, $body['expected_revision']);
            return $this->envelope($request, $draft);
        });
    }

    /**
     * Záznam provedené obnovy nebo resetu v historii, až po commitu změny: jen koncept, revize a počty, žádné částky ani texty.
     * Chyba záznamu odpověď nemění, skončí v logu aplikace.
     */
    private function audit(Request $request, string $action, array $draft, int $before, array $details = []): void
    {
        try {
            $this->activity->log($action, $this->actor($request), 'accounting_period', $draft['period_id'],
                ['draft_id' => $draft['id'], 'revision_before' => $before, 'revision_after' => $draft['revision_no']] + $details,
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $draft['supplier_id']);
        } catch (\Throwable $error) {
            // Transakci volajícího, kterou databáze odvolala, tu nikdo nedokončí: chybu dostane její vlastník.
            if ($this->db->pdo()->inTransaction() && TransactionFailure::aborted($error)) throw $error;
            $this->log->error('Záznam ' . $action . ' v historii selhal: ' . $error->getMessage(), ['draft_id' => $draft['id'], 'exception' => $error]);
        }
    }

    /** Připne aktuální revizi právního profilu stejného postavení; rozhodnutí konceptu zůstanou. */
    public function pinLegalProfile(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->body($request, ['expected_revision'], ['expected_revision']);
            $draft = $this->drafts->pinLegalProfile($supplier, (int) $args['periodId'], (int) $args['draftId'],
                $this->positive($body['expected_revision']), $this->actor($request));
            return $this->envelope($request, $draft);
        });
    }


    public function draftSource(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $draft = $this->draft($request, $supplier, $args);
            $context = $this->context($request, $draft);
            $limit = $this->limit($request, 100);
            $filter = J6SourceFilter::fromQuery($request->getQueryParams(), true);
            // Řádky podkladu konceptu jsou neměnný snímek (otisk `source_input_hash` ve vazbě); uložení rozhodnutí mění revizi
            // konceptu, ne řádky. Kurzor je proto vázaný na snímek, ne na revizi: po uložení rozhodnutí načte týž kurzor stejnou
            // stránku (pozice je absolutní místo ve snímku i s filtrem `decided`). Jiný snímek (reset konceptu) ho zneplatní (409).
            $binding = $this->binding($request, $draft, 'draft', 'source', $limit);
            unset($binding['revision']);
            $binding = $this->sourceBinding($binding, $filter);
            $position = $this->after($request, $binding);
            // I bez filtru přes průchod chunky: řádek nese na stránce všechna svá zjištění a zjištění bez řádku jdou
            // jednou (samostatné stránkování zjištění by je od řádků odtrhlo). Kontext až nad ověřenými řádky stránky,
            // které zůstávají bajtově shodné se snímkem.
            $view = null;
            $slice = $this->filteredSlice(function (int $after) use ($context, &$view): array {
                $page = $this->queries->sourcePage($context, $after);
                $view ??= $page['draft'];
                return $page;
            }, $filter, $supplier, $draft['id'], $position, $limit, $binding, $draft['source_manifest_id'] ?? null);
            $rowContext = $this->rowContext($request, $supplier, $slice['rows'], $draft['id']);
            return ['draft' => $view] + $slice + $rowContext
                + ['title_suggestions' => $this->titleSuggestions($draft, $slice['rows'], $rowContext['decisions'])];
        });
    }

    /**
     * Částečný souhrn skupin podkladu konceptu pro rozhodnutí po skupinách ({@see J6SourceGroupScan::summary()}): nejvýše
     * rozpočet chunků na volání, klient části sčítá podle klíče a pokračuje kurzorem `after`. Kurzor i souhrn patří k revizi
     * konceptu: uložení rozhodnutí mezi voláními kurzor zneplatní (409), souhrn se načte znovu. Změna revize během průchodu
     * je také 409 (rozhodnutí čtená k chunkům by patřila k různým revizím).
     */
    public function sourceGroups(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $draft = $this->draft($request, $supplier, $args);
            $context = $this->context($request, $draft);
            $binding = $this->binding($request, $draft, 'draft', 'source_groups', J6SourceGroupScan::SCAN_CHUNKS);
            $after = $this->after($request, $binding) ?? -1;
            if (!is_int($after) || $after < -1) throw new \InvalidArgumentException('Source group cursor is invalid.');
            // Návrh titulu podle účtu: řádky skupiny mají stejnou větev i účet, takže je jeden.
            $titles = $this->suggestibleTitles($draft);
            $suggest = static function (array $group) use ($titles): ?string {
                $title = NonprofitTaxTitleSuggestion::forBranch($group['branch'], $group['account_code'], $titles);
                return $title !== null && array_diff(array_keys($group['titles']), [$title]) === [] ? $title : null;
            };
            $summary = $this->groupScan->summary($this->queries->sourceChunks($context), $supplier, $draft['id'], $after,
                static fn (array $group): bool => $suggest($group) !== null);
            $this->queries->assertCurrent($context);
            // Skupina s řádkem rozhodnutým k období návrh nemá. Platí za tuto část souhrnu, klient části spojí (mergeGroupPage).
            $saved = $this->savedForPeriod($draft, array_merge(...array_values($summary['watched'])));
            $blocked = array_filter($summary['watched'], static fn (array $ids): bool => array_intersect_key(array_flip($ids), $saved) !== []);
            // Mapy skupiny vždy jako JSON objekt: kohorta pojmenovaná „0“, „1“ … by se jinak serializovala jako seznam.
            $groups = array_map(static fn (array $group): array => ['exceptions' => (object) $group['exceptions'], 'titles' => (object) $group['titles'],
                'cohorts' => (object) $group['cohorts'],
                'title_suggested' => isset($blocked[$group['key']]) ? null : $suggest($group)] + $group, $summary['groups']);
            return ['revision' => $draft['revision_no'], 'groups' => $groups, 'declared_cohorts' => $summary['declared_cohorts'],
                'after' => $summary['next'] === null ? null : $this->cursors->encode($binding, $summary['next'])];
        });
    }

    /**
     * Řádky jedné skupiny (`group` = {@see J6SourceGroupKey::encode()}) po nejvýše 500 (= dávka PATCH rozhodnutí):
     * `source_id`, otisk rozhodnutí a důvod výjimky, bez kontextu deníku; `undecided=1` jen nerozhodnuté. Kurzor je vázaný
     * na revizi konceptu (409) a na skupinu a volbu `undecided` (jiný filtr 400).
     */
    public function sourceGroupRows(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $draft = $this->draft($request, $supplier, $args);
            $context = $this->context($request, $draft);
            $query = $request->getQueryParams();
            $group = $query['group'] ?? null;
            if (!is_string($group)) throw new \InvalidArgumentException('Source group key is required.');
            $key = J6SourceGroupKey::decode($group);
            $undecided = $this->filter($query, 'undecided', '/^[01]$/D') === '1';
            $binding = $this->binding($request, $draft, 'draft', 'source_group_rows', J6SourceGroupScan::MAX_ROWS)
                + ['filter' => ['group' => $group, 'undecided' => $undecided]];
            $position = $this->after($request, $binding) ?? ['after_ordinal' => -1, 'row_offset' => 0];
            if (!is_array($position) || array_keys($position) !== ['after_ordinal', 'row_offset'] || !is_int($position['after_ordinal'])
                || !is_int($position['row_offset'])) throw new \InvalidArgumentException('Source group cursor is invalid.');
            $page = $this->groupScan->rows($this->queries->sourceChunks($context), $supplier, $draft['id'], $key, $undecided, $position);
            $this->queries->assertCurrent($context);
            return ['revision' => $draft['revision_no'], 'rows' => $page['rows'],
                'after' => $page['next'] === null ? null : $this->cursors->encode($binding, $page['next'])];
        });
    }

    /**
     * Ověření šablony rozhodnutí skupiny nad dávkou nejvýše 500 řádků ({@see J6GroupTemplateCheck}): tělo `revision`
     * (revize, ze které klient řádky načetl; jiná = 409), `group`, `template` (rozhodnutí bez uznatelné části),
     * `deductible` (`full` / `none` u nákladu, jinak null), nepovinné `interest` (`gross` / `withheld` u titulu, který chce
     * hrubý úrok a sraženou daň: co řádky dávky jsou) a `source_ids` (nerozhodnuté řádky skupiny bez výjimky, z jedné
     * stránky seznamu skupiny). Vrací počet ověřených a odmítnutých řádků, prvních 20 chyb pravidel, rozhodnutí
     * přijatých řádků k zápisu a `opposite_sign` (přijaté řádky se znaménkem opačným k volbě `interest`). Jen čte; zápis jde přes PATCH decisions.
     */
    public function sourceGroupCheck(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $body = $this->body($request, ['revision', 'group', 'template', 'deductible', 'interest', 'source_ids'], ['revision', 'group', 'template', 'source_ids']);
            if (!is_string($body['group']) || !is_array($body['template']) || ($body['template'] !== [] && array_is_list($body['template']))
                || !is_array($body['source_ids']) || !(($body['deductible'] ?? null) === null || is_string($body['deductible']))
                || !(($body['interest'] ?? null) === null || is_string($body['interest']))) {
                throw new \InvalidArgumentException('Group check fields are invalid.');
            }
            $key = J6SourceGroupKey::decode($body['group']);
            $draft = $this->draft($request, $supplier, $args);
            $context = $this->context($request, $draft, $this->positive($body['revision']));
            // Skupinový režim (úplný podklad, žádné nevyřízené návrhy obnovy, shoda s profilem, právo úprav, otevřené období)
            // server vynutí stejným zdrojem jako příznak `capabilities.actions.group`, ne jen klient. Sondu změny pravidel
            // a zastarání podkladů (průchod celého období) nedělá; ověří je náhled a potvrzení, klient je zná z načtení
            // konceptu (jako J6DraftGate::enter).
            $state = $this->gate->state($draft['supplier_id'], $draft['period_id'], $draft, $this->canEdit($request), false, probeRules: false);
            $state['rules_changed'] ??= false;
            J6DraftAvailability::assert('group', $state);
            $result = $this->groupCheck->check($context, $draft, $this->queries->sourceChunks($context), $key, $body['template'],
                $body['deductible'] ?? null, $body['source_ids'], $body['interest'] ?? null);
            $this->queries->assertCurrent($context);
            // Hlášky odmítnutých řádků jdou v odpovědi 200, ne přes Json::error: přeloží se stejně jako chyba náhledu.
            $result['errors'] = array_map(static fn (array $error): array => ['message' => ErrorCatalog::lookup($error['message'], Locale::current())] + $error,
                $result['errors']);
            // Odmítnuté řádky a řádky s opačným znaménkem s dokladem, datem a protistranou (jako kolekce konceptu), ne jen s id
            // řádku deníku.
            $named = [...$result['errors'], ...array_map(static fn (string $id): array => ['source_id' => $id], $result['opposite_sign'])];
            return ['revision' => $draft['revision_no']] + $result + ['lines' => $this->lines($request, $supplier, $named, ['source_id'])];
        });
    }

    /**
     * Řádky deníku, které server přijme jako `facts.receipt.line_id` u řádku podkladu `source_id` (zúčtování z fondu,
     * úbytek fondu): výběr místo číselného pole v editoru rozhodnutí. Rozhodují kontroly potvrzení (strážce volby
     * daru) nad potvrzenou historií a řádky konceptu téhož přijetí. Volitelné `title`, `claim_exemption`, `asset_purpose`
     * a `receipt_regime` (`facts.receipt.regime`, {@see NonprofitTaxRules::RECEIPT_TEST_REGIMES}) jsou rozhodnutí editoru;
     * chybějící titul a fakta se převezmou z rozhodnutí přijetí. Kurzor je vázaný na koncept a jeho revizi
     * (jiná revize 409) a na řádek s fakty (jiný filtr 400).
     */
    public function receiptCandidates(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $draft = $this->draft($request, $supplier, $args);
            $query = $request->getQueryParams();
            $sourceId = $query['source_id'] ?? null;
            if (!is_string($sourceId) || preg_match('/^line:[1-9][0-9]{0,18}$/D', $sourceId) !== 1) throw new \InvalidArgumentException('Source id is invalid.');
            $title = $this->filter($query, 'title', '/^[a-z_]{1,64}$/D');
            // Fakta, která editor u řádku zná; chybějící převezme nabídka z rozhodnutí přijetí (jako čerpání).
            $facts = [];
            foreach (['claim_exemption', 'asset_purpose'] as $key) {
                $value = $this->filter($query, $key, '/^(true|false)$/D');
                if ($value !== null) $facts[$key] = $value === 'true';
            }
            // Výsledek ročního testu roku přijetí (`facts.receipt.regime`): strážce ho porovná jako při potvrzení.
            $regime = $this->filter($query, 'receipt_regime', '/^[a-z_]{1,32}$/D');
            if ($regime !== null) {
                if (!in_array($regime, NonprofitTaxRules::RECEIPT_TEST_REGIMES, true)) throw new \InvalidArgumentException('Filter is invalid.');
                $facts['receipt'] = ['regime' => $regime];
            }
            $limit = $this->limit($request, 100);
            $binding = $this->binding($request, $draft, 'draft', 'receipt_candidates', $limit)
                + ['filter' => ['source_id' => $sourceId, 'title' => $title, 'facts' => $facts]];
            // Čas ověření podkladů (J6ReceiptCandidates::SOURCE_CHECK_TTL) nese pozice kurzoru a pro nové načtení téhož řádku
            // s jiným titulem či fakty token `source_check` (vazba na koncept, revizi a řádek editoru, ne na titul a fakta).
            $checkBinding = ['kind' => 'receipt_source_check', 'source_id' => $sourceId]
                + array_diff_key($binding, ['filter' => true, 'limit' => true, 'kind' => true]);
            $position = $this->after($request, $binding);
            if ($position !== null && (!is_array($position) || array_keys($position) !== ['checked_at', 'offset']
                || !is_int($position['offset']) || $position['offset'] < 0 || !is_int($position['checked_at']))) {
                throw new \InvalidArgumentException('Receipt candidate cursor is invalid.');
            }
            $page = $this->receiptCandidates->page($this->context($request, $draft), $sourceId, ['title' => $title, 'facts' => $facts], $position['offset'] ?? 0,
                $limit, self::journalContext($request), $position['checked_at'] ?? $this->sourceCheck($request, $checkBinding));
            return ['rows' => $page['rows'], 'after' => $page['next'] === null ? null
                : $this->cursors->encode($binding, ['checked_at' => $page['checked_at'], 'offset' => $page['next']]),
                'source_check' => $this->cursors->encode($checkBinding, $page['checked_at'])];
        });
    }

    public function collection(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $draft = $this->draft($request, $supplier, $args);
            $kind = (string) $args['collection'];
            $method = self::COLLECTIONS[$kind] ?? throw new \InvalidArgumentException('Collection is invalid.');
            $lines = self::COLLECTION_LINES[$kind] ?? null;
            // Stránka s mapou řádků deníku má strop kontextu stránky podkladů.
            $limit = $this->limit($request, $lines === null ? 500 : J6SourcePageContext::MAX_ROWS);
            $binding = $this->binding($request, $draft, 'draft', $kind, $limit);
            // Rozhodnutí se stránkují podle `source_id` (stabilní pořadí nezávislé na revizi): po uložení rozhodnutí vrátí týž
            // kurzor stránku za stejným řádkem v nové revizi. Vazba na snímek (`source_input_hash`) zůstává.
            if ($kind === 'decisions') unset($binding['revision']);
            $page = $this->queries->$method($this->context($request, $draft), $this->after($request, $binding), $limit);
            if ($lines === null) return $this->page($page, $binding);
            $funding = ['funding-pools' => 'pool', 'funding-links' => 'link'][$kind] ?? null;
            return $this->page($page, $binding) + ['lines' => $this->lines($request, $supplier, $page['rows'], $lines)]
                + ($funding === null ? [] : ['period_states' => $this->periodFunding->pageStates($this->context($request, $draft), $draft, $funding, $page['rows'])]);
        });
    }

    public function patch(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->patchBody($request);
            $method = self::PATCHES[(string) $args['collection']] ?? throw new \InvalidArgumentException('Collection is invalid.');
            $draft = $this->drafts->$method($supplier, (int) $args['periodId'], (int) $args['draftId'],
                $this->positive($body['expected_revision']), $body['upserts'], $body['deletes'], $this->actor($request));
            return $this->envelope($request, $draft, probeRules: false);
        });
    }

    public function members(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $draft = $this->draft($request, $supplier, $args);
            $limit = $this->limit($request, J6SourcePageContext::MAX_ROWS);
            $binding = $this->binding($request, $draft, 'draft', 'funding-members', $limit)
                + ['pool_kind' => (string) $args['poolKind'], 'anchor' => (string) $args['anchor']];
            $page = $this->queries->fundingMemberPoolPage($this->context($request, $draft),
                (string) $args['poolKind'], (string) $args['anchor'], $this->after($request, $binding), $limit);
            return $this->page($page, $binding) + ['lines' => $this->lines($request, $supplier, $page['rows'], ['member_id'])];
        });
    }

    public function patchMembers(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->patchBody($request);
            $draft = $this->drafts->patchFundingMembers($supplier, (int) $args['periodId'], (int) $args['draftId'],
                $this->positive($body['expected_revision']), (string) $args['poolKind'], (string) $args['anchor'],
                $body['upserts'], $body['deletes'], $this->actor($request));
            return $this->envelope($request, $draft, probeRules: false);
        });
    }

    public function preview(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->body($request, ['expected_revision'], ['expected_revision']);
            $draft = $this->draft($request, $supplier, $args);
            $context = $this->context($request, $draft, $this->positive($body['expected_revision']));
            $receipt = $this->previews->prepare($context);
            return ['header' => $receipt->header->toArray(), 'root_hashes' => $receipt->rootHashes,
                'counts' => $receipt->counts, 'evidence_root_hashes' => $receipt->evidenceRootHashes,
                'evidence_counts' => $receipt->evidenceCounts, 'summary' => $receipt->summary,
                'preview_token' => $receipt->previewToken, 'preview_hash' => $receipt->header->previewHash(), 'expires_in' => 900,
                // Upozornění a doklady jejich řádků jdou jen do odpovědi: do spoolu, otisků ani potvrzení nevstupují.
                'warnings' => $receipt->warnings,
                // Uložené fondy a vazby, které koncept platně nepoužívá: potvrzení vyžaduje souhlas s tímto seznamem.
                'missing_funding' => $this->periodFunding->missingPage($context, $draft, $this->periodFunding->missing($context, $draft, false), 0),
                'lines' => $this->lines($request, $supplier, array_merge(...array_column($receipt->warnings, 'rows')), ['source_id', 'funding_source_id'])];
        });
    }

    public function previewPage(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $kind = (string) $args['kind'];
            if (!in_array($kind, self::PREVIEW_KINDS, true)) throw new \InvalidArgumentException('Preview kind is invalid.');
            $pageNo = $this->queryInt($request, 'page', 0, 0, PHP_INT_MAX);
            try {
                $page = $this->previews->page((string) $args['token'], $this->context($request, $this->draft($request, $supplier, $args)), $kind, intdiv($pageNo, 5));
            } catch (\UnexpectedValueException) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_preview_not_found', 'Náhled není dostupný. Vytvořte jej znovu.', 404);
            }
            $offset = ($pageNo % 5) * 100;
            if ($offset > count($page['rows'])) throw new \InvalidArgumentException('Preview page is invalid.');
            $rows = array_slice($page['rows'], $offset, 100);
            // Mapa řádků deníku jde vedle stránky ze současného deníku: do spoolu ani otisku náhledu nevstupuje.
            return ['kind' => $kind, 'rows' => $rows,
                'next_page' => count($page['rows']) > $offset + 100 ? $pageNo + 1
                    : ($page['next_page'] === null ? null : $page['next_page'] * 5)]
                + (isset(self::LINE_COLUMNS[$kind]) ? ['lines' => $this->lines($request, $supplier, $rows, self::LINE_COLUMNS[$kind])] : [])
                + (isset(self::ASSESSMENT_COLUMNS[$kind]) ? ['assessments' => $this->sourceContext->forAssessments($supplier,
                    array_map(static fn (array $row): mixed => $row[self::ASSESSMENT_COLUMNS[$kind]] ?? null, $rows))] : []);
        });
    }

    public function confirm(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->body($request, ['expected_revision', 'expected_assessment_id', 'reason', 'idempotency_key', 'expected_preview_hash', 'missing_funding_hash'],
                ['expected_revision', 'expected_assessment_id', 'reason', 'idempotency_key']);
            if (!is_string($body['reason']) || !is_string($body['idempotency_key'])
                || (array_key_exists('expected_preview_hash', $body) && !is_string($body['expected_preview_hash']))
                || (array_key_exists('missing_funding_hash', $body) && !is_string($body['missing_funding_hash']))
                || ($body['expected_assessment_id'] !== null && (!is_int($body['expected_assessment_id']) || $body['expected_assessment_id'] <= 0))) {
                throw new \InvalidArgumentException('Confirmation identity is invalid.');
            }
            return $this->confirmation->confirm($this->context($request, $this->draft($request, $supplier, $args), $this->positive($body['expected_revision'])),
                $body['idempotency_key'], $body['reason'], $body['expected_assessment_id'], $body['expected_preview_hash'] ?? null,
                $body['missing_funding_hash'] ?? null)->toArray();
        });
    }

    public function history(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $period = (int) ($args['periodId'] ?? $args['id']);
            $this->period($supplier, $period);
            $limit = $this->limit($request, 100);
            $head = $this->assessments->historyHeader($supplier, $period);
            // Kurzor patří k hlavě historie: nová revize během listování starý kurzor zneplatní.
            $binding = ['actor_id' => $this->actor($request), 'supplier_id' => $supplier, 'period_id' => $period,
                'object_kind' => 'history', 'object_id' => $head['assessment_id'] ?? 0,
                'revision' => $head['revision_no'] ?? 0, 'kind' => 'history', 'limit' => $limit];
            $after = $this->after($request, $binding);
            if ($after !== null && (!is_int($after) || $after < 0)) throw new \InvalidArgumentException('History cursor is invalid.');
            // Routu právního profilu běžný API token volat nesmí (ApiScopeMiddleware), historie k ní proto nepřidává náhradní cestu.
            // Token s plným zápisem čte profil přímo, platí pro něj totéž co pro přihlášeného uživatele.
            $legal = RequestAuthorization::actsAsSession($request) ? $this->assessments->legalStatus($supplier, $period, $head) : null;
            return ['head' => ['assessment_id' => $head['assessment_id'], 'revision_no' => $head['revision_no'],
                'status' => $head['status'], 'legal_status' => $legal]]
                + $this->page($this->assessments->history($supplier, $period, $after ?? 0, $limit), $binding);
        });
    }

    public function periodSummary(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function(int $supplier) use ($args): array {
            $period = (int) $args['periodId'];
            $this->period($supplier, $period);
            return $this->assessments->periodSummary($supplier, $period);
        });
    }

    public function draftSourceSummary(Request $request, Response $response, array $args): Response
    {
        return $this->draftHandle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $draft = $this->draft($request, $supplier, $args);
            return $this->queries->sourceSummary($this->context($request, $draft));
        });
    }

    public function withdraw(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->body($request, ['reason', 'idempotency_key'], ['reason', 'idempotency_key']);
            $reason = $this->text($body['reason'], 2000);
            $key = $this->text($body['idempotency_key'], 80);
            return $this->withdrawal->withdraw($supplier, (int) $args['periodId'], (int) $args['assessmentId'],
                $reason, $key, $this->actor($request))->toArray();
        });
    }

    public function convertLegacy(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, true, function(int $supplier) use ($request, $args): array {
            $body = $this->body($request, ['expected_storage_version', 'expected_input_hash', 'reason'],
                ['expected_storage_version', 'expected_input_hash', 'reason']);
            if (!is_string($body['expected_storage_version']) || !is_string($body['expected_input_hash'])) {
                throw new \InvalidArgumentException('Conversion identity is invalid.');
            }
            return $this->conversion->convert($supplier, (int) $args['periodId'], (int) $args['assessmentId'],
                $body['expected_storage_version'], $body['expected_input_hash'], $this->text($body['reason'], 500),
                $this->actor($request))->toArray();
        });
    }

    public function document(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function(int $supplier) use ($response, $args): Response {
            $format = (string) $args['format'];
            $summary = $this->assessments->summaryById($supplier, (int) $args['assessmentId']);
            $payload = $this->assessments->documentSummary($supplier, $summary['period_id'], $summary['id']);
            $bytes = $format === 'pdf' ? $this->documents->render($payload) : $this->documents->xlsx($payload);
            $response->getBody()->write($bytes);
            return $response->withHeader('Content-Type', $format === 'pdf' ? 'application/pdf'
                    : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
                ->withHeader('Content-Disposition', 'attachment; filename="danove-posouzeni-' . $summary['id'] . '.' . $format . '"');
        });
    }

    public function summary(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, fn(int $supplier): array =>
            $this->assessments->summaryById($supplier, (int) $args['assessmentId']));
    }

    public function frozenPage(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $assessment = $this->assessments->summaryById($supplier, (int) $args['assessmentId']);
            $kind = (string) $args['kind'];
            $limit = $this->limit($request, 100);
            if (!in_array($kind, ['source', 'decision', 'result', 'coverage', 'usage'], true)) throw new \InvalidArgumentException('Assessment page kind is invalid.');
            $binding = $this->binding($request, $assessment, 'assessment', $kind, $limit);
            $position = $this->after($request, $binding);
            $page = $kind === 'source'
                ? $this->assessments->sourcePage($supplier, $assessment['period_id'], $assessment['id'], $this->ordinal($position))
                : $this->assessments->calculationPage($supplier, $assessment['period_id'], $assessment['id'], $kind, $this->ordinal($position));
            $out = $this->sourceSlice($page, $position, $limit, $binding);
            if ($kind !== 'source') unset($out['findings']);
            // Ověřená zmrazená stránka zůstává beze změny; mapa řádků deníku jde vedle ní ze současného deníku.
            // Jen přihlášené relaci (plocha J6), žádnému tokenu ani se system_write: veřejné API deník nevystavuje
            // a rozšíření kontraktu tokenu rozhoduje maintainer.
            if (RequestAuthorization::actsAsSession($request) && !RequestAuthorization::isBearerAuth($request) && in_array($kind, self::FROZEN_LINE_KINDS, true)) {
                $out['lines'] = $this->lines($request, $supplier, $out['rows'], self::LINE_COLUMNS[$kind]);
            }
            return ($kind === 'source' ? [] : ['kind' => $kind]) + $out;
        });
    }

    /**
     * Podklad potvrzeného posouzení pro pracovní plochu: tytéž ověřené řádky jako veřejná stránka
     * `nonprofit-tax-assessments/{id}/source` a k nim kontext dokladů a druhů činnosti. Veřejná routa
     * se nemění; tahle je jen pro přihlášenou relaci a posouzení musí patřit danému období.
     */
    public function assessmentSource(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function(int $supplier) use ($request, $args): array {
            $period = (int) $args['periodId'];
            $assessment = $this->assessments->summaryById($supplier, (int) $args['assessmentId']);
            if ($assessment['period_id'] !== $period) throw new NonprofitTaxAssessmentException('nonprofit_tax_assessment_not_found', 'Daňové posouzení nebylo nalezeno.', 404);
            $limit = $this->limit($request, 100);
            $filter = J6SourceFilter::fromQuery($request->getQueryParams(), false);
            $binding = $this->sourceBinding($this->binding($request, $assessment, 'assessment', 'source', $limit), $filter);
            $position = $this->after($request, $binding);
            // Stejně jako podklad konceptu: zjištění u svých řádků i bez filtru (veřejná stránka frozenPage se nemění).
            $slice = $this->filteredSlice(fn (int $after): array => $this->assessments->sourcePage($supplier, $period, $assessment['id'], $after),
                $filter, $supplier, null, $position, $limit, $binding,
                $filter->sourceId === null ? null : $this->assessments->sourceManifestId($supplier, $period, $assessment['id']));
            return $slice + $this->rowContext($request, $supplier, $slice['rows']);
        }, true);
    }

    public function export(Request $request, Response $response, array $args): Response
    {
        return $this->handle($request, $response, false, function(int $supplier) use ($response, $args): Response {
            $assessment = $this->assessments->summaryById($supplier, (int) $args['assessmentId']);
            $resource = fopen('php://temp/maxmemory:2097152', 'w+b');
            if ($resource === false) throw new \RuntimeException('Cannot create export stream.');
            try {
                foreach ($this->assessments->export($supplier, $assessment['period_id'], $assessment['id']) as $record) {
                    $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                    $offset = 0;
                    while ($offset < strlen($line)) {
                        $written = fwrite($resource, substr($line, $offset));
                        if ($written === false || $written === 0) throw new \RuntimeException('Cannot write export stream.');
                        $offset += $written;
                    }
                }
                rewind($resource);
                return $response->withBody(new Stream($resource))->withHeader('Content-Type', 'application/x-ndjson; charset=utf-8')
                    ->withHeader('Content-Disposition', 'attachment; filename="danove-posouzeni-' . $assessment['id'] . '.ndjson"');
            } catch (\Throwable $error) {
                fclose($resource);
                throw $error;
            }
        });
    }

    private function draft(Request $request, int $supplier, array $args): array
    {
        return $this->queries->get($supplier, (int) $args['periodId'], (int) $args['draftId'], $this->actor($request));
    }

    private function context(Request $request, array $draft, ?int $expected = null): J6DraftContext
    {
        if ($expected !== null && $expected !== $draft['revision_no']) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_changed', 'Koncept posouzení se změnil. Načtěte jej znovu.', 409);
        }
        return new J6DraftContext($draft['supplier_id'], $draft['period_id'], $draft['id'], $draft['revision_no'], $this->actor($request), $draft['source_input_hash']);
    }

    /**
     * Koncept s příznaky dostupnosti akcí (J6DraftAvailability, stejný zdroj jako odmítnutí na serveru).
     * Zastarání podkladů ($stale) zjišťuje jen načtení konceptu (sourceStale); odpověď úprav ho nezjišťuje (null),
     * náhled i potvrzení podklady ověří samy stejným kódem. Sonda změny pravidel ($probeRules, J6DraftGate::state)
     * může u konceptu podle dřívějších pravidel projít podklady celého roku; úprava rozhodnutí podklady nemění,
     * a tak ji vynechá: `rules_checked: false` a klient ponechá poslední známý stav akcí.
     */
    private function envelope(Request $request, array $draft, ?bool $stale = null, bool $probeRules = true): array
    {
        $view = $this->queries->get($draft['supplier_id'], $draft['period_id'], $draft['id'], $this->actor($request));
        $edit = $this->canEdit($request);
        $state = $this->gate->state($view['supplier_id'], $view['period_id'], $view, $edit, false, $stale, probeRules: $probeRules);
        $actions = J6DraftAvailability::evaluate($state);
        $captured = $state['source_finding_count'] !== null;
        $complete = $state['source_finding_count'] === 0;
        return ['draft' => $view, 'capabilities' => ['can_edit' => $edit, 'can_preview' => $actions['preview']['allowed'],
            'can_confirm' => $actions['confirm']['allowed'], 'source_complete' => $complete, 'source_stale' => $stale,
            'rules_checked' => $state['rules_changed'] !== null || !$captured,
            'pending_proposals' => $state['pending_proposals'], 'actions' => $actions,
            'reason_code' => !$captured ? 'nonprofit_tax_draft_source_not_captured'
                : ($state['rules_changed'] === true ? 'nonprofit_tax_draft_rules_changed' : ($complete ? null : 'nonprofit_tax_sources_incomplete'))],
            'legal_profile' => $this->legalState($view['header'], $view['supplier_id'], $view['period_id']),
            'decision_schema' => self::decisionSchema($view['header'])];
    }

    /**
     * Tituly a pole rozhodnutí, která pravidla pro postavení konceptu čtou (NonprofitTaxDecisionSchema), pro editor
     * rozhodnutí. Null = koncept bez zvoleného postavení (pravidla posouzení odmítnou).
     */
    private static function decisionSchema(array $header): ?array
    {
        $posture = self::rulesPosture($header);
        return $posture === null ? null : NonprofitTaxDecisionSchema::forPosture($posture['profile'], $posture['manual'], $posture['asserted']);
    }

    /**
     * Tituly, které jde u konceptu navrhnout podle účtu; bez postavení žádné. Dokud čekají návrhy přenosu po obnově, také
     * žádné: nerozhodnutý řádek může mít dřívější rozhodnutí s jiným titulem, které se teprve převezme.
     *
     * @return list<string>
     */
    private function suggestibleTitles(array $draft): array
    {
        $posture = self::rulesPosture($draft['header']);
        return $posture === null || $this->gate->pendingProposals($draft['supplier_id'], $draft['id']) > 0 ? []
            : NonprofitTaxTitleSuggestion::titles($posture['profile'], $posture['asserted']);
    }

    /** Postavení konceptu, které pravidla znají; null = nezvolené. */
    private static function rulesPosture(array $header): ?array
    {
        $posture = J6DraftRestorePlanner::posture($header);
        return !$posture['manual'] && !in_array($posture['profile'], NonprofitTaxRules::PROFILES, true) ? null : $posture;
    }

    /**
     * Podklady se od snímku konceptu změnily. Otisk aktuálních podkladů počítá přehled období celým průchodem
     * podkladů (summary → source.input_hash); klient ho pošle jako current_input_hash a druhý průchod odpadne.
     * Bez něj server otisk spočítá sám, aby příznaky odpovídaly tomu, co server pustí. S otiskem příznak odpovídá
     * stavu podkladů v okamžiku načtení přehledu; pozdější zápis do období odhalí náhled nebo potvrzení (stejný kód).
     */
    private function sourceStale(array $draft, ?string $hint): ?bool
    {
        return $this->staleness->stale($draft, $hint);
    }

    /**
     * Čas ověření podkladů z tokenu `source_check` nabídky přijetí. Token jiného konceptu, revize, řádku nebo aktéra, poškozený
     * či neplatný token znamená jen nové ověření (null), ne chybu požadavku: nabídka se bez něj načte také.
     */
    private function sourceCheck(Request $request, array $binding): ?int
    {
        $token = $request->getQueryParams()['source_check'] ?? null;
        if (!is_string($token) || $token === '') return null;
        try {
            $checkedAt = $this->cursors->decode($token, $binding);
        } catch (NonprofitTaxAssessmentException) {
            return null;
        }
        return is_int($checkedAt) ? $checkedAt : null;
    }

    /** Otisk aktuálních podkladů z přehledu období (query current_input_hash); neplatný tvar = 400. */
    private function currentInputHash(Request $request): ?string
    {
        $value = $request->getQueryParams()['current_input_hash'] ?? null;
        if ($value === null || $value === '') return null;
        if (!is_string($value) || preg_match('/^[a-f0-9]{64}$/D', $value) !== 1) throw new \InvalidArgumentException('Current input hash is invalid.');
        return $value;
    }

    private function canEdit(Request $request): bool
    {
        return RequestAuthorization::allows($request, 'accounting.periods.close', AccessLevel::WRITE);
    }

    /**
     * Stav shody s právním profilem pro odpověď. Běží i po commitu mutace konceptu, proto chyba
     * čtení profilu (nepotvrditelný profil, chybějící období) nesmí změnit odpověď provedené akce:
     * vrátí se stav `unavailable` s kódem chyby. Náhled a potvrzení tutéž chybu vrátí jako 4xx.
     */
    private function legalState(?array $header, int $supplier, int $period): array
    {
        try {
            return J6LegalProfileMatch::state($header, $this->legalProfiles->context($supplier, $period));
        } catch (TaxReturnException | NonprofitTaxAssessmentException $error) {
            return ['state' => $header === null ? null : 'unavailable', 'current' => null, 'pinned' => null, 'pinnable' => false,
                'error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]];
        }
    }

    private function binding(Request $request, array $owner, string $type, string $kind, int $limit): array
    {
        return ['actor_id' => $this->actor($request), 'supplier_id' => $owner['supplier_id'], 'period_id' => $owner['period_id'],
            'object_kind' => $type, 'object_id' => $owner['id'], 'revision' => $owner['revision_no'], 'kind' => $kind,
            'source_input_hash' => $kind === 'source' ? ($owner['snapshot_input_hash'] ?? $owner['source_input_hash']) : $owner['source_input_hash'], 'limit' => $limit];
    }

    private function sourceSlice(array $page, int|string|array|null $position, int $limit, array $binding): array
    {
        $ordinal = $this->ordinal($position);
        $rowOffset = $position['row_offset'] ?? 0;
        $findingOffset = $position['finding_offset'] ?? 0;
        $findings = $page['findings'] ?? [];
        foreach ([$rowOffset, $findingOffset] as $offset) if (!is_int($offset) || $offset < 0) throw new \InvalidArgumentException('Page offset is invalid.');
        if ($rowOffset > count($page['rows']) || $findingOffset > count($findings)) throw new \InvalidArgumentException('Page offset is invalid.');
        $rows = array_slice($page['rows'], $rowOffset, $limit);
        $visibleFindings = array_slice($findings, $findingOffset, $limit);
        $rowOffset += count($rows);
        $findingOffset += count($visibleFindings);
        $next = $rowOffset < count($page['rows']) || $findingOffset < count($findings)
            ? ['after_ordinal' => $ordinal, 'row_offset' => $rowOffset, 'finding_offset' => $findingOffset]
            : ($page['next_cursor'] === null ? null : ['after_ordinal' => $page['next_cursor'], 'row_offset' => 0, 'finding_offset' => 0]);
        return ['rows' => $rows, 'findings' => $visibleFindings, 'after' => $next === null ? null : $this->cursors->encode($binding, $next)];
    }

    /** Filtr patří do vazby kurzoru; bez filtru zůstává vazba (a tedy kurzory) beze změny. */
    private function sourceBinding(array $binding, J6SourceFilter $filter): array
    {
        return $filter->isEmpty() ? $binding : $binding + ['filter' => $filter->binding()];
    }

    /** @return array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, after:?string} */
    private function filteredSlice(callable $chunk, J6SourceFilter $filter, int $supplier, ?int $draftId,
        int|string|array|null $position, int $limit, array $binding, ?int $manifestId = null): array
    {
        $position ??= ['after_ordinal' => -1, 'row_offset' => 0];
        if (!is_array($position) || array_keys($position) !== ['after_ordinal', 'row_offset'] || !is_int($position['after_ordinal'])
            || $position['after_ordinal'] < -1 || !is_int($position['row_offset']) || $position['row_offset'] < 0) {
            throw new \InvalidArgumentException('Source cursor is invalid.');
        }
        $page = $this->filterScan->scan($chunk, $filter, $supplier, $draftId, $position, $limit, $manifestId);
        return ['rows' => $page['rows'], 'findings' => $page['findings'],
            'after' => $page['next'] === null ? null : $this->cursors->encode($binding, $page['next'])];
    }

    private function ordinal(int|string|array|null $position): int
    {
        if ($position === null) return -1;
        if (!is_array($position) || !is_int($position['after_ordinal'] ?? null) || $position['after_ordinal'] < -1
            || array_diff(array_keys($position), ['after_ordinal', 'row_offset', 'finding_offset']) !== []) throw new \InvalidArgumentException('Source cursor is invalid.');
        return $position['after_ordinal'];
    }

    /**
     * Kontext řádků deníku (doklad, popis, protistrana zápisu) dostane jen přihlášená relace. Token (i se `system_write`,
     * který jinak jedná jako relace) dostane na interních routách plochy stejné stránky s prázdnými mapami `entries`
     * a `lines` a nabídku přijetí bez údajů zápisu: veřejné API deník nevystavuje.
     */
    private static function journalContext(Request $request): bool
    {
        return !RequestAuthorization::isBearerAuth($request);
    }

    /** Kontext stránky podkladů ({@see J6SourcePageContext::forRows()}); token dostane `entries` prázdné. */
    private function rowContext(Request $request, int $supplier, array $rows, ?int $draftId = null): array
    {
        $context = $this->sourceContext->forRows($supplier, $rows, $draftId);
        if (!self::journalContext($request)) $context['entries'] = [];
        return $context + ['decision_kinds' => self::decisionKinds($rows)];
    }

    /**
     * Mapa `id řádku` => větev `decision_schema`, podle které pravidla řádek posoudí (NonprofitTaxRules::decisionBranch):
     * `decision_kind` a u platby SVJ s nativním podkladem `decision_title_fixed`. Řádky stránky zůstávají bajtově shodné
     * s ověřeným snímkem, proto mapa vedle nich (jako `decisions` a `entries`). Prázdná mapa je v JSON `[]`.
     *
     * @param list<array<string,mixed>> $rows
     */
    private static function decisionKinds(array $rows): array
    {
        $kinds = [];
        foreach ($rows as $row) $kinds[(string) $row['id']] = NonprofitTaxRules::decisionBranch($row);
        return $kinds;
    }

    /**
     * Návrh právního titulu podle účtu k řádkům stránky (id řádku => titul), jen řádky s návrhem. Není součástí podkladu ani
     * rozhodnutí: nabídka editoru vedle řádků (jako `decision_kinds`), nic se neukládá. Prázdná mapa je v JSON `[]`.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,array<string,mixed>> $decisions
     * @return array<string,string>
     */
    private function titleSuggestions(array $draft, array $rows, array $decisions): array
    {
        $titles = $this->suggestibleTitles($draft);
        $out = [];
        foreach ($rows as $row) {
            if (isset($decisions[$row['id']])) continue;
            $title = NonprofitTaxTitleSuggestion::forBranch(NonprofitTaxRules::decisionBranch($row)['decision_kind'], $row['account_code'] ?? null, $titles);
            if ($title !== null) $out[(string) $row['id']] = $title;
        }
        return array_diff_key($out, $this->savedForPeriod($draft, array_keys($out)));
    }

    /**
     * Řádky s platným rozhodnutím uloženým k období pro postavení konceptu, i když se řádek od uložení změnil nebo ho koncept
     * nepoužil: účetní je už rozhodl, návrh podle účtu by sváděl k jinému titulu. Nabízí je panel uložených rozhodnutí.
     *
     * @param list<string> $sourceIds
     * @return array<string,true>
     */
    private function savedForPeriod(array $draft, array $sourceIds): array
    {
        $posture = J6PeriodRecordService::postureKey($draft['header']);
        return $posture === null ? [] : $this->periodRecords->active($draft['supplier_id'], $draft['period_id'], $posture, 'decision', $sourceIds);
    }

    /**
     * Mapa `line:<id>` => datum, doklad, popis a protistrana zápisu pro řádky deníku zmíněné na stránce kolekce.
     * Prázdná mapa je v JSON `[]` stejně jako `entries` u stránky podkladů.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<string> $columns
     */
    private function lines(Request $request, int $supplier, array $rows, array $columns, bool $accounts = false): array
    {
        if (!self::journalContext($request)) return [];
        $ids = [];
        foreach ($rows as $row) foreach ($columns as $column) if (is_string($row[$column] ?? null)) $ids[$row[$column]] = $row[$column];
        // Kontext řádků přijme v jednom dotazu nejvýš 4 × MAX_ROWS řádků; ověření skupiny jich může mít celou dávku.
        $lines = [];
        foreach (array_chunk(array_values($ids), 4 * J6SourcePageContext::MAX_ROWS) as $chunk) $lines += $this->sourceContext->forLines($supplier, $chunk, $accounts);
        return $lines;
    }

    /**
     * Doklady řádků a názvy druhů činnosti ke stránce náhledu obnovy a návrhů přenosu, načtené až při čtení stránky:
     * uložený náhled, návrhy ani otisk plánu se nemění.
     *
     * @param list<array<string,mixed>> $rows
     */
    private function restoreContext(Request $request, int $supplier, array $rows): array
    {
        return ['lines' => $this->lines($request, $supplier, $rows, ['source_id', 'anchor', 'cost_id'], true),
            'activity_kinds' => $this->sourceContext->forActivityKinds($supplier, array_column($rows, 'activity_kind_id'))];
    }

    /** Klíče návrhů ve sloupcích stránky náhledu obnovy (`record_key`: řádek, druh činnosti, druh fondu|kotva, zdroj|náklad). */
    private static function proposalKeys(array $proposals): array
    {
        return array_map(static function (array $row): array {
            [$first, $second] = [...explode('|', (string) $row['record_key'], 2), null];
            return match ($row['record_kind']) {
                'activity' => ['activity_kind_id' => $first],
                'pool' => ['anchor' => $second],
                'link' => ['source_id' => $first, 'cost_id' => $second],
                default => ['source_id' => $first],
            };
        }, $proposals);
    }

    private function page(array $page, array $binding): array
    {
        $next = $page['next_cursor'];
        unset($page['next_cursor']);
        return $page + ['after' => $next === null ? null : $this->cursors->encode($binding, $next)];
    }

    private function after(Request $request, array $binding): int|string|array|null
    {
        $query = $request->getQueryParams();
        if (!array_key_exists('after', $query)) return null;
        if (!is_string($query['after'])) throw new \InvalidArgumentException('Cursor must be a string.');
        return $this->cursors->decode($query['after'], $binding);
    }

    private function limit(Request $request, int $maximum = 500): int
    {
        return $this->queryInt($request, 'limit', 100, 1, $maximum);
    }

    private function queryInt(Request $request, string $key, int $default, int $minimum, int $maximum): int
    {
        $value = $request->getQueryParams()[$key] ?? $default;
        if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value) === 1) $value = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($value) || $value < $minimum || $value > $maximum) throw new \InvalidArgumentException('Page bounds are invalid.');
        return $value;
    }

    private function filter(array $query, string $key, string $pattern): ?string
    {
        if (!array_key_exists($key, $query) || $query[$key] === '') return null;
        if (!is_string($query[$key]) || preg_match($pattern, $query[$key]) !== 1) throw new \InvalidArgumentException('Filter is invalid.');
        return $query[$key];
    }

    private function period(int $supplier, int $period): void
    {
        if ($this->periods->findById($supplier, $period) === null) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_period_not_found', 'Účetní období nebylo nalezeno.', 404);
        }
    }

    private function text(mixed $value, int $maximum): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $maximum) {
            throw new \InvalidArgumentException('Text field is invalid.');
        }
        return trim($value);
    }

    private function positive(mixed $value): int
    {
        if (!is_int($value) || $value <= 0) throw new \InvalidArgumentException('Positive integer is required.');
        return $value;
    }

    private function profile(array $body): void
    {
        if ((array_key_exists('profile', $body) && !is_array($body['profile'])) || (isset($body['method']) && !is_array($body['method']))) throw new \InvalidArgumentException('Profile and method must be objects.');
    }

    private function patchBody(Request $request): array
    {
        $body = $this->body($request, ['expected_revision', 'upserts', 'deletes'], ['expected_revision', 'upserts', 'deletes']);
        if (!is_array($body['upserts']) || !array_is_list($body['upserts']) || !is_array($body['deletes']) || !array_is_list($body['deletes'])
            || count($body['upserts']) + count($body['deletes']) > 500) throw new \InvalidArgumentException('Patch exceeds its bound.');
        return $body;
    }

    private function body(Request $request, array $allowed, array $required): array
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || array_diff(array_keys($body), $allowed) !== [] || array_diff($required, array_keys($body)) !== []) throw new \InvalidArgumentException('Request fields are invalid.');
        return $body;
    }

    private function actor(Request $request): int
    {
        return $this->positive($this->userId($request));
    }

    private function draftHandle(Request $request, Response $response, bool $write, callable $work): Response
    {
        return $this->handle($request, $response, $write, $work, true);
    }

    private function handle(Request $request, Response $response, bool $write, callable $work, bool $sessionOnly = false): Response
    {
        if (($write || $sessionOnly) && !RequestAuthorization::actsAsSession($request)) return Json::error($response, 'nonprofit_tax_session_only', 'Koncept daňového posouzení vyžaduje přihlášenou relaci.', 403);
        if (!($write ? $this->requireClose($request, $response, $error) : $this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $error))) return $error;
        try {
            $result = $work($this->currentSupplierId($request));
            $response = $result instanceof Response ? $result : Json::ok($response, $result);
            return $response->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Content-Type-Options', 'nosniff');
        } catch (NonprofitTaxAssessmentException | TaxReturnException $error) {
            // TaxReturnException nese čtení právního profilu DPPO (J6LegalProfileMatch::context). Chyba řádku nese source_id
            // a pole rozhodnutí (NonprofitTaxAssessmentException::details), editor ji ukáže u pole a plocha označí řádek.
            // Nesouhlas se společnou alokací pojmenuje alokaci a řádek (plocha nabídne odkazy a nápravu).
            if ($error instanceof NonprofitTaxAssessmentException) {
                $error = \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6JointChangeDetails::describe($this->db, $this->currentSupplierId($request), $error);
            }
            $details = $error instanceof NonprofitTaxAssessmentException ? $error->details() : [];
            if (self::journalContext($request)) $details = $this->sourceContext->withErrorLines($this->currentSupplierId($request), $error->errorCode, $details);
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus, $details);
        } catch (\InvalidArgumentException $error) {
            return Json::error($response, 'invalid_input', 'Požadavek na daňové posouzení není platný.', 400);
        }
    }
}
