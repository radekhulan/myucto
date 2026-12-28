<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\AccountingPeriodDeletion;
use MyInvoice\Service\Accounting\AccountingPeriodDeletionException;
use MyInvoice\Service\Accounting\AccountingYearChange;
use MyInvoice\Service\Accounting\AccountingYearChangeException;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\FirstAccountingPeriodBounds;
use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Accounting\Reports\EntityCategoryService;
use MyInvoice\Service\Accounting\Reports\StatementNotesService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Stock\StockAccountingMethodSettings;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Účetní období (accounting periods) — REST API (Epic F1; stavový automat Epic F4).
 *
 *   GET  /api/accounting/periods              — seznam období firmy
 *   POST /api/accounting/periods              — nové období — účetní|admin
 *   POST /api/accounting/periods/{id}/status  — přechody stavů dle matice F4 §2.4 — admin
 *   PATCH /api/accounting/periods/{id}        — hranice prvního otevřeného období (§ 3 odst. 2 ZoÚ) — účetní|admin
 *   DELETE /api/accounting/periods/{id}       — smazání prázdného období mimo řadu ({@see AccountingPeriodDeletion}) — admin
 *
 * Stavový automat (R2): open|closing|closed|reviewed|approved. Přes /status jdou POUZE
 * closed→reviewed (vratná interní kontrola), reviewed→closed (zrušení kontroly, reason),
 * closed→approved a reviewed→approved (NEVRATNÉ zákonné schválení, confirm) a
 * closed→open (reopen, povinný reason + R3 guard). Přechody open↔closing a
 * closing→closed patří výhradně uzávěrkovému workflow (422 use_closing_workflow).
 * Každá změna jde přes CAS setStatusCas s row_version (R4) — konflikt = 409.
 *
 * Neměnnost (§17/7 + §35 ZoÚ, EP-5): rozlišujeme VRATNOU interní kontrolu
 * ('reviewed' — běžný pracovní stav, lze zrušit) od NEVRATNÉHO zákonného schválení
 * ('approved' — uchovává datum, orgán/osobu, odkaz na rozhodnutí a hash dokumentu;
 * tato pole se NIKDY nemažou). Ze stavu 'approved' NEvede žádný přechod stavu ven
 * (422 approval_is_final); chyby po schválení se řeší v období zjištění, ne zrušením
 * schválení. Reopen jen z closed, nikdy z approved; vše auditované.
 */
final class AccountingPeriodAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    private const STATUSES = ['open', 'closing', 'closed', 'reviewed', 'approved'];
    private const APPROVAL_FIELD_MAX = 190;
    private const APPROVAL_HASH_MAX = 64;

    public function __construct(
        private readonly AccountingPeriodRepository $periods,
        private readonly ClosingRepository $closingRepo,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly Connection $db,
        private readonly EntityCategoryService $categories,
        private readonly StatementNotesService $statementNotes,
        private readonly AccountingPeriodDeletion $deletion,
        private readonly AccountingYearChange $yearChange,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $periods = $this->periods->listForTenant($supplierId);
        $endsByStart = array_column($periods, 'ends_on', 'starts_on');
        $deletable = $this->deletion->deletableMap($supplierId, $periods);
        $firstStart = $periods === [] ? null : min(array_column($periods, 'starts_on'));
        $yearChange = $this->yearChange->options($supplierId, $periods);
        foreach ($periods as &$period) {
            $period['deletable'] = $deletable[(int) $period['id']] ?? false;
            $period['label'] = FiscalPeriodKey::label((int) $period['fiscal_year']);
            $period['year_change'] = $yearChange[(int) $period['id']];
            if ($period['status'] === 'open' && (string) $period['starts_on'] === $firstStart) {
                // Nabídka konců prvního období pro jeho dnešní začátek a měsíc začátku
                // účetního roku, ze kterého si formulář dopočítá konce i pro jiný začátek.
                $calendar = $this->periods->fiscalCalendar($supplierId)->base();
                $yearStart = $calendar->periodStart($calendar->fiscalYearOfDate((string) $period['starts_on']));
                $period['bounds_options'] = [
                    'fiscal_start_month' => (int) substr($yearStart, 5, 2),
                    'prolong_last_months' => FirstAccountingPeriodBounds::PROLONG_LAST_MONTHS,
                    'ends' => FirstAccountingPeriodBounds::allowedEnds($calendar, (string) $period['starts_on']),
                ];
            }
            if (!in_array($period['status'], ['closed', 'reviewed'], true)) {
                continue;
            }
            $endsOn = (string) $period['ends_on'];
            $nextStart = AccountingPeriodRepository::nextPeriodBounds($endsOn)['starts_on'];
            $period['expired_reopen_deadline'] = $this->periods->expiredReopenDeadline($endsOn, $endsByStart[$nextStart] ?? null);
        }
        unset($period);
        return Json::ok($response, $periods);
    }

    public function create(Request $request, Response $response): Response
    {
        if (!$this->requireWrite($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $body = (array) ($request->getParsedBody() ?? []);

        $fiscalYear = (int) ($body['fiscal_year'] ?? 0);
        $startsOn = trim((string) ($body['starts_on'] ?? ''));
        $endsOn = trim((string) ($body['ends_on'] ?? ''));

        if (!FiscalPeriodKey::isValid($fiscalYear, 2000, 2200)) {
            return Json::error($response, 'validation_failed', 'fiscal_year musí být rozumný účetní rok.', 422);
        }
        if (!$this->isDate($startsOn) || !$this->isDate($endsOn)) {
            return Json::error($response, 'validation_failed', 'starts_on a ends_on musí být data (YYYY-MM-DD).', 422);
        }
        if ($startsOn >= $endsOn) {
            return Json::error($response, 'validation_failed', 'starts_on musí být před ends_on.', 422);
        }

        $sameLabel = $this->periods->findByYear($supplierId, $fiscalYear);
        $secondInYear = $sameLabel !== null && !FiscalPeriodKey::isPart($fiscalYear) && $startsOn > (string) $sameLabel['ends_on']
            && substr($startsOn, 0, 4) === (string) $fiscalYear;
        if ($secondInYear) {
            // Druhé období začínající v témže roce (změna účetního roku) dostane označení s pořadím.
            $fiscalYear = FiscalCalendar::freeKey($fiscalYear, array_map(static fn (array $p): int => (int) $p['fiscal_year'], $this->periods->listForTenant($supplierId)));
            $sameLabel = null;
        }
        if ($sameLabel !== null) {
            return Json::error($response, 'duplicate_period', 'Účetní období pro tento rok už existuje.', 409);
        }

        // Souvislá řada období bez překryvů (R5) — překryv by rozbil uzávěrku i PS výkazů.
        $overlap = $this->periods->overlapping($supplierId, $startsOn, $endsOn, null);
        if ($overlap !== null) {
            return Json::error($response, 'period_overlap',
                'Období se překrývá s existujícím obdobím ' . FiscalPeriodKey::label((int) $overlap['fiscal_year']) . '.', 422);
        }

        // Konvence labelu (jednotná s F4 uzávěrkou i odpisovým enginem): fiscal_year =
        // účetní rok firmy, do kterého počátek období patří — u kalendářního roku i běžného
        // hospodářského roku je to kalendářní rok počátku. Liší se jen zkrácené první
        // období hospodářského roku (vznik 1. 3. 2099, rok od srpna → 2098): odpisový engine
        // počítá měsíce období z labelu (FiscalCalendar::firstMonthIndex) a s labelem 2099
        // by zkrácené období kolidovalo s následujícím 1. 8. 2099 (HR).
        $calendar = $this->periods->fiscalCalendar($supplierId);
        if (FiscalCalendar::isLongerThanYear($startsOn, $endsOn)) {
            // Delší než rok smí být jen první období firmy vzniklé v posledních třech
            // měsících účetního roku (§ 3 odst. 2 ZoÚ); label = rok konce.
            $label = $this->periods->existsBefore($supplierId, $startsOn)
                ? null
                : FirstAccountingPeriodBounds::labelFor($calendar, $startsOn, $endsOn);
            if ($label === null) {
                return Json::error($response, 'period_end_not_allowed',
                    'Účetní období delší než rok může být jen první období účetní jednotky vzniklé v posledních třech '
                    . 'měsících účetního roku, a to do konce následujícího roku (§ 3 odst. 2 zákona o účetnictví).', 422);
            }
            if ($fiscalYear !== $label) {
                return Json::error($response, 'validation_failed',
                    'fiscal_year prodlouženého prvního období je rok jeho konce (' . $label . ').', 422);
            }
            $expectedYear = $label;
        } else {
            $expectedYear = $secondInYear ? $fiscalYear : $calendar->fiscalYearOfDate($startsOn);
        }
        if ($fiscalYear !== $expectedYear) {
            return Json::error($response, 'validation_failed',
                'fiscal_year musí být účetní rok firmy, do kterého patří počátek období (' . $expectedYear
                . '). U hospodářského roku 1. 7. 2025 – 30. 6. 2026 je to 2025.', 422);
        }

        // EP-4: založení období a jeho auditní událost v jedné transakci (audit sdílí tutéž
        // Connection/PDO) — selhání auditu rollbackne i vytvoření období.
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $id = $this->periods->create($supplierId, $fiscalYear, $startsOn, $endsOn);
            $this->log($request, 'accounting.period_created', $id, ['fiscal_year' => $fiscalYear]);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\PDOException $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (($e->errorInfo[0] ?? null) === '23000') {
                return Json::error($response, 'duplicate_period', 'Účetní období pro tento rok už existuje.', 409);
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return Json::ok($response, $this->periods->findById($supplierId, $id), 201);
    }

    public function status(Request $request, Response $response, array $args): Response
    {
        // Změna stavu období (vč. znovuotevření) je admin-only (§35 — uzávěrka).
        if (!$this->requireAdmin($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);

        $period = $this->periods->findById($supplierId, $id);
        if ($period === null) {
            return Json::error($response, 'not_found', 'Účetní období nenalezeno.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $status = trim((string) ($body['status'] ?? ''));
        if (!in_array($status, self::STATUSES, true)) {
            return Json::error($response, 'validation_failed',
                "status musí být 'open', 'closing', 'closed', 'reviewed' nebo 'approved'.", 422);
        }

        $from = (string) $period['status'];
        if ($from === $status) {
            return Json::ok($response, $period);
        }

        // §17/7 ZoÚ (EP-5): schválená závěrka je definitivní. Ze stavu 'approved' NEvede
        // žádný přechod stavu ven — schválení nelze zrušit ani přepsat; opravy se dělají
        // v období zjištění (§35 ZoÚ). Odmítáme dřív než matici, s jasnou hláškou.
        if ($from === 'approved') {
            return Json::error($response, 'approval_is_final',
                'Schválenou účetní závěrku nelze zrušit ani změnit přechodem stavu — schválení je dle '
                . '§17 odst. 7 ZoÚ definitivní. Případné opravy proveďte v období, kdy byla chyba zjištěna '
                . '(§35 ZoÚ), nikoli zrušením schválení.', 422);
        }

        // Matice přechodů F4 §2.4 — open↔closing a closing→closed jen přes workflow.
        if (in_array("{$from}→{$status}", ['open→closing', 'closing→open', 'closing→closed'], true)) {
            return Json::error($response, 'use_closing_workflow',
                'Tento přechod se provádí uzávěrkovým průvodcem (closing/start, closing/abort, POST /close).', 422);
        }
        $transition = "{$from}→{$status}";
        if ($transition === 'closed→open' && !RequestAuthorization::mayOverridePeriodProtection($request)) {
            return Json::error($response, 'period_closed',
                'Uzavřené účetní období lze znovu otevřít jen v aplikaci, přes API token ne.', 409);
        }
        // Povolené přechody přes /status: vratná interní kontrola (reviewed), nevratné
        // zákonné schválení (approved) a reopen. Rušení zákonného schválení tu NENÍ.
        if (!in_array($transition, [
            'closed→reviewed',   // interní kontrola / review (vratná)
            'reviewed→closed',   // zrušení interní kontroly (vratná, reason)
            'closed→approved',   // zákonné schválení (nevratné, confirm)
            'reviewed→approved', // zákonné schválení (nevratné, confirm)
            'closed→open',       // znovuotevření (reason + R3 guard)
        ], true)) {
            return Json::error($response, 'invalid_status_transition',
                "Přechod '{$from}' → '{$status}' není povolen.", 422);
        }

        $rowVersion = $body['row_version'] ?? null;
        if (!is_numeric($rowVersion) || (int) $rowVersion < 1) {
            return Json::error($response, 'validation_failed', 'row_version je povinný (celé číslo ≥ 1).', 422);
        }
        $rowVersion = (int) $rowVersion;

        $reason = mb_trim((string) ($body['reason'] ?? ''));
        $confirm = (bool) ($body['confirm'] ?? false);
        $isApproval = in_array($transition, ['closed→approved', 'reviewed→approved'], true);

        if ($isApproval && !$confirm) {
            return Json::error($response, 'validation_failed',
                'Schválení závěrky vyžaduje confirm=true — schválení je NEVRATNÉ; po schválení už knihy '
                . 'nelze znovu otevřít ani schválení zrušit (§17 odst. 7 ZoÚ).', 422);
        }
        // Vratné přechody (zrušení interní kontroly, reopen) vyžadují auditní důvod.
        if (in_array($transition, ['closed→open', 'reviewed→closed'], true)
            && $reason === '') {
            return Json::error($response, 'validation_failed',
                'Zdůvodnění je povinné — auditní stopa dle §17 odst. 7 ZoÚ.', 422);
        }

        // Metadata NEVRATNÉHO zákonného schválení (§17/7): orgán/osoba, odkaz na
        // rozhodnutí o schválení závěrky a hash schváleného dokumentu. Vše volitelné,
        // ukládá se jen při přechodu na 'approved' a už se nikdy nemaže.
        $approval = [];
        if ($isApproval) {
            $body_ = static fn (string $k): string => trim((string) ($body[$k] ?? ''));
            if (mb_strlen($body_('approval_body')) > self::APPROVAL_FIELD_MAX
                || mb_strlen($body_('approval_decision_ref')) > self::APPROVAL_FIELD_MAX
                || mb_strlen($body_('approval_document_hash')) > self::APPROVAL_HASH_MAX) {
                return Json::error($response, 'validation_failed',
                    'approval_body a approval_decision_ref smí mít max. ' . self::APPROVAL_FIELD_MAX
                    . ' znaků, approval_document_hash max. ' . self::APPROVAL_HASH_MAX . '.', 422);
            }
            $approval = [
                'body'          => $body_('approval_body') !== '' ? $body_('approval_body') : null,
                'decision_ref'  => $body_('approval_decision_ref') !== '' ? $body_('approval_decision_ref') : null,
                'document_hash' => $body_('approval_document_hash') !== '' ? $body_('approval_document_hash') : null,
            ];
        }

        // EP-4: CAS změna stavu období a její auditní událost běží v JEDNÉ transakci —
        // ActivityLogger sdílí tutéž Connection/PDO (PHP-DI singleton), takže INSERT do
        // activity_log je součástí téže tx jako UPDATE stavu. Selhání auditu tak rollbackne
        // i změnu stavu (§17/7, §35 ZoÚ — žádný neauditovaný přechod stavu závěrky). CAS je
        // atomický, takže případný retry celé transakce nevytvoří duplicitní událost.
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if ($transition === 'closed→open') {
                $failure = $this->reopenFailure($supplierId, $id, $rowVersion);
                if ($failure !== null) {
                    if ($ownTx) {
                        $pdo->rollBack();
                    }
                    return Json::error($response, ...$failure);
                }
            }
            // EP-14: zákonné schválení (approved) je NEVRATNÉ (§17/7) — nesmí projít, dokud
            // není uložená zmražená historická kategorie ÚJ (§1e). Zmražení uzávěrka dělá při
            // uzavření knih, ale pokud tehdy selhalo (viz ClosingService::closeBooks warning),
            // dozmrazíme ho tady; když ani teď nejde, schválení tvrdě zablokujeme (ne tiše).
            if ($isApproval) {
                try {
                    $this->categories->ensureFrozen($supplierId, $id);
                } catch (\Throwable $e) {
                    // Odvolaná transakce (1020/1213) není chybějící kategorie.
                    if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                        throw $e;
                    }
                    if ($ownTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return Json::error($response, 'category_not_frozen',
                        'Účetní závěrku nelze zákonně schválit: historická kategorie účetní jednotky '
                        . '(§1e ZoÚ) není uložená a její zmražení selhalo (' . $e->getMessage() . '). '
                        . 'Doplň podklady kategorizace (rozvahové mapování / počet zaměstnanců) a schválení zopakuj.', 422);
                }
                // Totéž pro automatické sekce přílohy k závěrce (§ 18/1/c): jejich zmražení
                // při uzavření knih mohlo selhat (varování kroku close_books).
                try {
                    $this->statementNotes->ensureFrozen($supplierId, $id, $this->userId($request));
                } catch (\Throwable $e) {
                    if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                        throw $e;
                    }
                    if ($ownTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return Json::error($response, 'statement_notes_not_frozen',
                        'Účetní závěrku nelze zákonně schválit: automatické sekce přílohy k závěrce '
                        . 'nejsou zmražené a jejich zmražení selhalo (' . $e->getMessage() . '). '
                        . 'Doplňte podklady kategorizace a schválení zopakujte.', 422);
                }
            }
            if (!$this->periods->setStatusCas($id, $supplierId, $status, $rowVersion, $this->userId($request), $approval)) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return Json::error($response, 'version_conflict',
                    'Období mezitím změnil jiný uživatel — načtěte aktuální stav.', 409);
            }

            $action = match ($transition) {
                'closed→approved', 'reviewed→approved' => 'accounting.period_approved',
                'closed→open'     => 'accounting.period_reopened',
                'closed→reviewed' => 'accounting.period_reviewed',
                'reviewed→closed' => 'accounting.period_review_cancelled',
            };
            $payload = ['from' => $from, 'to' => $status, 'fiscal_year' => $period['fiscal_year']];
            if ($reason !== '') {
                $payload['reason'] = $reason;
            }
            // Zákonné schválení — do auditní stopy zapiš i doložení schválení (orgán,
            // rozhodnutí, hash), pokud byla zadaná; approval pole se nikdy nemažou.
            if ($isApproval) {
                foreach (['body' => 'approval_body', 'decision_ref' => 'approval_decision_ref', 'document_hash' => 'approval_document_hash'] as $k => $logKey) {
                    if (($approval[$k] ?? null) !== null) {
                        $payload[$logKey] = $approval[$k];
                    }
                }
            }
            $this->log($request, $action, $id, $payload);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return Json::ok($response, $this->periods->findById($supplierId, $id));
    }

    /** @return array{string,string,int}|null */
    private function reopenFailure(int $supplierId, int $id, int $rowVersion): ?array
    {
        $period = $this->periods->findForUpdate($id, $supplierId);
        if ($period === null || (int) $period['row_version'] !== $rowVersion || $period['status'] !== 'closed') {
            return ['version_conflict', 'Období mezitím změnil jiný uživatel — načtěte aktuální stav.', 409];
        }
        $endsOn = (string) $period['ends_on'];
        $next = $this->periods->nextPeriod($supplierId, $endsOn, forUpdate: true);
        $deadline = $this->periods->expiredReopenDeadline($endsOn, $next['ends_on'] ?? null);
        if ($deadline !== null) {
            return ['reopen_deadline_passed', 'Lhůta pro znovuotevření účetních knih skončila dne ' . $deadline . ' (§ 17 odst. 7 ZoÚ).', 422];
        }

        $blocking = [];
        if ($next !== null && $this->closingRepo->hasOpeningEntries(
            $supplierId,
            (int) $next['id'],
            $this->closingRepo->takenOverOpeningEntryIds($supplierId, $id),
        )) {
            $blocking[] = 'Otevření nového roku';
        }
        if ($this->closingRepo->hasClosingEntries($supplierId, $id)) {
            $blocking[] = 'Uzavření knih';
        }
        if ($blocking !== []) {
            return ['closing_entries_exist',
                'Období má zaúčtované závěrkové zápisy — nejprve v uzávěrkovém průvodci vezměte zpět krok '
                . implode(' a ', $blocking) . '.', 422];
        }
        return null;
    }

    /**
     * Změna hranic PRVNÍHO účetního období (§ 3 ZoÚ: první období začíná dnem vzniku
     * účetní jednotky). Automat zakládá období podle kalendáře firmy, takže firma
     * vzniklá v průběhu roku dostala 1. 1. – 31. 12. (#227).
     *
     * Jen nejstarší otevřené období a žádný zápis deníku mimo nové hranice, jinak by
     * zápis ležel mimo své období (výkazy, PS, otevírací zápis s entry_date = starts_on).
     *
     * Bez `ends_on` (dosavadní tvar požadavku) se mění jen začátek v rámci téhož účetního
     * roku, konec ani label se nemění. S `ends_on` (volitelně spolu se `starts_on`) smí
     * konec být řádný konec účetního roku začátku, nebo (začíná-li období v posledních
     * třech měsících roku) konec následujícího roku (prodloužené první období,
     * {@see FirstAccountingPeriodBounds}). Label `fiscal_year` je pak rok konce: za něj se
     * podává DPPO (§ 21a písm. d) ZDP) a podle něj období hledá uzávěrka i odpisy.
     * Kalendář firmy (kalendářní vs. hospodářský rok) musí po změně zůstat stejný,
     * jinak by automat zakládal další roky jinak.
     */
    public function updateStart(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireWrite($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        $id = (int) ($args['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);

        $startsOn = trim((string) ($body['starts_on'] ?? ''));
        $endsOn = trim((string) ($body['ends_on'] ?? ''));
        $boundsRequest = $endsOn !== '';
        if ($boundsRequest && !$this->isDate($endsOn)) {
            return Json::error($response, 'validation_failed', 'ends_on musí být datum (YYYY-MM-DD).', 422);
        }
        if (($startsOn !== '' || !$boundsRequest) && !$this->isDate($startsOn)) {
            return Json::error($response, 'validation_failed', 'starts_on musí být datum (YYYY-MM-DD).', 422);
        }
        $rowVersion = $body['row_version'] ?? null;
        if (!is_numeric($rowVersion) || (int) $rowVersion < 1) {
            return Json::error($response, 'validation_failed', 'row_version je povinný (celé číslo ≥ 1).', 422);
        }
        $rowVersion = (int) $rowVersion;

        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $fail = function (string $code, string $message, int $status, array $extra = []) use ($pdo, $ownTx, $response): Response {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return Json::error($response, $code, $message, $status, $extra);
        };
        try {
            // Zámek všech období firmy ve stejném pořadí jako účtování (DimensionPeriodGuard),
            // takže souběžně nevznikne zápis do dnů, které se z období vyjímají.
            $before = $this->periods->fiscalCalendarSnapshot($supplierId, true);
            $period = null;
            foreach ($before['periods'] as $candidate) {
                if ((int) $candidate['id'] === $id) {
                    $period = $candidate;
                }
            }
            if ($period === null) {
                return $fail('not_found', 'Účetní období nenalezeno.', 404);
            }
            $oldStart = (string) $period['starts_on'];
            $oldEnd = (string) $period['ends_on'];
            $fiscalYear = (int) $period['fiscal_year'];
            $startsOn = $startsOn !== '' ? $startsOn : $oldStart;
            $endsOn = $boundsRequest ? $endsOn : $oldEnd;
            if ($startsOn === $oldStart && $endsOn === $oldEnd) {
                if ($ownTx) {
                    $pdo->commit();
                }
                return Json::ok($response, $this->periods->findById($supplierId, $id));
            }
            if ((string) $period['status'] !== 'open') {
                return $fail('period_not_open', $boundsRequest
                    ? 'Hranice jdou změnit jen u otevřeného období.'
                    : 'Začátek jde změnit jen u otevřeného období.', 422);
            }
            foreach ($before['periods'] as $other) {
                if ((int) $other['id'] !== $id && (string) $other['starts_on'] < $oldStart) {
                    return $fail('not_first_period', $boundsRequest
                        ? 'Hranice jdou změnit jen u prvního účetního období firmy. Navazující období začíná dnem po konci předchozího a trvá účetní rok.'
                        : 'Začátek jde změnit jen u prvního účetního období firmy. Navazující období začíná dnem po konci předchozího.', 422);
                }
            }
            if ($startsOn !== $oldStart && StockAccountingMethodSettings::hasPeriodStart($pdo, $supplierId, $oldStart)) {
                return $fail('period_stock_method_start_locked', 'K prvnímu dni tohoto období je nastavena změna způsobu účtování zásob. Začátek období nelze posunout.', 409);
            }
            if ($startsOn >= $endsOn) {
                return $fail('validation_failed', 'Začátek období musí být před jeho koncem.', 422);
            }
            // Prodloužené období mění i dosavadní tvar požadavku na pravidla hranic, aby
            // posun začátku nenarazil na „jiný rok" jen kvůli délce období.
            $boundsMode = $boundsRequest || FiscalCalendar::isLongerThanYear($oldStart, $oldEnd);
            $newYear = $fiscalYear;
            if ($boundsMode) {
                $label = FirstAccountingPeriodBounds::labelFor($before['calendar'], $startsOn, $endsOn);
                if ($label === null) {
                    $allowed = array_map(
                        static fn (array $e): string => self::czDate($e['ends_on']),
                        FirstAccountingPeriodBounds::allowedEnds($before['calendar'], $startsOn),
                    );
                    return $fail('period_end_not_allowed',
                        'První účetní období začínající ' . self::czDate($startsOn) . ' může skončit jen '
                        . implode(' nebo ', $allowed) . '. Do konce následujícího roku ho lze prodloužit jen účetní '
                        . 'jednotce vzniklé v posledních třech měsících účetního roku (§ 3 odst. 2 zákona o účetnictví).', 422,
                        ['allowed_ends' => FirstAccountingPeriodBounds::allowedEnds($before['calendar'], $startsOn)]);
                }
                $newYear = $label;
                if ($newYear !== $fiscalYear) {
                    foreach ($before['periods'] as $other) {
                        if ((int) $other['id'] !== $id && (int) $other['fiscal_year'] === $newYear) {
                            return $fail('duplicate_period',
                                'Účetní období ' . FiscalPeriodKey::label($newYear) . ' už existuje. Prodloužené první období by s ním splynulo, nejprve ho smažte.', 409);
                        }
                    }
                    $bound = $this->periods->dataBoundToLabel($supplierId, $fiscalYear);
                    if ($bound !== []) {
                        return $fail('period_label_data_exists',
                            'Změnou konce by se období přeznačilo z roku ' . FiscalPeriodKey::label($fiscalYear) . ' na ' . $newYear
                            . ', ale k roku ' . FiscalPeriodKey::label($fiscalYear) . ' už existují data: ' . implode(', ', $bound)
                            . '. Nejprve je zrušte, pak hranice změňte.', 409, ['data' => $bound]);
                    }
                }
            } elseif ($before['calendar']->fiscalYearOfDate($startsOn) !== $fiscalYear) {
                return $fail('validation_failed',
                    'Nový začátek musí patřit do účetního roku ' . FiscalPeriodKey::label($fiscalYear) . '. Období se jen zkracuje nebo prodlužuje v rámci téhož roku.', 422);
            }
            $overlap = $this->periods->overlapping($supplierId, $startsOn, $endsOn, $id);
            if ($overlap !== null) {
                return $fail('period_overlap',
                    'Období by se překrývalo s obdobím ' . FiscalPeriodKey::label((int) $overlap['fiscal_year']) . '.', 422);
            }
            $activation = $pdo->prepare('SELECT accounting_activation_status FROM supplier WHERE id = ?');
            $activation->execute([$supplierId]);
            if ((string) $activation->fetchColumn() === 'running') {
                return $fail('activation_running',
                    'Právě běží doúčtování dokladů při aktivaci účetnictví. Hranice období změňte, až doběhne.', 409);
            }
            $entries = $this->periods->journalEntriesBefore($supplierId, $id, $startsOn);
            if ($entries['count'] > 0) {
                return $fail('entries_before_start',
                    'V období je ' . $entries['count'] . ' zápisů v deníku s datem před novým začátkem (nejstarší '
                    . $entries['first_date'] . '). Nejprve je stornujte nebo přeúčtujte do pozdějšího data.', 409,
                    ['entries_count' => $entries['count'], 'first_entry_date' => $entries['first_date']]);
            }
            $after = $this->periods->journalEntriesAfter($supplierId, $id, $endsOn);
            if ($after['count'] > 0) {
                return $fail('entries_after_end',
                    'V období je ' . $after['count'] . ' zápisů v deníku s datem po novém konci (poslední '
                    . $after['last_date'] . '). Nejprve je stornujte nebo přeúčtujte do dřívějšího data.', 409,
                    ['entries_count' => $after['count'], 'last_entry_date' => $after['last_date']]);
            }
            $proposed = array_map(
                static fn (array $p): array => (int) $p['id'] === $id
                    ? array_replace($p, ['fiscal_year' => $newYear, 'starts_on' => $startsOn, 'ends_on' => $endsOn])
                    : $p,
                $before['periods'],
            );
            if ($this->periods->fiscalCalendarFor($supplierId, $proposed, true)->startMonth() !== $before['calendar']->startMonth()) {
                return $fail('fiscal_calendar_changed',
                    'Změna by firmě změnila začátek účetního roku. Nejprve v Nastavení firmy vyplňte, kterým měsícem účetní rok začíná.', 422);
            }
            $updated = $boundsMode
                ? $this->periods->updateBoundsCas($id, $supplierId, $newYear, $startsOn, $endsOn, $rowVersion)
                : $this->periods->updateStartsOnCas($id, $supplierId, $startsOn, $rowVersion);
            if (!$updated) {
                return $fail('version_conflict', 'Období mezitím změnil jiný uživatel — načtěte aktuální stav.', 409);
            }
            // Doklady starší než začátek účetnictví se neúčtují; aktivace účetnictví tak
            // nebude doúčtovávat dny, které do prvního období nepatří.
            $pdo->prepare(
                'UPDATE supplier SET accounting_starts_on = ?
                  WHERE id = ? AND accounting_starts_on IS NOT NULL AND accounting_starts_on < ?'
            )->execute([$startsOn, $supplierId, $startsOn]);
            if ($boundsMode) {
                $this->log($request, 'accounting.period_bounds_changed', $id, [
                    'from' => ['fiscal_year' => $fiscalYear, 'starts_on' => $oldStart, 'ends_on' => $oldEnd],
                    'to' => ['fiscal_year' => $newYear, 'starts_on' => $startsOn, 'ends_on' => $endsOn],
                    'prolonged' => FiscalCalendar::isLongerThanYear($startsOn, $endsOn),
                ]);
            } else {
                $this->log($request, 'accounting.period_start_changed', $id, [
                    'fiscal_year' => $fiscalYear,
                    'from' => $oldStart,
                    'to' => $startsOn,
                ]);
            }
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\PDOException $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Souběžně založené období téhož roku (UNIQUE supplier × fiscal_year).
            if (($e->errorInfo[1] ?? null) === 1062) {
                return Json::error($response, 'duplicate_period', 'Účetní období pro tento rok už existuje.', 409);
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return Json::ok($response, $this->periods->findById($supplierId, $id));
    }

    /** Změna účetního roku nebo vstup do likvidace, viz {@see AccountingYearChange}. Jen v aplikaci, přes API token ne. */
    public function changeYear(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $kind = $body['kind'] ?? null;
        $date = trim((string) ($body[$kind === AccountingYearChange::LIQUIDATION ? 'entered_on' : 'ends_on'] ?? ''));
        if (!in_array($kind, [AccountingYearChange::YEAR, AccountingYearChange::LIQUIDATION], true)) {
            return Json::error($response, 'validation_failed', "kind musí být 'year_change' nebo 'liquidation'.", 422);
        }
        if (!$this->isDate($date)) {
            return Json::error($response, 'validation_failed', $kind === AccountingYearChange::LIQUIDATION
                ? 'entered_on musí být datum (YYYY-MM-DD).' : 'ends_on musí být datum (YYYY-MM-DD).', 422);
        }
        return $this->yearChangeTransaction($request, $response, $args, 'accounting.year_changed', ['kind' => $kind, 'date' => $date],
            fn (int $supplierId, int $id, int $rowVersion): array => $this->yearChange->change($supplierId, $id, $rowVersion, $kind, $date));
    }

    /** Vrácení změny účetního roku nebo vstupu do likvidace. */
    public function undoYearChange(Request $request, Response $response, array $args): Response
    {
        return $this->yearChangeTransaction($request, $response, $args, 'accounting.year_change_undone', [],
            fn (int $supplierId, int $id, int $rowVersion): array => $this->yearChange->undo($supplierId, $id, $rowVersion));
    }

    /**
     * @param array<string,mixed> $args
     * @param array<string,mixed> $audit
     * @param callable(int,int,int):array{period:array<string,mixed>, next:?array<string,mixed>, moved_entries:int} $work
     */
    private function yearChangeTransaction(Request $request, Response $response, array $args, string $event, array $audit, callable $work): Response
    {
        if (!$this->requireAdmin($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        if (!RequestAuthorization::mayOverridePeriodProtection($request)) {
            return Json::error($response, 'forbidden', 'Účetní rok lze měnit jen v aplikaci, přes API token ne.', 403);
        }
        $rowVersion = ((array) ($request->getParsedBody() ?? []))['row_version'] ?? $request->getQueryParams()['row_version'] ?? null;
        if (!is_numeric($rowVersion) || (int) $rowVersion < 1) {
            return Json::error($response, 'validation_failed', 'row_version je povinný (celé číslo ≥ 1).', 422);
        }
        $id = (int) ($args['id'] ?? 0);
        try {
            $result = (new DimensionPeriodGuard($this->db))->transaction(function () use ($work, $supplierId, $id, $rowVersion, $request, $event, $audit): array {
                $before = $this->periods->findById($supplierId, $id);
                $result = $work($supplierId, $id, (int) $rowVersion);
                $bounds = static fn (?array $p): ?array => $p === null ? null : array_intersect_key($p, array_flip(['id', 'fiscal_year', 'starts_on', 'ends_on']));
                $this->log($request, $event, $id, $audit + ['before' => $bounds($before), 'after' => $bounds($result['period']),
                    'next' => $bounds($result['next']), 'moved_entries' => $result['moved_entries']]);
                return $result;
            });
        } catch (AccountingYearChangeException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->status, $e->extra);
        }
        return Json::ok($response, $result);
    }

    private static function czDate(string $iso): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
        return $d === false ? $iso : $d->format('j. n. Y');
    }

    /**
     * Smazání omylem vzniklého prázdného období (typicky rok založený zaúčtováním dokladu
     * se starým datem). Pravidla a zámky drží {@see AccountingPeriodDeletion}; smazání
     * i auditní záznam běží v jedné transakci. Jen v aplikaci, přes API token ne.
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!$this->requireAdmin($request, $response, $err)) return $err;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->requireDoubleEntry($this->db, $supplierId, $response, $err)) return $err;
        if (!RequestAuthorization::mayOverridePeriodProtection($request)) {
            return Json::error($response, 'period_delete_token_forbidden',
                'Účetní období lze smazat jen v aplikaci, přes API token ne.', 403);
        }
        $id = (int) ($args['id'] ?? 0);
        $rowVersion = $request->getQueryParams()['row_version'] ?? (((array) ($request->getParsedBody() ?? []))['row_version'] ?? null);
        if (!is_numeric($rowVersion) || (int) $rowVersion < 1) {
            return Json::error($response, 'validation_failed', 'row_version je povinný (celé číslo ≥ 1).', 422);
        }

        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $period = $this->deletion->delete($supplierId, $id, (int) $rowVersion);
            $this->log($request, 'accounting.period_deleted', $id, [
                'fiscal_year' => (int) $period['fiscal_year'],
                'starts_on' => (string) $period['starts_on'],
                'ends_on' => (string) $period['ends_on'],
                'created_reason' => $period['created_reason'] ?? null,
            ]);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (AccountingPeriodDeletionException $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->extra);
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return Json::ok($response, ['deleted' => true, 'id' => $id]);
    }

    private function isDate(string $v): bool
    {
        $d = \DateTimeImmutable::createFromFormat('Y-m-d', $v);
        return $d !== false && $d->format('Y-m-d') === $v;
    }

    private function log(Request $request, string $action, int $entityId, array $payload): void
    {
        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log(
            $action,
            $this->userId($request),
            'accounting_period',
            $entityId,
            $payload,
            $ip,
            $request->getHeaderLine('User-Agent'),
            $this->currentSupplierId($request),
        );
    }
}
