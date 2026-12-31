<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Regzel;

final class RegzelSchemaCatalog
{
    /**
     * Poslední den, kdy ČSSZ přijímá REGZELDOPL. Služba sloužila jen k jednorázovému
     * doplnění údajů podle přechodných ustanovení zákona č. 323/2025 Sb. a od 1. 1. 2027
     * ji ČSSZ ukončuje: podání odmítne „ihned na příjmu, a to žádným z dostupných
     * způsobů podání". Změny a doplnění údajů zaměstnavatele jdou od té doby jen přes
     * ZREZAM (datová schránka nebo ePortál ČSSZ). Zdroj: aktualita ČSSZ z 27. 11. 2026
     * https://www.cssz.gov.cz/web/cz/-/ukonceni-sluzby-registrace-zamestnavatele-doplnujici-podani-regzeldop-1
     */
    public const SUPPLEMENTAL_LAST_ACCEPTED_DAY = '2026-12-31';

    /**
     * Rozhoduje den podání v Praze, ne vykazované období: REGZELDOPL období nemá
     * a ČSSZ odmítá podle data příjmu.
     */
    public static function assertSupplementalAcceptedOn(\DateTimeInterface $moment): void
    {
        if (!self::acceptsSupplementalOn($moment)) {
            throw new RegzelValidationException(
                'regzel_supplemental_discontinued',
                'ČSSZ od 1. 1. 2027 doplňující podání REGZELDOPL nepřijímá. Doplnění a změny'
                . ' údajů zaměstnavatele podejte jako ZREZAM přes datovou schránku nebo ePortál ČSSZ.',
            );
        }
    }

    public static function acceptsSupplementalOn(\DateTimeInterface $moment): bool
    {
        $day = \DateTimeImmutable::createFromInterface($moment)
            ->setTimezone(new \DateTimeZone('Europe/Prague'))
            ->format('Y-m-d');
        return $day <= self::SUPPLEMENTAL_LAST_ACCEPTED_DAY;
    }

    private const ENTRY_SHA256 =
        '566a124a708492d783a75296eb37a4f76a49ccc5d0aa7d5119a0fa02eee6eedf';
    private const BASE_TYPES_SHA256 =
        '0ed12320dc9f9230fb60182ac0389dd10b2b76ea5e2aaacf3f71715cbfa82e58';

    /**
     * @return array{
     *   document_type:string,interaction:string,xsd_version:string,
     *   namespace:string,path:string
     * }
     */
    public function schemaFor(string $interaction): array
    {
        if ($interaction !== 'supplemental_information') {
            throw new RegzelValidationException(
                'regzel_schema_unavailable',
                'Lokální oficiální balíček neobsahuje XSD požadované REGZEL interakce.',
            );
        }

        $directory = dirname(__DIR__, 5)
            . '/xsd/jmhz/regzeldopl-1.2';
        $path = $directory . '/REGZELDOPL25.xsd';
        $baseTypes = $directory . '/baseTypes2.xsd';
        foreach ([
            $path => self::ENTRY_SHA256,
            $baseTypes => self::BASE_TYPES_SHA256,
        ] as $file => $expectedHash) {
            $actualHash = is_file($file)
                ? hash_file('sha256', $file)
                : false;
            if ($actualHash === false
                || !hash_equals($expectedHash, $actualHash)
            ) {
                throw new RegzelValidationException(
                    'regzel_schema_integrity_failed',
                    'Předepsaný lokální REGZEL XSD balíček chybí nebo má jiný otisk.',
                );
            }
        }

        return [
            'document_type' => 'REGZELDOPL25',
            'interaction' => $interaction,
            'xsd_version' => RegzelPayloadSnapshot::XSD_VERSION,
            'namespace' => 'http://schemas.cssz.cz/REGZELDOPL/2025',
            'path' => $path,
        ];
    }
}
