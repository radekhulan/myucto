<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Action\Payroll\PayrollTaxpayerDeclarationAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\ApiScopeMiddleware;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Security\RoutePermissionMap;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveField;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\PayrollTestContainer;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use ZipArchive;

#[Group('integration')]
final class PayrollTaxpayerDeclarationApiTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PayrollTaxpayerDeclarationAction $action;
    private PayrollSensitiveData $sensitive;
    private int $supplier;
    private int $actor;
    private int $employee;
    private int $other;
    private int $foreign;
    private int $child;
    private int $employment;

    protected function setUp(): void
    {
        $container = PayrollTestContainer::build();
        $this->db = $container->get(Connection::class);
        $this->action = $container->get(PayrollTaxpayerDeclarationAction::class);
        $this->sensitive = $container->get(PayrollSensitiveData::class);
        $pdo = $this->db->pdo();
        $source = (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);
        $pdo->beginTransaction();
        $this->supplier = $this->createIsolatedSupplier($pdo, $source);
        $otherSupplier = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare("UPDATE supplier SET payroll_enabled = 1, company_name = 'Zkušební dílna Řehoř s.r.o.', display_name = 'Dílna',
            street = 'Náměstí 15/7', street_number_pop = '15', street_number_orient = '7', city = 'České Budějovice', zip = '37001' WHERE id = ?")
            ->execute([$this->supplier]);
        $pdo->prepare("INSERT INTO users (email, password_hash, name, role, locale)
            VALUES (?, 'unused-synthetic-hash', 'Zkušební obsluha', 'readonly', 'cs')")
            ->execute(['declarations-' . bin2hex(random_bytes(6)) . '@example.invalid']);
        $this->actor = (int) $pdo->lastInsertId();
        $this->employee = $this->employee($this->supplier, 'Adéla Zkoušková');
        $this->other = $this->employee($this->supplier, 'Zkušební Kolega');
        $this->foreign = $this->employee($otherSupplier, 'Cizí Osoba');

        $pdo->prepare("INSERT INTO payroll_employments
            (supplier_id, employee_id, code, relation_type, status, start_date, actual_start_date, is_primary)
            VALUES (?, ?, 'HPP', 'employment', 'active', '2026-07-01', '2026-07-15', 1)")
            ->execute([$this->supplier, $this->employee]);
        $this->employment = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO payroll_employments
            (supplier_id, employee_id, code, relation_type, status, start_date, is_primary)
            VALUES (?, ?, 'DPP', 'dpp', 'active', '2026-10-01', 0)")
            ->execute([$this->supplier, $this->employee]);
        $identity = $pdo->prepare('INSERT INTO payroll_person_identity_history
            (supplier_id, employee_id, effective_from, effective_to, full_name, first_name, last_name, birth_surname, birth_date, citizenship_country_code)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $identity->execute([$this->supplier, $this->employee, '2026-07-15', '2026-12-31', 'Adéla Původní', 'Adéla', 'Původní', 'Původní', '1953-04-15', 'CZ']);
        $identity->execute([$this->supplier, $this->employee, '2027-01-01', null, 'Adéla Zkoušková', 'Adéla', 'Zkoušková', 'Původní', '1953-04-15', 'CZ']);
        $address = $pdo->prepare("INSERT INTO payroll_person_addresses
            (supplier_id, employee_id, address_type, street_line, city, postal_code, country_code, effective_from, effective_to)
            VALUES (?, ?, 'residence', ?, ?, ?, ?, ?, ?)");
        $address->execute([$this->supplier, $this->employee, 'Staré náměstí 15/7', 'České Budějovice', '37001', 'CZ', '2026-07-15', '2026-12-31']);
        $address->execute([$this->supplier, $this->employee, 'Nábřeží Přemysla Otakara Druhého 3514/198a', 'Jindřichův Hradec', '37701', 'CZ', '2027-01-01', null]);
        $this->identifier('birth_number', '535415/987', PayrollSensitiveField::PERSONAL_IDENTIFIER);
        $pdo->prepare("INSERT INTO payroll_dependants
            (supplier_id, employee_id, relation, full_name, given_name, family_name, birth_date, existence_from)
            VALUES (?, ?, 'child_own', 'Žofie Zkoušková', 'Žofie', 'Zkoušková', '2020-03-19', '2026-07-15')")
            ->execute([$this->supplier, $this->employee]);
        $this->child = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testPreviewUsesEffectiveHistoryAndNeverCopiesClaimsFromEvidence(): void
    {
        $old = $this->call('preview', ['year' => 2026]);
        self::assertSame(200, $old->getStatusCode(), (string) $old->getBody());
        self::assertSame('private, no-store', $old->getHeaderLine('Cache-Control'));
        $payload = $this->json($old);
        self::assertSame(27, $payload['pattern']);
        [$person] = $payload['items'];
        self::assertSame('2026-07-15', $person['effective_on']);
        self::assertSame('Původní', $person['last_name']);
        self::assertSame('Staré náměstí 15/7, České Budějovice', $person['address']);
        self::assertSame('535415/987', $person['birth_number']);
        self::assertSame('37001', $person['postal_code']);
        self::assertSame('Zkušební dílna Řehoř s.r.o.', $person['employer_name']);
        self::assertStringStartsWith('Náměstí 15/7, 37001 České Budějovice', $person['employer_address']);
        self::assertSame(['basic' => false, 'student' => false, 'disability' => 'none', 'ztp_p' => false, 'children' => []], $person['claims']);
        self::assertSame('', $person['children'][0]['birth_date']);
        self::assertSame('Žofie', $person['children'][0]['first_name']);
        self::assertSame(['missing_tax_residence'], $person['warnings']);

        $response = $this->call('preview', ['claims' => [[
            'employee_id' => $this->employee, 'basic' => true, 'student' => true,
            'children' => [['id' => $this->child, 'order' => 1]],
        ]]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $result = $this->json($response);
        self::assertSame(28, $result['pattern']);
        [$current] = $result['items'];
        self::assertSame('2027-01-01', $current['effective_on']);
        self::assertSame('Zkoušková', $current['last_name']);
        self::assertStringContainsString('Nábřeží Přemysla Otakara', $current['address']);
        self::assertSame('Jindřichův Hradec', substr($current['address'], -strlen('Jindřichův Hradec')));
        self::assertSame('37701', $current['postal_code']);
        self::assertTrue($current['claims']['basic']);
        self::assertTrue($current['claims']['student']);
        self::assertSame('2020-03-19', $current['children'][0]['birth_date']);
        self::assertContains('employment_outside_period', $this->json($this->call('preview', ['month_from' => 2, 'month_to' => 3, 'year' => 2026]))['items'][0]['warnings']);
        $this->db->pdo()->prepare("UPDATE supplier SET street_number_pop = '12', street_number_orient = NULL WHERE id = ?")->execute([$this->supplier]);
        self::assertSame($person['employer_address'], $this->json($this->call('preview'))['items'][0]['employer_address']);
        $this->db->pdo()->prepare("UPDATE supplier SET company_name = '', street = 'Náměstí', street_number_pop = '15', street_number_orient = '7' WHERE id = ?")->execute([$this->supplier]);
        [$noLegalName] = $this->json($this->call('preview'))['items'];
        self::assertSame('Dílna', $noLegalName['employer_name']);
        self::assertContains('missing_employer_name', $noLegalName['warnings']);
        self::assertSame($person['employer_address'], $noLegalName['employer_address']);
        $this->assertNoEvidenceChanges();
    }

    public function testNonresidentUsesItsOwnTaxCountryAndRegistrationProof(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE payroll_person_identity_history SET citizenship_country_code = 'SK'
            WHERE supplier_id = ? AND employee_id = ? AND effective_from = '2027-01-01'")
            ->execute([$this->supplier, $this->employee]);
        $pdo->prepare("UPDATE payroll_person_addresses SET country_code = 'SK', street_line = 'Dunajská 15', city = 'Bratislava', postal_code = '81101'
            WHERE supplier_id = ? AND employee_id = ? AND effective_from = '2027-01-01'")
            ->execute([$this->supplier, $this->employee]);
        $pdo->prepare("INSERT INTO payroll_person_tax_residences
            (supplier_id, employee_id, residence, country_code, effective_from, evidence_reference)
            VALUES (?, ?, 'non-resident', 'SK', '2027-01-01', 'syntetický doklad')")
            ->execute([$this->supplier, $this->employee]);
        $this->identifier('foreign_tax_identifier', 'SK:SYNTHETIC1', PayrollSensitiveField::FOREIGN_TAX_IDENTIFIER);
        $profile = $this->sensitive->seal(json_encode([
            'proof_identity' => ['type_code' => 'P', 'number' => 'SYNTHETIC-PAS', 'country_code' => 'SK'],
            'czech_residence_address' => ['street' => 'Dolní', 'house_number' => '19', 'orientation_number' => '2', 'city' => 'Brno', 'postal_code' => '60200'],
            'tax_residency' => [
                'country_code' => 'SK',
                'identifier' => 'SYNTHETIC2',
                'residence_address' => ['street' => 'Jarná', 'house_number' => '5', 'city' => 'Bratislava', 'postal_code' => '81101', 'country_code' => 'SK'],
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), PayrollSensitiveField::REGISTRATION_A1_PROFILE, $this->supplier, $this->employment);
        $pdo->prepare("INSERT INTO payroll_registration_a1_profiles
            (supplier_id, employee_id, employment_id, effective_on, profile_ciphertext, profile_hash, reference_hash, row_version, status)
            VALUES (?, ?, ?, '2026-07-15', ?, ?, ?, 1, 'verified')")
            ->execute([$this->supplier, $this->employee, $this->employment, $profile->ciphertext, $profile->lookupHash, str_repeat('a', 64)]);

        [$person] = $this->json($this->call('preview'))['items'];
        self::assertTrue($person['nonresident']);
        self::assertSame('SK', $person['citizenship_country_code']);
        self::assertSame('1953-04-15', $person['birth_date']);
        self::assertSame('SK', $person['tax_country']);
        self::assertSame('SYNTHETIC1', $person['tax_id']);
        self::assertSame('SYNTHETIC-PAS', $person['document_number']);
        self::assertSame('Pas', $person['document_type']);
        self::assertSame('SK', $person['document_country']);
        self::assertSame('Dunajská 15, 81101 Bratislava, SK', $person['foreign_address']);
        self::assertSame('Dolní 19/2, Brno', $person['address']);
        self::assertSame('60200', $person['postal_code']);
        self::assertSame([], $person['warnings']);
        $pdo->prepare("DELETE FROM payroll_person_identifiers WHERE supplier_id = ? AND employee_id = ? AND identifier_type = 'foreign_tax_identifier'")
            ->execute([$this->supplier, $this->employee]);
        $pdo->prepare("DELETE FROM payroll_person_addresses WHERE supplier_id = ? AND employee_id = ? AND effective_from = '2027-01-01'")
            ->execute([$this->supplier, $this->employee]);
        [$fromRegistration] = $this->json($this->call('preview'))['items'];
        self::assertSame('SYNTHETIC2', $fromRegistration['tax_id']);
        self::assertSame('Jarná 5, 81101 Bratislava, SK', $fromRegistration['foreign_address']);
        self::assertStringNotContainsString('SYNTHETIC', $this->auditJson());
    }

    public function testPdfAndZipAreUncachedAndDeduplicateEmployeesWithoutChangingEvidence(): void
    {
        $pdf = $this->call('pdf');
        self::assertSame(200, $pdf->getStatusCode());
        self::assertSame('application/pdf', $pdf->getHeaderLine('Content-Type'));
        self::assertSame('private, no-store', $pdf->getHeaderLine('Cache-Control'));
        self::assertStringStartsWith('%PDF-', (string) $pdf->getBody());
        $name = sprintf('prohlaseni-poplatnika-2027-zamestnanec-%d.pdf', $this->employee);
        self::assertSame('attachment; filename="' . $name . '"', $pdf->getHeaderLine('Content-Disposition'));

        $zip = $this->call('zip', ['employee_ids' => [$this->employee, $this->other, $this->employee]]);
        self::assertSame(200, $zip->getStatusCode());
        self::assertSame('application/zip', $zip->getHeaderLine('Content-Type'));
        self::assertSame('private, no-store', $zip->getHeaderLine('Cache-Control'));
        $path = tempnam(sys_get_temp_dir(), 'payroll-declaration-test-');
        self::assertIsString($path);
        try {
            file_put_contents($path, (string) $zip->getBody());
            $archive = new ZipArchive();
            self::assertTrue($archive->open($path, ZipArchive::RDONLY));
            try {
                self::assertSame(2, $archive->numFiles);
                self::assertSame($name, $archive->getNameIndex(0));
                self::assertStringStartsWith('%PDF-', $archive->getFromIndex(0));
                self::assertStringStartsWith('%PDF-', $archive->getFromIndex(1));
            } finally {
                $archive->close();
            }
        } finally {
            unlink($path);
        }
        self::assertStringNotContainsString('535415', $this->auditJson());
        self::assertStringNotContainsString('Zkoušková', $this->auditJson());
        $this->assertNoEvidenceChanges();
    }

    public function testLateDeclarationReachesThePreviewAndThePdf(): void
    {
        self::assertFalse($this->json($this->call('preview'))['late_declaration']);
        self::assertTrue($this->json($this->call('preview', ['late_declaration' => true]))['late_declaration']);

        $pdf = $this->call('pdf', ['late_declaration' => true, 'month_from' => 9]);
        self::assertSame(200, $pdf->getStatusCode());
        $text = (new \Smalot\PdfParser\Parser())->parseContent((string) $pdf->getBody())->getPages()[0]->getText();
        self::assertSame(1, preg_match_all('/^XD\s*$/m', $text));
    }

    public function testRejectsForeignTenantUnprivilegedRoleBearerAndInvalidInput(): void
    {
        foreach (['preview', 'pdf', 'zip'] as $operation) {
            $path = '/api/payroll/taxpayer-declarations/' . $operation;
            $policy = (new RoutePermissionMap())->match('POST', $path);
            self::assertSame('payroll.person.read_sensitive', $policy->key);
            self::assertSame(AccessLevel::READ, $policy->minimum);
            self::assertTrue(ApiScopeMiddleware::isSystemWriteForbidden($path));
            self::assertSame(403, $this->call($operation, privileged: false)->getStatusCode());
            self::assertSame(403, $this->call($operation, method: 'bearer')->getStatusCode());
            self::assertSame(404, $this->call($operation, ['employee_ids' => [$this->foreign]])->getStatusCode());
        }
        self::assertSame(404, $this->call('zip', ['employee_ids' => [$this->employee, $this->foreign]])->getStatusCode());
        self::assertSame(422, $this->call('pdf', ['employee_ids' => [$this->employee, $this->other]])->getStatusCode());
        self::assertSame(422, $this->call('preview', ['year' => 2028])->getStatusCode());
        self::assertSame(422, $this->call('preview', ['month_from' => 8, 'month_to' => 7])->getStatusCode());
        self::assertSame(422, $this->call('preview', ['late_declaration' => 'ano'])->getStatusCode());
        self::assertSame(422, $this->call('preview', ['employee_ids' => array_fill(0, 101, $this->employee)])->getStatusCode());
        self::assertSame(422, $this->call('pdf', ['claims' => [['employee_id' => $this->employee, 'children' => [['id' => PHP_INT_MAX, 'order' => 1]]]]])->getStatusCode());
        self::assertSame(422, $this->call('preview', ['year' => 2026, 'claims' => [['employee_id' => $this->employee, 'student' => true]]])->getStatusCode());
        self::assertSame(422, $this->call('zip', ['claims' => [['employee_id' => $this->employee, 'basic' => true]]])->getStatusCode());
        self::assertSame('', $this->auditJson());
    }

    private function call(string $operation, array $parameters = [], bool $privileged = true, string $method = 'session'): ResponseInterface
    {
        $permissions = ['payroll' => AccessLevel::READ->value];
        if ($privileged) {
            $permissions['payroll.person.read_sensitive'] = AccessLevel::READ->value;
        }
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/payroll/taxpayer-declarations/' . $operation, ['REMOTE_ADDR' => '192.0.2.1'])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'readonly'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $method)
            ->withAttribute(AuthMiddleware::ATTR_API_TOKEN, ['system_write' => true])
            ->withAttribute('auth.effective_role', new EffectiveRole(101, 'Test', 'staff', true, $permissions))
            ->withParsedBody($parameters + ['year' => 2027, 'employee_ids' => [$this->employee]]);

        return $this->action->{$operation}($request, new Response());
    }

    private function employee(int $supplierId, string $name): int
    {
        $this->db->pdo()->prepare("INSERT INTO payroll_employees (supplier_id, full_name, tax_declaration_signed, tax_credit_taxpayer)
            VALUES (?, ?, 0, 1)")->execute([$supplierId, $name]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    private function identifier(string $type, string $value, PayrollSensitiveField $field): void
    {
        $next = (int) $this->db->pdo()->query('SELECT COALESCE(MAX(id), 0) + 1 FROM payroll_person_identifiers')->fetchColumn();
        $sealed = $this->sensitive->seal($value, $field, $this->supplier, $next);
        $this->db->pdo()->prepare('INSERT INTO payroll_person_identifiers
            (id, supplier_id, employee_id, identifier_type, value_ciphertext, value_hash, value_masked) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$next, $this->supplier, $this->employee, $type, $sealed->ciphertext, $sealed->lookupHash, $sealed->masked]);
    }

    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function auditJson(): string
    {
        $statement = $this->db->pdo()->prepare("SELECT payload FROM activity_log WHERE supplier_id = ? AND action LIKE 'payroll.taxpayer_declaration.%'");
        $statement->execute([$this->supplier]);

        return implode(' ', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function assertNoEvidenceChanges(): void
    {
        $statement = $this->db->pdo()->prepare('SELECT tax_declaration_signed, tax_credit_taxpayer FROM payroll_employees WHERE supplier_id = ? AND id = ?');
        $statement->execute([$this->supplier, $this->employee]);
        self::assertSame(['tax_declaration_signed' => 0, 'tax_credit_taxpayer' => 1], $statement->fetch(PDO::FETCH_ASSOC));
        foreach (['payroll_person_tax_declarations', 'payroll_person_tax_credit_claims', 'payroll_person_tax_child_claims', 'payroll_monthly_records'] as $table) {
            $statement = $this->db->pdo()->prepare("SELECT COUNT(*) FROM $table WHERE supplier_id = ? AND employee_id = ?");
            $statement->execute([$this->supplier, $this->employee]);
            self::assertSame(0, (int) $statement->fetchColumn());
        }
    }
}
