<?php

declare(strict_types=1);

/**
 * Souběžné přímé podání pro IncomeTaxSubmissionRaceTest: v samostatném spojení zamkne přiznání, zapíše
 * rozjetý pokus nad jiným řádkem archivu, ohlásí připravenost souborem, chvíli drží zámek a potvrdí.
 *
 * Spojení i data dostává přes proměnné prostředí, nic nečte z konfigurace aplikace a nic nikam neodesílá.
 */
$pdo = new PDO(
    'mysql:host=' . getenv('TAX_WORKER_HOST') . ';port=' . getenv('TAX_WORKER_PORT') . ';dbname=' . getenv('TAX_WORKER_DB') . ';charset=utf8mb4',
    (string) getenv('TAX_WORKER_USER'),
    (string) getenv('TAX_WORKER_PASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$pdo->beginTransaction();
$pdo->prepare("SELECT id FROM income_tax_returns WHERE supplier_id = ? AND year = ? AND taxpayer_type = 'fo' FOR UPDATE")
    ->execute([(int) getenv('TAX_WORKER_SUPPLIER'), (int) getenv('TAX_WORKER_YEAR')]);
$pdo->prepare("INSERT INTO tax_submission_attempts (supplier_id, tax_submission_id, idempotency_key, request_sha256, channel, status, epo_environment)
    SELECT supplier_id, id, 'f15-race-worker', xml_sha256, 'epo_direct', 'submitting', 'production' FROM tax_submissions WHERE id = ?")
    ->execute([(int) getenv('TAX_WORKER_SUBMISSION')]);
touch((string) getenv('TAX_WORKER_READY'));
usleep(3000000);
$pdo->commit();
