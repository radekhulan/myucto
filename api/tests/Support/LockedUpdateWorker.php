<?php

declare(strict_types=1);

/**
 * Souběžná změna dokladu v samostatném spojení: provede SQL v transakci, ohlásí připravenost
 * souborem, chvíli drží zámek a potvrdí. Spojení i SQL dostává přes proměnné prostředí.
 */
$pdo = new PDO(
    'mysql:host=' . getenv('LOCK_WORKER_HOST') . ';port=' . getenv('LOCK_WORKER_PORT') . ';dbname=' . getenv('LOCK_WORKER_DB') . ';charset=utf8mb4',
    (string) getenv('LOCK_WORKER_USER'),
    (string) getenv('LOCK_WORKER_PASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$pdo->beginTransaction();
$pdo->exec((string) getenv('LOCK_WORKER_SQL'));
// Připravenost se hlásí souborem: čtení roury z proc_open na Windows neumí neblokovat.
touch((string) getenv('LOCK_WORKER_READY'));
usleep(2000000);
$pdo->commit();
