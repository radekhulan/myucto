<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Anonymization;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TriggerMetadata;
use MyInvoice\Service\ActivityLogHashChain;
use MyInvoice\Service\Anonymization\AnonymizationOptions;
use MyInvoice\Service\Anonymization\AnonymizationService;
use MyInvoice\Service\Anonymization\DatabaseCloner;
use MyInvoice\Service\Anonymization\Pseudonymizer;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Nonprofit\Membership\MembershipCorrectionService;
use MyInvoice\Service\Payroll\Security\PayrollRevealPurpose;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveField;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Celá anonymizovaná kopie nad plnou strukturou testovací databáze.
 *
 * Zdroj je vlastní klon testovací databáze (sdílená `*_test` se nemění), do kterého
 * test vloží syntetické osobní údaje: partnera, účet, zaměstnance se šifrovaným
 * rodným číslem a auditní záznam. Kopie je nesmí obsahovat a musí dát stejné částky.
 */
#[Group('integration')]
final class AnonymizationServiceTest extends TestCase
{
    private const COMPANY = 'Zkušební Montáže Anonym s.r.o.';
    private const PERSON = 'Radomíra Zkušebnová';
    private const EMAIL = 'kontakt@zkusebni-montaze.example';
    private const MEMBER_NUMBER = 'ZK-CLEN-4711';
    private const ACCOUNT = '1000000005';

    private PDO $server;
    private Config $config;
    private string $source;
    private string $target;
    private string $testDatabase;
    private string $ico;
    private string $birthNumber;
    private int $clientId;
    private int $employeeId;
    private int $identifierId;
    private int $supplierId;

    /** @var list<string> */
    private array $keyFiles = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php') && !getenv('MYINVOICE_DB_NAME')) {
            self::markTestSkipped('Integrační databáze není nastavená.');
        }
        $container = Bootstrap::buildContainer();
        $this->config = $container->get(Config::class);
        $testDb = (string) $container->get(Connection::class)->pdo()->query('SELECT DATABASE()')->fetchColumn();
        $this->testDatabase = $testDb;
        self::assertStringEndsWith('_test', $testDb);
        $this->source = substr($testDb, 0, -5) . '_anonsrc_test';
        $this->target = substr($testDb, 0, -5) . '_anondst_test';

        $this->server = new PDO(
            'mysql:host=' . $this->config->get('db.host', '127.0.0.1') . ';port=' . (int) $this->config->get('db.port', 3306) . ';charset=utf8mb4',
            (string) $this->config->get('db.user'),
            (string) $this->config->get('db.pass', ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        // Jako v CI: bez striktního režimu projde lokálně i INSERT bez povinného sloupce.
        $this->server->exec("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_ALL_TABLES')");
        $this->dropDatabases();
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->dropDatabases();
        }
        foreach ($this->keyFiles as $file) {
            @unlink($file);
        }
    }

    public function testRekeyRevealsWithSourceKeysSealsWithTargetKeysAndSynthesizesUnreadableValues(): void
    {
        $cloner = new DatabaseCloner($this->server);
        $plan = $cloner->plan($this->testDatabase);
        $cloner->copyTables($plan, $this->source, static function (): void {});
        $cloner->finalize($plan, $this->source);
        $this->seedSource();
        $sourceKeys = $this->keyFile();
        $foreignKeys = $this->keyFile();
        $targetKeys = $this->keyFile();

        $pdo = $this->server;
        $pdo->exec('USE ' . DatabaseCloner::quote($this->source));
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $readable = $this->sensitive($this->source, $sourceKeys)->seal($this->birthNumber, PayrollSensitiveField::PERSONAL_IDENTIFIER, $this->supplierId, $this->identifierId);
        $pdo->prepare('UPDATE payroll_person_identifiers SET value_ciphertext = ?, value_hash = ?, value_masked = ? WHERE id = ?')
            ->execute([$readable->ciphertext, $readable->lookupHash, $readable->masked, $this->identifierId]);
        $pdo->prepare('INSERT INTO payroll_employees (supplier_id, full_name, birth_date, address) VALUES (?, ?, ?, ?)')
            ->execute([$this->supplierId, 'Nečitelná Zkušební', '1991-07-23', 'Zkušební 13, 123 45 Zkušebnice']);
        $lockedEmployee = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO payroll_person_identity_history (supplier_id, employee_id, full_name, first_name, last_name, birth_date, sex, effective_from) VALUES (?, ?, 'Nečitelná Zkušební', 'Nečitelná', 'Zkušební', '1991-07-23', 'female', '2026-01-01')")
            ->execute([$this->supplierId, $lockedEmployee]);
        $foreign = $this->sensitive($this->source, $foreignKeys);
        $pdo->prepare("INSERT INTO payroll_person_identifiers (supplier_id, employee_id, identifier_type, value_ciphertext, value_hash, value_masked) VALUES (?, ?, 'birth_number', '', ?, '')")
            ->execute([$this->supplierId, $lockedEmployee, str_repeat("\1", 32)]);
        $lockedIdentifier = (int) $pdo->lastInsertId();
        $lockedNumber = $foreign->seal('9157230006', PayrollSensitiveField::PERSONAL_IDENTIFIER, $this->supplierId, $lockedIdentifier);
        $pdo->prepare('UPDATE payroll_person_identifiers SET value_ciphertext = ?, value_hash = ?, value_masked = ? WHERE id = ?')
            ->execute([$lockedNumber->ciphertext, $lockedNumber->lookupHash, $lockedNumber->masked, $lockedIdentifier]);
        $pdo->prepare("INSERT INTO payroll_person_accounts (supplier_id, employee_id, label, bank_account_ciphertext, bank_account_hash, bank_account_masked, effective_from) VALUES (?, ?, 'Mzda', '', ?, '', '2026-01-01')")
            ->execute([$this->supplierId, $lockedEmployee, str_repeat("\2", 32)]);
        $lockedAccountId = (int) $pdo->lastInsertId();
        $lockedAccount = $foreign->seal('19-2000145399/0800', PayrollSensitiveField::BANK_ACCOUNT, $this->supplierId, $lockedAccountId);
        $pdo->prepare('UPDATE payroll_person_accounts SET bank_account_ciphertext = ?, bank_account_hash = ?, bank_account_masked = ? WHERE id = ?')
            ->execute([$lockedAccount->ciphertext, $lockedAccount->lookupHash, $lockedAccount->masked, $lockedAccountId]);
        $lockedProfile = $foreign->seal('{"permanent_address":{"city":"Zkušebnice"}}', PayrollSensitiveField::REGISTRATION_A1_PROFILE, $this->supplierId, 990001);
        $pdo->prepare("INSERT INTO payroll_registration_a1_profiles (supplier_id, employee_id, employment_id, effective_on, status, profile_ciphertext, profile_hash, reference_hash, row_version) VALUES (?, ?, 990001, '2026-01-01', 'draft', ?, ?, ?, 1)")
            ->execute([$this->supplierId, $lockedEmployee, $lockedProfile->ciphertext, $lockedProfile->lookupHash, str_repeat('a', 64)]);
        $lockedProfileId = (int) $pdo->lastInsertId();
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');

        $report = (new AnonymizationService($this->config))->run(
            new AnonymizationOptions(source: $this->source, target: $this->target, seed: 'integration', sourceKeysPath: $sourceKeys, targetKeysPath: $targetKeys),
            static function (): void {},
        );

        self::assertGreaterThanOrEqual(2, $report['synthesized']);
        $target = $this->sensitive($this->target, $targetKeys);
        $employee = $this->row($this->target, 'SELECT birth_number FROM payroll_employees WHERE id = ?', [$this->employeeId]);
        $sealed = $this->row($this->target, 'SELECT value_ciphertext, value_hash FROM payroll_person_identifiers WHERE id = ?', [$this->identifierId]);
        $revealed = $target->reveal((string) $sealed['value_ciphertext'], PayrollSensitiveField::PERSONAL_IDENTIFIER, $this->supplierId, $this->identifierId, PayrollRevealPurpose::ANONYMIZATION);
        self::assertSame($employee['birth_number'], $revealed, 'Čitelné rodné číslo dostane týž pseudonym jako otevřený sloupec.');
        self::assertNotSame($this->birthNumber, $revealed);
        self::assertSame($target->lookupHash($revealed, PayrollSensitiveField::PERSONAL_IDENTIFIER, $this->supplierId), $sealed['value_hash']);
        try {
            $this->sensitive($this->target)->reveal((string) $sealed['value_ciphertext'], PayrollSensitiveField::PERSONAL_IDENTIFIER, $this->supplierId, $this->identifierId, PayrollRevealPurpose::ANONYMIZATION);
            self::fail('Kopie má být zapečetěná klíčem cíle, ne klíčem instance.');
        } catch (\RuntimeException) {
        }

        $locked = $this->row($this->target, 'SELECT value_ciphertext, value_hash, value_masked FROM payroll_person_identifiers WHERE id = ?', [$lockedIdentifier]);
        $synthetic = $target->reveal((string) $locked['value_ciphertext'], PayrollSensitiveField::PERSONAL_IDENTIFIER, $this->supplierId, $lockedIdentifier, PayrollRevealPurpose::ANONYMIZATION);
        self::assertStringStartsWith('915723', $synthetic, 'Datum narození a pohlaví z karty osoby.');
        self::assertTrue(Pseudonymizer::isValidBirthNumber($synthetic));
        self::assertNotSame('9157230006', $synthetic);
        self::assertSame($target->lookupHash($synthetic, PayrollSensitiveField::PERSONAL_IDENTIFIER, $this->supplierId), $locked['value_hash']);
        self::assertStringEndsWith(substr($synthetic, -2), (string) $locked['value_masked']);

        $account = $this->row($this->target, 'SELECT bank_account_ciphertext FROM payroll_person_accounts WHERE id = ?', [$lockedAccountId]);
        $syntheticAccount = $target->reveal((string) $account['bank_account_ciphertext'], PayrollSensitiveField::BANK_ACCOUNT, $this->supplierId, $lockedAccountId, PayrollRevealPurpose::ANONYMIZATION);
        self::assertStringEndsWith('/0800', $syntheticAccount, 'Kód banky zůstane z masky.');
        self::assertStringNotContainsString('2000145399', $syntheticAccount);
        self::assertSame('0', $this->scalar($this->target, 'SELECT COUNT(*) FROM payroll_registration_a1_profiles WHERE id = ' . $lockedProfileId), 'Nečitelný profil A1 se v kopii smaže, prázdný by registraci rozbil.');
        self::assertSame('0', $this->scalar($this->target, 'SELECT COUNT(*) FROM payroll_person_identifiers WHERE value_ciphertext IN (' . $this->server->quote($readable->ciphertext) . ', ' . $this->server->quote($lockedNumber->ciphertext) . ')'));
    }

    public function testRejectsKeyFileWithoutKeys(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'anonkeys');
        self::assertIsString($file);
        $this->keyFiles[] = $file;
        file_put_contents($file, "<?php return ['app' => ['url' => 'https://example.test']];");
        $this->expectException(\InvalidArgumentException::class);
        AnonymizationService::keyOverrides($file);
    }

    public function testCopyContainsNoOriginalIdentifiersAndKeepsAmounts(): void
    {
        $cloner = new DatabaseCloner($this->server);
        $plan = $cloner->plan($this->testDatabase);
        $cloner->copyTables($plan, $this->source, static function (): void {});
        $cloner->finalize($plan, $this->source);
        $this->seedSource();
        $cloudSourceKey = str_repeat('a', 64);
        $this->server->prepare("INSERT INTO purchase_invoice_cloud_settings (supplier_id, provider, revision, config_json, credential_enc, enabled)
            VALUES (?, 'sharepoint', ?, ?, 'synthetic-cloud-credential', 1)")
            ->execute([$this->supplierId, str_repeat('b', 32), '{"folder":"synthetic-cloud-folder"}']);
        $this->server->prepare("INSERT INTO purchase_invoice_cloud_tokens (supplier_id, source_key, refresh_token_enc)
            VALUES (?, ?, 'synthetic-cloud-token')")
            ->execute([$this->supplierId, $cloudSourceKey]);
        $this->server->prepare("INSERT INTO purchase_invoice_cloud_items (supplier_id, source_key, item_id, revision_key, status)
            VALUES (?, ?, 'synthetic-cloud-item', ?, 'archived')")
            ->execute([$this->supplierId, $cloudSourceKey, str_repeat('c', 64)]);
        $report = (new AnonymizationService($this->config))->run(
            new AnonymizationOptions(source: $this->source, target: $this->target, seed: 'integration'),
            static function (): void {},
        );

        foreach (['purchase_invoice_cloud_settings', 'purchase_invoice_cloud_tokens', 'purchase_invoice_cloud_items'] as $table) {
            self::assertGreaterThan(0, (int) $this->scalar($this->source, 'SELECT COUNT(*) FROM ' . $table));
            self::assertSame('0', $this->scalar($this->target, 'SELECT COUNT(*) FROM ' . $table));
        }
        self::assertGreaterThan(0, array_sum($report['changed_rows']));
        $history = json_encode($this->server->query('SELECT description FROM ' . DatabaseCloner::quote($this->target) . '.journal_entries FOR SYSTEM_TIME ALL')->fetchAll(PDO::FETCH_COLUMN), JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Úhrada od ', $history);
        self::assertStringNotContainsString(self::EMAIL, $history, 'Historie verzované tabulky nesmí v kopii nést původní hodnoty.');
        self::assertContains('journal_entries', $plan['system_versioned'], 'Verzovanou tabulku pozná plán podle definice.');
        $dump = $this->tableTexts($this->target, ['clients', 'client_bank_accounts', 'payroll_employees', 'activity_log', 'supplier', 'users']);
        foreach ([self::COMPANY, 'Zkušební Montáže', self::PERSON, 'Zkušebnová', self::EMAIL, self::ACCOUNT, $this->ico, $this->birthNumber, str_replace('/', '', $this->birthNumber), self::MEMBER_NUMBER] as $needle) {
            self::assertStringNotContainsString($needle, $dump, "V kopii zůstal originální údaj {$needle}.");
        }
        $audit = $this->server->query('SELECT action, payload FROM ' . DatabaseCloner::quote($this->target) . ".activity_log WHERE action LIKE 'nonprofit\\_membership\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertCount(3, $audit, 'Audit oprav členské evidence zůstává v kopii, jen bez původních údajů.');
        self::assertSame([7], json_decode((string) $audit[MembershipCorrectionService::AUDIT_MEMBER_DELETE], true)['rejected_batch_ids']);

        $client = $this->row($this->target, 'SELECT company_name, ic, dic, main_email, note, email_subject_format, email_attachment_name_format FROM clients WHERE id = ?', [$this->clientId]);
        self::assertStringEndsWith('s.r.o.', (string) $client['company_name']);
        self::assertTrue(Pseudonymizer::isValidIco((string) $client['ic']));
        self::assertSame('CZ' . $client['ic'], $client['dic']);
        self::assertStringEndsWith('@' . Pseudonymizer::EMAIL_DOMAIN, (string) $client['main_email']);
        self::assertStringContainsString((string) $client['ic'], (string) $client['note'], 'IČO v poznámce má dostat tentýž pseudonym.');
        self::assertStringContainsString('{DUZP_MM}/{DUZP_YYYY}', (string) $client['email_subject_format'], 'Zástupné znaky formátu mají zůstat.');
        self::assertStringContainsString('{VS}', (string) $client['email_attachment_name_format']);

        $account = $this->row($this->target, 'SELECT account_number, account_key FROM client_bank_accounts WHERE client_id = ?', [$this->clientId]);
        self::assertTrue(Pseudonymizer::isValidAccountPart((string) $account['account_number']));
        self::assertSame(ltrim((string) $account['account_number'], '0'), $account['account_key']);

        $employee = $this->row($this->target, 'SELECT birth_number, full_name FROM payroll_employees WHERE id = ?', [$this->employeeId]);
        self::assertSame(substr($this->birthNumber, 0, 6), substr((string) $employee['birth_number'], 0, 6));
        self::assertTrue(Pseudonymizer::isValidBirthNumber((string) $employee['birth_number']));
        $sealed = $this->row($this->target, 'SELECT value_ciphertext, value_hash, value_masked FROM payroll_person_identifiers WHERE id = ?', [$this->identifierId]);
        $sensitive = $this->sensitive($this->target);
        $revealed = $sensitive->reveal((string) $sealed['value_ciphertext'], PayrollSensitiveField::PERSONAL_IDENTIFIER, $this->supplierId, $this->identifierId, PayrollRevealPurpose::ANONYMIZATION);
        self::assertSame($employee['birth_number'], $revealed, 'Šifrované a otevřené rodné číslo mají dostat týž pseudonym.');
        self::assertSame($sensitive->lookupHash($revealed, PayrollSensitiveField::PERSONAL_IDENTIFIER, $this->supplierId), $sealed['value_hash']);

        self::assertSame(
            $this->scalar($this->source, 'SELECT SUM(total) FROM (SELECT COALESCE(SUM(amount), 0) AS total FROM journal_entry_lines UNION ALL SELECT COALESCE(SUM(total_with_vat), 0) FROM invoices) x'),
            $this->scalar($this->target, 'SELECT SUM(total) FROM (SELECT COALESCE(SUM(amount), 0) AS total FROM journal_entry_lines UNION ALL SELECT COALESCE(SUM(total_with_vat), 0) FROM invoices) x'),
        );
        self::assertSame('0', $this->scalar($this->target, 'SELECT COUNT(*) FROM sessions'));
        self::assertSame(
            count(TriggerMetadata::read($this->server, $this->source)),
            count(TriggerMetadata::read($this->server, $this->target)),
        );
        $modes = fn (string $schema): array => [
            array_column(TriggerMetadata::read($this->server, $schema), 'SQL_MODE', 'TRIGGER_NAME'),
            $this->server->query('SELECT ROUTINE_NAME, SQL_MODE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ' . $this->server->quote($schema) . ' ORDER BY ROUTINE_NAME')->fetchAll(PDO::FETCH_KEY_PAIR),
        ];
        self::assertSame($modes($this->testDatabase), $modes($this->source), 'Trigger a rutina kopie musí běžet pod sql_mode originálu.');
        self::assertSame($modes($this->source), $modes($this->target));
        self::assertNotFalse($this->scalar($this->target, "SELECT v FROM app_meta WHERE k = 'anonymized_clone'"));

        $chain = new ActivityLogHashChain(new Connection($this->targetConfig($this->target)));
        self::assertTrue($chain->verify()['ok'], 'Auditní stopa kopie musí být po pseudonymizaci znovu zapečetěná.');

        self::assertSame(self::COMPANY, $this->scalar($this->source, 'SELECT company_name FROM clients WHERE id = ' . $this->clientId), 'Originál se nesmí změnit.');
    }

    public function testRefusesToOverwriteForeignDatabaseAndLiveDatabase(): void
    {
        $this->server->exec('CREATE DATABASE ' . DatabaseCloner::quote($this->source));
        $service = new AnonymizationService($this->config);
        $this->server->exec('CREATE DATABASE ' . DatabaseCloner::quote($this->target));
        try {
            $service->run(new AnonymizationOptions(source: $this->source, target: $this->target, replace: true), static function (): void {});
            self::fail('Databázi bez značky anonymizované kopie přepsat nesmí.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('není anonymizovaná kopie', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $service->run(new AnonymizationOptions(source: $this->source, target: (string) $this->config->get('db.name')), static function (): void {});
    }

    /**
     * Chyba po kopii tabulek nesmí nechat rozpracovanou kopii a nesmí sáhnout na originál.
     * Testy přepisů jednotlivých grafů běží přes anonymizeCopy() a tuhle vlastnost
     * {@see AnonymizationService::run()} ověřuje jen tenhle test.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['nonprofit_tax_drafts'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['nonprofit_tax_period_records'])]
    public function testFailureAfterCopyDropsPartialTargetAndKeepsSource(string $table): void
    {
        $cloner = new DatabaseCloner($this->server);
        $plan = $cloner->plan($this->testDatabase);
        $cloner->copyTables($plan, $this->source, static function (): void {});
        $this->seedSource();
        $period = (int) $this->scalar($this->source, 'SELECT COALESCE(MIN(id), 0) FROM accounting_periods');
        $this->server->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $this->server->prepare($table === 'nonprofit_tax_drafts'
            ? "INSERT INTO nonprofit_tax_drafts (supplier_id, period_id, source_input_hash, header_json, created_by) VALUES (?, ?, ?, '{}', 1)"
            : "INSERT INTO nonprofit_tax_period_records (supplier_id, period_id, record_hash, posture_key, record_kind, record_key, version_no, state, payload_json)
                VALUES (?, ?, ?, 'rules:non_vpp', 'activity', '1', 1, 'active', '{}')")
            ->execute([$this->supplierId, $period, str_repeat('a', 64)]);
        $this->server->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
        try {
            (new AnonymizationService($this->config))->run(new AnonymizationOptions(source: $this->source, target: $this->target, seed: 'integration'), static function (): void {});
            self::fail('Nepodporované stránkované posouzení musí kopii zastavit.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('stránkovaného daňového posouzení', $e->getMessage());
        }
        $exists = $this->server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $exists->execute([$this->target]);
        self::assertSame(0, (int) $exists->fetchColumn(), 'Rozpracovaná kopie se musí zahodit.');
        self::assertSame(self::COMPANY, $this->scalar($this->source, 'SELECT company_name FROM clients WHERE id = ' . $this->clientId));
    }

    /**
     * Anonymizace na místě dělá s kopií bez triggerů totéž co run() mezi kopií tabulek
     * a triggery. Databázi s triggery ani živou databázi instance nepřepíše.
     */
    public function testAnonymizeCopyTransformsTriggerlessCopyAndRefusesLiveOrFinalizedDatabase(): void
    {
        $cloner = new DatabaseCloner($this->server);
        $plan = $cloner->plan($this->testDatabase);
        $cloner->copyTables($plan, $this->source, static function (): void {});
        $this->seedSource();
        $service = new AnonymizationService($this->config);
        $report = $service->anonymizeCopy(new AnonymizationOptions(source: $this->source, target: $this->source, seed: 'integration'), static function (): void {});

        self::assertGreaterThan(0, array_sum($report['changed_rows']));
        $dump = $this->tableTexts($this->source, ['clients', 'client_bank_accounts', 'payroll_employees', 'activity_log', 'supplier', 'users']);
        foreach ([self::COMPANY, self::PERSON, self::EMAIL, self::ACCOUNT, $this->ico, $this->birthNumber] as $needle) {
            self::assertStringNotContainsString($needle, $dump, "V kopii zůstal originální údaj {$needle}.");
        }
        $history = json_encode($this->server->query('SELECT description FROM ' . DatabaseCloner::quote($this->source) . '.journal_entries FOR SYSTEM_TIME ALL')->fetchAll(PDO::FETCH_COLUMN), JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString(self::EMAIL, $history);
        self::assertSame('0', $this->scalar($this->source, 'SELECT COUNT(*) FROM sessions'));
        self::assertNotFalse($this->scalar($this->source, "SELECT v FROM app_meta WHERE k = 'anonymized_clone'"));
        self::assertTrue((new ActivityLogHashChain(new Connection($this->targetConfig($this->source))))->verify()['ok']);
        self::assertSame([], TriggerMetadata::read($this->server, $this->source), 'Triggery zakládá až run().');

        $cloner->finalize($plan, $this->source);
        try {
            $service->anonymizeCopy(new AnonymizationOptions(source: $this->source, target: $this->source), static function (): void {});
            self::fail('Dokončenou databázi s triggery přepsat nesmí.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('triggery', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $live = (string) $this->config->get('db.name');
        $service->anonymizeCopy(new AnonymizationOptions(source: $live, target: $live), static function (): void {});
    }

    private function seedSource(): void
    {
        $pdo = $this->server;
        $pdo->exec('USE ' . DatabaseCloner::quote($this->source));
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $this->supplierId = (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $this->supplierId, 'Testovací databáze nemá firmu (ci-seed.php).');
        $this->ico = '2718281' . Pseudonymizer::icoCheckDigit('2718281');
        for ($serial = 100;; $serial++) {
            $nine = (int) ('855101' . $serial);
            $check = (11 - (($nine * 10) % 11)) % 11;
            if ($check < 10) {
                $this->birthNumber = '855101/' . $serial . $check;
                break;
            }
        }
        $country = (int) $pdo->query('SELECT MIN(id) FROM countries')->fetchColumn();
        $currency = (int) $pdo->query('SELECT MIN(id) FROM currencies')->fetchColumn();

        // Formáty předmětu a názvu PDF (#277) mívají jméno klienta i dodavatele přímo v textu.
        $pdo->prepare('INSERT INTO clients (supplier_id, company_name, ic, dic, street, city, zip, country_id, currency_default_id, main_email, phone, note, email_subject_format, email_attachment_name_format) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->supplierId, self::COMPANY, $this->ico, 'CZ' . $this->ico, 'Zkušební 12', 'Zkušebnice', '123 45', $country, $currency,
                self::EMAIL, '+420 601 234 567', 'Smlouvu podepsala ' . self::PERSON . ', IČO: ' . $this->ico . ', účet ' . self::ACCOUNT . '/0100',
                self::COMPANY . ' {DUZP_MM}/{DUZP_YYYY} pro ' . self::PERSON, 'Faktura ' . $this->ico . ' {VS}']);
        $this->clientId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO client_bank_accounts (supplier_id, client_id, account_number, bank_code, account_key, bank_key) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->supplierId, $this->clientId, self::ACCOUNT, '0100', self::ACCOUNT, '0100']);

        $pdo->prepare('INSERT INTO payroll_employees (supplier_id, full_name, birth_number, address) VALUES (?, ?, ?, ?)')
            ->execute([$this->supplierId, self::PERSON, $this->birthNumber, 'Zkušební 12, 123 45 Zkušebnice']);
        $this->employeeId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO payroll_person_identifiers (supplier_id, employee_id, identifier_type, value_ciphertext, value_hash, value_masked) VALUES (?, ?, 'birth_number', '', ?, '')")
            ->execute([$this->supplierId, $this->employeeId, str_repeat("\0", 32)]);
        $this->identifierId = (int) $pdo->lastInsertId();
        $sealed = $this->sensitive($this->source)->seal($this->birthNumber, PayrollSensitiveField::PERSONAL_IDENTIFIER, $this->supplierId, $this->identifierId);
        $pdo->prepare('UPDATE payroll_person_identifiers SET value_ciphertext = ?, value_hash = ?, value_masked = ? WHERE id = ?')
            ->execute([$sealed->ciphertext, $sealed->lookupHash, $sealed->masked, $this->identifierId]);

        $period = (int) $pdo->query('SELECT COALESCE(MIN(id), 0) FROM accounting_periods')->fetchColumn();
        $pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, source_type, description) VALUES (?, ?, '2026-01-15', 'manual', ?)")
            ->execute([$this->supplierId, $period, 'Úhrada od ' . self::EMAIL]);

        $payload = json_encode(['company_name' => self::COMPANY, 'ic' => $this->ico, 'contact' => self::PERSON . ' <' . self::EMAIL . '>'], JSON_UNESCAPED_UNICODE);
        $pdo->prepare("INSERT INTO activity_log (supplier_id, action, entity_type, entity_id, payload) VALUES (?, 'client.update', 'client', ?, ?)")
            ->execute([$this->supplierId, $this->clientId, $payload]);
        $chain = new ActivityLogHashChain(new Connection($this->targetConfig($this->source)));
        $chain->seal((int) $pdo->lastInsertId());
        // Audit oprav členské evidence (MembershipCorrectionService): členské číslo (klíč membernumber, tvar) a důvod
        // zrušení revize, který se jako ostatní volné texty čistí od osobních údajů (jméno, e-mail), ne celý.
        $membershipAudit = [
            MembershipCorrectionService::AUDIT_MEMBER_UPDATE => ['before' => ['client_id' => $this->clientId, 'member_number' => self::MEMBER_NUMBER],
                'after' => ['client_id' => $this->clientId, 'member_number' => self::MEMBER_NUMBER . '-B']],
            MembershipCorrectionService::AUDIT_MEMBER_DELETE => ['client_id' => $this->clientId, 'member_number' => self::MEMBER_NUMBER . '-C', 'rejected_batch_ids' => [7]],
            MembershipCorrectionService::AUDIT_REVISION_VOID => ['revision_id' => 11, 'revision_no' => 2, 'voiding_revision_id' => 12,
                'reason' => 'Chybně zadal ' . self::PERSON . ' <' . self::EMAIL . '>'],
        ];
        foreach ($membershipAudit as $action => $details) {
            $pdo->prepare("INSERT INTO activity_log (supplier_id, action, entity_type, entity_id, payload) VALUES (?, ?, 'nonprofit_member', 1, ?)")
                ->execute([$this->supplierId, $action, json_encode($details, JSON_UNESCAPED_UNICODE)]);
            $chain->seal((int) $pdo->lastInsertId());
        }
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
    }

    /** @param list<string> $tables */
    private function tableTexts(string $schema, array $tables): string
    {
        $out = '';
        foreach ($tables as $table) {
            foreach ($this->server->query('SELECT * FROM ' . DatabaseCloner::quote($schema) . '.' . DatabaseCloner::quote($table))->fetchAll() as $row) {
                $out .= implode("\x1F", array_map(static fn (mixed $v): string => (string) $v, $row)) . "\n";
            }
        }

        return $out;
    }

    /** @param list<mixed> $params @return array<string,mixed> */
    private function row(string $schema, string $sql, array $params): array
    {
        $this->server->exec('USE ' . DatabaseCloner::quote($schema));
        $stmt = $this->server->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        self::assertIsArray($row);

        return $row;
    }

    private function scalar(string $schema, string $sql): string|false
    {
        $this->server->exec('USE ' . DatabaseCloner::quote($schema));
        $value = $this->server->query($sql)->fetchColumn();

        return $value === false ? false : (string) $value;
    }

    private function sensitive(string $schema, ?string $keyFile = null): PayrollSensitiveData
    {
        $config = $this->targetConfig($schema);
        if ($keyFile !== null) {
            $data = $config->all();
            $data['app'] = array_replace($data['app'], AnonymizationService::keyOverrides($keyFile));
            $config = new Config($data, $this->config->dataDir());
        }

        return new PayrollSensitiveData(new SecretEncryption($config), $config);
    }

    private function targetConfig(string $schema): Config
    {
        $data = $this->config->all();
        $data['db']['name'] = $schema;

        return new Config($data, $this->config->dataDir());
    }

    private function keyFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'anonkeys');
        self::assertIsString($file);
        $this->keyFiles[] = $file;
        $keys = ['app' => [
            'pepper' => base64_encode(random_bytes(32)),
            'secret_encryption_key' => base64_encode(random_bytes(32)),
            'payroll_hash_key' => base64_encode(random_bytes(32)),
            'secret_encryption_previous_keys' => [],
        ]];
        file_put_contents($file, '<?php return ' . var_export($keys, true) . ';');

        return $file;
    }

    private function dropDatabases(): void
    {
        foreach ([$this->source, $this->target] as $schema) {
            DatabaseCloner::dropDatabase($this->server, $schema);
        }
    }
}
