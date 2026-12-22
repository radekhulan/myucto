<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionException;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionUploadService;

final class CloudInboxWorker
{
    private const MAX_BYTES = 25 * 1024 * 1024;
    private const FORMATS = ['pdf', 'isdoc', 'isdocx', 'xml', 'jpg', 'jpeg', 'png'];

    public function __construct(
        private readonly CloudInboxJournal $journal,
        private readonly PurchaseInvoiceSubmissionUploadService $upload,
        private readonly DocumentStorage $storage,
        private readonly ?CloudInboxDistribution $distribution = null,
    ) {}

    /**
     * @param int|null $distributeUserId uživatel, který zapnul rozdělování do firem
     *        podle odběratele ({@see CloudInboxDistribution}); NULL = vše do firmy disku
     */
    public function run(CloudInboxSource $source, CloudInboxClient $client, ?int $distributeUserId = null): array
    {
        $result = ['received' => 0, 'duplicates' => 0, 'archived' => 0, 'rejected' => 0, 'changed' => 0, 'distributed' => 0, 'errors' => []];
        $scope = $this->distribution?->scope($source->supplierId, $distributeUserId);
        $client->verifyFolders(false);
        if ($source->archiveId !== null) $this->archive($source, $client, $result);

        $deadline = microtime(true) + 75;
        foreach ($client->itemPages() as $items) {
            if (microtime(true) > $deadline) break;
            $known = $this->journal->knownItems($source, $items);
            foreach ($items as $item) {
                if ($result['received'] + $result['duplicates'] + $result['rejected'] >= 30 || microtime(true) > $deadline) break 2;
                $key = $item->id . ':' . $item->revisionKey();
                if (isset($known[$key])) continue;
                $known[$key] = true;
                if ($source->importSince !== null) {
                    $created = strtotime($item->createdAt);
                    if ($created === false || $created < $source->importSince->getTimestamp()) continue;
                }

                try {
                    $outcome = $this->receive($source, $client, $item, $scope, $result);
                    ++$result[$outcome];
                } catch (CloudInboxRemoteException $e) {
                    $result['errors'][] = $e->errorCode;
                    if (!in_array($e->errorCode, ['content_changed', 'remote_http_403', 'remote_http_404', 'remote_http_412'], true)) break 2;
                }
            }
        }

        return $result;
    }

    /**
     * @param list<int>|null $scope firmy rozdělování (firma disku první), NULL = nerozděluje
     * @param array<string,mixed> $result MĚNÍ SE: počítadlo `distributed`
     */
    private function receive(CloudInboxSource $source, CloudInboxClient $client, CloudInboxItem $item, ?array $scope, array &$result): string
    {
        $extension = strtolower(pathinfo($item->name, PATHINFO_EXTENSION));
        if ($item->size < 1 || $item->size > self::MAX_BYTES || !in_array($extension, self::FORMATS, true)) {
            $this->journal->record($source, $item, null, 'unsupported_file');

            return 'rejected';
        }
        $target = $source->supplierId;
        $addressee = null;
        try {
            $bytes = $client->download($item, self::MAX_BYTES);
            if ($scope !== null && $this->distribution !== null) {
                $addressee = $this->distribution->addressee($bytes, $extension, $scope);
                $target = $addressee['supplier_id'] ?? $source->supplierId;
            }
            $submitted = $this->upload->submitBytes($bytes, $item->name, $target, null, 'cloud', deliveryRef: $source->key . ':' . $item->id . ':' . $item->revisionKey());
        } catch (PurchaseInvoiceSubmissionException $e) {
            if ($e->httpStatus >= 500) throw $e;
            $this->journal->record($source, $item, null, $e->errorCode);

            return 'rejected';
        }
        $submissionId = (int) $submitted['submission']['id'];
        if ($addressee !== null && empty($submitted['duplicate'])) {
            $this->distribution?->rememberBuyer($submissionId, $target, $addressee);
        }
        $this->journal->record($source, $item, $submissionId, null, $target);
        if ($target !== $source->supplierId) ++$result['distributed'];

        return $submitted['duplicate'] ? 'duplicates' : 'received';
    }

    private function archive(CloudInboxSource $source, CloudInboxClient $client, array &$result): void
    {
        $ready = $this->journal->readyToArchive($source);
        if ($ready === []) return;
        try {
            $client->verifyFolders();
        } catch (CloudInboxRemoteException $e) {
            $result['errors'][] = $e->errorCode;
            return;
        }

        $deadline = microtime(true) + 75;
        foreach ($ready as $record) {
            if (microtime(true) > $deadline) break;
            $id = $record['item_id'];
            $revision = $record['revision_key'];
            try {
                $item = $client->get($id);
                if ($item === null) throw new CloudInboxRemoteException('archive_source_missing');
                if ($item->revisionKey() !== $revision || !in_array($item->parentId, [$source->folderId, $source->archiveId], true)) {
                    $this->journal->archiveResult($source, $id, $revision, 'changed');
                    ++$result['changed'];
                    continue;
                }

                $path = $this->storage->pathFor((int) $record['document_supplier_id'], $record['document_sha256'], $record['filename']);
                $hash = is_readable($path) ? @hash_file('sha256', $path) : false;
                if (!is_string($hash) || !hash_equals($record['document_sha256'], $hash)) {
                    throw new CloudInboxRemoteException('archive_local_original_missing');
                }
                if ($item->parentId === $source->folderId) $client->archive($item);
                $this->journal->archiveResult($source, $id, $revision, 'archived');
                ++$result['archived'];
            } catch (CloudInboxRemoteException $e) {
                $this->journal->archiveResult($source, $id, $revision, 'received', $e->errorCode);
                $result['errors'][] = $e->errorCode;
                if (in_array($e->httpStatus, [401, 403, 429, 503], true)) break;
            }
        }
    }
}
