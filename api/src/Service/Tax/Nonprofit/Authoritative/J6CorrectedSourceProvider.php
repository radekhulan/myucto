<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotHasher;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotCursor;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotHeaderV2;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\SnapshotPageV2;

/**
 * Uložené podklady upravené pro {@see J6CorrectedCalculation}: opravy bez příznaku nedaňového účtu nebo dokladu a ke každé
 * přesunuté opravě pomocný náklad stejné výše. Ten je celý neuznaný, takže výsledek ani roční test nemění.
 */
final class J6CorrectedSourceProvider implements J6AuthoritativeSourceProvider
{
    private ?string $inputHash = null;

    public function __construct(private readonly J6AuthoritativeSourceProvider $stored, private readonly J6Correction $correction) {}

    public function context(): J6ReadContext { return $this->stored->context(); }

    public function header(): SnapshotHeaderV2 { return $this->stored->header(); }

    /** Otisk upravených podkladů; platí po přečtení všech stránek. */
    public function inputHash(): string { return $this->inputHash ?? throw new \LogicException('J6 corrected sources were not read.'); }

    public function pages(?SnapshotCursor $after = null, int $limit = 500): iterable
    {
        $hasher = new NonprofitTaxSnapshotHasher();
        $content = $hasher->startContent();
        $rows = $findings = 0;
        foreach ($this->changed($after, $limit) as $page) {
            $hasher->updateContent($content, $page->rows, $page->findings);
            $rows += count($page->rows);
            $findings += count($page->findings);
            yield $page;
        }
        $header = $this->header();
        $this->inputHash = $hasher->contentInput($header, $hasher->header($header), $hasher->finishContent($content), $rows, $findings);
    }

    public function fundingReferencePages(int $limit = 500): iterable { yield from $this->stored->fundingReferencePages($limit); }

    public function fundingHistoryPages(int $limit = 500): iterable { yield from $this->stored->fundingHistoryPages($limit); }

    /** @return iterable<SnapshotPageV2> */
    private function changed(?SnapshotCursor $after, int $limit): iterable
    {
        $hosts = [];
        foreach ($this->stored->pages($after, $limit) as $page) {
            $rows = $page->rows;
            foreach ($rows as &$row) {
                if (isset($this->correction->allowed[$row['id']])) $row['mandatory_non_deductible'] = false;
                if (isset($this->correction->moved[$row['id']])) $hosts[] = ['id' => J6Correction::host($row['id']), 'amount_cents' => -$row['amount_cents']] + $row;
            }
            unset($row);
            yield new SnapshotPageV2($rows, $page->findings, $page->firstCursor, $page->lastCursor, $page->nextCursor, $page->scannedCount);
        }
        foreach (array_chunk($hosts, $limit) as $rows) yield new SnapshotPageV2($rows, [], null, null, null, count($rows));
    }
}
