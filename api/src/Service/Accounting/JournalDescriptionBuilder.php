<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * SSOT pro narativní popis účetního zápisu (`journal_entries.description`).
 *
 * PROČ EXISTUJE
 * ------------------------------------------------------------------------------
 * Deník je účetní kniha (§13 ZoÚ) a popis je jediné místo, kde účetní v seznamu
 * pozná, o jaký účetní případ jde. Dokud si popis skládala každá cesta sama, vznikly
 * desítky řádků se SHODNÝM textem: vydané faktury nesly text prvního řádku dokladu
 * („Fakturujeme Vám za …"), přijaté předmět faktury, bankovní zápisy jen název
 * protistrany. Bez čísla dokladu a protistrany se zápisy od sebe nedaly odlišit.
 *
 * Pravidlo bylo dřív schované jako `private PostingService::defaultDescription()`,
 * tedy přesně ten případ, před kterým varuje AGENTS.md: „SSOT musí jít ZAVOLAT."
 * Proto je tady jako veřejná služba, kterou volá KAŽDÁ cesta:
 *   - {@see PostingService::postDocument()} (auto-post, bulk, doúčtování, repost),
 *   - {@see Bank\BankPostingService::entryDescription()} a
 *     {@see Bank\TransferPairService} (bankovní zápisy),
 *   - {@see Cash\CashDocumentService} (pokladna),
 *   - převody z POHODY a Money S3 ({@see composeParts()} bez DB),
 *   - zpětné dogenerování {@see JournalDescriptionRebuilder}.
 *
 * TVAR POPISU
 * ------------------------------------------------------------------------------
 * Segmenty oddělené {@see SEPARATOR}, vždy v pořadí „doklad — protistrana — detail":
 *
 *   FV 2099001234 — Odběratel s.r.o. — pronájem místa
 *   PF 2099-0007 / dod. VF-2099-88 — Dodavatel a.s. — leasing vozidla
 *   Banka 2099/004 — příchozí platba — Odběratel s.r.o. (VS 2099001234)
 *   PPD-2099-0042 — Pokladna Hlavní — Jan Novák — nákup kancelářských potřeb
 *
 * ZÁRUKY
 * ------------------------------------------------------------------------------
 * - DETERMINISMUS: popis je čistá funkce dat dokladu, takže idempotentní re-post
 *   ({@see PostingService::rewriteExisting()}) vygeneruje TÝŽ text.
 * - IDEMPOTENCE SKLÁDÁNÍ: už složený popis, vrácený zpátky jako `$detail`, dá TÝŽ
 *   výsledek — segmenty shodné s už umístěnými se zahazují ({@see composeParts()}).
 *   Na tom stojí opakované spuštění {@see JournalDescriptionRebuilder}.
 * - ŽÁDNÉ PRÁZDNÉ SEGMENTY: chybějící údaj (neznámá protistrana u nespárované
 *   platby) segment vynechá, nikdy nevznikne „— — ".
 * - DÉLKA: ořez na {@see MAX_LENGTH} (= šířka sloupce `journal_entries.description`,
 *   migrace 1005) na hranici slova, ne uprostřed.
 *
 * CO BUILDER NEDĚLÁ
 * ------------------------------------------------------------------------------
 * Skládá popis jen pro typy v {@see BUILDABLE}. Uzávěrkové, mzdové, majetkové a
 * zápočtové zápisy si popis tvoří u zdroje z dat, která v deníku nejsou
 * („Uzavření účetních knih 2099", „Daňový odpis HIM — …", „Zápočet ZAP-1 proti
 * účtu 311"); ty už číslo i věcný obsah nesou a builder by je jen zduplikoval.
 * Rozdíl je záměr, ne drift.
 *
 * Popis, který uživatel zadal ručně (dialog zaúčtování, ruční zápis, inline editace
 * přes {@see \MyInvoice\Repository\JournalEntryRepository::updateDescription()}),
 * builder NIKDY nepřepisuje — volající mu takový text předává jako `$detail`,
 * nebo ho použije beze změny.
 */
final class JournalDescriptionBuilder
{
    /** Šířka sloupce `journal_entries.description` (migrace 1005). */
    public const MAX_LENGTH = 255;

    /** Oddělovač segmentů. Shodný s oddělovačem, který používal starý bankovní popis. */
    public const SEPARATOR = ' — ';

    /** Nejdelší volný text z dokladu v jednom segmentu (aby detail nesežral celý popis). */
    public const MAX_DETAIL = 90;

    /** Typy zápisů, pro které builder umí sestavit popis z dokladu. */
    public const BUILDABLE = ['invoice', 'purchase_invoice', 'bank', 'cash'];

    /**
     * Texty, které nenesou informaci a do popisu nepatří — dosavadní zástupné popisy
     * z importů a z bankovní cesty bez protistrany i bez zprávy.
     */
    private const NOISE = [
        'účetní zápis z money s3',
        'účetní zápis z pohody',
        'bez popisu',
    ];

    public function __construct(private readonly Connection $db) {}

    /**
     * Popis zápisu podle zdrojového dokladu. Vrací NULL, když doklad neexistuje,
     * nepatří tenantovi, nebo typ zápisu není v {@see BUILDABLE} — volající si pak
     * nechá vlastní text.
     *
     * `$detail` je volný text, který má doplnit věcný obsah (zpráva pro příjemce,
     * popis z pravidla automatiky, dosavadní popis zápisu při zpětném dogenerování).
     * Když chybí, vezme se detail z dokladu samotného.
     */
    public function forSource(int $supplierId, string $sourceType, ?int $sourceId, ?string $detail = null): ?string
    {
        if ($sourceId === null || $sourceId <= 0) {
            return null;
        }

        return match ($sourceType) {
            'invoice'          => $this->forInvoice($supplierId, $sourceId, $detail),
            'purchase_invoice' => $this->forPurchaseInvoice($supplierId, $sourceId, $detail),
            'bank'             => $this->forBankTransaction($supplierId, $sourceId, $detail),
            'cash'             => $this->forCashDocument($supplierId, $sourceId, $detail),
            default            => null,
        };
    }

    /** `FV 2099001234 — Odběratel s.r.o. — pronájem místa` */
    public function forInvoice(int $supplierId, int $invoiceId, ?string $detail = null): ?string
    {
        $row = $this->invoiceRow($supplierId, $invoiceId);
        if ($row === null) {
            return null;
        }

        return self::composeParts([
            self::invoiceHead($row),
            DocumentPartnerName::from($row, 'client_snapshot'),
            self::clean($detail) ?? self::clean($row['first_item'] ?? null),
        ]);
    }

    /** `PF 2099-0007 / dod. VF-2099-88 — Dodavatel a.s. — leasing vozidla` */
    public function forPurchaseInvoice(int $supplierId, int $purchaseInvoiceId, ?string $detail = null): ?string
    {
        $row = $this->purchaseInvoiceRow($supplierId, $purchaseInvoiceId);
        if ($row === null) {
            return null;
        }

        return self::composeParts([
            self::purchaseInvoiceHead($row),
            DocumentPartnerName::from($row, 'vendor_snapshot'),
            self::clean($detail) ?? self::clean($row['first_item'] ?? null),
        ]);
    }

    /**
     * `GoPay úhrada faktury 2099001234 (ORD-1) — Odběratel s.r.o.`. GoPay pohyb protistranu
     * nenese, odběratel je známý jen přes fakturu, proto se doplní z ní (jako u faktury).
     * `$storno` = vratka k dobropisu.
     */
    public function forGoPayMovement(int $supplierId, int $invoiceId, ?string $reference, bool $storno = false): ?string
    {
        $row = $this->invoiceRow($supplierId, $invoiceId);
        if ($row === null) {
            return null;
        }
        $reference = self::clean($reference);

        return self::composeParts([
            ($storno ? 'GoPay vratka k dobropisu ' : 'GoPay úhrada faktury ')
                . self::docNumber($row['varsymbol'], $invoiceId)
                . ($reference !== null ? ' (' . $reference . ')' : ''),
            DocumentPartnerName::from($row, 'client_snapshot'),
            null,
        ]);
    }

    /** `Banka 2099/004 — příchozí platba — Odběratel s.r.o. (VS 2099001234)` */
    public function forBankTransaction(int $supplierId, int $txId, ?string $detail = null): ?string
    {
        // bank_transactions NEMÁ supplier_id — tenant se vynucuje JOINem na výpis
        // (stejně jako v JournalSourceSummaryService::bank()).
        $row = $this->one(
            'SELECT t.id, t.amount, t.variable_symbol, t.counterparty_account, t.counterparty_bank,
                    t.counterparty_name, t.card_last4, t.description,
                    s.account_number AS recipient_account, s.bank_code AS recipient_bank
               FROM bank_transactions t
               JOIN bank_statements s ON s.id = t.statement_id
              WHERE t.id = ? AND s.supplier_id = ?',
            [$txId, $supplierId],
        );
        if ($row === null) {
            return null;
        }

        // Výpis se identifikuje číslem účtu jako při zaúčtování pohybu ({@see forBankRowWithDocuments()}
        // dostává řádek bez čísla výpisu), aby dogenerování nepřepsalo hlavičku všem zápisům.
        // Zpětné dogenerování posílá dosavadní popis jako detail. Segmenty, které skládal
        // builder z pohybu sám (hlavička, směr, protistrana, zpráva z banky), se zahodí,
        // jinak by v novém popisu zůstal třeba vydavatel karty nebo „PK: 5354…“. Zůstane
        // jen text, který do popisu dal někdo jiný (popis pravidla, účetní v dialogu).
        $detail = self::withoutBankSegments($detail, $row);

        return self::forBankRow($row, $detail, $this->matchedDocuments($supplierId, $txId));
    }

    /**
     * Popis bankovního zápisu včetně spárovaných dokladů. Volá ho bankovní cesta nad
     * řádkem pohybu, který už má načtený; doklady donačte jedním dotazem.
     *
     * @param array<string,mixed> $tx řádek `bank_transactions` (volitelně + výpis)
     */
    public function forBankRowWithDocuments(array $tx, ?string $detail = null): string
    {
        $supplierId = (int) ($tx['statement_supplier_id'] ?? $tx['supplier_id'] ?? 0);
        $txId = (int) ($tx['id'] ?? 0);
        $documents = $supplierId > 0 && $txId > 0 ? $this->matchedDocuments($supplierId, $txId) : [];

        return self::forBankRow($tx, $detail, $documents);
    }

    /**
     * Doklady spárované s pohybem jedním dotazem: vydané faktury z úhrad (`invoice_payments`,
     * příchozí platby) i párování (`payment_matches`), přijaté z párování.
     * Každý řádek nese `doc_type` (invoice / purchase_invoice) a údaje pro hlavičku,
     * protistranu a první položku dokladu.
     *
     * @return list<array<string,mixed>>
     */
    public function matchedDocuments(int $supplierId, int $txId): array
    {
        $textFilter = $this->db->hasColumn('invoice_items', 'item_kind') ? " AND ii.item_kind <> 'text'" : '';
        $stmt = $this->db->pdo()->prepare(
            "SELECT pm.id AS match_id, 'invoice' AS doc_type, i.id, i.varsymbol, NULL AS vendor_invoice_number,
                    i.invoice_type, NULL AS document_kind, i.client_snapshot AS partner_snapshot,
                    NULLIF(i.payment_variable_symbol, '') AS payment_vs,
                    c.company_name, c.first_name, c.last_name,
                    (SELECT ii.description FROM invoice_items ii WHERE ii.invoice_id = i.id{$textFilter}
                      ORDER BY ii.order_index ASC, ii.id ASC LIMIT 1) AS first_item
               FROM (SELECT m.invoice_id, MIN(m.ord) AS id
                       FROM (SELECT ip.invoice_id, ip.id AS ord FROM invoice_payments ip
                              WHERE ip.bank_transaction_id = ? AND ip.supplier_id = ?
                             UNION ALL
                             SELECT p2.invoice_id, p2.id FROM payment_matches p2
                              WHERE p2.bank_transaction_id = ? AND p2.supplier_id = ? AND p2.invoice_id IS NOT NULL) m
                      GROUP BY m.invoice_id) pm
               JOIN invoices i ON i.id = pm.invoice_id AND i.supplier_id = ?
               LEFT JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
             UNION ALL
             SELECT pm.id, 'purchase_invoice', p.id, p.varsymbol, p.vendor_invoice_number,
                    NULL, p.document_kind, p.vendor_snapshot,
                    NULLIF(p.payment_variable_symbol, ''),
                    c.company_name, c.first_name, c.last_name,
                    (SELECT pii.description FROM purchase_invoice_items pii WHERE pii.purchase_invoice_id = p.id
                      ORDER BY pii.order_index ASC, pii.id ASC LIMIT 1)
               FROM payment_matches pm
               JOIN purchase_invoices p ON p.id = pm.purchase_invoice_id AND p.supplier_id = pm.supplier_id
               LEFT JOIN clients c ON c.id = p.vendor_id AND c.supplier_id = p.supplier_id
              WHERE pm.bank_transaction_id = ? AND pm.supplier_id = ?
              ORDER BY match_id"
        );
        $stmt->execute([$txId, $supplierId, $txId, $supplierId, $supplierId, $txId, $supplierId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Táž skládačka nad UŽ NAČTENÝM řádkem pohybu — bankovní cesta si pohyb načítá
     * sama (a ve své vlastní podobě), takže druhý dotaz do DB by byl jen režie navíc.
     * Identifikaci výpisu vezme z čehokoli, co řádek nese: číslo výpisu, jinak číslo
     * bankovního účtu; nic z toho → zůstane jen „Banka".
     *
     * Spárovaný pohyb (`$documents` z {@see matchedDocuments()}) nese údaje dokladu:
     * `Banka 2099/004 — Úhrada PF 2099-0007 / dod. VF-88 kartou •1234 — Dodavatel a.s. — licence`.
     * Banka u nových výpisů (API) nedává ke spárované platbě ani jméno, ani zprávu, a popis
     * bez dokladu by v deníku po skrytí čísla účtu a VS zůstal prázdný.
     *
     * Platba kartou: protistranou bývá vydavatel karty, ne obchodník ({@see isCardIssuer()}).
     * Obchodníka nese zpráva (první řádek, místo ve druhém), řádek s maskovaným číslem
     * karty („PK: 5354…“) do popisu nepatří.
     *
     * @param array<string,mixed> $tx řádek `bank_transactions` (volitelně + výpis)
     * @param list<array<string,mixed>> $documents spárované doklady
     */
    public static function forBankRow(array $tx, ?string $detail = null, array $documents = []): string
    {
        $statement = self::clean($tx['statement_number'] ?? null)
            ?? self::joinAccount($tx['account_number'] ?? null, $tx['bank_code'] ?? null)
            ?? self::joinAccount($tx['recipient_account'] ?? null, $tx['recipient_bank'] ?? null);
        $head = $statement !== null ? 'Banka ' . $statement : 'Banka';
        $incoming = (float) ($tx['amount'] ?? 0) >= 0;

        $card = self::cardLast4($tx);
        $merchant = $card !== null ? self::cardMerchant($tx['description'] ?? null) : null;
        $issuer = $card !== null && self::isCardIssuer($tx);

        // Protistrana: název, jinak alespoň protiúčet — u nespárované platby je to
        // jediné, co plátce identifikuje. Vydavatel karty protistranou není.
        $partner = $issuer ? null : (self::clean($tx['counterparty_name'] ?? null)
            ?? self::joinAccount($tx['counterparty_account'] ?? null, $tx['counterparty_bank'] ?? null));
        $vs = self::clean($tx['variable_symbol'] ?? null);

        $documentText = null;
        if ($documents !== []) {
            $heads = [];
            $partners = [];
            foreach ($documents as $doc) {
                $heads[] = self::documentHead($doc);
                $partners[self::normalize((string) (DocumentPartnerName::from($doc, 'partner_snapshot') ?? ''))]
                    = DocumentPartnerName::from($doc, 'partner_snapshot');
            }
            $heads = array_values(array_unique($heads));
            $what = count($heads) === 1
                ? 'Úhrada ' . $heads[0]
                : self::shorten('Úhrada ' . count($heads) . ' dokladů: ' . implode(', ', $heads), self::MAX_DETAIL);
            $direction = $what . ($card !== null ? ' kartou •' . $card : '');
            // Protistrana dokladu má přednost před tím, co poslala banka; u víc dokladů
            // různých partnerů se neuvede žádná.
            $partner = count($partners) === 1 ? (array_values($partners)[0] ?? $partner) : null;
            if (count($documents) === 1) {
                $vs ??= self::clean($documents[0]['payment_vs'] ?? null);
                $documentText = self::clean($documents[0]['first_item'] ?? null);
            }
        } elseif ($card !== null) {
            $direction = ($incoming ? 'Vratka na kartu •' : 'Platba kartou •') . $card;
        } else {
            $direction = $incoming ? 'příchozí platba' : 'odchozí platba';
        }

        if ($vs !== null) {
            $partner = $partner !== null ? $partner . ' (VS ' . $vs . ')' : 'VS ' . $vs;
        }

        // clean() i na dodaném detailu: volající často předává '' (prázdný popis
        // pravidla), a to musí spadnout na zprávu z pohybu, ne detail vypnout.
        $message = $card !== null ? $merchant : self::clean($tx['description'] ?? null);
        $detail = self::clean($detail) ?? $documentText ?? $message;

        return self::composeParts([
            $head,
            $direction,
            $partner,
            $detail,
        ]);
    }

    /** Koncovka karty pohybu, nebo NULL (pohyb není platba kartou). */
    public static function cardLast4(array $tx): ?string
    {
        $last4 = self::clean($tx['card_last4'] ?? null);

        return $last4 !== null && \MyInvoice\Service\Bank\Card\CardNumberMask::isValidLast4($last4) ? $last4 : null;
    }

    /**
     * Obchodník z textu karetní platby: první neprázdný řádek, místo/země z druhého
     * (`FACEBK *ABC123, Dublin IRL`). Řádek s maskovaným číslem karty se vynechá.
     */
    public static function cardMerchant(?string $description): ?string
    {
        $lines = [];
        foreach (preg_split('/\R/u', (string) $description) ?: [] as $line) {
            $line = self::clean(\MyInvoice\Service\Bank\Card\CardNumberMask::stripMasked($line));
            if ($line === null || preg_match('/^PK\s*:/iu', $line) === 1) {
                continue;
            }
            $lines[] = $line;
            if (count($lines) === 2) {
                break;
            }
        }

        return $lines === [] ? null : implode(', ', $lines);
    }

    /**
     * Je protistrana karetní platby jen vydavatelem karty? Pravidlo nehledá jméno konkrétní
     * banky, porovnává pohyb s bankou výpisu:
     *  - protiúčet vede táž banka jako účet výpisu (vnitřní zúčtovací účet karet vydavatele),
     *  - nebo jméno protistrany odpovídá názvu banky výpisu podle číselníku kódů bank ČNB
     *    (shoda rozlišujících slov bez právní formy a slov „banka/bank“).
     * Obchodníka se stejnou bankou jako má účet výpisu to nepostihne: u karetní platby banka
     * obchodníkův účet neposílá, jen svůj vlastní.
     */
    public static function isCardIssuer(array $tx): bool
    {
        $ownBank = self::clean($tx['bank_code'] ?? null) ?? self::clean($tx['recipient_bank'] ?? null);
        if ($ownBank === null) {
            return false;
        }
        $counterBank = self::clean($tx['counterparty_bank'] ?? null);
        if ($counterBank !== null && ltrim($counterBank, '0') === ltrim($ownBank, '0')
            && self::clean($tx['counterparty_account'] ?? null) !== null) {
            return true;
        }
        $name = self::clean($tx['counterparty_name'] ?? null);
        $bankName = \MyInvoice\Service\Bank\CzechBankCodeRegistry::name(str_pad($ownBank, 4, '0', STR_PAD_LEFT));
        if ($name === null || $bankName === null) {
            return false;
        }
        $nameTokens = self::distinctiveTokens($name);
        $bankTokens = self::distinctiveTokens($bankName);

        return $nameTokens !== [] && array_diff($nameTokens, $bankTokens) === [];
    }

    /** @return list<string> slova bez diakritiky, právní formy a obecného „banka“ */
    private static function distinctiveTokens(string $name): array
    {
        $ascii = mb_strtolower((string) (\Normalizer::normalize($name, \Normalizer::FORM_D) ?: $name));
        $ascii = (string) preg_replace('/\p{Mn}+/u', '', $ascii);
        $ascii = (string) preg_replace('/\b(a\s*\.?\s*s|s\s*\.?\s*r\s*\.?\s*o|spol|se|n\s*\.?\s*v|ag|plc|ltd)\b\.?/u', ' ', $ascii);
        $tokens = preg_split('/[^a-z0-9]+/', $ascii) ?: [];

        return array_values(array_unique(array_filter(
            $tokens,
            static fn (string $t): bool => strlen($t) > 1 && !in_array($t, ['banka', 'bank', 'the', 'money'], true),
        )));
    }

    /**
     * Segmenty dosavadního bankovního popisu, které builder sám skládá z pohybu (a z dokladů),
     * vypadnou; zbude jen cizí text (popis pravidla, účetní). Pro zpětné dogenerování.
     *
     * @param array<string,mixed> $tx
     */
    private static function withoutBankSegments(?string $description, array $tx): ?string
    {
        $description = self::clean($description);
        if ($description === null) {
            return null;
        }
        $own = [];
        foreach ([
            $tx['counterparty_name'] ?? null,
            self::joinAccount($tx['counterparty_account'] ?? null, $tx['counterparty_bank'] ?? null),
            $tx['description'] ?? null,
            self::cardMerchant($tx['description'] ?? null),
        ] as $value) {
            $value = self::clean($value);
            if ($value !== null) {
                $own[] = self::normalize($value);
                $own[] = self::normalize(self::shorten($value, self::MAX_DETAIL));
            }
        }
        $keep = [];
        foreach (explode(self::SEPARATOR, $description) as $segment) {
            $segment = self::clean($segment);
            if ($segment === null) {
                continue;
            }
            $norm = self::normalize($segment);
            $withoutVs = self::normalize((string) preg_replace('/\s*\(VS [^)]+\)$/u', '', $segment));
            if (str_starts_with($norm, 'banka') && count($keep) === 0
                || in_array($norm, ['příchozí platba', 'odchozí platba'], true)
                || preg_match('/^(úhrada |platba kartou •|vratka na kartu •|vs \S+$)/u', $norm) === 1
                || in_array($norm, $own, true) || in_array($withoutVs, $own, true)) {
                continue;
            }
            $keep[] = $segment;
        }

        return $keep === [] ? null : implode(self::SEPARATOR, $keep);
    }

    /** Hlavička spárovaného dokladu (`PF 2099-0007 / dod. VF-88`, `FV 2099001234`). */
    private static function documentHead(array $doc): string
    {
        return ($doc['doc_type'] ?? '') === 'purchase_invoice'
            ? self::purchaseInvoiceHead($doc)
            : self::invoiceHead($doc);
    }

    /** `FV 2099001234` z řádku faktury (`invoice_type`, `varsymbol`, `id`). */
    private static function invoiceHead(array $row): string
    {
        return self::issuedLabel((string) ($row['invoice_type'] ?? 'invoice') ?: 'invoice')
            . ' ' . self::docNumber($row['varsymbol'] ?? null, (int) ($row['id'] ?? 0));
    }

    /** `PF 2099-0007 / dod. VF-2099-88` z řádku přijaté faktury. */
    private static function purchaseInvoiceHead(array $row): string
    {
        $own    = self::clean($row['varsymbol'] ?? null);
        $vendor = self::clean($row['vendor_invoice_number'] ?? null);
        // Vlastní číslo řady, jinak aspoň dodavatelské — interní id („#123") je
        // poslední záchrana, ne první volba: v deníku nikomu nic neřekne.
        $head = self::receivedLabel((string) ($row['document_kind'] ?? 'invoice') ?: 'invoice')
            . ' ' . ($own ?? $vendor ?? ('#' . (int) ($row['id'] ?? 0)));
        // Dodavatelské číslo se přidá jen když nese NOVOU informaci — účetní podle něj
        // doklad dohledá u dodavatele, ale zdvojené vlastní číslo je jen šum.
        if ($own !== null && $vendor !== null && self::normalize($vendor) !== self::normalize($own)) {
            $head .= ' / dod. ' . $vendor;
        }

        return $head;
    }

    /** @return array<string,mixed>|null faktura s partnerem a první skutečnou položkou */
    private function invoiceRow(int $supplierId, int $invoiceId): ?array
    {
        // Textový řádek (item_kind 'text') není plnění, popis bere první skutečná položka.
        $textFilter = $this->db->hasColumn('invoice_items', 'item_kind') ? " AND ii.item_kind <> 'text'" : '';

        return $this->one(
            "SELECT i.id, i.varsymbol, i.invoice_type, i.client_snapshot,
                    c.company_name, c.first_name, c.last_name,
                    (SELECT ii.description FROM invoice_items ii WHERE ii.invoice_id = i.id{$textFilter}
                      ORDER BY ii.order_index ASC, ii.id ASC LIMIT 1) AS first_item
               FROM invoices i
               LEFT JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
              WHERE i.id = ? AND i.supplier_id = ?",
            [$invoiceId, $supplierId],
        );
    }

    /** @return array<string,mixed>|null přijatá faktura s partnerem a první položkou */
    private function purchaseInvoiceRow(int $supplierId, int $purchaseInvoiceId): ?array
    {
        return $this->one(
            'SELECT p.id, p.varsymbol, p.vendor_invoice_number, p.document_kind, p.vendor_snapshot,
                    c.company_name, c.first_name, c.last_name,
                    (SELECT pii.description FROM purchase_invoice_items pii WHERE pii.purchase_invoice_id = p.id
                      ORDER BY pii.order_index ASC, pii.id ASC LIMIT 1) AS first_item
               FROM purchase_invoices p
               LEFT JOIN clients c ON c.id = p.vendor_id AND c.supplier_id = p.supplier_id
              WHERE p.id = ? AND p.supplier_id = ?',
            [$purchaseInvoiceId, $supplierId],
        );
    }

    /**
     * Převod mezi vlastními účty: k popisu bankovního zápisu přidá, odkud nebo kam
     * peníze šly (`Převod na vlastní účet 112866757/2250`), aby zápis v deníku nebyl
     * bez popisu, když banka žádnou zprávu nepošle. Zpráva z banky zůstává za ním.
     *
     * @param array<string,mixed> $tx řádek `bank_transactions` (volitelně + výpis)
     */
    public static function forOwnTransferRow(array $tx): string
    {
        $account = self::clean($tx['counterparty_account'] ?? null);
        $national = $account !== null ? \MyInvoice\Service\Bank\AccountNumberNormalizer::czechNational($account) : null;
        $label = ((float) ($tx['amount'] ?? 0) >= 0 ? 'Převod z vlastního účtu' : 'Převod na vlastní účet')
            . (($shown = self::joinAccount($national ?? $account, $tx['counterparty_bank'] ?? null)) !== null ? ' ' . $shown : '');

        return self::forBankRow($tx, self::composeParts([$label, self::clean($tx['description'] ?? null)]));
    }

    /** `PPD-2099-0042 — Pokladna Hlavní — Jan Novák — nákup kancelářských potřeb` */
    public function forCashDocument(int $supplierId, int $cashDocumentId, ?string $detail = null): ?string
    {
        $row = $this->one(
            'SELECT d.id, d.doc_type, d.doc_number, d.partner_name, d.description,
                    r.name AS register_name
               FROM cash_documents d
               LEFT JOIN cash_registers r ON r.id = d.register_id AND r.supplier_id = d.supplier_id
              WHERE d.id = ? AND d.supplier_id = ?',
            [$cashDocumentId, $supplierId],
        );
        return $row === null ? null : self::forCashRow($row, $detail);
    }

    /**
     * Táž skládačka nad UŽ NAČTENÝM pokladním dokladem — číslo dokladu se přiděluje
     * až při prvním zaúčtování, takže v okamžiku postu ještě není v databázi a druhý
     * dotaz by vrátil `doc_number = NULL`.
     *
     * @param array<string,mixed> $doc řádek `cash_documents` (+ `register_name`)
     */
    public static function forCashRow(array $doc, ?string $detail = null): string
    {
        // doc_number už typ dokladu nese (PPD-2099-0001); koncept ho ještě nemá,
        // proto zástupné „PPD #12" — ať zápis nikdy nezačíná jen pomlčkou.
        $type   = (string) ($doc['doc_type'] ?? 'in') === 'out' ? 'VPD' : 'PPD';
        $number = self::clean($doc['doc_number'] ?? null) ?? ($type . ' #' . (int) ($doc['id'] ?? 0));

        $detail = self::clean($detail) ?? self::clean($doc['description'] ?? null);

        return self::composeParts([
            $number,
            self::clean($doc['register_name'] ?? null),
            self::clean($doc['partner_name'] ?? null),
            $detail,
        ]);
    }

    // ───────────────────────────────────────────────────── čisté skládání (bez DB) ──

    /**
     * Poskládá popis z částí. Volatelné bez DB, aby ho mohly použít i převody
     * (POHODA, Money S3), které deník píšou mimo {@see PostingService}.
     *
     * Pravidla:
     *  - prázdná / bílá část se zahodí (nikdy nevznikne „— — "),
     *  - část, která je JIŽ UMÍSTĚNÁ, se zahodí — proto lze bez následků poslat
     *    dosavadní popis zpátky jako detail (viz idempotence v hlavičce třídy),
     *  - poslední část (detail) se navíc rozpadá na vlastní segmenty podle
     *    {@see SEPARATOR}, takže se dedup uplatní i na složený text,
     *  - výsledek se ořízne na {@see MAX_LENGTH} na hranici slova.
     *
     * @param list<string|null> $parts  poslední prvek je volný detail
     */
    public static function composeParts(array $parts): string
    {
        $placed = [];
        $seen   = [];
        $last   = count($parts) - 1;

        foreach ($parts as $i => $part) {
            // Detail (poslední část) může sám nést oddělovače — rozpadni ho, ať se
            // dedup chytí i na už složeném popisu.
            $pieces = $i === $last ? explode(self::SEPARATOR, (string) $part) : [(string) $part];
            foreach ($pieces as $piece) {
                $piece = self::clean($piece);
                if ($piece === null || in_array(self::normalize($piece), self::NOISE, true)) {
                    continue;
                }
                if ($i === $last) {
                    $piece = self::shorten($piece, self::MAX_DETAIL);
                }
                if (self::alreadyPlaced($piece, $seen)) {
                    continue;
                }
                $placed[] = $piece;
                $seen[]   = self::normalize($piece);
            }
        }

        return self::truncate(implode(self::SEPARATOR, $placed));
    }

    /**
     * Ořez na šířku sloupce NA HRANICI SLOVA. Uřezané slovo v deníku vypadá jako
     * poškozený zápis, proto se řeže na poslední mezeře a doplní výpustka.
     */
    public static function truncate(string $text, int $max = self::MAX_LENGTH): string
    {
        if ($max <= 0) {
            return '';
        }
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $pos = mb_strrpos($cut, ' ');
        // Půlka limitu: u textu bez mezer (dlouhý identifikátor) je ořez na slově
        // horší než tvrdý — zbyl by z popisu pahýl.
        if ($pos !== false && $pos >= (int) ($max / 2)) {
            $cut = mb_substr($cut, 0, $pos);
        }

        return self::trimTail($cut) . '…';
    }

    /** Kratší varianta pro jeden segment — stejná pravidla, jen jiný strop. */
    public static function shorten(string $text, int $max): string
    {
        return self::truncate($text, $max);
    }

    /** Text bez bílých znaků navíc; prázdný → NULL. */
    public static function clean(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = preg_replace('/\s+/u', ' ', trim((string) $value));

        return ($text === null || $text === '') ? null : $text;
    }

    // ─────────────────────────────────────────────────── rozklad pro sloupce deníku ──

    /**
     * Rozloží uložený popis na části, které deník umí ukázat samostatnými sloupci, aby
     * je při zapnutém sloupci nezdvojoval v popisu. Čte gramatiku {@see composeParts()}:
     * hlavička dokladu (u {@see BUILDABLE} první segment, u banky i směr platby, u pokladny
     * název pokladny), protistrana s VS a zbytek jako věcný text. Hlavičkou je i segment
     * převzatý z převodu, který jen opakuje číslo dokladu („PF 26FP00013").
     *
     * `kind` nese druh dokladu z hlavičky faktury, který jinde vidět není (Dobropis, Účtenka).
     * Ručně zadaný popis nemá identifikátory ani protistranu, zůstane celý jako text.
     *
     * @param array{document_no?:?string, source_ref?:?string, vendor_document_no?:?string,
     *              source_doc_number?:?string, source_bank_ref?:?string, partner_name?:?string,
     *              variable_symbol?:?string, counterparty_account?:?string} $facts
     * @return array{kind:?string, partner:?string, vs:?string, text:?string}
     */
    public static function parts(?string $description, string $sourceType, array $facts): array
    {
        $segments = [];
        foreach (explode(self::SEPARATOR, (string) $description) as $piece) {
            $piece = self::clean($piece);
            if ($piece !== null) {
                $segments[] = $piece;
            }
        }

        $ids = [];
        foreach (['document_no', 'source_ref', 'vendor_document_no', 'source_doc_number', 'source_bank_ref'] as $key) {
            $id = self::clean($facts[$key] ?? null);
            if ($id !== null) {
                $ids[] = self::normalize($id);
            }
        }
        $partnerNames = [];
        foreach (['partner_name', 'counterparty_account'] as $key) {
            $name = self::clean($facts[$key] ?? null);
            if ($name !== null) {
                $partnerNames[] = self::normalize($name);
            }
        }

        $kind = null;
        $partner = null;
        $vs = null;
        $text = [];
        $buildable = in_array($sourceType, self::BUILDABLE, true);
        foreach ($segments as $i => $segment) {
            $norm = self::normalize($segment);
            if ($i === 0 && $buildable && ($sourceType !== 'bank' || str_starts_with($norm, 'banka'))) {
                $kind = self::documentKind($segment, $sourceType);
                continue;
            }
            if ($sourceType === 'bank' && ($norm === 'příchozí platba' || $norm === 'odchozí platba')) {
                continue;
            }
            if ($partner === null && preg_match('/^(.*?)\s*\(VS ([^)]+)\)$/u', $segment, $m) === 1) {
                $partner = self::clean($m[1]);
                $vs = self::clean($m[2]);
                continue;
            }
            if ($vs === null && preg_match('/^VS (\S+)$/u', $segment, $m) === 1) {
                $vs = $m[1];
                continue;
            }
            if ($partner === null && in_array($norm, $partnerNames, true)) {
                $partner = $segment;
                continue;
            }
            if ($sourceType === 'cash' && $i === 1 && count($segments) > 2) {
                continue;
            }
            // „Úhrada PF … kartou •1234" u banky číslo dokladu nese záměrně: je to jediný údaj,
            // podle kterého je spárovaná platba v seznamu poznat (sloupec Doklad má číslo výpisu).
            $bankDocument = $sourceType === 'bank' && str_starts_with($norm, 'úhrada ');
            if (!$bankDocument && self::repeatsDocumentNumber($norm, $ids)) {
                continue;
            }
            $text[] = $segment;
        }

        return [
            'kind'    => $kind,
            'partner' => $partner,
            'vs'      => $vs,
            'text'    => $text === [] ? null : implode(self::SEPARATOR, $text),
        ];
    }

    /**
     * Krátký popis do sestavy s číslem dokladu ve vlastním sloupci (rozpis hlavní knihy):
     * druh dokladu a věcný text, bez čísla dokladu, pokladny a protistrany.
     *
     * Na rozdíl od deníku nemá sestava sloupec Firma, stav ani tooltip s celým popisem, proto
     * zůstane uložený popis beze změny, kdykoli by zkrácení něco ztratilo: popis bez věcného
     * textu (jen hlavička a protistrana, ručně přepsaný jednodílný popis) a storno, jehož
     * první segment není hlavička dokladu, ale text „Storno …“.
     *
     * Výjimkou je bankovní pohyb bez věcného textu: {@see parts()} z něj ubere jen hlavičku
     * „Banka …“, směr platby a číslo dokladu, zbylá protistrana (s VS) je často jediný popis
     * pohybu („Připsaný úrok“), takže zůstane ona; bez protistrany aspoň VS.
     *
     * @param array{kind:?string, partner:?string, vs:?string, text:?string} $parts
     */
    public static function withoutDocumentHead(?string $description, array $parts, string $sourceType = ''): string
    {
        $full = (string) $description;
        if (str_starts_with(mb_strtolower(ltrim($full)), 'storno')) {
            return $full;
        }
        if ($parts['text'] === null) {
            if ($sourceType === 'bank' && $parts['partner'] !== null) {
                return $parts['vs'] !== null ? $parts['partner'] . ' (VS ' . $parts['vs'] . ')' : $parts['partner'];
            }
            if ($sourceType === 'bank' && $parts['vs'] !== null) {
                return 'VS ' . $parts['vs'];
            }
            return $full;
        }

        return $parts['kind'] !== null ? $parts['kind'] . self::SEPARATOR . $parts['text'] : $parts['text'];
    }

    /** Druh faktury z hlavičky, jen když nese víc než běžné FV/PF (Dobropis FV, Účtenka). */
    private static function documentKind(string $head, string $sourceType): ?string
    {
        if ($sourceType !== 'invoice' && $sourceType !== 'purchase_invoice') {
            return null;
        }
        $head = (string) preg_replace('/\s*\/\s*dod\..*$/u', '', $head);
        $label = self::clean(preg_replace('/\s+\S+$/u', '', $head));

        return $label === null || in_array($label, ['FV', 'PF'], true) ? null : $label;
    }

    /** Krátký segment (nejvýš čtyři slova), který jen pojmenuje doklad jeho číslem. */
    private static function repeatsDocumentNumber(string $norm, array $ids): bool
    {
        if ($ids === []) {
            return false;
        }
        $words = preg_split('/\s+/u', $norm) ?: [];
        if (count($words) > 4) {
            return false;
        }
        foreach ($words as $word) {
            if (in_array($word, $ids, true)) {
                return true;
            }
        }

        return false;
    }

    // ─────────────────────────────────────────────────────────────── popisky typů ──

    /** Zkratka vydaného dokladu; „FV" je to, jak doklad v deníku pojmenuje účetní. */
    public static function issuedLabel(string $invoiceType): string
    {
        return match ($invoiceType) {
            'credit_note'      => 'Dobropis FV',
            'cancellation'     => 'Storno FV',
            'proforma'         => 'Proforma',
            'tax_document'     => 'DD k platbě',
            'penalty'          => 'Penalizační FV',
            'payment_calendar', 'rent_calendar' => 'Splátkový kalendář',
            'advance_calendar' => 'Platební kalendář',
            default            => 'FV',
        };
    }

    /** Zkratka přijatého dokladu. */
    public static function receivedLabel(string $documentKind): string
    {
        return match ($documentKind) {
            'credit_note'  => 'Dobropis PF',
            'receipt'      => 'Účtenka',
            'advance'      => 'Záloha PF',
            'tax_document' => 'DD k platbě',
            default        => 'PF',
        };
    }

    // ─────────────────────────────────────────────────────────────────── interní ──

    /** Číslo dokladu, jinak zástupné „#id" — popis nikdy nezůstane bez identifikace. */
    private static function docNumber(mixed $number, int $id): string
    {
        return self::clean($number) ?? ('#' . $id);
    }

    /** „1000000005/0100" z čísla účtu a kódu banky; bez čísla účtu NULL. */
    private static function joinAccount(mixed $account, mixed $bankCode): ?string
    {
        $account = self::clean($account);
        if ($account === null) {
            return null;
        }
        $bank = self::clean($bankCode);

        return $bank !== null ? $account . '/' . $bank : $account;
    }

    /**
     * Je segment už v popisu? Kromě shody bere i segment uříznutý výpustkou jako
     * duplicitu svého celého tvaru — bez toho by opakované dogenerování popisu,
     * který se do sloupce nevešel, pokaždé vrátilo jiný text.
     *
     * @param list<string> $seen normalizované už umístěné segmenty
     */
    private static function alreadyPlaced(string $piece, array $seen): bool
    {
        $norm = self::normalize($piece);
        if (in_array($norm, $seen, true)) {
            return true;
        }
        if (!str_ends_with($piece, '…')) {
            return false;
        }
        $stem = self::normalize((string) preg_replace('/…+$/u', '', $piece));
        if (mb_strlen($stem) < 4) {
            return false;
        }
        foreach ($seen as $s) {
            if (str_starts_with($s, $stem)) {
                return true;
            }
        }

        return false;
    }

    /** Porovnávací tvar segmentu — velikost písmen ani mezery nerozlišují popis. */
    private static function normalize(string $text): string
    {
        return mb_strtolower(trim($text));
    }

    /** Odřízne koncovou interpunkci a pomlčky, ať výpustka nenavazuje na „ — ". */
    private static function trimTail(string $text): string
    {
        return (string) preg_replace('/[\s\p{Pd},;:.]+$/u', '', $text);
    }

    /**
     * @param list<mixed> $params
     * @return array<string,mixed>|null
     */
    private function one(string $sql, array $params): ?array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }
}
