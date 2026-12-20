<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Ročník → datová věta ČSSZ „Přehled o příjmech a výdajích OSVČ" (jediné místo pravidla).
 *
 * ČSSZ vydává pro každý ročník přehledu novou datovou větu OSVC{YY} s vlastním
 * jmenným prostorem a XSD (https://www.cssz.gov.cz/definice-e-podani-osvc). Z téhle
 * tabulky čtou {@see CsszPrehledXmlBuilder} (namespace a pravidla ročníku),
 * {@see TaxReturnService} (form_code archivu), {@see \MyInvoice\Service\Validation\XmlSchemaValidator}
 * (XSD soubor), {@see \MyInvoice\Service\Submission\SubmissionArtifactValidator}
 * a {@see \MyInvoice\Service\Submission\AgendaReceiptCapability} (agenda = form_code velkými
 * písmeny). Nový ročník = nový řádek tady + XSD v `api/xsd/`.
 *
 * Pravidla ročníku:
 *  - `prizn_required`: OSVC26 má element `prizn` i `prizn/pov` (ř. 39 „Povinnost podávat
 *    daňové přiznání") povinný (OSVC26.xsd, DV_OSVC26 str. 18); OSVC25 je měl nepovinné.
 *  - `non_filer_meldat`: DV_OSVC26 str. 19, `prizn.meldat`: je-li v ř. 39 „N", dodá se
 *    do datové věty vždy datum 2. 8. 2027 (Zadání pro programátory OSVC26, str. 1).
 */
final class CsszPrehledForm
{
    /**
     * @var array<int, array{form_code:string, namespace:string, xsd:string, prizn_required:bool, non_filer_meldat:?string}>
     */
    private const FORMS = [
        2025 => [
            'form_code' => 'osvc25',
            'namespace' => 'http://schemas.cssz.cz/OSVC2025',
            'xsd' => 'osvc25.xsd',
            'prizn_required' => false,
            'non_filer_meldat' => null,
        ],
        2026 => [
            'form_code' => 'osvc26',
            'namespace' => 'http://schemas.cssz.cz/OSVC2026',
            'xsd' => 'osvc26.xsd',
            'prizn_required' => true,
            'non_filer_meldat' => '2027-08-02',
        ],
    ];

    /** form_code → XSD v `api/xsd/` (pro {@see \MyInvoice\Service\Validation\XmlSchemaValidator}). */
    public const SCHEMA_FILES = [
        'osvc25' => 'osvc25.xsd',
        'osvc26' => 'osvc26.xsd',
    ];

    /** Kód agendy (form_code velkými písmeny) → form_code. */
    public const AGENDA_SCHEMAS = [
        'OSVC25' => 'osvc25',
        'OSVC26' => 'osvc26',
    ];

    public static function supportsYear(int $year): bool
    {
        return isset(self::FORMS[$year]);
    }

    /**
     * @return array{form_code:string, namespace:string, xsd:string, prizn_required:bool, non_filer_meldat:?string}
     */
    public static function forYear(int $year): array
    {
        if (!self::supportsYear($year)) {
            throw new TaxReturnException(
                'cssz_xml_year_unsupported',
                sprintf('XML přehledu pro ČSSZ za rok %d není v MyÚčtu dostupné. Použijte formulář pro příslušný rok na ePortálu ČSSZ.', $year),
            );
        }
        return self::FORMS[$year];
    }

    public static function formCode(int $year): string
    {
        return self::forYear($year)['form_code'];
    }

    /** @return list<int> */
    public static function supportedYears(): array
    {
        return array_keys(self::FORMS);
    }

    /** @return list<string> kódy agend ČSSZ přehledu (OSVC25, OSVC26, …) */
    public static function agendaCodes(): array
    {
        return array_keys(self::AGENDA_SCHEMAS);
    }
}
