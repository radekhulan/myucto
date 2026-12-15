<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\Reports\UnsettledAdvancesAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Accounting\Reports\UnsettledAdvancesService;
use MyInvoice\Tests\Integration\Accounting\Bank\BankPostingTestCase;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Sestava nevyúčtovaných záloh: vydané proformy a přijaté zálohy proti všem cestám čerpání
 * (odpočtové řádky, úhrada v hlavičce konečné faktury, čerpání po dvojicích), stav k datu,
 * izolace firem, srovnání se zálohovým účtem a export.
 */
#[Group('integration')]
final class UnsettledAdvancesReportTest extends BankPostingTestCase
{
    private const END = self::YEAR . '-12-31';

    private UnsettledAdvancesService $report;
    private int $rate21 = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->report = $this->container->get(UnsettledAdvancesService::class);
        $this->rate21 = (int) ($this->db->pdo()->query(
            'SELECT id FROM vat_rates WHERE rate_percent = 21 AND valid_to IS NULL AND is_reverse_charge = 0 ORDER BY id LIMIT 1'
        )->fetchColumn() ?: 0);
        if ($this->rate21 === 0) {
            self::markTestSkipped('Chybí sazba DPH 21 %.');
        }
        $this->db->pdo()->prepare('UPDATE supplier SET is_vat_payer = 1 WHERE id = ?')->execute([$this->supplierId]);
    }

    /**
     * Povinnost daňového dokladu k platbě vzniká dnem úplaty: firma, která plátcem je dnes,
     * ale k úhradě zálohy už nebyla, nemá u zálohy hlásit chybějící DDKP.
     */
    public function testAdvancePaidAfterDeregistrationIsNotMissingTaxDocument(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM supplier_vat_status_history WHERE supplier_id = ?')->execute([$this->supplierId]);
        $this->setVatPayerAt($pdo, $this->supplierId, '1900-01-01', true);
        $this->setVatPayerAt($pdo, $this->supplierId, self::YEAR . '-01-01', false);
        $client = $this->client('Odběratel po zrušení registrace');
        $advance = $this->proforma('UA-PF-DEREG', $client, 1000.00);
        $this->payment($advance, 1000.00);

        $res = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $client]);
        $byId = array_column($res['items'], null, 'id');
        self::assertFalse($res['vat_payer'], 'K datu přehledu firma plátcem není.');
        self::assertSame(UnsettledAdvancesService::STATE_PAID, $byId[$advance]['state'], 'Úhrada mimo registraci DDKP nevyžaduje.');
    }

    public function testIssuedAdvancesAcrossAllDrawdownPaths(): void
    {
        $client = $this->client('Odběratel záloh UA');

        // Plně vyúčtovaná fakturou z proformy (odpočet DDKP řádkem, vazba hlavičkou) — v sestavě není.
        $full = $this->paidProforma('UA-PF-FULL', $client, 1000.00, 210.00, withTaxDocument: true);
        $this->finalInvoice('UA-FV-FULL', $client, $full, [[-1000.00, -210.00, null]]);

        // Částečně čerpaná fakturou s víc zálohami (vyznačený odpočtový řádek, bez vazby hlavičkou).
        $partial = $this->paidProforma('UA-PF-PART', $client, 1000.00, 210.00, withTaxDocument: true);
        $this->finalInvoice('UA-FV-PART', $client, null, [[-500.00, -105.00, $partial]]);

        // Uhrazená s DDKP, nečerpaná.
        $notDrawn = $this->paidProforma('UA-PF-DDKP', $client, 1000.00, 210.00, withTaxDocument: true);

        // Uhrazená z poloviny bez DDKP.
        $noTaxDoc = $this->proforma('UA-PF-NOTD', $client, 1000.00);
        $this->payment($noTaxDoc, 500.00);

        // Neuhrazená bez konečné faktury (jen s přepínačem) a neuhrazená nahrazená fakturou (nikdy).
        $unpaid = $this->proforma('UA-PF-UNPAID', $client, 800.00);
        $superseded = $this->proforma('UA-PF-SUPER', $client, 700.00);
        $this->finalInvoice('UA-FV-SUPER', $client, $superseded, []);

        // Uhrazená bez DDKP vyúčtovaná úhradou v hlavičce (Vystavit fakturu k záloze) — v sestavě není.
        $header = $this->proforma('UA-PF-HEAD', $client, 300.00);
        $this->payment($header, 300.00);
        $this->finalInvoice('UA-FV-HEAD', $client, $header, [], advancePaid: 300.00);

        // Čerpání po dvojicích ze saldokonta: platí od zaúčtování konečné faktury.
        $pair = $this->proforma('UA-PF-PAIR', $client, 400.00);
        $this->payment($pair, 400.00);
        $pairFinal = $this->finalInvoice('UA-FV-PAIR', $client, null, []);
        $this->postPredpis('invoice', $pairFinal, '311', '602', 1000.00);
        $this->db->pdo()->prepare(
            "INSERT INTO invoice_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source)
             VALUES (?, ?, ?, 150, 'saldo')"
        )->execute([$this->supplierId, $pairFinal, $pair]);

        $res = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $client]);
        $byId = array_column($res['items'], null, 'id');
        self::assertArrayNotHasKey($full, $byId, 'Plně vyúčtovaná záloha v sestavě není.');
        self::assertArrayNotHasKey($header, $byId, 'Záloha vyúčtovaná úhradou v hlavičce faktury v sestavě není.');
        self::assertArrayNotHasKey($unpaid, $byId, 'Neuhrazená záloha jen s přepínačem.');
        self::assertArrayNotHasKey($superseded, $byId);
        self::assertSame([$partial, $notDrawn, $noTaxDoc, $pair], array_column($res['items'], 'id'), 'Řazení podle data vystavení a id.');

        $p = $byId[$partial];
        self::assertSame(UnsettledAdvancesService::STATE_PARTIALLY_DRAWN, $p['state']);
        self::assertEqualsWithDelta(605.00, $p['drawn'], 0.001);
        self::assertEqualsWithDelta(605.00, $p['remaining'], 0.001);
        self::assertEqualsWithDelta(500.00, $p['remaining_base'], 0.001);
        self::assertEqualsWithDelta(105.00, $p['remaining_vat'], 0.001);
        self::assertEqualsWithDelta(500.00, $p['remaining_on_account'], 0.001, 'Na 324 zbývá základ, daň DDKP je na 343.');
        self::assertSame(['UA-DD-UA-PF-PART'], array_column($p['tax_documents'], 'number'));
        self::assertSame(['UA-FV-PART'], array_column($p['finals'], 'number'));
        self::assertSame(self::YEAR . '-06-15', $p['paid_on']);

        self::assertSame(UnsettledAdvancesService::STATE_PAID_WITH_TAX_DOCUMENT, $byId[$notDrawn]['state']);
        self::assertEqualsWithDelta(1210.00, $byId[$notDrawn]['remaining'], 0.001);
        self::assertEqualsWithDelta(1000.00, $byId[$notDrawn]['remaining_czk'], 0.001);

        self::assertSame(UnsettledAdvancesService::STATE_PAID_WITHOUT_TAX_DOCUMENT, $byId[$noTaxDoc]['state']);
        self::assertEqualsWithDelta(500.00, $byId[$noTaxDoc]['remaining'], 0.001);
        self::assertEqualsWithDelta(500.00, $byId[$noTaxDoc]['unpaid'], 0.001);
        self::assertNull($byId[$noTaxDoc]['remaining_base'], 'Bez DDKP se základ a daň nerozpadají.');

        self::assertSame(UnsettledAdvancesService::STATE_PARTIALLY_DRAWN, $byId[$pair]['state']);
        self::assertEqualsWithDelta(250.00, $byId[$pair]['remaining'], 0.001, 'Čerpání ze saldokonta 150 z uhrazených 400.');
        self::assertSame(['UA-FV-PAIR'], array_column($byId[$pair]['finals'], 'number'));

        self::assertSame(4, $res['total']);
        self::assertCount(1, $res['totals']);
        self::assertSame('CZK', $res['totals'][0]['currency']);
        self::assertEqualsWithDelta(605.00 + 1210.00 + 500.00 + 250.00, $res['totals'][0]['remaining'], 0.001);

        $withUnpaid = $this->report->build($this->supplierId,
            ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $client, 'include_unpaid' => true]);
        $ids = array_column($withUnpaid['items'], 'state', 'id');
        self::assertSame(UnsettledAdvancesService::STATE_UNPAID, $ids[$unpaid] ?? null, 'S přepínačem i neuhrazená záloha.');
        self::assertArrayNotHasKey($superseded, $ids, 'Neuhrazenou zálohu nahrazenou fakturou neukazuje ani přepínač.');
        self::assertEqualsWithDelta(800.00, array_column($withUnpaid['items'], null, 'id')[$unpaid]['unpaid'], 0.001);

        $page = $this->report->build($this->supplierId,
            ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $client, 'sort' => 'remaining', 'dir' => 'desc'], 2, 2);
        self::assertSame([$noTaxDoc, $pair], array_column($page['items'], 'id'), 'Druhá stránka řazená podle zbytku.');
        self::assertSame(4, $page['total'], 'Součty a počet platí pro celý filtr, ne stránku.');
    }

    public function testAsOfDateCutsPaymentsTaxDocumentsAndDrawdowns(): void
    {
        $client = $this->client('Odběratel k datu UA');
        $advance = $this->paidProforma('UA-PF-ASOF', $client, 1000.00, 210.00, withTaxDocument: true);
        $this->finalInvoice('UA-FV-ASOF', $client, $advance, [[-1000.00, -210.00, null]]);

        $before = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::YEAR . '-06-10', 'partner_id' => $client]);
        self::assertSame([], $before['items'], 'Před úhradou záloha bez přepínače není.');
        $beforeUnpaid = $this->report->build($this->supplierId,
            ['side' => 'issued', 'as_of' => self::YEAR . '-06-10', 'partner_id' => $client, 'include_unpaid' => true]);
        self::assertSame(UnsettledAdvancesService::STATE_UNPAID, $beforeUnpaid['items'][0]['state'] ?? null,
            'Konečná faktura vystavená až po datu zálohu k datu nenahrazuje.');

        $between = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::YEAR . '-06-17', 'partner_id' => $client]);
        self::assertCount(1, $between['items']);
        self::assertSame(UnsettledAdvancesService::STATE_PAID_WITH_TAX_DOCUMENT, $between['items'][0]['state']);
        self::assertEqualsWithDelta(1210.00, $between['items'][0]['remaining'], 0.001);
        self::assertSame(2, $between['items'][0]['age_days'], 'Stáří od úhrady k datu sestavy.');
        self::assertSame([], $between['items'][0]['finals']);

        $after = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $client]);
        self::assertSame([], $after['items'], 'Po vyúčtování k datu konečné faktury záloha zmizí.');

        $old = $this->report->build($this->supplierId,
            ['side' => 'issued', 'as_of' => self::YEAR . '-06-17', 'partner_id' => $client, 'min_age' => 3]);
        self::assertSame([], $old['items'], 'Filtr minimálního stáří.');
    }

    public function testReceivedAdvancesMirrorIssuedSide(): void
    {
        $vendor = $this->client('Dodavatel záloh UA');

        // Záloha s DDKP plně odečtená řádkem konečné faktury — v sestavě není.
        $full = $this->purchaseAdvance('UA-ZF-FULL', $vendor, 1210.00, paid: true);
        $this->purchaseTaxDocument('UA-PDD-FULL', $vendor, $full, 1000.00, 210.00);
        $fullFinal = $this->purchaseFinal('UA-PF-FULL', $vendor, 2420.00, $full);
        $this->purchaseItem($fullFinal, -1000.00, -210.00, $full);

        // Bez DDKP, konečná faktura odečte v hlavičce jen část.
        $headerPart = $this->purchaseAdvance('UA-ZF-HEAD', $vendor, 500.00, paid: true);
        $this->purchaseFinal('UA-PF-HEAD', $vendor, 200.00, $headerPart, advancePaid: 200.00);

        // Uhrazená bez DDKP, nečerpaná.
        $open = $this->purchaseAdvance('UA-ZF-OPEN', $vendor, 300.00, paid: true);

        // Samostatný DDKP jako záloha, nečerpaný.
        $standalone = $this->purchaseAdvance('UA-ZF-DDKP', $vendor, 121.00, paid: true, kind: 'tax_document', base: 100.00, vat: 21.00);

        // Konečná faktura s víc zálohami čerpá řádkem document.
        $shared = $this->purchaseAdvance('UA-ZF-DOC', $vendor, 1000.00, paid: true);
        $multi = $this->purchaseFinal('UA-PF-DOC', $vendor, 400.00, null);
        $this->db->pdo()->prepare(
            "INSERT INTO purchase_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, amount_foreign, source)
             VALUES (?, ?, ?, 400, 400, 'document')"
        )->execute([$this->supplierId, $multi, $shared]);

        // Neuhrazená bez vyúčtování.
        $unpaid = $this->purchaseAdvance('UA-ZF-UNPAID', $vendor, 900.00, paid: false);

        $res = $this->report->build($this->supplierId, ['side' => 'received', 'as_of' => self::END, 'partner_id' => $vendor]);
        $byId = array_column($res['items'], null, 'id');
        self::assertArrayNotHasKey($full, $byId);
        self::assertArrayNotHasKey($unpaid, $byId);
        self::assertEqualsWithDelta(300.00, $byId[$headerPart]['remaining'], 0.001);
        self::assertSame(UnsettledAdvancesService::STATE_PARTIALLY_DRAWN, $byId[$headerPart]['state']);
        self::assertSame(['UA-PF-HEAD'], array_column($byId[$headerPart]['finals'], 'number'));
        self::assertEqualsWithDelta(300.00, $byId[$open]['remaining'], 0.001);
        self::assertSame(UnsettledAdvancesService::STATE_PAID, $byId[$open]['state'], 'Dodavatel bez známého plátcovství: bez výtky DDKP.');
        self::assertSame(UnsettledAdvancesService::STATE_PAID_WITH_TAX_DOCUMENT, $byId[$standalone]['state']);
        self::assertEqualsWithDelta(121.00, $byId[$standalone]['remaining'], 0.001);
        self::assertEqualsWithDelta(100.00, $byId[$standalone]['remaining_base'], 0.001);
        self::assertEqualsWithDelta(21.00, $byId[$standalone]['remaining_vat'], 0.001);
        self::assertEqualsWithDelta(100.00, $byId[$standalone]['remaining_on_account'], 0.001, 'Na 314 zbývá základ DDKP.');
        self::assertEqualsWithDelta(600.00, $byId[$shared]['remaining'], 0.001);
        self::assertSame(['UA-PF-DOC'], array_column($byId[$shared]['finals'], 'number'));

        $withUnpaid = $this->report->build($this->supplierId,
            ['side' => 'received', 'as_of' => self::END, 'partner_id' => $vendor, 'include_unpaid' => true]);
        self::assertContains($unpaid, array_column($withUnpaid['items'], 'id'));

        $issued = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $vendor]);
        self::assertSame([], $issued['items'], 'Přijaté zálohy na vydané straně nejsou.');
    }

    public function testCurrencyFilterAndTotalsPerCurrency(): void
    {
        $client = $this->client('Odběratel měny UA');
        $eurId = (int) ($this->db->pdo()->query(
            "SELECT id FROM currencies WHERE supplier_id = {$this->supplierId} AND code = 'EUR' ORDER BY id LIMIT 1"
        )->fetchColumn() ?: 0) ?: $this->currencyRow($this->supplierId, 'EUR');
        $czk = $this->proforma('UA-PF-CZK', $client, 300.00);
        $this->payment($czk, 300.00);
        $eur = $this->proforma('UA-PF-EUR', $client, 100.00, currencyId: $eurId);
        $this->db->pdo()->prepare('UPDATE invoices SET exchange_rate = 25 WHERE id = ?')->execute([$eur]);
        $this->payment($eur, 100.00);

        $all = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $client]);
        self::assertSame(['CZK', 'EUR'], array_column($all['totals'], 'currency'), 'Součty po měnách, CZK první.');
        $byId = array_column($all['items'], null, 'id');
        self::assertSame('EUR', $byId[$eur]['currency']);
        self::assertEqualsWithDelta(2500.00, $byId[$eur]['remaining_czk'], 0.001, 'Přepočet kurzem dokladu.');

        $onlyEur = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $client, 'currency' => 'EUR']);
        self::assertSame([$eur], array_column($onlyEur['items'], 'id'));
        self::assertSame(['EUR'], array_column($onlyEur['totals'], 'currency'));
    }

    public function testOtherCompanyAdvancesAreInvisible(): void
    {
        $client = $this->client('Odběratel izolace UA');
        $own = $this->proforma('UA-PF-OWN', $client, 100.00);
        $this->payment($own, 100.00);

        $other = $this->cloneSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, language, currency_default_id, is_customer)
             VALUES (?, "Cizí odběratel UA", "Test 1", "Praha", "11000", ?, "cs", ?, 1)'
        )->execute([$other, $this->czId, $this->currencyId]);
        $foreignClient = (int) $pdo->lastInsertId();
        $foreign = $this->proforma('UA-PF-FOREIGN', $foreignClient, 999.00, supplierId: $other);
        $this->payment($foreign, 999.00, $other);
        // Čerpání cizí firmy nesmí ubrat vlastní zálohu, ani když ukazuje na její id.
        $foreignFinal = $this->finalInvoice('UA-FV-FOREIGN', $foreignClient, null, [], supplierId: $other);
        $pdo->prepare(
            "INSERT INTO invoice_advance_deductions (supplier_id, final_invoice_id, advance_invoice_id, amount, source)
             VALUES (?, ?, ?, 100, 'import')"
        )->execute([$other, $foreignFinal, $own]);

        $mine = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END]);
        $ids = array_column($mine['items'], 'id');
        self::assertContains($own, $ids);
        self::assertNotContains($foreign, $ids, 'Záloha jiné firmy v sestavě není.');
        self::assertEqualsWithDelta(100.00, array_column($mine['items'], null, 'id')[$own]['remaining'], 0.001);
        self::assertSame([], $this->report->build($this->supplierId,
            ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $foreignClient])['items'], 'Ani filtrem na cizího odběratele.');

        $theirs = $this->report->build($other, ['side' => 'issued', 'as_of' => self::END]);
        self::assertSame([$foreign], array_column($theirs['items'], 'id'));
    }

    public function testReconciliationAgainstAdvanceAccount(): void
    {
        // Srovnání běží přes celou firmu; testovací DB může mít vlastní historii, proto se ověřují přírůstky.
        $baseline = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END])['reconciliation'];
        self::assertNotNull($baseline);
        self::assertSame('324', $baseline['account_code']);

        $client = $this->client('Odběratel rekonciliace UA');
        $advance = $this->paidProforma('UA-PF-REC', $client, 1000.00, 210.00, withTaxDocument: true);
        $taxDocument = (int) $this->db->pdo()->query(
            "SELECT id FROM invoices WHERE parent_invoice_id = {$advance} AND invoice_type = 'tax_document'"
        )->fetchColumn();
        $this->postPredpis('bank', $advance, '311', '324', 1210.00);
        $this->postPredpis('invoice', $taxDocument, '324', '343', 210.00);

        $recon = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $client])['reconciliation'];
        self::assertEqualsWithDelta($baseline['balance'] + 1000.00, $recon['balance'], 0.001, 'Na 324 zůstává základ zálohy.');
        self::assertEqualsWithDelta($baseline['documents_total_czk'] + 1000.00, $recon['documents_total_czk'], 0.001,
            'Doklady se srovnávají zůstatkem na účtu 324 (bez DPH z DDKP), ne filtrem.');
        self::assertEqualsWithDelta($baseline['difference'], $recon['difference'], 0.001);

        $this->postPredpis('invoice', $advance, '311', '324', 100.00);
        $recon = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END])['reconciliation'];
        self::assertEqualsWithDelta($baseline['difference'] + 100.00, $recon['difference'], 0.001, 'Rozdíl se jen hlásí, nic se neopravuje.');
        self::assertFalse($recon['matches'] && abs($baseline['difference']) < 0.01);

        $received = $this->report->build($this->supplierId, ['side' => 'received', 'as_of' => self::END]);
        self::assertSame('314', $received['reconciliation']['account_code']);

        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'tax_evidence' WHERE id = ?")->execute([$this->supplierId]);
        $taxEvidence = $this->report->build($this->supplierId, ['side' => 'issued', 'as_of' => self::END, 'partner_id' => $client]);
        self::assertNull($taxEvidence['reconciliation'], 'Daňová evidence zálohový účet nevede.');
        self::assertCount(1, $taxEvidence['items'], 'Sestava funguje i v daňové evidenci.');
    }

    public function testEndpointValidatesAndExports(): void
    {
        $client = $this->client('Odběratel exportu UA');
        $this->paidProforma('UA-PF-EXP', $client, 1000.00, 210.00, withTaxDocument: true);
        $action = $this->container->get(UnsettledAdvancesAction::class);

        $bad = $this->call($action, 'get', ['side' => 'both']);
        self::assertSame(422, $bad->getStatusCode());
        self::assertSame(422, $this->call($action, 'get', ['as_of' => '2099-02-31'])->getStatusCode());
        self::assertSame(422, $this->call($action, 'get', ['sort' => 'unknown'])->getStatusCode());
        self::assertSame(422, $this->call($action, 'export', ['format' => 'pdf'])->getStatusCode());

        $ok = $this->call($action, 'get', ['side' => 'issued', 'as_of' => self::END, 'partner_id' => (string) $client]);
        self::assertSame(200, $ok->getStatusCode());
        $body = json_decode((string) $ok->getBody(), true);
        self::assertSame('UA-PF-EXP', $body['data']['items'][0]['number'] ?? $body['items'][0]['number'] ?? null);

        $csv = $this->call($action, 'export', ['side' => 'issued', 'as_of' => self::END, 'partner_id' => (string) $client, 'format' => 'csv']);
        self::assertSame(200, $csv->getStatusCode());
        self::assertStringStartsWith('text/csv', $csv->getHeaderLine('Content-Type'));
        $text = (string) $csv->getBody();
        self::assertStringContainsString('UA-PF-EXP', $text);
        self::assertStringContainsString('Uhrazená s DDKP, nečerpaná', $text);
        self::assertStringContainsString('Celkem CZK', $text);
        self::assertStringContainsString('1210,00', $text);

        $xlsx = $this->call($action, 'export', ['side' => 'received', 'as_of' => self::END, 'format' => 'xlsx']);
        self::assertSame(200, $xlsx->getStatusCode());
        self::assertStringStartsWith('PK', (string) $xlsx->getBody(), 'XLSX je zip.');
        self::assertStringContainsString('nevyuctovane-zalohy-prijate-' . self::END . '.xlsx', $xlsx->getHeaderLine('Content-Disposition'));
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    /** @param array<string,string> $query */
    private function call(UnsettledAdvancesAction $action, string $method, array $query): \Psr\Http\Message\ResponseInterface
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/accounting/reports/unsettled-advances')
            ->withQueryParams($query)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant']);
        $resp = $action->{$method}($req, new Psr7Response());
        $resp->getBody()->rewind();
        return $resp;
    }

    private function proforma(string $vs, int $client, float $total, float $base = 0.0, float $vat = 0.0, ?int $supplierId = null, ?int $currencyId = null): int
    {
        $sid = $supplierId ?? $this->supplierId;
        $currency = $currencyId ?? $this->currencyId;
        $base = $base > 0 ? $base : $total;
        $this->db->pdo()->prepare(
            "INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date, currency_id, reverse_charge,
                 total_without_vat, total_vat, total_with_vat, paid_total, status, vat_classification_code, created_by)
             VALUES (?, ?, 'proforma', ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, 'issued', '1', ?)"
        )->execute([$sid, $vs, $client, self::YEAR . '-06-01', self::YEAR . '-06-01', self::YEAR . '-06-14', $currency,
            $base, $vat, $total, $this->userId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function paidProforma(string $vs, int $client, float $base, float $vat, bool $withTaxDocument): int
    {
        $id = $this->proforma($vs, $client, $base + $vat, $base, $vat);
        $this->payment($id, $base + $vat);
        if ($withTaxDocument) {
            $this->db->pdo()->prepare(
                "INSERT INTO invoices
                    (supplier_id, varsymbol, invoice_type, parent_invoice_id, client_id, issue_date, tax_date, due_date, currency_id,
                     reverse_charge, total_without_vat, total_vat, total_with_vat, paid_total, status, vat_classification_code, created_by)
                 VALUES (?, ?, 'tax_document', ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, 'paid', '1', ?)"
            )->execute([$this->supplierId, 'UA-DD-' . $vs, $id, $client, self::YEAR . '-06-15', self::YEAR . '-06-15', self::YEAR . '-06-15',
                $this->currencyId, $base, $vat, $base + $vat, $this->userId]);
            $this->item((int) $this->db->pdo()->lastInsertId(), $base, $vat, null);
        }
        return $id;
    }

    private function payment(int $invoiceId, float $amount, ?int $supplierId = null): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, source) VALUES (?, ?, ?, ?, 'CZK', 'manual')"
        )->execute([$supplierId ?? $this->supplierId, $invoiceId, self::YEAR . '-06-15', $amount]);
        $this->db->pdo()->prepare('UPDATE invoices SET paid_total = paid_total + ?, paid_at = ? WHERE id = ?')
            ->execute([$amount, self::YEAR . '-06-15', $invoiceId]);
    }

    /**
     * Konečná faktura s plněním 2000 + 420 a odpočtovými řádky `$deductions` [základ, DPH, vyznačená záloha].
     *
     * @param list<array{0:float, 1:float, 2:?int}> $deductions
     */
    private function finalInvoice(string $vs, int $client, ?int $parent, array $deductions, float $advancePaid = 0.0, ?int $supplierId = null): int
    {
        $sid = $supplierId ?? $this->supplierId;
        $currency = $this->currencyId;
        $base = 2000.00 + array_sum(array_column($deductions, 0));
        $vat = 420.00 + array_sum(array_column($deductions, 1));
        $this->db->pdo()->prepare(
            "INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, parent_invoice_id, client_id, issue_date, tax_date, due_date, currency_id,
                 reverse_charge, total_without_vat, total_vat, total_with_vat, advance_paid_amount, paid_total, status,
                 vat_classification_code, created_by)
             VALUES (?, ?, 'invoice', ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, 'issued', '1', ?)"
        )->execute([$sid, $vs, $parent, $client, self::YEAR . '-06-20', self::YEAR . '-06-20', self::YEAR . '-07-20', $currency,
            $base, $vat, $base + $vat, $advancePaid, $this->userId]);
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->item($id, 2000.00, 420.00, null);
        foreach ($deductions as [$dBase, $dVat, $advance]) {
            $this->item($id, $dBase, $dVat, $advance);
        }
        return $id;
    }

    private function item(int $invoiceId, float $base, float $vat, ?int $advanceId): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO invoice_items
                (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                 total_without_vat, total_vat, total_with_vat, order_index, vat_classification_code, advance_invoice_id)
             VALUES (?, 'Položka', 1, 'ks', ?, ?, 21, ?, ?, ?, 0, '1', ?)"
        )->execute([$invoiceId, $base, $this->rate21, $base, $vat, $base + $vat, $advanceId]);
    }

    private function purchaseAdvance(string $number, int $vendor, float $total, bool $paid, string $kind = 'advance', float $base = 0.0, float $vat = 0.0): int
    {
        $id = $this->purchaseInvoice($number, $vendor, $total, $kind);
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET issue_date = ?, total_without_vat = ?, total_vat = ?, status = ?, paid_at = ? WHERE id = ?'
        )->execute([self::YEAR . '-06-01', $base > 0 ? $base : $total, $vat, $paid ? 'paid' : 'received',
            $paid ? self::YEAR . '-06-15' : null, $id]);
        return $id;
    }

    private function purchaseTaxDocument(string $number, int $vendor, int $advance, float $base, float $vat): int
    {
        $id = $this->purchaseInvoice($number, $vendor, $base + $vat, 'tax_document');
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET parent_purchase_invoice_id = ?, total_without_vat = ?, total_vat = ?, tax_date = ? WHERE id = ?'
        )->execute([$advance, $base, $vat, self::YEAR . '-06-15', $id]);
        return $id;
    }

    private function purchaseFinal(string $number, int $vendor, float $total, ?int $advance, float $advancePaid = 0.0): int
    {
        $id = $this->purchaseInvoice($number, $vendor, $total);
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET advance_purchase_invoice_id = ?, advance_paid_amount = ?, tax_date = ?, issue_date = ? WHERE id = ?'
        )->execute([$advance, $advancePaid, self::YEAR . '-06-20', self::YEAR . '-06-20', $id]);
        return $id;
    }

    private function purchaseItem(int $purchaseId, float $base, float $vat, ?int $advance): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                 total_without_vat, total_vat, total_with_vat, order_index, vat_classification_code, advance_purchase_invoice_id)
             VALUES (?, 'Odpočet zálohy', 1, 'ks', ?, ?, 21, ?, ?, ?, 1, '40', ?)"
        )->execute([$purchaseId, $base, $this->rate21, $base, $vat, $base + $vat, $advance]);
    }
}
