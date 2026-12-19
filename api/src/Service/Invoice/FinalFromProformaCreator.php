<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AdvanceDeductionRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Oss\OssItemCarryOver;
use MyInvoice\Service\SalesQuote\QuoteInvoiceOrigin;
use MyInvoice\Service\SalesQuote\QuoteInvoiceService;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Support\Sql\AdvanceDrawSql;

/**
 * Vytvoří DRAFT finální faktury (typu `invoice`) k zaplacené proformě.
 *
 * Caller je zodpovědný za:
 *   - ověření vlastnictví (SupplierGuard)
 *   - ověření stavu (proforma musí být `paid` v okamžiku volání nebo v rámci
 *     stejné transakce před voláním)
 *
 * Idempotence: pokud už existuje child faktura (`parent_invoice_id = proformaId`,
 * `invoice_type = 'invoice'`, nebo faktura čerpající zálohu odpočtovým řádkem), vrátí její
 * id a nevytvoří duplikát.
 *
 * Bezpečné vůči vnořeným transakcím — pokud caller už má otevřenou transakci,
 * neotevírá vlastní a neflushuje.
 *
 * ── OSS se PŘENÁŠÍ ze zdrojových dokladů, nederivuje se znovu ───────────────────────
 * Vyúčtovací faktura je TOTÉŽ plnění TÉMUŽ odběrateli jako proforma, jen zapsané
 * daňovým dokladem — místo plnění se změnit nemůže. Do sjednocení se ale OSS sloupce
 * nekopírovaly vůbec, takže se OSS řádek proformy stal na vyúčtování TUZEMSKÝM a cizí
 * daň skončila na ř. 1 českého přiznání. Přenos (a proč ne derivace) řeší
 * {@see OssItemCarryOver}; platí pro OBOJE řádky dokladu:
 *   - zkopírované položky proformy → OSS profil položky proformy,
 *   - záporné odpočtové řádky § 37a → OSS profil řádku daňového dokladu, který
 *     odečítají. Bez toho by kladná polovina opravy ležela v OSS podání a záporná
 *     v tuzemském přiznání.
 */
final class FinalFromProformaCreator
{
    public function __construct(
        private readonly Connection $db,
        private readonly InvoiceRepository $repo,
        private readonly InvoiceCalculator $calc,
        private readonly AdvanceCycleLock $cycleLock,
        private readonly OssItemCarryOver $ossCarry,
        private readonly StatsRecomputer $stats,
    ) {}

    /**
     * @param int         $proformaId  ID proformy (musí mít invoice_type='proforma')
     * @param int         $userId      created_by; 0 = systémová akce (auto-match)
     * @param string|null $taxDate     YYYY-MM-DD; default = dnes
     * @param string|null $dueDate     YYYY-MM-DD; default = dnes
     * @param float|null  $advance     Výše odečtu zálohy; default = total_with_vat proformy
     * @param float|null  $finalTotal  Celková cena zakázky ve stejném základu, v jakém
     *                                 jsou ceny proformy (netto / brutto podle
     *                                 `prices_include_vat`). Je-li vyšší než součet
     *                                 zkopírovaných položek, doplní se rozdílový řádek —
     *                                 viz {@see self::appendRemainder()}. null = jen
     *                                 rozsah proformy (dosavadní chování).
     * @param bool        $requirePostedReceipt Proforma s DDKP s daní ve firmě s podvojným
     *                                 účetnictvím: přijatá záloha v deníku musí pokrýt, co faktura
     *                                 odečte ({@see AdvanceReceiptGuard}), jinak
     *                                 {@see AdvanceReceiptNotPostedException}. False jen pro
     *                                 automatické vyúčtování uvnitř zápisu úhrady, kdy úhrada
     *                                 ještě zaúčtovaná být nemůže.
     * @return int  ID nového draftu (nebo již existující final faktury)
     */
    public function create(
        int $proformaId,
        int $userId = 0,
        ?string $taxDate = null,
        ?string $dueDate = null,
        ?float $advance = null,
        ?float $finalTotal = null,
        bool $requirePostedReceipt = true,
    ): int {
        return $this->cycleLock->synchronized(
            $proformaId,
            fn (): int => $this->createUnlocked($proformaId, $userId, $taxDate, $dueDate, $advance, $finalTotal, $requirePostedReceipt),
        );
    }

    private function createUnlocked(
        int $proformaId,
        int $userId,
        ?string $taxDate,
        ?string $dueDate,
        ?float $advance,
        ?float $finalTotal = null,
        bool $requirePostedReceipt = true,
    ): int {
        $proforma = $this->repo->find($proformaId);
        if ($proforma === null) {
            throw new \RuntimeException("Proforma {$proformaId} nenalezena.");
        }
        if (($proforma['invoice_type'] ?? '') !== 'proforma') {
            throw new \RuntimeException("Faktura {$proformaId} není zálohová.");
        }

        $pdo = $this->db->pdo();

        // Idempotence: pokud už existuje child final, vrátit její id. Patří sem i faktura,
        // která zálohu čerpá odpočtovým řádkem spolu s dalšími zálohami (AdvanceDrawSql).
        $existing = $pdo->prepare(
            'SELECT i.id FROM (' . AdvanceDrawSql::finalIds('?', '?') . ") fx
               JOIN invoices i ON i.id = fx.id
              WHERE i.status <> 'cancelled'
              ORDER BY i.id LIMIT 1"
        );
        $supplierId = (int) $proforma['supplier_id'];
        $existing->execute([$supplierId, $proformaId, $proformaId, $supplierId]);
        $existingId = $existing->fetchColumn();
        if ($existingId !== false) {
            return (int) $existingId;
        }

        $taxDate = $taxDate ?? date('Y-m-d');
        $dueDate = $dueDate ?? date('Y-m-d');

        // Daňové doklady k přijatým platbám proformy (§ 37a ZDPH): jejich základ/daň
        // se na vyúčtování odečte zápornými řádky per doklad per sazba — daň na finálu
        // pak vychází jen ze zbytku (už zdaněná část se nedaní podruhé). Drafty a
        // storna se nepočítají (nejsou daňovým dokladem).
        // Doklady hledáme přes parent_invoice_id I přes vazbu plateb — kdyby vazba
        // parent chyběla (historicky rozpojený doklad), odpočet nesmí vypadnout.
        // OSS profil vstupuje do SELECT i do GROUP BY: dva řádky daňového dokladu se
        // stejnou sazbou, ale různým místem plnění (OSS do PL × tuzemský), se nesmí
        // slít do jednoho odpočtového řádku — u zákazníkovy konfigurace mají i totéž
        // `vat_rate_id`, protože polská 23% sazba je ve `vat_rates` vedená se zemí CZ.
        // Totéž platí pro klasifikaci: odpočet ruší přesně to, co doklad k platbě vykázal,
        // takže 1c a 26c musí zůstat na svých řádcích přiznání i v režimu KH.
        $taxDocRates = ProformaVatRates::taxDocumentRows($pdo, $this->ossCarry->selectList('ii'), $proformaId);
        $taxDocGross = 0.0;
        foreach ($taxDocRates as $r) {
            $taxDocGross += (float) $r['gross'];
        }
        $taxDocGross = round($taxDocGross, 2);

        // Záloha, jejíž položky sazbu plnění nenesou (převzatá z programu, který zálohy vede
        // bez sazeb): položky konečné faktury nesou sazby jejích DDKP, jinak by odpočtové
        // řádky DDKP vyšly proti nulové sazbě a faktura se zápornou DPH ({@see ProformaVatRates}).
        $taxDocVat = round(array_sum(array_map(static fn (array $r): float => (float) $r['vat'], $taxDocRates)), 2);
        if (ProformaVatRates::itemsWithoutVat((array) $proforma['items']) && abs($taxDocVat) >= 0.005) {
            $proforma['items'] = $this->itemsFromTaxDocuments($proforma, $taxDocRates, $taxDocGross);
        } elseif (ProformaVatRates::ratesUnknown($pdo, $proforma, $taxDate)) {
            throw new ProformaWithoutVatRatesException(sprintf(
                'Zálohová faktura %s je převzatá z Money S3 bez sazeb DPH a nemá daňový doklad k přijaté platbě se sazbou. '
                . 'Konečná faktura by vyšla bez DPH. Vystavte ji ručně se sazbami plnění, nebo nejdřív doplňte sazby položek zálohy.',
                (string) ($proforma['varsymbol'] ?? '#' . $proformaId),
            ));
        }

        VatRateValidityGuard::assertValidOn(
            $pdo,
            array_column(
                array_filter(
                    $proforma['items'],
                    static fn (array $item): bool => (float) ($item['total_with_vat'] ?? 0) > 0.0,
                ),
                'vat_rate_id',
            ),
            $taxDate,
        );

        if ($advance === null) {
            $paidTotal = (float) ($proforma['paid_total'] ?? 0);
            if ($paidTotal > 0 || $taxDocGross > 0) {
                // Odpočet „zálohy" = přijaté platby BEZ vlastního daňového dokladu
                // (platby s dokladem se odečítají zápornými řádky výše — jinak 2×).
                $advance = max(0.0, round($paidTotal - $taxDocGross, 2));
            } else {
                // Legacy: zaplacená proforma bez evidence plateb → plná záloha.
                $advance = (float) $proforma['total_with_vat'];
            }
        } elseif ($taxDocGross > 0) {
            // Explicitní advance z API nese historickou sémantiku „celkem zaplacená
            // záloha" — část krytou daňovými doklady ale odečítají záporné řádky výše;
            // bez korekce by se odečetla dvakrát (záporný amount_to_pay).
            $advance = max(0.0, round($advance - $taxDocGross, 2));
        }
        if ($advance < 0) {
            throw new \RuntimeException('Záloha nesmí být záporná.');
        }

        // Proforma s DDKP s daní: zaúčtování konečné faktury zúčtuje jen přijatou zálohu,
        // kterou nese deník (stejně jako čerpání v AdvancePartialDrawdown). Faktura odečte
        // DDKP odpočtovými řádky a úhradu bez DDKP v hlavičce, obojí musí přijatá záloha krýt.
        if ($requirePostedReceipt && abs($taxDocVat) >= 0.005) {
            (new AdvanceReceiptGuard($this->db))->assertCovers(
                (int) $proforma['supplier_id'],
                $proformaId,
                (string) ($proforma['varsymbol'] ?? ''),
                round($taxDocGross + $advance, 2),
            );
        }

        $noteAbove = ($proforma['language'] ?? 'cs') === 'en'
            ? "Tax document for advance invoice {$proforma['varsymbol']}"
            : "Daňový doklad k zálohové faktuře {$proforma['varsymbol']}";

        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $quoteOrigins = [];
            if ($this->db->hasColumn('invoice_items', 'sales_quote_item_key')) {
                $sourceRows = QuoteInvoiceOrigin::rows($pdo, $proformaId);
                QuoteInvoiceService::assertFinalCanUseQuoteItems(
                    $pdo,
                    $supplierId,
                    $proformaId,
                    $sourceRows,
                    $this->db->hasTable('sales_quote_orders'),
                );
                $quoteOrigins = array_column($sourceRows, 'sales_quote_item_key', 'order_index');
            }
            // Konečná faktura z proformy čerpá celou zálohu vazbou parent_invoice_id; proformu
            // už čerpanou po dvojicích v saldokontu by vyúčtovala podruhé.
            AdvanceDeductionRepository::assertLinkAllowed($pdo, (int) $proforma['supplier_id'], 'invoice', 0, $proformaId);
            $stmt = $pdo->prepare(
                'INSERT INTO invoices
                   (invoice_type, parent_invoice_id, client_id, project_id, supplier_id, branding_profile_id,
                    issue_date, tax_date, due_date, currency_id, reverse_charge, prices_include_vat, language,
                     supplier_order_number, note_above_items, note_below_items, advance_paid_amount, discount_percent, payment_method,
                    revenue_category_id, payment_variable_symbol, rounding_mode, status, created_by)
                 VALUES ("invoice", ?, ?, ?, ?, ?, CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "draft", ?)'
            );
            $stmt->execute([
                $proformaId,
                $proforma['client_id'],
                $proforma['project_id'],
                (int) $proforma['supplier_id'],
                $proforma['branding_profile_id'] ?? null,
                $taxDate,
                $dueDate,
                (int) $proforma['currency_id'],
                $proforma['reverse_charge'] ? 1 : 0,
                // Režim „ceny s DPH" musí dědit z proformy — jinak by se zkopírované brutto
                // jednotkové ceny přepočítaly jako netto a daňový doklad by měl nafouknuté totály.
                !empty($proforma['prices_include_vat']) ? 1 : 0,
                $proforma['language'],
                $proforma['supplier_order_number'] ?? null,
                $noteAbove,
                // Poznámku „pod položkami" zdědíme z proformy (text nad položkami nahrazuje
                // marker daňového dokladu, ale spodní poznámka uživatele se má zachovat).
                $proforma['note_below_items'] ?? null,
                $advance,
                (float) ($proforma['discount_percent'] ?? 0),
                (string) ($proforma['payment_method'] ?? 'bank_transfer'),
                // Kategorii tržby zdědíme z proformy (daňový doklad patří do stejné kategorie).
                $proforma['revenue_category_id'] ?? null,
                // Platební VS proformy (#249) — doplatek pokračuje pod stejným VS.
                $proforma['payment_variable_symbol'] ?? null,
                $proforma['rounding_mode'] ?? 'none',
                $userId ?: null,
            ]);
            $finalId = (int) $pdo->lastInsertId();
            // Popis faktury (#522): doplatek zakázky nese popis zálohy.
            InvoiceTexts::carryDescription($this->db, $finalId, $proforma);
            // Cenová hladina dokladu (1880): doplatek zakázky se naceňuje stejně jako proforma.
            if (($proforma['price_level_id'] ?? null) !== null && $this->db->hasColumn('invoices', 'price_level_id')) {
                $pdo->prepare('UPDATE invoices SET price_level_id = ? WHERE id = ? AND supplier_id = ?')
                    ->execute([(int) $proforma['price_level_id'], $finalId, (int) $proforma['supplier_id']]);
            }

            // Položky kopírujeme včetně případné slevové (item_kind='discount') —
            // zachová částku po slevě. Marker item_kind umožní pozdější re-save přepočítat.
            // OSS sloupce se skládají místo ručně psaných variant SQL — guard na příznak
            // „k ručnímu posouzení" je samostatný, takže variant by jinak byly tři a počet
            // otazníků by se s nimi rozešel (shodně s `InvoiceRepository::replaceItems()`).
            $ossColumns = $this->ossCarry->columns();
            // Vybraná sériová čísla / šarže (2016): sklad hýbe až finál, výběr z proformy
            // proto přechází s ním. Zapisuje se zvlášť po vložení řádku, protože $itemStmt
            // sdílí i doplatek a odpočtové řádky § 37a, které výběr nemají.
            $trackingStmt = $this->db->hasColumn('invoice_items', 'tracking_json')
                ? $pdo->prepare('UPDATE invoice_items SET tracking_json = ? WHERE id = ? AND invoice_id = ?')
                : null;
            // Ceníková cena řádku (2035) přechází stejně, zápis zvlášť ze stejného důvodu.
            $lineDiscountStmt = $this->db->hasColumn('invoice_items', LineDiscount::LIST_COLUMN)
                ? $pdo->prepare('UPDATE invoice_items SET list_unit_price = ?, line_discount_pct = ? WHERE id = ? AND invoice_id = ?')
                : null;
            $itemStmt = $pdo->prepare(
                'INSERT INTO invoice_items
                   (invoice_id, description, quantity, duration_minutes, unit, unit_price_without_vat,
                    vat_rate_id, vat_rate_snapshot,
                    total_without_vat, total_vat, total_with_vat, order_index, item_kind,
                    stock_item_id, warehouse_id, small_asset_id, asset_id, accrual_from, accrual_to, revenue_account_code,
                    vat_classification_code, stock_item_code, stock_item_ean'
                . ($ossColumns !== [] ? ', ' . implode(', ', $ossColumns) : '')
                . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?'
                . $this->ossCarry->placeholders()
                . ')'
            );
            $maxOrder = 0;
            $newItemIds = [];
            foreach ($proforma['items'] as $item) {
                $itemStmt->execute([
                    $finalId,
                    $item['description'],
                    $item['quantity'],
                    $item['duration_minutes'] ?? null,
                    $item['unit'],
                    $item['unit_price_without_vat'],
                    $item['vat_rate_id'],
                    $item['vat_rate_snapshot'],
                    $item['order_index'],
                    (string) ($item['item_kind'] ?? 'standard'),
                    // Proforma → finál přenáší vazbu na skladovou kartu (Epic SKLAD §5.4:
                    // sklad hýbe až finál, proto vazba nesmí cestou zaniknout).
                    $item['stock_item_id'] ?? null,
                    $item['warehouse_id'] ?? null,
                    // Stejný důvod u prodeje majetku (1177): kartu uzavírá až vyúčtovací
                    // faktura (proforma není doklad o prodeji), takže vazba musí přejít s ní.
                    $item['small_asset_id'] ?? null,
                    $item['asset_id'] ?? null,
                    // Období výnosu (časové rozlišení 384) je vlastností plnění, ne dokladu —
                    // účtuje se až z finálu, takže z proformy musí přejít.
                    ...\MyInvoice\Repository\InvoiceRepository::accrualPeriod($item),
                    // Výnosový účet položky (F1): účtuje se až finál, proto přechází z proformy.
                    $item['revenue_account_code'] ?? null,
                    // Klasifikace je vlastností plnění: bez ní by se zvláštní režim, majetek
                    // nebo osvobození na vyúčtování odhadly jen podle sazby.
                    $item['vat_classification_code'] ?? null,
                    // Snímek kódu karty a EAN jako na proformě.
                    $item['stock_item_code'] ?? null,
                    $item['stock_item_ean'] ?? null,
                    // Místo plnění se vyúčtováním nemění — přenáší se z proformy, protože
                    // ta už derivací i případnou ruční opravou prošla (viz OssItemCarryOver).
                    ...$this->ossCarry->values($item),
                ]);
                $lineId = (int) $pdo->lastInsertId();
                $tracking = \MyInvoice\Service\Stock\InvoiceItemTracking::storedJson($item);
                if ($trackingStmt !== null && $tracking !== null) {
                    $trackingStmt->execute([$tracking, $lineId, $finalId]);
                }
                [$listPrice, $discountPct] = LineDiscount::columns($item);
                if ($lineDiscountStmt !== null && $listPrice !== null) {
                    $lineDiscountStmt->execute([$listPrice, $discountPct, $lineId, $finalId]);
                }
                $maxOrder = max($maxOrder, (int) $item['order_index']);
                $newItemIds[(int) ($item['id'] ?? 0)] = $lineId;
            }
            // Recyklační příspěvek se vyúčtuje se zbožím: typ, sazba i vazba přejdou z proformy.
            RecyclingFeeLines::carry($this->db, (array) $proforma['items'], $newItemIds);
            QuoteInvoiceOrigin::writeKeys($pdo, $finalId, $quoteOrigins);

            // Doplatek zakázky: proforma bývá jen DÍLČÍ akontace (70 000 Kč ze zakázky
            // za 100 000 Kč). Kopie jejích položek proto popisuje jen rozsah zálohy —
            // po odečtu § 37a by vyúčtování vyšlo na nulu a zbytek by uživatel dopisoval
            // ručně (issue #39). Zadá-li celkovou cenu, doplní se rozdílový řádek.
            //
            // Částka se ZÁMĚRNĚ nebere z `projects.budget_total`: ten se v reportu
            // ziskovosti porovnává s NÁKLADY, je to tedy nákladový rozpočet, ne sjednaná
            // cena. Odvodit fakturovanou částku z rozpočtu nákladů by bylo tiše špatně.
            if ($finalTotal !== null) {
                $maxOrder = $this->appendRemainder(
                    $itemStmt,
                    $finalId,
                    (array) $proforma['items'],
                    $finalTotal,
                    !empty($proforma['prices_include_vat']),
                    ($proforma['language'] ?? 'cs') === 'en',
                    $maxOrder,
                );
            }

            // Záporné odpočtové řádky za vystavené daňové doklady k platbám (§ 37a):
            // v režimu cen s DPH jde do unit_price brutto dokladu (DPH shora si dopočte
            // InvoiceMath), v režimu netto jde základ (DPH zdola z rozdílu základů —
            // přesně dikce § 37a, případný haléřový rozdíl proti koeficientu je legální).
            $grossMode = !empty($proforma['prices_include_vat']);
            $isEn = ($proforma['language'] ?? 'cs') === 'en';
            foreach ($taxDocRates as $r) {
                $unitPrice = $grossMode ? -(float) $r['gross'] : -(float) $r['base'];
                if ($unitPrice === 0.0) {
                    continue;
                }
                $desc = $isEn
                    ? "Advance deduction — tax document {$r['varsymbol']}"
                    : "Odpočet zálohy — daňový doklad {$r['varsymbol']}";
                $itemStmt->execute([
                    $finalId,
                    $desc,
                    1,
                    null,
                    '',
                    $unitPrice,
                    (int) $r['vat_rate_id'],
                    $r['vat_rate_snapshot'],
                    ++$maxOrder,
                    'standard',
                    // Odpočtový řádek není zboží ani majetek — bez skladové vazby i bez karty.
                    // Ani bez období výnosu: jeho základ vrací zaúčtování zpět do výnosu,
                    // takže odklad se počítá z kladných řádků v plné výši.
                    null,
                    null,
                    null,
                    null,
                    null,
                    null,
                    null,
                    $r['vat_classification_code'] ?? null,
                    null,
                    null,
                    // Zato OSS profil nese: odpočet ruší přesně tu daň, kterou přiznal
                    // daňový doklad k platbě, takže musí jít do TÉŽE evidence. Jinak by
                    // kladná polovina zůstala v OSS podání a záporná spadla na ř. 1
                    // tuzemského přiznání — daň by se odečetla dvakrát v jedné zemi
                    // a vůbec ve druhé.
                    ...$this->ossCarry->values($r),
                ]);
            }

            // Dimenze proformy (hlavička i položky) přechází na vyúčtování — položky proformy
            // leží na jeho začátku ve stejném pořadí, doplněné řádky až za nimi.
            (new \MyInvoice\Repository\DimensionAssignmentRepository($this->db))
                ->copyDocument((int) $proforma['supplier_id'], 'invoice', (int) $proforma['id'], $finalId);

            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->calc->recompute($finalId);

        // Cache je jen cache — selhání přepočtu nesmí shodit už vytvořený doklad, jen
        // se zaloguje (jinak by se seznam klientů tiše rozešel s reálným stavem).
        // Nové vyúčtování vzniká jako DRAFT, takže do agregace `client_revenue_cache`
        // (jen status issued/sent/reminded/paid) samo o sobě zatím nic nepřidá — pokryje
        // ho až vystavení (IssueInvoiceAction volá recomputeForInvoiceId() samo). Přesto
        // přepočet voláme i tady (obrat proformy se mohl zvýšenou zálohou/vyúčtováním
        // zdroje pohnout), a to jen když neběžíme v CIZÍ transakci — StatsRecomputer si
        // otevírá vlastní (vnořené PDO transakce nejdou; volá-li tuhle metodu
        // InvoicePaymentService uvnitř své transakce, přepočet se přeskočí a doběhne
        // stejně skrz navazující vystavení).
        if (!$pdo->inTransaction()) {
            try {
                $this->stats->recomputeMany(
                    [(int) $proforma['client_id']],
                    $proforma['project_id'] !== null ? [(int) $proforma['project_id']] : [],
                );
            } catch (\Throwable $e) {
                error_log('FinalFromProformaCreator: recompute stats cache selhal: ' . $e->getMessage());
            }
        }

        return $finalId;
    }

    /**
     * Položky konečné faktury k záloze bez sazeb: jedna položka na sazbu (a místo plnění
     * či klasifikaci) jejích DDKP v jejich výši, takže odpočtové řádky § 37a je přesně
     * vyrovnají. Část zálohy, kterou DDKP nepokrývají, dostane jedinou sazbu DDKP
     * ({@see ProformaVatRates::singleRate()}); při víc sazbách ji nejde určit a zálohu nejde
     * vyúčtovat automaticky.
     *
     * @param array<string,mixed> $proforma
     * @param list<array<string,mixed>> $taxDocRates
     * @return list<array<string,mixed>>
     */
    private function itemsFromTaxDocuments(array $proforma, array $taxDocRates, float $taxDocGross): array
    {
        $proformaItems = (array) $proforma['items'];
        $remainder = round((float) $proforma['total_with_vat'] - $taxDocGross, 2);
        // Část zálohy, kterou DDKP nepokrývají (záloha uhrazená přes hranici roku, doplatek
        // přijatý v MyÚčtu): sazbu nese jediná sazba DDKP, při víc sazbách ji nejde určit.
        $single = $remainder >= 0.01 ? ProformaVatRates::singleRate($taxDocRates) : null;
        if ($remainder >= 0.01 && $single === null) {
            throw new ProformaWithoutVatRatesException(sprintf(
                'Zálohová faktura %s nenese sazby DPH, daňové doklady k přijatým platbám pokrývají jen %s z %s a mají víc sazeb. '
                . 'Sazbu zbytku nejde určit; vystavte konečnou fakturu ručně se sazbami plnění.',
                (string) ($proforma['varsymbol'] ?? '#' . $proforma['id']),
                number_format($taxDocGross, 2, ',', ' '),
                number_format((float) $proforma['total_with_vat'], 2, ',', ' '),
            ));
        }
        $first = $proformaItems[0] ?? [];
        $description = count($proformaItems) === 1 && trim((string) ($first['description'] ?? '')) !== ''
            ? (string) $first['description']
            : ((($proforma['language'] ?? 'cs') === 'en' ? 'Supply under advance invoice ' : 'Plnění dle zálohové faktury ') . ($proforma['varsymbol'] ?? ''));
        $grossMode = !empty($proforma['prices_include_vat']);
        $groups = [];
        foreach ($taxDocRates as $r) {
            $key = implode('|', array_map(static fn ($v): string => (string) $v, array_diff_key($r, array_flip(['id', 'varsymbol', 'base', 'vat', 'gross']))));
            $groups[$key] ??= $r + ['base_sum' => 0.0, 'gross_sum' => 0.0];
            $groups[$key]['base_sum'] += (float) $r['base'];
            $groups[$key]['gross_sum'] += (float) $r['gross'];
        }
        $items = [];
        $order = 0;
        foreach ($groups as $g) {
            $amount = round($grossMode ? $g['gross_sum'] : $g['base_sum'], 2);
            if (abs($amount) < 0.005) {
                continue;
            }
            $items[] = array_diff_key($g, array_flip(['id', 'varsymbol', 'base', 'vat', 'gross', 'base_sum', 'gross_sum'])) + [
                'description' => count($groups) > 1 ? $description . ' (' . rtrim(rtrim(number_format((float) $g['vat_rate_snapshot'], 2, '.', ''), '0'), '.') . ' %)' : $description,
                'quantity' => 1,
                'duration_minutes' => null,
                'unit' => (string) ($first['unit'] ?? ''),
                'unit_price_without_vat' => $amount,
                'order_index' => ++$order,
                'item_kind' => 'standard',
                'revenue_account_code' => $first['revenue_account_code'] ?? null,
                'total_without_vat' => round($g['base_sum'], 2),
                'total_with_vat' => round($g['gross_sum'], 2),
            ];
        }
        if ($single !== null) {
            $rate = (float) $single['vat_rate_snapshot'];
            $base = round($remainder / (1 + $rate / 100), 2);
            $items[] = $single + [
                'description' => $description . (($proforma['language'] ?? 'cs') === 'en' ? ' (not covered by tax documents)' : ' (nepokryto daňovými doklady)'),
                'quantity' => 1,
                'duration_minutes' => null,
                'unit' => (string) ($first['unit'] ?? ''),
                'unit_price_without_vat' => $grossMode ? $remainder : $base,
                'order_index' => ++$order,
                'item_kind' => 'standard',
                'revenue_account_code' => $first['revenue_account_code'] ?? null,
                'total_without_vat' => $base,
                'total_with_vat' => $remainder,
            ];
        }
        return $items;
    }

    /**
     * Doplní řádek na rozdíl mezi celkovou cenou zakázky a rozsahem zkopírované proformy.
     *
     * Sazbu bere z NEJVĚTŠÍHO řádku proformy, ne z prvního: u vícesazbové zálohy je
     * dominantní sazba jediný odhad, který dává smysl, a uživatel ho stejně vidí
     * v konceptu a může ho přepsat. Řádek se proto i výslovně pojmenuje, aby bylo
     * poznat, že jde o dopočet, ne o položku opsanou z proformy.
     *
     * Rozdíl <= 0 (zadaná cena nepřevyšuje zálohu) je legitimní stav, ne chyba —
     * neděláme nic a vyúčtování zůstane v rozsahu proformy.
     *
     * @param  array<array-key,array<string,mixed>> $items  položky proformy
     * @return int  nový nejvyšší order_index
     */
    private function appendRemainder(
        \PDOStatement $itemStmt,
        int $finalId,
        array $items,
        float $finalTotal,
        bool $grossMode,
        bool $isEn,
        int $maxOrder,
    ): int {
        $covered = 0.0;
        $dominant = null;
        $dominantAmount = -1.0;
        foreach ($items as $item) {
            $amount = (float) ($grossMode ? ($item['total_with_vat'] ?? 0) : ($item['total_without_vat'] ?? 0));
            $covered += $amount;
            if ($amount > $dominantAmount) {
                $dominantAmount = $amount;
                $dominant = $item;
            }
        }

        $remainder = round($finalTotal - $covered, 2);
        if ($remainder <= 0.0 || $dominant === null) {
            return $maxOrder;
        }

        $itemStmt->execute([
            $finalId,
            $isEn ? 'Remaining scope of the contract' : 'Doplatek zakázky',
            1,
            null,
            $isEn ? 'pcs' : 'ks',
            $remainder,
            $dominant['vat_rate_id'],
            $dominant['vat_rate_snapshot'],
            ++$maxOrder,
            'standard',
            // Dopočtený řádek není konkrétní zboží ani majetek — bez vazeb; období výnosu
            // dědí po dominantním řádku stejně jako OSS profil.
            null,
            null,
            null,
            null,
            ...\MyInvoice\Repository\InvoiceRepository::accrualPeriod($dominant),
            // Výnosový účet (F1) dědí po dominantním řádku — zbytek téže zakázky je týž výnos.
            $dominant['revenue_account_code'] ?? null,
            // Klasifikace taky: zbytek téže zakázky je totéž plnění.
            $dominant['vat_classification_code'] ?? null,
            null,
            null,
            // OSS profil dědí po dominantním řádku: zbytek téže zakázky patří do téže
            // evidence jako to, co už bylo fakturováno zálohou.
            ...$this->ossCarry->values($dominant),
        ]);

        return $maxOrder;
    }
}
