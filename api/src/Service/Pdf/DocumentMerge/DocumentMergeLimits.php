<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/**
 * Stropy sloučeného PDF. Nedostatek paměti ve workeru nejde zachytit, proto se rozhoduje předem.
 *
 * Skládání drží celý výstup dílu v paměti. Cena souboru je odhad v bajtech: velikost, strany a objekty.
 * Špička procesu je asi 18 MB + 1,25 × cena, díl se 100 MB tak potřebuje kolem 140 MB z obvyklých 512 MB.
 */
final readonly class DocumentMergeLimits
{
    /** Cena, po které začne další díl. */
    public const PART_COST = 100 * 1024 * 1024;
    /** Strany, po kterých začne další díl; delší soubor dostane vlastní. */
    public const PART_PAGES = 1000;
    /** Zdrojové soubory jednoho dílu: každý zůstává do zápisu otevřený. */
    public const PART_FILES = 300;
    /** Nejdražší soubor, který se ještě kopíruje; nad cenu dílu má vlastní díl. */
    public const FILE_COST = 200 * 1024 * 1024;
    /** Větší obrázek se nedekóduje v paměti PHP. */
    public const IMAGE_PIXELS = 50_000_000;
    /** Převod nebo dešifrování jednoho souboru a všech souborů balíčku dohromady (s). */
    public const CONVERT_FILE_SECONDS = 30;
    public const CONVERT_TOTAL_SECONDS = 300;
    /** Převod jednoho skenu: vícestránkový TIFF potřebuje asi půl sekundy na stranu. */
    public const SCAN_FILE_SECONDS = 120;

    public const PAGE_COST = 20 * 1024;
    public const OBJECT_COST = 1024;

    /** Obsah stran z víc proudů, který se u celého souboru ještě spojí v paměti. */
    public const JOIN_BYTES = 16 * 1024 * 1024;
    /** Kolik dat se smí při kontrole souboru rozbalit; malý soubor jich může mít neomezeně. */
    public const INFLATED_BYTES = 1024 * 1024 * 1024;
    /** Obsah v jiné než běžné kompresi se nad tuto velikost nerozbaluje, jen kopíruje. */
    public const OTHER_FILTER_BYTES = 16 * 1024 * 1024;
    /** Rozbalený object stream; při nedostatku paměti nejvýš čtvrtina volné. */
    public const OBJECT_STREAM_BYTES = 64 * 1024 * 1024;
    /** Části tabulky odkazů: každé uložení změn přidá jednu. */
    public const XREF_SECTIONS = 1000;
    /** Tabulku s víc částmi nebo řádky čte FPDI pomalu nebo celou do paměti; dostane přepsanou kopii. */
    public const PLAIN_XREF_SECTIONS = 200;
    public const PLAIN_XREF_ROWS = 50_000;

    /** Údaje z polí a poznámek všech souborů balíčku; drží se v paměti, dokud se nesloží poslední díl. */
    public const TEXT_BYTES = 32 * 1024 * 1024;

    /** Paměť, která musí zůstat volná nad odhadem skládání. */
    private const MEMORY_RESERVE = 64 * 1024 * 1024;
    /** Paměť na jednotku ceny, s rezervou nad naměřených 1,25. */
    private const MEMORY_PER_COST = 1.6;
    /** Pod touto cenou dílu nemá skládání smysl. */
    private const MIN_COST = 5 * 1024 * 1024;

    public function __construct(
        public int $partCost = self::PART_COST,
        public int $partPages = self::PART_PAGES,
        public int $partFiles = self::PART_FILES,
        public int $fileCost = self::FILE_COST,
        public int $imagePixels = self::IMAGE_PIXELS,
        public float $convertFileSeconds = self::CONVERT_FILE_SECONDS,
        public float $convertTotalSeconds = self::CONVERT_TOTAL_SECONDS,
        public float $scanFileSeconds = self::SCAN_FILE_SECONDS,
    ) {}

    /**
     * Stropy zmenšené na volnou paměť; null = nevejde se ani malý díl.
     *
     * @param ?int $free volná paměť v bajtech, null = bez omezení
     */
    public function within(?int $free): ?self
    {
        if ($free === null) {
            return $this;
        }
        $fits = (int) (($free - self::MEMORY_RESERVE) / self::MEMORY_PER_COST);
        return $fits < self::MIN_COST ? null : new self(min($this->partCost, $fits), $this->partPages, $this->partFiles,
            min($this->fileCost, $fits), $this->imagePixels, $this->convertFileSeconds, $this->convertTotalSeconds, $this->scanFileSeconds);
    }

    /** Nejvíc objektů (i řádků tabulky odkazů a kreslených anotací) jednoho souboru. */
    public function maxObjects(): int
    {
        return intdiv($this->fileCost, self::OBJECT_COST);
    }

    /** Volná paměť do memory_limit; null = bez omezení. */
    public static function freeMemory(): ?int
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        return $limit <= 0 ? null : max(0, $limit - memory_get_usage(true));
    }
}
