<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\AccountingDocument;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Accrual\AccrualAgendaGuard;
use MyInvoice\Service\Accounting\Accrual\AccrualItemRepository;
use MyInvoice\Service\Accounting\Accrual\AccrualScheduleCalculator;
use MyInvoice\Service\Accounting\Closing\AccrualDeferralService;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\FiscalCalendar;

/**
 * Časové rozlišení dokladu na straně „Účetní doklad": řádky s obdobím od–do, kolik z nich
 * připadá na které účetní období a jak se odklad zaúčtoval.
 *
 * Nic se tu nerozhoduje znovu. Řádek přijaté faktury oceňuje {@see AccrualDeferralService::prepaidExpenseCostCzk()},
 * po zaúčtovaném odkladu stejnou hodnotou, ze které uzávěrka rozpouští
 * ({@see AccrualDeferralService::prepaidExpenseReleaseBasisCzk()}). Ostatní položka se bere po
 * zdrojových zápisech deníku jako v uzávěrce ({@see AccrualDeferralService::otherItemDocumentSources()}).
 * Poměr dnů počítá {@see AccrualScheduleCalculator}, „doklad nese odklad sám"
 * {@see AccrualDeferralService::deferredOnDocumentFilter()} a řádky agendy {@see AccrualAgendaGuard}.
 * Stav se čte ze zápisů uzávěrky: odklad (`source_id` = období dokladu) a rozpuštění do
 * dalšího období (`source_id` = báze + předchozí období, {@see ClosingSourceId}). Co uzávěrka
 * teprve udělá, se uvádí jen u zaúčtovaného dokladu v založeném období.
 */
final class DocumentAccruals
{
    private const KINDS = [
        'prepaid_expense'  => ['label' => 'Náklady příštích období', 'source' => 'prepaid_expense_accrual', 'rule' => AccrualDeferralService::RULE_PREPAID_EXPENSE],
        'deferred_revenue' => ['label' => 'Výnosy příštích období', 'source' => 'deferred_revenue_accrual', 'rule' => AccrualDeferralService::RULE_DEFERRED_REVENUE],
    ];

    private const AGENDA_STATUSES = [
        'planned' => 'plán', 'posted' => 'zaúčtováno', 'linked' => 'navázáno na zápis', 'cancelled' => 'zrušeno',
    ];

    private const AGENDA_KINDS = ['release' => '', 'termination' => 'ukončení, ', 'adjustment' => 'úprava, '];

    /** Řádek odkládá a rozpouští uzávěrka. */
    private const MODE_CLOSING = 'closing';
    /** Řádek spravuje agenda Časové rozlišení. */
    private const MODE_AGENDA = 'agenda';
    /** Doklad či zdroj nese odklad sám (zaúčtovaný na 381/384), uzávěrka ho neodkládá. */
    private const MODE_OWN = 'own';

    public function __construct(
        private readonly Connection $db,
        private readonly AccrualDeferralService $deferrals,
        private readonly AccrualItemRepository $agenda,
    ) {}

    /**
     * Řádek bez dnešního období od–do blok nemá, i kdyby ho uzávěrka podle záznamu kroku
     * dál rozpouštěla; období po odkladu hlídá {@see AccrualDeferralService::accrualChangeBlocker()}.
     *
     * @param array<string,mixed> $pi přijatá faktura z {@see \MyInvoice\Repository\PurchaseInvoiceRepository::find()} včetně `items`
     * @return array<string,mixed>|null
     */
    public function forPurchaseInvoice(int $supplierId, array $pi): ?array
    {
        $lines = array_values(array_filter(
            (array) ($pi['items'] ?? []),
            static fn (array $it): bool => !empty($it['accrual_from']) && !empty($it['accrual_to']),
        ));
        if ($lines === []) {
            return null;
        }
        $id = (int) $pi['id'];
        $status = match ((string) $pi['status']) {
            'draft'     => 'draft',
            'cancelled' => 'cancelled',
            default     => 'active',
        };
        $costDate = (string) ($pi['effective_cost_date'] ?? $pi['tax_date'] ?? $pi['issue_date']);
        $periods = $this->periods($supplierId);
        $closing = $this->closingEntries($supplierId, 'prepaid_expense_accrual', $periods);
        $origin = self::periodOf($periods, $costDate, $this->calendar($supplierId));
        $deferredByClosing = $origin['id'] !== null && isset($closing[(int) $origin['id']]);
        $snapshot = $deferredByClosing ? $this->stepSnapshot((int) $origin['id'], 'prepaid_expense_accrual') : null;
        $storedCosts = $origin['id'] !== null ? $this->storedItemCosts((int) $origin['id']) : null;
        $onDocument = $status !== 'draft' && $this->deferredOnDocument($supplierId, $id);
        $agendaItems = $this->agendaItems($supplierId, 'purchase_invoice', $id);

        $costs = [];
        $accounts = [];
        $rows = [];
        foreach ($lines as $it) {
            $itemId = (int) $it['id'];
            $row = [
                'source' => 'purchase_invoice', 'purchase_invoice_id' => $id, 'item_id' => $itemId,
                'total_without_vat' => $it['total_without_vat'], 'currency_code' => $pi['currency'] ?? 'CZK',
                'exchange_rate' => $pi['exchange_rate'] ?? null,
            ];
            $agendaItem = $agendaItems['line'][$itemId] ?? null;
            $touched = $agendaItems['touched_document'] || isset($agendaItems['touched_lines'][$itemId]);
            // Záznam kroku ({@see AccrualDeferralService::snapshotItem()}) říká, které řádky uzávěrka
            // odložila a z jakého základu je rozpouští. Starší krok bez záznamu: uložené ocenění,
            // jinak každý řádek, který tehdy spravovala (ne agenda, ne odklad na dokladu, ne koncept
            // ani storno); u řádku s položkou agendy to nejde poznat, odklad se pak neuvádí.
            $snapItem = null;
            foreach ($snapshot ?? [] as $s) {
                if (!isset($s['source']) && (int) $s['doc_id'] === $id && (int) $s['item_id'] === $itemId) {
                    $snapItem = $s;
                    break;
                }
            }
            $inClosing = $snapshot !== null ? $snapItem !== null : $deferredByClosing && !$onDocument && ($storedCosts !== null
                ? array_key_exists($itemId, $storedCosts)
                : $status === 'active' && !$touched);
            $error = null;
            $basis = null;
            $accountCodes = [];
            try {
                $basis = match (true) {
                    $snapItem !== null => round((float) $snapItem['basis'], 2),
                    $inClosing         => $this->deferrals->prepaidExpenseReleaseBasisCzk($row + ['closing_cost_czk' => $storedCosts[$itemId] ?? null]),
                    default            => $this->deferrals->prepaidExpenseCostCzk($supplierId, $row, $costs),
                };
                $accountCodes = array_map('strval', array_keys($snapItem !== null
                    ? (array) $snapItem['accounts']
                    : $this->deferrals->prepaidExpenseAccounts($supplierId, $row, $accounts)));
            } catch (ClosingException $e) {
                $error = $e->getMessage();
            }
            $rows[] = [
                'text'      => $this->str($it['description'] ?? null),
                'accounts'  => $accountCodes,
                // Období ze záznamu kroku: z něj uzávěrka odložila a rozpouští i po změně řádku (#384).
                'from'      => (string) ($snapItem['from'] ?? $it['accrual_from']),
                'to'        => (string) ($snapItem['to'] ?? $it['accrual_to']),
                'cost_date' => $costDate,
                'basis'     => $basis,
                'error'     => $error,
                'agenda'    => $agendaItem,
                'mode'      => match (true) {
                    $agendaItem !== null => self::MODE_AGENDA,
                    $onDocument          => self::MODE_OWN,
                    default              => self::MODE_CLOSING,
                },
                'in_closing' => $inClosing,
                'mirrored'  => $snapshot !== null,
                'release_by_status' => true,
                'agenda_touched' => $touched,
                'note'      => null,
            ];
        }
        return $this->result($supplierId, 'prepaid_expense', $rows, $periods, $closing, $status, match (true) {
            $status === 'draft'     => in_array(true, array_column($rows, 'in_closing'), true)
                ? 'Doklad je teď koncept. Stav ukazuje jen zápisy uzávěrky, které v deníku jsou.'
                : 'Doklad není zaúčtovaný, rozpad je jen výpočet.',
            $status === 'cancelled' => 'Doklad je stornovaný. Stav ukazuje jen zápisy uzávěrky, které v deníku jsou.',
            $onDocument             => 'Doklad je zaúčtovaný přímo na účet časového rozlišení, odklad se rozpouští zápisy mimo uzávěrku.',
            default                 => null,
        });
    }

    /**
     * Ostatní položka se rozlišuje po zdrojových zápisech deníku jako v uzávěrce: řádek na
     * zdroj (původní zápis, storno či oprava dvojice v jiném období) s jeho obratem na
     * výsledkových účtech a datem zápisu.
     *
     * @param array<string,mixed> $item ostatní položka z {@see \MyInvoice\Repository\OtherItemRepository::find()}
     * @return array<string,mixed>|null
     */
    public function forOtherItem(int $supplierId, array $item): ?array
    {
        if (empty($item['accrual_from']) || empty($item['accrual_to'])) {
            return null;
        }
        $side = (string) $item['side'] === 'receivable' ? 'receivable' : 'payable';
        $kind = $side === 'receivable' ? 'deferred_revenue' : 'prepaid_expense';
        // Uzávěrka bere zdroje z deníku bez ohledu na stav položky; stav jen říká, co se slibuje.
        $status = match ((string) $item['status']) {
            'draft'                 => 'draft',
            'cancelled', 'reversed' => 'cancelled',
            default                 => 'active',
        };
        $itemId = (int) $item['id'];
        $periods = $this->periods($supplierId);
        $closing = $this->closingEntries($supplierId, self::KINDS[$kind]['source'], $periods);
        $agendaItems = $this->agendaItems($supplierId, 'other_item', $itemId);
        $agendaItem = $agendaItems['document'];
        $touched = $agendaItems['touched_document'];
        $sources = $status === 'draft' ? [] : $this->deferrals->otherItemDocumentSources($supplierId, $itemId, $side);
        // Částka položky v Kč pro výpočet bez výsledkového obratu; cizí měna bez kurzu ji nemá.
        $itemCzk = ($item['amount_czk'] ?? null) !== null && $item['amount_czk'] !== ''
            ? round((float) $item['amount_czk'], 2)
            : (strtoupper((string) ($item['currency'] ?? 'CZK')) === 'CZK' ? round((float) $item['amount'], 2) : null);
        $noCzk = 'Položka nemá částku v Kč, rozpad nelze spočítat.';

        $rows = [];
        $snapshots = [];
        $calendar = $this->calendar($supplierId);
        foreach ($sources as $source) {
            $origin = self::periodOf($periods, $source['entry_date'], $calendar);
            $originId = $origin['id'] !== null && isset($closing[(int) $origin['id']]) ? (int) $origin['id'] : null;
            if ($originId !== null && !array_key_exists($originId, $snapshots)) {
                $snapshots[$originId] = $this->stepSnapshot($originId, self::KINDS[$kind]['source']);
            }
            $snapshot = $originId !== null ? $snapshots[$originId] : null;
            // Záznam kroku má za zdroj řádek na výsledkový účet; základ odkladu je jejich součet.
            $snapBasis = null;
            $snapAccounts = [];
            $snapPeriod = null;
            $snapParts = [];
            foreach ($snapshot ?? [] as $s) {
                if (($s['source'] ?? null) === 'other_item' && (int) $s['doc_id'] === $itemId
                    && (int) ($s['journal_entry_id'] ?? 0) === (int) $source['journal_entry_id']) {
                    $snapBasis = round(($snapBasis ?? 0.0) + (float) $s['basis'], 2);
                    $snapAccounts += (array) $s['accounts'];
                    $snapParts[] = round((float) $s['basis'], 2);
                    $snapPeriod ??= ['from' => (string) $s['from'], 'to' => (string) $s['to']];
                }
            }
            ksort($snapAccounts, SORT_STRING);
            $inSnapshot = $snapBasis !== null;
            // Zdroj celý na účtu odkladu nemá výsledkový obrat; rozpad ukáže částku položky,
            // jen je-li zdroj jediný (oprava či storno by ji jinak započetly vícekrát).
            $basis = match (true) {
                $snapBasis !== null          => $snapBasis,
                $source['accounts'] !== []   => round(array_sum($source['accounts']), 2),
                default                      => count($sources) === 1 ? $itemCzk : null,
            };
            $rows[] = [
                'text'       => $this->str($item['title'] ?? null),
                'accounts'   => array_map('strval', array_keys($snapBasis !== null ? $snapAccounts : $source['accounts'])),
                'from'       => $snapPeriod['from'] ?? (string) $item['accrual_from'],
                'to'         => $snapPeriod['to'] ?? (string) $item['accrual_to'],
                'cost_date'  => $source['entry_date'],
                'basis'      => $basis,
                // Uzávěrka odkládá a rozpouští každý výsledkový účet zvlášť a zaokrouhluje po účtech.
                'parts'      => $snapParts !== [] ? $snapParts : ($source['accounts'] !== [] ? array_map(static fn ($v): float => round((float) $v, 2), array_values($source['accounts'])) : null),
                'error'      => $basis === null && $source['accounts'] === [] && count($sources) === 1 ? $noCzk : null,
                'agenda'     => $agendaItem,
                'mode'       => match (true) {
                    $agendaItem !== null          => self::MODE_AGENDA,
                    $source['deferred_on_source'] => self::MODE_OWN,
                    default                       => self::MODE_CLOSING,
                },
                'in_closing' => $snapshot !== null ? $inSnapshot
                    : !$touched && !$source['deferred_on_source'] && $originId !== null,
                'mirrored'   => $snapshot !== null,
                // Starší krok rozpouští ostatní položky po zdrojích v deníku bez ohledu na stav položky.
                'release_by_status' => false,
                'agenda_touched' => $touched,
                'note'       => $source['deferred_on_source']
                    ? 'Zápis ze dne ' . self::date($source['entry_date']) . ' je zaúčtovaný přímo na účet časového rozlišení, uzávěrka ho neodkládá.'
                    : (count($sources) > 1 ? 'Zdrojový zápis ze dne ' . self::date($source['entry_date']) . '.' : null),
            ];
        }
        if ($rows === []) {
            // Bez zdroje v deníku uzávěrka nic neodkládá; ukáže se jen výpočet z částky položky.
            $rows[] = [
                'text' => $this->str($item['title'] ?? null), 'accounts' => [],
                'from' => (string) $item['accrual_from'], 'to' => (string) $item['accrual_to'],
                'cost_date' => (string) ($item['accounting_on'] ?? $item['issued_on']),
                'basis' => $itemCzk, 'error' => $itemCzk === null ? $noCzk : null,
                'agenda' => $agendaItem, 'mode' => $agendaItem !== null ? self::MODE_AGENDA : null, 'in_closing' => false,
                'mirrored' => false, 'release_by_status' => false, 'agenda_touched' => $touched, 'note' => null,
            ];
        }
        return $this->result($supplierId, $kind, $rows, $periods, $closing, $status, match (true) {
            $status === 'draft'     => 'Položka není zaúčtovaná, rozpad je jen výpočet.',
            $status === 'cancelled' => 'Položka je stornovaná. Stav ukazuje jen zápisy uzávěrky, které v deníku jsou.',
            $sources === []         => 'Položka nemá v deníku zápis na výsledkovém účtu, uzávěrka ji neodkládá. Rozpad je jen výpočet.',
            default                 => null,
        });
    }

    /**
     * Rozpad základu řádku po účetních obdobích od období dokladu. První tranše je vše, co
     * k jeho konci připadá na dny do rozvahového dne (i dny před datem dokladu); další období
     * berou svou tranši {@see AccrualScheduleCalculator::recognizedBetween()}. Za posledním
     * založeným obdobím pokračuje po ročních obdobích stejné délky.
     *
     * @param list<array{id:?int, starts_on:string, ends_on:string}> $periods seřazená období firmy
     * @param array{id:?int, starts_on:string, ends_on:string} $origin období dokladu
     * @return list<array{period_id:?int, prior_period_id:?int, starts_on:string, ends_on:string, amount:float, origin:bool}>
     */
    public static function tranches(float $basis, string $from, string $to, array $periods, array $origin): array
    {
        $out = [[
            'period_id' => $origin['id'], 'prior_period_id' => null, 'starts_on' => $origin['starts_on'], 'ends_on' => $origin['ends_on'],
            'amount' => AccrualScheduleCalculator::cumRecognized($basis, $from, $to, $origin['ends_on']), 'origin' => true,
        ]];
        $prev = $origin;
        while ($prev['ends_on'] < $to) {
            $next = null;
            foreach ($periods as $p) {
                if ($p['starts_on'] > $prev['ends_on']) {
                    $next = $p;
                    break;
                }
            }
            $next ??= self::yearAfter($prev['ends_on']);
            $amount = AccrualScheduleCalculator::recognizedBetween($basis, $from, $to, $prev['ends_on'], $next['ends_on']);
            if ((int) round($amount * 100) !== 0) {
                $out[] = [
                    'period_id' => $next['id'], 'prior_period_id' => $prev['id'], 'starts_on' => $next['starts_on'],
                    'ends_on' => $next['ends_on'], 'amount' => $amount, 'origin' => false,
                ];
            }
            $prev = $next;
        }
        return $out;
    }

    /**
     * Tranše řádku složeného z částí (výsledkových účtů ostatní položky) jako součet tranší
     * po částech: uzávěrka počítá a zaokrouhluje každý účet zvlášť.
     *
     * @param list<float> $parts
     * @param list<array{id:?int, starts_on:string, ends_on:string}> $periods
     * @param array{id:?int, starts_on:string, ends_on:string} $origin
     * @return list<array{period_id:?int, prior_period_id:?int, starts_on:string, ends_on:string, amount:float, origin:bool}>
     */
    public static function trancheSum(array $parts, string $from, string $to, array $periods, array $origin): array
    {
        $sum = [];
        foreach ($parts as $part) {
            foreach (self::tranches($part, $from, $to, $periods, $origin) as $t) {
                $key = $t['starts_on'];
                $sum[$key] = isset($sum[$key]) ? ['amount' => round($sum[$key]['amount'] + $t['amount'], 2)] + $sum[$key] : $t;
            }
        }
        ksort($sum, SORT_STRING);
        return array_values($sum);
    }

    /**
     * Období firmy, do kterého padá den; mimo založená období účetní rok podle kalendáře firmy.
     *
     * @param list<array{id:?int, starts_on:string, ends_on:string}> $periods
     * @return array{id:?int, starts_on:string, ends_on:string}
     */
    public static function periodOf(array $periods, string $date, ?FiscalCalendar $calendar = null): array
    {
        $date = substr($date, 0, 10);
        foreach ($periods as $p) {
            if ($date >= $p['starts_on'] && $date <= $p['ends_on']) {
                return $p;
            }
        }
        $calendar ??= FiscalCalendar::calendar();
        $year = $calendar->fiscalYearOfDate($date);
        return ['id' => null, 'starts_on' => $calendar->periodStart($year), 'ends_on' => $calendar->periodEnd($year)];
    }

    private function calendar(int $supplierId): FiscalCalendar
    {
        return (new AccountingPeriodRepository($this->db))->fiscalCalendar($supplierId);
    }

    /** @return array{id:null, starts_on:string, ends_on:string} */
    private static function yearAfter(string $endsOn): array
    {
        $start = (new \DateTimeImmutable($endsOn))->modify('+1 day');
        return ['id' => null, 'starts_on' => $start->format('Y-m-d'), 'ends_on' => $start->modify('+1 year -1 day')->format('Y-m-d')];
    }

    /**
     * Doplní řádkům tranše a stav a sestaví blok.
     *
     * Odklad a rozpuštění, které v deníku jsou, se uvedou vždy, když je řádek v uzávěrce
     * (`in_closing`), i u řádku, který potom převzala agenda nebo doklad stornoval. Co
     * uzávěrka teprve udělá, jen u zaúčtovaného dokladu, jehož řádek uzávěrka spravuje,
     * a jen když období dokladu je založené.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<array{id:int, starts_on:string, ends_on:string}> $periods
     * @param array<int,array{document_no:string, entry_date:string}> $closing
     * @return array<string,mixed>
     */
    private function result(int $supplierId, string $kind, array $rows, array $periods, array $closing, string $status, ?string $note): array
    {
        $account = $this->deferrals->deferralAccount($supplierId, self::KINDS[$kind]['rule']);
        $base = $kind === 'deferred_revenue' ? ClosingSourceId::DEFERRED_REVENUE_RELEASE_BASE : ClosingSourceId::PREPAID_EXPENSE_RELEASE_BASE;
        $calendar = $this->calendar($supplierId);
        foreach ($rows as &$row) {
            $row['tranches'] = [];
            if ($row['basis'] === null) {
                continue;
            }
            $origin = self::periodOf($periods, $row['cost_date'], $calendar);
            $tranches = self::trancheSum($row['parts'] ?? [(float) $row['basis']], $row['from'], $row['to'], $periods, $origin);
            $deferred = round((float) $row['basis'] - $tranches[0]['amount'], 2);
            // Slib jen tam, kde krok odkladu období dokladu teprve proběhne (období otevřené nebo
            // v uzávěrce, bez zápisu odkladu); po kroku platí jen to, co odložil.
            $pending = $origin['id'] !== null && !isset($closing[(int) $origin['id']])
                && in_array($origin['status'] ?? 'open', ['open', 'closing'], true);
            $managed = $status === 'active' && $row['mode'] === self::MODE_CLOSING && !$row['agenda_touched'];
            foreach ($tranches as $t) {
                $state = null;
                if ($t['origin'] && (int) round($deferred * 100) !== 0) {
                    $entry = $row['in_closing'] ? ($closing[(int) $t['period_id']] ?? null) : null;
                    $state = match (true) {
                        $entry !== null => 'zbytek ' . self::money($deferred) . ' odložen na ' . $account . ' zápisem ' . $entry['document_no'] . ' z ' . self::date($entry['entry_date']),
                        $managed && $pending => 'zbytek ' . self::money($deferred) . ' odloží na ' . $account . ' uzávěrka období',
                        default         => null,
                    };
                } elseif (!$t['origin']) {
                    // Rozpuštění zrcadlí odklad: bez odkladu uzávěrky ho openNext nedělá.
                    $entry = $row['in_closing'] && $t['prior_period_id'] !== null ? ($closing[$base + (int) $t['prior_period_id']] ?? null) : null;
                    $entry = $entry !== null && self::releasedByClosing($row, $status) ? $entry : null;
                    $state = match (true) {
                        $entry !== null => 'rozpuštěno zápisem ' . $entry['document_no'] . ' z ' . self::date($entry['entry_date']),
                        $managed && ($row['in_closing'] || ($pending && (int) round($deferred * 100) !== 0)) => 'rozpustí otevření období',
                        default         => null,
                    };
                }
                $row['tranches'][] = [
                    'from'   => $t['starts_on'],
                    'to'     => $t['ends_on'],
                    'amount' => $t['amount'],
                    'origin' => $t['origin'],
                    'state'  => $state,
                ];
            }
        }
        unset($row);
        return [
            'title' => mb_strtolower(self::KINDS[$kind]['label']) . ', účet ' . $account,
            'note'  => $note,
            'rows'  => array_map(static function (array $row): array {
                unset($row['parts'], $row['mode'], $row['in_closing'], $row['mirrored'], $row['release_by_status'], $row['agenda_touched'], $row['cost_date']);
                return $row;
            }, $rows),
        ];
    }

    /** @return list<array{id:int, starts_on:string, ends_on:string}> */
    private function periods(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, starts_on, ends_on, status FROM accounting_periods WHERE supplier_id = ? ORDER BY starts_on');
        $stmt->execute([$supplierId]);
        return array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'starts_on' => (string) $r['starts_on'], 'ends_on' => (string) $r['ends_on'], 'status' => (string) $r['status']],
            $stmt->fetchAll(\PDO::FETCH_ASSOC),
        );
    }

    /**
     * Zaúčtované nestornované zápisy odkladu a rozpuštění uzávěrky podle `source_id`.
     *
     * @param list<array{id:int, starts_on:string, ends_on:string}> $periods
     * @return array<int,array{document_no:string, entry_date:string}>
     */
    private function closingEntries(int $supplierId, string $sourceType, array $periods): array
    {
        if ($periods === []) {
            return [];
        }
        $base = $sourceType === 'deferred_revenue_accrual' ? ClosingSourceId::DEFERRED_REVENUE_RELEASE_BASE : ClosingSourceId::PREPAID_EXPENSE_RELEASE_BASE;
        $ids = [];
        foreach ($periods as $p) {
            $ids[] = $p['id'];
            $ids[] = $base + $p['id'];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT source_id, document_no, entry_date FROM journal_entries
              WHERE supplier_id = ? AND source_type = ? AND source_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                AND posted_at IS NOT NULL AND reversed_by IS NULL'
        );
        $stmt->execute([$supplierId, $sourceType, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['source_id']] = ['document_no' => (string) $r['document_no'], 'entry_date' => (string) $r['entry_date']];
        }
        return $out;
    }

    /**
     * Rozpustil zápis otevření období tento řádek? Řádek, který kdy spravovala agenda,
     * {@see AccrualDeferralService::withoutAgendaItems()} z rozpuštění vyřadí; kdy to bylo,
     * z dnešního stavu poznat nejde (položku lze zrušit i smazat), takže se rozpuštění neuvádí.
     * Starší krok bez záznamu rozpouštěl řádky přijatých faktur podle stavu dokladu při otevření
     * období, koncept ani storno tedy ne; bere se dnešní stav (doklad v uzavřeném období se už
     * nemění) ({@see AccrualDeferralService::prepaidExpenseReleaseRows()}); ostatní
     * položky po zdrojích v deníku bez ohledu na stav.
     *
     * @param array<string,mixed> $row
     */
    private static function releasedByClosing(array $row, string $status): bool
    {
        if ($row['agenda_touched']) {
            return false;
        }
        return $row['mirrored'] || !$row['release_by_status'] || $status === 'active';
    }

    /**
     * Záznam kroku odkladu období ({@see AccrualDeferralService::closingDeferralSnapshots()}):
     * položky, které uzávěrka odložila; null = krok záznam neuložil (starší uzávěrka).
     *
     * @return list<array<string,mixed>>|null
     */
    private function stepSnapshot(int $periodId, string $sourceType): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT JSON_EXTRACT(payload, CONCAT('$.', ?, '.items')) FROM accounting_closing_steps
              WHERE period_id = ? AND step_key = 'deferrals'"
        );
        $stmt->execute([$sourceType, $periodId]);
        $json = $stmt->fetchColumn();
        $decoded = is_string($json) ? json_decode($json, true) : null;
        return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : null;
    }

    /**
     * Ocenění řádků přijatých faktur, ze kterého uzávěrka období odložila (`item_costs` kroku);
     * null = krok ocenění neuložil (starší uzávěrka nebo krok neproběhl).
     *
     * @return array<int,float>|null
     */
    private function storedItemCosts(int $periodId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT JSON_EXTRACT(payload, '$.prepaid_expense_accrual.item_costs') FROM accounting_closing_steps
              WHERE period_id = ? AND step_key = 'deferrals'"
        );
        $stmt->execute([$periodId]);
        $json = $stmt->fetchColumn();
        $decoded = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($decoded)) {
            return null;
        }
        $out = [];
        foreach ($decoded as $itemId => $cost) {
            $out[(int) $itemId] = round((float) $cost, 2);
        }
        return $out;
    }

    private function deferredOnDocument(int $supplierId, int $id): bool
    {
        [$sql, $params] = $this->deferrals->deferredOnDocumentFilter($supplierId, 'purchase_invoice', (string) $supplierId, (string) $id);
        $stmt = $this->db->pdo()->prepare('SELECT ' . $sql);
        $stmt->execute($params);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Položky agendy k dokladu, které podle {@see AccrualAgendaGuard::managedKeys()} doklad
     * spravují (koncept ne): podle řádku faktury, u ostatní položky celý doklad.
     *
     * `touched_*`: k řádku (dokladu) existuje položka agendy v jakémkoli stavu. Kdy řádek
     * spravovala, a tedy co z něj uzávěrka vyřadila, z dnešního stavu poznat nejde.
     *
     * @return array{line: array<int,array<string,mixed>>, document: array<string,mixed>|null, touched_lines: array<int,true>, touched_document: bool}
     */
    private function agendaItems(int $supplierId, string $sourceType, int $sourceId): array
    {
        $keys = (new AccrualAgendaGuard($this->db))->managedKeys($supplierId);
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, item_no, title, source_item_id FROM accrual_items
              WHERE supplier_id = ? AND managed_by = 'agenda' AND source_type = ? AND source_id = ? ORDER BY id"
        );
        $stmt->execute([$supplierId, $sourceType, $sourceId]);
        $out = ['line' => [], 'document' => null, 'touched_lines' => [], 'touched_document' => false];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if ($r['source_item_id'] !== null) {
                $out['touched_lines'][(int) $r['source_item_id']] = true;
            } else {
                $out['touched_document'] = true;
            }
            $key = $sourceType . ':' . $sourceId . ($r['source_item_id'] !== null ? ':' . (int) $r['source_item_id'] : '');
            if (!isset($keys[$key])) {
                continue;
            }
            $item = [
                'item_no'  => (string) $r['item_no'],
                'title'    => (string) $r['title'],
                'schedule' => array_map(static fn (array $s): array => [
                    'date'   => (string) $s['due_on'],
                    'amount' => (float) $s['amount_planned'],
                    'state'  => (self::AGENDA_KINDS[(string) $s['kind']] ?? '')
                        . (self::AGENDA_STATUSES[(string) $s['status']] ?? (string) $s['status'])
                        . ($s['journal_entry_id'] !== null && in_array($s['status'], ['posted', 'linked'], true) ? ' ' . $s['entry_document_no'] : ''),
                ], array_values(array_filter(
                    $this->agenda->schedule($supplierId, (int) $r['id']),
                    static fn (array $s): bool => $s['status'] !== 'cancelled',
                ))),
            ];
            if ($r['source_item_id'] !== null) {
                $out['line'][(int) $r['source_item_id']] = $item;
            } else {
                $out['document'] = $item;
            }
        }
        return $out;
    }

    private function str(mixed $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, ',', ' ') . ' Kč';
    }

    private static function date(string $date): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
        return $d === false ? $date : $d->format('d.m.Y');
    }
}
