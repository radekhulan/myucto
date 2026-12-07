<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax\Return\Golden;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Tax\Return\DppoXmlBuilder;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use PHPUnit\Framework\TestCase;

/**
 * Kontrolní příklady přiznání DPPO (DPPDP9) na korunu.
 *
 * Každý příklad zaúčtuje syntetické doklady skutečnou účtovací službou, sestaví přiznání
 * přes {@see TaxReturnService} (podklady z deníku → výpočet → XML) a porovná řádky
 * s výsledkem spočítaným ručně v komentáři testu. Na rozdíl od jednotkových testů
 * kalkulátoru tu nejde o jednu funkci, ale o celý řetězec, který uživatel v aplikaci
 * použije: zaúčtování, uzávěrkový krok, náhled přiznání a XML pro EPO.
 *
 * Všechno běží v jedné transakci a na konci testu se odvolá.
 */
abstract class DppoGoldenTestCase extends TestCase
{
    protected Connection $db;
    protected \DI\Container $container;
    protected TaxReturnService $returns;
    protected PostingService $posting;
    protected AccountingPeriodRepository $periods;
    protected ClosingService $closing;
    protected int $supplierId = 0;
    protected int $userId = 0;
    protected int $czId = 0;
    protected int $currencyId = 0;
    private int $vatRateId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 6) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
            $this->returns = $this->container->get(TaxReturnService::class);
            $this->posting = $this->container->get(PostingService::class);
            $this->periods = $this->container->get(AccountingPeriodRepository::class);
            $this->closing = $this->container->get(ClosingService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->userId === 0 || $this->czId === 0 || $this->currencyId === 0 || $this->vatRateId === 0) {
            $this->markTestSkipped('Chybí základní data v DB.');
        }
        $pdo->beginTransaction();
        $this->inTx = true;
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    /**
     * Syntetická právnická osoba s podvojným účetnictvím, výchozí osnovou a účetními obdobími.
     *
     * @param list<array{0:int,1:string,2:string}> $periods [fiscal_year, starts_on, ends_on]
     * @return array<int,int> fiscal_year => period_id
     */
    protected function company(string $name, ?string $legalForm, array $periods): array
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id,
                                   taxpayer_type, ic, dic, financial_office_code, cz_nace_code, opr_jmeno, opr_prijmeni, opr_postaveni,
                                   accounting_mode, legal_form)
             VALUES (?, "Zkušební 1", "Vzorov", "10000", ?, "dppo-kontrola@example.com", ?, ?,
                     "po", "12345678", "CZ12345678", "451", "62020", "Jan", "Novák", "jednatel", "double_entry", ?)'
        )->execute([$name, $this->czId, $this->currencyId, $this->vatRateId, $legalForm]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $ids = [];
        foreach ($periods as [$year, $startsOn, $endsOn]) {
            $ids[$year] = $this->periods->create($this->supplierId, $year, $startsOn, $endsOn);
        }
        return $ids;
    }

    /**
     * Zaúčtuje doklad skutečnou účtovací službou (MD/D dvojice).
     *
     * @param list<array{0:string,1:string,2:float|int}> $pairs [MD účet, D účet, částka]
     */
    protected function post(string $date, array $pairs, string $description = 'Syntetický doklad'): int
    {
        $lines = [];
        foreach ($pairs as [$debit, $credit, $amount]) {
            $lines[] = ['account_code' => $debit, 'side' => 'debit', 'amount' => (float) $amount];
            $lines[] = ['account_code' => $credit, 'side' => 'credit', 'amount' => (float) $amount];
        }
        return $this->posting->postDocument($this->supplierId, 'manual', null, $lines, [
            'entry_date' => $date,
            'description' => $description,
            'posted_by' => $this->userId,
            'user_id' => $this->userId,
        ]);
    }

    /**
     * Náhled přiznání s ručními vstupy uloženými stejně jako z formuláře.
     *
     * @param array<string,mixed> $inputs
     * @return array<string,mixed>
     */
    protected function draft(int $year, array $inputs = []): array
    {
        $read = $this->returns->getReturn($this->supplierId, $year, 'po', $this->userId);
        if ($inputs === []) {
            return $read;
        }
        return $this->returns->saveInputs($this->supplierId, $year, 'po', $inputs, $read['return']['row_version'], $this->userId, partial: true);
    }

    /**
     * Řádky přiznání jako číslo řádku → hodnota v Kč.
     *
     * @param array<string,mixed> $return
     * @return array<int,float>
     */
    protected static function lines(array $return): array
    {
        return array_map('floatval', array_column($return['computed']['lines'], 'value', 'line'));
    }

    /**
     * Pracovní XML přiznání: atributy VetaO (řádky II. oddílu) a XSD stav.
     *
     * @return array{xml:string, xsd_status:string, vetaO:array<string,string>, dom:\DOMDocument}
     */
    protected function xml(int $year): array
    {
        $built = $this->returns->previewXml($this->supplierId, $year, 'po');
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML((string) $built['xml']), 'XML přiznání se nedá načíst.');
        $vetaO = [];
        $node = $dom->getElementsByTagName('VetaO')->item(0);
        self::assertInstanceOf(\DOMElement::class, $node, 'XML nemá VetaO (II. oddíl).');
        foreach ($node->attributes as $attr) {
            $vetaO[$attr->name] = $attr->value;
        }
        return ['xml' => (string) $built['xml'], 'xsd_status' => (string) $built['xsd_status'], 'vetaO' => $vetaO, 'dom' => $dom];
    }

    /**
     * Ověří řádky II. oddílu ve výpočtu i v XML (VetaO). Řádek s nulou v XML chybět smí.
     *
     * @param array<string,mixed> $return
     * @param array<int,int> $expected řádek → Kč
     * @param array<string,string> $vetaO
     */
    protected static function assertLines(array $return, array $vetaO, array $expected): void
    {
        $lines = self::lines($return);
        foreach ($expected as $line => $amount) {
            self::assertSame((float) $amount, $lines[$line] ?? 0.0, 'Výpočet: ř. ' . $line);
            $attr = DppoXmlBuilder::LINE_ATTR[$line] ?? null;
            if ($attr === null) {
                continue;
            }
            self::assertSame($amount, (int) ($vetaO[$attr] ?? '0'), 'XML: ř. ' . $line . ' (' . $attr . ')');
        }
    }

    /** @param list<string> $warnings */
    protected static function assertWarningContains(array $warnings, string $needle): void
    {
        foreach ($warnings as $warning) {
            if (str_contains((string) $warning, $needle)) {
                self::assertTrue(true);
                return;
            }
        }
        self::fail('Chybí varování obsahující „' . $needle . '". Varování: ' . implode(' | ', $warnings));
    }

    protected function periodRowVersion(int $periodId): int
    {
        return (int) $this->periods->findById($this->supplierId, $periodId)['row_version'];
    }

    /** @return array{user_id:int, posted_by:int} */
    protected function meta(): array
    {
        return ['user_id' => $this->userId, 'posted_by' => $this->userId];
    }
}
