<?php

declare(strict_types=1);

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Bank\Pdf\BankStatementPdfParserRegistry;
use MyInvoice\Service\Bank\Pdf\KbStatementPdfParser;
use MyInvoice\Service\Bank\PurchaseEndToEndCandidates;
use MyInvoice\Service\Bank\StatementMatcher;
use MyInvoice\Service\Bank\TransactionRematcher;
use Psr\Log\NullLogger;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$options = getopt('', ['supplier:', 'currency:', 'from:', 'through:', 'apply', 'expect-plan:', 'backup:', 'root:']);
$root = (string) ($options['root'] ?? dirname(__DIR__, 2));
$supplier = filter_var($options['supplier'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$currency = (string) ($options['currency'] ?? '');
$from = (string) ($options['from'] ?? '');
$through = (string) ($options['through'] ?? '');
$apply = isset($options['apply']);
$expect = (string) ($options['expect-plan'] ?? '');
$backup = (string) ($options['backup'] ?? '');
$isoDate = static fn (string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1
    && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
if ($supplier === false || !preg_match('/^[A-Z]{3}$/D', $currency) || !$isoDate($from) || !$isoDate($through) || $from > $through
    || ($apply && ($backup === '' || !preg_match('/^[a-f0-9]{64}$/D', $expect)))) {
    fwrite(STDERR, "Použití: --supplier=ID --currency=EUR --from=YYYY-MM-DD --through=YYYY-MM-DD [--apply --expect-plan=SHA256 --backup=SOUBOR]\n");
    exit(2);
}

require_once $root . '/api/vendor/autoload.php';

$container = Bootstrap::buildContainer();
$pdo = $container->get(Connection::class)->pdo();
$hasColumn = (bool) $pdo->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'bank_transactions' AND COLUMN_NAME = 'end_to_end_reference'")->fetchColumn();
if ($apply && !$hasColumn) {
    fwrite(STDERR, "Nejdřív aplikujte migraci pro end_to_end_reference.\n");
    exit(2);
}

try {
    if ($apply) {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
    } else {
        $pdo->exec('START TRANSACTION READ ONLY');
    }

    $plan = kbReferencePlan($pdo, $supplier, $currency, $from, $through, $hasColumn);
    $planBytes = json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $hash = hash('sha256', $planBytes);
    printf("%s\n", json_encode([
        'plan_sha256' => $hash,
        'references_to_fill' => count(array_filter($plan, static fn (array $row): bool => $row['previous_reference'] === null)),
        'matches_to_attempt' => count(array_filter($plan, static fn (array $row): bool => $row['invoice_id'] !== null)),
        'rows' => count($plan),
        'outcomes' => array_count_values(array_column($plan, 'decision')),
    ], JSON_THROW_ON_ERROR));
    if (!$apply) {
        $pdo->rollBack();
        exit(0);
    }
    if (!hash_equals($expect, $hash)) {
        throw new RuntimeException('Náhled se změnil. Před zápisem vytvořte a zkontrolujte nový náhled.');
    }
    kbSaveReferenceBackup($backup, $planBytes);
    $summary = kbApplyReferencePlan($pdo, $container, $plan);
    $pdo->commit();
    echo json_encode(['applied' => $summary], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

function kbReferenceTuple(array $row): string
{
    return json_encode([
        $row['posted_at'],
        number_format((float) $row['amount'], 2, '.', ''),
        $row['counterparty_account'] ?? '',
        $row['description'] ?? '',
    ], JSON_THROW_ON_ERROR);
}

function kbReferencePlan(PDO $pdo, int $supplier, string $currency, string $from, string $through, bool $hasColumn): array
{
    $statements = $pdo->prepare(
        "SELECT id, account_number, statement_date, period_kind, COALESCE(pdf_content, file_content) AS original,
                COALESCE(pdf_hash, file_hash) AS original_hash
           FROM bank_statements
          WHERE supplier_id = ? AND bank_code = '0100' AND currency = ? AND source = 'pdf'
            AND statement_date BETWEEN ? AND ? AND (pdf_content IS NOT NULL OR file_content IS NOT NULL)
          ORDER BY id",
    );
    $statements->execute([$supplier, $currency, $from, $through]);
    $previousReference = $hasColumn ? 'bt.end_to_end_reference' : 'NULL';
    $movements = $pdo->prepare(
        "SELECT bt.id, bt.posted_at, bt.amount, bt.counterparty_account, bt.description, bt.match_status, bt.variable_symbol,
                bt.matched_at, bt.matched_by, bt.match_reason,
                {$previousReference} AS previous_reference,
                EXISTS(SELECT 1 FROM payment_matches pm WHERE pm.bank_transaction_id = bt.id) AS linked,
                EXISTS(SELECT 1 FROM journal_entries je WHERE je.supplier_id = bs.supplier_id
                         AND je.source_type = 'bank' AND je.source_id = bt.id
                         AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL) AS posted
           FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
          WHERE bt.statement_id = ? AND bt.amount < 0 AND COALESCE(bt.currency, bs.currency) = ?
          ORDER BY bt.id",
    );
    $registry = new BankStatementPdfParserRegistry([new KbStatementPdfParser(new NullLogger())]);
    $plan = [];
    foreach ($statements as $statement) {
        $id = (int) $statement['id'];
        $bytes = $statement['original'];
        if (!hash_equals((string) $statement['original_hash'], hash('sha256', $bytes))) {
            throw new RuntimeException("Otisk uloženého originálu výpisu #{$id} nesouhlasí.");
        }
        if ($registry->parserFor($registry->extractText($bytes)) === null) {
            continue;
        }
        $parsed = $registry->parse($bytes);
        $header = $parsed['header'];
        if ($header['account_currency'] !== $currency || $header['statement_date'] !== $statement['statement_date']
            || $header['period_kind'] !== $statement['period_kind']
            || AccountNumberNormalizer::normalize($header['account_number']) !== AccountNumberNormalizer::normalize($statement['account_number'])) {
            throw new RuntimeException("Hlavička originálu nesouhlasí s výpisem #{$id}.");
        }
        $movements->execute([$id, $currency]);
        $stored = [];
        foreach ($movements->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stored[kbReferenceTuple($row)][] = $row;
        }
        $pdf = [];
        foreach ($parsed['transactions'] as $tx) {
            $pdf[kbReferenceTuple($tx)][] = $tx;
        }
        foreach ($pdf as $key => $transactions) {
            if (count($transactions) !== 1 || count($stored[$key] ?? []) !== 1 || empty($transactions[0]['end_to_end_reference'])) {
                continue;
            }
            $row = $stored[$key][0];
            $reference = $transactions[0]['end_to_end_reference'];
            $invoice = null;
            $invoiceState = null;
            if ($row['previous_reference'] !== null && $row['previous_reference'] !== $reference) {
                $decision = 'stored_reference_differs';
            } elseif ($row['match_status'] !== 'unmatched' || $row['linked'] || $row['posted'] || !empty($row['variable_symbol'])) {
                $decision = 'movement_already_processed';
            } else {
                $candidates = PurchaseEndToEndCandidates::find($pdo, $supplier, $reference, $currency, abs((float) $row['amount']));
                $decision = match (count($candidates)) {
                    0 => 'no_exact_invoice',
                    1 => 'settlement_needs_review',
                    default => 'ambiguous_invoice',
                };
                if (count($candidates) === 1 && PurchaseEndToEndCandidates::canAllocate($candidates[0], $row['posted_at'])) {
                    $decision = 'match';
                    $invoice = (int) $candidates[0]['id'];
                    $invoiceState = ['status' => $candidates[0]['status'], 'paid_at' => $candidates[0]['paid_at']];
                }
            }
            $plan[] = [
                'movement_id' => (int) $row['id'], 'statement_id' => $id,
                'reference' => $reference, 'previous_reference' => $row['previous_reference'],
                'amount' => $row['amount'], 'posted_at' => $row['posted_at'], 'match_status' => $row['match_status'],
                'matched_at' => $row['matched_at'], 'matched_by' => $row['matched_by'], 'match_reason' => $row['match_reason'],
                'invoice_id' => $invoice, 'previous_invoice_state' => $invoiceState, 'decision' => $decision,
            ];
        }
    }
    usort($plan, static fn (array $a, array $b): int => $a['movement_id'] <=> $b['movement_id']);
    $targets = array_count_values(array_filter(array_column($plan, 'invoice_id')));
    foreach ($plan as &$row) {
        if ($row['invoice_id'] !== null && $targets[$row['invoice_id']] > 1) {
            $row['invoice_id'] = null;
            $row['previous_invoice_state'] = null;
            $row['decision'] = 'multiple_movements_per_invoice';
        }
    }
    unset($row);
    return $plan;
}

function kbSaveReferenceBackup(string $path, string $data): void
{
    $mask = umask(0077);
    try {
        $file = fopen($path, 'xb');
        if ($file === false) {
            throw new RuntimeException('Zálohu náhledu nelze vytvořit.');
        }
        try {
            if (fwrite($file, $data . PHP_EOL) !== strlen($data . PHP_EOL) || !fflush($file) || !fsync($file)) {
                throw new RuntimeException('Zálohu náhledu nelze uložit celou.');
            }
        } finally {
            fclose($file);
        }
    } finally {
        umask($mask);
    }
}

function kbApplyReferencePlan(PDO $pdo, Psr\Container\ContainerInterface $container, array $plan): array
{
    $update = $pdo->prepare('UPDATE bank_transactions SET end_to_end_reference = ?
        WHERE id = ? AND statement_id = ? AND end_to_end_reference IS NULL');
    $verifyMatch = $pdo->prepare('SELECT purchase_invoice_id, amount FROM payment_matches WHERE bank_transaction_id = ?');
    $liveEntries = $pdo->prepare("SELECT COUNT(*) FROM journal_entries je JOIN bank_statements bs ON bs.supplier_id = je.supplier_id
        WHERE bs.id = ? AND je.source_type = 'bank' AND je.source_id = ? AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL");
    $matcher = $container->get(StatementMatcher::class);
    $posting = $container->get(BankPostingService::class);
    $updated = 0;
    $matched = 0;
    $review = [];
    $posted = [];
    $affectedStatements = [];
    foreach ($plan as $row) {
        $id = $row['movement_id'];
        if ($row['previous_reference'] === null) {
            $update->execute([$row['reference'], $id, $row['statement_id']]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException("Pohyb #{$id} se během opravy změnil.");
            }
            $updated++;
        }
        if ($row['invoice_id'] === null) {
            continue;
        }
        $pdo->exec('SAVEPOINT kb_match');
        $result = $matcher->match($id);
        if (($result['status'] ?? null) !== 'auto_exact' || (int) ($result['purchase_invoice_id'] ?? 0) !== $row['invoice_id']
            || ($result['end_to_end_reference'] ?? null) !== $row['reference']) {
            $pdo->exec('ROLLBACK TO SAVEPOINT kb_match');
            $pdo->exec('RELEASE SAVEPOINT kb_match');
            $review[] = $result['reason'] ?? 'unexpected_match';
            continue;
        }
        $verifyMatch->execute([$id]);
        $payments = $verifyMatch->fetchAll(PDO::FETCH_ASSOC);
        if (count($payments) !== 1 || (int) $payments[0]['purchase_invoice_id'] !== $row['invoice_id']
            || abs((float) $payments[0]['amount'] - abs((float) $row['amount'])) >= 0.005) {
            throw new RuntimeException("Párování pohybu #{$id} neprošlo ověřením.");
        }
        $outcome = $posting->handleTransaction($id);
        $reason = $outcome['reason'] ?? '';
        $allowed = match ($outcome['action']) {
            'posted' => true,
            'skipped' => in_array($reason, ['not_double_entry', 'policy_off'], true),
            'suggested' => in_array($reason, ['policy_suggest', 'daily_limit_reached'], true),
            default => false,
        };
        if (!$allowed) {
            $pdo->exec('ROLLBACK TO SAVEPOINT kb_match');
            $pdo->exec('RELEASE SAVEPOINT kb_match');
            $review[] = 'posting_' . $reason;
            continue;
        }
        $liveEntries->execute([$row['statement_id'], $id]);
        if ((int) $liveEntries->fetchColumn() !== (int) ($outcome['action'] === 'posted')) {
            throw new RuntimeException("Počet živých zápisů pro pohyb #{$id} neodpovídá výsledku zaúčtování.");
        }
        $posted[] = $outcome['action'] . ':' . $reason;
        $pdo->exec('RELEASE SAVEPOINT kb_match');
        $matched++;
        $affectedStatements[] = $row['statement_id'];
    }
    $container->get(TransactionRematcher::class)->recountStatements($affectedStatements);
    return ['references_filled' => $updated, 'matched' => $matched, 'review' => array_count_values($review), 'posting' => array_count_values($posted)];
}
