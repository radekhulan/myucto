<?php

declare(strict_types=1);

/**
 * Souběžná úprava konceptu příjemky pro ReceiptImportTest: v samostatném spojení zamkne hlavičku
 * konceptu (stejně jako úprava v editoru), ohlásí připravenost souborem, chvíli zámek drží,
 * změní množství uloženého řádku a potvrdí. Test mezitím potvrdí připojení řádků ze souboru,
 * které musí na zámek počkat a pracovat už se změněným řádkem.
 *
 * Spojení i data dostává přes proměnné prostředí, nic nečte z konfigurace aplikace.
 */
$pdo = new PDO(
    'mysql:host=' . getenv('RCPT_WORKER_HOST') . ';port=' . getenv('RCPT_WORKER_PORT') . ';dbname=' . getenv('RCPT_WORKER_DB') . ';charset=utf8mb4',
    (string) getenv('RCPT_WORKER_USER'),
    (string) getenv('RCPT_WORKER_PASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$supplier = (int) getenv('RCPT_WORKER_SUPPLIER');
$document = (int) getenv('RCPT_WORKER_DOCUMENT');

$pdo->beginTransaction();
$pdo->prepare('SELECT id FROM stock_documents WHERE supplier_id = ? AND id = ? FOR UPDATE')->execute([$supplier, $document]);
// Připravenost se hlásí souborem: čtení roury z proc_open na Windows neumí neblokovat.
touch((string) getenv('RCPT_WORKER_READY'));
usleep(1500000);
$pdo->prepare("UPDATE stock_document_lines SET qty = '7.000' WHERE supplier_id = ? AND document_id = ?")->execute([$supplier, $document]);
$pdo->commit();
