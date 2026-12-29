<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

use MyInvoice\Repository\Payroll\JmhzPreparationSnapshotRepository;
use MyInvoice\Repository\Payroll\PayrollComponentJmhzMappingRepository;
use MyInvoice\Repository\Payroll\PayrollDependantJmhzIdentityRepository;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Service\Payroll\Security\PayrollSnapshotCompression;
use MyInvoice\Service\Payroll\Submission\CsszEmployerVariableSymbol;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationIdentityService;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationIdentitySnapshotException;

final readonly class JmhzPreparationSnapshotService
{
    private const LEGACY_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v1';
    private const PREVIOUS_V2_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v2';
    private const PREVIOUS_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v3';
    private const PREVIOUS_V4_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v4';
    private const PREVIOUS_V5_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v5';
    private const PREVIOUS_V6_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v6';
    private const PREVIOUS_V7_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v7';
    private const PREVIOUS_V8_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v8';
    private const PREVIOUS_V9_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v9';
    private const PREVIOUS_V10_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v10';
    private const PREVIOUS_V11_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v11';
    private const PREVIOUS_V12_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v12';
    private const PREVIOUS_V13_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v13';
    private const CURRENT_MANIFEST_SCHEMA = 'payroll-jmhz-preparation-source-manifest.v14';
    private const LEGACY_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v1';
    private const PREVIOUS_V2_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v2';
    private const PREVIOUS_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v3';
    private const PREVIOUS_V4_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v4';
    private const PREVIOUS_V5_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v5';
    private const PREVIOUS_V6_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v6';
    private const PREVIOUS_V7_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v7';
    private const PREVIOUS_V8_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v8';
    private const PREVIOUS_V9_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v9';
    private const PREVIOUS_V10_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v10';
    private const PREVIOUS_V11_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v11';
    private const PREVIOUS_V12_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v12';
    private const PREVIOUS_V13_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v13';
    private const CURRENT_REQUEST_SCHEMA = 'payroll-jmhz-preparation-request.v14';

    public function __construct(
        private JmhzPreparationSnapshotRepository $repository,
        private JmhzPreparationSnapshotBuilder $builder,
        private PayrollRegistrationIdentityService $identities,
        private PayrollComponentJmhzMappingRepository $mappings,
        private PayrollSensitiveData $sensitiveData,
        private SecretEncryption $encryption,
        private JmhzEldpEvidenceSnapshotService $eldpEvidence,
        private JmhzOrdinaryEvidenceService $ordinaryEvidence,
        private JmhzAnnualEvidenceService $annualEvidence,
        private JmhzEmployerAnnualEvidenceService $employerAnnualEvidence,
        private PayrollDependantJmhzIdentityRepository $childIdentities,
        private JmhzRunExclusionDeferral $runExclusions,
    ) {}

    public function frozenStudentBirthDates(
        int $supplierId,
        string $environment,
        int $preparationId,
        string $periodStart,
    ): array {
        $stored = $this->repository->find($supplierId, $environment, $preparationId);
        if ($stored === null) {
            return [];
        }
        $snapshot = $this->verifyStored($stored);

        return $snapshot->periodStart === $periodStart ? JmhzControlContext::studentBirthDates($snapshot) : [];
    }

    public function loadVerified(
        int $supplierId,
        string $environment,
        int $preparationId,
    ): JmhzVerifiedPreparationSnapshot {
        if ($supplierId <= 0 || $preparationId <= 0
            || !in_array($environment, ['production', 'test'], true)
        ) {
            throw new JmhzPreparationSnapshotException(
                'jmhz_preparation_not_found',
                'Příprava JMHZ nebyla nalezena.',
            );
        }
        return $this->repository->transaction(function () use (
            $supplierId,
            $environment,
            $preparationId,
        ): JmhzVerifiedPreparationSnapshot {
            $stored = $this->repository->find(
                $supplierId,
                $environment,
                $preparationId,
            );
            if ($stored === null) {
                throw new JmhzPreparationSnapshotException(
                    'jmhz_preparation_not_found',
                    'Příprava JMHZ nebyla nalezena.',
                );
            }
            $verified = $this->verifyStored($stored);
            $source = $this->repository->lockSource(
                $supplierId,
                $verified->sourceRevisionId,
            );
            $revision = is_array($source) ? ($source['revision'] ?? null) : null;
            $sourceRevision = $verified->payload['source_revision'] ?? null;
            if (!is_array($revision) || array_is_list($revision)
                || !is_array($sourceRevision) || array_is_list($sourceRevision)
                || ($revision['run_id'] ?? null) !== $verified->runId
                || ($revision['revision_no'] ?? null) !== $verified->revisionNo
                || ($revision['current_revision_no'] ?? null) !== $verified->revisionNo
                || ($revision['status'] ?? null) !== 'approved'
                || ($revision['input_snapshot_hash'] ?? null)
                    !== ($sourceRevision['input_snapshot_hash'] ?? null)
                || ($revision['result_snapshot_hash'] ?? null)
                    !== ($sourceRevision['result_snapshot_hash'] ?? null)
                || ($revision['ruleset_manifest_hash'] ?? null)
                    !== ($sourceRevision['ruleset_manifest_hash'] ?? null)
            ) {
                throw new JmhzPreparationSnapshotException(
                    'jmhz_preparation_source_not_current',
                    'Příprava JMHZ již neodpovídá aktuální schválené revizi.',
                );
            }
            return $verified;
        });
    }

    /** @return array<string,mixed> */
    public function freeze(
        int $supplierId,
        int $sourceRevisionId,
        string $environment,
        ?string $idempotencyKey,
        ?int $createdBy,
    ): array {
        if ($supplierId <= 0 || $sourceRevisionId <= 0) {
            throw new \InvalidArgumentException('Firma a zdrojova revize musi byt kladna cisla.');
        }
        if (!in_array($environment, ['production', 'test'], true)) {
            throw new JmhzPreparationSnapshotException(
                'jmhz_preparation_environment_invalid',
                'Prostredi pripravy JMHZ neni platne.',
            );
        }
        if ($createdBy !== null && $createdBy <= 0) {
            throw new \InvalidArgumentException('Uzivatel pripravy musi byt kladne cislo.');
        }
        $idempotencyKey = $idempotencyKey === null ? null : trim($idempotencyKey);
        if ($idempotencyKey !== null && ($idempotencyKey === '' || strlen($idempotencyKey) > 190)) {
            throw new \InvalidArgumentException('Idempotency klic musi mit 1 az 190 bajtu.');
        }
        $idempotencyHash = $idempotencyKey === null ? null : hash('sha256', $idempotencyKey, true);

        $result = $this->repository->transaction(function () use (
            $supplierId,
            $sourceRevisionId,
            $environment,
            $idempotencyHash,
            $createdBy,
        ): array {
            $source = $this->repository->lockSource($supplierId, $sourceRevisionId);
            if ($source === null) {
                throw new JmhzPreparationSnapshotException(
                    'jmhz_revision_not_found',
                    'Zdrojova mzdova revize nebyla nalezena.',
                );
            }
            if ($idempotencyHash !== null && !$this->repository->insertIdempotencyClaim(
                $supplierId,
                $environment,
                $idempotencyHash,
                $sourceRevisionId,
                $createdBy,
            )) {
                $claim = $this->repository->findIdempotencyClaimForUpdate(
                    $supplierId,
                    $environment,
                    $idempotencyHash,
                );
                if ($claim === null) {
                    throw new JmhzPreparationSnapshotException(
                        'jmhz_preparation_idempotency_incomplete',
                        'Idempotentni vazbu pripravy JMHZ nelze nacist.',
                    );
                }
                if ($claim['source_revision_id'] !== $sourceRevisionId) {
                    throw new JmhzPreparationSnapshotException(
                        'jmhz_preparation_idempotency_scope_mismatch',
                        'Idempotentni opakovani neodpovida puvodni zdrojove revizi.',
                    );
                }
                $preparationId = $claim['preparation_snapshot_id'] ?? null;
                if (!is_int($preparationId)) {
                    throw new JmhzPreparationSnapshotException(
                        'jmhz_preparation_idempotency_incomplete',
                        'Idempotentni vazba pripravy JMHZ neni dokoncena.',
                    );
                }
                $idempotent = $this->repository->find(
                    $supplierId,
                    $environment,
                    $preparationId,
                );
                if ($idempotent === null) {
                    throw new JmhzPreparationSnapshotException(
                        'jmhz_preparation_idempotency_incomplete',
                        'Idempotentni vazba pripravy JMHZ nema cilovy snapshot.',
                    );
                }
                $this->verifyStored($idempotent);
                return $this->result($idempotent, false);
            }

            JmhzScenarioRequirementSourceCatalog::load();
            JmhzControlSourceCatalog::load();
            (new JmhzSpecPackageCatalog())->load(
                JmhzSpecPackageCatalog::DEFAULT_PACKAGE_KEY,
                JmhzSpecPackageCatalog::DEFAULT_MANIFEST_SHA256,
            );
            $revision = $source['revision'];
            if (!is_array($revision)) {
                throw new \UnexpectedValueException('Zdroj revize neni objekt.');
            }
            $inputJson = $revision['input_snapshot_json'] ?? null;
            if (!is_string($inputJson)) {
                throw new JmhzPreparationSnapshotException('jmhz_snapshot_missing', 'Vstupni snapshot revize chybi.');
            }
            $input = json_decode($inputJson, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($input) || array_is_list($input)) {
                throw new JmhzPreparationSnapshotException('jmhz_snapshot_invalid', 'Vstupni snapshot revize neni objekt.');
            }
            $periodEnd = (new \DateTimeImmutable((string) ($revision['period_start'] ?? '')))
                ->modify('last day of this month')
                ->format('Y-m-d');
            [$identitySources, $mappingSources, $sourceIssues, $eldpSources] = $this->supplements(
                $supplierId,
                $environment,
                $sourceRevisionId,
                $periodEnd,
                $input,
                $createdBy,
            );
            $ordinaryEvidence = $this->ordinaryEvidence->snapshotsForPreparation(
                $supplierId,
                $sourceRevisionId,
                $createdBy,
            );
            $sourceIssues = [
                ...$sourceIssues,
                ...$ordinaryEvidence['issues'],
            ];
            $annualEvidence = $this->annualEvidence->snapshotsForPreparation(
                $supplierId,
                $this->employeeIds($input),
                (int) substr((string) $revision['period_start'], 0, 4),
            );
            $employerAnnualEvidence = $this->employerAnnualEvidence
                ->snapshotForPreparation(
                    $supplierId,
                    (string) $revision['period_start'],
                );
            $snapshot = $this->builder->build(
                $supplierId,
                $environment,
                $source,
                $identitySources,
                $mappingSources,
                $sourceIssues,
                $eldpSources,
                $ordinaryEvidence['sources'],
                $annualEvidence,
                $employerAnnualEvidence,
                $this->childIdentities->identitiesFor(
                    $supplierId,
                    $this->employeeIds($input),
                ),
                $this->childIdentities->caregiverBirthNumbersFor(
                    $supplierId,
                    $this->employeeIds($input),
                ),
            );
            $snapshotJson = $snapshot->canonicalJson();
            $snapshotFingerprint = $this->sensitiveData->keyedFingerprint(
                $snapshotJson,
                'jmhz-preparation-snapshot',
                $supplierId,
            );
            $readinessJson = CanonicalJson::encode($snapshot->readiness());
            $readinessHash = hash('sha256', $readinessJson);
            $scope = $snapshot->payload['scope'];
            if (!is_array($scope) || array_is_list($scope)) {
                throw new \UnexpectedValueException('Scope pripravy JMHZ neni objekt.');
            }
            $sourceManifestJson = CanonicalJson::encode([
                'schema_reference' => self::CURRENT_MANIFEST_SCHEMA,
                'builder_version' => JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
                'scope' => $scope,
                'specification' => $snapshot->payload['specification'],
                'source_revision' => $snapshot->payload['source_revision'],
                'source_versions' => $snapshot->payload['source_versions'],
                'snapshot_fingerprint' => $snapshotFingerprint,
                'readiness_sha256' => $readinessHash,
            ]);
            $sourceManifestHash = hash('sha256', $sourceManifestJson);
            $requestFingerprint = hash('sha256', CanonicalJson::encode([
                'schema_reference' => self::CURRENT_REQUEST_SCHEMA,
                'supplier_id' => $supplierId,
                'environment' => $environment,
                'source_revision_id' => $sourceRevisionId,
                'source_manifest_sha256' => $sourceManifestHash,
            ]));
            $existing = $this->repository->findByRequestForUpdate(
                $supplierId,
                $environment,
                $requestFingerprint,
            );
            if ($existing !== null) {
                $this->verifyStored($existing);
                if ($idempotencyHash !== null) {
                    $this->repository->bindIdempotencyClaim(
                        $supplierId,
                        $environment,
                        $idempotencyHash,
                        (int) $existing['id'],
                    );
                }
                return $this->result($existing, false);
            }
            // Zkomprimovaný: snímek velké firmy by jinak jedním INSERTem překročil
            // max_allowed_packet databáze ({@see PayrollSnapshotCompression}).
            $ciphertext = $this->encryption->encryptFor(
                PayrollSnapshotCompression::pack($snapshotJson),
                $this->encryptionContext(
                    $supplierId,
                    $environment,
                    $sourceRevisionId,
                    $snapshotFingerprint,
                    $sourceManifestHash,
                    $readinessHash,
                ),
            );
            $readiness = $snapshot->readiness();
            $id = $this->insertOrExplainPacketLimit($ciphertext, [
                'supplier_id' => $supplierId,
                'environment' => $environment,
                'run_id' => $scope['run_id'],
                'source_revision_id' => $sourceRevisionId,
                'period_start' => $scope['period_start'],
                'scenario_key' => 'mixed',
                'scenario_set_json' => CanonicalJson::encode($scope['scenario_set'] ?? []),
                'builder_version' => JmhzPreparationSnapshotBuilder::BUILDER_VERSION,
                'readiness_status' => $readiness['status'],
                'issue_count' => $readiness['issue_count'],
                'source_manifest_json' => $sourceManifestJson,
                'source_manifest_sha256' => $sourceManifestHash,
                'readiness_json' => $readinessJson,
                'readiness_sha256' => $readinessHash,
                'snapshot_ciphertext' => $ciphertext,
                'snapshot_fingerprint' => $snapshotFingerprint,
                'request_fingerprint' => $requestFingerprint,
                'idempotency_key_hash' => $idempotencyHash ?? random_bytes(32),
                'created_by' => $createdBy,
            ]);
            $stored = $this->repository->find($supplierId, $environment, $id);
            if ($stored === null) {
                throw new \RuntimeException('Ulozenou pripravu JMHZ nelze nacist.');
            }
            if ($idempotencyHash !== null) {
                $this->repository->bindIdempotencyClaim(
                    $supplierId,
                    $environment,
                    $idempotencyHash,
                    $id,
                );
            }
            $this->verifyStored($stored);
            return $this->result($stored, true);
        });
        $this->runExclusions->deferExcluded($supplierId, $result, $createdBy);

        return $result;
    }

    /**
     * Uložení snímku; když ho databáze odmítne pro velikost (`max_allowed_packet`),
     * srozumitelná chyba s doporučenou hodnotou místo pádu na neočekávané chybě.
     * Snímek je už zkomprimovaný, takže na limit narazí jen opravdu velká firma
     * nebo databáze s limitem pod výchozími 16 MB.
     *
     * @param array<string,mixed> $record
     */
    private function insertOrExplainPacketLimit(string $ciphertext, array $record): int
    {
        try {
            return $this->repository->insert($record);
        } catch (\PDOException $e) {
            if (!self::isPacketLimit($e)) {
                throw $e;
            }
            $megabyte = 1024 * 1024;
            $recommended = (int) (ceil((strlen($ciphertext) + 4 * $megabyte) / (16 * $megabyte)) * 16);
            throw new JmhzPreparationSnapshotException(
                'jmhz_preparation_too_large',
                sprintf(
                    'Příprava měsíčního hlášení má po kompresi a zašifrování %s MB a databáze ji jedním příkazem'
                    . ' nepřijme (limit max_allowed_packet). Zvyšte max_allowed_packet v konfiguraci MariaDB'
                    . ' alespoň na %d MB (aktuální hodnotu ukazuje Diagnostika) a přípravu zopakujte.',
                    number_format(strlen($ciphertext) / $megabyte, 1, ',', ' '),
                    $recommended,
                ),
                $e,
            );
        }
    }

    /** Chyby MariaDB, kterými končí příliš velký příkaz (po ER_NET_PACKET_TOO_LARGE spojení padá). */
    private const PACKET_LIMIT_ERRORS = [
        'ER_NET_PACKET_TOO_LARGE' => 1153,
        'CR_SERVER_GONE_ERROR' => 2006,
        'CR_SERVER_LOST' => 2013,
    ];

    public static function isPacketLimit(\PDOException $e): bool
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return in_array($driverCode, self::PACKET_LIMIT_ERRORS, true)
            || str_contains($e->getMessage(), 'max_allowed_packet');
    }

    /**
     * @param array<string,mixed> $input
     * @return array{array<int,array<string,mixed>>,array<int,array<string,mixed>>,list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>}>,array<int,array<string,mixed>>}
     */
    private function supplements(
        int $supplierId,
        string $environment,
        int $sourceRevisionId,
        string $periodEnd,
        array $input,
        ?int $createdBy,
    ): array
    {
        $identities = [];
        $mappings = [];
        $checkedComponents = [];
        $issues = [];
        $eldpSources = [];
        $people = $input['people'] ?? [];
        if (!is_array($people) || !array_is_list($people)) {
            return [$identities, $mappings, $issues, $eldpSources];
        }
        // Zdroj pro automatické ELDP se zamkne a načte jednou za přípravu,
        // ne za každý vztah (viz JmhzEldpEvidenceSnapshotService).
        $eldpSource = $createdBy === null
            ? null
            : $this->eldpEvidence->lockSourceForPreparation($supplierId, $sourceRevisionId);
        $eldpStored = null;
        foreach ($people as $person) {
            if (!is_array($person) || array_is_list($person)) {
                continue;
            }
            $employee = $person['employee'] ?? null;
            $employeeId = is_array($employee) && is_int($employee['id'] ?? null)
                ? $employee['id']
                : 0;
            $employments = $person['employments'] ?? [];
            if (!is_array($employments) || !array_is_list($employments)) {
                continue;
            }
            foreach ($employments as $entry) {
                if (!is_array($entry) || array_is_list($entry)) {
                    continue;
                }
                $employment = $entry['employment'] ?? null;
                $employmentId = is_array($employment) && is_int($employment['id'] ?? null)
                    ? $employment['id']
                    : 0;
                if ($employeeId > 0 && $employmentId > 0) {
                    $eldpStored ??= $this->eldpEvidence->storedForPreparation(
                        $supplierId,
                        $environment,
                        $sourceRevisionId,
                    );
                    $eldpState = $this->eldpEvidence->ensureForPreparation(
                        $supplierId,
                        $environment,
                        $sourceRevisionId,
                        $employmentId,
                        $createdBy,
                        $eldpSource,
                        $eldpStored,
                    );
                    $eldp = $eldpState['snapshot'];
                    if ($eldp !== null) {
                        $eldpSources[$employmentId] = $eldp;
                    }
                    if (is_string($eldpState['issue_code'])) {
                        $issues[] = [
                            'code' => $eldpState['issue_code'],
                            'entity_type' => 'employment',
                            'entity_id' => $employmentId,
                            'attribute_ids' => [
                                '10240', '10241', '10242', '10245', '10354',
                                '10355', '10356', '10357', '10358', '10359',
                                '10360', '10362', '10536', '10366', '10375',
                                '10462', '10463', '10464', '10465', '10466',
                                '10468', '10469', '10473', '10474', '10475',
                            ],
                        ];
                    }
                    $identity = $this->identitySupplement(
                        $supplierId,
                        $employeeId,
                        $employmentId,
                        $environment,
                        self::identityDate($employment, $periodEnd),
                    );
                    if (is_string($identity)) {
                        $issues[] = self::identityIssue($employmentId, $identity);
                    } else {
                        $identities[$employmentId] = $identity;
                    }
                }
                $inputRows = $entry['inputs'] ?? [];
                if (!is_array($inputRows) || !array_is_list($inputRows)) {
                    continue;
                }
                foreach ($inputRows as $inputRow) {
                    $component = is_array($inputRow) ? ($inputRow['component'] ?? null) : null;
                    if (!is_array($component)
                        || ($component['jmhz_treatment'] ?? null) !== 'included'
                        || !is_int($component['component_id'] ?? null)
                    ) {
                        continue;
                    }
                    $componentId = $component['component_id'];
                    if (isset($checkedComponents[$componentId])) {
                        continue;
                    }
                    $checkedComponents[$componentId] = true;
                    $mapping = $this->mappingSupplement($supplierId, $componentId);
                    if ($mapping !== null) {
                        $mappings[$componentId] = $mapping;
                    }
                }
            }
        }
        ksort($identities, SORT_NUMERIC);
        ksort($mappings, SORT_NUMERIC);
        ksort($eldpSources, SORT_NUMERIC);
        return [$identities, $mappings, $issues, $eldpSources];
    }

    /**
     * Nálezy JMHZ nad NEZMRAZENÝM snímkem vstupů — nasucho a bez zápisu.
     *
     * ── Proč to tady je ─────────────────────────────────────────────────────
     * Chybějící zařazení mzdové složky a chybějící identifikátory od ČSSZ se
     * účetní dosud ozvaly až u zmrazení hlášení, tedy po zamknutí vstupů,
     * výpočtu, schválení i zaúčtování. Přitom se obojí dá doplnit kdykoli
     * předtím. Kontrola před zahájením běhu
     * ({@see \MyInvoice\Service\Payroll\Run\PayrollRunReadinessService}) se sem
     * proto ptá TÝMIŽ pravidly, jen nad snímkem postaveným nasucho.
     *
     * Vynechává se ELDP: jeho příprava zapisuje, a čtecí kontrola nesmí nic
     * uložit. Zařazení složek se ptá jen na složky, které v období OPRAVDU mají
     * vstup — nezařazená složka bez pohybu není nález.
     *
     * `$skipIdentity` vypíná ověření identity. Stojí na KAŽDÝ vztah dvě
     * transakce se zámkem a dešifrování uloženého identifikátoru — u firmy
     * s pěti sty lidmi by z obyčejného GETu na seznam běhů bylo tisíc zámků.
     * Volající si tu hranici hlídá sám a nad ní odkáže na seznam osob, který
     * totéž zvládne jedním dotazem přes celou firmu.
     *
     * @param array<string,mixed> $input snímek vstupů (`payroll-run-input.v2`)
     * @return list<array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>,message?:string}>
     */
    public function probeIssues(
        int $supplierId,
        string $environment,
        string $periodEnd,
        array $input,
        bool $skipIdentity = false,
    ): array {
        $issues = [];
        $checkedComponents = [];
        $checkedOffices = [];
        $periodStart = substr($periodEnd, 0, 8) . '01';
        $termsChecked = self::monthlyReportBuildable($periodStart);
        $people = $input['people'] ?? [];
        if (!is_array($people) || !array_is_list($people)) {
            return [];
        }
        foreach ($people as $person) {
            if (!is_array($person) || array_is_list($person)) {
                continue;
            }
            $employee = $person['employee'] ?? null;
            $employeeId = is_array($employee) && is_int($employee['id'] ?? null)
                ? $employee['id']
                : 0;
            $employments = $person['employments'] ?? [];
            if (!is_array($employments) || !array_is_list($employments)) {
                continue;
            }
            /*
             * Otázka, zda tytéž děti vyživuje i jiná osoba (10453): sestavení
             * hlášení se na nezodpovězené zastaví až po schválení mzdy, kdy
             * odpověď stojí opravnou revizi. Posuzuje se týmž pravidlem.
             */
            if ($employeeId > 0 && $employments !== []) {
                $caregiverIssue = $this->builder->childCaregiverReadinessIssue($person);
                if ($caregiverIssue !== null) {
                    $issues[] = [
                        'code' => $caregiverIssue,
                        'entity_type' => 'employee',
                        'entity_id' => $employeeId,
                        'attribute_ids' => ['10453'],
                    ];
                }
            }
            foreach ($employments as $entry) {
                if (!is_array($entry) || array_is_list($entry)) {
                    continue;
                }
                $employment = $entry['employment'] ?? null;
                $employmentId = is_array($employment) && is_int($employment['id'] ?? null)
                    ? $employment['id']
                    : 0;
                /*
                 * Variabilní symbol registrace u ČSSZ (10221) se s účtárnou
                 * vztahu zmrazí do snímku běhu. Neplatný (kontrolní číslice,
                 * kód okresu) zastaví sestavení hlášení až po schválení mzdy
                 * a oprava stojí opravnou revizi; kontroluje se týmž pravidlem
                 * ({@see CsszEmployerVariableSymbol::invalidReason()}).
                 */
                $officeId = is_array($employment) ? ($employment['office_id'] ?? null) : null;
                $registration = is_array($employment) ? ($employment['office_registration'] ?? null) : null;
                $symbol = is_array($registration) ? ($registration['social_security_variable_symbol'] ?? null) : null;
                if (is_int($officeId) && $officeId > 0 && is_string($symbol) && !isset($checkedOffices[$officeId])) {
                    $checkedOffices[$officeId] = true;
                    $invalidReason = CsszEmployerVariableSymbol::invalidReason($symbol);
                    if ($invalidReason !== null) {
                        $issues[] = [
                            'code' => 'jmhz_office_variable_symbol_invalid',
                            'entity_type' => 'office',
                            'entity_id' => $officeId,
                            'attribute_ids' => ['10221'],
                            'message' => JmhzScenario1DocumentResolver::invalidVariableSymbolMessage($symbol, $invalidReason),
                        ];
                    }
                }
                if (!$skipIdentity && $employeeId > 0 && $employmentId > 0) {
                    $identity = $this->identitySupplement(
                        $supplierId,
                        $employeeId,
                        $employmentId,
                        $environment,
                        self::identityDate($employment, $periodEnd),
                    );
                    if (is_string($identity)) {
                        $issues[] = self::identityIssue($employmentId, $identity);
                    }
                }
                /*
                 * Místo výkonu práce, druh činnosti a scénář formuláře: příprava
                 * hlášení je hlídá a dřív se ozvaly až po schválení mzdy, kdy
                 * náprava stojí přípravu znovu. Kontrolují se touž cestou jako
                 * v přípravě. U ročníku, jehož hlášení aplikace ještě sestavit
                 * neumí (01/2027), je blokací samotná verze specifikace;
                 * pracoviště by tam svádělo k doplňování, které nic nevyřeší.
                 */
                if ($termsChecked && $employmentId > 0) {
                    foreach ($this->builder->termReadinessIssues($entry, $employmentId, $periodStart) as $issue) {
                        $issues[] = $issue;
                    }
                }
                $inputRows = $entry['inputs'] ?? [];
                if (!is_array($inputRows) || !array_is_list($inputRows)) {
                    continue;
                }
                /*
                 * Chybějící schválený průměr (10345) se dřív ukázal až u zmrazení
                 * hlášení, tedy po schválení revize. Stejně jako zmrazení ho tu
                 * nežádáme u měsíce bez příjmu (nulový formulář, viz
                 * JmhzZeroReportProfile) ani u scénáře, jehož formulář pole nemá;
                 * jinak průměr patří do snímku vstupů.
                 */
                if ($employmentId > 0
                    && ($entry['average_earning'] ?? null) === null
                    && !JmhzZeroReportProfile::isMonthWithoutIncome(array_map(
                        static fn (mixed $row): mixed => is_array($row) ? ($row['amount_minor'] ?? null) : null,
                        $inputRows,
                    ))
                    && $this->builder->averageEarningRequired($entry, substr($periodEnd, 0, 8) . '01')
                ) {
                    $issues[] = [
                        'code' => 'jmhz_average_hourly_earning_missing',
                        'entity_type' => 'employment',
                        'entity_id' => $employmentId,
                        'attribute_ids' => ['10345'],
                    ];
                }
                foreach ($inputRows as $inputRow) {
                    $component = is_array($inputRow) ? ($inputRow['component'] ?? null) : null;
                    if (!is_array($component) || !is_int($component['component_id'] ?? null)) {
                        continue;
                    }
                    $componentId = $component['component_id'];
                    if (isset($checkedComponents[$componentId])) {
                        continue;
                    }
                    $checkedComponents[$componentId] = true;
                    $treatment = $component['jmhz_treatment'] ?? null;
                    $code = JmhzComponentSourceRule::issueCode(
                        $treatment,
                        $treatment === 'included'
                            ? $this->mappingSupplement($supplierId, $componentId)
                            : null,
                        $component['tax_treatment'] ?? null,
                        $component['component_kind'] ?? null,
                        $component['code'] ?? null,
                    );
                    if ($code !== null) {
                        $issues[] = [
                            'code' => $code,
                            'entity_type' => 'component',
                            'entity_id' => $componentId,
                            'attribute_ids' => [],
                        ];
                    }
                }
            }
        }
        // Roční údaje zaměstnavatele (prosinec, od 2027 každý měsíc): touž
        // cestou jako příprava, aby je účetní doplnila před schválením mzdy.
        // Platí i pro ročník, jehož hlášení aplikace zatím sestavit neumí:
        // na rozdíl od pracoviště je to údaj, který účetní doplnit může
        // a po aktualizaci aplikace by na něm příprava stála.
        foreach (JmhzPreparationSnapshotBuilder::employerAnnualIssues(
            $supplierId,
            $periodStart,
            $this->employerAnnualEvidence->snapshotForPreparation($supplierId, $periodStart),
        ) as $issue) {
            $issues[] = $issue;
        }
        /*
         * Stav žádosti o roční zúčtování (10319) v lednu a únoru. Zmrazení ho
         * vyžaduje u každé osoby hlášení, a dřív se ozval až tam — po schválení
         * běhu, typicky u desítek brigádníků naráz.
         */
        $employeeIds = [];
        foreach ($people as $person) {
            $employeeId = is_array($person) && is_array($person['employee'] ?? null)
                ? ($person['employee']['id'] ?? null)
                : null;
            if (is_int($employeeId) && $employeeId > 0) {
                $employeeIds[] = $employeeId;
            }
        }
        foreach ($this->annualEvidence->requestIssuesForProbe(
            $supplierId,
            $employeeIds,
            substr($periodEnd, 0, 8) . '01',
        ) as $employeeId => $code) {
            $issues[] = [
                'code' => $code,
                'entity_type' => 'employee',
                'entity_id' => $employeeId,
                'attribute_ids' => ['10319'],
            ];
        }

        return $issues;
    }

    /**
     * Nálezy nad údaji ZMRAZENÝMI ve snímku běhu, které {@see self::probeIssues()}
     * posuzuje týmž pravidlem jako sestavení hlášení. Podle nich jde po blokaci
     * poznat, jestli je údaj mezitím opravený a zbývá jen opravná revize
     * ({@see JmhzFrozenSourceAdvisor}). Podmínky vztahu se u ročníku, který
     * aplikace sestavit neumí, neposuzují, proto se tam ani neporovnávají.
     *
     * @return list<string>
     */
    public static function probedFrozenCodes(string $periodStart): array
    {
        $codes = [
            'jmhz_office_variable_symbol_invalid',
            'jmhz_scenario1_child_credit_caregiver_unknown',
            'jmhz_scenario1_child_credit_caregiver_inconsistent',
            'jmhz_average_hourly_earning_missing',
        ];
        if (!self::monthlyReportBuildable($periodStart)) {
            return $codes;
        }

        return [
            ...$codes,
            'jmhz_workplace_codebooks_unverified',
            'jmhz_verified_boolean_missing',
            'jmhz_apz_instrument_missing',
            'jmhz_temporary_assignment_user_missing',
            'jmhz_risk_categorization_missing',
            'jmhz_scenario_activity_code_missing',
            'jmhz_scenario_activity_code_invalid',
            'jmhz_scenario_relationship_detail_missing',
            'jmhz_scenario_relationship_detail_invalid',
            'jmhz_scenario_relationship_detail_not_applicable',
        ];
    }

    private static function monthlyReportBuildable(string $periodStart): bool
    {
        try {
            JmhzSpecPackageCatalog::requireBuildableForPeriod($periodStart);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Nepřidělené identifikátory od ČSSZ. NENÍ to vada vstupu.
     *
     * `identifikaceType` v JMHZ 1.4.3.6 je `xs:choice`: buď dvojice OIČ (10051)
     * + ID PPV (10228), nebo jmenná větev příjmení / jméno / datum narození /
     * datum nástupu / druh činnosti. ČSSZ obě čísla přiděluje sama až
     * protokolem o přijetí registrace, takže první hlášení za nově
     * registrovaného zaměstnance se PODÁVÁ JMÉNEM a čísla se doplní až z
     * protokolu. Chybějící číslo proto nesmí zahodit celý snímek identity —
     * bez jmen by nešla postavit ani jmenná větev.
     *
     * @var list<string>
     */
    private const IDENTIFIERS_NOT_ASSIGNED_YET = [
        'jmhz_identity_oic_missing',
        'jmhz_identity_id_ppv_missing',
    ];

    /**
     * Snímek identity pro JMHZ, nebo KÓD nálezu, proč nejde postavit.
     *
     * Nálezem zůstávají jen důvody, u kterých je snímek doopravdy nepoužitelný
     * — cizí vztah, rozhodné datum mimo trvání vztahu, nedokončený úkol
     * identity (`jmhz_identity_unresolved`). Nepřidělené OIČ / ID PPV nálezem
     * NENÍ: identita se vrátí celá, jen s `null` místo obou identifikátorů, a
     * hlášení se za takového zaměstnance postaví jmennou větví.
     *
     * @return array<string,mixed>|string
     */
    private function identitySupplement(
        int $supplierId,
        int $employeeId,
        int $employmentId,
        string $environment,
        string $periodEnd,
    ): array|string {
        try {
            $resolved = $this->identities->sensitivePreparationIdentityAt(
                $supplierId,
                $employeeId,
                $employmentId,
                $environment,
                $periodEnd,
            );
        } catch (\DomainException $exception) {
            return $exception instanceof PayrollRegistrationIdentitySnapshotException
                ? $exception->validationCode
                : 'jmhz_identity_incomplete';
        } catch (\InvalidArgumentException) {
            return 'jmhz_identity_incomplete';
        }
        $identity = $resolved['source'];
        $jmhz = $resolved['jmhz'];
        $exception = $resolved['identifier_error'];
        if ($exception instanceof PayrollRegistrationIdentitySnapshotException) {
            if (!in_array(
                $exception->validationCode,
                self::IDENTIFIERS_NOT_ASSIGNED_YET,
                true,
            )) {
                return $exception->validationCode;
            }

            /*
             * Do podání se identifikátory dostávají jen jako DVOJICE, a proto
             * se i vynechávají jako dvojice: kdyby snímek nesl jen ID PPV (OIČ
             * ČSSZ nepřidělila), byla by to polovina větve A, kterou XSD nezná.
             * Registrační čtení `employment_external_identifier` zůstává tak,
             * jak je v evidenci — nese provenienci pro `source_versions`, do
             * podání se ale samo o sobě nepromítne.
             */
            return $identity + [
                'jmhz_environment' => $environment,
                'person_external_identifier' => null,
                'jmhz_employment_external_identifier' => null,
            ];
        }
        if ($exception !== null || $jmhz === null) {
            return 'jmhz_identity_incomplete';
        }

        return $identity + [
            'jmhz_environment' => $jmhz['environment'],
            'person_external_identifier' => $jmhz['person_external_identifier'],
            'jmhz_employment_external_identifier' => $jmhz['employment_external_identifier'],
        ];
    }

    /**
     * Rozhodné datum identity vztahu: konec měsíce, nebo den skončení vztahu,
     * skončil-li dřív. Registrační identita platí jen v trvání vztahu, takže
     * vztah skončený v měsíci nebo před ním (odložený příjem, JMHZ scénář 8)
     * by se ke konci měsíce ověřit nedal.
     */
    private static function identityDate(mixed $employment, string $periodEnd): string
    {
        $endDate = is_array($employment) ? ($employment['end_date'] ?? null) : null;

        return is_string($endDate) && $endDate !== '' && $endDate < $periodEnd
            ? $endDate
            : $periodEnd;
    }

    /** @return array<string,mixed>|null */
    private function mappingSupplement(int $supplierId, int $componentId): ?array
    {
        try {
            return $this->mappings->snapshot($supplierId, $componentId);
        } catch (\DomainException) {
            return null;
        }
    }

    /** @return array{code:string,entity_type:string,entity_id:?int,attribute_ids:list<string>} */
    private static function identityIssue(int $employmentId, string $code): array
    {
        return [
            'code' => $code,
            'entity_type' => 'employment',
            'entity_id' => $employmentId,
            'attribute_ids' => ['10051', '10228'],
        ];
    }

    /** @param array<string,mixed> $stored */
    private function verifyStored(array $stored): JmhzVerifiedPreparationSnapshot
    {
        foreach ([
            'source_manifest_json' => 'source_manifest_sha256',
            'readiness_json' => 'readiness_sha256',
        ] as $jsonField => $hashField) {
            $json = $stored[$jsonField] ?? null;
            $hash = $stored[$hashField] ?? null;
            if (!is_string($json) || !is_string($hash)
                || !hash_equals($hash, hash('sha256', $json))
            ) {
                throw new JmhzPreparationSnapshotException('jmhz_preparation_hash_mismatch', 'Otisk ulozene pripravy JMHZ nesouhlasi.');
            }
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || CanonicalJson::encode($decoded) !== $json) {
                throw new JmhzPreparationSnapshotException('jmhz_preparation_hash_mismatch', 'Ulozena priprava JMHZ neni kanonicka.');
            }
        }
        $manifest = json_decode(
            (string) $stored['source_manifest_json'],
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $readiness = json_decode(
            (string) $stored['readiness_json'],
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        if (!is_array($manifest) || array_is_list($manifest)
            || !is_array($readiness) || array_is_list($readiness)
        ) {
            throw new JmhzPreparationSnapshotException(
                'jmhz_preparation_hash_mismatch',
                'Metadata pripravy JMHZ nemaji platny tvar.',
            );
        }
        $scope = $manifest['scope'] ?? null;
        $contracts = $this->contracts((string) ($stored['builder_version'] ?? ''));
        $scenarioScopeMatches = false;
        if (is_array($scope) && !array_is_list($scope)) {
            $scenarioScopeMatches = ($scope['scenario_key'] ?? null) === ($stored['scenario_key'] ?? null);
        }
        if (is_array($scope) && !array_is_list($scope)
            && ($stored['builder_version'] ?? null) === JmhzPreparationSnapshotBuilder::BUILDER_VERSION
        ) {
            $storedScenarioSet = $stored['scenario_set_json'] ?? null;
            if (!is_string($storedScenarioSet)) {
                $scenarioScopeMatches = false;
            } else {
                $decodedScenarioSet = json_decode($storedScenarioSet, true);
                $scenarioScopeMatches = ($stored['scenario_key'] ?? null) === 'mixed'
                    && is_array($decodedScenarioSet)
                    && array_is_list($decodedScenarioSet)
                    && CanonicalJson::encode($decodedScenarioSet)
                        === CanonicalJson::encode($scope['scenario_set'] ?? null);
            }
        }
        if (!is_array($scope) || array_is_list($scope)
            || ($manifest['schema_reference'] ?? null)
                !== $contracts['manifest_schema']
            || ($manifest['builder_version'] ?? null)
                !== ($stored['builder_version'] ?? null)
            || ($manifest['snapshot_fingerprint'] ?? null)
                !== ($stored['snapshot_fingerprint'] ?? null)
            || ($manifest['readiness_sha256'] ?? null)
                !== ($stored['readiness_sha256'] ?? null)
            || ($scope['supplier_id'] ?? null) !== ($stored['supplier_id'] ?? null)
            || ($scope['environment'] ?? null) !== ($stored['environment'] ?? null)
            || ($scope['run_id'] ?? null) !== ($stored['run_id'] ?? null)
            || ($scope['source_revision_id'] ?? null)
                !== ($stored['source_revision_id'] ?? null)
            || ($scope['period_start'] ?? null) !== ($stored['period_start'] ?? null)
            || !$scenarioScopeMatches
            || ($readiness['status'] ?? null) !== ($stored['readiness_status'] ?? null)
            || ($readiness['issue_count'] ?? null) !== ($stored['issue_count'] ?? null)
            || ($readiness['official_submission_supported'] ?? null) !== false
        ) {
            throw new JmhzPreparationSnapshotException(
                'jmhz_preparation_hash_mismatch',
                'Manifest pripravy JMHZ neodpovida archivnim metadatum.',
            );
        }
        $plaintext = PayrollSnapshotCompression::unpack($this->encryption->decryptFor(
            (string) $stored['snapshot_ciphertext'],
            $this->encryptionContext(
                (int) $stored['supplier_id'],
                (string) $stored['environment'],
                (int) $stored['source_revision_id'],
                (string) $stored['snapshot_fingerprint'],
                (string) $stored['source_manifest_sha256'],
                (string) $stored['readiness_sha256'],
            ),
        ));
        $fingerprint = $this->sensitiveData->keyedFingerprint(
            $plaintext,
            'jmhz-preparation-snapshot',
            (int) $stored['supplier_id'],
        );
        if (!hash_equals((string) $stored['snapshot_fingerprint'], $fingerprint)) {
            throw new JmhzPreparationSnapshotException('jmhz_preparation_hash_mismatch', 'Citlivy snapshot pripravy JMHZ ma jiny otisk.');
        }
        $snapshot = json_decode($plaintext, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($snapshot) || CanonicalJson::encode($snapshot) !== $plaintext) {
            throw new JmhzPreparationSnapshotException('jmhz_preparation_hash_mismatch', 'Citlivy snapshot pripravy JMHZ neni kanonicky.');
        }
        $snapshotScope = $snapshot['scope'] ?? null;
        $snapshotIssues = $snapshot['readiness_issues'] ?? null;
        if (!is_array($snapshotScope) || array_is_list($snapshotScope)
            || !is_array($snapshotIssues) || !array_is_list($snapshotIssues)
            || ($snapshot['schema_reference'] ?? null)
                !== $contracts['snapshot_schema']
            || ($snapshot['builder_version'] ?? null)
                !== ($stored['builder_version'] ?? null)
            || CanonicalJson::encode($snapshotScope) !== CanonicalJson::encode($scope)
            || CanonicalJson::encode($snapshot['specification'] ?? null)
                !== CanonicalJson::encode($manifest['specification'] ?? null)
            || CanonicalJson::encode($snapshot['source_revision'] ?? null)
                !== CanonicalJson::encode($manifest['source_revision'] ?? null)
            || CanonicalJson::encode($snapshot['source_versions'] ?? null)
                !== CanonicalJson::encode($manifest['source_versions'] ?? null)
        ) {
            throw new JmhzPreparationSnapshotException(
                'jmhz_preparation_hash_mismatch',
                'Citlivy snapshot pripravy JMHZ neodpovida manifestu.',
            );
        }
        $normalizedIssues = [];
        foreach ($snapshotIssues as $issue) {
            if (!is_array($issue) || array_is_list($issue)
                || !is_string($issue['code'] ?? null)
                || !is_string($issue['entity_type'] ?? null)
                || (!is_int($issue['entity_id'] ?? null)
                    && ($issue['entity_id'] ?? null) !== null)
                || !is_array($issue['attribute_ids'] ?? null)
                || !array_is_list($issue['attribute_ids'])
            ) {
                throw new JmhzPreparationSnapshotException(
                    'jmhz_preparation_hash_mismatch',
                    'Citlivy snapshot pripravy JMHZ ma neplatny blocker.',
                );
            }
            $normalizedIssues[] = [
                'code' => $issue['code'],
                'entity_type' => $issue['entity_type'],
                'entity_id' => $issue['entity_id'],
                'attribute_ids' => $issue['attribute_ids'],
            ];
        }
        $expectedReadiness = (new JmhzPreparationSnapshot(
            $snapshot,
            $normalizedIssues,
        ))->readiness();
        if (CanonicalJson::encode($expectedReadiness)
            !== (string) $stored['readiness_json']
        ) {
            throw new JmhzPreparationSnapshotException(
                'jmhz_preparation_hash_mismatch',
                'Readiness pripravy JMHZ neodpovida citlivemu snapshotu.',
            );
        }
        $expectedRequest = hash('sha256', CanonicalJson::encode([
            'schema_reference' => $contracts['request_schema'],
            'supplier_id' => $stored['supplier_id'],
            'environment' => $stored['environment'],
            'source_revision_id' => $stored['source_revision_id'],
            'source_manifest_sha256' => $stored['source_manifest_sha256'],
        ]));
        if (!hash_equals((string) $stored['request_fingerprint'], $expectedRequest)) {
            throw new JmhzPreparationSnapshotException(
                'jmhz_preparation_hash_mismatch',
                'Request fingerprint pripravy JMHZ nesouhlasi.',
            );
        }
        return new JmhzVerifiedPreparationSnapshot(
            (int) $stored['id'],
            (int) $stored['supplier_id'],
            (string) $stored['environment'],
            (int) $stored['run_id'],
            (int) $stored['source_revision_id'],
            (int) ($scope['revision_no'] ?? 0),
            (string) $stored['period_start'],
            (string) ($scope['period_end'] ?? ''),
            (string) $stored['scenario_key'],
            (string) $stored['builder_version'],
            (string) $stored['source_manifest_sha256'],
            (string) $stored['readiness_sha256'],
            (string) $stored['snapshot_fingerprint'],
            $manifest,
            $readiness,
            $snapshot,
        );
    }

    /** @return array{snapshot_schema:string,manifest_schema:string,request_schema:string} */
    private function contracts(string $builderVersion): array
    {
        return match ($builderVersion) {
            JmhzPreparationSnapshotBuilder::LEGACY_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::LEGACY_SCHEMA_REFERENCE,
                'manifest_schema' => self::LEGACY_MANIFEST_SCHEMA,
                'request_schema' => self::LEGACY_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V2_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V2_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V2_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V2_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V4_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V4_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V4_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V4_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V5_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V5_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V5_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V5_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V6_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V6_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V6_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V6_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V7_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V7_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V7_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V7_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V8_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V8_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V8_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V8_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V9_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V9_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V9_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V9_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V10_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V10_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V10_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V10_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V11_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V11_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V11_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V11_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V12_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V12_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V12_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V12_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::PREVIOUS_V13_BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::PREVIOUS_V13_SCHEMA_REFERENCE,
                'manifest_schema' => self::PREVIOUS_V13_MANIFEST_SCHEMA,
                'request_schema' => self::PREVIOUS_V13_REQUEST_SCHEMA,
            ],
            JmhzPreparationSnapshotBuilder::BUILDER_VERSION => [
                'snapshot_schema' => JmhzPreparationSnapshot::CURRENT_SCHEMA_REFERENCE,
                'manifest_schema' => self::CURRENT_MANIFEST_SCHEMA,
                'request_schema' => self::CURRENT_REQUEST_SCHEMA,
            ],
            default => throw new JmhzPreparationSnapshotException(
                'jmhz_preparation_version_unsupported',
                'Verze uložené přípravy JMHZ není podporovaná.',
            ),
        };
    }

    /** @param array<string,mixed> $input
     *  @return list<int>
     */
    private function employeeIds(array $input): array
    {
        $ids = [];
        $people = $input['people'] ?? null;
        if (!is_array($people) || !array_is_list($people)) {
            throw new JmhzPreparationSnapshotException(
                'jmhz_snapshot_invalid',
                'Vstupní snapshot revize nemá platný seznam osob.',
            );
        }
        foreach ($people as $person) {
            $employee = is_array($person) ? ($person['employee'] ?? null) : null;
            $employeeId = is_array($employee) ? ($employee['id'] ?? null) : null;
            if (!is_int($employeeId) || $employeeId <= 0) {
                throw new JmhzPreparationSnapshotException(
                    'jmhz_snapshot_invalid',
                    'Vstupní snapshot revize nemá platnou identitu osoby.',
                );
            }
            $ids[] = $employeeId;
        }

        return array_values(array_unique($ids));
    }

    public static function encryptionContext(int $supplierId, string $environment, int $revisionId, string $snapshotFingerprint, string $manifestHash, string $readinessHash): string
    {
        return "payroll:jmhz-preparation:{$supplierId}:{$environment}:{$revisionId}:{$snapshotFingerprint}:{$manifestHash}:{$readinessHash}";
    }

    /**
     * @param array<string,mixed> $stored
     * @return array<string,mixed>
     */
    private function result(array $stored, bool $created): array
    {
        $readiness = json_decode(
            (string) $stored['readiness_json'],
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        if (!is_array($readiness) || array_is_list($readiness)) {
            throw new \UnexpectedValueException('Readiness pripravy JMHZ neni objekt.');
        }
        return [
            'id' => $stored['id'],
            'supplier_id' => $stored['supplier_id'],
            'environment' => $stored['environment'],
            'run_id' => $stored['run_id'],
            'source_revision_id' => $stored['source_revision_id'],
            'period_start' => $stored['period_start'],
            'scenario_key' => $stored['scenario_key'],
            'builder_version' => $stored['builder_version'],
            'readiness_status' => $stored['readiness_status'],
            'issue_count' => $stored['issue_count'],
            'issues' => $readiness['issues'] ?? [],
            'source_manifest_sha256' => $stored['source_manifest_sha256'],
            'readiness_sha256' => $stored['readiness_sha256'],
            'snapshot_fingerprint' => $stored['snapshot_fingerprint'],
            'official_submission_supported' => false,
            'created' => $created,
        ];
    }
}
