<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Shared;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Support\CompanyIdNormalizer;
use PDO;

/**
 * Identita partnera při převodu z cizího programu: normalizace IČO a DIČ a párování na
 * kontakt, který už ve firmě je.
 *
 * Společné jádro převodů externích účetních programů:
 *   - IČO v kanonickém tvaru (8 číslic) - cizí programy vedou tentýž subjekt jednou
 *     s vodicí nulou a jednou bez ní,
 *   - DIČ jen tehdy, když má tvar DIČ (kód státu a aspoň jedna číslice); do pole DIČ se
 *     v cizích programech dostane i značka skupiny DPH nebo rejstříkové číslo,
 *   - existující kontakt se páruje podle IČO (nejstarší nearchivovaný kontakt), bez shody
 *     IČO podle DIČ ({@see clientByVatId()}: zahraniční partner z EU IČO nemá), partner bez
 *     IČO nakonec podle přesného názvu,
 *   - klíč mapy převodu u partnera z dokladu: `ico:…`, jinak `name:` + název malými.
 *
 * Kontakt se nikdy nepřepisuje, jen se doplní prázdné údaje ({@see fillMissing()}).
 */
final class PartnerIdentityMatcher
{
    private const VAT_ID_SHAPE = '/^[A-Z]{2}(?=[0-9A-Z]*\d)[0-9A-Z]{2,13}$/';

    /** DIČ české skupiny DPH: sdílí ho všichni členové skupiny, subjekt podle něj nepoznáme. */
    private const CZ_VAT_GROUP = '/^CZ699\d{6}$/';

    public function __construct(private readonly Connection $db) {}

    /** IČO v kanonickém tvaru (8 číslic), '' když IČO není. */
    public static function ico(string $ico): string
    {
        return CompanyIdNormalizer::ic($ico) ?? '';
    }

    /** DIČ, jen když má tvar DIČ (kód státu a aspoň jedna číslice), jinak ''. */
    public static function vatId(string $dic): string
    {
        $clean = CompanyIdNormalizer::dic($dic) ?? '';
        return preg_match(self::VAT_ID_SHAPE, $clean) === 1 ? $clean : '';
    }

    /** Klíč partnera z dokladu v mapě převodu: podle IČO, jinak podle názvu. */
    public static function documentKey(string $ico, string $name): string
    {
        return $ico !== '' ? 'ico:' . $ico : 'name:' . mb_strtolower($name);
    }

    /**
     * Existující kontakty firmy podle IČO (kanonický tvar → nejstarší nearchivovaný).
     *
     * @return array<string,int>
     */
    public function clientsByIco(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT id, ic FROM clients WHERE supplier_id = ? AND ic IS NOT NULL AND ic <> '' AND archived_at IS NULL ORDER BY id");
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ico = self::ico((string) $row['ic']);
            if ($ico !== '') {
                $out[$ico] ??= (int) $row['id'];
            }
        }
        return $out;
    }

    /**
     * Nejstarší nearchivovaný kontakt firmy s tímto IČO v kanonickém tvaru - i když je
     * u kontaktu uložené s mezerami nebo bez vodicí nuly.
     *
     * @return array{id:int,dic:string}|null
     */
    public function clientByIco(int $supplierId, string $ico): ?array
    {
        $ico = self::ico($ico);
        if ($ico === '') {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, ic, dic FROM clients
              WHERE supplier_id = ? AND ic IS NOT NULL AND archived_at IS NULL
                AND TRIM(LEADING '0' FROM REGEXP_REPLACE(ic, '[^0-9]', '')) = ?
           ORDER BY id"
        );
        $stmt->execute([$supplierId, ltrim($ico, '0')]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (self::ico((string) $row['ic']) === $ico) {
                return ['id' => (int) $row['id'], 'dic' => (string) ($row['dic'] ?? '')];
            }
        }
        return null;
    }

    /** Nejstarší nearchivovaný kontakt firmy s přesně tímto názvem. */
    public function clientByName(int $supplierId, string $name): ?int
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM clients WHERE supplier_id = ? AND company_name = ? AND archived_at IS NULL ORDER BY id LIMIT 1');
        $stmt->execute([$supplierId, $name]);
        $found = $stmt->fetchColumn();
        return $found === false ? null : (int) $found;
    }

    /**
     * Nejstarší nearchivovaný kontakt firmy s tímto DIČ (porovnání bez mezer a interpunkce,
     * bez rozdílu velikosti písmen). Páruje se, až když nesedí IČO: zahraniční partner z EU
     * IČO nemá a cizí program ho u dokladu i karty vede jen s DIČ. Vede-li DIČ víc kontaktů
     * (přejmenovaná firma, dvě karty téhož partnera), přednost má kontakt s přesně tímto
     * názvem, jako by se párovalo podle názvu.
     *
     * Kontakt s jiným IČO, než nese partner, se nepáruje. Partner bez IČO se nepáruje, když
     * DIČ vedou kontakty s různými IČO - DIČ pak nerozliší, o koho jde. DIČ české skupiny
     * DPH (CZ699…) sdílí všichni členové skupiny, podle něj se nepáruje nikdy.
     */
    public function clientByVatId(int $supplierId, string $dic, string $ico = '', string $name = ''): ?int
    {
        $dic = self::vatId($dic);
        if ($dic === '' || preg_match(self::CZ_VAT_GROUP, $dic) === 1) {
            return null;
        }
        $ico = self::ico($ico);
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, ic, company_name = ? AS same_name FROM clients
              WHERE supplier_id = ? AND dic IS NOT NULL AND dic <> '' AND archived_at IS NULL
                AND UPPER(REGEXP_REPLACE(dic, '[^0-9A-Za-z]', '')) = ?
           ORDER BY id"
        );
        $stmt->execute([$name, $supplierId, $dic]);
        $found = null;
        $sameName = null;
        $icos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rowIco = self::ico((string) ($row['ic'] ?? ''));
            if ($ico !== '' && $rowIco !== '' && $rowIco !== $ico) {
                continue;
            }
            $found ??= (int) $row['id'];
            if ($name !== '' && (int) $row['same_name'] === 1) {
                $sameName ??= (int) $row['id'];
            }
            if ($rowIco !== '') {
                $icos[$rowIco] = true;
            }
        }
        return count($icos) > 1 ? null : ($sameName ?? $found);
    }

    /**
     * Druhý záznam téhož partnera (stejné IČO): kontakt už existuje, doplní se jen údaje,
     * které na něm chybějí (DIČ, adresa, e-mail, telefon). Nic se nepřepisuje.
     *
     * @param array{dic:string,street:string,city:string,zip:string,email:string,phone:string} $s
     */
    public function fillMissing(int $supplierId, int $clientId, array $s): void
    {
        $dic = self::vatId($s['dic']);
        $zip = str_replace(' ', '', $s['zip']);
        // „Má DIČ → plátce" platí jen pro české DIČ: zahraniční partner s DIČ z EU plátcem
        // DPH v ČR není (issue #94).
        $czVatPayer = str_starts_with($dic, 'CZ');
        $this->db->pdo()->prepare(
            "UPDATE clients SET
                dic = COALESCE(NULLIF(dic, ''), ?),
                is_vat_payer = IF(? IS NOT NULL, 1, is_vat_payer),
                street = IF(street IS NULL OR street IN ('', '-'), COALESCE(?, street), street),
                city = IF(city IS NULL OR city IN ('', '-'), COALESCE(?, city), city),
                zip = IF(zip IS NULL OR zip IN ('', '-'), COALESCE(?, zip), zip),
                main_email = COALESCE(NULLIF(main_email, ''), ?),
                phone = COALESCE(NULLIF(phone, ''), ?)
              WHERE id = ? AND supplier_id = ?"
        )->execute([
            $dic !== '' ? mb_substr($dic, 0, 20) : null,
            $czVatPayer ? $dic : null,
            $s['street'] !== '' ? mb_substr($s['street'], 0, 190) : null,
            $s['city'] !== '' ? mb_substr($s['city'], 0, 120) : null,
            $zip !== '' ? mb_substr($zip, 0, 10) : null,
            $s['email'] !== '' ? mb_substr($s['email'], 0, 190) : null,
            $s['phone'] !== '' ? mb_substr($s['phone'], 0, 40) : null,
            $clientId,
            $supplierId,
        ]);
    }

    /**
     * Nový kontakt ze zdrojového adresáře; volající rozhoduje o ověřené zemi a DPH.
     * @param array{name:string,ico:string,dic:string,street:string,city:string,zip:string,email:string,phone:string,
     *     country_id:int,currency_id:int,is_vat_payer:bool,note:string} $client
     */
    public function insertImportedClient(int $supplierId, array $client): int
    {
        $this->db->pdo()->prepare('INSERT INTO clients
            (supplier_id, company_name, ic, dic, street, city, zip, country_id, main_email, phone,
             currency_default_id, is_customer, is_vendor, is_vat_payer, note, auto_send_reminders)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, ?, ?, 0)')->execute([
            $supplierId, mb_substr($client['name'], 0, 190), $client['ico'] !== '' ? $client['ico'] : null,
            self::vatId($client['dic']) ?: null,
            mb_substr($client['street'], 0, 190), mb_substr($client['city'], 0, 120),
            mb_substr($client['zip'], 0, 10), $client['country_id'],
            mb_substr($client['email'], 0, 190) ?: null, mb_substr($client['phone'], 0, 40) ?: null,
            $client['currency_id'], $client['is_vat_payer'] ? 1 : 0, $client['note'],
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }
}
