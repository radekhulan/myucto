<?php

declare(strict_types=1);

namespace MyInvoice\Service\Report;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Accounting\Vat\VatClearingAssessment;
use MyInvoice\Service\Accounting\Vat\VatClearingService;
use MyInvoice\Service\ActivityLogger;

/**
 * Přiznání k DPH, kontrolní a souhrnná hlášení podaná mimo MyÚčto (předchozí program,
 * přímo portál EPO). Zapisují se stejně jako podání převzatá z Money S3
 * ({@see \MyInvoice\Service\Migration\MoneyS3\VatFilingsTakeover}): záznam podání bez XML
 * se stavem `submitted`, `summary_json.source = external` a poznámkou v odkazu podání.
 *
 * Takové období je pro MyÚčto podané se vším, co k tomu patří:
 *  - kontrola DPPO/DPFO „DPH přiznání za rok podána" ho počítá,
 *  - {@see \MyInvoice\Service\Vat\FiledVatPeriodLookup} ho hlídá jako podané (oprava jde jen
 *    opravným nebo dodatečným tvrzením),
 *  - u přiznání a kontrolního hlášení se posune zámek účtování na konec období stejně jako
 *    při podání z MyÚčta ({@see TaxSubmissionArchiver::lockDateFor()}), protože odevzdaná
 *    data se změnou dokladu měnit nesmí.
 *
 * Zúčtování DPH (343 → 343.900) se NESPOUŠTÍ automaticky jako u podání z MyÚčta: předchozí
 * program mohl DPH vyrovnat sám (převzatý deník) a druhé vyrovnání by daň zdvojilo. Náhled
 * ({@see preview()}) posoudí každé období ({@see VatClearingAssessment}) a uživatel vybere,
 * která vyrovnat. Server výběr v transakci posoudí znovu, zaúčtuje jen `post`/`recompute`
 * a jen s právem účtovat, a to PŘED posunem zámku (vše, nebo nic). Změněný náhled
 * ({@see VatClearingPreviewChanged}) zápis odmítne. Částka zúčtování je obrat deníku za
 * období, ne částka z EPO.
 *
 * Částka daně z EPO (nepovinná) se uloží do `summary_json.declared_tax`. Slouží k porovnání
 * s daní podle MyÚčta a jako částka k úhradě v platebních údajích podání bez XML
 * ({@see \MyInvoice\Service\Tax\VatPaymentInstruction}), aby šla platba DPH spárovat.
 * Dodatečné přiznání k takovému období MyÚčto nesestaví, chybí původní XML.
 */
final class ExternalVatFilingService
{
    public const SOURCE = 'external';
    public const FORMS = ['dphdp3', 'dphkh1', 'dphshv'];
    public const MAX_PERIODS = 48;
    private const REFERENCE_PREFIX = 'Podáno mimo MyÚčto';
    private const REFERENCE_MAX = 100;
    /** Rozdíl mezi daní z EPO a daní podle MyÚčta, nad který se ukáže upozornění (Kč). */
    public const DECLARED_TOLERANCE = 1.00;
    private const DECLARED_MAX = 999_999_999_999.99;

    public function __construct(
        private readonly Connection $db,
        private readonly TaxSubmissionRepository $submissions,
        private readonly AccountingSupplierSettingsRepository $settings,
        private readonly ActivityLogger $activity,
        private readonly VatClearingAssessment $assessment,
    ) {}

    /**
     * Náhled vyrovnání DPH po obdobích rozsahu. Posuzují se jen přiznání k DPH; období
     * neskončené se vynechá, už podané se ukáže bez možnosti výběru (zápis ho přeskočí).
     *
     * @param list<string> $forms
     * @return array{periods: list<array<string,mixed>>, preview_hash: string}
     */
    public function preview(int $supplierId, array $forms, string $periodicity, string $from, string $to, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $periods = self::periods($periodicity, $from, $to);
        if (!in_array('dphdp3', $forms, true)) {
            return ['periods' => [], 'preview_hash' => VatClearingAssessment::hash([])];
        }
        $filed = $this->db->pdo()->prepare(
            "SELECT 1 FROM tax_submissions WHERE supplier_id = ? AND form_code = 'dphdp3' AND period_year = ?
               AND period_month <=> ? AND period_quarter <=> ? AND status IN ('submitted', 'accepted') LIMIT 1"
        );
        $out = [];
        $selectable = [];
        foreach ($periods as $p) {
            if ($p['to'] >= $today) {
                continue;
            }
            $filed->execute([$supplierId, $p['year'], $p['month'], $p['quarter']]);
            $alreadyFiled = $filed->fetchColumn() !== false;
            $a = $this->assessment->assess($supplierId, $p['year'], $p['month'] ?? $p['quarter'] * 3, $periodicity, true, true);
            if (!$alreadyFiled) {
                $selectable[] = $a;
            }
            $out[] = $a + ['already_filed' => $alreadyFiled, 'preselected' => !$alreadyFiled && self::preselect($a)];
        }
        return ['periods' => $out, 'preview_hash' => VatClearingAssessment::hash($selectable)];
    }

    /**
     * Předvybrané je jen `post`/`recompute`. Období s převzatým deníkem bez nalezeného
     * vyrovnání zůstává nezaškrtnuté: zdroj mohl DPH vyrovnat jinak, než to umí náhled
     * poznat. Vybrat ho jde vědomě.
     *
     * @param array<string,mixed> $a
     */
    public static function preselect(array $a): bool
    {
        return in_array($a['recommendation'], VatClearingAssessment::POSTABLE, true) && !$a['taken_over'];
    }

    /**
     * Rozsah měsíců `from`..`to` (YYYY-MM) rozepíše na měsíce, nebo na čtvrtletí, která
     * rozsah zasahuje. Vrací seznam období s prvním a posledním dnem.
     *
     * @return list<array{year:int, month:?int, quarter:?int, from:string, to:string}>
     */
    public static function periods(string $periodicity, string $from, string $to): array
    {
        if (!in_array($periodicity, ['monthly', 'quarterly'], true)) {
            throw new \InvalidArgumentException('Periodicita musí být měsíční nebo čtvrtletní.');
        }
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $from) !== 1 || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $to) !== 1 || $from > $to) {
            throw new \InvalidArgumentException('Rozsah období zadejte jako měsíce RRRR-MM od–do.');
        }
        $out = [];
        $cursor = new \DateTimeImmutable($from . '-01');
        $end = new \DateTimeImmutable($to . '-01');
        if ($periodicity === 'quarterly') {
            $cursor = $cursor->setDate((int) $cursor->format('Y'), intdiv((int) $cursor->format('n') - 1, 3) * 3 + 1, 1);
        }
        while ($cursor <= $end) {
            $year = (int) $cursor->format('Y');
            $month = (int) $cursor->format('n');
            $last = $cursor->modify($periodicity === 'monthly' ? 'last day of this month' : '+2 months')->modify('last day of this month');
            $out[] = [
                'year' => $year,
                'month' => $periodicity === 'monthly' ? $month : null,
                'quarter' => $periodicity === 'quarterly' ? intdiv($month - 1, 3) + 1 : null,
                'from' => $cursor->format('Y-m-d'),
                'to' => $last->format('Y-m-d'),
            ];
            if (count($out) > self::MAX_PERIODS) {
                throw new \InvalidArgumentException('Najednou lze zapsat nejvýše ' . self::MAX_PERIODS . ' období.');
            }
            $cursor = $last->modify('+1 day');
        }
        return $out;
    }

    /**
     * @param list<string> $forms
     * @param array{ip?:?string, user_agent?:?string} $meta
     * @param array{clearing?:array<string,bool>, declared?:array<string,float|int|string|null>, preview_hash?:?string, can_post?:bool} $options
     *        `clearing` klíč období ({@see VatClearingAssessment::periodKey()}) => vyrovnat,
     *        `declared` klíč období => daň z EPO (+ vlastní daň, − nadměrný odpočet),
     *        `preview_hash` otisk náhledu (povinný s výběrem vyrovnání), `can_post` právo účtovat
     * @return array{
     *     created: list<array{id:int, form_code:string, period_year:int, period_month:?int, period_quarter:?int, submitted_at:string}>,
     *     skipped: list<array{form_code:string, period_year:int, period_month:?int, period_quarter:?int, reason:string}>,
     *     locked_until: ?string,
     *     clearing: list<array<string,mixed>>,
     *     declared: list<array{period_key:string, declared_tax:float, tax_due:?float, difference:?float, warning:bool}>
     * }
     *
     * @throws VatClearingPreviewChanged náhled vyrovnání se od zobrazeného změnil
     */
    public function record(
        int $supplierId,
        array $forms,
        string $periodicity,
        string $from,
        string $to,
        ?string $filedOn,
        string $note,
        ?int $userId,
        array $meta = [],
        ?string $today = null,
        array $options = [],
    ): array {
        $forms = array_values(array_unique($forms));
        if ($forms === [] || array_diff($forms, self::FORMS) !== []) {
            throw new \InvalidArgumentException('Vyberte výkazy: přiznání k DPH, kontrolní hlášení nebo souhrnné hlášení.');
        }
        $note = trim($note);
        if (mb_strlen($note) < 3 || mb_strlen($note) > 500) {
            throw new \InvalidArgumentException('Poznámka (kde a kdy se podávalo) musí mít 3 až 500 znaků.');
        }
        $today ??= date('Y-m-d');
        $periods = self::periods($periodicity, $from, $to);
        if ($filedOn !== null) {
            if ($filedOn > $today) {
                throw new \InvalidArgumentException('Datum podání nemůže být v budoucnosti.');
            }
            $lastEnd = max(array_column(array_filter($periods, static fn (array $p): bool => $p['to'] < $today), 'to') ?: ['']);
            if ($lastEnd !== '' && $filedOn <= $lastEnd) {
                throw new \InvalidArgumentException('Datum podání musí být po konci posledního období v rozsahu, jinak ho vynechte a uloží se zákonné termíny.');
            }
        }
        $reference = mb_substr(self::REFERENCE_PREFIX . ': ' . $note, 0, self::REFERENCE_MAX);
        $keys = [];
        foreach ($periods as $p) {
            $keys[self::periodKeyOf($periodicity, $p)] = true;
        }
        $returns = in_array('dphdp3', $forms, true);
        $clearing = self::clearingSelection($options['clearing'] ?? [], $keys);
        $declared = self::declaredAmounts($options['declared'] ?? [], $keys);
        $previewHash = isset($options['preview_hash']) && is_string($options['preview_hash']) && $options['preview_hash'] !== ''
            ? $options['preview_hash'] : null;
        $wantsClearing = $returns && in_array(true, $clearing, true);
        if ($wantsClearing && $previewHash === null) {
            throw new \InvalidArgumentException('Vyrovnání DPH lze zaúčtovat jen podle náhledu, načtěte ho znovu.');
        }
        $paymentRef = $returns && $declared !== [] ? $this->paymentReference($supplierId) : [];

        $pdo = $this->db->pdo();
        $owns = !$pdo->inTransaction();
        if ($owns) {
            $pdo->beginTransaction();
        }
        try {
            $filed = $pdo->prepare(
                "SELECT 1 FROM tax_submissions WHERE supplier_id = ? AND form_code = ? AND period_year = ?
                   AND period_month <=> ? AND period_quarter <=> ? AND status IN ('submitted', 'accepted') LIMIT 1 FOR UPDATE"
            );
            $created = [];
            $skipped = [];
            $lockDate = null;
            $returnRows = [];
            $returnPeriods = [];
            foreach ($forms as $form) {
                foreach ($periods as $p) {
                    $key = ['form_code' => $form, 'period_year' => $p['year'], 'period_month' => $p['month'], 'period_quarter' => $p['quarter']];
                    if ($p['to'] >= $today) {
                        $skipped[] = $key + ['reason' => 'not_finished'];
                        continue;
                    }
                    $filed->execute([$supplierId, $form, $p['year'], $p['month'], $p['quarter']]);
                    if ($filed->fetchColumn() !== false) {
                        $skipped[] = $key + ['reason' => 'already_filed'];
                        continue;
                    }
                    $submittedAt = ($filedOn ?? self::deadline($p['to'], $today)) . ' 00:00:00';
                    $periodKey = self::periodKeyOf($periodicity, $p);
                    $summary = ['source' => self::SOURCE, 'period_from' => $p['from'], 'period_to' => $p['to'], 'note' => $note,
                                'filed_on_known' => $filedOn !== null];
                    if ($form === 'dphdp3' && isset($declared[$periodKey])) {
                        $summary += ['declared_tax' => $declared[$periodKey]] + $paymentRef;
                    }
                    $id = $this->submissions->archive(
                        $supplierId, $form, $p['year'], $p['month'], $p['quarter'], '',
                        $summary,
                        'skipped', [], $userId,
                    );
                    $row = $this->submissions->markSubmitted($id, $supplierId, $submittedAt, $reference, $userId);
                    if ($form === 'dphdp3' && $row !== null) {
                        $returnRows[$periodKey] = $row;
                        $returnPeriods[] = $p;
                    }
                    $created[] = ['id' => $id] + $key + ['submitted_at' => $submittedAt];
                    $date = TaxSubmissionArchiver::lockDateFor($form, $p['year'], $p['month'], $p['quarter'], 'skipped', true, $today);
                    if ($date !== null && ($lockDate === null || $date > $lockDate)) {
                        $lockDate = $date;
                    }
                }
            }
            // Vyrovnání DPH PŘED posunem zámku: zúčtovací doklad má datum konce období,
            // které zámek právě zamyká. Výjimka ze zámku platí jen pro podané období
            // (FiledVatClearingLock), takže teprve po označení podání výše.
            $clearingResult = [];
            $declaredResult = [];
            if ($returnRows !== []) {
                $withDeclared = array_values(array_filter($returnPeriods,
                    static fn (array $p): bool => isset($declared[self::periodKeyOf($periodicity, $p)])));
                $assessments = $previewHash !== null || $withDeclared !== []
                    ? $this->assessment->assessPeriods($supplierId, $periodicity, $returnPeriods, true)
                    : [];
                if ($previewHash !== null && !hash_equals(VatClearingAssessment::hash($assessments), $previewHash)) {
                    throw new VatClearingPreviewChanged();
                }
                if ($wantsClearing) {
                    $clearingResult = ($options['can_post'] ?? false) === true
                        ? $this->assessment->apply($supplierId, $assessments, $clearing, VatClearingService::TRIGGER_EXTERNAL_FILED, [
                            'user_id' => $userId, 'ip' => $meta['ip'] ?? null, 'user_agent' => $meta['user_agent'] ?? null,
                        ], $returnRows)
                        : self::forbiddenClearing($assessments, $clearing);
                }
                foreach ($this->assessment->assessPeriods($supplierId, $periodicity, $withDeclared, true, true) as $a) {
                    $amount = $declared[$a['period_key']];
                    $difference = $a['tax_due'] !== null ? round($amount - (float) $a['tax_due'], 2) : null;
                    $declaredResult[] = [
                        'period_key' => $a['period_key'], 'declared_tax' => $amount, 'tax_due' => $a['tax_due'],
                        'difference' => $difference,
                        'warning' => $difference !== null && abs($difference) > self::DECLARED_TOLERANCE,
                        'submission_id' => (int) $returnRows[$a['period_key']]['id'],
                    ];
                }
            }
            if ($lockDate !== null) {
                $this->settings->advanceLockedUntil($supplierId, $lockDate);
            }
            if ($created !== []) {
                $this->activity->log('report.submissions_recorded_outside', $userId, 'supplier', $supplierId, [
                    'forms' => $forms, 'periodicity' => $periodicity, 'from' => $from, 'to' => $to,
                    'filed_on' => $filedOn, 'note' => $note,
                    'submission_ids' => array_column($created, 'id'), 'skipped' => $skipped, 'locked_until' => $lockDate,
                    'clearing' => $clearingResult, 'declared' => $declaredResult,
                ], $meta['ip'] ?? null, $meta['user_agent'] ?? null, $supplierId);
            }
            if ($owns) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($owns && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'created' => $created, 'skipped' => $skipped, 'locked_until' => $this->settings->getLockedUntil($supplierId),
            'clearing' => $clearingResult, 'declared' => $declaredResult,
        ];
    }

    /** @param array{year:int, month:?int, quarter:?int} $p */
    private static function periodKeyOf(string $periodicity, array $p): string
    {
        return VatClearingAssessment::periodKey($p['year'], $p['month'] ?? (int) $p['quarter'] * 3, $periodicity);
    }

    /**
     * @param array<string,true> $keys
     * @return array<string,bool>
     */
    private static function clearingSelection(mixed $input, array $keys): array
    {
        if (!is_array($input)) {
            throw new \InvalidArgumentException('clearing musí být mapa období na true/false.');
        }
        $out = [];
        foreach ($input as $key => $value) {
            if (!is_string($key) || !isset($keys[$key]) || !is_bool($value)) {
                throw new \InvalidArgumentException('clearing musí být mapa období z rozsahu na true/false.');
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /**
     * @param array<string,true> $keys
     * @return array<string,float>
     */
    private static function declaredAmounts(mixed $input, array $keys): array
    {
        if (!is_array($input)) {
            throw new \InvalidArgumentException('declared musí být mapa období na částku.');
        }
        $out = [];
        foreach ($input as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (!is_string($key) || !isset($keys[$key]) || !is_numeric($value) || abs((float) $value) > self::DECLARED_MAX) {
                throw new \InvalidArgumentException('Částku daně z EPO zadejte jako číslo u období z rozsahu.');
            }
            $out[$key] = round((float) $value, 2);
        }
        return $out;
    }

    /**
     * Variabilní symbol (DIČ) a finanční úřad pro platební údaje podání bez XML.
     *
     * @return array{variable_symbol?:string, office_code?:string}
     */
    private function paymentReference(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT dic, financial_office_code FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $out = [];
        $dic = preg_replace('/\D/', '', (string) ($row['dic'] ?? '')) ?? '';
        if ($dic !== '') {
            $out['variable_symbol'] = $dic;
        }
        if (trim((string) ($row['financial_office_code'] ?? '')) !== '') {
            $out['office_code'] = trim((string) $row['financial_office_code']);
        }
        return $out;
    }

    /**
     * Výběr bez práva účtovat se nezaúčtuje, nález převezme kontrola uzávěrky.
     *
     * @param list<array<string,mixed>> $assessments
     * @param array<string,bool> $selected
     * @return list<array<string,mixed>>
     */
    private static function forbiddenClearing(array $assessments, array $selected): array
    {
        $out = [];
        foreach ($assessments as $a) {
            if (($selected[$a['period_key']] ?? false) === true) {
                $out[] = ['period_key' => $a['period_key'], 'recommendation' => $a['recommendation'], 'status' => 'forbidden',
                          'entry_id' => $a['entry_id'], 'settlement' => (float) $a['settlement']];
            }
        }
        return $out;
    }

    /** Zákonný termín podání za období (25. den následujícího měsíce, § 101 ZDPH), nejpozději dnešek. */
    private static function deadline(string $periodEnd, string $today): string
    {
        $next = (new \DateTimeImmutable($periodEnd))->modify('+1 day');
        $deadline = CzechWorkingDays::deadline((int) $next->format('Y'), (int) $next->format('n'));
        return min($deadline, $today);
    }
}
