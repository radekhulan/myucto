<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Support;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Repository\JointAllocationKeyRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter;
use MyInvoice\Service\Accounting\Allocation\JointAllocationPreviewService;
use MyInvoice\Service\Accounting\Allocation\JointAllocationService;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaims;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingDimensionClaims;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkService;
use PDO;

/**
 * Syntetická firma pro zdroje financování z dimenzí (#403): období 2026 a 2027, typy dimenzí Akce (větev A s podřízenou A1, dále B)
 * a Středisko (S, T). Částky v testech jsou v korunách, výsledky v haléřích.
 */
trait FundingDimensionFixture
{
    use IsolatedSupplierTrait;

    private \DI\Container $c;
    private PDO $pdo;
    private FundingWorkService $work;
    private int $supplier;
    private int $actor;
    private int $currency;
    private int $provider;
    /** @var array<int,int> rok => období */
    private array $periods = [];
    /** @var array<string,int> */
    private array $accounts = [];
    /** @var array<string,int> typ podle zkratky */
    private array $types = [];
    /** @var array<string,int> hodnota podle kódu */
    private array $values = [];
    /** Klíč společné alokace. */
    private int $key;

    private function openFixture(): void
    {
        $this->c = Bootstrap::buildContainer();
        $this->pdo = $this->c->get(Connection::class)->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $this->pdo->beginTransaction();
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->currency = (int) $this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn());
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplier]);
        foreach ([2026, 2027] as $year) $this->periods[$year] = $this->c->get(AccountingPeriodRepository::class)->create($this->supplier, $year, "$year-01-01", "$year-12-31");
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id, effective_from, accounting_framework) VALUES (?, '2026-01-01', 'cz_504')")->execute([$this->supplier]);
        foreach (['221' => 'asset', '381' => 'asset', '321' => 'liability', '501' => 'expense', '502' => 'expense', '518' => 'expense', '549' => 'expense', '591' => 'expense', '691' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id, account_code, name, account_type) VALUES (?, ?, ?, ?)')->execute([$this->supplier, (string) $code, 'Synthetic ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
        $this->provider = $this->client('Synthetic provider');
        foreach (['akce' => ['A' => null, 'A1' => 'A', 'B' => null], 'stredisko' => ['S' => null, 'T' => null]] as $type => $values) {
            $this->pdo->prepare("INSERT INTO dimension_types(supplier_id, code, name) VALUES (?, ?, ?)")->execute([$this->supplier, 'syn_' . $type, 'Synthetic ' . $type]);
            $this->types[$type] = (int) $this->pdo->lastInsertId();
            foreach ($values as $code => $parent) $this->value($type, $code, $parent);
        }
        $this->work = $this->c->get(FundingWorkService::class);
    }

    /** Dotazy, které `$breaks` vybere, skončí v `$work` chybou databáze. @param \Closure(string):bool $breaks */
    private function withBrokenQueries(\Closure $breaks, callable $work): void
    {
        $broken = new class($this->pdo, $breaks) extends \PDO {
            public function __construct(private readonly \PDO $inner, private readonly \Closure $breaks) {}

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (($this->breaks)($query)) throw new \PDOException('Synthetic database error');
                return $this->inner->prepare($query, $options);
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$args): \PDOStatement|false
            {
                return $fetchMode === null ? $this->inner->query($query) : $this->inner->query($query, $fetchMode, ...$args);
            }

            public function exec(string $statement): int|false
            {
                return $this->inner->exec($statement);
            }

            public function inTransaction(): bool
            {
                return $this->inner->inTransaction();
            }

            public function lastInsertId(?string $name = null): string|false
            {
                return $this->inner->lastInsertId($name);
            }
        };
        $db = $this->c->get(Connection::class);
        $property = new \ReflectionProperty(Connection::class, 'pdo');
        $property->setValue($db, $broken);
        try {
            $work();
        } finally {
            $property->setValue($db, $this->pdo);
        }
    }

    /** Spojení, které snímek čtení jen zapisuje do `$log`; dotaz mimo snímek zapíše jako „mimo snímek“. */
    private function withSnapshotLog(\ArrayObject $log, callable $work): void
    {
        $logged = new class($this->pdo, $log) extends \PDO {
            private bool $open = false;

            public function __construct(private readonly \PDO $inner, private readonly \ArrayObject $log) {}

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (!$this->open) $this->log[] = 'mimo snímek';
                return $this->inner->prepare($query, $options);
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$args): \PDOStatement|false
            {
                if (!$this->open) $this->log[] = 'mimo snímek';
                return $fetchMode === null ? $this->inner->query($query) : $this->inner->query($query, $fetchMode, ...$args);
            }

            public function exec(string $statement): int|false
            {
                $this->log[] = $statement;
                if (str_starts_with($statement, 'START')) $this->open = true;
                return 0;
            }

            public function inTransaction(): bool
            {
                return $this->open;
            }

            public function commit(): bool
            {
                $this->open = false;
                return true;
            }

            public function rollBack(): bool
            {
                return $this->commit();
            }
        };
        $db = $this->c->get(Connection::class);
        $property = new \ReflectionProperty(Connection::class, 'pdo');
        $property->setValue($db, $logged);
        try {
            $work();
        } finally {
            $property->setValue($db, $this->pdo);
        }
    }

    private function closeFixture(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    private function value(string $type, string $code, ?string $parent = null): int
    {
        $this->pdo->prepare('INSERT INTO dimension_values(type_id, supplier_id, parent_id, code, name) VALUES (?, ?, ?, ?, ?)')->execute([$this->types[$type], $this->supplier, $parent === null ? null : $this->values[$parent], $code, 'Synthetic ' . $code]);
        return $this->values[$code] = (int) $this->pdo->lastInsertId();
    }

    private function client(string $name): int
    {
        $this->pdo->prepare("INSERT INTO clients(supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor) VALUES (?, ?, 'Test', 'Test', '10000', 203, 'party@example.test', 'cs', ?, 0, 1)")
            ->execute([$this->supplier, $name, $this->currency]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Přijatá faktura, s `$parent` dobropis. */
    private function invoice(?int $parent = null): int
    {
        $this->pdo->prepare("INSERT INTO purchase_invoices(supplier_id, vendor_id, varsymbol, vendor_invoice_number, document_kind, parent_purchase_invoice_id, issue_date, tax_date, due_date, received_at, currency_id, vendor_snapshot, status, created_by)
            VALUES (?, ?, ?, ?, ?, ?, '2026-06-01', '2026-06-01', '2026-06-15', '2026-06-01', ?, '{}', 'received', ?)")
            ->execute([$this->supplier, $this->provider, $number = 'SYN-' . bin2hex(random_bytes(4)), $number, $parent === null ? 'invoice' : 'credit_note', $parent, $this->currency, $this->actor]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return array{0:int,1:int,2:list<int>} faktura, zápis a řádky */
    private function bill(array $lines, string $date = '2026-06-01'): array
    {
        $invoice = $this->invoice();
        return [$invoice, ...$this->post($lines, $date, ['purchase_invoice', $invoice])];
    }

    /** @return array{0:int,1:list<int>} */
    private function note(int $invoice, array $lines, string $date = '2026-07-01'): array
    {
        return $this->post($lines, $date, ['purchase_invoice', $this->invoice($invoice)]);
    }

    /** Další zápis téže faktury. */
    private function attach(int $invoice, int $entry): void
    {
        $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id, doc_type, doc_id, entry_id) VALUES (?, 'purchase_invoice', ?, ?)")->execute([$this->supplier, $invoice, $entry]);
    }

    private function internal(int $entry): int
    {
        $this->pdo->prepare("INSERT INTO internal_documents (supplier_id, title, document_date, entry_date, amount, status, origin, document_no, journal_entry_id, posted_at) VALUES (?, 'Synthetic internal', '2026-06-01', '2026-06-01', 1, 'posted', 'draft', ?, ?, NOW())")
            ->execute([$this->supplier, 'ID-' . $entry, $entry]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Zaúčtovaný zápis. Řádek = [účet, částka v Kč se znaménkem (kladná Má dáti, záporná Dal), dimenze, červené storno]; dimenze jsou
     * kódy hodnot, rozpad `kód => podíl`. Protiúčet 321 zápis vyrovná.
     *
     * @param list<array{0:string,1:float|int,2?:array<int|string,string|float>,3?:bool}> $lines @param array{0:string,1:?int} $document
     * @return array{0:int,1:list<int>} zápis a jeho řádky bez protiúčtu
     */
    private function post(array $lines, string $date = '2026-06-01', array $document = ['manual', null]): array
    {
        $this->pdo->prepare('INSERT INTO journal_entries(supplier_id, period_id, entry_date, document_no, source_type, source_id) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->supplier, $this->periods[(int) substr($date, 0, 4)], $date, 'SYN-' . bin2hex(random_bytes(4)), ...$document]);
        $entry = (int) $this->pdo->lastInsertId();
        $ids = $this->lines($entry, $lines);
        $this->pdo->prepare('UPDATE journal_entries SET posted_at = NOW() WHERE id = ?')->execute([$entry]);
        return [$entry, $ids];
    }

    /** @return list<int> */
    private function lines(int $entry, array $lines): array
    {
        $ids = [];
        $balance = 0;
        $insert = $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id, entry_id, line_no, account_id, side, amount, is_red_storno) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($lines as $no => $line) {
            [$code, $amount] = $line;
            $red = $line[3] ?? false;
            $cents = (int) round($amount * 100);
            $insert->execute([$this->supplier, $entry, $no, $this->accounts[$code], ($cents < 0) === $red ? 'debit' : 'credit', sprintf('%.2F', abs($cents) / 100), $red ? 1 : 0]);
            $ids[] = $id = (int) $this->pdo->lastInsertId();
            $balance += $cents;
            $this->dimensions($id, $line[2] ?? []);
        }
        if ($balance !== 0) $insert->execute([$this->supplier, $entry, count($lines), $this->accounts['321'], $balance > 0 ? 'credit' : 'debit', sprintf('%.2F', abs($balance) / 100), 0]);
        return $ids;
    }

    /** @param array<int|string,string|float> $dimensions */
    private function dimensions(int $line, array $dimensions): void
    {
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE line_id = ?')->execute([$line]);
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimension_splits WHERE line_id = ?')->execute([$line]);
        foreach ($dimensions as $code => $share) {
            $value = $this->values[is_int($code) ? $share : $code];
            $type = $this->types[in_array(is_int($code) ? $share : $code, ['S', 'T'], true) ? 'stredisko' : 'akce'];
            if (is_int($code)) {
                $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id, line_id, dimension_type_id, dimension_value_id, assignment_origin) VALUES (?, ?, ?, ?, 'explicit')")->execute([$this->supplier, $line, $type, $value]);
            } else {
                $this->pdo->prepare("INSERT INTO journal_entry_line_dimension_splits(supplier_id, line_id, dimension_type_id, dimension_value_id, share, assignment_origin) VALUES (?, ?, ?, ?, ?, 'explicit')")->execute([$this->supplier, $line, $type, $value, sprintf('%.10F', $share)]);
            }
        }
    }

    private function reverse(int $entry, string $date): int
    {
        return $this->c->get(PostingService::class)->reverse($this->supplier, $entry, ['entry_date' => $date, 'user_id' => $this->actor, 'posted_by' => $this->actor]);
    }

    /** Společná alokace 3 : 2; cíle dostanou hodnotu A. @param list<int> $lines @return int dávka */
    private function share(array $lines, string $date): int
    {
        $db = $this->c->get(Connection::class);
        $catalog = $this->c->get(SystemDimensionCatalog::class)->ensureForFramework($this->supplier, '2026-01-01');
        if (!isset($this->key)) {
            $this->pdo->prepare('INSERT INTO dimension_values(type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)')->execute([$catalog['activity_kind']['id'], $this->supplier, 'SYN', 'Synthetic activity']);
            $axes = ['activity_kind' => (int) $this->pdo->lastInsertId(), 'tax_regime' => $catalog['tax_regime']['values']['subject']];
            $this->key = (new JointAllocationKeyRepository($db))->create($this->supplier, 'SYN', 'Synthetic key', ['valid_from' => '2026-01-01', 'valid_to' => '2028-01-01', 'basis' => 'fixed', 'explanation' => 'Synthetic key', 'cells' => [
                ['activity' => $catalog['activity']['values']['main'], 'weight' => '3'] + $axes, ['activity' => $catalog['activity']['values']['economic'], 'weight' => '2'] + $axes]])['id'];
        }
        $preview = (new JointAllocationPreviewService($db))->preview($this->supplier, $this->key, $date, $lines);
        $batch = (new JointAllocationService($db, new JointAllocationJournalAdapter($this->c->get(JournalEntryRepository::class))))->apply($this->supplier, ['key_version_id' => $this->key, 'target_date' => $date,
            'source_line_ids' => $lines, 'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'synthetic-' . bin2hex(random_bytes(6)), 'reason' => 'Synthetic allocation']);
        $q = $this->pdo->prepare('SELECT l.id FROM journal_entry_lines l JOIN joint_allocation_batches b ON b.journal_entry_id = l.entry_id WHERE b.id = ?');
        $q->execute([$batch['id']]);
        foreach ($q->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $this->pdo->prepare("INSERT IGNORE INTO journal_entry_line_dimensions(supplier_id, line_id, dimension_type_id, dimension_value_id, assignment_origin) VALUES (?, ?, ?, ?, 'explicit')")->execute([$this->supplier, $id, $this->types['akce'], $this->values['A']]);
        }        return (int) $batch['id'];
    }

    /** Zrušení alokace; do dalšího období ho dnes aplikace nepustí, starší data ho tam ale mít mohou. */
    private function unshare(int $batch, string $date): void
    {
        $within = min($date, '2026-12-31');
        (new JointAllocationService($this->c->get(Connection::class), new JointAllocationJournalAdapter($this->c->get(JournalEntryRepository::class))))->cancel($this->supplier, ['batch_id' => $batch, 'target_date' => $within, 'reason' => 'Synthetic cancellation', 'idempotency_key' => 'cancel-' . $batch]);
        if ($within === $date) return;
        $this->pdo->prepare('UPDATE journal_entries e JOIN joint_allocation_cancellations c ON c.reversal_entry_id = e.id SET e.entry_date = ?, e.period_id = ? WHERE c.batch_id = ?')->execute([$date, $this->periods[(int) substr($date, 0, 4)], $batch]);
        $this->pdo->prepare('UPDATE joint_allocation_cancellations SET target_date = ? WHERE batch_id = ?')->execute([$date, $batch]);
    }

    /** Zápis odpojený od dokladu, jak ho nechá oprava pod měkkým zámkem. */
    private function detach(int $entry): void
    {
        $this->pdo->prepare('UPDATE journal_entries SET source_id = NULL WHERE id = ?')->execute([$entry]);
    }

    private function setPeriodStatus(int $year, string $status): void
    {
        $this->pdo->prepare('UPDATE accounting_periods SET status = ? WHERE id = ?')->execute([$status, $this->periods[$year]]);
    }

    /** @param list<string> $action @param list<string> $funded kódy hodnot */
    private function conditions(array $action, array $funded = []): array
    {
        $pick = fn(string $code): array => ['type_id' => $this->types[in_array($code, ['S', 'T'], true) ? 'stredisko' : 'akce'], 'value_id' => $this->values[$code]];
        return ['action' => array_map($pick, $action), 'funded' => array_map($pick, $funded)];
    }

    private function input(array $override = []): array
    {
        return $override + ['provider_id' => $this->provider, 'kind' => 'operating_grant', 'title' => 'Synthetic grant', 'contract_ref' => 'SYN-1', 'budget_cents' => 100000000,
            'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31', 'activity_kind_ids' => [], 'account_prefixes' => [], 'legacy_source_key' => null];
    }

    /** Zdroj z dimenzí. @param list<string> $action @param list<string> $funded */
    private function grant(array $action = ['A'], array $funded = [], array $override = []): int
    {
        return $this->plain(['conditions' => $this->conditions($action, $funded)] + $override);
    }

    /** Zdroj s ručními vazbami na řádky. */
    private function plain(array $override = []): int
    {
        return $this->work->create($this->supplier, $this->periods[2026], $this->input($override), $this->actor)['source']['id'];
    }

    private function allocate(int $source, int $line, float $amount): void
    {
        $this->work->allocate($this->supplier, $this->periods[2026], $source, [['line_id' => $line, 'amount_cents' => (int) round($amount * 100)]], $this->actor);
    }

    private function detail(int $source): array
    {
        return $this->work->detail($this->supplier, $this->periods[2026], $source);
    }

    /** Souhrn zdroje; vždy ověří, že dávka přehledu, detail i proud skupin dají totéž. */
    private function outcome(int $source): array
    {
        $detail = $this->detail($source);
        $totals = $detail['totals'];
        self::assertSame($totals, $this->work->sourceTotals($this->supplier, $this->periods[2026], [$source])['sources'][0]['totals']);
        // „Doloženo“ jsou tytéž doklady, které soupiska a balíček dávají do „K doložení“.
        $links = $this->work->costLinks($this->supplier, $this->periods[2026], $source, 100000)['links'];
        self::assertSame($totals['documented_cents'], array_sum(array_map(static fn(array $link): int => $link['review'] ? 0 : $link['amount_cents'], $links)));
        if (!$detail['groups_more'] && $detail['allocations_page'] === 1) {
            foreach (['claimed_cents', 'action_cents'] as $field) self::assertSame($totals['dimension'][$field], array_sum(array_column($detail['groups'], $field)));
            $claims = iterator_to_array($this->claims()->claims([$source]), false);
            $sort = static function (array $rows): array {
                $rows = array_column($rows, null, 'key');
                ksort($rows);
                return $rows;
            };
            foreach ($detail['groups'] as $group) self::assertSame(isset($group['reasons']['overclaimed']), $group['overlap_sources'] !== [], 'Hlášený překryv vždy jmenuje zdroj, se kterým nastal.');
            self::assertSame($sort(array_map(static fn(array $group): array => array_diff_key($group, ['overlap_sources' => 0, 'entry' => 0]), $detail['groups'])), $sort(array_map(static fn(array $row): array => array_diff_key($row, ['source_id' => 0, 'document_entries' => 0]), $claims)));
        }
        return $totals['dimension'];
    }

    private function claims(): FundingDimensionClaims
    {
        return $this->c->get(FundingClaims::class)->dimension($this->supplier, ['id' => $this->periods[2026], 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
    }

    /** Skupina zdroje podle účtu; doklad musí být jediný. */
    private function group(int $source, string $account = '518'): array
    {
        $rows = array_values(array_filter($this->detail($source)['groups'], static fn(array $row): bool => $row['account_code'] === $account));
        self::assertCount(1, $rows);
        return $rows[0];
    }

    /** @return array{0:int,1:int} náklady akce a hrazeno v Kč */
    private function sums(int $source): array
    {
        $result = $this->outcome($source);
        return [$result['action_cents'] / 100, $result['claimed_cents'] / 100];
    }

    /** @return list<string> */
    private function reasons(int $source): array
    {
        return array_column($this->outcome($source)['reasons'], 'code');
    }

    private function exception(int $source, int $line, float $amount, string $reason = 'Synthetic reason', ?int $version = null, ?float $action = null): array
    {
        $q = $this->pdo->prepare('SELECT entry_id FROM journal_entry_lines WHERE id = ?');
        $q->execute([$line]);
        $claims = $this->claims();
        $key = array_first($claims->keys([(int) $q->fetchColumn()]));
        $document = $claims->documentsOf([$key])[$key] ?? null;
        $q = $this->pdo->prepare('SELECT account_id FROM journal_entry_lines WHERE id = ?');
        $q->execute([$line]);
        $group = $document['accounts'][(int) $q->fetchColumn()] ?? [];
        $row = $group['sources'][$source] ?? null;
        return $this->work->saveException($this->supplier, $this->periods[2026], $source, ['line_id' => $line, 'unresolved_cents' => $document['unresolved'][$source] ?? 0, 'seen_net_cents' => $group['available'][$source] ?? 0, 'seen_claimed_cents' => $row['claimed_cents'] ?? 0, 'seen_action_cents' => $row['action_cents'] ?? 0, 'amount_cents' => (int) round($amount * 100), 'action_cents' => $action === null ? null : (int) round($action * 100), 'reason' => $reason, 'expected_version' => $version], $this->actor);
    }

    /** Důvody zdroje s částkou v Kč. @return array<string,float|int> */
    private function reasonCents(int $source): array
    {
        return array_map(static fn(int $cents): float|int => $cents / 100, array_column($this->outcome($source)['reasons'], 'cents', 'code'));
    }

    /** Náklady akce, hrazeno a kolik zdroj na dokladech čeká k dořešení (0 = konečný výsledek). @return array{0:float|int,1:float|int,2:float|int} */
    private function state(int $source): array
    {
        $result = $this->outcome($source);
        $open = $this->reasonCents($source)['unresolved_correction'] ?? 0;
        self::assertSame($open === 0, $result['final'], 'K dořešení nedovolí konečný výsledek.');
        self::assertSame($open !== 0, $result['blocked']);
        return [...$this->sums($source), $open];
    }

    private function remove(array $exception): array
    {
        return $this->work->removeException($this->supplier, $this->periods[2026], $exception['id'], $exception['row_version'], 'Synthetic removal', $this->actor);
    }

    private function expectError(callable $work, string $code, array $extra = [], string $message = ''): void
    {
        try {
            $work();
        } catch (FundingWorkException $e) {
            if ($message !== '') self::assertStringStartsWith($message, $e->getMessage());
            self::assertSame($code, $e->errorCode, $e->getMessage());
            self::assertNotSame($e->getMessage(), \MyInvoice\I18n\ErrorCatalog::lookup($e->getMessage(), 'en'), 'Hláška má anglický překlad.');
            foreach ($extra as $key => $value) self::assertSame($value, $e->extra[$key] ?? null, $key);
            return;
        }
        self::fail('Očekávána chyba ' . $code);
    }
}
