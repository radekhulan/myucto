<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

/**
 * Chyba daňového posouzení. `field` je pole řádku nebo tečková cesta pole v rozhodnutí řádku (např. `facts.receipt.regime`,
 * `activity_kind_id`), které chybu způsobilo, `sourceId` řádek podkladu, jehož rozhodnutí pravidla odmítla; editor podle nich
 * ukáže chybu u pole a plocha označí řádek. Obojí je volitelné (chyba bez řádku patří k celému posouzení).
 */
final class NonprofitTaxAssessmentException extends \RuntimeException
{
    /** Aktuální podklady se zjištěním; stejný text hlásí posouzení J6 i výpočet DPPO 504. */
    public const MSG_SOURCES_INCOMPLETE = 'Některé účetní řádky nejdou použít pro daňové posouzení: jejich členění je neúplné, chybné nebo nedoložené, nebo je zápis nejednoznačný. Které to jsou a jak je opravit, ukáže Zjištění podkladů v daňovém posouzení období.';

    /** Zjištění v neměnném podkladu konceptu: aktuální podklady už mohou být opravené, koncept se musí obnovit vždy. */
    public const MSG_DRAFT_SOURCES_INCOMPLETE = 'Podklady zachycené v konceptu obsahují řádky, které nejdou použít pro daňové posouzení: jejich členění je neúplné, chybné nebo nedoložené, nebo je zápis nejednoznačný. Opravte je podle části Zjištění podkladů a koncept obnovte. Pokud už podklady žádná zjištění nemají, stačí koncept obnovit.';

    /** Řádky fondu ve starší cestě posouzení: členění jim nechybí, tato cesta je jen neumí posoudit. */
    public const MSG_FUND_REQUIRES_PAGED = 'Účetní podklady obsahují řádky fondu (účet 911), které toto posouzení nezná. Posuďte období v daňovém posouzení po řádcích.';

    public const MSG_OVERLAP_COST = 'Uznatelné části čerpání jednotlivých zdrojů dohromady převyšují uznatelnou část nákladu. V záložce Použití prostředků je snižte, nejdřív u daru, o kterém rozhoduje až roční test činnosti. Nejde-li část u zdroje dál snížit, nebo je-li náklad uznatelný celý, snižte čerpanou částku.';

    public const MSG_OVERLAP_SHORT = 'Uznatelné části čerpání jednotlivých zdrojů jsou dohromady příliš nízké. Na náklad čerpá i modul fondů, takže by z nákladu zůstalo uznatelné víc, než kolik nezaplatily zdroje osvobozené nebo mimo předmět daně. V záložce Použití prostředků uznatelné části u těchto zdrojů zvyšte. Zdanitelný dar se do součtu nepočítá. Změna může ovlivnit i výsledek ročního testu činnosti.';

    public const MSG_CAPITAL_REVERSAL = 'Řízené storno čerpání z modulu fondů musí mít stejný právní titul, daňové zařazení i skupinu činnosti jako čerpání, které ruší. Rušené čerpání má stejnou částku i náklad jako storno. Upravte rozhodnutí storna nebo čerpání, aby se shodovala.';

    private const MSG_CORRECTED_EXCEEDED = 'Po opravách ve fondu zůstává z hrazeného nákladu uznatelná vyšší část, než kolik z něj nezaplatily zdroje osvobozené nebo mimo předmět daně. Patří-li oprava k tomuto nákladu, zvyšte v záložce Použití prostředků uznatelnou část čerpání, nebo snižte uznatelnou část nákladu. Patří-li k jinému nákladu, přesuňte ji do fondu k němu, a nečerpáte-li na něj, do fondu jen z oprav. Týká-li se oprava bez vazby více nákladů, doplňte její vazbu na původní doklad, nebo ji v účetnictví rozdělte na řádky podle dokladů a každý doklad dejte s jeho částí opravy do vlastního fondu.';
    private const MSG_CORRECTED_OVERDRAWN = 'Na hrazené náklady ve fondu se čerpá víc, než z nich po opravách zbývá, a činnost je v ročním testu, takže by čerpání mohlo změnit její výsledek. Náklady ve fondu, na které se nečerpá, se nezapočítávají. Snižte čerpání nebo jeho uznatelnou část. Nepatří-li oprava k hrazenému nákladu, přesuňte ji do fondu nákladů jen z oprav.';
    public const MSG_CORRECTION_OTHER_ACTIVITY = 'Dobropis nebo storno patří k nákladu krytému v modulu fondů nebo přímo v zápisu, má ale jiný druh činnosti, takže s ním nemůže být ve fondu nákladů. Sjednoťte v účetnictví jejich druh činnosti. U společně alokované faktury rozdělte dobropis podle stejného klíče jako fakturu.';
    private const MSG_CORRECTION_BESIDE_CAPITAL = 'Na náklad ve stejné činnosti čerpá modul fondů, tento záporný řádek ale není v žádném fondu nákladů. Patří-li k hrazenému nákladu, dejte oba do jednoho fondu nákladů. Jinak založte fond nákladů jen ze záporných řádků téže činnosti a doložte, že na původní náklad letos nečerpáte.';
    private const MSG_EARLIER_CORRECTION = 'Oprava ve fondu patří podle vazby v účetnictví k nákladu z jiného období, ale na tento fond se letos čerpá. Snížila by letošní náklad, ke kterému nepatří. Přesuňte ji do fondu nákladů jen ze záporných řádků téže činnosti a doložte, že na původní náklad letos nečerpáte.';
    private const MSG_UNLINKED_COST = 'Vrácení zdroje nebo nákladu musí mít doloženou vazbu na původní řádek financování. Patří-li záporný řádek k nákladu, na který letos čerpáte, přidejte ho do fondu s tímto nákladem. Jinak založte fond nákladů jen ze záporných řádků téže činnosti a doložte, že na původní náklad letos nečerpáte.';

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly ?string $field = null,
        public readonly ?string $sourceId = null,
        ?\Throwable $previous = null,
        public readonly array $context = [],
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function unlinkedFundingCorrection(string $sourceId, bool $expense): self
    {
        return new self('nonprofit_tax_review_required', $expense ? self::MSG_UNLINKED_COST
            : 'Vrácení zdroje nebo nákladu musí mít doloženou vazbu na původní řádek financování. Přidejte vratku do fondu s původním řádkem.',
            sourceId: $sourceId);
    }

    /** Uznatelný zbytek hrazeného dokladu po opravách je o `$excess` vyšší, než kolik z něj nezaplatily krátící zdroje. */
    public static function correctedCostExceeded(string $sourceId, int $excess): self
    {
        return new self('nonprofit_tax_review_required', self::MSG_CORRECTED_EXCEEDED, sourceId: $sourceId, context: ['correction_excess_cents' => $excess]);
    }

    /** Čerpání v činnosti v ročním testu je o `$excess` vyšší, než kolik z hrazených nákladů po opravách zbývá. */
    public static function correctedCostOverdrawn(string $sourceId, int $excess): self
    {
        return new self('nonprofit_tax_review_required', self::MSG_CORRECTED_OVERDRAWN, sourceId: $sourceId, context: ['correction_excess_cents' => $excess]);
    }

    /** Oprava mimo fondy nákladů vedle nákladu, který krátí modul fondů. */
    public static function correctionBesideCapital(string $sourceId): self
    {
        return new self('nonprofit_tax_review_required', self::MSG_CORRECTION_BESIDE_CAPITAL, sourceId: $sourceId);
    }

    /** Oprava nákladu, na který čerpá modul fondů, v jiné činnosti: do společného fondu nákladů nejde. */
    public static function capitalCorrectionInOtherActivity(string $sourceId): self
    {
        return new self('nonprofit_tax_review_required', self::MSG_CORRECTION_OTHER_ACTIVITY, sourceId: $sourceId);
    }

    /** Oprava nákladu jiného období ve fondu, na který se čerpá. */
    public static function earlierCorrectionInFundedPool(string $sourceId): self
    {
        return new self('nonprofit_tax_review_required', self::MSG_EARLIER_CORRECTION, sourceId: $sourceId);
    }

    public static function capitalReversalMismatch(string $sourceId): self
    {
        return new self('nonprofit_tax_review_required', self::MSG_CAPITAL_REVERSAL, sourceId: $sourceId);
    }

    /** Uznatelné části čerpání krátících zdrojů dohromady převyšují uznatelnou část nákladu. `$capital` = kolik ze součtu je čerpání modulu fondů. */
    public static function fundingOverlapExceeded(string $sourceId, int $sum, int $max, int $capital): self
    {
        return new self('nonprofit_tax_facts_incomplete', self::MSG_OVERLAP_COST, field: 'deductible_funded_cents', sourceId: $sourceId,
            context: ['overlap_sum_cents' => $sum, 'overlap_max_cents' => $max] + ($capital > 0 ? ['overlap_capital_cents' => $capital] : []));
    }

    /** Uznatelné části čerpání krátících zdrojů nestačí vedle čerpání modulu fondů. `$min` = nejnižší možný součet, `$capital` = čerpání modulu fondů, které náklad krátí. */
    public static function fundingOverlapShort(string $sourceId, int $sum, int $min, int $capital): self
    {
        return new self('nonprofit_tax_facts_incomplete', self::MSG_OVERLAP_SHORT, field: 'deductible_funded_cents', sourceId: $sourceId,
            context: ['overlap_sum_cents' => $sum, 'overlap_min_cents' => $min, 'overlap_capital_cents' => $capital]);
    }

    public static function previewChanged(): self
    {
        return new self('nonprofit_tax_preview_changed',
            'Náhled neodpovídá aktuálním podkladům financování. Vytvořte nový náhled a výsledek znovu zkontrolujte.', 409);
    }

    /**
     * Spustí zpracování řádku podkladu a chybě řádku bez řádku doplní řádek (`sourceId`), viz {@see forSource()}.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    public static function atSource(mixed $sourceId, callable $work): mixed
    {
        try {
            return $work();
        } catch (NonprofitTaxAssessmentException $error) {
            if (!is_string($sourceId) || $sourceId === '') throw $error;
            throw $error->forSource($sourceId);
        }
    }

    /**
     * Neúplné posouzení nebo chyba pole zjištěná při zpracování zdrojového řádku jako chyba toho řádku. Řádek, který už
     * chyba nese, i jiné kódy bez pole zůstávají beze změny.
     */
    public function forSource(string $sourceId): self
    {
        if ($this->sourceId !== null || ($this->field === null && $this->errorCode !== 'nonprofit_tax_facts_incomplete')) return $this;
        return new self($this->errorCode, $this->getMessage(), $this->httpStatus, $this->field, $sourceId, $this, $this->context);
    }

    /**
     * Doplňující pole chybové odpovědi (`source_id`, `field` a kontext chyby, např. `joint` u nonprofit_tax_joint_changed,
     * {@see J6JointChangeDetails}); u chyby bez řádku, pole a kontextu prázdné.
     * @return array<string,mixed>
     */
    public function details(): array
    {
        return array_filter(['source_id' => $this->sourceId, 'field' => $this->field], static fn (?string $value): bool => $value !== null) + $this->context;
    }
}
