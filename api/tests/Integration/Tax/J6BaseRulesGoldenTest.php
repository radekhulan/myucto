<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Upgrade rozepsaného J6: koncept zachycený před pravidly fondu zůstane platný, jen když čtečka podle pravidel
 * {@see J6SourceRules::BASE} vrátí hlavičku i stránky shodné s verzí před nimi (z nich je otisk podkladů konceptu).
 *
 * Fixtura `Fixtures/nonprofit-tax/j6-base-rules-golden.json` je výstup čtečky z `master` před pravidly fondu
 * (revize 347b66a81) nad stejnými syntetickými daty; id jsou nahrazena pořadím prvního výskytu (řádky a zápisy jedním číslováním napříč klíči).
 * Vygenerovat ji jde jen kódem z doby před pravidly fondu: tento test s `J6_GOLDEN_WRITE=<soubor>` a voláním čtečky
 * bez argumentu pravidel. Změna fixtury znamená, že se rozepsané koncepty po upgradu zneplatní.
 *
 * Data: otevření s 961, náklad a výnos s dimenzemi, přijetí na 911, zúčtování 648, vrácení, převod 931, storno celého
 * zápisu i jedné dvojice, stránky po třech kurzorech. Zjištění čtečky ani fakta modulů v datech nejsou (náklad bez
 * povinných dimenzí zaúčtovat nejde).
 */
final class J6BaseRulesGoldenTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const string FIXTURE = __DIR__ . '/../../Fixtures/nonprofit-tax/j6-base-rules-golden.json';

    public function testBaseRulesReaderMatchesSourcesCapturedBeforeFundRules(): void
    {
        $c = Bootstrap::buildContainer();
        $pdo = $c->get(Connection::class)->pdo();
        $pdo->beginTransaction();
        try {
            [$supplier, $period] = $this->dataset($c, $pdo);
            $actual = self::normalize($this->read($c->get(NonprofitTaxSnapshotBatchReader::class), $supplier, $period));
        } finally {
            $pdo->rollBack();
        }
        $json = json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $write = getenv('J6_GOLDEN_WRITE');
        if (is_string($write) && $write !== '') {
            file_put_contents($write, $json);
            self::markTestIncomplete('Fixtura zapsána do ' . $write);
        }
        self::assertGreaterThan(0, count($actual['rows']), 'Data musí dát řádky podkladů, jinak test nic neověřuje.');
        self::assertSame(file_get_contents(self::FIXTURE), $json, 'Podklady podle pravidel BASE se liší od verze před pravidly fondu.');
    }

    /** @return array{header:array<string,mixed>, pages:list<array<string,mixed>>} */
    private function read(NonprofitTaxSnapshotBatchReader $reader, int $supplier, int $period): array
    {
        $out = ['header' => $reader->header($supplier, $period, true, J6SourceRules::BASE)->data, 'pages' => []];
        $cursor = null;
        do {
            $page = $reader->page($supplier, $period, $cursor, 3, true, J6SourceRules::BASE);
            $out['pages'][] = ['rows' => $page->rows, 'findings' => $page->findings, 'first' => $page->firstCursor?->toArray(),
                'last' => $page->lastCursor?->toArray(), 'next' => $page->nextCursor?->toArray(), 'scanned' => $page->scannedCount];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        $out['rows'] = array_merge(...array_column($out['pages'], 'rows'));
        return $out;
    }

    /** @return array{0:int,1:int} */
    private function dataset($c, PDO $pdo): array
    {
        $actor = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $supplier = $this->createIsolatedSupplier($pdo, (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn());
        $pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$supplier]);
        $period = $c->get(AccountingPeriodRepository::class)->create($supplier, 2025, '2025-01-01', '2025-12-31');
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2025-01-01','cz_504')")->execute([$supplier]);
        $axes = $c->get(SystemDimensionCatalog::class)->ensureForFramework($supplier, '2025-01-01');
        $pdo->prepare("INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,'SPORT','Syntetická činnost')")->execute([$axes['activity_kind']['id'], $supplier]);
        $dims = [$axes['activity']['id'] => $axes['activity']['values']['main'], $axes['activity_kind']['id'] => (int) $pdo->lastInsertId(),
            $axes['tax_regime']['id'] => $axes['tax_regime']['values']['subject']];
        $explicit = ['dimensions' => $dims, 'dimension_origins' => array_fill_keys(array_keys($dims), ['origin' => 'explicit', 'ref' => null])];
        foreach (['221' => 'asset', '518' => 'expense', '602' => 'revenue', '648' => 'revenue', '911' => 'equity', '931' => 'equity', '961' => 'equity'] as $code => $type) {
            $pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')->execute([$supplier, $code, 'Syntetický účet ' . $code, $type]);
        }
        $posting = $c->get(PostingService::class);
        $post = fn (string $date, array $lines, string $type = 'manual'): int => $posting->postDocument($supplier, $type, null, $lines,
            ['entry_date' => $date, 'description' => 'Syntetický zápis', 'posted' => true, 'posted_by' => $actor]);
        $post('2025-01-01', [['account_code' => '221', 'side' => 'debit', 'amount' => '700.00'], ['account_code' => '911', 'side' => 'credit', 'amount' => '400.00'],
            ['account_code' => '961', 'side' => 'credit', 'amount' => '300.00']], 'opening');
        $post('2025-02-01', [['account_code' => '518', 'side' => 'debit', 'amount' => '1000.00'] + $explicit, ['account_code' => '221', 'side' => 'credit', 'amount' => '1000.00']]);
        $post('2025-02-15', [['account_code' => '221', 'side' => 'debit', 'amount' => '500.00'], ['account_code' => '602', 'side' => 'credit', 'amount' => '500.00'] + $explicit]);
        $post('2025-03-01', [['account_code' => '221', 'side' => 'debit', 'amount' => '300.00'], ['account_code' => '911', 'side' => 'credit', 'amount' => '300.00']]);
        $post('2025-04-01', [['account_code' => '911', 'side' => 'debit', 'amount' => '200.00'], ['account_code' => '648', 'side' => 'credit', 'amount' => '200.00'] + $explicit]);
        $post('2025-05-01', [['account_code' => '911', 'side' => 'debit', 'amount' => '50.00'], ['account_code' => '221', 'side' => 'credit', 'amount' => '50.00']]);
        $post('2025-06-01', [['account_code' => '931', 'side' => 'debit', 'amount' => '40.00'], ['account_code' => '911', 'side' => 'credit', 'amount' => '40.00']]);
        $original = $post('2025-07-01', [['account_code' => '518', 'side' => 'debit', 'amount' => '120.00'] + $explicit, ['account_code' => '221', 'side' => 'credit', 'amount' => '120.00']]);
        $reversal = $post('2025-07-02', [['account_code' => '221', 'side' => 'debit', 'amount' => '120.00'], ['account_code' => '518', 'side' => 'credit', 'amount' => '120.00'] + $explicit]);
        $pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')->execute([$reversal, $supplier, $original]);
        // Storno jedné dvojice dvoudvojicového zápisu nákladů.
        $paired = $post('2025-08-01', [['account_code' => '518', 'side' => 'debit', 'amount' => '60.00'] + $explicit, ['account_code' => '221', 'side' => 'credit', 'amount' => '60.00'],
            ['account_code' => '518', 'side' => 'debit', 'amount' => '70.00'] + $explicit, ['account_code' => '221', 'side' => 'credit', 'amount' => '70.00']]);
        $pairReversal = $post('2025-08-02', [['account_code' => '221', 'side' => 'debit', 'amount' => '60.00'], ['account_code' => '518', 'side' => 'credit', 'amount' => '60.00'] + $explicit]);
        $pdo->prepare('UPDATE journal_entry_lines SET pair_no=CASE WHEN line_no<2 THEN 1 ELSE 2 END WHERE supplier_id=? AND entry_id=?')->execute([$supplier, $paired]);
        $pdo->prepare('UPDATE journal_entry_lines SET pair_no=1 WHERE supplier_id=? AND entry_id=?')->execute([$supplier, $pairReversal]);
        $pdo->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no) VALUES (?,?,1,?,1)')
            ->execute([$supplier, $paired, $pairReversal]);
        return [$supplier, $period];
    }

    /** Id (klíče `id`, `*_id`, `*_ids`, číselné klíče map a řetězce `druh:číslo`) nahradí pořadím prvního výskytu podle druhu. */
    private static function normalize(array $value): array
    {
        $ids = [];
        $walk = static function (mixed $node, string $kind) use (&$walk, &$ids): mixed {
            // Řádky a zápisy mají jedno číslování napříč klíči (`line:N`, `line_id`, `lineId`, `*_line_id`), aby se
            // poznalo, když čtečka do různých polí dá jiný řádek.
            $map = static function (string $kind, int|string $id) use (&$ids): int {
                $space = strtolower($kind);
                if (!str_contains($space, '#key')) {
                    if (str_contains($space, 'line')) $space = 'line';
                    elseif (str_contains($space, 'entry')) $space = 'entry';
                }
                return $ids[$space][$id] ??= count($ids[$space] ?? []) + 1;
            };
            if (is_array($node)) {
                $list = array_is_list($node);
                $out = [];
                foreach ($node as $key => $item) {
                    $childKind = $list ? $kind : (string) $key;
                    $outKey = !$list && is_int($key) ? '#' . $map($kind . '#key', $key) : $key;
                    $out[$outKey] = $walk($item, $childKind);
                }
                return $out;
            }
            $idKey = $kind === 'id' || str_ends_with($kind, '_id') || str_ends_with($kind, '_ids') || $kind === 'entryId' || $kind === 'lineId';
            if (is_int($node) && $idKey) return '#' . $map($kind, $node);
            if (is_string($node) && preg_match('/^([a-z_]+):(\d+)$/', $node, $m)) return $m[1] . ':#' . $map($m[1], $m[2]);
            return $node;
        };
        return $walk($value, '');
    }
}
