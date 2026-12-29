<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Security;

/**
 * Proč se citlivý mzdový údaj dešifruje (W1/P-03).
 *
 * `PayrollSensitiveData::reveal()` sám o sobě nekontroluje práva ani nezapisuje
 * do auditu — je to kryptografická primitiva, ne autorizační brána. Dokud byl
 * důvod volání nezapsaný, nešlo z kódu poznat, které z desítek volání odhaluje
 * rodné číslo do zákonného dokumentu a které do náhledu v UI. Účel je proto
 * POVINNÝ parametr: nové volání nemůže vzniknout bez toho, aby autor prohlásil,
 * do čeho odhalený údaj poteče, a stopa je dohledatelná grepem přes enum.
 *
 * Rozdělení podle toho, čím je odhalení ospravedlněné:
 *
 *  - ZÁKONNÁ NÁLEŽITOST DOKUMENTU NEBO PODÁNÍ — rodné číslo v dokumentu být
 *    MUSÍ (mzdový list dle § 38j ZDP, potvrzení o zdanitelných příjmech, roční
 *    zúčtování, registrační podání na ČSSZ). Maskovat tady nelze, dokument by
 *    přestal být použitelný;
 *  - PLATEBNÍ STYK — dešifruje se číslo účtu instituce nebo příjemce, aby šel
 *    sestavit platební příkaz. Rodné číslo tudy neteče;
 *  - VÝSLOVNÉ ODHALENÍ NA ŽÁDOST UŽIVATELE — jediná cesta, která si vynucuje
 *    právo `payroll.person.read_sensitive`, textový důvod a zápis do auditu;
 *    viz {@see PayrollPersonSensitiveRevealService}.
 */
enum PayrollRevealPurpose: string
{
    /** Roční mzdový list § 38j ZDP — rodné číslo je náležitostí dokumentu. */
    case DOCUMENT_PAYROLL_SHEET = 'document:payroll_sheet';

    /** Potvrzení o zdanitelných příjmech ze závislé činnosti (a vyživované děti). */
    case DOCUMENT_ANNUAL_TAX_CERTIFICATE = 'document:annual_tax_certificate';

    case DOCUMENT_TAXPAYER_DECLARATION = 'document:taxpayer_declaration';

    /** Výpočet ročního zúčtování záloh a daňového zvýhodnění. */
    case DOCUMENT_ANNUAL_SETTLEMENT = 'document:annual_settlement';

    /**
     * Stejnopis evidenčního listu důchodového pojištění (§ 38 odst. 4 a 5
     * zákona č. 582/1991 Sb. ve znění do 31. 12. 2025) — rodné číslo občana
     * je náležitostí stejnopisu.
     */
    case DOCUMENT_PENSION_RECORD_COPY = 'document:pension_record_copy';

    /** Registrační a evidenční podání na ČSSZ (PREZEC/REGZEC, evidence ECP/VCP, A1). */
    case SUBMISSION_CSSZ_REGISTRATION = 'submission:cssz_registration';

    /**
     * Oznámení o dávce nemocenského pojištění NEMPRI (§ 97 zákona
     * č. 187/2006 Sb.) — rodné číslo dítěte nebo ošetřované osoby je náležitostí
     * žádosti o dávku a výplatní účet zaměstnance náležitostí údajů o způsobu
     * výplaty mzdy.
     */
    case SUBMISSION_CSSZ_SICKNESS = 'submission:cssz_sickness';

    /**
     * Měsíční hlášení JMHZ — rodné číslo vyživovaného dítěte (10438) v bloku
     * měsíčního daňového zvýhodnění. Podle něj ČSSZ a správce daně párují dítě
     * mezi poplatníky; uvádějí ho všechny ostatní mzdové programy. Odhalený údaj
     * jde jen do šifrovaného snímku přípravy hlášení.
     */
    case SUBMISSION_CSSZ_MONTHLY_REPORT = 'submission:cssz_monthly_report';

    /** Hromadné oznámení zaměstnavatele zdravotní pojišťovně (§ 10 zákona č. 48/1997 Sb.) — číslo pojištěnce je náležitostí věty `zmenaZamestance`. */
    case SUBMISSION_HEALTH_BULK_NOTIFICATION = 'submission:health_bulk_notification';

    /** Bankovní účet instituce (zdravotní pojišťovna, FÚ, OSSZ) pro platební příkaz. */
    case PAYMENT_INSTITUTION_ACCOUNT = 'payment:institution_account';

    /** Bankovní účet příjemce zákonného odvodu nebo srážky při materializaci závazku. */
    case PAYMENT_LIABILITY_ACCOUNT = 'payment:liability_account';

    /** Bankovní účty v hromadném platebním příkazu (výplaty a odvody). */
    case PAYMENT_BATCH = 'payment:batch';

    /** Odhalení na výslovnou žádost uživatele — s právem, důvodem a auditní stopou. */
    case PERSON_SENSITIVE_REVEAL = 'security:person_sensitive_reveal';

    /**
     * E-mailová adresa zaměstnance pro odeslání zabezpečeného odkazu na jeho
     * vlastní mzdový dokument. Odhaluje se výhradně uvnitř workeru rozesílky,
     * v okamžiku sestavení zprávy, a plaintext nikam neputuje — do fronty ani do
     * logu se ukládá jen otisk a maskovaná podoba.
     */
    case DOCUMENT_SECURE_DELIVERY = 'document:secure_delivery';

    /**
     * Pseudonymizace kopie databáze pro testovací instanci
     * (`api/bin/anonymize-clone.php`). Odhalená hodnota se okamžitě nahradí
     * pseudonymem a znovu zapečetí; ven z procesu neteče.
     */
    case ANONYMIZATION = 'security:anonymization';

    /**
     * Nová verze záznamu (nárok nahrazený kvůli zmrazené mzdové revizi) přebírá
     * šifrovaný údaj předchozí verze. Šifra je vázaná na řádek, proto se údaj
     * odhalí a hned zapečetí pro nový řádek; ven z procesu neteče.
     */
    case RESEAL_NEW_VERSION = 'storage:reseal_new_version';

    /**
     * Přiznání k dani z příjmů fyzických osob (DPFDP7, § 35ba a § 35c ZDP) —
     * rodné číslo vyživovaného dítěte (VetaA `vyzdite_r_cislo`) a manžela nebo
     * manželky (VetaD `manz_r_cislo`) je náležitostí podání. Odhalený údaj jde
     * jen do sestavovaného XML, do JSON odpovědí ani do uloženého výpočtu ne.
     */
    case SUBMISSION_INCOME_TAX_RETURN = 'submission:income_tax_return';

    /**
     * Odhalení rodných čísel z daňového profilu na výslovnou žádost uživatele
     * (session, právo zápisu do daní, textový důvod a auditní stopa).
     */
    case TAX_FAMILY_REVEAL = 'security:tax_family_reveal';

    /**
     * Ověření převodu dřív otevřeně uložené hodnoty do šifrované podoby: zapečetěná
     * hodnota se hned zkusmo dešifruje a otevřená se smaže, jen když se shoduje.
     */
    case MIGRATION_VERIFY = 'storage:migration_verify';

    /**
     * Obnova firmy z Kompletního exportu do jiné firmy nebo instalace: šifra je vázaná
     * na firmu a řádek zdroje (a klíč zdrojové instalace), proto se údaj odhalí a hned
     * zapečetí pro cílový řádek; ven z procesu neteče.
     */
    case RESTORE_RESEAL = 'storage:restore_reseal';

    /**
     * Je odhalení zákonnou náležitostí dokumentu nebo podání?
     *
     * Rozlišení je tu proto, aby budoucí auditní zápis uměl oddělit systémový
     * průchod (bez interaktivního důvodu od uživatele) od odhalení na žádost.
     */
    public function isStatutoryOutput(): bool
    {
        return match ($this) {
            self::DOCUMENT_PAYROLL_SHEET,
            self::DOCUMENT_ANNUAL_TAX_CERTIFICATE,
            self::DOCUMENT_TAXPAYER_DECLARATION,
            self::DOCUMENT_ANNUAL_SETTLEMENT,
            self::DOCUMENT_PENSION_RECORD_COPY,
            self::SUBMISSION_CSSZ_REGISTRATION,
            self::SUBMISSION_CSSZ_SICKNESS,
            self::SUBMISSION_CSSZ_MONTHLY_REPORT,
            self::SUBMISSION_HEALTH_BULK_NOTIFICATION,
            self::SUBMISSION_INCOME_TAX_RETURN => true,
            default => false,
        };
    }
}
