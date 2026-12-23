<?php

declare(strict_types=1);

/** Souběžné založení běžné nabídky v samostatném procesu (IdokladQuoteImportTest). */
require __DIR__ . '/../bootstrap.php';

[, $supplierId, $userId, $payload, $startAt] = $argv;
$container = MyInvoice\Bootstrap::buildContainer();
$workflow = $container->get(MyInvoice\Service\SalesQuote\QuoteWorkflow::class);
$repository = $container->get(MyInvoice\Infrastructure\Database\Connection::class);
while (microtime(true) < (float) $startAt) {
    usleep(1000);
}
$id = $workflow->create((int) $supplierId, (int) $userId, json_decode($payload, true));
$stmt = $repository->pdo()->prepare('SELECT quote_number FROM sales_quotes WHERE id = ?');
$stmt->execute([$id]);
echo $stmt->fetchColumn();
