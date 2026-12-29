<?php

declare(strict_types=1);

use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\SessionManager;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSchemaCatalog;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionCalendar;
use MyInvoice\Tests\Integration\Payroll\PayrollHealthInsuranceSubmissionTest;

if (PHP_SAPI !== 'cli' || !preg_match('/^(?:myinvoice_ci|myucto_wt_[a-z0-9_]+_browser)_test$/D', (string) getenv('MYINVOICE_DB_NAME'))
    || getenv('MYINVOICE_APP_URL') !== 'http://127.0.0.1:19867'
) {
    throw new RuntimeException('Prohlížeč vyžaduje izolovanou testovací databázi na localhostu.');
}
require dirname(__DIR__) . '/bootstrap.php';
$fixture = new PayrollHealthInsuranceSubmissionTest('testSelectedHozAsksBeforeFreezingAmbiguousHistoricalAddress');
(new ReflectionMethod($fixture, 'setUp'))->invoke($fixture);
(new ReflectionMethod($fixture, 'residenceAddress'))->invoke($fixture, 'Pod lesem ev-15', '602 00', 'Brno');
$pdo = (new ReflectionProperty($fixture, 'db'))->getValue($fixture)->pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== getenv('MYINVOICE_DB_NAME')) {
    throw new RuntimeException('Nesprávná testovací databáze.');
}
$id = (new ReflectionProperty($fixture, 'supplierId'))->getValue($fixture);
$employmentId = (new ReflectionProperty($fixture, 'employmentId'))->getValue($fixture);
$other = (new ReflectionMethod($fixture, 'employee'))->invoke($fixture, $pdo, 'Karel Testovací');
(new ReflectionMethod($fixture, 'employment'))->invoke($fixture, $pdo, $other, 'HOZ-JINÝ');
(new ReflectionMethod($fixture, 'identity'))->invoke($fixture, $pdo, $other, 'Karel', 'Testovací');
(new ReflectionMethod($fixture, 'coverage'))->invoke($fixture, $pdo, $other);
(new ReflectionMethod($fixture, 'insertIdentifier'))->invoke($fixture, $pdo, $other, 'birth_number', '8810121234');
$pdo->prepare('UPDATE supplier SET payroll_enabled=1, company_name = ? WHERE id = ?')->execute(['HOZ syntetická firma', $id]);
$role = (int) $pdo->query("SELECT id FROM roles WHERE system_key = 'superadmin'")->fetchColumn();
$pdo->prepare('INSERT INTO users (email, password_hash, name, role, default_supplier_id, role_id) VALUES (?, ?, ?, "admin", ?, ?)')->execute([
    'hoz-browser-' . $id . '@example.invalid', password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT), 'HOZ test', $id, $role,
]);
$userId = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT IGNORE INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$userId, $id]);
$pdo->commit();
$container = (new ReflectionProperty($fixture, 'container'))->getValue($fixture);
$session = $container->get(SessionManager::class)->create(
    $userId, '127.0.0.1', 'HOZ browser fixture',
    SessionAuthContext::strong('password_totp', new DateTimeImmutable())
);
echo json_encode([
    'supplier' => $id,
    'employment' => $employmentId,
    'session' => $session['token'],
    'expectVzp4' => PayrollSubmissionCalendar::today() >= HealthInsuranceSchemaCatalog::VZP_XML_EFFECTIVE_FROM,
], JSON_THROW_ON_ERROR);
