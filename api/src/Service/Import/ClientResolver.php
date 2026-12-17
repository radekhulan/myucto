<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Service\Ares\AresClient;
use MyInvoice\Support\CompanyIdNormalizer;

/**
 * Resolve klienta z importovaného XML/ISDOC:
 *   1. Lookup v `clients` podle (supplier_id, ic) — pokud existuje, vrátí jeho id.
 *   2. Pokud ne, ARES lookup podle IČO — preferovaná fakturační adresa z ARES.
 *   3. Pokud registr subjekt nepotvrdí, hledá existující kartu podle klíče názvu
 *      a teprve pak zakládá kartu jen z údajů dokladu (chybějící adresa zůstane
 *      prázdná) s poznámkou ke kontrole.
 *   4. Vytvoří nový clients row, vrátí id.
 *
 * Vstup: array z parseru (`company_name, ic, dic, street, city, zip, country_iso2, email, phone`).
 * Pokud je email dostupný, použije se jako volitelný `main_email`.
 *
 * Doklad bez karty nechat nejde: `invoices.client_id` i `purchase_invoices.vendor_id`
 * jsou NOT NULL a na kartě stojí párování plateb, saldo i kontrolní hlášení.
 */
final class ClientResolver
{
    public const UNVERIFIED_NOTE = 'Karta založena importem dokladu bez ověření v registru (ARES/VIES). '
        . 'Zkontrolujte název, IČO, DIČ a adresu, případně doklad přiřaďte ke správné kartě.';

    /** Země karty jako ISO kód — karta ji vede přes `country_id`. */
    private const COUNTRY_SQL = '(SELECT UPPER(co.iso2) FROM countries co WHERE co.id = clients.country_id) AS country_iso2';

    public function __construct(
        private readonly Connection $db,
        private readonly ClientRepository $clients,
        private readonly AresClient $ares,
        private readonly \MyInvoice\Service\Ares\ViesClient $vies,
        private readonly \MyInvoice\Service\Ares\VendorVatPayerResolver $vatPayer,
    ) {}

    /**
     * Resolve klient pro vydané faktury (default — `is_customer=1, is_vendor=0`).
     *
     * `$strict` = přísný režim importu ({@see IssuedImportMode::STRICT}): odběratel se
     * nespáruje podle IČO s kartou ani s údaji z ARES, jejichž název, DIČ nebo zemi doklad
     * vyvrací ({@see self::identityConflicts()}). Dohledá se pak podle DIČ, a nenajde-li se,
     * založí se karta z údajů dokladu. Nesoulad jde do `warnings`.
     *
     * `$pairingKey` = číslo zákazníka z dokladu ({@see PohodaXmlParser::pairingKey()}). Odběratele
     * bez IČO a DIČ, jehož zálohy nesou tenhle klíč jako variabilní symbol, najde i tehdy,
     * když se jeho jméno na kartě píše jinak ({@see self::findByPairingKey()}).
     *
     * @param array<string,?string> $parsedClient
     * @return array{id:int, created:bool, registry_verified?:bool, warnings?:list<string>, matched_by?:string}
     */
    public function resolve(array $parsedClient, int $supplierId, bool $strict = false, ?string $pairingKey = null): array
    {
        return $this->resolveAny($parsedClient, $supplierId, isCustomer: true, isVendor: false, strict: $strict, pairingKey: $pairingKey);
    }

    /**
     * Čím doklad vyvrací kartu (nebo údaje z registru) nalezenou podle IČO: seznam
     * popisků polí (`DIČ`, `zemi`, `název`), prázdný = nic.
     *
     * Rozpor je jen tam, kde údaj nesou OBĚ strany. Název se porovnává klíčem bez právní
     * formy a diakritiky ({@see CompanyIdNormalizer::nameKey()}), u jména osoby i bez ohledu
     * na pořadí slov a tituly ({@see CompanyIdNormalizer::nameTokensKey()}), a jen tehdy,
     * když shodu nepotvrdilo DIČ — přejmenovaná firma se stejným IČO i DIČ je pořád táž firma.
     *
     * Jiné DIČ u stejného IČO rozporem není, když jde o fyzickou osobu (OSVČ), u které se
     * DIČ z rodného čísla a „CZ + IČO" běžně střídají ({@see self::personDicVariant()}).
     * Identitu pak musí potvrdit název; volající nesoulad DIČ ohlásí varováním.
     *
     * @param array<string,mixed> $document
     * @param array<string,mixed> $card
     * @return list<string>
     */
    public static function identityConflicts(array $document, array $card): array
    {
        $conflicts = [];
        $docDic = CompanyIdNormalizer::dic(isset($document['dic']) ? (string) $document['dic'] : null);
        $cardDic = CompanyIdNormalizer::dic(isset($card['dic']) ? (string) $card['dic'] : null);
        $dicConfirmed = ImportedClientIdentity::sameDic($docDic, $cardDic);
        if ($docDic !== null && $cardDic !== null && !$dicConfirmed && !self::personDicVariant($document, $card)) {
            $conflicts[] = 'DIČ';
        }
        $docCountry = strtoupper(trim((string) ($document['country_iso2'] ?? '')));
        $cardCountry = strtoupper(trim((string) ($card['country_iso2'] ?? '')));
        if ($docCountry !== '' && $cardCountry !== '' && $docCountry !== $cardCountry) {
            $conflicts[] = 'zemi';
        }
        $docNameRaw = isset($document['company_name']) ? (string) $document['company_name'] : null;
        $cardNameRaw = isset($card['company_name']) ? (string) $card['company_name'] : null;
        $docName = CompanyIdNormalizer::nameKey($docNameRaw);
        $cardName = CompanyIdNormalizer::nameKey($cardNameRaw);
        if (!$dicConfirmed && $docName !== null && $cardName !== null && $docName !== $cardName
            && CompanyIdNormalizer::nameTokensKey($docNameRaw) !== CompanyIdNormalizer::nameTokensKey($cardNameRaw)) {
            $conflicts[] = 'název';
        }

        return $conflicts;
    }

    /**
     * Doklad a karta (nebo registr) se stejným českým IČO, jejichž DIČ se liší jen tím, že
     * jedno je „CZ + IČO" a druhé DIČ fyzické osoby z rodného čísla (CZ + 9 nebo 10 číslic).
     * U OSVČ jde o tentýž subjekt: zdrojový systém často dosadí DIČ z IČO, karta nese DIČ
     * z registru. Jiné IČO, zahraniční DIČ, dvě různá DIČ z rodného čísla ani skupinové DIČ
     * (CZ699…) sem nepatří a zůstávají rozporem.
     *
     * @param array<string,mixed> $document
     * @param array<string,mixed> $card
     */
    public static function personDicVariant(array $document, array $card): bool
    {
        $ic = CompanyIdNormalizer::ic(isset($document['ic']) ? (string) $document['ic'] : null);
        if ($ic === null || strlen($ic) !== 8 || $ic !== CompanyIdNormalizer::ic(isset($card['ic']) ? (string) $card['ic'] : null)) {
            return false;
        }
        $digits = static function (mixed $dic): ?string {
            $dic = CompanyIdNormalizer::dic(is_scalar($dic) ? (string) $dic : null);
            return $dic !== null && preg_match('/^(?:CZ)?(\d+)$/', $dic, $m) === 1 ? $m[1] : null;
        };
        $docDigits = $digits($document['dic'] ?? null);
        $cardDigits = $digits($card['dic'] ?? null);
        if ($docDigits === null || $cardDigits === null) {
            return false;
        }

        return ($docDigits === $ic && self::isBirthNumberDic($cardDigits))
            || ($cardDigits === $ic && self::isBirthNumberDic($docDigits));
    }

    /** Číslice DIČ fyzické osoby: rodné číslo (9 číslic do roku 1953, jinak 10 s kontrolní číslicí). */
    private static function isBirthNumberDic(string $digits): bool
    {
        if (str_starts_with($digits, '699')) {
            return false;
        }
        $len = strlen($digits);
        if ($len === 9) {
            return true;
        }
        if ($len !== 10) {
            return false;
        }
        // Kontrolní číslice = prvních 9 číslic modulo 11, zbytek 10 se zapisuje jako 0.
        return (int) substr($digits, 0, 9) % 11 % 10 === (int) $digits[9];
    }

    /**
     * Varování k dokladu, jehož odběratel se spároval se stejným IČO, ale s jiným DIČ
     * ({@see self::personDicVariant()}).
     *
     * @param array<string,mixed> $document
     * @param array<string,mixed> $card
     */
    private static function personDicWarning(array $document, array $card, string $where): ?string
    {
        if (!self::personDicVariant($document, $card)) {
            return null;
        }

        return sprintf(
            'Odběratel „%s" s IČO %s má na dokladu DIČ %s, ale %s vede DIČ %s. Doklad jsme podle IČO spárovali, '
                . 'protože u fyzické osoby (OSVČ) se DIČ z rodného čísla a DIČ z IČO běžně liší. Ověřte, které DIČ '
                . 'je správné, a případně ho opravte na kartě odběratele nebo ve zdrojovém systému.',
            trim((string) ($document['company_name'] ?? '')) ?: '?',
            (string) CompanyIdNormalizer::ic((string) $document['ic']),
            (string) CompanyIdNormalizer::dic((string) $document['dic']),
            $where,
            (string) CompanyIdNormalizer::dic((string) $card['dic']),
        );
    }

    /**
     * Resolve vendor pro přijaté faktury — `is_vendor=1`. Pokud existující klient
     * matchuje IČ ale dosud nebyl vendor, jen flagne is_vendor=1 (zachová is_customer).
     * Dual-role firma OK.
     *
     * @param array<string,?string> $parsedVendor
     * @return array{id:int, created:bool, role_added:bool, is_vat_payer:?bool, warnings:list<string>}
     */
    public function resolveVendor(array $parsedVendor, int $supplierId): array
    {
        $r = $this->resolveAny($parsedVendor, $supplierId, isCustomer: false, isVendor: true);

        // Pokud našel existující (created=false), zkontroluj is_vendor flag a doplň.
        $roleAdded = false;
        if (!$r['created']) {
            $stmt = $this->db->pdo()->prepare('SELECT is_vendor FROM clients WHERE id = ?');
            $stmt->execute([$r['id']]);
            $isVendor = (int) $stmt->fetchColumn();
            if ($isVendor === 0) {
                $this->clients->markAsVendor($r['id']);
                $roleAdded = true;
            }
        }

        // Plátcovství DPH dodavatele z ARES (CZ) / VIES (zahraniční) — uloží na klienta
        // (nový i existující). Z toho pak import vynutí vat_deduction='none' u neplátce.
        //
        // `vat_dic` (DIČ k DPH / skupinová registrace, issue #8) jde ZÁMĚRNĚ jen sem, do
        // ověření plátcovství. Dohledání i zakládání karty výše zůstává na `dic` (DIČ
        // subjektu) — kdyby se do lookupu dostalo skupinové DIČ, přestala by se párovat
        // existující karta dodavatele a založila by se duplicitní.
        $vat = $this->vatPayer->resolveAndPersist(
            $r['id'],
            $parsedVendor['ic'] ?? null,
            $parsedVendor['dic'] ?? null,
            $parsedVendor['vat_dic'] ?? null,
        );

        // Nesoulad karty s dokladem (karta nalezená podle DIČ bez IČO, IČO nedoplněné) i IČO
        // doplněné na kartu z dokladu patří k dokladu: volající je připíše do varování.
        $warnings = [...($r['warnings'] ?? []), ...($r['notices'] ?? [])];

        return ['id' => $r['id'], 'created' => $r['created'], 'role_added' => $roleAdded, 'is_vat_payer' => $vat['is_vat_payer'], 'warnings' => $warnings];
    }

    /**
     * @param array<string,?string> $parsed
     * @return array{id:int, created:bool, registry_verified?:bool, warnings?:list<string>, notices?:list<string>, matched_by?:string}
     */
    private function resolveAny(array $parsed, int $supplierId, bool $isCustomer, bool $isVendor, bool $strict = false, ?string $pairingKey = null): array
    {
        $ic = $this->normalizeIc($parsed['ic'] ?? null);
        $companyName = trim((string) ($parsed['company_name'] ?? ''));
        // Přísný režim: IČO z dokladu, které doklad sám vyvrací (karta nebo registr pod tím
        // IČO má jiné DIČ, zemi nebo název). Dál se pak hledá, jako by IČO nebylo, ale
        // karta se založí s IČO z dokladu — převzetí přesně podle dokladu.
        $icContradicted = false;
        $warnings = [];

        // Víc karet se stejným IČO/DIČ (pobočky, provozovny, nová karta vedle staré) je
        // legitimní stav. Přednost má aktivní karta, v ní karta se shodným názvem, jinak
        // nejstarší karta: dřív `LIMIT 1` bez řazení přiřadil doklad libovolné z nich.
        // Archivovaná karta zůstává poslední možností, ať se nezakládá duplicita.
        $preferName = ' ORDER BY archived_at IS NULL DESC, company_name = ? DESC, id LIMIT 1';

        // 1a. Lookup podle (supplier_id, ic) — primární klíč pro CZ entity. Uložené
        // IČO normalizujeme stejně jako vstup (LPAD na 8 míst) — starší karty
        // založené před opravou BUG 2/FR 2 mohly mít IČO uložené bez úvodní nuly.
        if ($ic !== null && $strict) {
            // Mezi kartami se stejným IČO se hledá první, kterou doklad nevyvrací.
            $stmt = $this->db->pdo()->prepare(
                'SELECT id, company_name, ic, dic, ' . self::COUNTRY_SQL . ' FROM clients WHERE supplier_id = ? AND '
                    . CompanyIdNormalizer::icSql('ic') . ' = ?'
                    . ' ORDER BY archived_at IS NULL DESC, company_name = ? DESC, id LIMIT 20'
            );
            $stmt->execute([$supplierId, $ic, $companyName]);
            $cards = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            // Karta se shodným DIČ má přednost před kartou OSVČ s jiným tvarem DIČ.
            $variant = null;
            foreach ($cards as $card) {
                if (self::identityConflicts($parsed, $card) !== []) {
                    continue;
                }
                if (!self::personDicVariant($parsed, $card)) {
                    return ['id' => (int) $card['id'], 'created' => false, 'warnings' => []];
                }
                $variant ??= $card;
            }
            if ($variant !== null) {
                $where = sprintf('karta odběratele #%d', (int) $variant['id']);
                return ['id' => (int) $variant['id'], 'created' => false, 'warnings' => [(string) self::personDicWarning($parsed, $variant, $where)]];
            }
            if ($cards !== []) {
                $icContradicted = true;
                $warnings[] = self::conflictWarning($parsed, $ic, $cards[0], sprintf('karta odběratele #%d', (int) $cards[0]['id']));
            }
        } elseif ($ic !== null) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT id FROM clients WHERE supplier_id = ? AND ' . \MyInvoice\Support\CompanyIdNormalizer::icSql('ic') . ' = ?' . $preferName
            );
            $stmt->execute([$supplierId, $ic, $companyName]);
            $existing = $stmt->fetchColumn();
            if ($existing !== false) {
                return ['id' => (int) $existing, 'created' => false];
            }
            // Zahraniční identifikátor delší než 8 číslic se na nové kartě vede jako
            // národní daňové číslo, ne jako IČO (viz storableIc()), takže se hledá i tam.
            if (strlen($ic) > 8) {
                $stmt = $this->db->pdo()->prepare(
                    "SELECT id FROM clients WHERE supplier_id = ? AND REGEXP_REPLACE(tax_number, '[^0-9]', '') = ?" . $preferName
                );
                $stmt->execute([$supplierId, $ic, $companyName]);
                $existing = $stmt->fetchColumn();
                if ($existing !== false) {
                    return ['id' => (int) $existing, 'created' => false];
                }
            }
        }

        // 1b. Lookup podle DIČ (pro EU dodavatele bez CZ IČO — Anthropic PBC, Stripe, ...).
        // Porovnání normalizované na obou stranách (bez mezer/pomlček, velká
        // písmena) — jinak stejné DIČ zapsané jednou s mezerou a podruhé bez ní
        // založí duplicitní kartu (FR 2, vendor bugreport 2026-08-06).
        // Doklad může nést víc DIČ (zahraniční firma registrovaná i v ČR: DE… i CZ…),
        // karta se proto hledá přes kterékoli z nich, přednost má pořadí z vytěžení.
        $dicRaw = trim((string) ($parsed['dic'] ?? ''));
        $dicNormalized = \MyInvoice\Support\CompanyIdNormalizer::dic($dicRaw);
        $dicCandidates = $dicNormalized !== null ? [$dicNormalized] : [];
        foreach ((array) ($parsed['vat_ids'] ?? []) as $vatId) {
            $vatId = is_scalar($vatId) ? CompanyIdNormalizer::dic((string) $vatId) : null;
            if ($vatId !== null && !in_array($vatId, $dicCandidates, true)) {
                $dicCandidates[] = $vatId;
            }
        }
        // Hledá se i tehdy, když doklad nese IČO, které žádná karta nemá: karta založená
        // dřív jen podle DIČ (bez IČO) by jinak dostala duplicitu. Kartu s JINÝM IČO
        // DIČ nespáruje: sdílené DIČ skupinové registrace nese víc firem s vlastním IČO.
        if ($dicCandidates !== []) {
            $marks = implode(',', array_fill(0, count($dicCandidates), '?'));
            $withoutIc = $ic !== null && !$icContradicted;
            $stmt = $this->db->pdo()->prepare(
                "SELECT id, company_name, ic, dic, " . self::COUNTRY_SQL . " FROM clients WHERE supplier_id = ? AND UPPER(REGEXP_REPLACE(dic, '[^A-Za-z0-9]', '')) IN ($marks)"
                    . ($withoutIc ? " AND (ic IS NULL OR TRIM(ic) = '')" : '')
                    . " ORDER BY archived_at IS NULL DESC, FIELD(UPPER(REGEXP_REPLACE(dic, '[^A-Za-z0-9]', '')), $marks), company_name = ? DESC, id LIMIT 1"
            );
            $stmt->execute([$supplierId, ...$dicCandidates, ...$dicCandidates, $companyName]);
            $existing = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($existing !== false && (!$strict || self::identityConflicts($parsed, $existing) === [])) {
                $notices = [];
                if ($withoutIc) {
                    $filled = $this->fillIcFromDocument((int) $existing['id'], $ic, (string) ($existing['dic'] ?? ''));
                    if ($filled) {
                        $notices[] = sprintf(
                            'Na kartu #%d („%s"), nalezenou podle DIČ, jsme z dokladu doplnili IČO %s.',
                            (int) $existing['id'],
                            (string) $existing['company_name'],
                            $ic,
                        );
                    } else {
                        $warnings[] = sprintf(
                            'Karta #%d („%s") nalezená podle DIČ nemá IČO. Doklad uvádí IČO %s, které jsme na kartu '
                                . 'nedoplnili, protože neodpovídá DIČ karty. Ověřte IČO a případně ho na kartě doplňte.',
                            (int) $existing['id'],
                            (string) $existing['company_name'],
                            $ic,
                        );
                    }
                }
                return ['id' => (int) $existing['id'], 'created' => false]
                    + ($strict || $warnings !== [] ? ['warnings' => $warnings] : [])
                    + ($notices !== [] ? ['notices' => $notices] : []);
            }
        }

        // 1b'. Číslo zákazníka (párovací klíč záloh) — jen odběratel bez IČO a DIČ, u firmy
        // rozhoduje registr. Jméno fyzické osoby je slabý klíč, číslo, pod kterým platí zálohy,
        // ne.
        $noIds = $ic === null && $dicRaw === '';
        // Fyzická osoba = bez IČO a DIČ a bez právní formy v názvu. Firma bez IČO
        // (zahraniční odběratel) se dál páruje přesným názvem jako dřív.
        $person = $noIds && !CompanyIdNormalizer::hasLegalForm($companyName);
        if ($isCustomer && $noIds && $pairingKey !== null && trim($pairingKey) !== '') {
            $byKey = $this->findByPairingKey($supplierId, trim($pairingKey), $parsed);
            $warnings = array_merge($warnings, $byKey['warnings']);
            if ($byKey['id'] !== null) {
                return ['id' => $byKey['id'], 'created' => false, 'warnings' => $warnings, 'matched_by' => 'pairing_key'];
            }
        }

        // 1c. Odběratel bez IČO i DIČ (fyzická osoba) — jméno v libovolném pořadí slov a shoda
        // adresy, viz {@see self::findPersonByName()}.
        if ($isCustomer && $person && $companyName !== '') {
            $byName = $this->findPersonByName($supplierId, $parsed);
            $warnings = array_merge($warnings, $byName['warnings']);
            if ($byName['id'] !== null) {
                return ['id' => $byName['id'], 'created' => false, 'warnings' => $warnings];
            }
        }

        // 1c. Last resort — exact company_name match (pro zahraniční bez IČO i DIČ).
        // Bez tohoto by AI/inbox scan vytvořila duplikát pro každou fakturu.
        if (!($isCustomer && $person) && $noIds && $companyName !== '') {
            $stmt = $this->db->pdo()->prepare(
                "SELECT id FROM clients
                  WHERE supplier_id = ?
                    AND (ic IS NULL OR ic = '')
                    AND (dic IS NULL OR dic = '')
                    AND company_name = ?
                  LIMIT 1"
            );
            $stmt->execute([$supplierId, $companyName]);
            $existing = $stmt->fetchColumn();
            if ($existing !== false) {
                return ['id' => (int) $existing, 'created' => false];
            }
        }

        $parsedClient = $parsed;

        // 2. ARES merge — pokud IČO je české (8 číslic) a ARES odpoví
        $aresData = null;
        $aresUnavailable = false;
        if ($ic !== null && !$icContradicted && strlen($ic) === 8) {
            $resp = $this->ares->lookup($ic);
            $aresUnavailable = $resp === null;
            if ($resp !== null && ($resp['found'] ?? false) && isset($resp['data'])) {
                $aresData = $resp['data'];
            }
            // Registr pod tímhle IČO vede jinou firmu, než jakou popisuje doklad — v přísném
            // režimu se údaje z ARES nepřevezmou, jinak by z odběratele byla cizí firma.
            if ($strict && is_array($aresData)) {
                $aresIdentity = $aresData + ['country_iso2' => 'CZ'];
                if (self::identityConflicts($parsed, $aresIdentity) !== []) {
                    $warnings[] = self::conflictWarning($parsed, $ic, $aresIdentity, 'registr ARES');
                    $aresData = null;
                    $icContradicted = true;
                } elseif (($dicWarning = self::personDicWarning($parsed, $aresIdentity, 'registr ARES')) !== null) {
                    $warnings[] = $dicWarning;
                }
            }
        }

        // 2b. VIES fallback — pokud nemáme IČO ale máme DIČ (zahraniční dodavatel),
        // zkusíme VIES validation pro company_name + adresu z EU registru.
        $viesData = null;
        $viesValid = false;
        $rawDic = trim((string) ($parsedClient['dic'] ?? ''));
        if ($aresData === null && ($ic === null || $icContradicted) && $rawDic !== '') {
            try {
                $viesResp = $this->vies->lookup($rawDic);
                $viesValid = !empty($viesResp['valid']);
                if ($viesValid && !empty($viesResp['data'])) {
                    $viesData = $viesResp['data'];
                }
            } catch (\Throwable) {
                // VIES timeout / network failure — silent fallback na parsedClient data
            }
        }

        // Registr subjekt nepotvrdil (IČO není v ARES, typicky špatně přečtené; DIČ
        // neprošlo VIES). Než se založí karta jen z vytěžených údajů, zkusí se existující
        // karta podle názvu bez právní formy, diakritiky a interpunkce. Jinak by každé
        // jinak přečtené IČO nebo název založilo další variantu téže firmy. Při výpadku
        // ARES se podle názvu nehledá: platné IČO by se přiřadilo stejnojmenné cizí kartě.
        $registryVerified = $aresData !== null || $viesValid;
        // Odběratele bez IČO a DIČ už hledal krok 1c i se shodou adresy; klíč názvu bez adresy
        // by teď spároval jmenovce z jiné obce, kterého 1c záměrně odmítl.
        if (!$registryVerified && !$aresUnavailable && !($isCustomer && $person)) {
            $byName = $this->findByNameKey($supplierId, $companyName, $strict ? $parsed : null);
            if ($byName !== null) {
                return ['id' => $byName, 'created' => false, 'registry_verified' => false] + ($strict ? ['warnings' => $warnings] : []);
            }
        }

        // 3. Sestavení dat klienta — ARES → VIES → AI/XML extracted data (priority)
        // main_email je od #221 nullable — neznámý e-mail necháváme prázdný,
        // dřívější placeholder 'unknown@import.local' vypadal jako reálná adresa.
        $email = trim((string) ($parsedClient['email'] ?? '')) ?: null;

        // Aktivní skupina DPH bez DIČ skupiny v ARES: plátce je doložený, DIČ vezmeme
        // z dokladu (DIČ k DPH má přednost). Bez toho by vznikla karta plátce bez DIČ.
        if ($aresData !== null && ($aresData['dic'] ?? '') === '' && !empty($aresData['is_vat_payer'])) {
            $aresData['dic'] = trim((string) ($parsedClient['vat_dic'] ?? '')) ?: (trim((string) ($parsedClient['dic'] ?? '')) ?: null);
        }

        // Adresa jen z registru nebo z dokladu. Chybějící pole zůstávají prázdná: náhrady
        // „—" a „00000" vypadaly v adresáři jako skutečné údaje.
        $data = [
            'company_name' => $aresData['company_name']
                ?? $viesData['company_name']
                ?? (($companyName !== '' ? $companyName : null) ?? $ic ?? ($rawDic !== '' ? $rawDic : null) ?? 'Importovaný klient'),
            'ic'           => self::storableIc($ic, $dicCandidates),
            'tax_number'   => self::foreignTaxNumber($ic, $dicCandidates, $parsedClient['tax_number'] ?? null),
            'dic'          => $aresData['dic'] ?? $viesData['dic'] ?? ($parsedClient['dic'] ?? null) ?: null,
            'street'       => trim((string) ($aresData['street'] ?? $viesData['street'] ?? ($parsedClient['street'] ?? ''))),
            'city'         => trim((string) ($aresData['city']   ?? $viesData['city']   ?? ($parsedClient['city']   ?? ''))),
            'zip'          => trim((string) ($aresData['zip']    ?? $viesData['zip']    ?? ($parsedClient['zip']    ?? ''))),
            'country_iso2' => $aresData['country_iso2'] ?? $viesData['country_iso2']
                ?? ($parsedClient['country_iso2'] ?? 'CZ') ?: 'CZ',
            'main_email'   => $email,
            'phone'        => $parsedClient['phone'] ?? null,
            'web'          => $parsedClient['web'] ?? null,
            'language'     => 'cs',
            'is_customer'  => $isCustomer,
            'is_vendor'    => $isVendor,
        ];
        if (!$registryVerified) {
            $data['note'] = self::UNVERIFIED_NOTE;
        }

        // 4. Create — vytěžené hodnoty nemají zaručenou délku (AI vrátí do PSČ celý
        // řádek „AT-1230 Wien", do DIČ i s popiskem); na sloupce je upraví repository
        // přes ClientFieldLimits::fit().
        $id = $this->clients->create($data, $supplierId);
        return ['id' => $id, 'created' => true, 'registry_verified' => $registryVerified] + ($strict || $warnings !== [] ? ['warnings' => $warnings] : []);
    }

    /**
     * @param array<string,mixed> $parsed
     * @param array<string,mixed> $found
     */
    private static function conflictWarning(array $parsed, string $ic, array $found, string $where): string
    {
        return sprintf(
            'Nesoulad IČO a údajů odběratele: doklad uvádí „%s"%s s IČO %s, ale %s pod tímto IČO vede „%s"%s '
                . '(liší se %s). Doklad jsme podle IČO nespárovali a odběratele převzali podle dokladu. '
                . 'Ověřte IČO a DIČ odběratele ve zdrojovém systému.',
            trim((string) ($parsed['company_name'] ?? '')) ?: '?',
            trim((string) ($parsed['dic'] ?? '')) !== '' ? ' (DIČ ' . trim((string) $parsed['dic']) . ')' : '',
            $ic,
            $where,
            trim((string) ($found['company_name'] ?? '')) ?: '?',
            trim((string) ($found['dic'] ?? '')) !== '' ? ' (DIČ ' . trim((string) $found['dic']) . ')' : '',
            implode(', ', self::identityConflicts($parsed, $found)),
        );
    }

    /**
     * Existující karta firmy se stejným klíčem názvu ({@see CompanyIdNormalizer::nameKey()}).
     * Kandidáty zúží prefix prvního slova názvu po indexu `company_name` (collation
     * nerozlišuje velikost písmen ani diakritiku), klíč se porovná v PHP.
     */
    /** @param array<string,mixed>|null $strictDocument přísný režim: karta, kterou doklad vyvrací, se přeskočí */
    private function findByNameKey(int $supplierId, string $companyName, ?array $strictDocument = null): ?int
    {
        $key = CompanyIdNormalizer::nameKey($companyName);
        if ($key === null || !preg_match('/^[\p{L}\p{N}]+/u', $companyName, $m)) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, company_name, dic, ' . self::COUNTRY_SQL . ' FROM clients
              WHERE supplier_id = ? AND company_name LIKE ?
              ORDER BY archived_at IS NULL DESC, id
              LIMIT 200'
        );
        $stmt->execute([$supplierId, $m[0] . '%']);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (CompanyIdNormalizer::nameKey((string) $row['company_name']) === $key
                && ($strictDocument === null || self::identityConflicts($strictDocument, $row) === [])) {
                return (int) $row['id'];
            }
        }
        return null;
    }

    /**
     * Karta odběratele, kterému patří zálohy (proformy) s variabilním symbolem `$pairingKey`,
     * nebo dřív importované vyúčtování se stejným párovacím symbolem.
     *
     * Páruje se jen jednoznačná karta, která dokladu neodporuje: shoduje se jméno (v libovolném
     * pořadí slov) nebo adresa (PSČ či obec). Číslo zákazníka cizího odběratele (překlep ve
     * zdroji, recyklované číslo) tak doklad nepřesune na cizí kartu. Víc karet se stejným
     * klíčem, nebo karta, které doklad odporuje, jde do varování a hledá se dál podle jména.
     *
     * Karty dohledá {@see \MyInvoice\Service\Invoice\AdvancePairingClients}, totéž pravidlo
     * používají zálohy vystavované z bankovních plateb.
     *
     * @param array<string,mixed> $parsed
     * @return array{id:?int, warnings:list<string>}
     */
    private function findByPairingKey(int $supplierId, string $pairingKey, array $parsed): array
    {
        $cards = array_slice(
            \MyInvoice\Service\Invoice\AdvancePairingClients::lookup($this->db->pdo(), $supplierId, [$pairingKey])[$pairingKey] ?? [],
            0,
            5,
        );
        if ($cards === []) {
            return ['id' => null, 'warnings' => []];
        }
        if (count($cards) > 1) {
            return ['id' => null, 'warnings' => [sprintf(
                'Zálohy s číslem zákazníka %s jsou na více kartách odběratelů (%s). Odběratele jsme proto '
                    . 'hledali podle jména a adresy; zkontrolujte, zda doklad patří ke správné kartě, a zdvojené karty sloučte.',
                $pairingKey,
                implode(', ', array_map(static fn (array $c): string => '#' . (int) $c['id'], $cards)),
            )]];
        }
        $card = $cards[0];
        $docName = CompanyIdNormalizer::nameTokensKey(isset($parsed['company_name']) ? (string) $parsed['company_name'] : null);
        $sameName = $docName === null || $docName === CompanyIdNormalizer::nameTokensKey((string) $card['company_name']);
        if ($sameName || self::addressAgreement($parsed, $card) === true) {
            return ['id' => (int) $card['id'], 'warnings' => []];
        }

        return ['id' => null, 'warnings' => [sprintf(
            'Číslo zákazníka %s vede ke kartě #%d „%s", ale jméno ani adresa na dokladu („%s") s ní nesouhlasí. '
                . 'Podle čísla zákazníka jsme doklad nespárovali; ověřte číslo zákazníka ve zdrojovém systému.',
            $pairingKey,
            (int) $card['id'],
            (string) $card['company_name'],
            trim((string) ($parsed['company_name'] ?? '')),
        )]];
    }

    /**
     * Karta odběratele bez IČO a DIČ (fyzická osoba) podle jména a adresy.
     *
     * Jméno se porovná bez ohledu na pořadí slov ({@see CompanyIdNormalizer::nameTokensKey()}):
     * „Novák Jan" z exportu dodavatele energií je táž osoba jako „Jan Novák" na kartě. Samotné
     * jméno ale osobu neurčuje, a nese-li doklad adresu, musí se shodovat PSČ nebo obec. Jmenovec
     * z jiného místa se nespáruje: vznikne nová karta a varování s odkazem na stejnojmennou kartu.
     * Karta bez adresy se spáruje, je-li jediná, s varováním (adresa nejde ověřit).
     *
     * Kandidáty zúží výskyt VŠECH slov jména bez titulů kdekoli v `company_name` („Ing. Jan
     * Novák" i „Novák Jan, Ph.D." obsahují „Jan" i „Novák"; collation nerozlišuje velikost
     * písmen ani diakritiku), klíč se porovná v PHP.
     *
     * @param array<string,mixed> $parsed
     * @return array{id:?int, warnings:list<string>}
     */
    private function findPersonByName(int $supplierId, array $parsed): array
    {
        $name = trim((string) ($parsed['company_name'] ?? ''));
        $key = CompanyIdNormalizer::nameTokensKey($name);
        $keyTokens = $key !== null ? explode(' ', $key) : [];
        preg_match_all('/[\p{L}\p{N}]{2,}/u', $name, $m);
        // Tituly („Ing.", „Ph.D.") klíč neurčují, kandidáta proto nezužují.
        $words = array_slice(array_values(array_filter(
            array_unique($m[0]),
            static fn (string $w): bool => in_array(CompanyIdNormalizer::nameKey($w), $keyTokens, true),
        )), 0, 4);
        if ($key === null || $words === []) {
            return ['id' => null, 'warnings' => []];
        }
        $like = implode(' AND ', array_fill(0, count($words), 'company_name LIKE ?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, company_name, zip, city FROM clients
              WHERE supplier_id = ? AND (ic IS NULL OR ic = '') AND (dic IS NULL OR dic = '') AND ({$like})
              ORDER BY archived_at IS NULL DESC, company_name = ? DESC, id
              LIMIT 200"
        );
        $stmt->execute([$supplierId, ...array_map(static fn (string $w): string => '%' . $w . '%', $words), $name]);
        $same = array_values(array_filter(
            $stmt->fetchAll(\PDO::FETCH_ASSOC),
            static fn (array $row): bool => CompanyIdNormalizer::nameTokensKey((string) $row['company_name']) === $key,
        ));
        if ($same === []) {
            return ['id' => null, 'warnings' => []];
        }
        if (self::addressLabel($parsed) === '') {
            return ['id' => (int) $same[0]['id'], 'warnings' => []];
        }
        $unverifiable = [];
        $differs = [];
        foreach ($same as $row) {
            $agreement = self::addressAgreement($parsed, $row);
            if ($agreement === true) {
                return ['id' => (int) $row['id'], 'warnings' => []];
            }
            if ($agreement === null) {
                $unverifiable[] = $row;
            } else {
                $differs[] = $row;
            }
        }
        if (count($unverifiable) === 1 && $differs === []) {
            $row = $unverifiable[0];
            return ['id' => (int) $row['id'], 'warnings' => [sprintf(
                'Odběratele „%s" bez IČO jsme spárovali podle jména s kartou #%d, která nemá vyplněnou adresu, '
                    . 'takže shodu nešlo ověřit. Zkontrolujte, zda jde o tutéž osobu, a doplňte adresu na kartě.',
                $name,
                (int) $row['id'],
            )]];
        }
        $other = $differs[0] ?? $unverifiable[0];

        return ['id' => null, 'warnings' => [sprintf(
            'Odběratel „%s" bez IČO se jmenuje stejně jako karta #%d („%s"%s), ale adresa na dokladu (%s) se liší. '
                . 'Založili jsme novou kartu. Je-li to tatáž osoba, přesuňte doklad na kartu #%d a novou kartu smažte.',
            $name,
            (int) $other['id'],
            (string) $other['company_name'],
            self::addressLabel($other) !== '' ? ', ' . self::addressLabel($other) : '',
            self::addressLabel($parsed) ?: 'bez adresy',
            (int) $other['id'],
        )]];
    }

    /**
     * Shodují se adresy dokladu a karty? `true` = shoda PSČ nebo obce, `false` = obě strany
     * adresu mají a neshoduje se ani jedno, `null` = nejde ověřit (některá strana adresu nemá).
     *
     * @param array<string,mixed> $doc
     * @param array<string,mixed> $card
     */
    private static function addressAgreement(array $doc, array $card): ?bool
    {
        $zip = static fn (array $a): string => (string) preg_replace('/\D/', '', (string) ($a['zip'] ?? ''));
        $city = static fn (array $a): ?string => CompanyIdNormalizer::nameKey(isset($a['city']) ? (string) $a['city'] : null);
        $docZip = $zip($doc);
        $cardZip = $zip($card);
        $docCity = $city($doc);
        $cardCity = $city($card);
        if (($docZip !== '' && $docZip === $cardZip) || ($docCity !== null && $docCity === $cardCity)) {
            return true;
        }
        $comparable = ($docZip !== '' && $cardZip !== '') || ($docCity !== null && $cardCity !== null);

        return $comparable ? false : null;
    }

    /** @param array<string,mixed> $a */
    private static function addressLabel(array $a): string
    {
        return trim(implode(' ', array_filter([trim((string) ($a['zip'] ?? '')), trim((string) ($a['city'] ?? ''))])));
    }

    /**
     * IČO, které smí na novou kartu. České IČO má nejvýš 8 číslic; delší identifikátor
     * je zahraniční daňové číslo a číslice nečeského DIČ (AI je občas vrátí i jako IČO)
     * nejsou IČO vůbec. Obojí by kartu později párovalo jako české IČO.
     *
     * @param list<string> $dicCandidates normalizovaná DIČ z dokladu
     */
    public static function storableIc(?string $ic, array $dicCandidates): ?string
    {
        if ($ic === null || strlen($ic) > 8) {
            return null;
        }
        foreach ($dicCandidates as $dic) {
            if (str_starts_with($dic, 'CZ')) {
                continue;
            }
            $digits = preg_replace('/\D/', '', $dic) ?? '';
            if ($digits !== '' && CompanyIdNormalizer::ic($digits) === $ic) {
                return null;
            }
        }
        return $ic;
    }

    /**
     * Identifikátor delší než 8 číslic se uloží jako národní daňové číslo, pokud to nejsou
     * jen číslice zahraničního DIČ (to už nese pole DIČ).
     *
     * @param list<string> $dicCandidates
     */
    private static function foreignTaxNumber(?string $ic, array $dicCandidates, ?string $parsedTaxNumber): ?string
    {
        $parsedTaxNumber = trim((string) $parsedTaxNumber);
        if ($parsedTaxNumber !== '') {
            return $parsedTaxNumber;
        }
        if ($ic === null || strlen($ic) <= 8) {
            return null;
        }
        foreach ($dicCandidates as $dic) {
            if ((preg_replace('/\D/', '', $dic) ?? '') === $ic) {
                return null;
            }
        }
        return $ic;
    }

    /**
     * Doplní IČO z dokladu na kartu nalezenou podle DIČ, která IČO nemá. Jen když jde
     * o české IČO a DIČ karty je přesně `CZ` + to IČO: tehdy si údaje navzájem potvrzují.
     * Jinak se karta nemění (rozhodne účetní podle varování).
     */
    private function fillIcFromDocument(int $clientId, string $ic, string $cardDic): bool
    {
        if (strlen($ic) !== 8 || CompanyIdNormalizer::dic($cardDic) !== 'CZ' . $ic) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare("UPDATE clients SET ic = ? WHERE id = ? AND (ic IS NULL OR TRIM(ic) = '')");
        $stmt->execute([$ic, $clientId]);
        return true;
    }

    /**
     * Zero-pad na 8 míst (kanonický tvar IČO) — {@see \MyInvoice\Support\CompanyIdNormalizer}.
     * Bez toho by AI/ISDOC import u firmy s IČO začínajícím nulou nenašel existující
     * kartu (lookup podle (supplier_id, ic) v resolveAny() níže) a založil duplicitní
     * kartu dodavatele (FR 2, vendor bugreport 2026-08-06).
     */
    private function normalizeIc(?string $ic): ?string
    {
        return \MyInvoice\Support\CompanyIdNormalizer::ic($ic);
    }
}
