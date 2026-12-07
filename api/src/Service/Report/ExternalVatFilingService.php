<?php

declare(strict_types=1);

namespace MyInvoice\Service\Report;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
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
 * Záměrně se NESPOUŠTÍ zúčtování DPH (343 → 343.900), které podání z MyÚčta zakládá:
 * MyÚčto nezná podanou daň, jen to, že podání proběhlo, a předchozí program mohl zúčtování
 * zaúčtovat sám (převzatý deník). Zúčtování jde spustit ručně z přehledu zúčtování DPH.
 * Dodatečné přiznání k takovému období MyÚčto nesestaví, chybí původní XML.
 */
final class ExternalVatFilingService
{
    public const SOURCE = 'external';
    public const FORMS = ['dphdp3', 'dphkh1', 'dphshv'];
    public const MAX_PERIODS = 48;
    private const REFERENCE_PREFIX = 'Podáno mimo MyÚčto';
    private const REFERENCE_MAX = 100;

    public function __construct(
        private readonly Connection $db,
        private readonly TaxSubmissionRepository $submissions,
        private readonly AccountingSupplierSettingsRepository $settings,
        private readonly ActivityLogger $activity,
    ) {}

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
     * @return array{
     *     created: list<array{id:int, form_code:string, period_year:int, period_month:?int, period_quarter:?int, submitted_at:string}>,
     *     skipped: list<array{form_code:string, period_year:int, period_month:?int, period_quarter:?int, reason:string}>,
     *     locked_until: ?string
     * }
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
                    $id = $this->submissions->archive(
                        $supplierId, $form, $p['year'], $p['month'], $p['quarter'], '',
                        ['source' => self::SOURCE, 'period_from' => $p['from'], 'period_to' => $p['to'], 'note' => $note,
                         'filed_on_known' => $filedOn !== null],
                        'skipped', [], $userId,
                    );
                    $this->submissions->markSubmitted($id, $supplierId, $submittedAt, $reference, $userId);
                    $created[] = ['id' => $id] + $key + ['submitted_at' => $submittedAt];
                    $date = TaxSubmissionArchiver::lockDateFor($form, $p['year'], $p['month'], $p['quarter'], 'skipped', true, $today);
                    if ($date !== null && ($lockDate === null || $date > $lockDate)) {
                        $lockDate = $date;
                    }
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

        return ['created' => $created, 'skipped' => $skipped, 'locked_until' => $this->settings->getLockedUntil($supplierId)];
    }

    /** Zákonný termín podání za období (25. den následujícího měsíce, § 101 ZDPH), nejpozději dnešek. */
    private static function deadline(string $periodEnd, string $today): string
    {
        $next = (new \DateTimeImmutable($periodEnd))->modify('+1 day');
        $deadline = CzechWorkingDays::deadline((int) $next->format('Y'), (int) $next->format('n'));
        return min($deadline, $today);
    }
}
