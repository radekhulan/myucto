<?php

declare(strict_types=1);

namespace MyInvoice\Service\Xml;

/**
 * Jediné bezpečné načtení nedůvěryhodného XML do DOM.
 *
 * Proč nestačí `loadXML()` s kontrolou DOCTYPE regexem nad surovými bajty:
 *
 *   1. DOCTYPE v UTF-16 (mezi znaky nulové bajty) regex nevidí, libxml ho
 *      přesto načte. Rozhoduje proto uzel DOCTYPE, jak ho vidí parser
 *      (XMLReader), a po načtení ještě `$dom->doctype`.
 *   2. Velikost vstupu neříká nic o ceně DOM stromu. Plochý dokument `<a/>x…`
 *      má jeden uzel na pár bajtů a libxml2 na každý alokuje ~100+ B mimo
 *      `memory_limit` PHP. 20 MiB takového XML tak stojí přes 1 GB nativní
 *      paměti. Počet uzlů se proto spočítá proudově (XMLReader drží jen
 *      aktuální uzel) DŘÍV, než se postaví strom, a nad strop se nestaví vůbec.
 *
 *   3. libxml2 do 2.13 odmítne textový uzel nad 10 MB (příloha PDF v base64
 *      uvnitř přiznání) bez LIBXML_PARSEHUGE. Volba ale vypíná i ochranu proti
 *      entitám, proto se začátek dokumentu nejdřív projde bez ní, dokud není
 *      jisté, že DOCTYPE chybí.
 *
 * Bílé mezery mezi elementy se do stromu nenačítají (LIBXML_NOBLANKS), a proto
 * se ani nepočítají. UTF-8 BOM i deklarované kódování řeší libxml jako dřív.
 */
final class SafeXmlLoader
{
    /**
     * Výchozí strop uzlů (elementy, atributy, text). Legitimní 20 MiB ISDOC
     * (~35 tisíc řádků) má ~850 tisíc uzlů a DOM kolem 200 MB; libxml2 stojí
     * ~130 B na uzel, takže strop drží nejhorší případ zhruba tam, místo GB.
     */
    public const DEFAULT_MAX_NODES = 1_500_000;

    /** Strop vlastních podání a odpovědí úřadů: přiznání s 10 MiB PDF má v base64 14 MB. */
    public const SUBMISSION_MAX_BYTES = 32 * 1024 * 1024;

    /** Bez stropu hloubky by LIBXML_PARSEHUGE pustil libovolně hluboké zanoření. */
    private const MAX_DEPTH = 256;

    /**
     * Strop délky jedné otevírací značky. libxml 2.9 porovnává atributy každý s každým, takže
     * element s desítkami tisíc atributů zdrží už samotný průchod na sekundy až minuty.
     */
    private const MAX_TAG_BYTES = 131_070;

    /** Načte uložené nebo přijaté podání; nečitelné, příliš velké nebo s DOCTYPE vrátí null. */
    public static function tryLoad(string $xml, int $maxBytes = self::SUBMISSION_MAX_BYTES): ?\DOMDocument
    {
        try {
            return self::load($xml, $maxBytes);
        } catch (UnsafeXmlException) {
            return null;
        }
    }

    /**
     * @param int $maxBytes Strop velikosti vstupu podle formátu.
     * @param int $options  Další LIBXML_* volby (NONET, PARSEHUGE a COMPACT jsou vždy).
     * @param bool $keepBlanks Ponechat mezery mezi elementy (validace přesného znění proti XSD).
     * @throws UnsafeXmlException
     */
    public static function load(
        string $xml,
        int $maxBytes,
        int $options = 0,
        int $maxNodes = self::DEFAULT_MAX_NODES,
        bool $keepBlanks = false,
    ): \DOMDocument {
        if (strlen($xml) > $maxBytes) {
            throw new UnsafeXmlException(UnsafeXmlException::TOO_LARGE, 'XML je příliš velké.');
        }
        if (trim($xml) === '') {
            throw new UnsafeXmlException(UnsafeXmlException::INVALID, 'XML je prázdné.');
        }

        self::rejectLongTag($xml);

        $options |= LIBXML_NONET | LIBXML_COMPACT | ($keepBlanks ? 0 : LIBXML_NOBLANKS);
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            self::rejectDoctype($xml, $options);
            self::scan($xml, $maxNodes, $options | LIBXML_PARSEHUGE);

            $dom = new \DOMDocument();
            $dom->preserveWhiteSpace = $keepBlanks;
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $loaded = $dom->loadXML($xml, $options | LIBXML_PARSEHUGE);
            if (!$loaded || $dom->documentElement === null) {
                throw self::invalid();
            }
            // Pojistka nad tím, co parser opravdu načetl (stejná kontrola jako při průchodu).
            if ($dom->doctype !== null) {
                throw new UnsafeXmlException(UnsafeXmlException::DOCTYPE, 'XML obsahuje DOCTYPE, což není povoleno.');
            }
            return $dom;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function rejectLongTag(string $xml): void
    {
        $offset = 0;
        while (preg_match('/<[^<!?][^<]{65535}[^<]{65534}/', $xml, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            // Konec značky je první `>` mimo uvozovky; dlouhý text za ní vadit nemá.
            $start = $position = $match[0][1];
            $end = $start + self::MAX_TAG_BYTES;
            do {
                $position += strcspn($xml, '>"\'', $position);
                $char = $xml[$position] ?? '>';
                if ($char !== '>') {
                    $position = (strpos($xml, $char, $position + 1) ?: strlen($xml)) + 1;
                }
            } while ($char !== '>' && $position < $end);
            if ($position >= $end) {
                throw new UnsafeXmlException(UnsafeXmlException::TOO_MANY_NODES, 'XML má příliš dlouhou značku na bezpečné zpracování.');
            }
            $offset = $start + 1;
        }
    }

    /** Projde začátek po kořenový element s limity libxml; DTD se tak nikdy nečte s PARSEHUGE. */
    private static function rejectDoctype(string $xml, int $options): void
    {
        $reader = self::reader($xml, $options);
        try {
            while (@$reader->read()) {
                if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                    throw new UnsafeXmlException(UnsafeXmlException::DOCTYPE, 'XML obsahuje DOCTYPE, což není povoleno.');
                }
                if ($reader->nodeType === \XMLReader::ELEMENT) {
                    return;
                }
            }
            throw self::invalid();
        } finally {
            $reader->close();
        }
    }

    /**
     * Proudový průchod bez stavby stromu: odmítne dokument s víc uzly, než unese strop.
     * XMLReader hlásí konec i chybu stejně (false), rozliší je až chyby libxml. Bez toho
     * by část dokumentu za chybou zůstala nespočítaná.
     */
    private static function scan(string $xml, int $maxNodes, int $options): void
    {
        $reader = self::reader($xml, $options);
        try {
            $nodes = 0;
            while (@$reader->read()) {
                $type = $reader->nodeType;
                // Ignorovatelné mezery DOM s LIBXML_NOBLANKS zahodí; ty pod
                // xml:space="preserve" (SIGNIFICANT_WHITESPACE) ale zůstanou, počítají se.
                if ($type === \XMLReader::END_ELEMENT
                    || ($type === \XMLReader::WHITESPACE && ($options & LIBXML_NOBLANKS) !== 0)) {
                    continue;
                }
                $nodes++;
                if ($type === \XMLReader::ELEMENT) {
                    $nodes += $reader->attributeCount;
                }
                if ($nodes > $maxNodes) {
                    throw new UnsafeXmlException(
                        UnsafeXmlException::TOO_MANY_NODES,
                        'XML má příliš mnoho uzlů na bezpečné zpracování.',
                    );
                }
                if ($reader->depth > self::MAX_DEPTH) {
                    throw new UnsafeXmlException(UnsafeXmlException::TOO_MANY_NODES, 'XML má příliš hluboké zanoření.');
                }
            }
            foreach (libxml_get_errors() as $error) {
                if ($error->level === LIBXML_ERR_FATAL) {
                    throw self::invalid();
                }
            }
            libxml_clear_errors();
        } finally {
            $reader->close();
        }
    }

    private static function reader(string $xml, int $options): \XMLReader
    {
        $reader = new \XMLReader();
        if (!$reader->XML($xml, null, $options)) {
            throw self::invalid();
        }
        return $reader;
    }

    private static function invalid(): UnsafeXmlException
    {
        $error = libxml_get_errors()[0] ?? null;
        return new UnsafeXmlException(
            UnsafeXmlException::INVALID,
            'XML není platný dokument.',
            $error === null ? '' : trim($error->message),
            $error === null ? 0 : $error->line,
        );
    }
}
