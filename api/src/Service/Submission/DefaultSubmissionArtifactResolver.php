<?php

declare(strict_types=1);

namespace MyInvoice\Service\Submission;

use MyInvoice\Service\Tax\Return\TaxReturnBusy;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Repository\TaxSubmissionEpoRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Payroll\Garnishment\EnforcementTerminationNoticeDocument;
use MyInvoice\Service\Payroll\Garnishment\Xmlzam\XmlzamCooperationArtifactStore;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthBulkNotificationDispatchPolicy;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsurerChannelCatalog;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsurerIsdsAttachmentFormat;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceXmlValidator;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthNotificationException;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionService;
use MyInvoice\Service\Report\VatAnnualFilingGuard;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Tax\Return\IncomeTaxSubmissionGate;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * Vydá bajty artefaktu z toho místa, kde už v aplikaci žijí.
 *
 * Nic nekopíruje ani nepředělává: daňové přiznání čte z `tax_submissions`,
 * mzdový artefakt přes {@see PayrollSubmissionService::artifactBytes()}
 * (a tedy i s jeho dešifrováním a kontrolou otisku), dokument ze složky
 * Dokumenty. Fronta podání tak nemá vlastní úložiště, které by mohlo
 * zestárnout proti originálu.
 */
final readonly class DefaultSubmissionArtifactResolver implements SubmissionArtifactResolver
{
    public function __construct(
        private Connection $db,
        private DocumentStorage $storage,
        private PayrollSubmissionService $payroll,
        private XmlzamCooperationArtifactStore $xmlzam,
        private LoggerInterface $logger,
        private EnforcementTerminationNoticeDocument $enforcementNotices,
        private HealthBulkNotificationDispatchPolicy $bulkDispatchPolicy,
        private HealthInsurerChannelCatalog $healthChannels,
        private HealthInsuranceXmlValidator $healthXml,
        private SubmissionOutboxRepository $outbox,
        private SubmissionRecipientRepository $recipients,
    ) {}

    public function resolve(int $supplierId, string $artifactKind, int $artifactId): ?array
    {
        return $this->read($supplierId, $artifactKind, $artifactId, true);
    }

    public function resolveForRecord(int $supplierId, string $artifactKind, int $artifactId): ?array
    {
        return $this->read($supplierId, $artifactKind, $artifactId, false);
    }

    public function assertStillDispatchable(int $supplierId, string $artifactKind, int $artifactId, ?int $ownMessageId = null): void
    {
        if ($artifactKind === 'payroll_submission') {
            $row = $this->payrollArtifactRow($supplierId, $artifactId);
            if ($row !== null) {
                $this->assertPayrollFormatCurrent($row);
                if ($ownMessageId !== null
                    && $row['agenda_code'] === HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION
                    && self::insurerCode($row) === '201'
                ) {
                    $message = $this->outbox->find($supplierId, $ownMessageId);
                    if ($message !== null && $message['external_message_id'] === null) {
                        $this->healthChannels->assertVozpBulkRecipientCurrent($this->recipients, $supplierId, $message['recipient_box_id']);
                    }
                }
            }
            return;
        }
        if ($artifactKind !== 'tax_submission') {
            return;
        }
        $pdo = $this->db->pdo();
        // Druh formuláře se nemění a čte se ještě mimo transakci, aby její první čtení bylo zamykací.
        $form = $pdo->prepare('SELECT form_code FROM tax_submissions WHERE id = ? AND supplier_id = ?');
        $form->execute([$artifactId, $supplierId]);
        $formCode = $form->fetchColumn();
        if ($formCode !== false && !IncomeTaxSubmissionGate::covers((string) $formCode)) {
            return;
        }
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $this->gated(function () use ($pdo, $supplierId, $artifactId, $ownMessageId): void {
                $stmt = $pdo->prepare('SELECT id, form_code, period_year, xml_content FROM tax_submissions WHERE id = ? AND supplier_id = ? FOR UPDATE');
                $stmt->execute([$artifactId, $supplierId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row === false) {
                    throw new SubmissionChannelException('artifact_missing', 'Podklad k odeslání už v aplikaci není. Vygenerujte ho znovu.', 409);
                }
                (new IncomeTaxSubmissionGate($this->db))->assertStillCurrent($supplierId, $row, 'isds', $ownMessageId);
            });
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Převede odmítnutí brány i souběh zámků na chybu kanálu. Holá výjimka databáze by nechala zprávu
     * ve stavu `sending`, přestože nic neodešlo.
     */
    private function gated(\Closure $check): void
    {
        try {
            $check();
        } catch (TaxReturnException $e) {
            throw new SubmissionChannelException($e->errorCode, $e->getMessage(), $e->httpStatus, $e);
        } catch (\PDOException $e) {
            throw TransactionFailure::lockConflict($e)
                ? new SubmissionChannelException(TaxReturnBusy::CODE, TaxReturnBusy::MESSAGE, 409, $e)
                : $e;
        }
    }

    private function read(int $supplierId, string $artifactKind, int $artifactId, bool $forDispatch): ?array
    {
        return match ($artifactKind) {
            'tax_submission' => $this->taxSubmission($supplierId, $artifactId, $forDispatch),
            'payroll_submission' => $this->payrollArtifact($supplierId, $artifactId, $forDispatch),
            'payroll_xmlzam' => $this->xmlzam->resolve($supplierId, $artifactId),
            'document' => $this->document($supplierId, $artifactId),
            // Oznámení soudu / exekutorovi o skončení poměru (§ 295 odst. 2 o. s. ř.).
            'payroll_enforcement_notice' => $this->enforcementNotices->pdf($supplierId, $artifactId),
            default => null,
        };
    }

    /**
     * @return array{
     *   filename:string,mime:string,bytes:string,
     *   authority:array{
     *     kind:string,form_code:string,status:string,validation_status:string,
     *     sha256_match:bool,epo_attempt_active:bool,vat_annual_filing_current:bool
     *   }
     * }|null
     */
    private function taxSubmission(int $supplierId, int $id, bool $forDispatch): ?array
    {
        if (!$this->db->hasTable('tax_submissions')) {
            return null;
        }
        (new AnonymizedCloneSubmissionProvenance($this->db))->assertDispatchable($supplierId, $id);
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.id, s.form_code, s.period_year, s.period_month, s.period_quarter, s.form_variant, s.summary_json,
                    s.xml_content, s.xml_sha256, s.status, s.validation_status,
                    EXISTS(
                        SELECT 1 FROM tax_submission_attempts a
                         WHERE a.tax_submission_id = s.id AND a.supplier_id = s.supplier_id
                           AND " . TaxSubmissionEpoRepository::BLOCKS_ISDS_SQL . "
                    ) AS epo_attempt_active
               FROM tax_submissions s WHERE s.id = ? AND s.supplier_id = ?"
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        if ($forDispatch) {
            $this->gated(fn () => (new IncomeTaxSubmissionGate($this->db))->assertReady($supplierId, $row));
        }

        $period = (string) $row['period_year'];
        if ($row['period_month'] !== null) {
            $period .= '-' . str_pad((string) $row['period_month'], 2, '0', STR_PAD_LEFT);
        } elseif ($row['period_quarter'] !== null) {
            $period .= '-Q' . $row['period_quarter'];
        }

        return [
            'filename' => strtolower((string) $row['form_code']) . '-' . $period . '.xml',
            'mime' => 'application/xml',
            'bytes' => (string) $row['xml_content'],
            'authority' => [
                'kind' => 'tax_submission',
                'form_code' => (string) $row['form_code'],
                'status' => (string) $row['status'],
                'validation_status' => (string) $row['validation_status'],
                'vat_annual_filing_current' => (new VatAnnualFilingGuard(new TaxSubmissionRepository($this->db)))->isCurrent($supplierId, $row),
                'sha256_match' => hash_equals(
                    (string) $row['xml_sha256'],
                    hash('sha256', (string) $row['xml_content']),
                ),
                'epo_attempt_active' => (bool) $row['epo_attempt_active'],
            ],
        ];
    }

    /** @return array<string,mixed>|null */
    private function payrollArtifactRow(int $supplierId, int $id): ?array
    {
        if (!$this->db->hasTable('payroll_submission_artifacts')) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT artifact.artifact_kind, artifact.direction,
                    artifact.mime_type, artifact.submission_id,
                    artifact.xsd_version,
                    companion.id AS companion_id, companion.mime_type AS companion_mime_type,
                    companion.xsd_version AS companion_xsd_version,
                    submission.environment, submission.status,
                    submission.channel, obligation.agenda_code, obligation.subject_reference
               FROM payroll_submission_artifacts artifact
               JOIN payroll_submissions submission
                 ON submission.supplier_id = artifact.supplier_id
                AND submission.environment = artifact.environment
                AND submission.id = artifact.submission_id
               JOIN payroll_obligations obligation
                 ON obligation.supplier_id = submission.supplier_id
                AND obligation.environment = submission.environment
                AND obligation.id = submission.obligation_id
          LEFT JOIN payroll_submission_artifacts companion
                 ON ' . SubmissionOutboxRepository::COMPANION_JOIN_SQL . '
              WHERE artifact.id = ? AND artifact.supplier_id = ?'
        );
        $stmt->execute([$id, $supplierId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @param array<string,mixed> $row */
    private function assertPayrollFormatCurrent(array $row): void
    {
        if ($row['agenda_code'] === HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION) {
            $mimes = [$row['mime_type'], $row['companion_mime_type']];
            $this->bulkDispatchPolicy->assertCurrent(
                self::insurerCode($row),
                HealthInsurerIsdsAttachmentFormat::fromParts(
                    in_array('application/pdf', $mimes, true),
                    in_array('application/xml', $mimes, true),
                ),
                $row['mime_type'] === 'application/xml' ? $row['xsd_version'] : $row['companion_xsd_version'],
            );
        }
    }

    /** @param array<string,mixed> $row */
    private static function insurerCode(array $row): string
    {
        return substr(strrchr((string) $row['subject_reference'], ':') ?: '', 1);
    }

    /**
     * @return array{
     *   filename:string,mime:string,bytes:string,
     *   companions:list<array{filename:string,mime:string,bytes:string}>,
     *   authority:array{
     *     kind:string,environment:string,agenda_code:string,status:string,
     *     channel:string,artifact_kind:string,direction:string
     *   }
     * }|null
     */
    private function payrollArtifact(int $supplierId, int $id, bool $forDispatch): ?array
    {
        $row = $this->payrollArtifactRow($supplierId, $id);
        if ($row === null) {
            return null;
        }
        if ($forDispatch) {
            $this->assertPayrollFormatCurrent($row);
        }

        try {
            // Dešifrování i kontrola otisku zůstávají tam, kde už jsou —
            // druhá implementace téhož by se rozešla.
            $bytes = $this->payroll->artifactBytes($supplierId, $id);
            $companion = $row['companion_id'] === null
                ? null
                : $this->payroll->artifactBytes($supplierId, (int) $row['companion_id']);
        } catch (\Throwable $e) {
            $this->logger->warning('Payroll artifact could not be read for submission outbox', [
                'supplier_id' => $supplierId,
                'artifact_id' => $id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        if ($forDispatch && $row['agenda_code'] === HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW
            && ($row['mime_type'] === 'application/xml' || $row['companion_mime_type'] === 'application/xml')
        ) {
            try {
                $this->healthXml->validateStoredPaymentOverview(
                    ...$row['mime_type'] === 'application/xml'
                        ? [$bytes, $row['xsd_version']]
                        : [(string) $companion, $row['companion_xsd_version']],
                );
            } catch (HealthNotificationException $e) {
                throw new SubmissionChannelException(
                    'health_submission_reprepare_required',
                    'Uložené XML PPZ už neprošlo ověřením proti své verzi schématu. Sestavte přehled znovu a zkontrolujte novou přílohu.',
                    409,
                    $e,
                );
            }
        }

        $mime = (string) $row['mime_type'];
        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'application/zip' => 'zip',
            default => 'xml',
        };

        $filename = $this->payroll->artifactFilename($supplierId, $id)
            ?? 'mzdove-podani-' . (int) $row['submission_id'] . '-' . $id . '.' . $extension;

        return [
            'filename' => $filename,
            'companions' => $companion === null ? [] : [[
                'filename' => SubmissionOutboxRepository::companionFilename($filename),
                'mime' => (string) $row['companion_mime_type'],
                'bytes' => $companion,
            ]],
            'mime' => $mime !== '' ? $mime : 'application/xml',
            'bytes' => $bytes,
            'authority' => [
                'kind' => 'payroll_submission',
                'environment' => (string) $row['environment'],
                'agenda_code' => (string) $row['agenda_code'],
                'status' => (string) $row['status'],
                'channel' => (string) $row['channel'],
                'artifact_kind' => (string) $row['artifact_kind'],
                'direction' => (string) $row['direction'],
                // Verze XSD, proti kterému se artefakt ověřil při MRAZENÍ.
                // Nese ji {@see SubmissionArtifactValidator::assertTransportAuthority()}
                // jako důkaz, že podklad prošel schématem dřív, než se zmrazil.
                'xsd_version' => $row['xsd_version'] === null
                    ? null
                    : (string) $row['xsd_version'],
            ],
        ];
    }

    /** @return array{filename:string,mime:string,bytes:string}|null */
    private function document(int $supplierId, int $id): ?array
    {
        if (!$this->db->hasTable('documents')) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT original_name, filename, sha256, mime_type
               FROM documents WHERE id = ? AND supplier_id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $path = $this->storage->pathFor($supplierId, (string) $row['sha256'], (string) $row['filename']);
        if (!is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            return null;
        }

        return [
            'filename' => (string) ($row['original_name'] ?: $row['filename']),
            'mime' => (string) ($row['mime_type'] ?: 'application/octet-stream'),
            'bytes' => $bytes,
        ];
    }
}
