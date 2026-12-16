<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\MoneyS3;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\MoneyS3ImportRepository;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\Migration\OssMigrationPolicy;
use MyInvoice\Service\Migration\Shared\ForeignCurrencyDecision;
use MyInvoice\Service\Migration\Shared\ForeignCurrencyTakeover;
use MyInvoice\Service\Migration\Shared\MigratedClientCountry;
use MyInvoice\Service\Migration\Shared\MigratedDocumentItem;
use MyInvoice\Service\Migration\Shared\MigratedDocumentWriter;
use MyInvoice\Service\Migration\Shared\MigratedIssuedDocument;
use MyInvoice\Service\Migration\Shared\MigratedPurchaseDocument;
use MyInvoice\Service\Migration\Shared\MigrationHomeCurrency;
use MyInvoice\Service\Migration\Shared\MigrationVatRateLookup;
use MyInvoice\Service\Migration\Shared\VatReturnLineClassifier;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Service\Vat\VatRateResolver;

/**
 * Přijaté (`PFaktury`) a vydané (`VFaktury`) faktury.
 *
 * Money drží základ daně po sazbách (`Zaklad_0` mimo DPH, `Zaklad_1` … `Zaklad_6`),
 * sazby na dokladu (`SazbaDPH1` …) a daň (`DPH_1` …), takže doklad ze staršího roku
 * přijde se sazbou, kterou opravdu měl. Z každé sazby vznikne jedna položka. Ceny jsou
 * vždy bez DPH (`prices_include_vat = 0`) — kdyby se převzaly jako brutto, přepočítaly
 * by se znovu.
 *
 * Doklad zaúčtovaný deníkem z Money ({@see DocumentLinker}) má stav „zaúčtováno" nebo
 * „uhrazeno". **Doklad, jehož daňovou povahu z Money spolehlivě neznáme, se převezme
 * jako koncept k ruční kontrole** ({@see classify()}): neznámý druh dokladu, dobropis
 * zálohy, stornované a neúčtované doklady a členění DPH, které převod nezná. Koncept do
 * DPH evidence ani do účtování nevstoupí, dokud ho účetní neopraví a nepotvrdí — hádat
 * by znamenalo zálohu vedle konečné faktury započíst do DPH dvakrát nebo přenesenou
 * daňovou povinnost vykázat jako tuzemské plnění.
 *
 * **Doklad v cizí měně koncept není**: Money drží základ i daň po sazbách v Kč (kurzem,
 * kterým doklad zaúčtovalo a vykázalo v přiznání) i v měně dokladu (`ValutyZakN`,
 * `ValutyDPHN`, kurz `Kurs` za `PocetJedn`). V měně a kurzu dokladu se převezme jen tehdy,
 * když částky v měně kurzem dají přesně Kč z Money ({@see ForeignCurrencyTakeover}) -
 * částky DPH jsou pak pořád přesně ty, které Money vykázalo. Jinak (a u samovyměření)
 * se převezme v Kč bez kurzu jako dřív, s důvodem v poznámce.
 */
final class InvoiceImporter
{
    public const STEP_PURCHASE = 'purchase_invoices';
    public const STEP_ISSUED = 'issued_invoices';

    /** Rozdíl do 1 Kč mezi součtem sazeb a celkem z Money je zaokrouhlení dokladu. */
    private const ROUNDING_LIMIT = 1.0;

    /** Sazby dokladu Money: `Zaklad_n` + `SazbaDPHn` + `DPH_n`. */
    private const RATE_SLOTS = 6;

    /** Druhy zálohové faktury v Money (`L`, starší `Z`, u vydaných `F`) — nejsou daňovým dokladem. */
    private const ADVANCE_KINDS = ['L', 'Z', 'F'];

    private readonly MigrationVatRateLookup $rates;

    private readonly ForeignCurrencyTakeover $foreignCurrency;

    private readonly MigratedClientCountry $clientCountry;

    private readonly DocumentRefresh $documentRefresh;

    /** @var \WeakMap<ImportContext,array<string,mixed>>|null doklady Money pro krok deníku ({@see moneyDocuments()}) */
    private ?\WeakMap $moneyDocuments = null;

    public function __construct(
        private readonly Connection $db,
        private readonly MoneyS3ImportRepository $map,
        private readonly CodebookImporter $codebooks,
        private readonly StatsRecomputer $stats,
        private readonly MigratedDocumentWriter $writer,
        private readonly MigrationHomeCurrency $homeCurrency,
    ) {
        $this->rates = new MigrationVatRateLookup($db);
        $this->foreignCurrency = new ForeignCurrencyTakeover($db);
        $this->clientCountry = new MigratedClientCountry($db);
        $this->documentRefresh = new DocumentRefresh($db);
    }

    public function importPurchases(ImportContext $ctx): void
    {
        $p = $ctx->protocol;
        $pdo = $this->db->pdo();
        $currencyId = $this->homeCurrency->id($ctx->supplierId);
        $existing = $this->map->all($ctx->supplierId, MoneyS3ImportRepository::KIND_PURCHASE_INVOICE);
        $refresh = $this->refreshState($ctx, false, $existing);
        $claimShifts = $this->claimShifts($ctx);
        $selfAssessed = $this->selfAssessments($ctx);
        $usedSelfAssessments = [];
        $purchaseNumbers = [];
        if ($selfAssessed !== []) {
            foreach ($ctx->backup->rowsAcrossYears('PFaktury', ['Doklad']) as $r) {
                $purchaseNumbers[mb_strtoupper(preg_replace('/\s+/u', '', (string) ($r['Doklad'] ?? '')) ?? '')] = true;
            }
        }
        $duplicate = $pdo->prepare(
            'SELECT 1 FROM purchase_invoices
              WHERE supplier_id = ? AND vendor_id = ? AND vendor_invoice_number = ? AND issue_date = ? LIMIT 1'
        );
        if (!$ctx->taxRecords) {
            foreach (OpeningDocuments::plan($ctx, $pdo, false, self::STEP_PURCHASE, $existing) as $key => $id) {
                $this->map->put($ctx->supplierId, MoneyS3ImportRepository::KIND_PURCHASE_INVOICE, $key, $id, $ctx->runId);
                $existing[$key] = $id;
            }
        }

        foreach (self::sourceInvoices($ctx->backup, false, onlyDirs: $ctx->dirYears + $ctx->openingDocumentDirs) as [$r, $sourceItems]) {
            $year = $ctx->yearOf($r);
            // Doklad z let před prvním převáděným rokem, otevřený k jeho začátku ({@see OpeningDocuments}).
            $opening = $year === null && ($year = OpeningDocuments::yearOf($ctx, $r, false)) !== null;
            $docNo = trim((string) ($r['Doklad'] ?? ''));
            if ($year === null || $docNo === '') {
                continue;
            }
            $key = self::documentKey($year, $docNo);
            if (isset($existing[$key]) && $opening) {
                $ctx->openingPurchases[$key] = $existing[$key];
                $p->count(self::STEP_PURCHASE, 'opening_existing');
                continue;
            }
            if (isset($existing[$key])) {
                $ctx->purchaseInvoices[$key] = $existing[$key];
                $p->count(self::STEP_PURCHASE, 'existing');
                $this->refreshExisting($ctx, false, $refresh, $key, $existing[$key], $docNo, $year, $r, $sourceItems);
                continue;
            }
            if ($ctx->skipsNew(self::STEP_PURCHASE)) {
                continue;
            }
            if ($ctx->isLocked($year)) {
                $p->warn(self::STEP_PURCHASE, 'year_locked', "Faktura {$docNo}: rok {$year} je uzavřený, doklad nepřevzat.");
                continue;
            }
            $issue = self::date($r, ['Vystaveno', 'DatUcPr']);
            if ($issue === null) {
                $p->warn(self::STEP_PURCHASE, 'missing_date', "Faktura {$docNo} nemá datum vystavení, nepřevzata.");
                continue;
            }
            $number = $this->freeNumber('purchase_invoices', $ctx->supplierId, $docNo, $year);
            if ($number === null) {
                $p->warn(self::STEP_PURCHASE, 'number_taken', "Číslo dokladu {$docNo} ({$year}) už ve firmě má jiný doklad, faktura nepřevzata.", ['document_no' => $docNo, 'year' => $year]);
                continue;
            }
            $snapshot = [
                'name' => trim((string) ($r['D_Nazev'] ?? '')),
                'ico' => CodebookImporter::ico((string) ($r['D_ICO'] ?? '')),
                'dic' => strtoupper(str_replace(' ', '', trim((string) ($r['D_DIC'] ?? '')))),
                'street' => trim((string) ($r['D_Ulice'] ?? '')),
                'city' => trim((string) ($r['D_Mesto'] ?? '')),
                'zip' => trim((string) ($r['D_Psc'] ?? '')),
                'country' => trim((string) ($r['D_Stat'] ?? '')),
            ];
            $vendorId = $this->codebooks->resolvePartner($ctx, $snapshot);
            try {
                $amounts = $this->amounts($ctx, self::STEP_PURCHASE, $docNo, $r, self::date($r, ['PlnenoDPH']) ?? $issue);
            } catch (MoneyS3Exception $e) {
                $this->skipUnknownRate($ctx, self::STEP_PURCHASE, $docNo, $year, $e);
                continue;
            }
            $class = self::classify($r, false, $amounts['vat']);
            $review = $class['reasons'] !== [];
            if ($opening && ($review || $class['kind'] !== 'invoice')) {
                // Doklad počátečního stavu nese jen zůstatek závazku, ke kontrole se nezakládá.
                $p->count(self::STEP_PURCHASE, 'opening_review_skipped');
                continue;
            }
            if ($review && self::historicalUnposted($ctx, $year, 'FP', $docNo)) {
                $p->count(self::STEP_PURCHASE, 'unposted_review_skipped');
                continue;
            }
            $taxDate = self::date($r, ['PlnenoDPH']) ?? $issue;
            $selfAssessment = $review ? null : self::pickSelfAssessment($selfAssessed, $docNo, $year, (string) ($r['PrijatDokl'] ?? ''), $usedSelfAssessments, $purchaseNumbers);
            if (!$review && $selfAssessment === null && (int) ($r['RevCH'] ?? 0) === 1) {
                // Přenesená povinnost bez dohledaného samovyměření by v přiznání skončila
                // jako plnění bez daně (ř. 40 s nulovou daní, bez ř. 10 a 43).
                $class['reasons'][] = 'přenesená daňová povinnost bez dohledaného interního dokladu se samovyměřením';
                $review = true;
            }
            $reverseCharge = false;
            if ($selfAssessment !== null) {
                $usedSelfAssessments[$selfAssessment['key']] = true;
                if ($selfAssessment['error'] !== null) {
                    $p->warn(self::STEP_PURCHASE, 'self_assessment_review', "Faktura {$docNo} ({$year}): samovyměření z interního dokladu {$selfAssessment['doc']} převod nezařadí ({$selfAssessment['error']}), DPH doplňte ručně.", ['document_no' => $docNo, 'year' => $year]);
                } else {
                    // Samovyměření se vykazuje ke dni z interního dokladu (datum uplatnění DPH).
                    $taxDate = $selfAssessment['date'] ?? $taxDate;
                    try {
                        [$amounts, $class] = $this->applySelfAssessment($selfAssessment, $amounts, $class, $taxDate);
                    } catch (MoneyS3Exception $e) {
                        $this->skipUnknownRate($ctx, self::STEP_PURCHASE, $docNo, $year, $e);
                        continue;
                    }
                    $reverseCharge = true;
                    $p->count(self::STEP_PURCHASE, 'self_assessed');
                }
            }
            // Daňová evidence: zaplaceno až podle navázaných úhrad z peněžního deníku
            // ({@see TaxRecordsImporter::payments()}). Doklad označený zaplaceným bez vazby
            // na pohyb by peněžní deník MyÚčta započetl jako virtuální výdaj podruhé.
            // Úhrada po konci převáděných období do převodu nepatří ({@see ImportContext::paidWithin()}).
            $paidAt = $ctx->taxRecords ? null : $ctx->paidWithin(self::date($r, ['Uhrazeno']));
            // Zálohovou fakturu Money neúčtuje — v MyÚčtu je přijatá, ne zaúčtovaná.
            // Daňová evidence doklady neúčtuje vůbec.
            $unbooked = $review || $class['kind'] === 'advance' || $ctx->taxRecords;
            // Konečná faktura s plnými sazbami a odečtenou zálohou (`SumZaloha`): zálohu
            // zaplatil doklad zálohy, faktura ji má jako uhrazenou zálohu.
            $advancePaid = $ctx->taxRecords && (float) ($r['SumZaloha'] ?? 0) < 0
                && abs(round((float) ($r['CelkemSDPH'] ?? 0), 2) - $amounts['total']) < 0.005
                ? min(round(-(float) $r['SumZaloha'], 2), $amounts['total']) : 0.0;
            // Odpočet, který Money přesunulo do pozdějšího období (§ 73), se uplatní ke dni
            // z Money — stejně jako ručně zadané datum přijetí dokladu.
            $claimDate = $claimShifts[$key] ?? null;
            $vendorNumber = mb_substr(trim((string) ($r['PrijatDokl'] ?? '')) ?: (trim((string) ($r['VarSymbol'] ?? '')) ?: $docNo), 0, 50);
            $duplicate->execute([$ctx->supplierId, $vendorId, $vendorNumber, $issue]);
            if ($duplicate->fetchColumn() !== false) {
                $vendorNumber = mb_substr($vendorNumber . ' (' . $docNo . ')', 0, 50);
            }
            $assets = array_map(static fn (array $item): bool => MigratedDocumentItem::fixedAssetLine($class['fixed_asset'], $item['rate'], $item['vat'],
                ($item['code'] ?? null) === VatReturnLineClassifier::PURCHASE_OUTSIDE_SCOPE_CODE ? null : ($item['code'] ?? null)), $amounts['items']);
            $fx = $this->takeOverCurrency($ctx, $r, $amounts, ForeignCurrencyTakeover::purchaseBlock($reverseCharge, $class['vat_deduction']));
            try {
                $id = $this->writer->insertPurchase(new MigratedPurchaseDocument(
                    supplierId: $ctx->supplierId,
                    vendorId: $vendorId,
                    vendorIsVatPayer: $snapshot['dic'] !== '',
                    varsymbol: $number['number'],
                    vendorInvoiceNumber: $vendorNumber,
                    documentKind: $class['kind'],
                    issueDate: $issue,
                    taxDate: $taxDate,
                    dueDate: self::date($r, ['Splatno']) ?? $issue,
                    receivedAt: $claimDate ?? (self::date($r, ['Doruceno', 'DatUcPr']) ?? $issue),
                    receivedAtSource: $claimDate !== null ? 'manual' : 'import',
                    currencyId: $fx->currencyId ?? $currencyId,
                    exchangeRate: $fx->rate,
                    // Položky vznikají ze základů po sazbách - ceny jsou vždy bez DPH.
                    pricesIncludeVat: false,
                    // Samovyměření z interního dokladu (applySelfAssessment()) - jako u POHODY
                    // a PREMIER. Neznámé členění přenesené povinnosti jde do konceptu.
                    reverseCharge: $reverseCharge,
                    vendorSnapshot: self::snapshotJson($snapshot),
                    totalWithoutVat: $amounts['base'],
                    totalVat: $amounts['vat'],
                    totalWithVat: $amounts['total'],
                    rounding: $amounts['rounding'],
                    status: $review ? 'draft' : ($paidAt !== null ? 'paid' : ($unbooked ? 'received' : 'booked')),
                    vatDeduction: $class['vat_deduction'],
                    noteAboveItems: mb_substr(trim((string) ($r['Popis'] ?? '')), 0, 255) ?: null,
                    noteBelowItems: self::note($docNo, $class['reasons'], $fx),
                    createdBy: $ctx->userId,
                    advancePaidAmount: $advancePaid,
                    paymentVariableSymbol: VariableSymbolNormalizer::importedPurchaseSymbol((string) ($r['VarSymbol'] ?? '')),
                    paymentMethod: self::paymentMethod((string) ($r['Uhrada'] ?? '')),
                    paidAt: $paidAt,
                    bookedAt: $unbooked ? null : (self::date($r, ['DatUcPr']) ?? $issue) . ' 00:00:00',
                    bookedBy: $unbooked || $ctx->userId <= 0 ? null : $ctx->userId,
                    // Čárový kód z Money je jistý klíč pro párování naskenovaných příloh.
                    externalBarcode: mb_substr(trim((string) ($r['BarCode'] ?? '')), 0, 64) ?: null,
                    vatClassificationCode: $class['code'],
                    isFixedAsset: MigratedDocumentItem::wholeDocumentFixedAsset($assets),
                ));
            } catch (\PDOException $e) {
                if ((string) $e->getCode() !== '23000') {
                    throw $e;
                }
                $p->warn(self::STEP_PURCHASE, 'insert_conflict', "Faktura {$docNo} ({$year}) koliduje s existujícím dokladem firmy, nepřevzata.", ['document_no' => $docNo, 'year' => $year]);
                continue;
            }
            $items = self::purchaseItems($r, $amounts, $class, $assets, self::lineDescriptions($sourceItems));
            $this->writer->insertPurchaseItems($id, $items);
            $split = $review || $reverseCharge ? [] : self::deductionSplit($class, $amounts, $sourceItems, $r);
            if ($split !== []) {
                $this->writeDeductionSplit($ctx, $id, $docNo, $year, $class, $split);
            }
            $refresh['fingerprints'][$key] = [$id, DocumentRefresh::fingerprint(DocumentRefresh::sourceHash($r),
                DocumentRefresh::stateHash($issue, $taxDate, $amounts['base'], $amounts['vat'], $amounts['total'], self::itemAmounts($items)))];
            if ($ctx->taxRecords) {
                $this->applyTaxRecordsDeductibility($ctx, $id, $r, $docNo, $year);
            }
            ForeignCurrencyTakeover::report($p, self::STEP_PURCHASE, $docNo, $fx);
            if ($claimDate !== null) {
                $p->count(self::STEP_PURCHASE, 'claim_shifted');
            }
            $this->map->put($ctx->supplierId, MoneyS3ImportRepository::KIND_PURCHASE_INVOICE, $key, $id, $ctx->runId);
            if ($opening) {
                $ctx->openingPurchases[$key] = $id;
                $p->count(self::STEP_PURCHASE, 'opening_documents');
                continue;
            }
            $ctx->purchaseInvoices[$key] = $id;
            $p->count(self::STEP_PURCHASE, 'created');
            $this->reportNumberAndReview($ctx, self::STEP_PURCHASE, $docNo, $year, $number, $class['reasons']);
        }
        $unlinked = [];
        foreach ($selfAssessed as $byYear) {
            foreach ($byYear as $list) {
                foreach ($list as $sa) {
                    if (!isset($usedSelfAssessments[$sa['key']]) && count($unlinked) < ImportProtocol::LIST_LIMIT) {
                        $unlinked[$sa['key']] = $sa['doc'];
                    }
                }
            }
        }
        $this->finishRefresh($ctx, self::STEP_PURCHASE, MoneyS3ImportRepository::KIND_PURCHASE_INVOICE, $refresh);
        $unlinked = array_values($unlinked);
        if ($unlinked !== []) {
            $p->warn(self::STEP_PURCHASE, 'self_assessment_unlinked', count($unlinked) . ' interních dokladů se samovyměřením DPH nejde přiřadit k převedené faktuře ('
                . implode(', ', array_slice($unlinked, 0, 20)) . '). Jejich DPH doplňte ručně.', ['documents' => $unlinked]);
        }
        $p->finish(self::STEP_PURCHASE);
    }

    public function importIssued(ImportContext $ctx): void
    {
        $p = $ctx->protocol;
        $currencyId = $this->homeCurrency->id($ctx->supplierId);
        $existing = $this->map->all($ctx->supplierId, MoneyS3ImportRepository::KIND_INVOICE);
        $refresh = $this->refreshState($ctx, true, $existing);
        if (!$ctx->taxRecords) {
            foreach (OpeningDocuments::plan($ctx, $this->db->pdo(), true, self::STEP_ISSUED, $existing) as $key => $id) {
                $this->map->put($ctx->supplierId, MoneyS3ImportRepository::KIND_INVOICE, $key, $id, $ctx->runId);
                $existing[$key] = $id;
            }
        }
        $clients = [];
        $taxPayments = $ctx->taxRecords ? TaxRecordsImporter::issuedPaymentKeys($ctx) : [];
        foreach (self::sourceInvoices($ctx->backup, true, onlyDirs: $ctx->dirYears + $ctx->openingDocumentDirs) as [$r, $sourceItems]) {
            $year = $ctx->yearOf($r);
            // Doklad z let před prvním převáděným rokem, otevřený k jeho začátku ({@see OpeningDocuments}).
            $opening = $year === null && ($year = OpeningDocuments::yearOf($ctx, $r, true)) !== null;
            $docNo = trim((string) ($r['Doklad'] ?? ''));
            if ($year === null || $docNo === '') {
                continue;
            }
            $key = self::documentKey($year, $docNo);
            if (isset($existing[$key]) && $opening) {
                $ctx->openingIssued[$key] = $existing[$key];
                $p->count(self::STEP_ISSUED, 'opening_existing');
                continue;
            }
            if (isset($existing[$key])) {
                $ctx->issuedInvoices[$key] = $existing[$key];
                $p->count(self::STEP_ISSUED, 'existing');
                $this->refreshExisting($ctx, true, $refresh, $key, $existing[$key], $docNo, $year, $r, $sourceItems);
                continue;
            }
            if ($ctx->skipsNew(self::STEP_ISSUED)) {
                continue;
            }
            if ($ctx->isLocked($year)) {
                $p->warn(self::STEP_ISSUED, 'year_locked', "Faktura {$docNo}: rok {$year} je uzavřený, doklad nepřevzat.");
                continue;
            }
            $issue = self::date($r, ['Vystaveno', 'DatUcPr']);
            if ($issue === null) {
                $p->warn(self::STEP_ISSUED, 'missing_date', "Faktura {$docNo} nemá datum vystavení, nepřevzata.");
                continue;
            }
            $number = $this->freeNumber('invoices', $ctx->supplierId, $docNo, $year);
            if ($number === null) {
                $p->warn(self::STEP_ISSUED, 'number_taken', "Číslo faktury {$docNo} ({$year}) už ve firmě má jiný doklad, faktura nepřevzata.", ['document_no' => $docNo, 'year' => $year]);
                continue;
            }
            $snapshot = [
                'name' => trim((string) ($r['O_Nazev'] ?? $r['AdNazev'] ?? '')),
                'ico' => CodebookImporter::ico((string) ($r['O_ICO'] ?? $r['AdICO'] ?? '')),
                'dic' => strtoupper(str_replace(' ', '', trim((string) ($r['O_DIC'] ?? $r['AdDIC'] ?? '')))),
                'street' => trim((string) ($r['O_Ulice'] ?? $r['AdUlice'] ?? '')),
                'city' => trim((string) ($r['O_Mesto'] ?? $r['AdMesto'] ?? '')),
                'zip' => trim((string) ($r['O_Psc'] ?? $r['AdPSC'] ?? '')),
                'country' => trim((string) ($r['O_Stat'] ?? $r['AdStat'] ?? '')),
            ];
            $clientId = $this->codebooks->resolvePartner($ctx, $snapshot);
            try {
                $amounts = $this->amounts($ctx, self::STEP_ISSUED, $docNo, $r, self::date($r, ['PlnenoDPH']) ?? $issue);
            } catch (MoneyS3Exception $e) {
                $this->skipUnknownRate($ctx, self::STEP_ISSUED, $docNo, $year, $e);
                continue;
            }
            [$class, $amounts] = self::classifyLines($r, true, $amounts, self::lineCodes($r, $sourceItems), $ctx->vatSubjects());
            // Ř. 26 (`19Ř26`) u tuzemského odběratele je § 71i, ne služba mimo tuzemsko.
            $class['code'] = $this->clientCountry->saleCode($class['code'], $ctx->supplierId, $clientId);
            foreach ($amounts['items'] as $i => $item) {
                if (array_key_exists('code', $item)) {
                    $amounts['items'][$i]['code'] = $this->clientCountry->saleCode($item['code'], $ctx->supplierId, $clientId);
                }
            }
            $review = $class['reasons'] !== [];
            if ($opening && ($review || $class['kind'] !== 'invoice')) {
                // Doklad počátečního stavu nese jen zůstatek pohledávky, ke kontrole se nezakládá.
                $p->count(self::STEP_ISSUED, 'opening_review_skipped');
                continue;
            }
            if ($review && self::historicalUnposted($ctx, $year, 'FV', $docNo)) {
                $p->count(self::STEP_ISSUED, 'unposted_review_skipped');
                continue;
            }
            // Zálohovou fakturu Money neúčtuje — v MyÚčtu je vystavená, ne zaúčtovaná.
            // Daňová evidence doklady neúčtuje vůbec.
            $unbooked = $review || $class['kind'] === 'proforma' || $ctx->taxRecords;
            // Daňová evidence: úhrady z peněžního deníku ({@see TaxRecordsImporter::payments()}).
            // Úhrada po konci převáděných období (faktura 2026 zaplacená v lednu 2027, kterou
            // Money už zná) se nepřevezme: doklad zůstane neuhrazený a lednovou platbu spáruje
            // uživatel v MyÚčtu. Uhrazenou částku z `Uhrazeno` do konce převáděných období
            // doplní evidovaná platba ({@see DocumentLinker::matchPayments()}).
            $paidAt = $ctx->taxRecords ? null : $ctx->paidWithin(self::date($r, ['Uhrazeno']));
            // Money vede úhradu jen jako datum (celá, nebo žádná) - částečná úhrada doklad neblokuje.
            $units = (float) ($r['PocetJedn'] ?? 0);
            $paymentKey = 'FV|' . $r['__dir'] . '|' . (int) ($r['Cislo'] ?? 0);
            $blocked = $ctx->taxRecords && (isset($taxPayments[$paymentKey]) || self::date($r, ['Uhrazeno']) !== null)
                ? 'převod úhrad v daňové evidenci vyžaduje doložené párování v Kč' : null;
            $fx = $this->foreignCurrency->decideIssued($ctx->supplierId, self::currency($r), (float) ($r['Kurs'] ?? 0),
                $units > 0.0 ? $units : 1.0, $amounts, blocked: $blocked);
            try {
                $id = $this->writer->insertIssued(new MigratedIssuedDocument(
                    supplierId: $ctx->supplierId,
                    invoiceType: $class['kind'],
                    clientId: $clientId,
                    varsymbol: $number['number'],
                    issueDate: $issue,
                    taxDate: self::date($r, ['PlnenoDPH']) ?? $issue,
                    dueDate: self::date($r, ['Splatno']) ?? $issue,
                    currencyId: $fx->currencyId ?? $currencyId,
                    exchangeRate: $fx->rate,
                    // Položky vznikají ze základů po sazbách - ceny jsou vždy bez DPH.
                    pricesIncludeVat: false,
                    // Tuzemské přenesení daňové povinnosti (19Ř25, 19Ř25_S) nese kód zařazení
                    // i příznak hlavičky; jiné členění přenesené povinnosti jde do konceptu (classify()).
                    reverseCharge: VatReturnLineClassifier::isDomesticReverseSale([$class['code']]),
                    noteAboveItems: mb_substr(trim((string) ($r['Popis'] ?? '')), 0, 255) ?: null,
                    noteBelowItems: self::note($docNo, $class['reasons'], $fx),
                    clientSnapshot: self::snapshotJson($snapshot),
                    totalWithoutVat: $amounts['base'],
                    totalVat: $amounts['vat'],
                    totalWithVat: $amounts['total'],
                    rounding: $amounts['rounding'],
                    status: $review ? 'draft' : ($paidAt !== null ? 'paid' : 'sent'),
                    createdBy: $ctx->userId > 0 ? $ctx->userId : null,
                    paidTotal: $paidAt !== null ? $amounts['total'] : 0.0,
                    paidAt: $paidAt,
                    bookedAt: $unbooked ? null : (self::date($r, ['DatUcPr']) ?? $issue) . ' 00:00:00',
                    bookedBy: $unbooked || $ctx->userId <= 0 ? null : $ctx->userId,
                    vatClassificationCode: $class['code'],
                    czkSnapshot: $amounts['snapshot'] ?? [],
                ));
            } catch (\PDOException $e) {
                if ((string) $e->getCode() !== '23000') {
                    throw $e;
                }
                $p->warn(self::STEP_ISSUED, 'insert_conflict', "Faktura {$docNo} ({$year}) koliduje s existujícím dokladem firmy, nepřevzata.", ['document_no' => $docNo, 'year' => $year]);
                continue;
            }
            $clients[$clientId] = $clientId;
            $items = self::issuedItems($r, $amounts, $class, self::lineDescriptions($sourceItems));
            $this->writer->insertIssuedItems($id, $items);
            $refresh['fingerprints'][$key] = [$id, DocumentRefresh::fingerprint(DocumentRefresh::sourceHash($r),
                DocumentRefresh::stateHash($issue, self::date($r, ['PlnenoDPH']) ?? $issue, $amounts['base'], $amounts['vat'], $amounts['total'], self::itemAmounts($items)))];
            ForeignCurrencyTakeover::report($p, self::STEP_ISSUED, $docNo, $fx);
            $this->map->put($ctx->supplierId, MoneyS3ImportRepository::KIND_INVOICE, $key, $id, $ctx->runId);
            if ($opening) {
                $ctx->openingIssued[$key] = $id;
                $p->count(self::STEP_ISSUED, 'opening_documents');
                continue;
            }
            $ctx->issuedInvoices[$key] = $id;
            $p->count(self::STEP_ISSUED, 'created');
            $this->reportNumberAndReview($ctx, self::STEP_ISSUED, $docNo, $year, $number, $class['reasons']);
        }
        $this->finishRefresh($ctx, self::STEP_ISSUED, MoneyS3ImportRepository::KIND_INVOICE, $refresh);
        $this->importOtherReceivables($ctx, $currencyId, $clients);
        $ctx->statsClients = array_values(array_unique(array_merge($ctx->statsClients, array_values($clients))));
        // Doklady deníku potřebují jen přijaté a vydané faktury; další kroky už ne.
        $ctx->journalDocuments = null;
        $p->finish(self::STEP_ISSUED);
    }

    /**
     * Ostatní pohledávky Money (`KnihPohl`, v deníku zdroj KP) v přiznání — věcná břemena,
     * pachty, osvobozená plnění ř. 50 — jsou plněním jako vydaná faktura. Bez nich by
     * v přiznání chyběla daň na výstupu i hodnota osvobozených plnění pro koeficient § 76.
     * Převedou se jako vydané doklady (záporná = opravný doklad) a zápis KP se naváže
     * ({@see DocumentLinker}). Pohledávky mimo přiznání (19Ř00U) zůstanou jen v deníku.
     *
     * @param array<int,int> $clients
     */
    private function importOtherReceivables(ImportContext $ctx, int $currencyId, array &$clients): void
    {
        $p = $ctx->protocol;
        $existing = $this->map->all($ctx->supplierId, MoneyS3ImportRepository::KIND_INVOICE);
        foreach ($ctx->backup->rowsAcrossYears('KnihPohl') as $r) {
            $year = $ctx->yearOf($r);
            $docNo = trim((string) ($r['Doklad'] ?? ''));
            $resolved = Ms3VatCode::resolve((string) ($r['Cleneni'] ?? ''), true, $ctx->vatSubjects());
            if ($year === null || $docNo === '' || (int) ($r['Storno'] ?? 0) === 1 || $resolved === null || !$resolved['in_return']) {
                continue;
            }
            $key = 'KP|' . $year . '|' . $docNo;
            if (isset($existing[$key])) {
                $ctx->otherReceivables[$year . '|' . $docNo] = $existing[$key];
                $p->count(self::STEP_ISSUED, 'existing');
                continue;
            }
            if ($ctx->skipsNew(self::STEP_ISSUED)) {
                continue;
            }
            $issue = self::date($r, ['DatVyst', 'DatUcPr']);
            if ($ctx->isLocked($year) || $issue === null) {
                continue;
            }
            $number = $this->freeNumber('invoices', $ctx->supplierId, $docNo, $year);
            if ($number === null) {
                $p->warn(self::STEP_ISSUED, 'number_taken', "Číslo pohledávky {$docNo} ({$year}) už ve firmě má jiný doklad, pohledávka nepřevzata.", ['document_no' => $docNo, 'year' => $year]);
                continue;
            }
            $taxDate = self::date($r, ['DatPln', 'DatUcPr']) ?? $issue;
            // Částky pohledávky nesou znaménko z Money (opravná pohledávka je záporná).
            $items = [];
            foreach (CashBankImporter::vatLines($r, false) as $line) {
                $items[] = ['base' => $line['base'], 'vat' => $line['vat'], 'rate' => $line['rate']];
            }
            $zero = round((float) ($r['Zakl0'] ?? 0), 2);
            if ($zero !== 0.0) {
                $items[] = ['base' => $zero, 'vat' => 0.0, 'rate' => 0.0];
            }
            $total = round((float) ($r['Celkem'] ?? 0), 2);
            if ($items === [] && $total !== 0.0) {
                $items[] = ['base' => $total, 'vat' => 0.0, 'rate' => 0.0];
            }
            if ($items === []) {
                continue;
            }
            try {
                foreach ($items as $i => $item) {
                    $items[$i]['rate_id'] = $this->rateId($item['rate'], $taxDate);
                }
            } catch (MoneyS3Exception $e) {
                $this->skipUnknownRate($ctx, self::STEP_ISSUED, $docNo, $year, $e);
                continue;
            }
            $base = round(array_sum(array_column($items, 'base')), 2);
            $vat = round(array_sum(array_column($items, 'vat')), 2);
            $total = $total !== 0.0 ? $total : round($base + $vat, 2);
            $snapshot = [
                'name' => trim((string) ($r['AdNazev'] ?? '')),
                'ico' => CodebookImporter::ico((string) ($r['AdICO'] ?? '')),
                'dic' => strtoupper(str_replace(' ', '', trim((string) ($r['AdDIC'] ?? '')))),
                'street' => trim((string) ($r['AdUlice'] ?? '')),
                'city' => trim((string) ($r['AdMesto'] ?? '')),
                'zip' => trim((string) ($r['AdPSC'] ?? '')),
                'country' => trim((string) ($r['AdStat'] ?? '')),
            ];
            $clientId = $this->codebooks->resolvePartner($ctx, $snapshot);
            $resolved['code'] = $this->clientCountry->saleCode($resolved['code'], $ctx->supplierId, $clientId);
            $paidAt = $ctx->taxRecords ? null : $ctx->paidWithin(self::date($r, ['UhDatum']));
            $id = $this->writer->insertIssued(new MigratedIssuedDocument(
                supplierId: $ctx->supplierId,
                invoiceType: $total < 0 ? 'credit_note' : 'invoice',
                clientId: $clientId,
                varsymbol: $number['number'],
                issueDate: $issue,
                taxDate: $taxDate,
                dueDate: self::date($r, ['DatSpl']) ?? $issue,
                currencyId: $currencyId,
                exchangeRate: null,
                pricesIncludeVat: false,
                reverseCharge: VatReturnLineClassifier::isDomesticReverseSale([$resolved['code']]),
                noteAboveItems: mb_substr(trim((string) ($r['Popis'] ?? '')), 0, 255) ?: null,
                noteBelowItems: 'Převzato z Money S3, ostatní pohledávka ' . $docNo,
                clientSnapshot: self::snapshotJson($snapshot),
                totalWithoutVat: $base,
                totalVat: $vat,
                totalWithVat: $total,
                rounding: round($total - $base - $vat, 2),
                status: $paidAt !== null ? 'paid' : 'sent',
                createdBy: $ctx->userId > 0 ? $ctx->userId : null,
                paidTotal: $paidAt !== null ? $total : 0.0,
                paidAt: $paidAt,
                bookedAt: $ctx->taxRecords ? null : (self::date($r, ['DatUcPr']) ?? $issue) . ' 00:00:00',
                bookedBy: !$ctx->taxRecords && $ctx->userId > 0 ? $ctx->userId : null,
                vatClassificationCode: $resolved['code'],
            ));
            foreach ($items as $i => $item) {
                $this->writer->insertIssuedItem(
                    $id,
                    self::issuedItem(self::headerDescription($r), $item['base'], $item['vat'], $item['rate_id'], $item['rate'], $resolved['code']),
                    $i,
                );
            }
            $this->map->put($ctx->supplierId, MoneyS3ImportRepository::KIND_INVOICE, $key, $id, $ctx->runId);
            $ctx->otherReceivables[$year . '|' . $docNo] = $id;
            $clients[$clientId] = $clientId;
            $p->count(self::STEP_ISSUED, 'other_receivables');
        }
    }

    /**
     * Daňová uznatelnost přijatého dokladu v daňové evidenci podle předkontace daňové
     * evidence Money (`PredKontac` → pohyb → sloupec peněžního deníku,
     * {@see Ms3CashBook::ruleBucket()}). Doklad s nedaňovým výdajem (nedaňové výdaje,
     * investiční majetek, osobní spotřeba) je daňově neuznatelný; doklad bez předkontace
     * zůstává uznatelný jako jinde v MyÚčtu.
     *
     * @param array<string,mixed> $r
     */
    private function applyTaxRecordsDeductibility(ImportContext $ctx, int $id, array $r, string $docNo, int $year): void
    {
        $rule = trim((string) ($r['PredKontac'] ?? ''));
        $book = $ctx->cashBooks[(string) ($r['__dir'] ?? '')] ?? null;
        if ($rule === '' || $book === null) {
            return;
        }
        $bucket = $book->ruleBucket($rule);
        if ($bucket === null) {
            $ctx->protocol->warn(self::STEP_PURCHASE, 'tax_records_rule_unknown', "Faktura {$docNo} ({$year}): předkontaci daňové evidence „{$rule}“ převod nezná, "
                . 'doklad zůstává daňově uznatelný, zkontrolujte ho.', ['document_no' => $docNo, 'year' => $year]);
            return;
        }
        if (!in_array($bucket, ['expense_taxable', Ms3CashBook::VAT], true)) {
            $this->db->pdo()->prepare('UPDATE purchase_invoices SET tax_deductible = 0 WHERE id = ? AND supplier_id = ?')
                ->execute([$id, $ctx->supplierId]);
            $ctx->protocol->count(self::STEP_PURCHASE, 'tax_non_deductible');
        }
    }

    /**
     * Seznam klientů (počet faktur, obrat) čte cache — převedené faktury by v něm bez
     * přepočtu chyběly. Přepočet si řídí vlastní transakce, proto běží až po zápisu
     * dokladů mimo transakci kroku; zkouška nanečisto ho vynechá (všechno se vrací).
     */
    public function recomputeClientStats(ImportContext $ctx): void
    {
        if ($ctx->statsClients === []) {
            return;
        }
        if ($this->db->pdo()->inTransaction()) {
            $ctx->protocol->info(self::STEP_ISSUED, 'stats_deferred', 'Statistiky klientů se přepočtou po dokončení transakce.');
            return;
        }
        $this->stats->recomputeMany($ctx->statsClients);
    }

    public static function isAdvance(string $kind): bool
    {
        return in_array(strtoupper(trim($kind)), self::ADVANCE_KINDS, true);
    }

    /**
     * Daňová povaha dokladu z Money. Vrací důvody, proč doklad NEJDE převzít bez ruční
     * kontroly (prázdné = jde), druh dokladu v MyÚčtu, nárok na odpočet a kód zařazení
     * do přiznání.
     *
     * Druh Money: `N` běžná faktura, `D` daňový doklad k přijaté platbě (Money ho účtuje
     * jen 343/314), `L`/`Z`/`F` zálohová faktura — Money ji neúčtuje a do přiznání nejde,
     * DPH nese až daňový doklad k platbě nebo konečná faktura. Dobropis (`Dobropis`) má
     * v Money záporné částky. Členění DPH (`KodDPH`) převádí {@see Ms3VatCode}; členění,
     * které převod nezná, a stornované či neúčtované doklady jdou k ruční kontrole.
     * Doklad v cizí měně má v Money základ i daň v Kč, převezme se tak.
     *
     * @param array<string,mixed> $r
     * `fixed_asset` = odpočet u pořízení majetku (ř. 47, členění Money s příponou M/P/MK/PK).
     *
     * @param array<string,string> $subjects kód předmětu plnění z číselníku agendy ({@see ImportContext::vatSubjects()})
     * @return array{reasons:list<string>,vat_deduction:string,code:?string,kind:string,fixed_asset:bool}
     */
    public static function classify(array $r, bool $issued, float $vat, array $subjects = []): array
    {
        $reasons = [];
        $deduction = 'full';
        $vatCode = null;
        $asset = false;
        $kind = 'invoice';
        $druh = strtoupper(trim((string) ($r['Druh'] ?? '')));
        $advance = self::isAdvance($druh);
        if ($druh === 'D') {
            $kind = 'tax_document';
        } elseif ($advance) {
            $kind = $issued ? 'proforma' : 'advance';
        } elseif ($druh !== '' && $druh !== 'N') {
            $reasons[] = "neznámý druh dokladu „{$druh}“";
        }
        if ((int) ($r['Dobropis'] ?? 0) === 1) {
            if ($kind === 'invoice') {
                $kind = 'credit_note';
            } else {
                $reasons[] = 'dobropis zálohy nebo daňového dokladu k platbě';
            }
        }
        if ((int) ($r['Storno'] ?? 0) === 1) {
            $reasons[] = 'stornovaný doklad';
        }
        if ((int) ($r['Neuctovat'] ?? 0) === 1) {
            $reasons[] = 'v Money označený „neúčtovat“';
        }
        if ($advance) {
            return ['reasons' => $reasons, 'vat_deduction' => $deduction, 'code' => null, 'kind' => $kind, 'fixed_asset' => false];
        }

        $code = trim((string) ($r['KodDPH'] ?? ''));
        $resolved = $code === '' ? null : Ms3VatCode::resolve($code, $issued, $subjects);
        $hasVat = abs($vat) >= 0.005;
        if ($code === '') {
            if ($hasVat) {
                $reasons[] = 'doklad s daní bez členění DPH';
            }
        } elseif ($resolved === null) {
            $reasons[] = "členění DPH „{$code}“ (přenesená daňová povinnost na vstupu, pořízení z EU, dovoz, poměrný nárok nebo zvláštní režim)";
        } elseif (!$resolved['in_return']) {
            if ($hasVat) {
                if ($issued) {
                    $reasons[] = "členění DPH „{$code}“ mimo přiznání u dokladu s daní";
                } else {
                    // Přijatý doklad mimo přiznání: daň je součástí nákladu, odpočet se neuplatnil.
                    $deduction = 'none';
                }
            }
        } elseif ($resolved['code'] !== null && $hasVat) {
            $reasons[] = "členění DPH „{$code}“ (plnění bez daně) u dokladu s daní";
        } else {
            $deduction = $resolved['deduction'];
            $vatCode = $resolved['code'];
            $asset = !$issued && $resolved['fixed_asset'];
        }
        return ['reasons' => $reasons, 'vat_deduction' => $deduction, 'code' => $vatCode, 'kind' => $kind, 'fixed_asset' => $asset];
    }

    /**
     * Členění DPH po sazbách z položek dokladu (`VFaktPol.KodDPH`, prázdné = kód hlavičky).
     * Money vykazuje každou položku jejím členěním: nájem bytu ř. 50 a zabezpečení ř. 1
     * na jedné faktuře, ať hlavička říká cokoli. Sazba s položkami různého členění zůstane
     * na kódu hlavičky. Prázdné pole = položky nic nemění.
     *
     * @param array<string,mixed> $r
     * @param list<array<string,mixed>> $items
     * @return array<string,string> sazba ('21') => členění
     */
    private static function lineCodes(array $r, array $items): array
    {
        $header = trim((string) ($r['KodDPH'] ?? ''));
        $byRate = [];
        foreach ($items as $item) {
            if (round((float) ($item['Cena'] ?? 0), 2) === 0.0) {
                continue;
            }
            $code = trim((string) ($item['KodDPH'] ?? '')) ?: $header;
            $byRate[self::rateKey((float) ($item['SazbaDPH'] ?? 0))][$code] = true;
        }
        $out = [];
        $differs = false;
        foreach ($byRate as $rate => $codes) {
            if (count($codes) === 1) {
                $out[$rate] = (string) array_key_first($codes);
                $differs = $differs || $out[$rate] !== $header;
            }
        }
        return $differs ? $out : [];
    }

    /**
     * Klasifikace dokladu po řádcích sazeb, když položky nesou vlastní členění
     * ({@see lineCodes()}); jinak klasifikace hlavičky beze změny. Kód řádku jde na položku,
     * hlavička přebírá klasifikaci řádku s daní (jinak prvního řádku).
     *
     * @param array<string,mixed> $r
     * @param array{items:list<array<string,mixed>>,base:float,vat:float,total:float,rounding:float} $amounts
     * @param array<string,string> $codes
     * @param array<string,string> $subjects {@see classify()}
     * @return array{0:array{reasons:list<string>,vat_deduction:string,code:?string,kind:string,fixed_asset:bool},1:array{items:list<array<string,mixed>>,base:float,vat:float,total:float,rounding:float}}
     */
    private static function classifyLines(array $r, bool $issued, array $amounts, array $codes, array $subjects = []): array
    {
        if ($codes === []) {
            return [self::classify($r, $issued, $amounts['vat'], $subjects), $amounts];
        }
        $header = null;
        $reasons = [];
        foreach ($amounts['items'] as $i => $item) {
            $code = $codes[self::rateKey((float) $item['rate'])] ?? null;
            $line = self::classify(($code !== null ? ['KodDPH' => $code] : []) + $r, $issued, (float) $item['vat'], $subjects);
            $reasons = array_merge($reasons, $line['reasons']);
            $amounts['items'][$i]['code'] = $line['code'];
            if ($header === null || (abs((float) $item['vat']) >= 0.005 && $header['taxed'] === false)) {
                $header = $line + ['taxed' => abs((float) $item['vat']) >= 0.005];
            }
        }
        if ($header === null) {
            return [self::classify($r, $issued, $amounts['vat'], $subjects), $amounts];
        }
        unset($header['taxed']);
        $header['reasons'] = array_values(array_unique($reasons));
        return [$header, $amounts];
    }

    /**
     * Rozpis nároku na odpočet přijaté faktury, jejíž položky jedné sazby mají v Money různé
     * tuzemské členění (část `19Ř40,41 K` krácená § 76, část `19Ř40,41` plná). Položky
     * převodu vznikají po sazbách a nárok drží hlavička, takže bez rozpisu by celá sazba
     * dostala nárok hlavičky. Části s jiným nárokem než hlavička se spočtou z položek Money
     * (cena bez daně × množství, daň ze základu), zbytek sazby připadne nároku hlavičky.
     * Prázdné pole = rozpis není potřeba nebo ho z položek nejde spolehlivě spočítat.
     *
     * @param array<string,mixed> $class {@see classify()}
     * @param array{items:list<array<string,mixed>>} $amounts
     * @param list<array<string,mixed>> $sourceItems
     * @param array<string,mixed> $r
     * @return list<array{rate:float,base:float,vat:float,deduction:string,description:string}>
     */
    public static function deductionSplit(array $class, array $amounts, array $sourceItems, array $r): array
    {
        if ($sourceItems === [] || !in_array($class['kind'], ['invoice', 'credit_note', 'tax_document'], true)) {
            return [];
        }
        $header = trim((string) ($r['KodDPH'] ?? ''));
        $groups = [];
        foreach ($sourceItems as $item) {
            $price = (float) ($item['Cena'] ?? 0);
            if (round($price, 2) === 0.0) {
                continue;
            }
            $resolved = Ms3VatCode::resolve(trim((string) ($item['KodDPH'] ?? '')) ?: $header, false);
            if ($resolved === null || !$resolved['in_return'] || $resolved['code'] !== null) {
                return [];
            }
            $rate = self::rateKey((float) ($item['SazbaDPH'] ?? 0));
            $groups[$rate][$resolved['deduction']][] = $item;
        }
        $totals = [];
        foreach ($amounts['items'] as $item) {
            $rate = self::rateKey((float) $item['rate']);
            $totals[$rate] = [round(($totals[$rate][0] ?? 0.0) + (float) $item['base'], 2), round(($totals[$rate][1] ?? 0.0) + (float) $item['vat'], 2)];
        }
        $out = [];
        foreach ($groups as $rate => $byDeduction) {
            if (count($byDeduction) < 2 || !isset($totals[$rate]) || (float) $rate <= 0.0) {
                continue;
            }
            [$restBase, $restVat] = $totals[$rate];
            $parts = [];
            foreach ($byDeduction as $deduction => $items) {
                if ($deduction === $class['vat_deduction']) {
                    continue;
                }
                $base = 0.0;
                foreach ($items as $item) {
                    // Jen cena bez daně (CenaTyp 0); cenu s daní nebo odpočet zálohy převod nerozpočítá.
                    if ((int) ($item['CenaTyp'] ?? 0) !== 0) {
                        return [];
                    }
                    $base += (float) $item['Cena'] * (((float) ($item['PocetMJ'] ?? 0)) ?: 1.0);
                }
                $base = round($base, 2);
                $vat = round($base * (float) $rate / 100, 2);
                $parts[] = ['rate' => (float) $rate, 'base' => $base, 'vat' => $vat, 'deduction' => (string) $deduction,
                    'description' => self::splitDescription($items)];
                $restBase = round($restBase - $base, 2);
                $restVat = round($restVat - $vat, 2);
            }
            $headerItems = $byDeduction[$class['vat_deduction']] ?? [];
            if ($parts === [] || $headerItems === [] || $restBase * $totals[$rate][0] < 0 || $restVat * $totals[$rate][1] < 0) {
                return [];
            }
            array_unshift($parts, ['rate' => (float) $rate, 'base' => $restBase, 'vat' => $restVat, 'deduction' => (string) $class['vat_deduction'],
                'description' => self::splitDescription($headerItems)]);
            array_push($out, ...$parts);
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $items */
    private static function splitDescription(array $items): string
    {
        $texts = array_values(array_unique(array_filter(array_map(static fn (array $i): string => trim((string) ($i['Popis'] ?? '')), $items))));
        return mb_substr(implode('; ', $texts) ?: 'Převzato z Money S3', 0, 190);
    }

    /**
     * Zapíše rozpis nároku ({@see deductionSplit()}) jako rozpis DPH dokladu; prázdný rozpis
     * smaže rozpis z dřívějšího převodu. Účet části je nákladový účet výchozí předkontace
     * přijaté faktury, aby případné zaúčtování z dokladu účtovalo stejně jako bez rozpisu.
     *
     * @param array<string,mixed> $class
     * @param list<array{rate:float,base:float,vat:float,deduction:string,description:string}> $split
     */
    private function writeDeductionSplit(ImportContext $ctx, int $id, string $docNo, int $year, array $class, array $split): void
    {
        if ($split === []) {
            $this->writer->replacePurchaseVatAllocations($ctx->supplierId, $id, []);
            return;
        }
        $account = $this->defaultExpenseAccount($ctx->supplierId);
        if ($account === null) {
            $ctx->protocol->warn(self::STEP_PURCHASE, 'deduction_split_account', "Faktura {$docNo} ({$year}) má v Money část s plným a část s kráceným nárokem na odpočet, ale firma nemá nákladový účet pro rozpis DPH. Rozpis doplňte ručně.", ['document_no' => $docNo, 'year' => $year]);
            return;
        }
        $this->writer->replacePurchaseVatAllocations($ctx->supplierId, $id, array_map(static fn (array $part): array => $part + [
            'account_code' => $account,
            'vat_classification_code' => $class['code'],
        ], $split));
        $ctx->protocol->count(self::STEP_PURCHASE, 'deduction_split');
    }

    private function defaultExpenseAccount(int $supplierId): ?string
    {
        $rule = (new \MyInvoice\Repository\PostingRuleRepository($this->db))->resolve($supplierId, \MyInvoice\Service\Accounting\PostingService::DEFAULT_RECEIVED_RULE_KEY);
        $stmt = $this->db->pdo()->prepare(
            'SELECT account_code FROM chart_of_accounts
              WHERE supplier_id = ? AND (account_code = ? OR account_code LIKE ?)
              ORDER BY account_code = ? DESC, account_code LIMIT 1'
        );
        $preferred = (string) ($rule['debit_account_code'] ?? '518');
        $stmt->execute([$supplierId, $preferred, substr($preferred, 0, 3) . '%', $preferred]);
        $code = $stmt->fetchColumn();
        return $code === false ? null : (string) $code;
    }

    public static function rateKey(float $rate): string
    {
        return VatRateResolver::rateKey($rate);
    }

    public static function documentKey(int $year, string $docNo): string
    {
        return $year . '|' . $docNo;
    }

    /**
     * @param array<string,int> $onlyDirs rok podle adresáře
     * @param list<string>|null $fields pole hlavičky
     * @return \Generator<int,array{array<string,mixed>,list<array<string,mixed>>}>
     */
    public static function sourceInvoices(Ms3Backup $backup, bool $issued, array $onlyDirs, ?array $fields = null): \Generator
    {
        $itemFields = ['Cislo', 'Popis', 'SazbaDPH', 'Poradi', 'CisloPoloz', 'KodDPH', 'Cena', 'CenaTyp', 'PocetMJ'];
        foreach ($backup->yearDirs() as $path) {
            $dir = basename($path);
            if (!isset($onlyDirs[$dir])) {
                continue;
            }
            $sourceItems = [];
            foreach ($backup->table($issued ? 'VFaktPol' : 'PFaktPol', $path)?->rows($itemFields) ?? [] as $item) {
                $sourceItems[(int) ($item['Cislo'] ?? 0)][] = $item;
            }
            foreach ($backup->table($issued ? 'VFaktury' : 'PFaktury', $path)?->rows($fields) ?? [] as $r) {
                $r['__dir'] = $dir;
                yield [$r, $sourceItems[(int) ($r['Cislo'] ?? 0)] ?? []];
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array<int|string,string> sazba => popis z položek Money
     */
    public static function lineDescriptions(array $items): array
    {
        usort($items, static fn (array $a, array $b): int =>
            [(int) ($a['Poradi'] ?? $a['CisloPoloz'] ?? 0), (int) ($a['CisloPoloz'] ?? 0)]
            <=> [(int) ($b['Poradi'] ?? $b['CisloPoloz'] ?? 0), (int) ($b['CisloPoloz'] ?? 0)]);
        $byRate = [];
        foreach ($items as $item) {
            $description = trim((string) ($item['Popis'] ?? ''));
            if ($description !== '') {
                $byRate[self::rateKey((float) ($item['SazbaDPH'] ?? 0))][$description] = $description;
            }
        }
        return array_map(static fn (array $descriptions): string => mb_strcut(implode('; ', $descriptions), 0, 65535, 'UTF-8'), $byRate);
    }

    /** @param array<string,mixed> $r */
    private static function headerDescription(array $r): string
    {
        return trim((string) ($r['Popis'] ?? '')) ?: 'Převzato z Money S3';
    }

    /**
     * Doklad k ruční kontrole (záloha, proforma, nejisté DPH), který Money v historickém roce
     * vůbec nezaúčtovalo. Do uzavřeného roku nic nepřidá — v účetnictví ani v DPH není —
     * a jen by zaplevelil koncepty; převod ho přeskočí. V posledním (otevřeném) roce se
     * převezme, záloha tam ještě může být rozpracovaná.
     */
    private static function historicalUnposted(ImportContext $ctx, int $year, string $source, string $docNo): bool
    {
        if ($ctx->periods === [] || $year >= max(array_keys($ctx->periods))) {
            return false;
        }
        if ($ctx->journalDocuments === null) {
            $ctx->journalDocuments = [];
            foreach ($ctx->backup->rowsAcrossYears('UcDenik', ['Zdroj', 'Doklad']) as $row) {
                $y = $ctx->yearOf($row);
                if ($y !== null) {
                    $ctx->journalDocuments[$y . '|' . strtoupper(trim((string) ($row['Zdroj'] ?? ''))) . '|' . trim((string) ($row['Doklad'] ?? ''))] = true;
                }
            }
        }
        return !isset($ctx->journalDocuments[$year . '|' . $source . '|' . $docNo]);
    }

    /**
     * Doklady, jejichž odpočet Money přesunulo do pozdějšího období (§ 73 — doklad došel
     * až po podání přiznání za měsíc plnění). Money je vede v tabulce `UcPrvDPH` roku,
     * do kterého odpočet přešel, s datem uplatnění (`DatPln`); doklad sám patří do účetního
     * roku data plnění (`DatumD`, label období firmy), bez něj do roku předchozího.
     *
     * @return array<string,string> "rok|číslo dokladu" => datum uplatnění odpočtu
     */
    private function claimShifts(ImportContext $ctx): array
    {
        $out = [];
        foreach ($ctx->backup->rowsAcrossYears('UcPrvDPH') as $r) {
            $docNo = trim((string) ($r['Doklad'] ?? ''));
            $claim = self::date($r, ['DatPln']);
            $year = $ctx->yearOf($r);
            if ($docNo === '' || $claim === null || $year === null) {
                continue;
            }
            $docDate = self::date($r, ['DatumD']);
            $out[($docDate !== null ? $ctx->calendar->fiscalYearOfDate($docDate) : $year - 1) . '|' . $docNo] = $claim;
        }
        return $out;
    }

    /**
     * Samovyměření DPH, které Money vede interním dokladem (`IntDokl`, řádky `PolUcDID`)
     * k faktuře v přenesené povinnosti — pořízení z EU, služby ze zahraničí, dovoz,
     * tuzemský přenos. Faktura sama má členění mimo přiznání; výstup (ř. 3–13) a zrcadlový
     * odpočet (ř. 43/44) nese interní doklad. Faktura se pozná z popisu („RCH k PFZ…",
     * „PDP k FP 241001", „Přiznání daně z 241003") nebo z čísla dokladu dodavatele, které
     * interní doklad přebírá z faktury ({@see selfAssessmentKeys()}).
     *
     * @return array<string,array<int,list<array{key:string,doc:string,date:?string,ref:?string,lines:list<array{base:float,rate:float,code:string}>,deduction:string,fixed_asset:bool,error:?string}>>>
     *   klíč faktury => rok interního dokladu => samovyměření (jeden doklad pod více klíči)
     */
    private function selfAssessments(ImportContext $ctx): array
    {
        $lines = [];
        foreach ($ctx->backup->rowsAcrossYears('PolUcDID', ['CISLO', 'Cleneni', 'PredmPln', 'Cena', 'PocetMJ', 'SazbaDPH']) as $l) {
            $lines[$l['__dir'] . '|' . (int) ($l['CISLO'] ?? 0)][] = $l;
        }
        $out = [];
        if ($lines === []) {
            return $out;
        }
        foreach ($ctx->backup->rowsAcrossYears('IntDokl') as $h) {
            $year = $ctx->yearOf($h);
            $docNo = trim((string) ($h['Doklad'] ?? ''));
            $docLines = $lines[$h['__dir'] . '|' . (int) ($h['Cislo'] ?? 0)] ?? [];
            if ($year === null || $docNo === '' || $docLines === []) {
                continue;
            }
            $mirror = null;
            $output = [];
            foreach ($docLines as $l) {
                $code = trim((string) ($l['Cleneni'] ?? ''));
                if (Ms3VatCode::isReverseChargeOutput($code)) {
                    $output[] = $l;
                } elseif (preg_match('/^\d{2}Ř\s*4[234]/u', $code) === 1) {
                    $mirror ??= $code;
                }
            }
            if ($output === []) {
                continue;
            }
            $keys = self::selfAssessmentKeys((string) ($h['Popis'] ?? ''), (string) ($h['PrijatDokl'] ?? ''));
            $entry = ['key' => $year . '|' . $docNo, 'doc' => $docNo, 'date' => self::date($h, ['DatUplDPH', 'DatPln', 'DatUcPr']),
                'ref' => $keys[0] !== '' && $keys[0][0] !== '@' ? $keys[0] : null,
                'lines' => [], 'deduction' => 'full', 'fixed_asset' => false, 'error' => null];
            foreach ($output as $l) {
                $resolved = Ms3VatCode::reverseCharge((string) $l['Cleneni'], $mirror, (string) ($l['PredmPln'] ?? ''));
                if ($resolved === null) {
                    $entry['error'] = sprintf('členění „%s“ / „%s“', trim((string) $l['Cleneni']), (string) $mirror);
                    break;
                }
                $entry['lines'][] = [
                    'base' => round((float) ($l['Cena'] ?? 0) * (((float) ($l['PocetMJ'] ?? 0)) ?: 1.0), 2),
                    'rate' => (float) ($l['SazbaDPH'] ?? 0),
                    'code' => $resolved['code'],
                ];
                $entry['deduction'] = $resolved['deduction'];
                $entry['fixed_asset'] = $resolved['fixed_asset'];
            }
            foreach ($keys as $ref) {
                $out[$ref][$year][] = $entry;
            }
        }
        return $out;
    }

    /**
     * Klíče, pod kterými se interní doklad hledá: první číslo dokladu v popisu tak, jak je
     * (bez mezery a velkými písmeny: „PFZ190001"), totéž jen číslicemi („#241001" — řada
     * faktury v Money je číselná, předponu FP/PF dopisuje účetní) a číslo dokladu dodavatele
     * („@DF-2024-001"). Bez čísla v popisu i bez dokladu dodavatele zůstane pod klíčem ''.
     *
     * @return list<string>
     */
    public static function selfAssessmentKeys(string $description, string $vendorDocument): array
    {
        $keys = [];
        if (preg_match('/(?<![\p{L}\d])(\p{L}{0,5})\s?(\d{4,})(?!\d)/u', $description, $m) === 1) {
            $keys[] = mb_strtoupper($m[1]) . $m[2];
            $keys[] = '#' . $m[2];
        }
        $vendor = mb_strtoupper(preg_replace('/\s+/u', '', $vendorDocument) ?? '');
        if ($vendor !== '') {
            $keys[] = '@' . $vendor;
        }
        return $keys === [] ? [''] : array_values(array_unique($keys));
    }

    /**
     * Samovyměření k faktuře: interní doklad z roku faktury, z následujícího (faktura
     * z prosince samovyměřená v lednu) nebo z předchozího. Hledá se podle čísla faktury,
     * pak podle jeho číslic a nakonec podle čísla dokladu dodavatele; doklad už přiřazený
     * jiné faktuře se přeskočí. Podle číslic ani dokladu dodavatele se nepřiřadí interní
     * doklad, jehož popis jmenuje jiný doklad z `PFaktury` („PDP k PF260029" nepatří
     * k dokladu k platbě DPP260029, i když ten je převáděný dřív nebo PF260029 už převzatý
     * minulým převodem).
     *
     * @param array<string,array<int,list<array<string,mixed>>>> $selfAssessed
     * @param array<string,bool> $used
     * @param array<string,bool> $purchaseNumbers čísla všech přijatých dokladů agendy (velkými písmeny bez mezer)
     * @return array<string,mixed>|null
     */
    private static function pickSelfAssessment(array $selfAssessed, string $docNo, int $year, string $vendorDocument = '', array $used = [], array $purchaseNumbers = []): ?array
    {
        $own = mb_strtoupper(preg_replace('/\s+/u', '', $docNo) ?? '');
        $keys = [$own];
        $digits = preg_replace('/\D+/', '', $docNo) ?? '';
        if (strlen($digits) >= 4) {
            $keys[] = '#' . $digits;
        }
        $vendor = mb_strtoupper(preg_replace('/\s+/u', '', $vendorDocument) ?? '');
        if ($vendor !== '') {
            $keys[] = '@' . $vendor;
        }
        foreach ($keys as $i => $key) {
            if ($key === '' || !isset($selfAssessed[$key])) {
                continue;
            }
            foreach ([$year, $year + 1, $year - 1] as $y) {
                foreach ($selfAssessed[$key][$y] ?? [] as $sa) {
                    if (isset($used[$sa['key']])) {
                        continue;
                    }
                    if ($i > 0 && ($sa['ref'] ?? null) !== null && $sa['ref'] !== $own && isset($purchaseNumbers[$sa['ref']])) {
                        continue;
                    }
                    return $sa;
                }
            }
        }
        return null;
    }

    /**
     * Položky faktury se samovyměřením = řádky interního dokladu (základ, sazba a kód
     * zařazení podle výstupního řádku), nárok na odpočet podle zrcadlového řádku. Money
     * samovyměřuje kurzem ke dni plnění, takže základ se od částky faktury může lišit —
     * rozdíl zůstane jako položka bez DPH s kódem mimo předmět daně, aby doklad seděl na
     * závazek. Bez kódu by ji evidence DPH podle příznaku samovyměření na hlavičce
     * zdanila ({@see VatReturnLineClassifier::PURCHASE_OUTSIDE_SCOPE_CODE}). Hlavička kód
     * nenese: položka rozdílu by jinak zdědila kód přenesené povinnosti.
     *
     * @param array<string,mixed> $sa
     * @param array{items:list<array<string,mixed>>,base:float,vat:float,total:float,rounding:float} $amounts
     * @param array{reasons:list<string>,vat_deduction:string,code:?string,kind:string,fixed_asset:bool} $class
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    private function applySelfAssessment(array $sa, array $amounts, array $class, string $taxDate): array
    {
        $items = [];
        $base = 0.0;
        foreach ($sa['lines'] as $line) {
            $items[] = ['base' => $line['base'], 'rate' => $line['rate'], 'vat' => 0.0,
                'rate_id' => $this->rateId($line['rate'], $taxDate), 'code' => $line['code']];
            $base += $line['base'];
        }
        $diff = round($amounts['total'] - $base, 2);
        if (abs($diff) >= 0.01) {
            $items[] = ['base' => $diff, 'rate' => 0.0, 'vat' => 0.0, 'rate_id' => $this->rateId(0.0, $taxDate),
                'code' => VatReturnLineClassifier::PURCHASE_OUTSIDE_SCOPE_CODE];
        }
        $amounts['items'] = $items;
        $amounts['base'] = $amounts['total'];
        $amounts['vat'] = 0.0;
        $amounts['rounding'] = 0.0;
        $class['vat_deduction'] = $sa['deduction'];
        $class['code'] = null;
        $class['fixed_asset'] = $sa['fixed_asset'];
        return [$amounts, $class];
    }

    /** Způsob úhrady z Money (volný text `Uhrada`, viz {@see \MyInvoice\Service\Export\MoneyS3XmlExporter}). */
    public static function paymentMethod(string $label): string
    {
        $l = mb_strtolower(trim($label));
        return match (true) {
            $l === '' => 'bank_transfer',
            str_contains($l, 'kart') => 'card',
            str_contains($l, 'hotov') => 'cash',
            str_contains($l, 'dobír') || str_contains($l, 'dobir') => 'cash_on_delivery',
            str_contains($l, 'inkas') => 'direct_debit',
            str_contains($l, 'zápoč') || str_contains($l, 'zapoc') => 'offset',
            str_contains($l, 'převod') || str_contains($l, 'prevod') || str_contains($l, 'příkaz') || str_contains($l, 'prikaz') => 'bank_transfer',
            default => 'other',
        };
    }

    /**
     * Číslo dokladu, které ve firmě ještě není. Money čísluje řady každý rok od začátku,
     * takže FP001 z roku 2025 narazí na FP001 z roku 2024 — dostane příponu roku, stejně
     * jako pokladní doklady ({@see CashBankImporter}).
     *
     * @return array{number:string,suffixed:bool}|null
     */
    private function freeNumber(string $table, int $supplierId, string $docNo, int $year): ?array
    {
        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM {$table} WHERE supplier_id = ? AND varsymbol = ? LIMIT 1");
        $suffix = '/' . $year;
        foreach ([[mb_substr($docNo, 0, 20), false], [mb_substr($docNo, 0, 20 - mb_strlen($suffix)) . $suffix, true]] as [$candidate, $suffixed]) {
            $stmt->execute([$supplierId, $candidate]);
            if ($stmt->fetchColumn() === false) {
                return ['number' => $candidate, 'suffixed' => $suffixed];
            }
        }
        return null;
    }

    /**
     * @param array{number:string,suffixed:bool} $number
     * @param list<string> $reasons
     */
    private function reportNumberAndReview(ImportContext $ctx, string $step, string $docNo, int $year, array $number, array $reasons): void
    {
        $p = $ctx->protocol;
        if ($number['suffixed']) {
            $p->count($step, 'suffixed');
            $p->info($step, 'number_suffixed', "Doklad {$docNo} ({$year}): číslo už ve firmě je, převzat jako {$number['number']}.", ['document_no' => $docNo, 'year' => $year]);
        }
        if ($reasons !== []) {
            $p->count($step, 'review');
            $p->warn($step, 'needs_review', "Doklad {$docNo} ({$year}) převzat jako koncept k ruční kontrole: " . implode('; ', $reasons)
                . '. Do DPH ani do účtování nevstoupí, dokud ho neopravíte a nepotvrdíte.', ['document_no' => $docNo, 'year' => $year, 'reasons' => $reasons]);
        }
    }

    /**
     * Opakovaný převod (novější zálohy) už převedený doklad NEPŘEPISUJE — mohl být mezitím
     * zaúčtovaný, spárovaný nebo upravený v MyÚčtu. Liší-li se ale v Money, protokol to
     * řekne, ať ho účetní upraví ručně.
     *
     * @param array<string,mixed> $r
     */
    /**
     * Liší se celkem dokladu z Money od převzatého dokladu (doklad převedený před otisky)?
     *
     * @param array<string,mixed> $r
     */
    private function changedInMoney(ImportContext $ctx, string $table, int $id, array $r): bool
    {
        if (!array_key_exists('CelkemSDPH', $r)) {
            return false;
        }
        $stmt = $this->homeTotalQuery($table);
        $stmt->execute([$id, $ctx->supplierId]);
        $stored = $stmt->fetchColumn();
        return $stored !== false && abs((float) $stored - self::expectedTotal($r)) >= 0.005;
    }

    private function reportChangedInMoney(ImportContext $ctx, string $step, string $table, int $id, string $docNo, int $year, array $r): bool
    {
        if (!array_key_exists('CelkemSDPH', $r)) {
            return false;
        }
        $stmt = $this->homeTotalQuery($table);
        $stmt->execute([$id, $ctx->supplierId]);
        $stored = $stmt->fetchColumn();
        $money = self::expectedTotal($r);
        if ($stored === false || abs((float) $stored - $money) < 0.005) {
            return false;
        }
        $ctx->protocol->count($step, 'changed');
        $ctx->protocol->warn($step, 'changed_in_money', sprintf(
            'Doklad %s (%d) se v Money od převodu změnil (celkem %s → %s). V MyÚčtu zůstává beze změny, upravte ho ručně.',
            $docNo, $year, number_format((float) $stored, 2, ',', ' '), number_format($money, 2, ',', ' ')
        ), ['document_no' => $docNo, 'year' => $year, 'id' => $id]);
        return true;
    }

    private function homeTotalQuery(string $table): \PDOStatement
    {
        $home = ForeignCurrencyTakeover::homeAmountSql('d.total_with_vat', 'd.exchange_rate');
        $total = $table === 'invoices' ? IssuedCzkAmounts::grossSql('d', $home) : $home;
        return $this->db->pdo()->prepare("SELECT {$total} FROM {$table} d WHERE id = ? AND supplier_id = ?");
    }

    /**
     * Stav pro aktualizaci převzatých dokladů ({@see DocumentRefresh}) v letech, do kterých
     * převod zapisuje: uložené otisky, dnešní stav dokladů a doklady se zásahem uživatele.
     *
     * @param array<string,int> $existing klíč mapy => id dokladu
     * @return array{issued:bool,stored:array<string,?string>,states:array<int,array<string,mixed>>,touched:array<int,true>,fingerprints:array<string,array{0:int,1:string}>,updated:list<string>,kept:list<string>}
     */
    private function refreshState(ImportContext $ctx, bool $issued, array $existing): array
    {
        $kind = $issued ? MoneyS3ImportRepository::KIND_INVOICE : MoneyS3ImportRepository::KIND_PURCHASE_INVOICE;
        $ids = [];
        if (!$ctx->options->relinkOnly && !$ctx->taxRecords) {
            foreach ($existing as $key => $id) {
                if ($ctx->yearWritable((int) explode('|', (string) $key, 2)[0])) {
                    $ids[] = (int) $id;
                }
            }
        }
        return [
            'issued' => $issued,
            'stored' => $ids === [] ? [] : $this->map->fingerprints($ctx->supplierId, $kind),
            'states' => $ids === [] ? [] : $this->documentRefresh->states($ctx->supplierId, $issued, $ids),
            'touched' => $ids === [] ? [] : $this->documentRefresh->touched($ctx->supplierId, $issued, $ids, $ctx->keptEntries),
            'fingerprints' => [],
            'updated' => [],
            'kept' => [],
        ];
    }

    /**
     * Převzatý doklad při opakovaném převodu. V roce, do kterého převod zapisuje, se doklad,
     * který Money změnilo, aktualizuje podle Money ({@see DocumentRefresh}); s dokladem, se
     * kterým se v MyÚčtu pracovalo, nebo se změnou druhu, členění DPH či měny převod nic
     * nedělá a změnu ohlásí. V uzavřeném roce a u dokladu převedeného před zavedením otisků
     * změnu jen ohlásí.
     *
     * @param array<string,mixed> $refresh {@see refreshState()}
     * @param array<string,mixed> $r
     * @param list<array<string,mixed>> $sourceItems položky faktury Money
     */
    private function refreshExisting(ImportContext $ctx, bool $issued, array &$refresh, string $key, int $id, string $docNo, int $year, array $r, array $sourceItems): void
    {
        $step = $issued ? self::STEP_ISSUED : self::STEP_PURCHASE;
        $table = $issued ? 'invoices' : 'purchase_invoices';
        $current = $refresh['states'][$id] ?? null;
        if ($current === null) {
            $this->reportChangedInMoney($ctx, $step, $table, $id, $docNo, $year, $r);
            return;
        }
        $source = DocumentRefresh::sourceHash($r);
        $stored = $refresh['stored'][$key] ?? null;
        if ($stored === null) {
            // Převedený před zavedením otisků: změnu jen ohlásit, shodný doklad dostane otisk.
            if (!$this->reportChangedInMoney($ctx, $step, $table, $id, $docNo, $year, $r)) {
                $refresh['fingerprints'][$key] = [$id, DocumentRefresh::fingerprint($source, $current['state'])];
            }
            return;
        }
        if (substr($stored, 0, 32) === $source) {
            return;
        }
        $label = "{$docNo} ({$year})";
        // Změnu čísla dokladu dodavatele, doručení, symbolu, zaúčtování, zálohy či druhu
        // aktualizace nepřenese - doklad se ponechá a ohlásí.
        $updated = !DocumentRefresh::otherFieldsChanged($stored, $source)
            && substr($stored, 32) === $current['state'] && !isset($refresh['touched'][$id])
            && $this->updateDocument($ctx, $issued, $id, $r, $current, $sourceItems);
        if (!$updated) {
            $refresh['kept'][] = $label;
            $ctx->protocol->count($step, 'changed');
            return;
        }
        $refresh['updated'][] = $label;
        $ctx->protocol->count($step, 'updated');
        $refresh['fingerprints'][$key] = [$id, DocumentRefresh::fingerprint($source, $this->documentRefresh->states($ctx->supplierId, $issued, [$id])[$id]['state'] ?? '')];
    }

    /**
     * Přepíše doklad podle Money ({@see prepareUpdate()}); false = doklad převod nezmění.
     *
     * @param array<string,mixed> $r
     * @param array<string,mixed> $current {@see DocumentRefresh::states()}
     * @param list<array<string,mixed>> $sourceItems
     */
    private function updateDocument(ImportContext $ctx, bool $issued, int $id, array $r, array $current, array $sourceItems): bool
    {
        $prepared = $this->prepareUpdate($ctx, $issued, $r, $current, $sourceItems);
        if ($prepared === null) {
            return false;
        }
        $this->documentRefresh->update($ctx->supplierId, $issued, $id, $prepared['header'], $prepared['items'], $this->writer);
        if ($issued) {
            $ctx->refreshedInvoices[] = $id;
        } else {
            $this->writeDeductionSplit($ctx, $id, trim((string) ($r['Doklad'] ?? '')), (int) $ctx->yearOf($r), $prepared['class'], $prepared['split']);
        }
        return true;
    }

    /**
     * Nový stav dokladu podle Money, pokud ho aktualizace umí zapsat: změnily se jen částky,
     * data a položky, doklad je v CZK bez přenesené povinnosti, ve stavu, který převod
     * založil, v zapisovatelném období bez podaného přiznání DPH a jeho druh i členění DPH
     * zůstávají. Jinak null - doklad se nemění.
     *
     * @param array<string,mixed> $r
     * @param array<string,mixed> $current {@see DocumentRefresh::states()}
     * @param list<array<string,mixed>> $sourceItems
     * @return array{header:array{issue_date:string,tax_date:string,due_date:string,base:float,vat:float,total:float,rounding:float},items:list<MigratedDocumentItem>,class:array<string,mixed>,split:list<array<string,mixed>>}|null
     */
    private function prepareUpdate(ImportContext $ctx, bool $issued, array $r, array $current, array $sourceItems, bool $quiet = false): ?array
    {
        $issue = self::date($r, ['Vystaveno', 'DatUcPr']);
        if ($issue === null || !in_array($current['status'], $issued ? ['issued', 'sent', 'reminded', 'paid'] : ['received', 'booked', 'paid'], true)
            || $current['reverse_charge'] || $current['currency'] !== 'CZK' || !in_array(self::currency($r), ['', 'CZK'], true)) {
            return null;
        }
        $taxDate = self::date($r, ['PlnenoDPH']) ?? $issue;
        if (!$ctx->writable($taxDate) || !$ctx->writable($issue) || !$ctx->writable($current['tax_date'] ?? $current['issue_date']) || !$ctx->writable($current['issue_date'])) {
            return null;
        }
        // Doklad v období s podaným přiznáním DPH, kontrolním nebo OSS hlášením (staré i nové
        // datum plnění, u přijatého dokladu i den nároku na odpočet) převod nepřepisuje.
        if ($this->documentRefresh->filedPeriod($ctx->supplierId, [$current['tax_date'] ?? $current['issue_date'], $taxDate, $current['received_at']]) !== null) {
            return null;
        }
        $step = $issued ? self::STEP_ISSUED : self::STEP_PURCHASE;
        try {
            $amounts = $this->amounts($ctx, $step, trim((string) ($r['Doklad'] ?? '')), $r, $taxDate, $quiet);
        } catch (MoneyS3Exception) {
            return null;
        }
        if ($issued) {
            [$class, $amounts] = self::classifyLines($r, true, $amounts, self::lineCodes($r, $sourceItems), $ctx->vatSubjects());
            if ($current['client_id'] !== null) {
                $class['code'] = $this->clientCountry->saleCode($class['code'], $ctx->supplierId, $current['client_id']);
                foreach ($amounts['items'] as $i => $item) {
                    if (array_key_exists('code', $item)) {
                        $amounts['items'][$i]['code'] = $this->clientCountry->saleCode($item['code'], $ctx->supplierId, $current['client_id']);
                    }
                }
            }
            if ($class['reasons'] !== [] || $class['kind'] !== $current['invoice_type'] || $class['code'] !== $current['vat_classification_code']) {
                return null;
            }
            $items = self::issuedItems($r, $amounts, $class, self::lineDescriptions($sourceItems));
        } else {
            $class = self::classify($r, false, $amounts['vat']);
            if ($class['reasons'] !== [] || (int) ($r['RevCH'] ?? 0) === 1 || $class['kind'] !== $current['document_kind'] || $class['code'] !== $current['vat_classification_code']) {
                return null;
            }
            $assets = array_map(static fn (array $item): bool => MigratedDocumentItem::fixedAssetLine($class['fixed_asset'], $item['rate'], $item['vat'],
                ($item['code'] ?? null) === VatReturnLineClassifier::PURCHASE_OUTSIDE_SCOPE_CODE ? null : ($item['code'] ?? null)), $amounts['items']);
            $items = self::purchaseItems($r, $amounts, $class, $assets, self::lineDescriptions($sourceItems));
        }
        return ['header' => [
            'issue_date' => $issue, 'tax_date' => $taxDate, 'due_date' => self::date($r, ['Splatno']) ?? $issue,
            'base' => $amounts['base'], 'vat' => $amounts['vat'], 'total' => $amounts['total'], 'rounding' => $amounts['rounding'],
        ], 'items' => $items, 'class' => $class, 'split' => $issued ? [] : self::deductionSplit($class, $amounts, $sourceItems, $r)];
    }

    /**
     * Smí krok deníku přepsat zápis dokladu podle Money? Jen když doklad zůstane se zápisem
     * v souladu: Money ho nezměnilo, nebo ho krok dokladů podle Money aktualizuje stejnými
     * pravidly ({@see refreshExisting()}, {@see prepareUpdate()}). Doklad, který převod
     * nezmění (zásah uživatele, změna členění DPH, druhu, měny, přenesené povinnosti, podané
     * období, doklad převedený před otisky se změnou), drží i svůj zápis.
     *
     * @param 'invoice'|'purchase_invoice' $docType
     */
    public function documentFollowsEntry(ImportContext $ctx, string $docType, int $docId): bool
    {
        $issued = $docType === 'invoice';
        $kind = $issued ? MoneyS3ImportRepository::KIND_INVOICE : MoneyS3ImportRepository::KIND_PURCHASE_INVOICE;
        $key = $this->moneyDocumentKeys($ctx, $issued)[$docId] ?? null;
        $source = $key !== null ? $this->moneyDocuments($ctx, $issued, (int) explode('|', $key, 2)[0]) : ['rows' => [], 'codes' => []];
        $r = $key !== null ? ($source['rows'][$key] ?? null) : null;
        $current = $this->documentRefresh->states($ctx->supplierId, $issued, [$docId])[$docId] ?? null;
        if ($key === null || $current === null) {
            return $current === null;
        }
        if ($r === null) {
            return false;
        }
        $stored = $this->map->fingerprints($ctx->supplierId, $kind, $key)[$key] ?? null;
        $hash = DocumentRefresh::sourceHash($r);
        if ($stored === null) {
            return !$this->changedInMoney($ctx, $issued ? 'invoices' : 'purchase_invoices', $docId, $r);
        }
        if (substr($stored, 0, 32) === $hash) {
            return true;
        }
        return !DocumentRefresh::otherFieldsChanged($stored, $hash)
            && substr($stored, 32) === $current['state']
            && $this->documentRefresh->touched($ctx->supplierId, $issued, [$docId], $ctx->keptEntries) === []
            && $this->prepareUpdate($ctx, $issued, $r, $current, $source['codes'][$r['__dir'] . '|' . (int) ($r['Cislo'] ?? 0)] ?? [], true) !== null;
    }

    /**
     * Klíč mapy převodu podle id dokladu (jednou za běh).
     *
     * @return array<int,string>
     */
    private function moneyDocumentKeys(ImportContext $ctx, bool $issued): array
    {
        $this->moneyDocuments ??= new \WeakMap();
        $cached = $this->moneyDocuments[$ctx] ?? [];
        if (!isset($cached['keys'][(int) $issued])) {
            $kind = $issued ? MoneyS3ImportRepository::KIND_INVOICE : MoneyS3ImportRepository::KIND_PURCHASE_INVOICE;
            $cached['keys'][(int) $issued] = array_map('strval', array_flip($this->map->all($ctx->supplierId, $kind)));
            $this->moneyDocuments[$ctx] = $cached;
        }
        return $cached['keys'][(int) $issued];
    }

    /**
     * Doklady Money jednoho roku (adresáře roku podle rozvrhu) pro krok deníku, po letech
     * - krok deníku zná rozvrh jen do roku, který právě převádí: `rows` klíč => řádek Money,
     * `codes` členění řádků vydaných dokladů. Zapisovatelnost roku posoudí až
     * {@see prepareUpdate()}.
     *
     * @return array{rows:array<string,array<string,mixed>>,codes:array<string,list<array<string,mixed>>>}
     */
    private function moneyDocuments(ImportContext $ctx, bool $issued, int $year): array
    {
        $this->moneyDocuments ??= new \WeakMap();
        $cached = $this->moneyDocuments[$ctx] ?? [];
        if (isset($cached['years'][(int) $issued][$year])) {
            return $cached['years'][(int) $issued][$year];
        }
        $rows = [];
        $codes = [];
        foreach ($ctx->dirYears as $dir => $dirYear) {
            if ($dirYear !== $year) {
                continue;
            }
            $path = $ctx->backup->dir() . DIRECTORY_SEPARATOR . $dir;
            foreach ($ctx->backup->table($issued ? 'VFaktury' : 'PFaktury', $path)?->rows() ?? [] as $r) {
                $docNo = trim((string) ($r['Doklad'] ?? ''));
                if ($docNo !== '') {
                    $rows[self::documentKey($year, $docNo)] = ['__dir' => (string) $dir] + $r;
                }
            }
            if ($issued) {
                foreach ($ctx->backup->table('VFaktPol', $path)?->rows(['Cislo', 'SazbaDPH', 'KodDPH', 'Cena', 'PocetMJ']) ?? [] as $item) {
                    if (round((float) ($item['Cena'] ?? 0), 2) !== 0.0) {
                        $codes[$dir . '|' . (int) ($item['Cislo'] ?? 0)][] = $item;
                    }
                }
            }
        }
        $cached['years'][(int) $issued][$year] = ['rows' => $rows, 'codes' => $codes];
        $this->moneyDocuments[$ctx] = $cached;
        return $cached['years'][(int) $issued][$year];
    }

    /**
     * Otisky zapsaných dokladů do mapy převodu a protokol aktualizace převzatých dokladů.
     *
     * @param array<string,mixed> $refresh {@see refreshState()}
     */
    private function finishRefresh(ImportContext $ctx, string $step, string $kind, array $refresh): void
    {
        if ($refresh['fingerprints'] !== []) {
            $this->map->setFingerprints($ctx->supplierId, $kind, $refresh['fingerprints']);
        }
        $list = static fn (array $docs): string => implode(', ', array_slice($docs, 0, 20)) . (count($docs) > 20 ? ', …' : '');
        if ($refresh['updated'] !== []) {
            $ctx->protocol->info($step, 'documents_refreshed', sprintf(
                '%d dokladů Money od minulého převodu změnilo; v MyÚčtu se s nimi nepracovalo, převod je aktualizoval podle Money (částky, data, položky): %s.',
                count($refresh['updated']), $list($refresh['updated']),
            ), ['documents' => array_slice($refresh['updated'], 0, ImportProtocol::LIST_LIMIT)]);
        }
        if ($refresh['kept'] !== []) {
            $ctx->protocol->warn($step, 'changed_in_money', sprintf(
                '%d dokladů Money od minulého převodu změnilo, převod je ale nezměnil: v MyÚčtu se s nimi už pracovalo (úhrada, párování, odeslání, úprava, navázaný doklad nebo zápis), leží v uzavřeném nebo zamčeném období či v období s podaným přiznáním DPH nebo kontrolním hlášením, nebo se změnilo, co převod nepřenese (druh dokladu, členění DPH, měna, číslo dokladu dodavatele, doručení, symbol, záloha). Upravte je ručně podle Money: %s.',
                count($refresh['kept']), $list($refresh['kept']),
            ), ['documents' => array_slice($refresh['kept'], 0, ImportProtocol::LIST_LIMIT)]);
        }
    }

    /**
     * Položky přijatého dokladu ze sazeb ({@see amounts()}).
     *
     * @param array{items:list<array<string,mixed>>} $amounts
     * @param array<string,mixed> $class
     * @param array<int,bool> $assets
     * @param array<int|string,string> $descriptions
     * @return list<MigratedDocumentItem>
     */
    private static function purchaseItems(array $r, array $amounts, array $class, array $assets, array $descriptions): array
    {
        $items = [];
        foreach ($amounts['items'] as $i => $item) {
            $items[$i] = MigratedDocumentItem::purchase(
                $descriptions[self::rateKey($item['rate'])] ?? self::headerDescription($r),
                1.0, 'ks', $item['base'], $item['rate_id'], $item['rate'],
                $item['base'], $item['vat'], round($item['base'] + $item['vat'], 2),
                $item['code'] ?? $class['code'],
                $assets[$i],
            );
        }
        return $items;
    }

    /**
     * Položky vydaného dokladu ze sazeb ({@see amounts()}).
     *
     * @param array{items:list<array<string,mixed>>} $amounts
     * @param array<string,mixed> $class
     * @param array<int|string,string> $descriptions
     * @return list<MigratedDocumentItem>
     */
    private static function issuedItems(array $r, array $amounts, array $class, array $descriptions): array
    {
        $items = [];
        foreach ($amounts['items'] as $i => $item) {
            $items[$i] = self::issuedItem($descriptions[self::rateKey($item['rate'])] ?? self::headerDescription($r),
                $item['base'], $item['vat'], $item['rate_id'], $item['rate'], array_key_exists('code', $item) ? $item['code'] : $class['code'],
                $item['home_base'] ?? null, $item['home_vat'] ?? null);
        }
        return $items;
    }

    /**
     * @param list<MigratedDocumentItem> $items
     * @return list<array{0:float,1:float}>
     */
    private static function itemAmounts(array $items): array
    {
        return array_map(static fn (MigratedDocumentItem $i): array => [$i->totalWithoutVat, $i->totalVat], array_values($items));
    }

    /**
     * Celkem dokladu tak, jak ho převod uloží ({@see amounts()}): součet sazeb, rozdíl do 1 Kč
     * proti `CelkemSDPH` je zaokrouhlení. Konečná faktura po odpočtu zálohy má v `CelkemSDPH`
     * celou cenu, ale v sazbách jen doplatek — převedený doklad nese doplatek, takže porovnávat
     * se musí s ním, ne se syrovým `CelkemSDPH`. Bez vedlejších účinků.
     *
     * @param array<string,mixed> $r
     */
    private static function expectedTotal(array $r): float
    {
        $sumBase = 0.0;
        $sumVat = 0.0;
        $lines = self::rateLines($r);
        foreach ($lines as $line) {
            $sumBase += $line['base'];
            $sumVat += $line['vat'];
        }
        $moneyTotal = array_key_exists('CelkemSDPH', $r) ? round((float) $r['CelkemSDPH'], 2) : null;
        if ($lines === []) {
            return $moneyTotal ?? 0.0;
        }
        $total = round(round($sumBase, 2) + round($sumVat, 2), 2);
        if ($moneyTotal !== null && abs($moneyTotal - $total) >= 0.005 && abs(round($moneyTotal - $total, 2)) <= self::ROUNDING_LIMIT) {
            return $moneyTotal;
        }
        return $total;
    }

    /** @param list<string> $reasons */
    private static function note(string $docNo, array $reasons, ForeignCurrencyDecision $fx): string
    {
        $note = 'Převzato z Money S3, doklad ' . $docNo;
        if ($fx->note() !== null) {
            $note .= '; ' . $fx->note();
        }
        return $reasons === [] ? $note : $note . '. K ruční kontrole: ' . implode('; ', $reasons) . '.';
    }

    /**
     * Doklad v cizí měně (`Mena`, `Kurs` za `PocetJedn`) v jeho měně, když základ a daň
     * po sazbách v měně (`ValutyZakN`, `ValutyDPHN`) kurzem dají přesně Kč z Money
     * ({@see ForeignCurrencyTakeover}). `$amounts` se pak přepíše na částky v měně.
     *
     * @param array<string,mixed> $r
     * @param array{items:list<array<string,mixed>>,base:float,vat:float,total:float,rounding:float} $amounts MĚNÍ SE
     */
    private function takeOverCurrency(ImportContext $ctx, array $r, array &$amounts, ?string $blocked): ForeignCurrencyDecision
    {
        $units = (float) ($r['PocetJedn'] ?? 0);
        $fx = $this->foreignCurrency->decide($ctx->supplierId, self::currency($r), (float) ($r['Kurs'] ?? 0), $units > 0.0 ? $units : 1.0,
            $amounts['items'], $amounts['total'], $blocked);
        if ($fx->inForeignCurrency()) {
            $amounts['items'] = ForeignCurrencyTakeover::foreignItems($amounts['items']);
            $totals = ForeignCurrencyTakeover::totals($amounts['items']);
            $amounts = ['items' => $amounts['items'], 'base' => $totals['base'], 'vat' => $totals['vat'], 'total' => $totals['total'], 'rounding' => 0.0];
        }
        return $fx;
    }

    /**
     * Položky dokladu po sazbách a jeho součty. DPH se bere z Money (`DPH_1` …), když ho
     * doklad nese, jinak se dopočte ze základu. Rozdíl proti celku z Money do 1 Kč je
     * zaokrouhlení dokladu, větší rozdíl se ohlásí (rekonciliace dokladů proti deníku
     * ho pak ukáže i v součtu).
     *
     * @param array<string,mixed> $r
     * @return array{items:list<array{base:float,rate:float,vat:float,rate_id:int}>,base:float,vat:float,total:float,rounding:float}
     */
    private function amounts(ImportContext $ctx, string $step, string $docNo, array $r, string $taxDate, bool $quiet = false): array
    {
        $items = [];
        foreach (self::rateLines($r) as $line) {
            $items[] = ['base' => $line['base'], 'rate' => $line['rate'], 'vat' => $line['vat'], 'rate_id' => $this->rateId($line['rate'], $taxDate)]
                + array_intersect_key($line, ['foreign_base' => true, 'foreign_vat' => true]);
        }
        $sumBase = round(array_sum(array_column($items, 'base')), 2);
        $sumVat = round(array_sum(array_column($items, 'vat')), 2);
        $moneyTotal = array_key_exists('CelkemSDPH', $r) ? round((float) $r['CelkemSDPH'], 2) : null;
        // Konečná faktura po odečtu zálohy: `CelkemSDPH` je celá cena, sazby (a doklad
        // v MyÚčtu) jen doplatek; odečtená záloha je v `SumZaloha` se záporným znaménkem.
        $advance = round((float) ($r['SumZaloha'] ?? 0), 2);
        if ($moneyTotal !== null && $advance !== 0.0 && abs($moneyTotal + $advance - round($sumBase + $sumVat, 2)) < 0.005) {
            $moneyTotal = round($moneyTotal + $advance, 2);
        }

        if ($items === [] && $moneyTotal !== null && $moneyTotal !== 0.0) {
            $items[] = ['base' => $moneyTotal, 'rate' => 0.0, 'vat' => 0.0, 'rate_id' => $this->rateId(0.0, $taxDate)];
            $sumBase = $moneyTotal;
        }
        $total = round($sumBase + $sumVat, 2);
        $rounding = 0.0;
        $summaryMismatch = false;
        if ($moneyTotal !== null && abs($moneyTotal - $total) >= 0.005) {
            $diff = round($moneyTotal - $total, 2);
            $summaryMismatch = abs($diff) > self::ROUNDING_LIMIT;
            if (!$summaryMismatch) {
                $rounding = $diff;
                $total = $moneyTotal;
            } elseif (!$quiet) {
                $ctx->protocol->warn($step, 'total_mismatch', sprintf(
                    'Doklad %s: součet sazeb %s nesedí na celkem %s z Money.',
                    $docNo, number_format($total, 2, ',', ' '), number_format($moneyTotal, 2, ',', ' ')
                ), ['document_no' => $docNo]);
            }
        }
        return ['items' => $items, 'base' => $sumBase, 'vat' => $sumVat, 'total' => $total,
            'rounding' => $rounding, 'summary_mismatch' => $summaryMismatch];
    }

    /**
     * Nenulové sazby dokladu Money v pořadí `Zaklad_0` (mimo DPH), `Zaklad_1` … `Zaklad_6`.
     * Daň z Money (`DPH_n`, starší `DPHn`), když ji doklad nese, jinak dopočtená ze základu.
     *
     * @param array<string,mixed> $r
     * @return list<array{base:float,rate:float,vat:float}>
     */
    private static function rateLines(array $r): array
    {
        $slots = [['Zaklad_0', null, [], 0]];
        for ($i = 1; $i <= self::RATE_SLOTS; $i++) {
            $slots[] = ['Zaklad_' . $i, 'SazbaDPH' . $i, ['DPH_' . $i, 'DPH' . $i], $i];
        }
        $lines = [];
        foreach ($slots as [$baseField, $rateField, $vatFields, $slot]) {
            $base = round((float) ($r[$baseField] ?? 0), 2);
            if ($base === 0.0) {
                continue;
            }
            $rate = $rateField === null ? 0.0 : (float) ($r[$rateField] ?? 0);
            $vat = null;
            foreach ($vatFields as $vatField) {
                if (array_key_exists($vatField, $r)) {
                    $vat = round((float) $r[$vatField], 2);
                    break;
                }
            }
            $lines[] = ['base' => $base, 'rate' => $rate, 'vat' => $vat ?? round($base * $rate / 100, 2)] + self::foreignLine($r, $slot);
        }
        return $lines;
    }

    /**
     * Základ a daň sazby v měně dokladu (`ValutyZakN`, `ValutyDPHN`), je-li doklad v cizí
     * měně - čte je jen převzetí dokladu v měně ({@see ForeignCurrencyTakeover}).
     *
     * @param array<string,mixed> $r
     * @return array{foreign_base?:float,foreign_vat?:float}
     */
    private static function foreignLine(array $r, int $slot): array
    {
        if (self::currency($r) === '' || !is_numeric($r['ValutyZak' . $slot] ?? null) || ($slot > 0 && !is_numeric($r['ValutyDPH' . $slot] ?? null))) {
            return [];
        }
        return [
            'foreign_base' => round((float) $r['ValutyZak' . $slot], 2),
            'foreign_vat' => $slot > 0 ? round((float) $r['ValutyDPH' . $slot], 2) : 0.0,
        ];
    }

    /** Cizí měna dokladu Money (`Mena`), prázdné = Kč. @param array<string,mixed> $r */
    private static function currency(array $r): string
    {
        $currency = MoneyS3Currency::code($r['Mena'] ?? null);
        return $currency === 'CZK' ? '' : $currency;
    }

    private function rateId(float $rate, string $date): int
    {
        return $this->rates->find($rate, $date)
            ?? throw new MoneyS3Exception('unknown_vat_rate', 'Sazba DPH ' . $rate . ' % není v číselníku sazeb.', ['rate' => $rate]);
    }

    /**
     * Doklad se sazbou DPH, kterou číselník firmy nezná, se nepřevede a ostatní doklady
     * kroku ano - jako u POHODY a PREMIER. Jiná výjimka letí dál.
     */
    private function skipUnknownRate(ImportContext $ctx, string $step, string $docNo, int $year, MoneyS3Exception $e): void
    {
        if ($e->errorCode !== 'unknown_vat_rate') {
            throw $e;
        }
        $rate = (float) ($e->context['rate'] ?? 0);
        $ctx->protocol->difference($step, 'unknown_vat_rate', sprintf(
            'Doklad %s (%d): sazba DPH %s %% není v číselníku sazeb firmy, nepřevzat. Založte ji v Systém → Sazby a číselníky → Sazby DPH a převod zopakujte.',
            $docNo, $year, rtrim(rtrim(number_format($rate, 2, ',', ''), '0'), ','),
        ), ['document_no' => $docNo, 'year' => $year, 'rate' => $rate]);
    }

    /**
     * Položka vydaného dokladu z jedné sazby Money.
     *
     * Převedená faktura není OSS: Money S3 v záloze místo plnění pro OSS nedrží,
     * a kdyby šlo o OSS, podané přiznání za ten rok už je v Money. Je to ZÁMĚRNÁ
     * odlišnost od převodu z Pohody, kde členění mimo přiznání prochází
     * {@see OssMigrationPolicy} - Pohoda na rozdíl od Money nese na položce sazbu státu
     * spotřeby i měrnou jednotku, takže je z čeho rozhodovat. Sjednotit to jde teprve
     * tehdy, až půjde z Money zjistit totéž.
     */
    private static function issuedItem(string $description, float $base, float $vat, int $rateId, float $rate, ?string $code, ?float $homeBase = null, ?float $homeVat = null): MigratedDocumentItem
    {
        return MigratedDocumentItem::issued(
            $description,
            1.0, 'ks', $base, $rateId, $rate,
            $base, $vat, round($base + $vat, 2),
            $code,
            OssMigrationPolicy::DOMESTIC_COLUMNS,
            importTaxBaseCzk: $homeBase,
            importTaxVatCzk: $homeVat,
        );
    }

    /** @param array{name:string,ico:string,dic:string,street:string,city:string,zip:string,country:string} $snapshot */
    private static function snapshotJson(array $snapshot): string
    {
        return (string) json_encode([
            'company_name' => $snapshot['name'], 'street' => $snapshot['street'], 'city' => $snapshot['city'],
            'zip' => $snapshot['zip'], 'ic' => $snapshot['ico'], 'dic' => $snapshot['dic'],
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * První vyplněné datum z polí v pořadí.
     *
     * @param array<string,mixed> $r
     * @param list<string> $fields
     */
    public static function date(array $r, array $fields): ?string
    {
        foreach ($fields as $f) {
            $v = $r[$f] ?? null;
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1) {
                return $v;
            }
        }
        return null;
    }
}
