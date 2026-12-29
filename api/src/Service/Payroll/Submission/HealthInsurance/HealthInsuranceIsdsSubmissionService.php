<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\HealthInsurance;

use MyInvoice\Repository\Payroll\PayrollSubmissionRepository;
use MyInvoice\Repository\Submission\SubmissionOutboxRepository;
use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Service\Submission\Channel\Isds\IsdsTransportAvailabilityResolver;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;
use MyInvoice\Service\Submission\SubmissionOutboxService;

/**
 * Zařazení ověřeného přehledu zdravotní pojišťovny do obecné ISDS fronty.
 *
 * Kanál pro ODESLÁNÍ (na rozdíl od formátu přílohy, viz
 * {@see HealthInsurerChannelCatalog}) je stejný pro všechny pojišťovny —
 * je to obecná fronta {@see SubmissionOutboxService}, stejně jako u JMHZ.
 * Dostupnost brány/mobilního klíče/ruční cesty počítá sdílené
 * {@see IsdsTransportAvailabilityResolver}, ať se s
 * `JmhzIsdsSubmissionService` znovu nerozejdou dvě kopie téhož výpočtu.
 */
final readonly class HealthInsuranceIsdsSubmissionService
{
    private const CHANNEL = 'isds';
    private const ARTIFACT_KIND = 'payroll_submission';

    public function __construct(
        private PayrollSubmissionRepository $submissions,
        private SubmissionRecipientRepository $recipients,
        private SubmissionOutboxService $outbox,
        private HealthInsurerChannelCatalog $channels,
        /**
         * Volitelně schválně, stejně jako u JMHZ: bez resolveru (typicky
         * v testech, které si službu staví ručně) se dostupnost nesmí hádat.
         */
        private HealthBulkNotificationHistory $bulkHistory,
        private HealthBulkNotificationDispatchPolicy $bulkDispatchPolicy,
        private SubmissionOutboxRepository $outboxRepository,
        private ?IsdsTransportAvailabilityResolver $transportAvailability = null,
    ) {}

    /**
     * @return array{
     *   outbox_id:int,created:bool,row:array<string,mixed>,
     *   recipient:array{box_id:string,name:string},subject:string,
     *   attachment:array{filename:string,mime:string,sha256:string,bytes:int,format:string,review_required:bool},
     *   transport:array{automatic:bool,channel:string,reason:?string}
     * }
     */
    public function enqueue(
        int $supplierId,
        int $submissionId,
        string $insurerCode,
        ?int $userId,
        ?HealthIsdsTarget $target = null,
    ): array {
        return $this->submissions->transaction(function () use ($supplierId, $submissionId, $insurerCode, $userId, $target): array {
            if (!$this->submissions->lockSupplier($supplierId)) {
                throw new SubmissionChannelException('health_submission_not_found', 'Firma podání nebyla nalezena.', 404);
            }
            return $this->enqueueLocked($supplierId, $submissionId, $insurerCode, $userId, $target);
        });
    }

    private function enqueueLocked(
        int $supplierId,
        int $submissionId,
        string $insurerCode,
        ?int $userId,
        ?HealthIsdsTarget $target,
    ): array {
        $channel = $this->channels->forInsurer($insurerCode);
        $submission = $this->submissions->findSubmission($supplierId, $submissionId);
        if ($submission === null) {
            throw new SubmissionChannelException(
                'health_submission_not_found',
                'Připravené podání zdravotní pojišťovny nebylo nalezeno.',
                404,
            );
        }
        $environment = (string) $submission['environment'];
        if ($environment !== 'production') {
            throw new SubmissionChannelException(
                'zp_isds_production_only',
                'Datové schránky zdravotních pojišťoven jsou doložené jen pro ostré prostředí.',
                409,
            );
        }
        if ((string) $submission['status'] !== 'ready') {
            throw new SubmissionChannelException(
                'health_submission_not_ready',
                'Do ISDS lze zařadit jen podání, které prošlo ověřením schématu.',
                409,
            );
        }

        $obligation = $this->submissions->findObligationOfSubmission(
            $supplierId,
            $environment,
            $submissionId,
        );
        $agendaCode = $obligation !== null ? (string) $obligation['agenda_code'] : null;
        if ($obligation === null
            || !in_array($agendaCode, [
                HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
                HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
            ], true)
            || !str_ends_with(
                (string) $obligation['subject_reference'],
                ':' . $insurerCode,
            )
        ) {
            throw new SubmissionChannelException(
                'health_submission_scope_mismatch',
                'Podání nepatří zvolené zdravotní pojišťovně nebo agendě PPZ/HOZ.',
                409,
            );
        }

        if ($target !== null && !$target->matches($supplierId, $environment, $obligation, $insurerCode)) {
            throw new SubmissionChannelException(
                'health_submission_scope_mismatch',
                'Podání neodpovídá zvolené firmě, prostředí, agendě, období nebo revizi. Sestavte podání znovu.',
                409,
            );
        }

        [$format, $artifactKind, $artifactId] = $this->frozenAttachment(
            $supplierId,
            $environment,
            $submissionId,
        );
        $mimeType = match ($format) {
            HealthInsurerIsdsAttachmentFormat::Xml => 'application/xml',
            HealthInsurerIsdsAttachmentFormat::TextPdf => 'application/pdf',
            HealthInsurerIsdsAttachmentFormat::None => throw new \LogicException(
                'MIME přílohy ISDS nebylo určeno.',
            ),
        };
        $artifact = $this->submissions->findArtifact($supplierId, $artifactId);
        if ($artifact === null
            || (string) $artifact['environment'] !== $environment
            || (string) $artifact['artifact_kind'] !== $artifactKind
            || (string) $artifact['direction'] !== 'outbound'
            || (string) $artifact['mime_type'] !== $mimeType
        ) {
            throw new SubmissionChannelException(
                'health_submission_artifact_invalid',
                'Uložený podklad nemá doložený formát přílohy zdravotní pojišťovny.',
                409,
            );
        }

        $bulkNotification = $agendaCode === HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION;
        if ($bulkNotification) {
            $this->bulkDispatchPolicy->assertCurrent($insurerCode, $mimeType, $artifact['xsd_version']);
            $this->assertNoDuplicateBulkLines($supplierId, $environment, $submissionId, (string) $obligation['subject_reference']);
        }

        $vozpBulk = $insurerCode === '201' && $bulkNotification;
        $row = $this->findExistingMessage($supplierId, $environment, $submissionId);
        $generation = null;
        if ($row !== null && ($row['dispatch_state'] === 'cancelled'
            || $row['acceptance_state'] === 'rejected'
            || ($row['dispatch_state'] === 'failed' && $row['last_error_code'] === HealthInsurerChannelCatalog::VOZP_RECIPIENT_CHANGED))
        ) {
            if ($this->submissions->hasActiveIsdsOutbox($supplierId, $environment, $submissionId, includeIsdsEvidence: true)) {
                throw new SubmissionChannelException(
                    'health_submission_already_dispatched',
                    'K podání už existuje jiná zpráva nebo stopa po odeslání datovou schránkou. Výsledek ověřte v odchozí frontě, druhé odeslání by mohlo být duplicitní.',
                    409,
                );
            }
            $generation = (int) $row['id'];
            $row = null;
        }
        if ($row === null) {
            $recipient = $this->recipient($supplierId, $insurerCode, $bulkNotification);
            $subject = sprintf(
                '%s %s — zdravotní pojišťovna %s',
                $bulkNotification ? 'HOZ' : 'PPPZ',
                substr((string) $obligation['period_start'], 0, 7),
                $insurerCode,
            );
            $enqueued = $this->outbox->enqueue(
                $supplierId,
                $environment,
                self::CHANNEL,
                $agendaCode,
                self::ARTIFACT_KIND,
                $artifactId,
                (int) $recipient['id'],
                $subject,
                $userId,
                $generation,
            );
            $row = $enqueued['row'];
            $created = $enqueued['created'];
        } else {
            $recipient = $this->recipients->findVisible($supplierId, (int) $row['recipient_id']);
            $created = false;
        }
        if ($vozpBulk && $row['external_message_id'] === null) {
            $this->channels->assertVozpBulkRecipientCurrent($this->recipients, $supplierId, $row['recipient_box_id']);
        }

        return [
            'outbox_id' => (int) $row['id'],
            'created' => $created,
            'row' => $row,
            'recipient' => [
                'box_id' => (string) $row['recipient_box_id'],
                'name' => (string) ($recipient['name'] ?? $row['recipient_box_id']),
            ],
            'subject' => (string) $row['subject'],
            'attachment' => [
                'filename' => (string) $row['artifact_filename'],
                'mime' => (string) $artifact['mime_type'],
                'sha256' => (string) $artifact['artifact_sha256'],
                'bytes' => (int) $artifact['byte_size'],
                'format' => $format->value,
                'review_required' => !$bulkNotification
                    && $this->bulkDispatchPolicy->paymentOverviewNeedsReview($channel, $format, $artifact['xsd_version']),
            ],
            'transport' => $this->transportAvailability($supplierId, $environment, $userId),
        ];
    }

    /** @return array<string,mixed>|null */
    private function findExistingMessage(int $supplierId, string $environment, int $submissionId): ?array
    {
        $existing = $this->submissions->findDispatchOutboxForSubmission($supplierId, $environment, $submissionId);
        if ($existing === null) {
            return null;
        }

        return $this->outboxRepository->find($supplierId, $existing['id']);
    }

    /** @return array<string,mixed> */
    private function recipient(int $supplierId, string $insurerCode, bool $bulkNotification): array
    {
        $recipient = $this->channels->findRecipient(
            $this->recipients,
            $supplierId,
            $insurerCode,
            $bulkNotification,
        );
        if ($recipient === null || !$recipient['is_active']) {
            throw new SubmissionChannelException(
                'zp_isds_recipient_missing',
                'Příjemce zdravotní pojišťovny v číselníku chybí nebo je vypnutý.',
                409,
            );
        }
        $actualBoxId = strtolower(trim((string) ($recipient['isds_box_id'] ?? '')));
        if ($actualBoxId === '') {
            throw new SubmissionChannelException(
                'zp_isds_recipient_undocumented',
                'Příjemce zdravotní pojišťovny nemá vyplněné ID datové schránky.',
                409,
            );
        }

        return $recipient;
    }

    private function assertNoDuplicateBulkLines(int $supplierId, string $environment, int $submissionId, string $scope): void
    {
        try {
            $lines = $this->bulkHistory->linesAt(
                $supplierId,
                $this->submissions->findOutboundXmlArtifactId($supplierId, $environment, $submissionId),
            );
            $prior = array_values(array_filter(
                $this->bulkHistory->read($supplierId, $environment, $scope),
                static fn (array $row): bool => $row['id'] !== $submissionId,
            ));
        } catch (HealthNotificationException | \DomainException | \UnexpectedValueException) {
            throw new SubmissionChannelException(
                'health_submission_artifact_invalid',
                'Uložené věty HOZ nelze bezpečně porovnat s historií podání.',
                409,
            );
        }
        $used = array_fill_keys(array_map(
            HealthBulkNotificationHistory::lineKey(...),
            HealthBulkNotificationHistory::deliveredLines($prior),
        ), true);
        foreach ($prior as $document) {
            if ($document['status'] !== 'ready' || !$document['dispatch_active']) {
                continue;
            }
            foreach ($document['lines'] as $line) {
                $used[HealthBulkNotificationHistory::lineKey($line)] = true;
            }
        }
        foreach ($lines as $line) {
            if (isset($used[HealthBulkNotificationHistory::lineKey($line)])) {
                throw new SubmissionChannelException(
                    'health_submission_duplicate_duty',
                    'Některá událost už odešla nebo je v jiné odchozí zprávě. Obnovte seznam a sestavte HOZ ze zbývajících událostí.',
                    409,
                );
            }
        }
    }

    /** @return array{HealthInsurerIsdsAttachmentFormat,string,int} */
    private function frozenAttachment(
        int $supplierId,
        string $environment,
        int $submissionId,
    ): array {
        /** @var list<array{0:HealthInsurerIsdsAttachmentFormat,1:string}> $candidates */
        $candidates = [
            [HealthInsurerIsdsAttachmentFormat::Xml, 'outbound_xml'],
            [HealthInsurerIsdsAttachmentFormat::TextPdf, 'outbound_pdf'],
        ];
        /** @var list<array{0:HealthInsurerIsdsAttachmentFormat,1:string,2:int}> $frozen */
        $frozen = [];
        foreach ($candidates as [$format, $artifactKind]) {
            $artifactId = $this->submissions->findOutboundArtifactIdByCatalogVersion(
                $supplierId,
                $environment,
                $submissionId,
                $artifactKind,
                HealthInsuranceSubmissionService::isdsAttachmentCatalogVersion(
                    $format,
                ),
            );
            if ($artifactId !== null) {
                $frozen[] = [$format, $artifactKind, $artifactId];
            }
        }
        if (count($frozen) === 1) {
            return $frozen[0];
        }
        if (count($frozen) > 1) {
            throw new SubmissionChannelException(
                'health_submission_attachment_ambiguous',
                'Připravené podání má více zmrazených formátů přílohy ISDS.',
                409,
            );
        }

        throw new SubmissionChannelException(
            'health_submission_attachment_unfrozen',
            'Připravené podání nemá zmrazený doložený formát přílohy ISDS.',
            409,
        );
    }

    /**
     * Jde přehled odeslat bez ručního opisování do datové schránky, a pokud
     * jen po potvrzení, KDO ho potvrzuje? Viz {@see IsdsTransportAvailabilityResolver}.
     *
     * @return array{automatic:bool,channel:string,reason:?string}
     */
    private function transportAvailability(int $supplierId, string $environment, ?int $userId = null): array
    {
        return $this->transportAvailability !== null
            ? $this->transportAvailability->resolve($supplierId, $environment, $userId)
            : [
                'automatic' => false,
                'channel' => 'manual_upload',
                'reason' => 'isds_transport_unavailable',
            ];
    }

}
