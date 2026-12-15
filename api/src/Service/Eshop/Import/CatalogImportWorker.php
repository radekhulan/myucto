<?php

declare(strict_types=1);

namespace MyInvoice\Service\Eshop\Import;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\CatalogJobItemRepository;
use MyInvoice\Service\Eshop\CatalogJobService;
use MyInvoice\Service\Eshop\EshopException;
use MyInvoice\Service\Eshop\Pricing\PricingInputException;

final class CatalogImportWorker
{
    public function __construct(
        private readonly Connection $db,
        private readonly CatalogJobService $jobs,
        private readonly CatalogJobItemRepository $items,
        private readonly CatalogImportSourceStore $sources,
        private readonly CatalogImportReader $reader,
        private readonly CatalogImportWriter $writer,
        private readonly CatalogMediaImportService $mediaImports,
    ) {}

    public function tickKind(int $supplierId, string $kind, int $maxBatches = 10): ?array
    {
        if (!in_array($kind, [CatalogImportService::STAGE_KIND, CatalogImportService::APPLY_KIND], true)) {
            throw new \InvalidArgumentException('import_kind_invalid');
        }
        $job = $this->jobs->claim($supplierId, $kind);
        if ($job === null) {
            return null;
        }
        $token = $job['lease_token'];
        try {
            $rows = null;
            $header = [];
            if ($kind === CatalogImportService::STAGE_KIND) {
                $source = $this->sources->get($supplierId, $job['input']['source_id']);
                $header = $job['report']['header'] ?? [];
                $resume = $job['checkpoint'] > 0 && $header !== [];
                $rows = $this->reader->rows($this->sources->path($supplierId, $source['id']), $source['format'],
                    $job['input']['profile']['reader'], $resume ? $job['checkpoint'] + 1 : 0);
                if (!$resume) {
                    if (!$rows->valid()) {
                        throw new \InvalidArgumentException('import_file_empty');
                    }
                    $header = $rows->current();
                    $rows->next();
                    while ($rows->valid() && $rows->key() <= $job['checkpoint'] + 1) {
                        $rows->next();
                    }
                }
            }
            for ($batch = 0; $batch < max(1, min(10, $maxBatches)); $batch++) {
                $job = $this->jobs->batch($supplierId, $job['id'], $token,
                    fn (array $current): array => $kind === CatalogImportService::STAGE_KIND
                        ? $this->stage($supplierId, $current, $header, $rows)
                        : $this->apply($supplierId, $current));
                if ($job['status'] !== 'running') {
                    return $job;
                }
            }
            $this->jobs->release($supplierId, $job['id'], $token);
            return $this->jobs->find($supplierId, $job['id']);
        } catch (\Throwable $e) {
            $this->jobs->fail($supplierId, $job['id'], $token, 'catalog_import_failed');
            throw $e;
        }
    }

    private function stage(int $supplierId, array $job, array $header, \Generator $rows): array
    {
        $checkpoint = $job['checkpoint'];
        $profile = $job['input']['profile'];
        $batch = [];
        for ($i = 0; $i < 100 && $rows->valid(); $i++, $rows->next()) {
            $batch[$rows->key()] = $rows->current();
        }
        $this->writer->resetCache();
        $eanIndex = $this->eanIndex($supplierId, $profile, $header, $batch);
        foreach ($batch as $sourceRow => $raw) {
            $checkpoint = $sourceRow - 1;
            $before = null;
            $after = null;
            $values = [];
            $media = [];
            $productChanged = false;
            $identity = null;
            $error = null;
            $errorDetails = [];
            $status = 'failed';
            $redactedRaw = $this->redactMediaCell($profile, $header, $raw);
            try {
                $values = CatalogImportProfile::map($profile, $header, $raw);
                $mediaUrls = is_array($values['media_urls'] ?? null) ? $values['media_urls'] : [];
                unset($values['media_urls']);
                $media = $this->mediaImports->sealUrls($supplierId, $job['id'], $checkpoint, $mediaUrls);
                $identity = $profile['identity'] === 'sku' ? $values['sku'] : hash('sha256', (string) $values[$profile['identity']]);
                $existing = $this->writer->identify($supplierId, $profile, $values, $eanIndex);
                if ($existing === null && $profile['mode'] === 'update') {
                    // Režim jen aktualizace: neznámá karta není chyba, jen se nezakládá.
                    $status = 'skipped';
                } else {
                    $before = $existing === null ? null : $this->writer->state($supplierId, (int) $existing['id'], CatalogImportWriter::displayNames($profile));
                    $after = $this->trial($supplierId, $profile, $values, $before);
                    $productChanged = $before === null
                        || $this->writer->comparable($before, $after['import_refs'] ?? []) !== $this->writer->comparable($after);
                    $status = $media === [] && !$productChanged ? 'unchanged' : 'ready';
                }
            } catch (CatalogMediaFetchException $e) {
                $error = $e->errorCode;
            } catch (EshopException $e) {
                $error = $e->errorCode;
                $errorDetails = $e->details;
            } catch (PricingInputException $e) {
                $error = $e->errorCode;
            } catch (\InvalidArgumentException $e) {
                $error = preg_match('/^[a-z0-9_]{1,100}$/D', $e->getMessage()) ? $e->getMessage() : 'import_validation_failed';
            } catch (\PDOException $e) {
                // Odvolaná transakce (1020/1213) není vada řádku: celá dávka je pryč.
                if (TransactionFailure::aborted($e)) {
                    throw $e;
                }
                $error = 'import_database_validation_failed';
            }
            $input = ['raw' => $redactedRaw, 'values' => $values, 'identity' => $identity,
                'media' => $media, 'product_changed' => $productChanged];
            if ($errorDetails !== []) {
                // Podrobnosti chyby (které karty, který výrobce či parametr) pro odkaz v náhledu.
                $input['error_details'] = $errorDetails;
            }
            $this->items->append($supplierId, $job['id'], [['ordinal' => $checkpoint,
                'source_row' => $sourceRow, 'stock_item_id' => $before['id'] ?? null,
                'expected_version' => $before['row_version'] ?? null, 'input' => $input]]);
            $this->items->finish($supplierId, $job['id'], $checkpoint, $status, $before, $after, $error);
        }
        $done = !$rows->valid();
        if ($done) {
            $pdo = $this->db->pdo();
            $pdo->prepare("UPDATE catalog_job_items target JOIN (
                SELECT ordinal, COUNT(*) OVER (PARTITION BY JSON_UNQUOTE(JSON_EXTRACT(input_json, '$.identity')) COLLATE utf8mb4_unicode_ci) AS copies
                FROM catalog_job_items WHERE supplier_id = ? AND job_id = ?
                    AND JSON_TYPE(JSON_EXTRACT(input_json, '$.identity')) = 'STRING'
            ) duplicates ON duplicates.ordinal = target.ordinal
                SET target.status = 'failed', target.error_code = 'import_duplicate_identity'
                WHERE target.supplier_id = ? AND target.job_id = ? AND duplicates.copies > 1")
                ->execute([$supplierId, $job['id'], $supplierId, $job['id']]);
            $pdo->prepare('UPDATE catalog_jobs SET total = ? WHERE supplier_id = ? AND id = ?')->execute([$checkpoint, $supplierId, $job['id']]);
        }
        return ['checkpoint' => $checkpoint, 'done' => $done,
            'report' => ['processed' => $checkpoint, 'stage' => 'validation', 'header' => $header, 'counts' => $this->items->counts($supplierId, $job['id'])]];
    }

    private function trial(int $supplierId, array $profile, array $values, ?array $before): array
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SAVEPOINT catalog_import_trial');
        try {
            return $this->writer->write($supplierId, $profile, $values, $before['id'] ?? null, $before['row_version'] ?? null);
        } catch (\Throwable $e) {
            // Odvolaná transakce savepoint nemá; ROLLBACK TO ve finally by ji přemaskoval.
            TransactionFailure::rollbackIfAborted($pdo, $e);
            throw $e;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT catalog_import_trial');
                $pdo->exec('RELEASE SAVEPOINT catalog_import_trial');
            }
        }
    }

    private function apply(int $supplierId, array $job): array
    {
        $batch = $this->items->batch($supplierId, $job['id'], $job['checkpoint'], 100);
        $this->writer->resetCache();
        foreach ($batch as $item) {
            if ($item['status'] !== 'pending') {
                continue;
            }
            $pdo = $this->db->pdo();
            $pdo->exec('SAVEPOINT catalog_import_apply');
            try {
                $refs = is_array($item['after']['import_refs'] ?? null) ? $item['after']['import_refs'] : [];
                if (($item['input']['product_changed'] ?? true) === false && $item['stock_item_id'] !== null) {
                    $after = $this->writer->state($supplierId, $item['stock_item_id'], CatalogImportWriter::displayNames($job['input']['profile']));
                    if ((int) $after['row_version'] !== (int) $item['expected_version']) {
                        throw new EshopException('version_conflict', 'Karta se od náhledu změnila.', 409);
                    }
                } else {
                    $after = $this->writer->write($supplierId, $job['input']['profile'], $item['input']['values'], $item['stock_item_id'], $item['expected_version']);
                }
                if ($this->writer->comparable($after, $refs) !== $this->writer->comparable($item['after'])) {
                    throw new EshopException('import_input_changed', 'Výsledek již neodpovídá náhledu. Vytvořte nový náhled.', 409);
                }
                $this->items->finish($supplierId, $job['id'], $item['ordinal'], 'applied', $item['before'], $after);
            } catch (\Throwable $e) {
                if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                    throw $e;
                }
                $pdo->exec('ROLLBACK TO SAVEPOINT catalog_import_apply');
                $code = $e instanceof EshopException || $e instanceof PricingInputException ? $e->errorCode : 'import_write_failed';
                $this->items->finish($supplierId, $job['id'], $item['ordinal'], in_array($code, ['version_conflict', 'import_input_changed', 'import_model_conflict'], true) ? 'conflict' : 'failed', $item['before'], $item['after'], $code);
            } finally {
                if ($pdo->inTransaction()) {
                    $pdo->exec('RELEASE SAVEPOINT catalog_import_apply');
                }
            }
        }
        $checkpoint = $batch === [] ? $job['checkpoint'] : end($batch)['ordinal'];
        $done = $checkpoint === $job['total'];
        $mediaJobId = $done ? $this->mediaImports->enqueueFromApply($supplierId, $job) : null;
        return ['checkpoint' => $checkpoint, 'done' => $done,
            'report' => ['processed' => $checkpoint, 'counts' => $this->items->counts($supplierId, $job['id']),
                'media_job_id' => $mediaJobId]];
    }

    /**
     * Karty podle EANu pro celou dávku jedním dotazem; řádek s neplatnou hodnotou se přeskočí
     * (chybu ohlásí jeho vlastní zpracování).
     *
     * @param array<int,array<int,string>> $batch
     */
    private function eanIndex(int $supplierId, array $profile, array $header, array $batch): ?array
    {
        if ($profile['identity'] !== 'ean' || $batch === []) {
            return null;
        }
        $eans = [];
        foreach ($batch as $raw) {
            try {
                $eans[] = (string) (CatalogImportProfile::map($profile, $header, $raw)['ean'] ?? '');
            } catch (\InvalidArgumentException) {
                continue;
            }
        }
        return $this->writer->eanIndex($supplierId, $eans);
    }

    private function redactMediaCell(array $profile, array $header, array $raw): array
    {
        $label = $profile['mapping']['media_urls'] ?? null;
        if (!is_string($label)) {
            return $raw;
        }
        foreach ($header as $index => $candidate) {
            if (trim((string) $candidate) === trim($label) && array_key_exists($index, $raw)) {
                $raw[$index] = '[media_urls:redacted]';
            }
        }
        return $raw;
    }
}
