<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Anonymization\Streaming\CanonicalJsonProfile;
use MyInvoice\Service\Anonymization\Streaming\CanonicalJsonSpool;
use MyInvoice\Service\Tax\Nonprofit\J6InterestMismatch;
use MyInvoice\Service\Tax\Nonprofit\J6UnfundedCorrections;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Náhled výpočtu v dočasné cache. Vedle stránek, které tvoří otisk náhledu (`root_hashes`) a potvrzení,
 * ukládá souhrn ročního testu činností (stránky `activity`) z projekce kalkulátoru pro pracovní plochu:
 * ten do otisků, počtů ani potvrzení nevstupuje, je jen k zobrazení (#402 bod 5).
 */
final class J6PreviewSpoolSink implements J6CalculationSink, J6LegacyProjectionSink, J6FundingNoticeSink
{
    public const string ACTIVITY_SCHEMA = 'nonprofit-j6-preview-activity.v1';

    private readonly string $token;
    private readonly string $work;
    private ?J6CalculationHeader $header = null;
    private array $roots = [];
    private array $counts = [];
    private array $chunks = [];
    private int $activityPages = 0;
    private bool $closed = false;
    private readonly J6InterestMismatch $interest;
    public readonly J6UnfundedCorrections $unfunded;
    /** @var array<string,true> náklady vazeb financování */
    private array $fundedCosts = [];
    /** @var array<string,array<string,mixed>> upozornění výpočtu ({@see J6FundingNoticeSink}) podle kódu a účtu nákladu */
    private array $notices = [];

    public function __construct(
        private readonly J6PreviewCache $cache,
        CanonicalJsonSpool $canonical,
        private readonly J6PreviewIdentity $identity,
        private readonly int $createdAt,
    ) {
        $this->canonical = $canonical;
        $this->interest = new J6InterestMismatch();
        $this->unfunded = new J6UnfundedCorrections();
        $this->hasher = new J6CalculationPageHasher($canonical);
        $this->evidenceHasher = new J6SourceEvidencePageHasher($canonical);
        $this->token = bin2hex(random_bytes(32));
        $this->work = $cache->base() . DIRECTORY_SEPARATOR . 'work-' . $this->token;
        $cache->assertChild($cache->base(), $this->work, false);
        if (!mkdir($this->work, 0700)) throw new \RuntimeException('J6 preview workspace cannot be created.');
        $this->write('.j6-preview-owner', ['token' => $this->token, 'created_at' => $createdAt]);
    }

    private readonly CanonicalJsonSpool $canonical;
    private readonly J6CalculationPageHasher $hasher;
    private readonly J6SourceEvidencePageHasher $evidenceHasher;

    public function begin(J6CalculationHeader $header): void
    {
        if ($this->header !== null || $this->closed) throw new \LogicException('J6 preview sink was already started.');
        if ($header->supplierId !== $this->identity->supplierId || $header->periodId !== $this->identity->periodId
            || !hash_equals((string) ($header->decisionHeader['source_input_hash'] ?? ''), $this->identity->inputHash)
            || ($header->decisionHeader['draft_id'] ?? null) !== $this->identity->draftId
            || ($header->decisionHeader['draft_revision'] ?? null) !== $this->identity->draftRevision) {
            throw new \UnexpectedValueException('J6 preview identity does not match calculation.');
        }
        $this->header = $header;
        foreach (['decision', 'result', 'coverage', 'usage', 'funding_reference', 'funding_history'] as $kind) {
            $this->roots[$kind] = $this->evidence($kind)
                ? $this->evidenceHasher->startRoot($header, $kind) : $this->hasher->startRoot($header, $kind);
            $this->counts[$kind] = 0;
            $this->chunks[$kind] = 0;
        }
    }

    public function appendDecisionPage(array $rows): void
    {
        $this->append('decision', $rows);
        foreach ($rows as $row) {
            if (is_string($row['cost_id'] ?? null)) {
                $this->fundedCosts[$row['cost_id']] = true;
                $this->unfunded->link($row['cost_id'], (int) ($row['payload']['amount_cents'] ?? 0));
            } elseif (($row['record_kind'] ?? null) === 'funding_member' && $row['pool_kind'] === 'expense') {
                $this->unfunded->member($row['anchor'], $row['member_id']);
            }
        }
    }

    /** @return list<string> náklady vazeb financování, pro upozornění náhledu */
    public function fundedCosts(): array
    {
        return array_map(strval(...), array_keys($this->fundedCosts));
    }

    /** Upozornění `funding_zero_overlap`: nejvýš {@see J6InterestMismatch::MAX_ROWS} vazeb na účet, počet a součet čerpání za všechny. */
    public function noteZeroOverlaps(iterable $rows): void
    {
        $this->notice('funding_zero_overlap', $rows, J6InterestMismatch::MAX_ROWS);
    }

    /** Upozornění `funding_correction_beside_capital` se všemi řádky: uživatel je před potvrzením projde. */
    public function noteCorrectionsBesideCapital(iterable $rows): void
    {
        $this->notice('funding_correction_beside_capital', $rows, PHP_INT_MAX);
    }

    private function notice(string $code, iterable $rows, int $limit): void
    {
        foreach ($rows as $row) {
            $account = $row['account_code'];
            unset($row['account_code']);
            $warning = &$this->notices[$code . ' ' . $account];
            $warning ??= ['code' => $code, 'account_code' => $account, 'count' => 0, 'amount_cents' => 0, 'rows' => []];
            ++$warning['count'];
            $warning['amount_cents'] += $row['amount_cents'];
            if (count($warning['rows']) < $limit) $warning['rows'][] = $row;
            unset($warning);
        }
        ksort($this->notices, SORT_STRING);
    }

    public function appendResultPage(array $rows): void
    {
        $this->append('result', $rows);
        $this->interest->add($rows);
        $this->unfunded->add($rows);
    }
    public function appendCoveragePage(array $rows): void { $this->append('coverage', $rows); }
    public function appendFundingUsagePage(array $rows): void { $this->append('usage', $rows); }
    public function appendFundingReferencePage(array $rows): void { $this->append('funding_reference', $rows); }
    public function appendFundingHistoryPage(array $rows): void { $this->append('funding_history', $rows); }

    /** Skupiny ročního testu činností (druh činnosti × kohorta) tak, jak je kalkulátor vyhodnotil. */
    public function appendLegacyActivityPage(array $rows): void
    {
        $this->requireOpen();
        if ($rows === []) return;
        if (count($rows) > 500 || !array_is_list($rows)) throw new \InvalidArgumentException('J6 preview activity page is invalid.');
        $payload = ['schema' => self::ACTIVITY_SCHEMA, 'kind' => 'activity', 'ordinal' => $this->activityPages, 'rows' => $rows];
        $canonical = $this->canonical->canonicalize([NonprofitTaxRules::canonicalJson($payload)], CanonicalJsonProfile::NONPROFIT);
        $this->write(sprintf('activity-%08d.json', $this->activityPages), ['payload' => $payload,
            'descriptor' => ['ordinal' => $this->activityPages, 'chunk_hash' => $canonical->sha256, 'row_count' => count($rows)]]);
        ++$this->activityPages;
    }

    /** Externí úpravy fondů náhled nezobrazuje; jsou ve stránkách výsledku. */
    public function appendLegacyExternalAdjustmentPage(array $rows): void { $this->requireOpen(); }

    public function complete(array $summary): J6CalculationReceipt
    {
        $header = $this->requireOpen();
        try {
            $sourceCount = $summary['source_row_count'] ?? null;
            if (!is_int($sourceCount) || ($summary['decision_record_count'] ?? null) !== $this->counts['decision'] || $sourceCount !== $this->counts['result']
                || $sourceCount !== $this->counts['coverage'] || ($summary['funding_usage_count'] ?? null) !== $this->counts['usage']) {
                throw new \UnexpectedValueException('J6 preview rows do not reconcile.');
            }
            $roots = $evidenceRoots = [];
            foreach (['decision', 'result', 'coverage', 'usage'] as $kind) {
                $roots[$kind] = $this->hasher->finishRoot($this->roots[$kind], $this->chunks[$kind], $this->counts[$kind]);
            }
            foreach (['funding_reference', 'funding_history'] as $kind) {
                $evidenceRoots[$kind] = $this->evidenceHasher->finishRoot($this->roots[$kind], $this->chunks[$kind], $this->counts[$kind]);
            }
            $metadata = [
                'schema' => 'nonprofit-j6-preview.v1',
                'token' => $this->token,
                'identity' => $this->identity->toArray(),
                'header' => $header->toArray(),
                'created_at' => $this->createdAt,
                'expires_at' => $this->createdAt + J6PreviewCache::TTL_SECONDS,
                'root_hashes' => $roots,
                'evidence_root_hashes' => $evidenceRoots,
                'counts' => $this->counts,
                'pages' => $this->chunks,
                'summary' => $summary,
            ];
            $this->write('metadata.json', $metadata);
            $receipt = new J6CalculationReceipt($header, [], $roots,
                array_intersect_key($this->counts, array_flip(['decision', 'result', 'coverage', 'usage'])), $summary, $this->token,
                [], $evidenceRoots, array_intersect_key($this->counts, array_flip(['funding_reference', 'funding_history'])), [...$this->interest->warnings(), ...array_values($this->notices)]);
            $target = $this->cache->previewPath($this->token, false);
            if (!rename($this->work, $target)) throw new \RuntimeException('J6 preview cannot be published.');
            $this->closed = true;
            try { $this->enforceRetention(); } catch (\Throwable) {}
            return $receipt;
        } catch (\Throwable $failure) {
            $this->abort();
            throw $failure;
        }
    }

    public function abort(): void
    {
        if ($this->closed) return;
        if (is_dir($this->work)) $this->cache->removeOwnedDirectory($this->work);
        $this->closed = true;
    }

    public function __destruct()
    {
        if (!$this->closed) {
            try { $this->abort(); } catch (\Throwable) {}
        }
    }

    private function append(string $kind, array $rows): void
    {
        $this->requireOpen();
        if ($rows === []) return;
        $evidence = $this->evidence($kind);
        $chunk = $evidence ? $this->evidenceHasher->page($kind, $this->chunks[$kind], $rows)
            : $this->hasher->page($kind, $this->chunks[$kind], $rows);
        $this->write(sprintf('%s-%08d.json', $kind, $this->chunks[$kind]), $chunk);
        if ($evidence) $this->evidenceHasher->updateRoot($this->roots[$kind], $chunk['descriptor']);
        else $this->hasher->updateRoot($this->roots[$kind], $chunk['descriptor']);
        $this->counts[$kind] += $chunk['descriptor']['row_count'];
        ++$this->chunks[$kind];
    }

    private function write(string $name, array $payload): void
    {
        if (preg_match('/^(?:\.j6-preview-owner|metadata\.json|(?:decision|result|coverage|usage|funding_reference|funding_history|activity)-[0-9]{8}\.json)$/D', $name) !== 1) {
            throw new \InvalidArgumentException('J6 preview filename is invalid.');
        }
        $path = $this->work . DIRECTORY_SEPARATOR . $name;
        $part = $path . '.part';
        $this->cache->assertChild($this->work, $path, false);
        $this->cache->assertChild($this->work, $part, false);
        $bytes = NonprofitTaxRules::canonicalJson($payload);
        $handle = fopen($part, 'x+b');
        if (!is_resource($handle)) throw new \RuntimeException('J6 preview file cannot be opened.');
        try {
            if (fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle)) throw new \RuntimeException('J6 preview file write was incomplete.');
        } finally {
            fclose($handle);
        }
        if (!rename($part, $path)) throw new \RuntimeException('J6 preview file cannot be published.');
    }

    private function enforceRetention(): void
    {
        $matches = [];
        foreach (new \DirectoryIterator($this->cache->base()) as $entry) {
            if ($entry->isDot() || !$entry->isDir() || preg_match('/^preview-[a-f0-9]{64}$/D', $entry->getFilename()) !== 1) continue;
            try {
                $meta = $this->cache->metadata($entry->getPathname());
                if (($meta['identity']['actor_id'] ?? null) === $this->identity->actorId
                    && ($meta['identity']['supplier_id'] ?? null) === $this->identity->supplierId
                    && ($meta['identity']['period_id'] ?? null) === $this->identity->periodId) {
                    $matches[] = ['path' => $entry->getPathname(), 'created_at' => (int) ($meta['created_at'] ?? 0),
                        'token' => (string) ($meta['token'] ?? '')];
                }
            } catch (\Throwable) {}
        }
        usort($matches, static fn (array $a, array $b): int => ($b['created_at'] <=> $a['created_at']) ?: strcmp($b['token'], $a['token']));
        foreach (array_slice($matches, J6PreviewCache::MAX_PER_SCOPE) as $stale) $this->cache->removeOwnedDirectory($stale['path']);
    }

    private function requireOpen(): J6CalculationHeader
    {
        if ($this->header === null || $this->closed) throw new \LogicException('J6 preview sink is not open.');
        return $this->header;
    }

    private function evidence(string $kind): bool
    {
        return in_array($kind, ['funding_reference', 'funding_history'], true);
    }
}
