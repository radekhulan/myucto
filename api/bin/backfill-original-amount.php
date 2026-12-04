<?php

declare(strict_types=1);

/**
 * Backfill původní částky platby v cizí měně (bank_transactions.original_amount /
 * original_currency) z textu pohybů importovaných dřív, než ji import začal ukládat
 * (karta ČS „USD 5.81 d.přep.", Fio „částka 5.50 EUR"). Logika a zdůvodnění, proč
 * nejde o UPDATE v migraci: MyInvoice\Service\Bank\OriginalAmountBackfill.
 *
 * Idempotentní, bezpečné pouštět opakovaně. Spouští ho i auto-backfill
 * v api/bin/migrate.php, když najde pohyby k doplnění.
 *
 * Spárované platby, jejichž návrh zaúčtování čekal ve frontě zablokovaný jako
 * `cross_currency` (korunová platba cizoměnového dokladu bez částky v měně dokladu),
 * skript po doplnění znovu zpracuje stejným enginem jako import
 * (BankPostingService::handleTransaction), takže se zaúčtují skutečnou částkou.
 *
 * Použití:
 *   php api/bin/backfill-original-amount.php           # dry-run (jen vypíše)
 *   php api/bin/backfill-original-amount.php --apply   # skutečně zapíše
 */

require __DIR__ . '/../vendor/autoload.php';

$apply = in_array('--apply', $argv, true);

$app = \MyInvoice\Bootstrap::buildApp();
$pdo = $app->getContainer()->get(\MyInvoice\Infrastructure\Database\Connection::class)->pdo();

$mode = $apply ? '' : '[DRY-RUN] ';
$result = (new \MyInvoice\Service\Bank\OriginalAmountBackfill($pdo))->run(
    $apply,
    static function (int $id, float $amount, string $currency) use ($mode): void {
        echo "  {$mode}pohyb #{$id} → " . number_format($amount, 2, '.', '') . " {$currency}\n";
    },
);

if ($result['found'] === 0) {
    echo "Žádné pohyby s původní částkou v cizí měně jen v textu — nic k doplnění.\n";
    exit(0);
}
if ($apply) {
    echo "\nHotovo. Nalezeno: {$result['found']}, doplněno: {$result['updated']}\n";
    $blocked = $pdo->prepare(
        "SELECT 1 FROM bank_posting_suggestions s
          WHERE s.bank_transaction_id = ? AND s.status = 'blocked' AND s.note = 'cross_currency'
            AND EXISTS (SELECT 1 FROM payment_matches pm WHERE pm.bank_transaction_id = s.bank_transaction_id)
          LIMIT 1"
    );
    $posting = $app->getContainer()->get(\MyInvoice\Service\Accounting\Bank\BankPostingService::class);
    foreach ($result['ids'] as $txId) {
        $blocked->execute([$txId]);
        if ($blocked->fetchColumn() === false) {
            continue;
        }
        try {
            $outcome = $posting->handleTransaction($txId);
            echo "  pohyb #{$txId} znovu zpracován: " . ($outcome['action'] ?? '?')
                . (isset($outcome['reason']) ? ' (' . $outcome['reason'] . ')' : '') . "\n";
        } catch (\Throwable $e) {
            echo "  ✗ pohyb #{$txId}: " . $e->getMessage() . "\n";
        }
    }
} else {
    echo "\n{$mode}Nalezeno {$result['found']} pohybů. Spusť znovu s --apply pro skutečný zápis.\n";
}
