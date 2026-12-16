<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

use MyInvoice\Repository\Payroll\PayrollPeopleRepository;
use MyInvoice\Service\Payroll\People\PayrollPersonDataGapCatalog;

/**
 * Kam ve frontendu se nález měsíčního hlášení opravuje.
 *
 * Jediné místo, které skládá cestu z druhu nápravy ({@see JmhzBlockerCatalog})
 * a dotčeného záznamu. Používá ho zmrazení podání (odpověď 409 nese u každého
 * nálezu odkaz na opravu) i kontrola před mzdovým během, aby účetní vedly
 * stejné odkazy ze všech míst.
 */
final class JmhzBlockerRemediationPath
{
    /** Strop řádků v odpovědi; zbytek by jen prodloužil odpověď, hláška ho shrne. */
    public const MAX_BLOCKERS = 500;

    /** Kódy identifikátorů ČSSZ, které vedou na kartu pracovního vztahu. */
    private const IDENTITY_CODES = [
        'jmhz_identity_missing',
        'jmhz_identity_oic_missing',
        'jmhz_identity_id_ppv_missing',
        'jmhz_identity_incomplete',
        'jmhz_identity_unresolved',
    ];

    /** Kódy nerozhodnuté žádosti o roční zúčtování (10319). */
    private const ANNUAL_REQUEST_CODES = [
        'jmhz_annual_request_source_missing',
        'jmhz_annual_request_status_unresolved',
    ];

    /**
     * Nálezy s jmény a odkazy pro odpověď serveru.
     *
     * @param list<JmhzScenario1Blocker> $blockers
     * @return list<array<string,mixed>>
     */
    public static function payload(
        array $blockers,
        ?PayrollPeopleRepository $people,
        int $supplierId,
        ?string $periodStart = null,
    ): array {
        $blockers = array_slice($blockers, 0, self::MAX_BLOCKERS);
        $ids = ['employment' => [], 'person' => [], 'office' => []];
        foreach ($blockers as $blocker) {
            $type = self::labelType($blocker->entityType);
            if ($blocker->entityId !== null && isset($ids[$type])) {
                $ids[$type][] = $blocker->entityId;
            }
        }
        $labels = $people === null ? ['employment' => [], 'person' => [], 'office' => []] : [
            'employment' => $people->employmentLabels($supplierId, $ids['employment']),
            'person' => $people->personLabels($supplierId, $ids['person']),
            'office' => $people->officeLabels($supplierId, $ids['office']),
        ];

        $signaturePeople = [];
        foreach ($blockers as $blocker) {
            if (self::isMissingDeclarationSignature($blocker) && $blocker->entityId !== null) {
                $signaturePeople[$blocker->entityId] = true;
            }
        }
        $bulkPath = count($signaturePeople) > 1 ? self::declarationSignatureBulkPath($periodStart) : null;

        $rows = [];
        foreach ($blockers as $blocker) {
            $type = self::labelType($blocker->entityType);
            $row = $blocker->toArray();
            $label = $blocker->entityId === null ? null : ($labels[$type][$blocker->entityId] ?? null);
            if (self::isMissingDeclarationSignature($blocker)) {
                if ($label !== null) {
                    $row['reason'] = sprintf('U zaměstnance %s chybí datum podpisu prohlášení poplatníka. Od ledna 2027 je v hlášení povinné.', $label);
                }
                if ($bulkPath !== null) {
                    $row['bulk_remediation_path'] = $bulkPath;
                }
            }
            $rows[] = $row + [
                'label' => $label,
                'remediation_path' => self::forBlocker($blocker, $periodStart),
                // Kde se po opravě údaje otevírá oprava schváleného běhu.
                'revision_path' => $row['needs_revision'] ? self::revisionPath($periodStart) : null,
            ];
        }

        return $rows;
    }

    public static function declarationSignatureBulkPath(?string $periodStart): string
    {
        $query = ['bulk' => PayrollPersonDataGapCatalog::TAX_DECLARATION_SIGNED_ON];
        if ($periodStart !== null) {
            $query['period'] = substr($periodStart, 0, 7);
        }

        return '/payroll/people?' . http_build_query($query);
    }

    private static function isMissingDeclarationSignature(JmhzScenario1Blocker $blocker): bool
    {
        return $blocker->code === 'jmhz_2027_source_missing'
            && $blocker->attributeIds === ['10575']
            && $blocker->message === null;
    }

    /**
     * Mzdové běhy vykazovaného měsíce: tam se u schváleného běhu vyžádá
     * a otevře oprava, kterou nález čtený ze schváleného běhu potřebuje.
     *
     * @param ?string $periodStart první den vykazovaného měsíce (`YYYY-MM-DD`)
     */
    public static function revisionPath(?string $periodStart): string
    {
        return self::resolve('', 'runs', null, '', null, $periodStart) ?? '/payroll/runs';
    }

    /** @param ?string $periodStart první den vykazovaného měsíce (`YYYY-MM-DD`) */
    public static function forBlocker(JmhzScenario1Blocker $blocker, ?string $periodStart = null): ?string
    {
        $remediation = JmhzBlockerCatalog::remediationFor($blocker->code, $blocker->entityType, $blocker->attributeIds);

        return self::resolve(
            $blocker->code,
            $remediation['kind'],
            $remediation['field'],
            $blocker->entityType,
            $blocker->entityId,
            $periodStart,
        );
    }

    /**
     * Odkaz kontroly před během. Identita, složky a chybějící průměr mají
     * vlastní cestu (průměr vede na hromadný výpočet za čtvrtletí období),
     * ostatní kódy jdou přes katalogový druh nápravy stejně jako u zmrazení
     * hlášení. `null` = katalog místo opravy nezná (zopakovat, zpracovat ručně).
     */
    public static function forReadinessCode(
        string $code,
        ?int $entityId = null,
        ?string $periodStart = null,
        string $entityType = '',
    ): ?string {
        if ($code === 'jmhz_average_hourly_earning_missing') {
            $query = ['tab' => 'averages'];
            if ($periodStart !== null && preg_match('/^(\d{4})-(\d{2})-/', $periodStart, $m) === 1) {
                $query['year'] = (int) $m[1];
                $query['quarter'] = intdiv((int) $m[2] - 1, 3) + 1;
            }
            if ($entityId !== null) {
                $query['employment'] = $entityId;
            }

            return '/payroll/absences?' . http_build_query($query);
        }
        if (in_array($code, self::IDENTITY_CODES, true)) {
            return self::identityPath($code, $entityId === null ? [] : ['employment' => $entityId]);
        }
        if (in_array($code, [
            'component_jmhz_mapping_missing',
            'component_jmhz_manual_review',
            'component_jmhz_treatment_invalid',
            'component_jmhz_bonus_regularity_unverified',
        ], true)) {
            return self::componentPath($code, $entityId);
        }
        $remediation = JmhzBlockerCatalog::remediation($code, $entityType);

        return self::resolve(
            $code,
            $remediation['kind'],
            $remediation['field'],
            $entityType,
            $entityId,
            $periodStart,
        );
    }

    private static function resolve(
        string $code,
        string $kind,
        ?string $field,
        string $entityType,
        ?int $entityId,
        ?string $periodStart = null,
    ): ?string {
        // Docházka, nepřítomnosti, průměry i běhy se otevírají na zpracovávaný
        // měsíc; bez období by stránka skočila na dnešní a nález tam nebyl.
        $period = $periodStart !== null && preg_match('/^(\d{4})-(\d{2})(?:-\d{2})?$/D', $periodStart, $m) === 1
            ? ['year' => (int) $m[1], 'month' => (int) $m[2], 'key' => $m[1] . '-' . $m[2]]
            : null;
        $periodQuery = $period === null ? [] : ['period' => $period['key']];
        $quarterQuery = $period === null ? [] : [
            'year' => $period['year'],
            'quarter' => intdiv($period['month'] - 1, 3) + 1,
        ];
        $employmentId = $entityType === 'employment' ? $entityId : null;
        $personId = in_array($entityType, ['person', 'employee'], true) ? $entityId : null;
        $scope = $employmentId !== null
            ? ['employment' => $employmentId]
            : ($personId !== null ? ['person' => $personId] : []);

        if (in_array($code, self::IDENTITY_CODES, true) || $kind === 'employment_identity') {
            return self::identityPath($code, $scope);
        }
        $people = static fn (array $query): string => '/payroll/people?' . http_build_query($query);
        $personOnly = $personId !== null ? ['person' => $personId] : null;

        return match ($kind) {
            'employment_terms', 'workplace' => $scope === [] ? '/payroll/people'
                : $people($scope + ['panel' => 'employment_terms'] + ($field === null ? [] : ['field' => $field])),
            'employment_profile' => $scope === [] ? '/payroll/people' : $people($scope + ['panel' => 'jmhz_profile']),
            'registration' => $employmentId === null ? '/payroll/people' : $people($scope + ['panel' => 'registration']),
            'employee_identity' => $personOnly === null ? '/payroll/people' : $people($personOnly + ['panel' => 'registration_identity']),
            'statutory_evidence' => $personOnly === null ? '/payroll/people' :
                $people($personOnly + ['panel' => 'statutory_evidence'] + ($field === null ? [] : ['field' => $field])),
            'opening_balances' => $personOnly === null ? '/payroll/people' : $people($personOnly + ['panel' => 'opening_balances']),
            'dependants' => $personOnly === null ? '/payroll/people' : $people($personOnly + ['panel' => 'dependants']),
            'deferred_income' => $scope === [] ? '/payroll/people' : $people($scope + ['panel' => 'deferred_income']),
            'absences' => '/payroll/absences?' . http_build_query(
                ($employmentId === null ? [] : ['employment' => $employmentId]) + ['tab' => 'absences'] + $periodQuery,
            ),
            'averages' => '/payroll/absences?' . http_build_query(
                ($employmentId === null ? [] : ['employment' => $employmentId]) + ['tab' => 'averages'] + $quarterQuery,
            ),
            'time' => self::withQuery(
                '/payroll/time',
                ($employmentId === null ? [] : ['employment' => $employmentId]) + $periodQuery,
            ),
            'runs' => self::withQuery('/payroll/runs', $periodQuery),
            'components' => self::componentPath($code, $entityType === 'component' ? $entityId : null),
            'ordinary_evidence' => self::withQuery('/payroll/submissions/jmhz', $periodQuery) . '#jmhz-ordinary-evidence',
            // Roční údaje zaměstnavatele se vedou po letech: odkaz nese rok
            // HLÁŠENÉHO období, jinak formulář otevřel výchozí (už vyplněný) rok.
            'employer_annual' => self::withQuery(
                '/payroll/settings',
                ['tab' => 'submissions'] + ($period === null ? [] : ['year' => $period['year']]),
            ) . '#jmhz-employer-annual-evidence',
            'office' => '/payroll/settings?tab=employer#payroll-employer-offices',
            // Hlášení vykazuje roční zúčtování za předchozí zdaňovací období
            // (JmhzAnnualEvidenceService: rok hlášení - 1); bez roku by stránka
            // otevřela loňský rok podle dnešního data, ne podle hlášení.
            // Nerozhodnutá žádost (10319) otevře seznam zúžený na nerozhodnuté;
            // bez filtru účetní hledala dotčené osoby mezi všemi lidmi roku.
            'annual_settlement' => self::withQuery(
                '/payroll/annual-settlement',
                ($period === null ? [] : ['year' => $period['year'] - 1])
                    + (in_array($code, self::ANNUAL_REQUEST_CODES, true) ? ['state' => 'request_undecided'] : [])
                    + ($personId === null ? [] : ['person' => $personId]),
            ),
            'takeover' => '/payroll/imports?tab=reconciliation',
            'correction', 'submission' => '/payroll/submissions/transport',
            // Nález, který účetní sama neopraví (poškozený podklad, chyba
            // sestavení): stránka podpory, stejně jako odkaz v aplikaci
            // (`jmhzBlockerRemediation.ts`). Dřív server u těchhle nálezů
            // nevracel nic a hláška končila bez jakékoli cesty dál.
            'support' => '/admin/support',
            default => null,
        };
    }

    /** @param array<string,int> $scope employment nebo person */
    private static function identityPath(string $code, array $scope): string
    {
        $query = $scope;
        $query['panel'] = 'jmhz_identity';
        $query['field'] = $code === 'jmhz_identity_id_ppv_missing'
            ? 'jmhz.employment_external_identifier'
            : 'jmhz.person_external_identifier';

        return '/payroll/people?' . http_build_query($query);
    }

    /**
     * Odkaz, který vede ROVNOU na opravu.
     *
     * Jednotlivá složka vede na svoje zařazení (`component` + `panel=jmhz`),
     * souhrnný nález na číselník vyfiltrovaný na složky s tímtéž problémem,
     * odkud se dají zařadit hromadně.
     */
    private static function componentPath(string $code, ?int $componentId): string
    {
        $query = ['tab' => 'catalog'];
        if ($componentId !== null) {
            $query['component'] = $componentId;
            $query['panel'] = 'jmhz';
        } elseif ($code !== 'component_jmhz_bonus_regularity_unverified') {
            // Neověřené zařazení odměny je zařazení, ne chybějící stav — filtr
            // stavů ho nemá, souhrnný nález proto vede na celý číselník.
            $query['jmhz'] = match ($code) {
                'component_jmhz_manual_review' => 'manual_review',
                'component_jmhz_treatment_invalid' => 'invalid',
                default => 'missing',
            };
        }

        return '/payroll/components?' . http_build_query($query);
    }

    /** @param array<string,int|string> $query */
    private static function withQuery(string $path, array $query): string
    {
        return $query === [] ? $path : $path . '?' . http_build_query($query);
    }

    private static function labelType(string $entityType): string
    {
        return $entityType === 'employee' ? 'person' : $entityType;
    }
}
