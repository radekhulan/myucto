<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Dimension;

use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Repository\PostingRuleRepository;
use MyInvoice\Service\Accounting\Bank\BankAnalyticAssigner;
use MyInvoice\Service\Accounting\JournalLineAmount;
use MyInvoice\Service\Accounting\Product\IssuedDiscountAllocation;
use MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use PDO;

/**
 * Dimenze zdrojového dokladu → řádky účetního zápisu (Firma → Dimenze).
 *
 * Volá ho {@see \MyInvoice\Service\Accounting\PostingService::postDocument()} pro
 * každý zápis, stejně jako razítko zakázky: zápis vzniká mnoha cestami a dimenze,
 * kterou by razítkovala jen část z nich, by sestavy po dimenzích tiše zkreslila.
 *
 * Pravidla:
 *   • Hlavička dokladu platí pro všechny řádky zápisu. Typ, který hlavička nemá,
 *     doplní výchozí dimenze zakázky, jinak klienta ({@see DimensionDefaults}) —
 *     i u dokladů z importu, vytěžení a automatizací, které editor neviděly.
 *   • Dimenze položky přebíjí hlavičku (typ po typu) na výsledkových řádcích
 *     (náklad, výnos). Nesou-li položky jednoho výsledkového řádku různé dimenze,
 *     řádek se při zaúčtování rozdělí v poměru základu položek — účet, strana
 *     a součet zůstávají, zápis zůstává vyvážený na haléř.
 *   • Položka bez vlastní hodnoty typu dostane výchozí dimenzi svého produktu
 *     (produkt > kategorie, {@see DimensionDefaults::forProducts()}); pořadí je tedy
 *     položka > produkt > kategorie > hlavička > zakázka > klient > pravidlo.
 *   • Dimenze, kterou řádek přinesl sám (ruční zápis), má přednost.
 *   • Hodnota Střediska navázaná na číselník středisek doplní textový
 *     `cost_center`, hodnota Projektu navázaná na zakázku doplní `project_id` —
 *     jen tam, kde řádek žádný nemá (mzdové kódy středisek zůstávají).
 *
 * Přerazítkování už zaúčtovaného dokladu ({@see restamp()}) řádky nedělí: změnilo by
 * to částky řádků, a to smí jen přeúčtování. Když by dělení bylo potřeba, vrátí
 * `needs_repost` a řádek dostane jen hlavičkové dimenze.
 */
final class DimensionStamper
{
    /**
     * Zdroj zápisu v deníku => [typ dokladu v document_dimensions, tabulka položek, sloupec dokladu].
     * Zápisy majetku nesou dimenze karty (odpis má za zdroj řádek depreciation_entries,
     * kartu dohledá {@see DimensionDefaults::assetId()}). Zápočty vlastní dimenze nemají:
     * vzájemný zápočet je přebírá ze započtených dokladů po stranách, zápočet proti účtu
     * z vyrovnávané faktury ({@see DimensionDefaults::forSource()}).
     */
    public const SOURCES = [
        'purchase_invoice' => ['purchase_invoice', 'purchase_invoice_items', 'purchase_invoice_id'],
        'invoice' => ['invoice', 'invoice_items', 'invoice_id'],
        'cash' => ['cash_document', null, null],
        'bank' => ['bank_transaction', null, null],
        // Uzavření platby kartou bez dokladu (source_id = pohyb): dimenze pohybu, pravidla
        // účtování a účtu výpisu stejně jako bankovní zápis téže platby.
        'card_writeoff' => ['bank_transaction', null, null],
        'other_item' => ['other_item', null, null],
        'asset' => ['asset', null, null],
        'asset_disposal' => ['asset', null, null],
        'depreciation' => ['asset', null, null],
        'offset' => [null, null, null],
        'settlement' => [null, null, null],
    ];

    /** @var array<int,bool> */
    private array $enabledCache = [];

    private array $serviceCostCandidates = [];

    private ?DimensionRuleService $rules = null;

    private ?DimensionDefaults $defaults = null;

    private ?DimensionImplicationService $implications = null;

    /**
     * Zdroje z Účtování podle dimenzí F4. Přerazítkování jejich zápisů přepisuje jen typy,
     * které určuje doklad (nebo které doklad dřív určoval), ruční dimenze řádků ostatních
     * typů zůstávají ({@see restamp()}).
     */
    public const KEEP_LINE_TYPES = ['other_item', 'asset', 'asset_disposal', 'depreciation', 'offset', 'settlement'];

    public function __construct(private readonly Connection $db) {}

    /** Sdílená instance — v rámci běhu drží cache vazeb (karta majetku odpisu). */
    private function defaults(): DimensionDefaults
    {
        return $this->defaults ??= new DimensionDefaults($this->db);
    }

    public function enabled(int $supplierId): bool
    {
        return $this->enabledCache[$supplierId] ??= (new DimensionRepository($this->db))->enabled($supplierId);
    }

    public function rules(): DimensionRuleService
    {
        return $this->rules ??= new DimensionRuleService($this->db);
    }

    public function implications(): DimensionImplicationService
    {
        return $this->implications ??= new DimensionImplicationService($this->db);
    }

    /**
     * Implikace firmy pro jedno razítkování, nebo `null`, když žádné nejsou. Čte se pokaždé
     * znovu (jeden dotaz po indexu firmy): změna v Firma → Dimenze platí hned pro další zápis.
     *
     * @return array{type_id:?int, by_value:array<int,int>, by_cost_center:array<string,int>}|null
     */
    private function implicationMap(int $supplierId): ?array
    {
        $map = $this->implications()->map($supplierId);
        return $map['type_id'] === null || $map['by_value'] === [] ? null : $map;
    }

    /**
     * @param list<array<string,mixed>> $resolved řádky po překladu účtů (account_id, side, amount, …)
     * @param array<int,int>|null $itemAccounts id položky => id účtu, na který se položka účtuje (je-li známé)
     * @param string|null $entryDate datum účetního případu — podle něj platí pravidla dimenzí (null = pravidla se neuplatní)
     * @param list<int> $carryFrom zápisy, ze kterých převzatý doklad přenáší dimenze
     * @param (\Closure():array{rate:float, amounts:list<array<int,float>>})|null $itemAmounts kurz dokladu a možné náklady položek v Kč
     * @param ?list<int> $carryLines řádky zápisů `$carryFrom`, které nové řádky nahrazují (null = všechny)
     * @return list<array<string,mixed>>
     */
    public function stamp(int $supplierId, string $sourceType, ?int $sourceId, array $resolved, ?array $itemAccounts = null, ?string $entryDate = null, array $carryFrom = [], array $singleAnalytics = [], ?\Closure $itemAmounts = null, ?array $carryLines = null): array
    {
        if ($sourceType === 'bank' && $sourceId !== null && $this->enabled($supplierId)) {
            $resolved = $this->allocateBankDocuments($supplierId, $sourceId, $resolved);
        }
        if ($sourceType === 'offset' && $sourceId !== null && $this->enabled($supplierId)) {
            $resolved = $this->allocateOffsetDocuments($supplierId, $sourceId, $resolved);
        }
        if ($sourceType === 'cash' && $sourceId !== null && $this->enabled($supplierId)) {
            $resolved = $this->allocateCashDocuments($supplierId, $sourceId, $resolved);
        }
        $hasExplicit = false;
        foreach ($resolved as $line) {
            if (!empty($line['dimensions']) || !empty($line['dimension_splits'])) {
                $hasExplicit = true;
                break;
            }
        }
        $enabled = $this->enabled($supplierId);
        if (!$hasExplicit && !$enabled) {
            return $resolved;
        }
        [$header, $items, $splits, , $headerOrigins, $splitOrigins, , $bankAccount, $bankRule] = $sourceId !== null && isset(self::SOURCES[$sourceType]) && $enabled
            ? $this->documentContext($supplierId, $sourceType, $sourceId, $itemAccounts)
            : [[], [], [], [], [], [], [], null, null];
        $takenOver = $enabled && $sourceId !== null && $carryFrom !== [] && in_array($sourceType, ['invoice', 'purchase_invoice'], true)
            ? $this->takenOverSource($supplierId, $sourceType, $sourceId, $carryFrom, $entryDate, $singleAnalytics) : null;
        if ($takenOver !== null) {
            // Důkaz, co doklad v účetnictví už nesl, zůstává celý, i když se přenáší jen z nahrazených řádků.
            $postedLines = array_keys($takenOver['lines']);
            if ($carryLines !== null) $takenOver['lines'] = array_intersect_key($takenOver['lines'], array_flip($carryLines));
            [$header, $items] = self::withSharedSplits($header, self::postedItems($items), $splits);
            $resolved = self::withPostedDimensions($resolved, $takenOver, $header, $items, $headerOrigins, $splits,
                $this->itemAccountTest($supplierId, $sourceType, $entryDate, $resolved), $itemAmounts);
        }
        if ($header !== [] || $items !== [] || $hasExplicit) {
            $resolved = self::expandSplits(
                self::assign($resolved, $header, $items, $this->accountTypes($supplierId), true, $headerOrigins,$this->serviceCostAccounts($supplierId, $sourceType, $entryDate, $resolved))['lines'],
                $splits,
                $splitOrigins,
            );
        }
        if ($takenOver !== null) {
            $resolved = $this->carryTakenOver($resolved, $takenOver);
        }
        if ($bankRule !== null) {
            // Pravidlo účtování popisuje tento druh pohybu, proto před pravidly dimenzí podle účtu.
            $resolved = self::fillBankAccount($resolved, $bankRule, $this->lineAccountCodes($supplierId, $resolved), $this->transferCodes($supplierId));
        }
        // Činnost odvozená z hodnoty jiné dimenze (implikace) patří k hodnotě dokladu, proto
        // před výchozími hodnotami pravidel podle účtu; druhé kolo na konci doplní řádky, kterým
        // hodnotu s implikací dalo až pravidlo nebo bankovní účet.
        $implications = $enabled ? $this->implicationMap($supplierId) : null;
        if ($implications !== null) {
            $resolved = $this->implications()->apply($supplierId, $resolved, $implications);
        }
        if ($enabled && $entryDate !== null) {
            // Výchozí hodnoty pravidel dimenzí až po dokladu — doklad má vždy přednost.
            $resolved = $this->rules()->applyDefaults($supplierId, $sourceType, $sourceId, $resolved, $entryDate);
        }
        if ($bankAccount !== null) {
            $resolved = self::fillBankAccount($resolved, $bankAccount, $this->lineAccountCodes($supplierId, $resolved), $this->transferCodes($supplierId));
        }
        if ($sourceType === 'gopay' && $sourceId !== null && $enabled) {
            // GoPay pohyb nemá doklad ani pohyb výpisu: náklad a výnos (poplatky) dostanou
            // výchozí dimenze cílového bankovního účtu vyúčtování, stejně jako protiúčet
            // bankovního pohybu, který nehradí doklad. Saldokonto zůstává bez nich.
            $resolved = self::fillResultLines($resolved, $this->defaults()->gopayAccountLayer($supplierId, $sourceId), $this->accountTypes($supplierId));
        }
        if ($implications !== null) {
            $resolved = $this->implications()->apply($supplierId, $resolved, $implications);
        }
        if ($takenOver !== null) {
            $kept = self::withoutForeignSystemTypes($resolved, $takenOver);
            $resolved = $entryDate === null ? $kept : $this->refillDependentTypes($supplierId, $sourceType, $sourceId, $resolved, $kept, $entryDate);
            // Důkaz pro SystemDimensionWritePolicy: hodnotu, kterou doklad v účetnictví už měl, smí nový zápis nést
            // dál i po jejím uzavření, a to na všech řádcích (hlavička dokladu ji dává i saldokontu).
            foreach (array_keys($resolved) as $i) $resolved[$i]['dimension_carry_lines'] = $postedLines;
        }
        return $this->syncLinkedColumns($supplierId, $resolved);
    }

    /**
     * Doplní výsledkovým řádkům (náklad, výnos) typy vrstvy, které řádek nemá.
     *
     * @param list<array<string,mixed>> $lines
     * @param array{header:array<int,int>, origins:array<int,array<string,mixed>>} $layer
     * @param array<int,string> $accountTypes id účtu => typ účtu
     * @return list<array<string,mixed>>
     */
    public static function fillResultLines(array $lines, array $layer, array $accountTypes): array
    {
        if ($layer['header'] === []) {
            return $lines;
        }
        foreach ($lines as $i => $line) {
            if (!in_array($accountTypes[(int) ($line['account_id'] ?? 0)] ?? '', ['expense', 'revenue'], true)) {
                continue;
            }
            $dims = array_map('intval', (array) ($line['dimensions'] ?? []));
            $lineSplits = (array) ($line['dimension_splits'] ?? []);
            $added = false;
            foreach ($layer['header'] as $typeId => $valueId) {
                if (isset($dims[$typeId]) || isset($lineSplits[$typeId])) {
                    continue;
                }
                $dims[$typeId] = $valueId;
                $lines[$i]['dimension_origins'][$typeId] = DimensionAssignmentOrigin::normalize($layer['origins'][$typeId] ?? []);
                $added = true;
            }
            if ($added) {
                ksort($dims);
                $lines[$i]['dimensions'] = $dims;
            }
        }
        return array_values($lines);
    }

    /**
     * Dimenze, které zaúčtování dá výsledkovému řádku každé položky dokladu: položka >
     * produkt > hlavička > zakázka > klient (rozpad jako `dimension_splits`). Výchozí
     * hodnoty pravidel se tu neuplatní — závisí na účtu, doplní je volající přes
     * {@see DimensionRuleService::applyDefaults()}.
     *
     * Potřebuje ji časové rozlišení (381/384): odkládá náklad položky a musí ho vzít
     * z téže analytiky, na kterou ho zaúčtovala účtotvorná dimenze.
     *
     * @return array<int,array{dimensions?:array<int,int>, dimension_splits?:array<int,array<int,float>>}> id položky => dimenze
     */
    public function itemDimensions(int $supplierId, string $sourceType, int $sourceId): array
    {
        if (!isset(self::SOURCES[$sourceType]) || self::SOURCES[$sourceType][1] === null || !$this->enabled($supplierId)) {
            return [];
        }
        [$header, , $splits, $byItem, $headerOrigins, $splitOrigins, $byItemOrigins] = $this->documentContext($supplierId, $sourceType, $sourceId, null);
        $out = [];
        foreach ($byItem as $itemId => $dims) {
            $line = self::expandSplits([['dimensions' => self::merge($header, $dims), 'dimension_origins' => array_replace($headerOrigins, $byItemOrigins[$itemId] ?? [])]], $splits, $splitOrigins)[0];
            $out[$itemId] = array_intersect_key($line, ['dimensions' => 1, 'dimension_splits' => 1, 'dimension_origins' => 1, 'dimension_split_origins' => 1]);
        }
        return $out;
    }

    /**
     * Doplní textové středisko a zakázku z dimenzí řádků (viz stamp()) — pro řádky,
     * které po razítkování ještě změnily dimenze (dělení účtotvornou dimenzí).
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    public function linkColumns(int $supplierId, array $lines): array
    {
        return $this->syncLinkedColumns($supplierId, $lines);
    }

    /**
     * Rozpad dokladu (hlavička nebo položka) jede jádrem {@see assign()} jako zástupná
     * záporná „hodnota" (-1 = první rozpad dokladu): položky se stejným rozpadem se tak
     * seskupí stejně jako položky se stejnou hodnotou. Tady se zástupná hodnota nahradí
     * rozpadem řádku (`dimension_splits`). Rozpad zadaný přímo na řádku (ruční zápis)
     * přebíjí jedinou hodnotu téhož typu.
     *
     * @param list<array<string,mixed>> $lines
     * @param list<array<int,float>> $splits zástupný index => hodnota => podíl
     * @return list<array<string,mixed>>
     */
    public static function expandSplits(array $lines, array $splits, array $splitOrigins = []): array
    {
        foreach ($lines as $i => $line) {
            $dims = (array) ($line['dimensions'] ?? []);
            $lineSplits = (array) ($line['dimension_splits'] ?? []);
            foreach ($dims as $typeId => $valueId) {
                if ((int) $valueId < 0) {
                    unset($dims[$typeId]);
                    if (!isset($lineSplits[$typeId]) && isset($splits[-(int) $valueId - 1])) {
                        $lineSplits[$typeId] = $splits[-(int) $valueId - 1];
                        if ($splitOrigins !== []) {
                            foreach ($lineSplits[$typeId] as $splitValueId => $_) $lines[$i]['dimension_split_origins'][$typeId][$splitValueId] = DimensionAssignmentOrigin::normalize($splitOrigins[-(int) $valueId - 1][$splitValueId] ?? []);
                        }
                    }
                } elseif (isset($lineSplits[$typeId])) {
                    unset($dims[$typeId]);
                }
            }
            unset($lines[$i]['dimensions'], $lines[$i]['dimension_splits']);
            if (isset($lines[$i]['dimension_origins'])) $lines[$i]['dimension_origins'] = array_intersect_key($lines[$i]['dimension_origins'], $dims);
            if (isset($lines[$i]['dimension_split_origins'])) $lines[$i]['dimension_split_origins'] = array_intersect_key($lines[$i]['dimension_split_origins'], $lineSplits);
            if ($dims !== []) {
                $lines[$i]['dimensions'] = $dims;
            }
            if ($lineSplits !== []) {
                ksort($lineSplits);
                $lines[$i]['dimension_splits'] = $lineSplits;
            }
        }
        return array_values($lines);
    }

    /**
     * Dimenze už zaúčtovaného dokladu se promítnou do jeho (nestornovaných) zápisů.
     *
     * `$keepLineTypes` (vždy u {@see KEEP_LINE_TYPES}): řádek si ponechá dimenze typů,
     * které doklad neurčuje — ruční středisko na řádku odpisu tak uložení karty nesmaže.
     * Typ z `$released` (typ => hodnota, null = rozpad), který doklad určoval dřív a teď
     * už ne, se z řádku odebere, jen když tam pořád je tatáž hodnota (resp. rozpad).
     * Na řádcích z `$releaseDefaultLines` se navíc uvolní hodnoty, které nezadal uživatel
     * ({@see defaultValues()}); posuzuje se původ přečtený pod zámkem řádků, takže ruční hodnota
     * uložená souběžně se neztratí. `$released` i `$releaseDefaultLines` platí jen s `$keepLineTypes`;
     * bez něj řádek dostane dimenze dokladu celé a nic se nezachovává.
     *
     * Převzaté zaúčtování faktury ({@see \MyInvoice\Service\Accounting\DocumentPostingGroup}) nese na řádcích
     * dimenze z původního programu, které doklad na detailu neukazuje (činnost, středisko řádku).
     * Hodnotu řádku proto přepíše jen typ, který uložení na dokladu změnilo ({@see takenOverLine()});
     * výchozí hodnoty klienta, zakázky, produktu a pravidel jen doplní prázdné typy. Doklad účtovaný
     * po řádcích má zápisů víc, přerazítkují se všechny a rozdělení mezi položky se posuzuje přes celou skupinu.
     *
     * `account_change` = dimenze by změnila analytický účet (účtotvorná dimenze) —
     * dotčené řádky se nepřerazítkovaly a doklad potřebuje přeúčtovat. Posuzují se
     * výsledné dimenze řádku (po zachování ručních typů), takže ruční středisko
     * řádku, které doklad neurčuje, konflikt nevyvolá.
     *
     * @param array<int,int|list<?int>|null> $released
     * @param array<int,array{before:list<?int>, after:list<?int>}> $documentChange viz {@see takenOverLine()}
     * @param array<string,string> $singleAnalytics syntetika => jediná analytika (přesměr PostingService)
     * `$cancelledPair` (jen vlastní zápis stornovaného dokladu, {@see CancelledDocumentPair}): nemá-li
     * zdroj živý zápis, přerazítkuje se stornovaný zápis stejnou cestou jako živý a změněné řádky
     * se zrcadlí do protizápisu. Změna, kterou by šlo provést jen přeúčtováním (účtotvorná dimenze,
     * rozdělení řádku), a protizápis, který není zrcadlem originálu, se odmítnou celé. Typy, které
     * doklad neurčuje, na řádcích páru zůstávají (jako s `$keepLineTypes`).
     *
     * @param list<int> $releaseDefaultLines id řádků, z nichž se uvolní výchozí (neruční) hodnoty
     * @param array<int,array<int,int|array<int,float>>>|null $previousDocument přiřazení dokladu před změnou, pořadí
     *        položky (0 = hlavička) => typ => hodnota nebo rozpad. Navazující zápisy podle něj poznají starou hodnotu
     *        ({@see releasedTypes()}), řádek stornovaného páru rozdělený podle položek svou položku i po změně její hodnoty.
     * @param (\Closure():array{rate:float, amounts:list<array<int,float>>})|null $itemAmounts viz {@see stamp()}
     * @param array<int,array<int,true>>|null $restoredEmpty úhrada dokladu při vrácení hromadné akce: řádek => typy, které mu smějí chybět, i když jsou
     *     mezitím povinné; hodnoty uzavřené až po akci se přitom vracejí, ne přiřazují nově. null = běžné uložení
     * @param list<int> $restoredEntries zápisy, kterým hodnoty vrátí snímek hromadné akce, a proto se nepřerazítkují
     * @param bool $keepManual ruční hodnoty stornovaného páru zůstanou i u typu, který doklad mění
     * @return array{lines:int, needs_repost:bool, account_change:bool, kept_empty:array<int,array<int,true>>} `kept_empty` = řádek => typy,
     *     které řádku chybí dál: položky je určují různě, u stornovaného dokladu a opravných zápisů chyběly už před uložením
     */
    public function restamp(int $supplierId, string $sourceType, int $sourceId, bool $keepLineTypes = false, array $released = [], array $singleAnalytics = [], array $releaseDefaultLines = [], ?\Closure $itemAccountsAt = null, ?array $previousHeader = null, array $documentChange = [], ?\Closure $itemAmounts = null, ?array $restoredEmpty = null, array $restoredEntries = [], bool $cancelledPair = false, ?array $previousDocument = null, bool $keepManual = false): array
    {
        $keepLineTypes = $keepLineTypes || in_array($sourceType, self::KEEP_LINE_TYPES, true);
        if (!isset(self::SOURCES[$sourceType]) || !$this->enabled($supplierId)) {
            return ['lines' => 0, 'needs_repost' => false, 'account_change' => false, 'kept_empty' => []];
        }
        return (new DimensionPeriodGuard($this->db))->transaction(
            fn (): array => $this->restampLocked($supplierId, $sourceType, $sourceId, $keepLineTypes, $released, $singleAnalytics, $releaseDefaultLines, $itemAccountsAt, $previousHeader, $documentChange, $itemAmounts, $restoredEmpty, $restoredEntries, $cancelledPair, $previousDocument, $keepManual),
        );
    }

    private function restampLocked(int $supplierId, string $sourceType, int $sourceId, bool $keepLineTypes, array $released, array $singleAnalytics, array $releaseDefaultLines, ?\Closure $itemAccountsAt, ?array $previousHeader, array $documentChange, ?\Closure $itemAmounts, ?array $restoredEmpty, array $restoredEntries, bool $cancelledPair, ?array $previousDocument, bool $keepManual): array
    {
        $pdo = $this->db->pdo();
        $guard = new DimensionPeriodGuard($this->db);
        (new SystemDimensionWritePolicy($this->db))->lockContext($supplierId);
        (new IssuanceUseGuard($this->db))->lockClaims($supplierId);
        (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->acquire($supplierId);
        $lockedEntries = $guard->lockSources($supplierId, [[$sourceType, $sourceId]]);
        $entryDates = [];
        foreach ($lockedEntries as $entryId => $entry) {
            if ($entry['reversed_by'] === null && !in_array($entryId, $restoredEntries, true)) {
                $entryDates[$entryId] = (string) $entry['entry_date'];
            }
        }
        $pairs = $cancelledPair ? array_diff_key(CancelledDocumentPair::select($lockedEntries), array_flip($restoredEntries)) : [];
        $reversals = [];
        if ($pairs !== []) {
            // Protizápis se zdrojem spojuje jen reversed_by; zamyká se až po originálech (má vyšší id).
            $reversals = $guard->lockEntries($supplierId, array_values($pairs));
            foreach ($pairs as $entryId => $_) {
                $entryDates[$entryId] = (string) $lockedEntries[$entryId]['entry_date'];
            }
            // Stornovaný pár je historie: doklad v něm určuje jen své typy, typ, který doklad
            // nemá (ruční doplnění v deníku), zůstává. Převzaté zaúčtování má i na páru svá pravidla
            // ({@see takenOverLine()}): hodnotu řádku přepíše jen typ, který uložení na dokladu změnilo.
            $keepLineTypes = $keepLineTypes || !array_any($lockedEntries, static fn (array $entry): bool => !empty($entry['taken_over']));
        }
        if ($entryDates === []) {
            return ['lines' => 0, 'needs_repost' => false, 'account_change' => false, 'kept_empty' => []];
        }
        // Doklad s převzatou historií: zápis přeúčtovaný v MyÚčtu chrání jen hodnoty podle {@see carries()}.
        $history = !$keepLineTypes && array_any($lockedEntries, static fn (array $entry): bool => !empty($entry['taken_over']));
        // Hlavičku před změnou potřebuje vydaná faktura jen k rozpoznání položek převzatých řádků.
        if ($sourceType === 'invoice' && !$history) $previousHeader = null;
        // Přerazítkování bere i deaktivovaný bankovní účet: pohyb na něm už je zaúčtovaný.
        [$header, $items, $splits, , $headerOrigins, $splitOrigins, , $bankAccount, $bankRule, $previousHeader, $headerDefaults, $pairHeader, $beforeChange] = $this->documentContext($supplierId, $sourceType, $sourceId, null, true, true, $previousHeader, $previousDocument, $pairs !== []);
        if ($history || $pairs !== []) {
            [$header, $items] = self::withSharedSplits($header, self::postedItems($items), $splits);
            if ($previousHeader !== null) [$previousHeader] = self::withSharedSplits($previousHeader, [], $splits);
            if ($pairHeader !== null) {
                [$pairHeader] = self::withSharedSplits($pairHeader, [], $splits);
                foreach ($items as $i => $item) [$items[$i]['previous']] = self::withSharedSplits($item['previous'], [], $splits);
            }
        }
        $types = $this->accountTypes($supplierId);
        $assignments = new DimensionAssignmentRepository($this->db);
        $router = new DimensionAccountRouter($this->db);
        $changed = 0;
        $needsRepost = false;
        $accountChange = false;
        $stmt = $pdo->prepare(
            'SELECT id, account_id, side, amount, currency_code, is_red_storno FROM journal_entry_lines
              WHERE supplier_id = ? AND entry_id = ? ORDER BY line_no, id FOR UPDATE'
        );
        $entryRows = [];
        $siblingAccounts = [];
        $siblingsByDate = [];
        // Sourozenci řádku se počítají přes všechny živé zápisy zdroje: převzatý doklad účtovaný
        // po řádcích má každou položku ve vlastním zápisu.
        $siblings = [];
        $postedTo = [];
        foreach ($entryDates as $entryId => $entryDate) {
            $stmt->execute([$supplierId, $entryId]);
            $entryRows[$entryId] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            // Řádek rozdělený při zaúčtování mohla účtotvorná dimenze rozeslat na různé
            // analytiky téže syntetiky — sourozence proto počítá syntetika, ne analytika.
            $siblingAccounts[$entryId] = $siblingsByDate[$entryDate] ??= $router->siblingAccounts($supplierId, $entryDate, $singleAnalytics, true);
            foreach ($entryRows[$entryId] as $l) {
                $key = ($siblingAccounts[$entryId][(int) $l['account_id']] ?? (int) $l['account_id']) . '|' . $l['side'];
                $siblings[$key] = ($siblings[$key] ?? 0) + 1;
                $postedTo[(int) $l['account_id']] = $postedTo[$siblingAccounts[$entryId][(int) $l['account_id']] ?? (int) $l['account_id']] = true;
            }
        }
        // Typy, které doklad určuje (nebo určoval před změnou hlavičky): podle nich se pozná,
        // kterou kombinaci položek převzatý řádek nese. Ostatní typy řádku se do porovnání nepočítají.
        $documentTypes = $header + ($previousHeader ?? []) + ($pairHeader ?? []);
        foreach ($items as $item) $documentTypes += $item['dims'] + ($item['previous'] ?? []);
        // Převzaté řádky se posuzují jen podle typů, které toto uložení změnilo: liší-li se v nich položky,
        // musí je nést řádky. Rozdíl, který tu byl už před uložením, přeúčtování nevyžaduje.
        $changedCombos = [];
        foreach ($items as $item) $changedCombos[self::key(array_intersect_key(self::merge($header, $item['dims']), $documentChange))] = true;
        $itemsDiffer = count($changedCombos) > 1;
        /** @var array<string,array<string,bool>> $coverage účet a strana => kombinace položek => nese ji některý řádek skupiny */
        $coverage = [];
        /** @var list<array{account:int, posted_to:int, side:string, cents:int, dims:?array<int,int>}> $itemRows řádky skupiny, které nesou dimenze položek */
        $itemRows = [];
        $changedOnly = static fn (array $dims): array => array_intersect_key($dims, $documentChange);
        $changedItems = array_map(static fn (array $item): array => ['dims' => $changedOnly($item['dims'])] + $item, $items);
        $lineDims = [];
        foreach (array_keys($entryDates) as $entryId) {
            $lineDims[$entryId] = [
                $assignments->entryLineDimensions($supplierId, $entryId, true), $assignments->entryLineOrigins($supplierId, $entryId, true),
                $assignments->entryLineSplits($supplierId, $entryId, true), $assignments->entryLineSplitOrigins($supplierId, $entryId, true),
            ];
        }
        $isItemAccount = static fn (int $accountId): bool => false;
        $amounts = null;
        // Účty položek k datu zápisu ({@see assign()}).
        $itemsAt = static function (string $entryDate, bool $takenOver) use ($items, $itemAccountsAt, $sourceType, $history, $pairs, $postedTo, &$isItemAccount): array {
            // Účty položek vydané faktury platí pro převzatý doklad přeúčtovaný v MyÚčtu: každý výnosový účet má vlastní
            // řádek a bez účtu položky by se zdálo, že řádek není rozdělený podle položek. V převzatém zápisu může
            // položka ležet na jiném účtu, než by ji účtovalo MyÚčto.
            if ($itemAccountsAt === null || $items === [] || ($sourceType === 'invoice' && ((!$history && $pairs === []) || $takenOver))) return $items;
            $itemAccounts = $itemAccountsAt($entryDate);
            foreach ($items as $i => $item) {
                $account = $itemAccounts[$item['item_id']] ?? null;
                // Původní program položku účtoval jinam, než by ji dnes účtovalo MyÚčto: může být na kterémkoli řádku.
                if ($history && $account !== null && !isset($postedTo[$account]) && $isItemAccount($account)) $account = null;
                $items[$i]['account_id'] = $account;
            }
            return $items;
        };
        // Nesou řádky převzatého dokladu před tímto uložením své položky? Pozná se to podle součtů stejně jako při
        // přeúčtování ({@see withPostedDimensions()}), počet řádků na účtu nerozhoduje: každá položka může být na jiném.
        $postedCombos = [];
        $itemsPosted = false;
        // Typ se stejnou hodnotou u všech položek platí pro každý jejich řádek, i když se položky liší v jiném typu
        // a řádek se jim přiřadit nedá. Nezměněný typ, ve kterém se položky liší, takovému řádku určit nejde
        // a zůstane mu přesně to, co měl, i prázdno: výchozí hodnota pravidla nebo implikace by platila pro celou
        // částku, zatímco přeúčtování ji rozdělí podle položek.
        $implications = $this->implications()->map($supplierId);
        $activityType = (int) $implications['type_id'];
        // Dimenze položky nebo hlavičky i s Činností odvozenou ze střediska; rozpad má v porovnání zástupný text.
        $shareKey = static function (array $shares): string {
            ksort($shares);
            return (string) json_encode(array_map(DimensionAssignmentRepository::share(...), $shares));
        };
        $cellOf = static function (array $dims, array $shares) use ($activityType, $implications, $shareKey): array {
            $derived = $activityType === 0 ? null : DimensionImplicationService::derive(['dimensions' => $dims, 'dimension_splits' => $shares], $implications);
            $origin = $derived === null ? null : ($derived['dimension_origins'][$activityType] ?? array_first($derived['dimension_split_origins'][$activityType]));
            return [$dims + ($derived['dimensions'] ?? []) + array_map($shareKey, $shares + ($derived['dimension_splits'] ?? [])), $origin];
        };
        $documentCell = static function (array $dims) use ($cellOf, $splits): array {
            $plain = array_filter($dims, static fn (int $value): bool => $value > 0);
            return $cellOf($plain, array_map(static fn (int $value): array => $splits[-$value - 1], array_diff_key($dims, $plain)));
        };
        $common = $commonOrigins = $divergent = $changedDivergent = $itemCells = [];
        $commonDerived = false;
        if ($history && count($items) > 1) {
            $derivedOrigin = null;
            $derives = $activityChanged = false;
            foreach ($items as $item) {
                $dims = self::merge($header, $item['dims']);
                [$cell, $origin] = $documentCell($dims);
                $itemCells[] = $cell;
                $derivedOrigin ??= $origin;
                if ($activityType === 0) continue;
                // Změna střediska mění odvozenou Činnost jen tehdy, vychází-li z něj položce jiná než před uložením.
                $was = [];
                foreach ($documentChange as $typeId => $change) {
                    // Typ, který doklad před uložením neměl, určovala výchozí hodnota produktu, zakázky nebo klienta.
                    $value = $change['was'][$item['item_no'] ?? 0] ?? $item['defaults'][$typeId] ?? $change['was'][0] ?? $headerDefaults[$typeId] ?? null;
                    if ($value !== null) $was[$typeId] = $value;
                }
                $kept = array_diff_key($dims, $documentChange);
                $keptPlain = array_filter($kept, static fn (int $value): bool => $value > 0);
                [$before] = $cellOf($keptPlain + array_filter($was, is_int(...)), array_map(static fn (int $value): array => $splits[-$value - 1], array_diff_key($kept, $keptPlain)) + array_filter($was, is_array(...)));
                $derives = $derives || isset($cell[$activityType]) || isset($before[$activityType]);
                $activityChanged = $activityChanged || ($cell[$activityType] ?? 0) !== ($before[$activityType] ?? 0);
            }
            foreach (array_keys($documentTypes + ($derives ? [$activityType => true] : [])) as $typeId) {
                $values = array_values(array_unique(array_map(static fn (array $cell): int|string => $cell[$typeId] ?? 0, $itemCells), SORT_REGULAR));
                if (count($values) > 1) {
                    // Změněný typ hlásí výzva k přeúčtování a do něj platí hlavička, stejně jako u vlastního zápisu.
                    if (isset($documentChange[$typeId]) || ($typeId === $activityType && $activityChanged)) {
                        $changedDivergent[$typeId] = !in_array(0, $values, true);
                        $itemsDiffer = true;
                    } else {
                        $divergent[$typeId] = true;
                    }
                } elseif ($values[0] !== 0) {
                    $value = self::merge($header, $items[0]['dims'])[$typeId] ?? null;
                    if ($value === null) {
                        if (!is_int($values[0])) continue;
                        $commonDerived = true;
                    }
                    $common[$typeId] = $value ?? $values[0];
                    $commonOrigins[$typeId] = ($value === null ? $derivedOrigin : null) ?? $items[0]['origins'][$typeId] ?? $headerOrigins[$typeId] ?? [];
                }
            }
        }
        // Změněný typ, který má každá položka jinak a hlavička ho neurčuje: do přeúčtování platí, co řádek nesl.
        $kept = $divergent + array_diff_key(array_filter($changedDivergent), $documentCell($header)[0]);
        // Nově zadanou společnou hodnotu řádek ještě nenese, k položce ho přiřadí ostatní typy. Změnu hlavičky
        // řeší kombinace podle předchozí hlavičky ({@see assign()}).
        $assigned = $previousHeader === null ? array_intersect_key($common, $documentChange) : [];
        if ($history && count($items) > 1) {
            $isItemAccount = $this->itemAccountTest($supplierId, $sourceType, array_first($entryDates), array_merge(...array_values($entryRows)));
            if ($itemAmounts !== null) $amounts = $itemAmounts();
            $posted = [];
            foreach ($entryRows as $entryId => $rows) {
                foreach ($rows as $row) {
                    if (!$isItemAccount((int) $row['account_id'])) continue;
                    $lineId = (int) $row['id'];
                    $postedCombos[$lineId] = self::lineCombo(array_replace(($lineDims[$entryId][0][$lineId] ?? []) + ($lineDims[$entryId][2][$lineId] ?? []), $assigned),
                        array_replace($lineDims[$entryId][1][$lineId] ?? [], array_intersect_key($commonOrigins, $assigned)), $previousHeader ?? $header, $items, $headerOrigins, $splits);
                    $posted[] = self::itemRow($row, $siblingAccounts[$entryId], $postedCombos[$lineId][0]);
                }
            }
            $match = self::itemTotalsMatch($posted, $previousHeader ?? $header, $itemsAt((string) array_last($entryDates), !empty($lockedEntries[array_key_last($entryDates)]['taken_over'])), $isItemAccount, $amounts);
            $itemsPosted = $match !== [] && array_all($match, static fn (?bool $matches): bool => $matches === true);
        }
        $keptEmpty = [];
        foreach ($entryDates as $entryId => $entryDate) {
            $takenOver = !$keepLineTypes && !empty($lockedEntries[$entryId]['taken_over']);
            [$current, $originalOrigins, $originalSplits, $originalSplitOrigins] = $lineDims[$entryId];
            $originalDims = $current;
            // Zápis přeúčtovaný v MyÚčtu už převzatý není, chrání se v něm jen přenesené hodnoty ({@see carryTakenOver()}).
            $protected = static fn (array $byType, array $origins): array => $takenOver ? $byType : array_filter($byType, static fn (int $typeId): bool
                => self::carries(isset($origins[$typeId]['origin']) ? $origins[$typeId] : (array_first($origins[$typeId] ?? []) ?? []), false, $history), ARRAY_FILTER_USE_KEY);
            $unchanged = $takenOver && $documentChange === [];
            $refreshDefaults = !$unchanged || $guard->isMutable($lockedEntries[$entryId]);
            // Rozpad, který řádek už nese, se pro porovnání převede na zástupnou hodnotu
            // téhož rozpadu dokladu — řádek rozdělený při zaúčtování si ho ponechá.
            foreach ($originalSplits as $lineId => $byType) {
                foreach ($byType as $typeId => $shares) {
                    foreach ($splits as $k => $docShares) {
                        if (DimensionAssignmentRepository::sameSplits([$typeId => $shares], [$typeId => $docShares])) {
                            $current[$lineId][$typeId] = -($k + 1);
                            break;
                        }
                    }
                }
            }
            $rows = $entryRows[$entryId];
            $siblingAccount = $siblingAccounts[$entryId];
            $siblingKey = static fn (array $l): string
                => ($siblingAccount[(int) $l['account_id']] ?? (int) $l['account_id']) . '|' . $l['side'];
            $lines = array_map(static function (array $l) use ($current, $originalOrigins, $siblings, $siblingKey, $protected, $documentTypes, $itemsPosted, $postedCombos): array {
                $l['current_dimensions'] = $current[(int) $l['id']] ?? [];
                $l['current_dimensions'] = array_diff_key($l['current_dimensions'],
                    array_diff_key($protected($l['current_dimensions'], $originalOrigins[(int) $l['id']] ?? []), $documentTypes));
                $l['current_dimension_origins'] = $originalOrigins[(int) $l['id']] ?? [];
                $l['split_siblings'] = $siblings[$siblingKey($l)];
                if ($itemsPosted && isset($postedCombos[(int) $l['id']])) {
                    [$l['current_dimensions'], $l['current_dimension_origins']] = $postedCombos[(int) $l['id']];
                    $l['split_siblings'] = PHP_INT_MAX;
                }
                return $l;
            }, $rows);
            if ($sourceType === 'bank') {
                $lines = $this->allocateBankDocuments($supplierId, $sourceId, $lines);
            }
            if ($sourceType === 'offset') {
                $lines = $this->allocateOffsetDocuments($supplierId, $sourceId, $lines);
            }
            if ($sourceType === 'cash') {
                $lines = $this->allocateCashDocuments($supplierId, $sourceId, $lines);
            }
            $entryItems = $itemsAt($entryDate, $takenOver);
            foreach ($changedItems as $i => $_) $changedItems[$i]['account_id'] = $entryItems[$i]['account_id'];
            // Řádky své položky nesou, i kdyby ležely na jiných účtech, než na které by je účtovalo MyÚčto.
            if ($itemsPosted) $entryItems = array_map(static fn (array $item): array => ['account_id' => null] + $item, $entryItems);
            $ownPair = isset($pairs[$entryId]) && !$takenOver;
            if ($ownPair && count($items) > 1) {
                $variants = self::itemCents($items, $amounts ??= $itemAmounts === null ? null : $itemAmounts());
                foreach ($entryItems as $i => $_) $entryItems[$i]['cents'] = array_column($variants, $i);
            }
            $result = self::assign($lines, $header, $entryItems, $types, false, $headerOrigins,
                $this->serviceCostAccounts($supplierId, $sourceType, $entryDate, $lines), $pairHeader ?? $previousHeader, $siblingAccount);
            // Stornovaný pár posuzuje jen položky, které uložení změnilo: rozdíl, který na řádku nebyl vidět
            // už před uložením, ani řádek jiného účtu změně nebrání.
            $needsSplit = !$itemsPosted && ($ownPair ? self::pairNeedsSplit($result['groups'], $entryItems, $header, $pairHeader ?? $header, $documentChange) : $result['needs_split'] && (!$takenOver || $itemsDiffer));
            if ($needsSplit && isset($pairs[$entryId])) {
                throw new DimensionException('cancelled_document_repost', CancelledDocumentPair::REPOST_MESSAGE . '#' . $entryId, 409);
            }
            $needsRepost = $needsRepost || $needsSplit;
            if ($takenOver && $itemsDiffer && !$itemsPosted) {
                foreach ($result['coverage'] as $key => $combos) {
                    $coverage[$key] = ($coverage[$key] ?? []) + array_fill_keys(array_keys($combos), false);
                    foreach (array_filter($combos) as $combo => $_) $coverage[$key][$combo] = true;
                }
            }
            $undecided = [];
            $codes = $commonDerived && $result['unassigned'] !== [] ? $this->lineAccountCodes($supplierId, $result['lines']) : [];
            $unassigned = array_flip(array_map(static fn (int $i): int => (int) $result['lines'][$i]['id'], $result['unassigned']));
            foreach ($result['unassigned'] as $i) {
                $line = $result['lines'][$i];
                if (!isset($postedCombos[(int) $line['id']])) continue;
                // Odvozená Činnost patří jen na účty, na které ji dává i implikace.
                $lineCommon = !$commonDerived || DimensionImplicationService::activityAccount($codes[(int) $line['account_id']] ?? '') ? $common : array_diff_key($common, [$activityType => true]);
                $result['lines'][$i]['dimensions'] = array_replace($line['dimensions'] ?? [], $lineCommon);
                $result['lines'][$i]['dimension_origins'] = array_replace($line['dimension_origins'] ?? [], array_intersect_key($commonOrigins, $lineCommon));
                if ($takenOver) $undecided[(int) $line['id']] = true;
            }
            // Řádek páru, který položkám přiřadit nejde: změněný typ dostane, mají-li ho všechny položky stejný, jinak mu
            // zůstane, co má, i prázdno (také povinná Činnost). Typ, ve kterém se položky liší, nesmí doplnit hlavička,
            // pravidlo ani implikace, stejně jako u převzatého řádku ({@see $keepUndecided}).
            $pairLines = isset($pairs[$entryId]) && !$history ? $unassigned : [];
            $keepOriginal = [];
            foreach ($pairLines as $lineId => $_) {
                $i = array_find_key($result['lines'], static fn (array $l): bool => (int) $l['id'] === $lineId);
                $line = $result['lines'][$i];
                $choices = $result['choices'][$i];
                $cells = array_map(static fn (array $choice): array => $documentCell($choice['dims'])[0], $choices);
                $had = ($originalDims[$lineId] ?? []) + ($originalSplits[$lineId] ?? []);
                $value = [];
                foreach (array_keys($documentTypes + $had + ($activityType !== 0 ? [$activityType => true] : [])) as $typeId) {
                    $values = array_values(array_unique(array_map(static fn (array $choice): int => $choice['dims'][$typeId] ?? 0, $choices)));
                    $shared = count($values) === 1 ? $values[0] : 0;
                    // Položky se mohou lišit i Činností, kterou jim dává až jejich středisko.
                    $differ = count($values) > 1 || ($typeId === $activityType && !isset($had[$typeId])
                        && count(array_unique(array_map(static fn (array $cell): int|string => $cell[$typeId] ?? 0, $cells), SORT_REGULAR)) > 1);
                    if ($shared !== 0 && (isset($documentChange[$typeId]) || !isset($had[$typeId]))) {
                        $value[$typeId] = $shared;
                    } elseif ($differ || (!isset($documentChange[$typeId]) && isset($had[$typeId]))) {
                        // Odvozená Činnost jde se svým zdrojem, o té rozhodne implikace.
                        $origin = $originalOrigins[$lineId][$typeId] ?? array_first($originalSplitOrigins[$lineId][$typeId] ?? []);
                        if (($origin['origin'] ?? null) !== 'derived') $keepOriginal[$lineId][] = $typeId;
                    }
                }
                $result['lines'][$i]['dimensions'] = $value;
                $result['lines'][$i]['dimension_origins'] = array_intersect_key(array_replace($line['dimension_origins'] ?? [], $choices[0]['origins'] ?? []), $value);
            }
            $withOriginals = function (array $line) use ($keepOriginal, $originalDims, $originalSplits, $originalOrigins, $originalSplitOrigins): array {
                foreach ($keepOriginal[(int) $line['id']] ?? [] as $typeId) $line = self::withOriginalType($line, $typeId, $originalDims, $originalSplits, $originalOrigins, $originalSplitOrigins);
                return $line;
            };
            $restamped = self::expandSplits($result['lines'], $splits, $splitOrigins);
            $fromDocument = array_column($restamped, null, 'id');
            // Hodnota, která patřila k nahrazenému zdroji (středisku, Činnosti) a s novým zdrojem ji nenese žádná položka, se nevrací:
            // s novým zdrojem by tvořila kombinaci, kterou doklad nezná.
            $foreign = [];
            $isForeign = static function (array $line, int $typeId, int $sourceType) use ($undecided, $kept, $originalDims, $originalSplits, $itemCells, $shareKey, $activityType): bool {
                $lineId = (int) $line['id'];
                if (!isset($undecided[$lineId], $kept[$typeId])) return false;
                $cell = static fn (?int $value, ?array $shares): int|string => $value ?? ($shares === null ? 0 : $shareKey($shares));
                $value = $cell($originalDims[$lineId][$typeId] ?? null, $originalSplits[$lineId][$typeId] ?? null);
                $source = $cell($line['dimensions'][$sourceType] ?? null, $line['dimension_splits'][$sourceType] ?? null);
                // Položce bez Činnosti ji dá až pravidlo, takže její druh patří k té, kterou řádek nese.
                return !array_any($itemCells, static fn (array $item): bool => ($item[$typeId] ?? 0) === $value
                    && (($item[$sourceType] ?? 0) === $source || ($sourceType === $activityType && !isset($item[$sourceType]))));
            };
            $keepUndecided = static function (array $lines) use ($undecided, $kept, &$foreign, $originalDims, $originalSplits, $originalOrigins, $originalSplitOrigins): array {
                foreach ($undecided === [] ? [] : $lines as $i => $line) {
                    if (!isset($undecided[(int) $line['id']])) continue;
                    foreach (array_keys(array_diff_key($kept, $foreign[(int) $line['id']] ?? [])) as $typeId) $lines[$i] = self::withOriginalType($lines[$i], $typeId, $originalDims, $originalSplits, $originalOrigins, $originalSplitOrigins);
                }
                return $lines;
            };
            $undecidedBefore = [];
            foreach (array_keys($undecided) as $lineId) $undecidedBefore[$lineId] = ($originalDims[$lineId] ?? []) + ($originalSplits[$lineId] ?? []);
            $keptEmpty += SystemDimensionWritePolicy::missingInBaseline($undecidedBefore, $divergent + $changedDivergent);
            $restamped = array_map($withOriginals, $keepUndecided($restamped));
            if ($bankRule !== null) {
                $restamped = self::fillBankAccount($restamped, $bankRule, $this->lineAccountCodes($supplierId, $restamped), $this->transferCodes($supplierId));
            }
            if (!$keepLineTypes) {
                // Převzaté hodnoty se vrátí na řádek ještě před pravidly, aby je výchozí hodnota nepřepsala.
                $restamped = array_map(static fn (array $line): array => self::takenOverLine(
                    $line,
                    $protected($originalDims[(int) $line['id']] ?? [], $originalOrigins[(int) $line['id']] ?? []),
                    $protected($originalSplits[(int) $line['id']] ?? [], $originalSplitOrigins[(int) $line['id']] ?? []),
                    $originalOrigins[(int) $line['id']] ?? [],
                    $originalSplitOrigins[(int) $line['id']] ?? [],
                    $documentChange,
                    $refreshDefaults,
                ), $restamped);
                $restamped = $keepUndecided($restamped);
            }
            if ($history && $activityType !== 0) {
                // I bez platné implikace: Činnost odvozená z nahrazeného střediska k novému nepatří.
                foreach ($restamped as $i => $line) {
                    $lineId = (int) $line['id'];
                    $restamped[$i] = $this->withoutStaleDerived($line, $activityType, $originalDims[$lineId] ?? [], $originalSplits[$lineId] ?? []);
                    $source = $this->derivedSource($line['dimension_origins'][$activityType] ?? array_first($line['dimension_split_origins'][$activityType] ?? []) ?? []);
                    if ($restamped[$i] !== $line && $source !== null && $isForeign($restamped[$i], $activityType, $source[0])) $foreign[$lineId][$activityType] = true;
                }
                $restamped = $this->withImpliedOverRule($supplierId, $restamped, $activityType, $implications, $documentChange);
                // Nová implikace má přednost před výchozí hodnotou pravidla, stejně jako při zaúčtování.
                if ($implications['by_value'] !== []) $restamped = $this->implications()->apply($supplierId, $restamped, $implications);
            }
            // Řádek z `$releaseDefaultLines` řídí doklad, který ho hradí (členský předpis): výchozí hodnota
            // pravidla by na něj přidala typ, který doklad nenese, a saldokonto by se po dimenzi nevyrovnalo.
            $ruleFree = $keepLineTypes ? array_flip($releaseDefaultLines) : [];
            $restamped = array_merge(
                $this->rules()->applyDefaults($supplierId, $sourceType, $sourceId,
                    array_values(array_filter($restamped, static fn (array $l): bool => !isset($ruleFree[(int) $l['id']]))), $entryDate),
                array_values(array_filter($restamped, static fn (array $l): bool => isset($ruleFree[(int) $l['id']]))),
            );
            // Ještě před implikací, aby se z výchozí hodnoty, která na řádek nepatří, neodvodila Činnost.
            $restamped = $keepUndecided($restamped);
            if ($bankAccount !== null) {
                $restamped = self::fillBankAccount($restamped, $bankAccount, $this->lineAccountCodes($supplierId, $restamped), $this->transferCodes($supplierId));
            }
            // Činnost z implikace jako při zaúčtování: hodnota dokladu, která ji určuje, se mohla změnit.
            if ($activityType !== 0 && $implications['by_value'] !== []) {
                $restamped = $keepUndecided($this->implications()->apply($supplierId, $restamped, $implications));
            }
            $restamped = array_map($withOriginals, $restamped);
            if ($unchanged) {
                // Uložení beze změny převzatým řádkům nic nedoplňuje: prázdný typ je stav z původního programu.
                foreach ($restamped as $i => $line) {
                    $had = ($originalDims[(int) $line['id']] ?? []) + ($originalSplits[(int) $line['id']] ?? []);
                    foreach (['dimensions', 'dimension_origins', 'dimension_splits', 'dimension_split_origins'] as $field) {
                        if (isset($line[$field])) $restamped[$i][$field] = array_intersect_key($line[$field], $had);
                    }
                }
            }
            // Výsledné dimenze řádku (u zachovaných ručních typů po sloučení s řádkem).
            // Zápis páru přeúčtovaný v MyÚčtu si vedle přenesených hodnot nechá i ručně doplněné typy.
            foreach ($restamped as $i => $line) {
                if (!$keepLineTypes && !$ownPair) {
                    continue;
                }
                $lineId = (int) $line['id'];
                $release = in_array($lineId, $releaseDefaultLines, true)
                    ? $released + self::defaultValues($originalDims[$lineId] ?? [], $originalOrigins[$lineId] ?? [])
                    : $released;
                if ($ownPair) {
                    $release = self::withDocumentValues($release, $originalDims[$lineId] ?? [], $originalSplits[$lineId] ?? [], $originalOrigins[$lineId] ?? [], $originalSplitOrigins[$lineId] ?? []);
                    // U řádku, který se položkám přiřadit nedá, se neví, že mu doklad typ už neurčuje; mění se jen změněný.
                    if (isset($unassigned[$lineId])) $release = array_intersect_key($release, $documentChange);
                }
                [$dims, $lineSplits] = self::keepLineTypes(
                    $originalDims[$lineId] ?? [],
                    $originalSplits[$lineId] ?? [],
                    array_map('intval', (array) ($line['dimensions'] ?? [])),
                    (array) ($line['dimension_splits'] ?? []),
                    $release,
                );
                $keptActivity = $activityType !== 0 && !isset($line['dimensions'][$activityType]) && !isset($line['dimension_splits'][$activityType]);
                unset($restamped[$i]['dimensions'], $restamped[$i]['dimension_splits']);
                if ($dims !== []) {
                    $restamped[$i]['dimensions'] = $dims;
                    $restamped[$i]['dimension_origins'] = array_intersect_key(($line['dimension_origins'] ?? []) + ($originalOrigins[$lineId] ?? []), $dims);
                }
                if ($lineSplits !== []) {
                    $restamped[$i]['dimension_splits'] = $lineSplits;
                    $restamped[$i]['dimension_split_origins'] = array_intersect_key(($line['dimension_split_origins'] ?? []) + ($originalSplitOrigins[$lineId] ?? []), $lineSplits);
                }
                // Ponechaná Činnost odvozená ze střediska, které řádek už nemá, k němu nepatří (živý zápis ji taky ztratí).
                if ($ownPair && $keptActivity) {
                    $restamped[$i] = $this->withoutStaleDerived($restamped[$i], $activityType, $originalDims[$lineId] ?? [], $originalSplits[$lineId] ?? []);
                }
            }
            if ($ownPair) {
                // Ruční úpravu na stornovaném páru přepíše jen změna téhož typu na dokladu. Činnost odvozená ze zdroje,
                // který doklad mění, jde s ním. Vrácení akce, která pár neměnila (`$keepManual`), nepřepíše ruční úpravu žádnou.
                $candidates = [];
                foreach ($restamped as $line) {
                    $lineId = (int) $line['id'];
                    [$dims, $byType] = [$originalDims[$lineId] ?? [], $originalSplits[$lineId] ?? []];
                    foreach (array_keys(array_diff_key($dims + $byType + ($line['dimensions'] ?? []) + ($line['dimension_splits'] ?? []), $keepManual ? [] : $documentChange)) as $typeId) {
                        $source = $this->derivedSource($originalOrigins[$lineId][$typeId] ?? array_first($originalSplitOrigins[$lineId][$typeId] ?? []) ?? []);
                        if (!$keepManual && $source !== null && isset($documentChange[$source[0]])) continue;
                        if (($dims[$typeId] ?? null) !== ($line['dimensions'][$typeId] ?? null)
                            || !DimensionAssignmentRepository::sameSplits(array_intersect_key($byType, [$typeId => true]), array_intersect_key($line['dimension_splits'] ?? [], [$typeId => true]))) $candidates[$lineId][] = $typeId;
                    }
                }
                $manual = (new LinkedEntryDimensions($this->db))->manualTypes($supplierId, $entryId, $candidates);
                foreach ($restamped as $i => $line) {
                    foreach ($manual[(int) $line['id']] ?? [] as $typeId) $restamped[$i] = self::withOriginalType($restamped[$i], $typeId, $originalDims, $originalSplits, $originalOrigins, $originalSplitOrigins);
                }
            }
            // Účtotvorná dimenze: nová hodnota, která by změnila analytický účet nebo
            // rozdělení řádků mezi analytiky, se tiše nepřerazítkuje — řádek si ponechá
            // dosavadní dimenze a doklad potřebuje přeúčtovat (needs_repost).
            $old = array_fill_keys(array_map(static fn (array $r): int => (int) $r['id'], $rows), []);
            foreach ($originalDims as $lineId => $dims) {
                $old[$lineId]['dimensions'] = $dims;
            }
            foreach ($originalSplits as $lineId => $byType) {
                $old[$lineId]['dimension_splits'] = $byType;
            }
            $projected = $router->projectForEntry($supplierId, $entryDate, array_values($restamped), $singleAnalytics, $old, true);
            $restamped = $projected['lines'];
            if ($projected['conflicts'] !== []) {
                $drivingType = $takenOver ? ($router->drivingTypeId($supplierId, $entryDate, true) ?? 0) : 0;
                $conflicting = array_flip($projected['conflicts']);
                $keptLines = [];
                if ($takenOver) {
                    // Převzatému řádku zůstane jen účtotvorná dimenze a Činnost z ní odvozená. Ostatní změny se
                    // uloží: přeúčtování přenáší hodnoty řádku, takže by odebraný typ do nového zápisu vrátilo.
                    foreach ($restamped as $line) {
                        if (!isset($conflicting[(int) $line['id']])) continue;
                        $lineId = (int) $line['id'];
                        // Zdroj odvozené účtotvorné Činnosti před uložením i po něm (po výměně ji může dát i pravidlo).
                        $derivedFrom = array_unique(array_filter(array_map(fn (?array $origin): ?int => $this->derivedSource($origin ?? [])[0] ?? null, [
                            $line['dimension_origins'][$drivingType] ?? array_first($line['dimension_split_origins'][$drivingType] ?? []),
                            $originalOrigins[$lineId][$drivingType] ?? array_first($originalSplitOrigins[$lineId][$drivingType] ?? []),
                        ])));
                        // Obnovená výchozí hodnota přeúčtování nevyžaduje: uživatel typ (ani zdroj odvozené Činnosti) nezměnil.
                        $caused = array_any([$drivingType, ...$derivedFrom], static fn (int $typeId): bool => isset($documentChange[$typeId]));
                        if ($caused) {
                            $needsRepost = true;
                            $accountChange = true;
                        }
                        foreach (array_filter([$drivingType, $activityType, ...($caused ? [] : $derivedFrom)]) as $typeId) {
                            $derived = ($line['dimension_origins'][$typeId] ?? array_first($line['dimension_split_origins'][$typeId] ?? []))['origin'] ?? null;
                            if ($typeId !== $drivingType && !in_array($typeId, $derivedFrom, true) && $derived !== 'derived') continue;
                            $line = self::withOriginalType($line, (int) $typeId, $originalDims, $originalSplits, $originalOrigins, $originalSplitOrigins);
                        }
                        $keptLines[] = $line;
                    }
                } else {
                    $needsRepost = true;
                    $accountChange = true;
                }
                if ($accountChange && isset($pairs[$entryId])) {
                    throw new DimensionException('cancelled_document_repost', CancelledDocumentPair::REPOST_ACCOUNT_MESSAGE . '#' . $entryId, 409);
                }
                $restamped = [...array_values(array_filter(
                    $restamped,
                    static fn (array $l): bool => !isset($conflicting[(int) $l['id']]),
                )), ...$keptLines];
            }
            if ($history && $activityType !== 0) {
                // Druh činnosti a daňový režim patří k původní Činnosti řádku: s jinou by vznikla kombinace,
                // kterou nikdo nezadal, a další přeúčtování by ji převzalo ({@see withoutForeignSystemTypes()}).
                $complete = $restamped;
                foreach ($restamped as $i => $line) {
                    $lineId = (int) $line['id'];
                    $was = $originalDims[$lineId][$activityType] ?? $originalSplits[$lineId][$activityType] ?? null;
                    if ($was === null || $was == ($line['dimensions'][$activityType] ?? $line['dimension_splits'][$activityType] ?? null)) continue;
                    foreach ($this->dependentSystemTypes($supplierId) as $typeId) {
                        $origin = $line['dimension_origins'][$typeId] ?? array_first($line['dimension_split_origins'][$typeId] ?? []);
                        if ($origin === null || !self::carries($origin, $takenOver, $history)) continue;
                        if ($isForeign($line, $typeId, $activityType)) $foreign[$lineId][$typeId] = true;
                        unset($restamped[$i]['dimensions'][$typeId], $restamped[$i]['dimension_origins'][$typeId], $restamped[$i]['dimension_splits'][$typeId], $restamped[$i]['dimension_split_origins'][$typeId]);
                        // Druh nebo režim, který doklad řádku dává i s novou Činností, k ní patří.
                        if (isset($undecided[$lineId], $kept[$typeId])) continue;
                        foreach (['dimensions', 'dimension_origins', 'dimension_splits', 'dimension_split_origins'] as $field) {
                            if (isset($fromDocument[$lineId][$field][$typeId])) $restamped[$i][$field][$typeId] = $fromDocument[$lineId][$field][$typeId];
                        }
                    }
                }
                $restamped = $keepUndecided($this->refillDependentTypes($supplierId, $sourceType, $sourceId, $complete, $restamped, $entryDate));
                foreach ($restamped as $i => $line) {
                    foreach (array_keys(array_diff_key($foreign[(int) $line['id']] ?? [], [$activityType => true])) as $typeId) {
                        unset($restamped[$i]['dimensions'][$typeId], $restamped[$i]['dimension_origins'][$typeId], $restamped[$i]['dimension_splits'][$typeId], $restamped[$i]['dimension_split_origins'][$typeId]);
                    }
                }
            }
            $prospective = array_column($restamped, null, 'id');
            foreach ($rows as $row) {
                $lineId = (int) $row['id'];
                if (!isset($prospective[$lineId])) {
                    $prospective[$lineId] = $row + [
                        'dimensions' => $originalDims[$lineId] ?? [],
                        'dimension_splits' => $originalSplits[$lineId] ?? [],
                    ];
                }
            }
            if ($history && $itemsDiffer) {
                foreach ($rows as $row) {
                    if (!$isItemAccount((int) $row['account_id'])) continue;
                    $line = $prospective[(int) $row['id']];
                    $itemRows[] = self::itemRow($row, $siblingAccount,
                        self::lineCombo(($line['dimensions'] ?? []) + ($line['dimension_splits'] ?? []), [], $changedOnly($header), $changedItems, $headerOrigins, $splits)[0]);
                }
            }
            $hasChanges = false;
            foreach ($prospective as $lineId => $line) {
                $before = $originalDims[$lineId] ?? [];
                $after = $line['dimensions'] ?? [];
                ksort($before);
                ksort($after);
                if ($before !== $after || !DimensionAssignmentRepository::sameSplits($originalSplits[$lineId] ?? [], $line['dimension_splits'] ?? [])) {
                    $hasChanges = true;
                    break;
                }
            }
            if ($hasChanges) {
                // Hodnotu, kterou nese převzatý doklad, smí jeho řádek dostat i uzavřenou. Zadat ji nově na doklad nejde,
                // to odmítne už jeho uložení ({@see SystemDimensionWritePolicy::assertDocumentAssignments()}).
                $documentKept = [];
                foreach ($history ? $prospective : [] as $lineId => $line) {
                    foreach (['dimensions', 'dimension_splits'] as $field) {
                        $documentKept[$lineId][$field] = array_filter($fromDocument[$lineId][$field] ?? [], static fn (int|array $value, int $typeId): bool => $value == ($line[$field][$typeId] ?? null), ARRAY_FILTER_USE_BOTH);
                    }
                }
                // Stornovaný doklad už přeúčtovat nejde: povinná dimenze, která řádku chyběla před uložením, změně jiného typu nebrání.
                $pairEmpty = isset($pairs[$entryId]) ? LinkedEntryDimensions::missingBefore($this->db, $supplierId, $rows, $originalDims, $originalSplits) : [];
                try {
                    (new SystemDimensionWritePolicy($this->db))->assertJournal(
                        $lockedEntries[$entryId] + ['supplier_id' => $supplierId],
                        array_values($prospective),
                        $restoredEmpty !== null ? array_values($prospective) : array_map(static fn (array $row): array => $row + [
                            'dimensions' => array_replace($originalDims[(int) $row['id']] ?? [], $documentKept[(int) $row['id']]['dimensions'] ?? []),
                            'dimension_splits' => array_replace($originalSplits[(int) $row['id']] ?? [], $documentKept[(int) $row['id']]['dimension_splits'] ?? []),
                        ], $rows),
                        $restoredEmpty ?? $keptEmpty + $pairEmpty,
                    );
                } catch (PostingException|JointAllocationException|DimensionException $e) {
                    throw isset($pairs[$entryId]) ? CancelledDocumentPair::named($e, $entryId, $pairs[$entryId]) : $e;
                }
            }
            $touched = [];
            foreach ($restamped as $line) {
                $lineId = (int) $line['id'];
                $dims = $line['dimensions'] ?? [];
                $lineSplits = $line['dimension_splits'] ?? [];
                $before = $originalDims[$lineId] ?? [];
                ksort($before);
                ksort($dims);
                if ($before === $dims && DimensionAssignmentRepository::sameSplits($originalSplits[$lineId] ?? [], $lineSplits)) {
                    continue;
                }
                try {
                    $guard->assertMutable($lockedEntries[$entryId]);
                    $dimsChanged = $assignments->replaceLineDimensions($supplierId, $lineId, $dims, $line['dimension_origins'] ?? []);
                    $splitsChanged = $assignments->replaceLineSplits($supplierId, $lineId, $lineSplits, $line['dimension_split_origins'] ?? []);
                } catch (PostingException|JointAllocationException|DimensionException $e) {
                    throw isset($pairs[$entryId]) ? CancelledDocumentPair::named($e, $entryId, $pairs[$entryId]) : $e;
                }
                if ($dimsChanged || $splitsChanged) {
                    $changed++;
                    $touched[] = $lineId;
                }
            }
            // Protizápis stornovaného dokladu a opravné zápisy dvojic nesou tytéž dimenze jako řádky, které ruší nebo nahrazují.
            $linked = new LinkedEntryDimensions($this->db, $singleAnalytics, $restoredEmpty);
            $changedTypes = $linked->changedTypes($supplierId, $touched, $originalDims, $originalSplits);
            // Hodnoty dokladu před změnou: řádek, který novou hodnotu nesl už dřív (ruční úprava v deníku), se nemění,
            // navazující zápisy ale mají pořád tu původní.
            $itemCosts = $this->serviceCostAccounts($supplierId, $sourceType, $entryDate, $lines);
            $earlier = self::releasedTypes($rows, $restamped, $documentChange, $beforeChange, $header, $splits,
                static fn (int $accountId): bool => in_array($types[$accountId] ?? null, ['revenue', 'expense'], true) || isset($itemCosts[$accountId]));
            if (isset($pairs[$entryId])) {
                try {
                    $changed += $linked->mirrorReversal($supplierId, $entryId, $rows, $reversals[$pairs[$entryId]], $changedTypes, $earlier);
                } catch (PostingException|JointAllocationException|DimensionException $e) {
                    throw CancelledDocumentPair::named($e, $entryId, $pairs[$entryId]);
                }
            }
            $changed += $linked->followCorrections($supplierId, $entryId, $changedTypes, $earlier);
            $keptEmpty += $linked->keptEmpty();
            if (isset($pairs[$entryId])) $keptEmpty += LinkedEntryDimensions::missingBefore($this->db, $supplierId, $rows, $originalDims, $originalSplits);
        }
        // Řádků je ve skupině dost, ale kombinaci některé položky nenese žádný: v deníku by chyběla.
        foreach ($coverage as $combos) {
            $needsRepost = $needsRepost || in_array(false, $combos, true);
        }
        // Každou kombinaci sice některý řádek nese, ale součty řádků neodpovídají položkám (hodnota se přesunula
        // z jedné položky na druhou): sestava podle dimenze by se s dokladem rozešla.
        if (!$needsRepost && $itemRows !== []) {
            $needsRepost = in_array(false, self::itemTotalsMatch($itemRows, $changedOnly($header), $changedItems, $isItemAccount, $amounts), true);
        }
        if ($needsRepost && $pairs !== []) {
            throw new DimensionException('cancelled_document_repost', CancelledDocumentPair::REPOST_MESSAGE
                . implode(', ', array_map(static fn (int $id): string => '#' . $id, array_keys($pairs))), 409);
        }
        return ['lines' => $changed, 'needs_repost' => $needsRepost, 'account_change' => $accountChange, 'kept_empty' => $keptEmpty];
    }

    /**
     * Typy změněné uložením dokladu, ve kterých řádek nese nový stav dokladu (novou hodnotu, nebo typ nenese
     * a doklad ho neurčuje), ať ho dostal teď, nebo už dřív ruční úpravou v deníku. Vrací, co doklad řádku určoval
     * před změnou (null = rozpad, 0 = nic); navazující zápis, který je pořád nese, převezme stav řádku, jinou
     * (ruční) hodnotu si nechá. Rozhoduje položka (nebo hlavička), jejíž dnešní hodnotu řádek nese: změna jedné
     * položky se řádků ostatních netýká. Úhrada položky nemá, platí pro ni hodnoty dokladu v `$documentChange`.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<array<string,mixed>> $restamped
     * @param array<int,array{before:list<?int>, after:list<?int>}> $documentChange
     * @param array{header:array<int,int|array<int,float>>, items:list<array{now:array<int,int>, before:array<int,int|array<int,float>>}>}|null $beforeChange
     * @param array<int,int> $header
     * @param list<array<int,float>> $splits
     * @param \Closure(int):bool $isItemLine nese řádek na účtu dimenze položek?
     * @return array<int,array<int,list<?int>>> řádek => typ => hodnoty dokladu před změnou
     */
    private static function releasedTypes(array $rows, array $restamped, array $documentChange, ?array $beforeChange, array $header, array $splits, \Closure $isItemLine): array
    {
        $released = [];
        $after = $documentChange === [] ? [] : array_column($restamped, null, 'id');
        $same = static fn (int|array $a, int|array $b): bool => is_array($a) && is_array($b)
            ? DimensionAssignmentRepository::sameSplits([1 => $a], [1 => $b]) : $a === $b;
        $shares = static fn (int $value): int|array => $value < 0 ? $splits[-$value - 1] : $value;
        foreach ($documentChange === [] ? [] : $rows as $row) {
            $lineId = (int) $row['id'];
            if (!isset($after[$lineId])) continue;
            foreach ($documentChange as $typeId => $change) {
                $value = $after[$lineId]['dimension_splits'][$typeId] ?? (int) ($after[$lineId]['dimensions'][$typeId] ?? 0);
                $before = [];
                if ($beforeChange === null) {
                    $plain = is_array($value) ? null : $value;
                    if ($value === 0 ? $change['before'] !== [] : in_array($plain, $change['after'], true)) {
                        $before = array_filter($change['before'] ?: [0], static fn (?int $old): bool => $old !== $plain);
                    }
                } else {
                    $sources = [[[$shares($header[$typeId] ?? 0), $beforeChange['header'][$typeId] ?? 0]], array_map(static fn (array $item): array
                        => [$shares($item['now'][$typeId] ?? $header[$typeId] ?? 0), $item['before'][$typeId] ?? $beforeChange['header'][$typeId] ?? 0], $beforeChange['items'])];
                    foreach ($isItemLine((int) $row['account_id']) ? array_reverse($sources) : $sources as $candidates) {
                        $candidates = array_filter($candidates, static fn (array $pair): bool => $same($pair[0], $value));
                        if ($candidates === []) continue;
                        foreach ($candidates as [, $old]) if (!$same($old, $value)) $before[] = is_array($old) ? null : $old;
                        break;
                    }
                }
                // Rozpad (null) a nic (0) jsou dva různé stavy.
                foreach ($before as $old) {
                    if (!in_array($old, $released[$lineId][$typeId] ?? [], true)) $released[$lineId][$typeId][] = $old;
                }
            }
        }
        return $released;
    }

    /**
     * Vyžaduje změna dokladu rozdělit řádky stornovaného páru? Ano, když se nové dimenze některé změněné položky
     * na žádný řádek jejího účtu nedostaly (v deníku by tiše chyběly), nebo když položce, která se nemění, vzala
     * její řádek jiná se stejnými dosavadními dimenzemi.
     *
     * @param array<string,array<string,mixed>> $groups {@see assign()}
     * @param list<array<string,mixed>> $items
     * @param array<int,int> $header
     * @param array<int,int> $previousHeader
     * @param array<int,mixed> $documentChange
     */
    private static function pairNeedsSplit(array $groups, array $items, array $header, array $previousHeader, array $documentChange): bool
    {
        $keys = array_map(static fn (array $item): array
            => [self::key(self::merge($previousHeader, $item['previous'] ?? $item['dims'])), self::key(self::merge($header, $item['dims']))], $items);
        foreach ($keys as $i => [$before, $after]) {
            $own = array_filter($groups, static fn (array $group): bool => $group['items'][$i] ?? false);
            // Položka bez známého účtu, nebo účtovaná jinam, než by ji účtovalo MyÚčto, může být na kterémkoli řádku.
            $candidates = $own !== [] ? $own : array_filter($groups, static fn (array $group): bool => isset($group['items'][$i]));
            if ($candidates !== [] && !array_any($candidates, static fn (array $group): bool => self::carriesItem($group, $keys, $before, $after, $documentChange))) return true;
        }
        return false;
    }

    /**
     * Nesou řádky účtu položku, jejíž dimenze se změnily z `$before` na `$after`?
     *
     * @param array{single:bool, items:array<int,bool>, cents:array<int,int>|null, choices:list<array<int,int>>, lines:list<array{0:string,1:?string,2:int}>} $group
     * @param list<array{0:string,1:string}> $keys položka => dimenze před změnou a po ní
     * @param array<int,mixed> $documentChange
     */
    private static function carriesItem(array $group, array $keys, string $before, string $after, array $documentChange): bool
    {
        if ($group['single']) return true;
        $lines = $group['lines'];
        $keys = array_intersect_key($keys, $group['items']);
        $sum = static fn (\Closure $filter): int => array_sum(array_column(array_filter($lines, $filter), 2));
        if ($before === $after) {
            return !array_any($lines, static fn (array $line): bool => $line[0] === $before && $line[1] !== null && $line[1] !== $before)
                || array_any($lines, static fn (array $line): bool => $line[1] === $before);
        }
        // Řádek bez přiřazení dostane změněné typy, jen když je mají všechny položky účtu stejné.
        if (array_any($lines, static fn (array $line): bool => $line[1] === null)
            && count(array_unique(array_map(static fn (array $dims): string => self::key(array_intersect_key($dims, $documentChange)), $group['choices']))) === 1) return true;
        $cents = $group['cents'];
        $booked = static fn (\Closure $filter): int => $cents === null ? 0 : abs(array_sum(array_intersect_key($cents, array_filter($keys, $filter))));
        $rounding = count($lines) + count($keys);
        // Řádky nové hodnoty dávají přesně částku jejích položek, třeba po srovnání v deníku.
        if ($cents !== null && abs($sum(static fn (array $line): bool => ($line[1] ?? $line[0]) === $after)
            - $booked(static fn (array $key): bool => $key[1] === $after)) <= $rounding) return true;
        $known = array_flip(array_column($keys, 0));
        // Řádek, který přešel se svou položkou, nebo novou hodnotu nesl už předem a jiné položce nepatří.
        $moved = static fn (array $line): bool => $line[1] === $after && ($line[0] === $before || !isset($known[$line[0]]));
        if (!array_any($lines, $moved)) return false;
        if ($cents === null) return true;
        // Stejnou změnu má víc položek a řádek některé z nich leží jinde: chybí celá její částka.
        $same = static fn (array $key): bool => $key === [$before, $after];
        $missing = $booked($same) - $sum($moved);
        return $missing + $rounding < min(array_map('abs', array_intersect_key($cents, array_filter($keys, $same))));
    }

    /**
     * Doplní `$released` o hodnoty, které řádku dal doklad (původ `document:`), ať je určoval teď, nebo při
     * některém dřívějším uložení, které se do stornovaného páru nepromítlo. Ruční hodnota řádku se neuvolní.
     *
     * @param array<int,int|list<?int>|null> $released
     * @return array<int,list<?int>>
     */
    private static function withDocumentValues(array $released, array $dims, array $splits, array $origins, array $splitOrigins): array
    {
        $out = array_map(static fn (int|array|null $values): array => is_array($values) ? $values : [$values], $released);
        $fromDocument = static fn (array $origin): bool => ($origin['origin'] ?? null) === 'explicit' && str_starts_with((string) ($origin['ref'] ?? ''), 'document:');
        foreach ($dims as $typeId => $valueId) {
            if ($fromDocument((array) ($origins[$typeId] ?? []))) $out[$typeId][] = (int) $valueId;
        }
        foreach ($splits as $typeId => $shares) {
            if (array_all(array_keys($shares), static fn (int $valueId): bool => $fromDocument((array) ($splitOrigins[$typeId][$valueId] ?? [])))) $out[$typeId][] = null;
        }
        return $out;
    }

    /**
     * Dimenze řádku, které nezadal uživatel (výchozí hodnota účtu, pravidla, modulu), ve tvaru
     * `$released`. Ruční (`explicit`) a nezjištěný původ (`unknown`, starší data) se nevrací.
     *
     * @param array<int,int> $dims typ => hodnota
     * @param array<int,array<string,mixed>> $origins typ => původ
     * @return array<int,int>
     */
    public static function defaultValues(array $dims, array $origins): array
    {
        return array_filter($dims, static fn (int $typeId): bool
            => !in_array($origins[$typeId]['origin'] ?? 'unknown', ['explicit', 'unknown'], true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Řádek převzatého zaúčtování po změně dokladu. Hodnotu, kterou řádek už nese, přepíše jen typ
     * změněný tímto uložením, a jen
     *   • hodnotou, kterou doklad sám teď určuje (hlavička nebo položka), nebo
     *   • když řádek nesl hodnotu, kterou doklad určoval před změnou (odebraný typ zmizí, případně
     *     ho nahradí výchozí hodnota klienta, zakázky či produktu).
     * Jinak zůstává převzatá hodnota: řádek smí nést i středisko, se kterým se hlavička rozchází.
     * Výchozí hodnotu zakázky, klienta či produktu, kterou řádku dalo MyÚčto, určí znovu dnešní nastavení
     * (`$refreshDefaults`), stejně jako u vlastního zápisu.
     * Typ, který řádek nemá, se při změně dokladu doplní jako u vlastního zápisu. Výjimku má řádek, který nejde přiřadit
     * k položce: typ, který položky určují různě, mu zůstane, jak byl ({@see restampLocked()}).
     *
     * @param array<string,mixed> $line řádek s dimenzemi podle dokladu
     * @param array<int,int> $dims dosavadní hodnoty řádku
     * @param array<int,array<int,float>> $splits
     * @param array<int,mixed> $origins
     * @param array<int,mixed> $splitOrigins
     * @param array<int,array{before:list<?int>, after:list<?int>}> $documentChange změněný typ => vlastní hodnoty dokladu
     *        (hlavička i položky) před uložením a po něm, null = rozpad
     * @return array<string,mixed>
     */
    public static function takenOverLine(array $line, array $dims, array $splits, array $origins, array $splitOrigins, array $documentChange, bool $refreshDefaults = true): array
    {
        foreach (array_keys($dims + $splits) as $typeId) {
            if ($refreshDefaults && ($origins[$typeId]['origin'] ?? array_first($splitOrigins[$typeId] ?? [])['origin'] ?? null) === 'entity_default') continue;
            $change = $documentChange[$typeId] ?? null;
            if ($change !== null) {
                $assigned = isset($line['dimensions'][$typeId]) ? [(int) $line['dimensions'][$typeId]]
                    : (isset($line['dimension_splits'][$typeId]) ? [null] : []);
                if ($assigned !== [] && in_array($assigned[0], $change['after'], true)) continue;
                if (in_array(isset($dims[$typeId]) ? (int) $dims[$typeId] : null, $change['before'], true)) continue;
            }
            unset($line['dimensions'][$typeId], $line['dimension_origins'][$typeId], $line['dimension_splits'][$typeId], $line['dimension_split_origins'][$typeId]);
            if (isset($dims[$typeId])) {
                $line['dimensions'][$typeId] = (int) $dims[$typeId];
                $line['dimension_origins'][$typeId] = $origins[$typeId] ?? DimensionAssignmentOrigin::normalize();
            } else {
                $line['dimension_splits'][$typeId] = $splits[$typeId];
                $line['dimension_split_origins'][$typeId] = $splitOrigins[$typeId] ?? [];
            }
        }
        return $line;
    }

    /**
     * Řádek s jedním typem v původním stavu ze zápisu (mapy id řádku => typ => hodnota, resp. původ).
     *
     * @param array<string,mixed> $line
     * @return array<string,mixed>
     */
    private static function withOriginalType(array $line, int $typeId, array $dims, array $splits, array $origins, array $splitOrigins): array
    {
        $lineId = (int) $line['id'];
        foreach (['dimensions' => $dims, 'dimension_splits' => $splits, 'dimension_origins' => $origins, 'dimension_split_origins' => $splitOrigins] as $field => $original) {
            unset($line[$field][$typeId]);
            if (isset($original[$lineId][$typeId])) $line[$field][$typeId] = $original[$lineId][$typeId];
        }
        return $line;
    }

    /**
     * Sejme z převzatého řádku Činnost odvozenou implikací, když z něj zmizela hodnota, ze které byla
     * odvozená; odvodí se pak znovu z nové hodnoty. Beze změny zdroje zůstává: mapování se mohlo od
     * zaúčtování změnit nebo zrušit a uložení jiného typu nesmí řádek přeřadit do jiné činnosti.
     *
     * @param array<string,mixed> $line
     * @param array<int,int> $dims dosavadní hodnoty řádku
     * @param array<int,array<int,float>> $splits
     * @return array<string,mixed>
     */
    private function withoutStaleDerived(array $line, int $typeId, array $dims, array $splits): array
    {
        $origin = $line['dimension_origins'][$typeId] ?? null;
        if (!isset($line['dimensions'][$typeId])) {
            $byValue = $line['dimension_split_origins'][$typeId] ?? [];
            if (!isset($line['dimension_splits'][$typeId]) || array_any($byValue, static fn (array $o): bool => ($o['origin'] ?? null) !== 'derived')) return $line;
            $origin = array_first($byValue);
        }
        $source = $this->derivedSource($origin ?? []);
        if ($source === null) return $line;
        [$sourceType, $valueId] = $source;
        $before = $dims[$sourceType] ?? $splits[$sourceType] ?? null;
        $now = $line['dimensions'][$sourceType] ?? $line['dimension_splits'][$sourceType] ?? null;
        // Zdroj, který řádek nenesl jako dimenzi (textové středisko), nahradí až jiná hodnota téhož typu.
        if ($before != $now && ($before !== null || ($now !== null && $now !== $valueId))) {
            unset($line['dimensions'][$typeId], $line['dimension_origins'][$typeId], $line['dimension_splits'][$typeId], $line['dimension_split_origins'][$typeId]);
        }
        return $line;
    }

    /** @var array<int,int> hodnota dimenze => její typ */
    private array $valueTypes = [];

    /**
     * Zdroj Činnosti odvozené implikací: typ a hodnota (null = rozpad typu). Rozumí odkazu ze zaúčtování
     * i z hromadného zařazení podkladů (`j6_bulk:<dávka>:implication:…`).
     *
     * @param array{origin?:string, ref?:?string} $origin
     * @return ?array{0:int, 1:?int}
     */
    private function derivedSource(array $origin): ?array
    {
        if (($origin['origin'] ?? null) !== 'derived' || preg_match('/(?:^|:)implication:(type:)?(\d+)$/D', (string) ($origin['ref'] ?? ''), $m) !== 1) return null;
        $id = (int) $m[2];
        if ($m[1] !== '') return [$id, null];
        if (!isset($this->valueTypes[$id])) {
            $stmt = $this->db->pdo()->prepare('SELECT type_id FROM dimension_values WHERE id = ?');
            $stmt->execute([$id]);
            $this->valueTypes[$id] = (int) $stmt->fetchColumn();
        }
        return $this->valueTypes[$id] === 0 ? null : [$this->valueTypes[$id], $id];
    }

    /** Původ hodnoty přenesené z převzatého zaúčtování do nového zápisu dokladu ({@see carryTakenOver()}). */
    public const TAKEN_OVER_REF = 'taken_over';

    /**
     * Hodnoty z původního programu, které má nový zápis dokladu převzít ({@see carryTakenOver()}).
     * Účtotvorná dimenze mezi nimi není: účet nového řádku určuje doklad a odebranou hodnotu by jinak
     * nešlo z dokladu nikdy dostat pryč. Null = není co přenášet (každý nativní doklad).
     *
     * @param list<int> $entryIds původní zápisy dokladu
     * @param array<string,string> $singleAnalytics
     * @return ?array{system:array<int,?string>, activity:int, groups:array<int,int>, lines:array<int,array<string,mixed>>}
     */
    private function takenOverSource(int $supplierId, string $sourceType, int $sourceId, array $entryIds, ?string $entryDate, array $singleAnalytics): ?array
    {
        $lock = $this->db->pdo()->inTransaction();
        $group = new \MyInvoice\Service\Accounting\DocumentPostingGroup($this->db);
        $entries = $group->sourceEntries($supplierId, $sourceType, $sourceId, $lock);
        $assignments = new DimensionAssignmentRepository($this->db);
        $history = array_any($entries, static fn (array $entry): bool => $entry['taken_over']);
        $all = [];
        $allOrigins = [];
        $values = [];
        foreach ($entryIds as $entryId) {
            $takenOver = !empty($entries[$entryId]['taken_over']);
            $cells = [];
            $origins = $assignments->entryLineOrigins($supplierId, $entryId, $lock);
            foreach ($assignments->entryLineDimensions($supplierId, $entryId, $lock) as $lineId => $dims) {
                foreach ($dims as $typeId => $valueId) $cells[$lineId][$typeId] = ['value' => (int) $valueId, 'origin' => $origins[$lineId][$typeId] ?? []];
            }
            $splitOrigins = $assignments->entryLineSplitOrigins($supplierId, $entryId, $lock);
            foreach ($assignments->entryLineSplits($supplierId, $entryId, $lock) as $lineId => $byType) {
                foreach ($byType as $typeId => $shares) $cells[$lineId][$typeId] = ['value' => $shares, 'origin' => array_first($splitOrigins[$lineId][$typeId] ?? []) ?? []];
            }
            foreach ($cells as $lineId => $byType) {
                foreach ($byType as $typeId => $cell) {
                    $all[$lineId][$typeId] = $cell['value'];
                    $allOrigins[$lineId][$typeId] = $cell['origin'];
                    if (self::carries($cell['origin'], $takenOver, $history)) $values[$lineId][$typeId] = $cell;
                }
            }
        }
        // Doklad s převzatou historií i bez přenášených hodnot: původní řádky dokládají, co už v účetnictví nese.
        if ($all === [] || ($values === [] && !$history)) return null;
        $typeIds = array_keys(array_replace(...array_values($all)));
        $marks = implode(',', array_fill(0, count($typeIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id, system_key, drives_accounts FROM dimension_types WHERE id IN ({$marks})");
        $stmt->execute($typeIds);
        $types = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $system = array_column(array_filter($types, static fn (array $type): bool => !(bool) $type['drives_accounts']), 'system_key', 'id');
        $activityType = (int) (array_find($types, static fn (array $type): bool => $type['system_key'] === 'activity')['id'] ?? 0);
        // Nové řádky ještě neprošly směrováním účtů, původní ano: porovnává se společná syntetika.
        $groups = $entryDate === null ? [] : (new DimensionAccountRouter($this->db))->siblingAccounts($supplierId, $entryDate, $singleAnalytics, $lock);
        $lines = [];
        foreach ($group->lines($supplierId, $entryIds, $lock) as $old) {
            $lineId = (int) $old['id'];
            $lines[$lineId] = ['account' => $groups[(int) $old['account_id']] ?? (int) $old['account_id'],
                'side' => (string) $old['side'], 'red' => (bool) $old['is_red_storno'], 'cents' => JournalLineAmount::cents((string) $old['amount']),
                'all' => $all[$lineId] ?? [], 'origins' => $allOrigins[$lineId] ?? [], 'cells' => array_intersect_key($values[$lineId] ?? [], $system)];
        }
        return ['system' => $system, 'activity' => $activityType, 'groups' => $groups, 'lines' => $lines];
    }

    /**
     * Přeúčtování dokladu sestaví zápis znovu z dokladu. Hodnoty z původního programu, které doklad
     * neukazuje, by tím zmizely, proto se přenesou na odpovídající nové řádky: řádek se stejným účtem,
     * stranou a částkou převezme hodnoty doslova (z více stejných ten, který se nejvíc shoduje s dimenzemi
     * dokladu); sloučený nebo rozdělený řádek jen typy, ve kterých se všechny zbylé původní řádky účtu
     * shodují; řádek s jiným účtem jen od jediného řádku se stejnou stranou a částkou. Typ, který určil
     * doklad, se nemění, výchozí hodnotu převzatá přebije. Systémové typy (činnost, druh, daňový režim)
     * na sobě závisí, takže se přenesou jen všechny, nebo žádný.
     *
     * Běží hned po razítku dokladu: odvození Činnosti, pravidla, textové středisko, směrování účtů i dvojice
     * jednoduchého zápisu tak pracují už s výslednými hodnotami.
     *
     * @param list<array<string,mixed>> $resolved
     * @param array{system:array<int,?string>, activity:int, groups:array<int,int>, lines:array<int,array<string,mixed>>} $source
     * @return list<array<string,mixed>>
     */
    private function carryTakenOver(array $resolved, array $source): array
    {
        $pool = $source['lines'];
        $system = $source['system'];
        $account = static fn (array $line): int => $source['groups'][(int) $line['account_id']] ?? (int) $line['account_id'];
        $movement = static fn (array $line): string => $line['side'] . '|' . (int) (bool) ($line['is_red_storno'] ?? false) . '|' . JournalLineAmount::cents($line['amount']);
        // Typy, kterými se liší nové řádky téhož účtu: razítko ho podle nich rozdělilo mezi položky dokladu.
        // Řádek bez hodnoty je taky položka (bez zakázky). Výchozí hodnota se nepočítá, převzatá ji přebije.
        $values = [];
        $accountKey = static fn (array $line): string => $account($line) . '|' . $line['side'] . '|' . (int) (bool) ($line['is_red_storno'] ?? false);
        $itemValues = static fn (array $line): array => array_filter(($line['dimensions'] ?? []) + ($line['dimension_splits'] ?? []), static fn (int $typeId): bool
            => !str_ends_with((string) (($line['dimension_origins'][$typeId] ?? array_first($line['dimension_split_origins'][$typeId] ?? []))['origin'] ?? ''), '_default'), ARRAY_FILTER_USE_KEY);
        foreach ($resolved as $i => $line) $values[$accountKey($line)][$i] = $itemValues($line);
        $items = $itemTypes = [];
        foreach ($values as $key => $group) {
            foreach (array_keys(array_replace(...array_values($group))) as $typeId) {
                $byLine = array_map(static fn (array $dims): mixed => $dims[$typeId] ?? null, $group);
                if (count(array_unique(array_map(json_encode(...), $byLine))) < 2) continue;
                $itemTypes[$key][] = $typeId;
                foreach ($byLine as $i => $value) $items[$i][$typeId] = $value;
            }
        }
        $conflicts = static fn (int $i, array $old): bool => array_any($items[$i] ?? [], static fn (mixed $value, int $typeId): bool => ($old['all'][$typeId] ?? null) != $value);
        $carried = [];
        foreach ($resolved as $i => $line) {
            // Řádek už spárovaný s původním ({@see withPostedDimensions()}); díl rozděleného řádku má jinou částku.
            $id = $line['posted_line'] ?? null;
            unset($resolved[$i]['posted_line']);
            if ($id === null || !isset($pool[$id]) || $pool[$id]['cents'] !== JournalLineAmount::cents($line['amount']) || $conflicts($i, $pool[$id])) continue;
            $carried[$i] = ['cells' => $pool[$id]['cells'], 'ids' => [$id]];
            unset($pool[$id]);
        }
        $oldKey = static fn (array $old): string => $old['account'] . '|' . $old['side'] . '|' . (int) $old['red'];
        $itemKey = static function (array $dims, array $types): string {
            if ($types === []) return '';
            $values = [];
            foreach ($types as $typeId) {
                $value = $dims[$typeId] ?? null;
                if (is_array($value)) ksort($value);
                $values[] = $value;
            }
            return json_encode($values, JSON_THROW_ON_ERROR);
        };
        $original = $targets = [];
        foreach ($pool as $id => $old) {
            $key = $oldKey($old);
            $original[$key . '|' . $old['cents'] . '|' . $itemKey($old['all'], $itemTypes[$key] ?? [])][] = $id;
        }
        foreach (array_diff_key($resolved, $carried) as $i => $line) {
            $key = $accountKey($line);
            $targets[$key . '|' . JournalLineAmount::cents($line['amount']) . '|' . $itemKey($items[$i] ?? [], $itemTypes[$key] ?? [])][] = $i;
        }
        foreach ($targets as $key => $positions) {
            $ranked = [];
            $line = $resolved[$positions[0]];
            foreach ($original[$key] ?? [] as $id) {
                $score = 0;
                foreach ($line['dimensions'] ?? [] as $typeId => $valueId) {
                    if (isset($pool[$id]['all'][$typeId])) $score += $pool[$id]['all'][$typeId] === (int) $valueId ? 1 : -1;
                }
                $ranked[$score][] = $id;
            }
            krsort($ranked);
            $offset = 0;
            foreach ($ranked as $ids) {
                if (!isset($positions[$offset])) break;
                if (count($ids) > count($positions) - $offset) {
                    $cells = array_map(static fn (int $id): array => $pool[$id]['cells'], $ids);
                    $common = ['cells' => self::commonCells($cells, $system), 'ids' => $ids];
                    foreach (array_slice($positions, $offset) as $i) $carried[$i] = $common;
                    foreach ($ids as $id) unset($pool[$id]);
                    break;
                }
                sort($ids);
                foreach ($ids as $id) {
                    $carried[$positions[$offset++]] = ['cells' => $pool[$id]['cells'], 'ids' => [$id]];
                    unset($pool[$id]);
                }
            }
        }
        // Změněná částka položky: řádek převezme, na čem se shodují zbylé původní řádky téže položky.
        // Nezměnily-li se částky účtu, změnila se jen hodnota položky: řádek si nechá svůj původní řádek.
        $amounts = [[], []];
        foreach ($resolved as $line) $amounts[0][$accountKey($line)][] = JournalLineAmount::cents($line['amount']);
        foreach ($source['lines'] as $old) $amounts[1][$oldKey($old)][] = $old['cents'];
        foreach ($amounts as &$byAccount) array_walk($byAccount, static function (array &$cents): void { sort($cents); });
        unset($byAccount);
        $takeLate = static function (bool $unchangedOnly) use (&$carried, &$pool, $resolved, $oldKey, $accountKey, $amounts): void {
            $available = [];
            foreach (array_reverse($pool, true) as $id => $old) $available[$oldKey($old)][$old['cents']][] = $id;
            foreach (array_diff_key($resolved, $carried) as $i => $line) {
                $key = $accountKey($line);
                if ($unchangedOnly && $amounts[0][$key] !== ($amounts[1][$key] ?? null)) continue;
                $cents = JournalLineAmount::cents($line['amount']);
                if (empty($available[$key][$cents])) continue;
                $id = array_pop($available[$key][$cents]);
                $carried[$i] = ['cells' => $pool[$id]['cells'], 'ids' => [$id]];
                unset($pool[$id]);
            }
        };
        $takeLate(true);
        $byItem = [];
        foreach ($pool as $id => $old) {
            $key = $oldKey($old);
            if (isset($itemTypes[$key])) $byItem[$key][$itemKey($old['all'], $itemTypes[$key])][$id] = $old;
        }
        foreach (array_diff_key($items, $carried) as $i => $dims) {
            $key = $accountKey($resolved[$i]);
            $same = $byItem[$key][$itemKey($dims, $itemTypes[$key])] ?? [];
            if ($same === []) continue;
            $carried[$i] = ['cells' => self::commonCells(array_column($same, 'cells'), $system), 'ids' => array_keys($same)];
            foreach ($same as $id => $_) unset($pool[$id]);
        }
        $takeLate(false);
        $byAccount = [];
        foreach ($pool as $id => $old) $byAccount[$oldKey($old)][$id] = $old;
        $moved = [];
        foreach ($values as $key => $group) {
            $remaining = array_diff_key($group, $carried);
            if ($remaining === []) continue;
            $same = $byAccount[$key] ?? [];
            if ($same === []) {
                foreach ($remaining as $i => $_) $moved[$movement($resolved[$i])][] = $i;
                continue;
            }
            foreach ($same as $id => $_) unset($pool[$id]);
            if (count($remaining) > 1) {
                $total = array_sum(array_map(static fn (int $i): int => JournalLineAmount::cents($resolved[$i]['amount']), array_keys($remaining)));
                if ($total !== array_sum(array_column($same, 'cents'))) continue;
            }
            $common = ['cells' => self::commonCells(array_column($same, 'cells'), $system), 'ids' => array_keys($same)];
            foreach ($remaining as $i => $_) $carried[$i] = $common;
        }
        $byMovement = [];
        foreach ($pool as $id => $old) $byMovement[$old['side'] . '|' . (int) $old['red'] . '|' . $old['cents']][] = $id;
        foreach ($moved as $key => $positions) {
            $candidates = $byMovement[$key] ?? [];
            if ($candidates === []) continue;
            $matches = $byTypes = [];
            foreach ($positions as $i) {
                $ids = $candidates;
                if (isset($items[$i]) && (count($ids) > 1 || count($positions) > 1)) {
                    $types = array_keys($items[$i]);
                    $typeKey = implode('|', $types);
                    if (!isset($byTypes[$typeKey])) {
                        foreach ($candidates as $id) $byTypes[$typeKey][$itemKey($pool[$id]['all'], $types)][] = $id;
                    }
                    $ids = $byTypes[$typeKey][$itemKey($items[$i], $types)] ?? [];
                }
                if (count($ids) === 1) $matches[$ids[0]][] = $i;
            }
            foreach ($matches as $id => $rows) {
                if (count($rows) === 1) $carried[$rows[0]] = ['cells' => $pool[$id]['cells'], 'ids' => [$id]];
            }
        }
        foreach ($carried as $i => ['cells' => $cells, 'ids' => $ids]) {
            $line = $resolved[$i];
            $own = static function (int $typeId) use (&$line): mixed {
                $origin = $line['dimension_origins'][$typeId] ?? array_first($line['dimension_split_origins'][$typeId] ?? []);
                return str_ends_with((string) ($origin['origin'] ?? ''), '_default') ? null : ($line['dimensions'][$typeId] ?? $line['dimension_splits'][$typeId] ?? null);
            };
            if (array_any($cells, static fn (array $cell, int $typeId): bool => $system[$typeId] !== null && $own($typeId) !== null && $own($typeId) != $cell['value'])) {
                $cells = array_filter($cells, static fn (int $typeId): bool => $system[$typeId] === null, ARRAY_FILTER_USE_KEY);
            }
            // Odvozená Činnost až po svém zdroji: platí, jen když ho řádek nese dál.
            uasort($cells, static fn (array $a, array $b): int => (($a['origin']['origin'] ?? '') === 'derived') <=> (($b['origin']['origin'] ?? '') === 'derived'));
            foreach ($cells as $typeId => $cell) {
                if ($own($typeId) !== null) continue;
                $origin = ['origin' => 'module', 'ref' => self::TAKEN_OVER_REF];
                if (($cell['origin']['origin'] ?? null) === 'derived') {
                    $origin = $cell['origin'];
                    if (($derived = $this->derivedSource($origin)) !== null) {
                        // Zdroj nahrazený nebo odebraný na dokladu Činnost bere s sebou. Sloučené řádky s různými
                        // zdroji, ale stejnou Činností o zdroj přijdou, Činnost platí pro všechny.
                        $old = array_map(static fn (int $id): mixed => $source['lines'][$id]['all'][$derived[0]] ?? null, $ids);
                        $now = $line['dimensions'][$derived[0]] ?? $line['dimension_splits'][$derived[0]] ?? null;
                        $agrees = $now !== null
                            ? array_any($old, static fn (mixed $value): bool => $value == $now) || $now === $derived[1]
                            : array_all($old, static fn (mixed $value): bool => $value === null) || count(array_unique($old, SORT_REGULAR)) > 1;
                        if (!$agrees) continue;
                    }
                }
                unset($line['dimensions'][$typeId], $line['dimension_origins'][$typeId], $line['dimension_splits'][$typeId], $line['dimension_split_origins'][$typeId]);
                if (is_array($cell['value'])) {
                    $line['dimension_splits'][$typeId] = $cell['value'];
                    $line['dimension_split_origins'][$typeId] = array_fill_keys(array_keys($cell['value']), $origin);
                } else {
                    $line['dimensions'][$typeId] = $cell['value'];
                    $line['dimension_origins'][$typeId] = $origin;
                }
            }
            // Původní řádky pro {@see withoutForeignSystemTypes()}.
            $line['dimension_carry_lines'] = $ids;
            $resolved[$i] = $line;
        }
        return $resolved;
    }

    /**
     * Hodnoty, na kterých se shodují všechny původní řádky; systémové typy jen všechny, nebo žádný.
     *
     * @param non-empty-list<array<int,array{value:mixed, origin:array<string,mixed>}>> $sets
     * @param array<int,?string> $system
     * @return array<int,array{value:mixed, origin:array<string,mixed>}>
     */
    private static function commonCells(array $sets, array $system): array
    {
        $common = array_shift($sets);
        $dropSystem = false;
        foreach ($sets as $set) {
            foreach (array_keys($common + $set) as $typeId) {
                if (isset($common[$typeId], $set[$typeId]) && $common[$typeId]['value'] == $set[$typeId]['value']) continue;
                unset($common[$typeId]);
                $dropSystem = $dropSystem || $system[$typeId] !== null;
            }
        }
        return $dropSystem ? array_filter($common, static fn (int $typeId): bool => $system[$typeId] === null, ARRAY_FILTER_USE_KEY) : $common;
    }

    /** @var array<int,list<int>> firma => typy */
    private array $dependentTypes = [];

    /**
     * Systémové typy závislé na Činnosti (druh činnosti, daňový režim), které neurčují účet.
     *
     * @return list<int>
     */
    private function dependentSystemTypes(int $supplierId): array
    {
        if (!isset($this->dependentTypes[$supplierId])) {
            $stmt = $this->db->pdo()->prepare("SELECT id FROM dimension_types WHERE supplier_id = ? AND system_key IS NOT NULL AND system_key <> 'activity' AND drives_accounts = 0");
            $stmt->execute([$supplierId]);
            $this->dependentTypes[$supplierId] = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        return $this->dependentTypes[$supplierId];
    }

    /**
     * Druh činnosti a daňový režim patří k Činnosti původního řádku. Dostal-li řádek po odvození a pravidlech
     * jinou, přenesené hodnoty se zahodí, jinak by vznikla kombinace, kterou nikdo nezadal.
     *
     * @param list<array<string,mixed>> $resolved
     * @param array{system:array<int,?string>, activity:int, lines:array<int,array<string,mixed>>} $source
     * @return list<array<string,mixed>>
     */
    private static function withoutForeignSystemTypes(array $resolved, array $source): array
    {
        $activity = $source['activity'];
        if ($activity === 0) return $resolved;
        foreach ($resolved as $i => $line) {
            $old = array_filter(array_map(static fn (int $id): mixed => $source['lines'][$id]['all'][$activity] ?? null, $line['dimension_carry_lines'] ?? []));
            $now = $line['dimensions'][$activity] ?? $line['dimension_splits'][$activity] ?? null;
            if ($old === [] || array_any($old, static fn (mixed $value): bool => $value == $now)) continue;
            foreach ($source['system'] as $typeId => $key) {
                $origin = $line['dimension_origins'][$typeId] ?? array_first($line['dimension_split_origins'][$typeId] ?? []);
                if ($key === null || $typeId === $activity || ($origin['ref'] ?? null) !== self::TAKEN_OVER_REF) continue;
                unset($resolved[$i]['dimensions'][$typeId], $resolved[$i]['dimension_origins'][$typeId], $resolved[$i]['dimension_splits'][$typeId], $resolved[$i]['dimension_split_origins'][$typeId]);
            }
        }
        return $resolved;
    }

    /**
     * Řádky, které se od původního zápisu nezměnily, dostanou jeho dimenze jako stávající, aby je razítko znovu
     * nerozdělilo podle položek ({@see assign()}). Platí jen pro celou skupinu: změnila-li se částka některého
     * řádku účtu, náhodná shoda jiného nic nedokazuje a účet se rozdělí podle položek nově. Řádek přeúčtovaný
     * na jiný účet se pozná, jen když na jeho straně sedí všechny zbylé částky.
     *
     * Porovnávají se jen typy, které určuje doklad; výchozí hodnotu, kterou převzatý řádek nemá, neporovnává.
     *
     * @param list<array<string,mixed>> $lines
     * @param array{groups:array<int,int>, lines:array<int,array<string,mixed>>} $source
     * @param array<int,int> $header
     * @param list<array<string,mixed>> $items
     * @param array<int,array<string,mixed>> $headerOrigins
     * @param list<array<int,float>> $splits rozpady dokladu, na které odkazují záporné hodnoty
     * @return list<array<string,mixed>>
     */
    private static function withPostedDimensions(array $lines, array $source, array $header, array $items, array $headerOrigins, array $splits, \Closure $isItemAccount, ?\Closure $itemAmounts): array
    {
        $new = [];
        foreach ($lines as $i => $line) {
            unset($lines[$i]['current_dimensions'], $lines[$i]['current_dimension_origins'], $lines[$i]['split_siblings']);
            $new[$i] = ['account' => $source['groups'][(int) $line['account_id']] ?? (int) $line['account_id'], 'side' => (string) $line['side'],
                'red' => (bool) ($line['is_red_storno'] ?? false), 'cents' => JournalLineAmount::cents($line['amount']), 'posted_to' => (int) $line['account_id']];
        }
        $side = static fn (array $l): string => $l['side'] . '|' . (int) $l['red'];
        $account = static fn (array $l): string => $l['account'] . '|' . $side($l);
        $siblings = array_count_values(array_map($account, $source['lines']));
        $old = $source['lines'];
        $pairs = [];
        foreach ([$account, $side] as $group) {
            $oldGroups = $newGroups = [];
            foreach ($old as $id => $l) $oldGroups[$group($l)][$id] = $l['cents'];
            foreach (array_diff_key($new, $pairs) as $i => $l) $newGroups[$group($l)][$i] = $l['cents'];
            foreach ($newGroups as $key => $cents) {
                $posted = $oldGroups[$key] ?? [];
                [$a, $b] = [array_values($cents), array_values($posted)];
                sort($a);
                sort($b);
                if ($a !== $b) continue;
                // Částky ve stejném pořadí: přeúčtování mění účet, ne pořadí řádků.
                if (array_values($cents) === array_values($posted)) {
                    foreach (array_combine(array_keys($cents), array_keys($posted)) as $i => $id) {
                        $pairs[$i] = $id;
                        unset($old[$id]);
                    }
                    continue;
                }
                // Jinak nejdřív týž účet, zbytek podle částky.
                foreach ([true, false] as $sameAccount) {
                    foreach (array_diff_key($cents, $pairs) as $i => $amount) {
                        $ids = array_keys(array_filter($posted, static fn (int $c, int $id): bool => $c === $amount
                            && (!$sameAccount || $source['lines'][$id]['account'] === $new[$i]['account']), ARRAY_FILTER_USE_BOTH));
                        if ($ids === []) continue;
                        $pairs[$i] = $ids[0];
                        unset($posted[$ids[0]], $old[$ids[0]]);
                    }
                }
            }
        }
        $itemRows = [];
        foreach ($pairs as $i => $id) {
            $lines[$i]['posted_line'] = $id;
            [$lines[$i]['current_dimensions'], $lines[$i]['current_dimension_origins']] = self::lineCombo(
                $source['lines'][$id]['all'], $source['lines'][$id]['origins'], $header, $items, $headerOrigins, $splits);
            $lines[$i]['split_siblings'] = $siblings[$account($source['lines'][$id])];
        }
        foreach ($new as $i => $l) {
            if (!$isItemAccount((int) $lines[$i]['account_id'])) continue;
            $itemRows[] = ['account' => $l['account'], 'posted_to' => (int) $lines[$i]['account_id'], 'side' => $l['side'], 'cents' => $l['cents'] * ($l['red'] ? -1 : 1), 'dims' => $lines[$i]['current_dimensions'] ?? null];
        }
        $amounts = $itemRows === [] || $itemAmounts === null ? null : $itemAmounts();
        $match = self::itemTotalsMatch($itemRows, $header, $items, $isItemAccount, $amounts);
        foreach ($pairs as $i => $id) {
            $matches = $match[$new[$i]['account'] . '|' . $new[$i]['side']] ?? null;
            if ($matches === false) {
                unset($lines[$i]['current_dimensions'], $lines[$i]['current_dimension_origins'], $lines[$i]['split_siblings']);
            } elseif ($matches === true) {
                // Součty prokazují, že řádky nesou své položky, i když je na každém účtu jen jedna.
                $lines[$i]['split_siblings'] = PHP_INT_MAX;
            }
        }
        // Řádky neodpovídají položkám, ale každá položka má svůj: hodnota se změnila na dokladu, řádek se nedělí.
        foreach (self::linesOfItems($new, $match, $items, $amounts) as $i => $item) {
            $lines[$i]['current_dimensions'] = self::merge($header, $item['dims']);
            $lines[$i]['current_dimension_origins'] = array_replace($headerOrigins, $item['origins'] ?? []);
            $lines[$i]['split_siblings'] = PHP_INT_MAX;
        }
        return $lines;
    }

    /**
     * Položky dokladu, které mají v deníku částku. Nulová položka (doprava zdarma) řádek nemá a její
     * kombinace by zabránila rozdělit řádek mezi ostatní.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private static function postedItems(array $items): array
    {
        $posted = array_values(array_filter($items, static fn (array $item): bool => abs($item['weight']) >= 0.005));
        return $posted === [] ? $items : $posted;
    }

    /**
     * Shodné rozpady hlavičky a položek pod jedním odkazem: položky se stejným rozpadem se v něm neliší.
     *
     * @param array<int,int> $header
     * @param list<array<string,mixed>> $items
     * @param list<array<int,float>> $splits
     * @return array{0:array<int,int>, 1:list<array<string,mixed>>}
     */
    private static function withSharedSplits(array $header, array $items, array $splits): array
    {
        $share = static function (array $dims) use ($splits): array {
            foreach ($dims as $typeId => $value) {
                if ($value >= 0) continue;
                $first = array_find_key($splits, static fn (array $shares): bool => DimensionAssignmentRepository::sameSplits([$typeId => $splits[-$value - 1]], [$typeId => $shares]));
                $dims[$typeId] = -((int) $first + 1);
            }
            return $dims;
        };
        return [$share($header), array_map(static fn (array $item): array => ['dims' => $share($item['dims'])] + $item, $items)];
    }

    /**
     * Řádky, které podle částek patří každý jedné položce dokladu (stejný počet, stejné částky).
     *
     * @param array<int,array{account:int, posted_to:int, side:string, red:bool, cents:int}> $lines
     * @param array<string,?bool> $match výsledek {@see itemTotalsMatch()}
     * @param list<array<string,mixed>> $items
     * @param ?array{rate:float, amounts:list<array<int,float>>} $amounts
     * @return array<int,array<string,mixed>> řádek => položka
     */
    private static function linesOfItems(array $lines, array $match, array $items, ?array $amounts): array
    {
        $sides = [];
        foreach ($lines as $i => $line) {
            if (array_key_exists($line['account'] . '|' . $line['side'], $match)) $sides[$line['side']][$i] = $line;
        }
        $out = [];
        foreach ($sides as $side => $rows) {
            if (count($rows) !== count($items) || !array_any($rows, static fn (array $row): bool => $match[$row['account'] . '|' . $side] === false)) continue;
            foreach (self::itemCents($items, $amounts) as $cents) {
                $free = $rows;
                $found = [];
                foreach ($cents as $k => $amount) {
                    $same = array_filter($free, static fn (array $row): bool => abs($row['cents'] - abs($amount)) <= 1);
                    $i = array_find_key($same, static fn (array $row): bool => in_array($items[$k]['account_id'], [$row['posted_to'], $row['account']], true)) ?? array_key_first($same);
                    if ($i === null) continue 2;
                    $found[$i] = $items[$k];
                    unset($free[$i]);
                }
                $out += $found;
                break;
            }
        }
        return $out;
    }

    /**
     * Částky položek v haléřích, jak je mohl zaúčtovat původní program: základ v Kč, náklad podle nároku
     * na odpočet, základ s celou daní.
     *
     * @param list<array<string,mixed>> $items
     * @param ?array{rate:float, amounts:list<array<int,float>>} $amounts
     * @return list<array<int,int>> pozice položky => haléře
     */
    private static function itemCents(array $items, ?array $amounts): array
    {
        $out = [array_map(static fn (array $item): int => (int) round($item['weight'] * ($amounts['rate'] ?? 1.0) * 100), $items)];
        foreach ($amounts['amounts'] ?? [] as $byItem) {
            if (array_any($items, static fn (array $item): bool => !isset($byItem[$item['item_id'] ?? 0]))) continue;
            $cents = array_map(static fn (array $item): int => (int) round($byItem[$item['item_id']] * 100), $items);
            if (!in_array($cents, $out, true)) $out[] = $cents;
        }
        return $out;
    }

    /**
     * Částky položek (haléře), za které je zápis zaúčtoval: ta z možností ({@see itemCents()}), jejíž součet dává
     * řádky účtu. Neodpovídá-li žádná, null.
     *
     * @param array<int,array<string,mixed>> $items
     * @return array<int,int>|null
     */
    private static function bookedCents(array $items, int $total): ?array
    {
        foreach (array_keys(array_first($items)['cents'] ?? []) as $variant) {
            $cents = array_map(static fn (array $item): int => $item['cents'][$variant], $items);
            if (abs(abs(array_sum($cents)) - $total) <= count($items)) return $cents;
        }
        return null;
    }

    /**
     * Dimenze řádku v podobě kombinace položek dokladu: jen typy, které doklad určuje, rozpad jako záporný
     * odkaz do rozpadů dokladu. Výchozí hodnotu, kterou převzatý řádek nemá, doplní z jediné odpovídající položky.
     *
     * @param array<int,mixed> $all typ => hodnota nebo rozpad
     * @param array<int,mixed> $origins
     * @param array<int,int> $header
     * @param list<array<string,mixed>> $items
     * @param array<int,array<string,mixed>> $headerOrigins
     * @param list<array<int,float>> $splits
     * @return array{0:array<int,int>, 1:array<int,mixed>}
     */
    private static function lineCombo(array $all, array $origins, array $header, array $items, array $headerOrigins, array $splits): array
    {
        $documentTypes = $header;
        foreach ($items as $item) $documentTypes += $item['dims'];
        $current = [];
        foreach (array_intersect_key($all, $documentTypes) as $typeId => $value) {
            if (is_array($value)) {
                $k = array_find_key($splits, static fn (array $shares): bool => DimensionAssignmentRepository::sameSplits([$typeId => $value], [$typeId => $shares]));
                // Rozpad, který doklad nezná: řádek žádné kombinaci položek neodpovídá.
                $value = $k === null ? 0 : -($k + 1);
            }
            $current[$typeId] = (int) $value;
        }
        $matches = [];
        foreach ($items as $item) {
            $dims = self::merge($header, $item['dims']);
            $itemOrigins = array_replace($headerOrigins, $item['origins'] ?? []);
            $defaults = array_filter($dims, static fn (int $typeId): bool => ($itemOrigins[$typeId]['origin'] ?? null) === 'entity_default', ARRAY_FILTER_USE_KEY);
            if (array_diff_key($current, $defaults) == array_diff_key($dims, $defaults)) $matches[self::key($dims)] = [$dims, $itemOrigins];
        }
        return count($matches) === 1 ? array_first($matches) : [$current, $origins];
    }

    /**
     * Odpovídají součty řádků podle kombinací dimenzí částkám položek dokladu? Posuzuje se každý účet zvlášť,
     * a když sám o sobě nesedí, všechny účty dohromady (původní program mohl položky účtovat jinam).
     *
     * Neshoda se hlásí, jen když řádky zachycují položky celé. Je-li část dokladu na rozvahovém účtu (zásoby,
     * majetek, časové rozlišení) nebo sedí jen jiný základ, porovnat se nedá.
     *
     * @param list<array{account:int, posted_to:int, side:string, cents:int, dims:?array<int,int>}> $rows řádky účtů, které nesou dimenze položek
     * @param array<int,int> $header
     * @param list<array<string,mixed>> $items
     * @param \Closure(int):bool $isItemAccount
     * @param ?array{rate:float, amounts:list<array<int,float>>} $amounts viz {@see itemCents()}
     * @return array<string,?bool> účet a strana => shoda; null = nelze posoudit
     */
    private static function itemTotalsMatch(array $rows, array $header, array $items, \Closure $isItemAccount, ?array $amounts): array
    {
        if ($items === [] || $rows === []) return [];
        $foreign = abs(($amounts['rate'] ?? 1.0) - 1.0) > 0.000001;
        $variants = self::itemCents($items, $amounts);
        $keys = array_map(static fn (array $item): string => self::key(self::merge($header, $item['dims'])), $items);
        $check = static function (array $rows, array $positions) use ($variants, $keys, $foreign): ?bool {
            if (count(array_unique(array_intersect_key($keys, $positions))) < 2) return null;
            $judged = false;
            // Haléřové vyrovnání na vlastním řádku k žádné položce nepatří.
            $large = array_filter($rows, static fn (array $row): bool => abs($row['cents']) > 100);
            foreach (count($large) === count($rows) ? [$rows] : [$rows, $large] as $set) {
                $cents = [];
                foreach ($set as $row) {
                    $key = $row['dims'] === null ? '?' : self::key(self::merge([], $row['dims']));
                    $cents[$key] = ($cents[$key] ?? 0) + ($row['side'] === 'debit' ? 1 : -1) * $row['cents'];
                }
                $total = array_sum($cents);
                foreach ($variants as $variant) {
                    $weights = [];
                    foreach (array_intersect_key($variant, $positions) as $k => $amount) $weights[$keys[$k]] = ($weights[$keys[$k]] ?? 0) + $amount;
                    $sum = array_sum($weights);
                    if ($total === 0 || $sum === 0) continue;
                    $rounding = count($set) + count($positions);
                    // Kurz zaúčtování se smí od kurzu dokladu mírně lišit, poměr položek ne.
                    $scale = $foreign && abs(abs($total / $sum) - 1) <= 0.05 ? $total / $sum : ($total <=> 0) * ($sum <=> 0);
                    $difference = abs($total - $scale * $sum);
                    if ($difference > $rounding + 100) continue;
                    $judged = true;
                    // Zaokrouhlení celého dokladu mohl původní program přidat ke kterékoli položce.
                    $rounding += $difference;
                    if (array_all(array_keys($cents + $weights), static fn (int|string $key): bool => abs(($cents[$key] ?? 0) - $scale * ($weights[$key] ?? 0)) <= $rounding)) return true;
                }
            }
            return $judged ? false : null;
        };
        $groups = [];
        foreach ($rows as $row) $groups[$row['account'] . '|' . $row['side']][] = $row;
        $whole = $check($rows, $items);
        if ($whole === null) {
            // Položka na rozvahovém účtu mezi těmito řádky není.
            $whole = $check($rows, array_filter($items, static fn (array $item): bool => $item['account_id'] === null || $isItemAccount($item['account_id'])));
        }
        $out = [];
        foreach ($groups as $key => $group) {
            $accounts = [$group[0]['account'], ...array_column($group, 'posted_to')];
            $own = array_filter($items, static fn (array $item): bool => $item['account_id'] === null || in_array($item['account_id'], $accounts, true));
            $out[$key] = $whole === true ? true : ($check($group, $own) ?? $whole);
        }
        return $out;
    }

    /**
     * Řádek zápisu pro {@see itemTotalsMatch()}.
     *
     * @param array<string,mixed> $row
     * @param array<int,int> $siblingAccount
     * @param array<int,int> $dims
     * @return array{account:int, posted_to:int, side:string, cents:int, dims:array<int,int>}
     */
    private static function itemRow(array $row, array $siblingAccount, array $dims): array
    {
        $account = (int) $row['account_id'];
        return ['account' => $siblingAccount[$account] ?? $account, 'posted_to' => $account, 'side' => (string) $row['side'],
            'cents' => JournalLineAmount::cents((string) $row['amount']) * (!empty($row['is_red_storno']) ? -1 : 1), 'dims' => $dims];
    }

    /**
     * Účty, na kterých řádek nese dimenze položek: náklady, výnosy a časově rozlišené služby ({@see assign()}).
     *
     * @param list<array<string,mixed>> $lines
     * @return \Closure(int):bool
     */
    private function itemAccountTest(int $supplierId, string $sourceType, ?string $entryDate, array $lines): \Closure
    {
        $types = $this->accountTypes($supplierId);
        $service = $this->serviceCostAccounts($supplierId, $sourceType, $entryDate, $lines);
        return static fn (int $accountId): bool => in_array($types[$accountId] ?? null, ['revenue', 'expense'], true) || isset($service[$accountId]);
    }

    /**
     * Činnost, kterou řádku dalo pravidlo podle účtu, ustoupí implikaci hodnoty změněné tímto uložením:
     * přeúčtování by ji odvodilo stejně, implikace má před pravidlem přednost.
     *
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed> $implications
     * @param array<int,mixed> $documentChange
     * @return list<array<string,mixed>>
     */
    private function withImpliedOverRule(int $supplierId, array $lines, int $activityType, array $implications, array $documentChange): array
    {
        $bare = [];
        foreach ($lines as $i => $line) {
            $origin = $line['dimension_origins'][$activityType] ?? array_first($line['dimension_split_origins'][$activityType] ?? []);
            if (($origin['origin'] ?? null) !== 'rule_default') continue;
            foreach (['dimensions', 'dimension_origins', 'dimension_splits', 'dimension_split_origins'] as $field) unset($line[$field][$activityType]);
            $bare[$i] = $line;
        }
        if ($bare === [] || $implications['by_value'] === []) return $lines;
        foreach (array_combine(array_keys($bare), $this->implications()->apply($supplierId, array_values($bare), $implications)) as $i => $line) {
            $origin = $line['dimension_origins'][$activityType] ?? array_first($line['dimension_split_origins'][$activityType] ?? []);
            $from = $this->derivedSource($origin ?? [])[0] ?? null;
            if ($from !== null && isset($documentChange[$from])) $lines[$i] = $line;
        }
        return $lines;
    }

    /**
     * Druh činnosti nebo daňový režim sundaný z řádku smí doplnit výchozí hodnota pravidla jako u prázdného
     * řádku. Jiné typy se nedoplňují: účtotvorná hodnota by obešla kontrolu účtu.
     *
     * @param list<array<string,mixed>> $before
     * @param list<array<string,mixed>> $after řádky ve stejném pořadí
     * @return list<array<string,mixed>>
     */
    private function refillDependentTypes(int $supplierId, string $sourceType, ?int $sourceId, array $before, array $after, string $entryDate): array
    {
        $dropped = array_filter($after, static fn (array $line, int $i): bool => $line !== $before[$i], ARRAY_FILTER_USE_BOTH);
        if ($dropped === []) return $after;
        $filled = array_combine(array_keys($dropped), $this->rules()->applyDefaults($supplierId, $sourceType, $sourceId, array_values($dropped), $entryDate));
        foreach ($filled as $i => $line) {
            foreach ($this->dependentSystemTypes($supplierId) as $typeId) {
                foreach (['dimensions', 'dimension_origins', 'dimension_splits', 'dimension_split_origins'] as $field) {
                    if (isset($line[$field][$typeId])) $after[$i][$field][$typeId] = $line[$field][$typeId];
                }
            }
        }
        return $after;
    }

    /**
     * Pochází hodnota řádku z převzatého zaúčtování? Hodnotu, kterou tam dal doklad v MyÚčtu nebo
     * výchozí nastavení, určí při přeúčtování znovu doklad.
     *
     * Zápis přeúčtovaný v MyÚčtu (`$takenOver` = false) dokladu s převzatou historií (`$history`) nese
     * dál přenesené hodnoty, odvozenou Činnost a to, co na řádky doplnil uživatel přímo v deníku.
     *
     * @param array{origin?:string, ref?:?string} $origin
     */
    private static function carries(array $origin, bool $takenOver, bool $history): bool
    {
        $ref = (string) ($origin['ref'] ?? '');
        $kind = (string) ($origin['origin'] ?? 'unknown');
        return $ref === self::TAKEN_OVER_REF
            || ($history && $kind === 'derived')
            || ($history && $kind === 'explicit' && !str_starts_with($ref, 'document:'))
            || ($takenOver && !str_starts_with($ref, 'document:') && !str_ends_with($kind, '_default'));
    }

    /**
     * Sloučí dimenze řádku s tím, co určuje doklad: typy dokladu (hodnota i rozpad)
     * přepíšou řádek, ostatní typy řádku zůstanou. Uvolněný typ (doklad ho dřív
     * určoval, teď ne) se odebere, jen když řádek pořád nese uvolněnou hodnotu.
     *
     * @param array<int,int> $lineDims
     * @param array<int,array<int,float>> $lineSplits
     * @param array<int,int> $docDims
     * @param array<int,array<int,float>> $docSplits
     * @param array<int,int|list<?int>|null> $released typ => hodnota (nebo hodnoty), null = rozpad
     * @return array{0:array<int,int>, 1:array<int,array<int,float>>}
     */
    public static function keepLineTypes(array $lineDims, array $lineSplits, array $docDims, array $docSplits, array $released): array
    {
        foreach ($released as $typeId => $valueId) {
            if (isset($docDims[$typeId]) || isset($docSplits[$typeId])) {
                continue;
            }
            $values = is_array($valueId) ? $valueId : [$valueId];
            if (in_array(null, $values, true)) {
                unset($lineSplits[$typeId]);
            }
            if (isset($lineDims[$typeId]) && in_array((int) $lineDims[$typeId], $values, true)) {
                unset($lineDims[$typeId]);
            }
        }
        foreach ($docDims as $typeId => $valueId) {
            $lineDims[$typeId] = (int) $valueId;
            unset($lineSplits[$typeId]);
        }
        foreach ($docSplits as $typeId => $shares) {
            $lineSplits[$typeId] = $shares;
            unset($lineDims[$typeId]);
        }
        ksort($lineDims);
        ksort($lineSplits);
        return [$lineDims, $lineSplits];
    }

    /**
     * Čisté jádro rozpadu (jednotkově testovatelné).
     *
     * @param list<array<string,mixed>> $lines
     * @param array<int,int> $header typ => hodnota
     * @param list<array{dims:array<int,int>, weight:float, account_id:?int}> $items
     * @param array<int,string> $accountTypes id účtu => account_type
     * @return array{lines:list<array<string,mixed>>, needs_split:bool, unassigned:list<int>, choices:array<int,list<array<string,mixed>>>, coverage:array<string,array<string,bool>>, groups:array<string,array<string,mixed>>}
     *         unassigned = pozice řádků, které položkám přiřadit nešlo (nesou jen hlavičku), choices = z jakých kombinací;
     *         coverage = účet (skupina) a strana => kombinace položek => ponechal si ji některý řádek;
     *         groups = účet a strana => řádky stornovaného páru pro {@see pairNeedsSplit()} (položky nesou `previous`)
     */
    public static function assign(array $lines, array $header, array $items, array $accountTypes, bool $allowSplit, array $headerOrigins = [], array $serviceCostAccounts = [], ?array $previousHeader = null, array $accountGroups = []): array
    {
        $out = [];
        $needsSplit = false;
        $unassigned = $choices = $taken = [];
        $coverage = $groups = [];
        $pair = isset($items[0]['previous']);
        $groupCents = [];
        foreach ($pair ? $lines : [] as $line) {
            $key = ($accountGroups[(int) $line['account_id']] ?? (int) $line['account_id']) . '|' . ($line['side'] ?? '');
            $groupCents[$key] = ($groupCents[$key] ?? 0) + JournalLineAmount::cents($line['amount']);
        }
        foreach ($lines as $line) {
            $explicit = array_map('intval', (array) ($line['dimensions'] ?? []));
            $accountId = (int) $line['account_id'];
            $type = $accountTypes[$accountId] ?? null;
            $group = $accountGroups[$accountId] ?? $accountId;
            $combos = [];
            $previousCombos = [];
            $coverageKey = $group . '|' . ($line['side'] ?? '');
            if ($items !== [] && (in_array($type, ['revenue', 'expense'], true) || isset($serviceCostAccounts[$accountId]))) {
                $relevant = array_filter(
                    $items,
                    static fn (array $it): bool => $it['account_id'] === null
                        || $it['account_id'] === $accountId || $it['account_id'] === $group,
                );
                if ($relevant === []) {
                    $relevant = $items;
                }
                if ($pair) {
                    $groups[$coverageKey]['items'] ??= array_map(static fn (array $it): bool => $it['account_id'] === $accountId || $it['account_id'] === $group, $relevant);
                    $groups[$coverageKey]['cents'] ??= self::bookedCents($relevant, $groupCents[$coverageKey]);
                    $groups[$coverageKey]['lines'] ??= [];
                }
                foreach ($relevant as $no => $it) {
                    $dims = self::merge($header, $it['dims']);
                    $key = self::key($dims);
                    $origins = array_replace($headerOrigins, $it['origins'] ?? []);
                    if (isset($combos[$key]['origins'])) {
                        foreach ($dims as $typeId => $_) {
                            if (DimensionAssignmentOrigin::normalize($combos[$key]['origins'][$typeId] ?? []) !== DimensionAssignmentOrigin::normalize($origins[$typeId] ?? [])) $origins[$typeId] = DimensionAssignmentOrigin::normalize();
                        }
                    }
                    $combos[$key]['origins'] = $origins;
                    $combos[$key]['dims'] = $dims;
                    $combos[$key]['weight'] = round(($combos[$key]['weight'] ?? 0.0) + $it['weight'], 2);
                    if ($pair) $combos[$key]['cents'] = ($combos[$key]['cents'] ?? 0) + ($groups[$coverageKey]['cents'][$no] ?? (int) round($it['weight'] * 100));
                    if ($previousHeader !== null) {
                        $previousCombos[self::key(self::merge($previousHeader, $it['previous'] ?? $it['dims']))][$key] = true;
                    }
                }
            }

            if ($pair && $combos !== []) $groups[$coverageKey] += ['single' => count($combos) === 1, 'choices' => array_values(array_column($combos, 'dims'))];
            if (count($combos) <= 1) {
                $dims = $combos === [] ? $header : reset($combos)['dims'];
                $out[] = self::withDims($line, self::merge($dims, $explicit), $combos === [] ? $headerOrigins : reset($combos)['origins']);
                continue;
            }

            $coverage[$coverageKey] = ($coverage[$coverageKey] ?? []) + array_fill_keys(array_map('strval', array_keys($combos)), false);
            $weights = array_column($combos, 'weight');
            $splittable = min($weights) > 0.0 && ($line['currency_code'] ?? null) === null;
            // Řádek rozdělený už při zaúčtování nese jednu z kombinací — tu si ponechá.
            // Rozdělený je jen tehdy, když má zápis na tomtéž účtu a straně aspoň tolik
            // řádků, kolik je kombinací; jediný nerozdělený řádek by si jinak ponechal
            // dimenzi jedné položky pro celou částku a zbytek by v sestavách chyběl.
            // Platí pro přerazítkování i pro přeúčtování ve formě single, kde řádek se
            // stávající dimenzí dodá volající (jinak by nové rozdělení rozbilo dvojice).
            $current = isset($line['current_dimensions']) ? self::merge([], (array) $line['current_dimensions']) : null;
            $wasSplit = ($line['split_siblings'] ?? PHP_INT_MAX) >= count($combos);
            $lineCents = $pair ? JournalLineAmount::cents($line['amount']) : 0;
            if ((!$allowSplit || isset($line['split_siblings'])) && $current !== null && $wasSplit) {
                $current = self::merge($current, $explicit);
                $currentKey = self::key($current);
                $targets = $previousCombos[$currentKey] ?? [];
                if (count($targets) > 1 && $pair) {
                    // Položky měly dosud stejné dimenze, jejich řádky rozliší částka (při shodné je na pořadí jedno).
                    $match = array_find_key($targets, static fn (bool $_, string $key): bool => !isset($taken[$coverageKey][$key])
                        && abs(abs($combos[$key]['cents']) - $lineCents) <= 1);
                    if ($match !== null) {
                        $taken[$coverageKey][$match] = true;
                        $targets = [$match => true];
                    }
                }
                if (count($targets) === 1) {
                    $coverage[$coverageKey][(string) array_key_first($targets)] = true;
                    $combo = $combos[array_key_first($targets)];
                    if ($pair) $groups[$coverageKey]['lines'][] = [$currentKey, self::key($combo['dims']), $lineCents];
                    $out[] = self::withDims($line, self::merge($combo['dims'], $explicit), $combo['origins']);
                    continue;
                }
                if ($targets === [] && isset($combos[$currentKey])) {
                    $coverage[$coverageKey][$currentKey] = true;
                    if ($pair) $groups[$coverageKey]['lines'][] = [$currentKey, $currentKey, $lineCents];
                    $out[] = self::withDims($line, $current, $line['current_dimension_origins'] ?? []);
                    continue;
                }
            }
            if (!$allowSplit || !$splittable) {
                $needsSplit = true;
                $unassigned[] = count($out);
                if ($pair) $groups[$coverageKey]['lines'][] = [self::key($current ?? []), null, $lineCents];
                $choices[count($out)] = array_values($combos);
                $out[] = self::withDims($line, self::merge($header, $explicit), $headerOrigins);
                continue;
            }
            $cents = self::distributeCents(JournalLineAmount::cents($line['amount']), $weights);
            foreach (array_values($combos) as $i => $combo) {
                if ($cents[$i] === 0) {
                    continue;
                }
                $part = $line;
                $part['amount'] = $cents[$i] / 100;
                $out[] = self::withDims($part, self::merge($combo['dims'], $explicit), $combo['origins']);
            }
        }
        return ['lines' => $out, 'needs_split' => $needsSplit, 'unassigned' => $unassigned, 'choices' => $choices, 'coverage' => $coverage, 'groups' => $groups];
    }

    /**
     * Pohyb hradící víc dokladů: řádek saldokonta, jehož částka odpovídá alokaci dokladu,
     * nese dimenze toho dokladu. Ostatní řádky (banka, zaokrouhlení, kurzový rozdíl)
     * dostanou typ, ve kterém se doklady liší, jako rozpad v poměru alokací — jen když
     * hodnotu toho typu mají všechny doklady. Dimenze zadaná na pohybu přebíjí obojí.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    private function allocateBankDocuments(int $supplierId, int $txId, array $lines): array
    {
        $bank = $this->defaults()->bankDocuments($supplierId, $txId, true);
        $documents = $bank['documents'];
        if (count($documents) < 2) {
            return $lines;
        }
        $assignments = new DimensionAssignmentRepository($this->db);
        $ownTypes = BankRuleDimensions::ownOnly(
            $assignments->documentDimensions($supplierId, 'bank_transaction', $txId)['header'],
            $assignments->documentOrigins($supplierId, 'bank_transaction', $txId)['header'],
        );
        foreach ($assignments->documentSplits($supplierId, 'bank_transaction', $txId)[0] ?? [] as $typeId => $_) {
            $ownTypes[$typeId] = 0;
        }
        return self::allocateDocuments($lines, $documents, $bank['incoming'] ? 'credit' : 'debit', $ownTypes, 'bank:' . $txId);
    }

    /**
     * Pokladní doklad hradící víc ostatních pohledávek nebo závazků: stejně jako
     * {@see allocateBankDocuments()}.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    private function allocateCashDocuments(int $supplierId, int $cashId, array $lines): array
    {
        $cash = $this->defaults()->cashDocuments($supplierId, $cashId, true);
        if (count($cash['documents']) < 2) {
            return $lines;
        }
        $assignments = new DimensionAssignmentRepository($this->db);
        $ownTypes = $assignments->documentDimensions($supplierId, 'cash_document', $cashId)['header'];
        foreach ($assignments->documentSplits($supplierId, 'cash_document', $cashId)[0] ?? [] as $typeId => $_) {
            $ownTypes[$typeId] = 0;
        }
        return self::allocateDocuments($lines, $cash['documents'], $cash['incoming'] ? 'credit' : 'debit', $ownTypes, 'cash:' . $cashId);
    }

    /**
     * Vzájemný zápočet: řádek na straně Dal (pohledávka) nese dimenze započtených vydaných
     * faktur, řádek na straně Má dáti (závazek) dimenze přijatých faktur. Typ, ve kterém
     * se doklady jedné strany liší, dostane řádek jako rozpad v poměru započtených částek.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    private function allocateOffsetDocuments(int $supplierId, int $agreementId, array $lines): array
    {
        $bySide = ['credit' => [], 'debit' => []];
        foreach ($this->defaults()->offsetDocuments($supplierId, $agreementId) as $doc) {
            $bySide[$doc['doc_type'] === 'invoice' ? 'credit' : 'debit'][] = $doc;
        }
        foreach ($lines as $i => $line) {
            $side = (string) ($line['side'] ?? '');
            if (!isset($bySide[$side]) || $bySide[$side] === []) {
                continue;
            }
            [$dims, $splits] = self::commonDocumentDimensions($bySide[$side]);
            $module = ['origin' => 'module', 'ref' => 'offset:' . $agreementId];
            foreach (array_diff_key($dims, $line['dimensions'] ?? []) as $typeId => $_) {
                $lines[$i]['dimension_origins'][$typeId] = $module;
            }
            foreach (array_diff_key($splits, ($line['dimension_splits'] ?? []) + ($line['dimensions'] ?? [])) as $typeId => $shares) {
                foreach ($shares as $valueId => $_) {
                    $lines[$i]['dimension_split_origins'][$typeId][$valueId] = $module;
                }
            }
            $dims = self::merge($dims, array_map('intval', (array) ($line['dimensions'] ?? [])));
            $splits = array_diff_key($splits, $dims);
            if ($dims !== []) {
                $lines[$i]['dimensions'] = $dims;
            }
            if ($splits !== []) {
                $lines[$i]['dimension_splits'] = (array) ($line['dimension_splits'] ?? []) + $splits;
            }
        }
        return $lines;
    }

    /**
     * Dimenze společné dokladům: typ se stejnou hodnotou u všech dokladů jako hodnota,
     * typ, který mají všechny doklady (hodnotou nebo rozpadem), ale s různou hodnotou,
     * jako rozpad v poměru částek (rozpad dokladu se rozpočítá jeho podíly).
     * Typ, který některému dokladu chybí, se vynechá.
     *
     * @param list<array{amount:float, header:array<int,int>, splits?:array<int,array<int,float>>}> $documents
     * @return array{0:array<int,int>, 1:array<int,array<int,float>>}
     */
    public static function commonDocumentDimensions(array $documents): array
    {
        $types = [];
        foreach ($documents as $doc) {
            $types += $doc['header'] + ($doc['splits'] ?? []);
        }
        $total = array_sum(array_column($documents, 'amount'));
        $dims = [];
        $splits = [];
        foreach (array_keys($types) as $typeId) {
            $weights = [];
            foreach ($documents as $doc) {
                $docWeight = $total > 0.0 ? $doc['amount'] : 1.0;
                if (isset($doc['header'][$typeId])) {
                    $valueId = $doc['header'][$typeId];
                    $weights[$valueId] = ($weights[$valueId] ?? 0.0) + $docWeight;
                } elseif (isset($doc['splits'][$typeId])) {
                    foreach ($doc['splits'][$typeId] as $valueId => $share) {
                        $weights[$valueId] = ($weights[$valueId] ?? 0.0) + $docWeight * (float) $share;
                    }
                } else {
                    continue 2;
                }
            }
            if (count($weights) === 1) {
                $dims[$typeId] = (int) array_key_first($weights);
                continue;
            }
            $sum = array_sum($weights);
            if ($sum <= 0.0) {
                continue;
            }
            $shares = [];
            $assigned = 0.0;
            $last = array_key_last($weights);
            foreach ($weights as $valueId => $weight) {
                $share = $valueId === $last ? round(1.0 - $assigned, 10) : round($weight / $sum, 10);
                $assigned += $share;
                if ($share > 0.0) {
                    $shares[$valueId] = $share;
                }
            }
            $splits[$typeId] = $shares;
        }
        ksort($dims);
        ksort($splits);
        return [$dims, $splits];
    }

    /**
     * Čisté jádro {@see allocateBankDocuments()} (jednotkově testovatelné).
     *
     * @param list<array<string,mixed>> $lines
     * @param list<array{amount:float, header:array<int,int>}> $documents
     * @param array<int,int> $ownTypes typy zadané přímo na pohybu (klíče)
     * @return list<array<string,mixed>>
     */
    public static function allocateDocuments(array $lines, array $documents, string $counterSide, array $ownTypes, ?string $moduleRef = null): array
    {
        $remaining = [];
        foreach ($documents as $i => $doc) {
            $remaining[$i] = (int) round($doc['amount'] * 100);
        }
        $tagged = [];
        foreach ($lines as $li => $line) {
            if (($line['side'] ?? null) !== $counterSide) {
                continue;
            }
            $cents = (int) round(((float) $line['amount']) * 100);
            $docIndex = array_search($cents, $remaining, true);
            if ($docIndex !== false) {
                $tagged[$li] = $docIndex;
                unset($remaining[$docIndex]);
            }
        }

        $total = array_sum(array_column($documents, 'amount'));
        $splits = [];
        $types = [];
        foreach ($documents as $doc) {
            $types += $doc['header'];
        }
        foreach (array_keys($types) as $typeId) {
            if (isset($ownTypes[$typeId]) || $total <= 0.0) {
                continue;
            }
            $weights = [];
            foreach ($documents as $doc) {
                if (!isset($doc['header'][$typeId])) {
                    continue 2;
                }
                $valueId = $doc['header'][$typeId];
                $weights[$valueId] = ($weights[$valueId] ?? 0.0) + $doc['amount'];
            }
            if (count($weights) < 2) {
                continue;
            }
            $shares = [];
            $assigned = 0.0;
            $last = array_key_last($weights);
            foreach ($weights as $valueId => $weight) {
                $share = $valueId === $last ? round(1.0 - $assigned, 10) : round($weight / $total, 10);
                $assigned += $share;
                if ($share > 0.0) {
                    $shares[$valueId] = $share;
                }
            }
            $splits[$typeId] = $shares;
        }

        foreach ($lines as $li => $line) {
            if (isset($tagged[$li])) {
                $dims = self::merge(
                    array_diff_key($documents[$tagged[$li]]['header'], $ownTypes),
                    array_map('intval', (array) ($line['dimensions'] ?? [])),
                );
                if ($dims !== []) {
                    $lines[$li]['dimensions'] = $dims;
                    if ($moduleRef !== null) {
                        $inherited = array_diff_key($documents[$tagged[$li]]['origins'] ?? [], $ownTypes, $line['dimensions'] ?? []);
                        $explicitOrigins = $line['dimension_origins'] ?? [];
                        foreach ($line['dimensions'] ?? [] as $typeId => $_) {
                            $explicitOrigins[$typeId] = DimensionAssignmentOrigin::normalize($explicitOrigins[$typeId] ?? []);
                        }
                        $lines[$li]['dimension_origins'] = array_intersect_key($explicitOrigins + $inherited, $dims);
                    }
                }
                continue;
            }
            if ($splits !== []) {
                $lines[$li]['dimension_splits'] = (array) ($line['dimension_splits'] ?? []) + $splits;
                if ($moduleRef !== null) {
                    foreach (array_diff_key($splits, $line['dimension_splits'] ?? []) as $typeId => $shares) {
                        foreach ($shares as $valueId => $_) {
                            $lines[$li]['dimension_split_origins'][$typeId][$valueId] = ['origin' => 'module', 'ref' => $moduleRef];
                        }
                    }
                }
            }
        }
        return $lines;
    }

    /**
     * Výchozí dimenze vlastního bankovního účtu po řádcích zápisu pohybu; stejně se doplňují
     * i dimenze pravidla účtování pohybů (volá se před pravidly dimenzí). Doplní jen typ,
     * který řádek nemá hodnotou ani rozpadem — dimenze pohybu, hrazeného dokladu
     * i výchozí hodnota pravidla dimenzí podle účtu ({@see DimensionRuleService::applyDefaults()},
     * běží dřív) mají přednost.
     *
     * Dostane ji jen řádek banky (strana pohybu na syntetice účtu výpisu: 221, u kreditní
     * karty 231) a u pohybu, který nehradí doklad, i protiúčet. Řádky saldokonta hrazených
     * dokladů ji nedostanou, jinak by se pohledávka nebo závazek po dimenzi nevyrovnaly
     * s předpisem. Protiúčet na peněžním účtu a penězích na cestě (21x, 22x, 26x a účty
     * pravidel převodu mezi vlastními účty) ji nedostane taky: nohy převodu leží na různých
     * bankovních účtech a 261 se musí po dimenzi vyrovnat, i když mají účty různé výchozí
     * dimenze.
     *
     * @param list<array<string,mixed>> $lines
     * @param array{header:array<int,int>, origins:array<int,array<string,mixed>>, synthetics:list<string>, side:string, pays_documents:bool} $account
     * @param array<int,string> $codes id účtu => kód
     * @param list<string> $transferCodes účty pravidel převodu mezi vlastními účty
     * @return list<array<string,mixed>>
     */
    public static function fillBankAccount(array $lines, array $account, array $codes, array $transferCodes = []): array
    {
        foreach ($lines as $i => $line) {
            $code = $codes[(int) ($line['account_id'] ?? 0)] ?? '';
            $isBank = ($line['side'] ?? null) === $account['side']
                && array_filter($account['synthetics'], static fn (string $synthetic): bool => str_starts_with($code, $synthetic)) !== [];
            if (!$isBank && ($account['pays_documents'] || self::isMoneyAccount($code, $transferCodes))) {
                continue;
            }
            $dims = array_map('intval', (array) ($line['dimensions'] ?? []));
            $lineSplits = (array) ($line['dimension_splits'] ?? []);
            $added = false;
            foreach ($account['header'] as $typeId => $valueId) {
                if (isset($dims[$typeId]) || isset($lineSplits[$typeId])) {
                    continue;
                }
                $dims[$typeId] = $valueId;
                $lines[$i]['dimension_origins'][$typeId] = DimensionAssignmentOrigin::normalize($account['origins'][$typeId] ?? []);
                $added = true;
            }
            if ($added) {
                ksort($dims);
                $lines[$i]['dimensions'] = $dims;
            }
        }
        return array_values($lines);
    }

    /** @param list<string> $transferCodes */
    private static function isMoneyAccount(string $code, array $transferCodes): bool
    {
        if (preg_match('/^2[126]/', $code) === 1) {
            return true;
        }
        foreach ($transferCodes as $transfer) {
            if (str_starts_with($code, $transfer)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @return array<int,string> id účtu => kód
     */
    private function lineAccountCodes(int $supplierId, array $lines): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $l): int => (int) ($l['account_id'] ?? 0), $lines))));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, account_code FROM chart_of_accounts WHERE supplier_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute([$supplierId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = (string) $r['account_code'];
        }
        return $out;
    }

    /** @var array<int,list<string>> */
    private array $transferCodes = [];

    /**
     * Účty pravidel převodu mezi vlastními účty mimo banku (výchozí 261, viz
     * {@see \MyInvoice\Service\Accounting\Bank\TransferPairService}).
     *
     * @return list<string>
     */
    private function transferCodes(int $supplierId): array
    {
        if (!isset($this->transferCodes[$supplierId])) {
            $rules = new PostingRuleRepository($this->db);
            $codes = [];
            foreach (['bank.transfer.own.out', 'bank.transfer.own.in'] as $key) {
                $rule = $rules->resolve($supplierId, $key);
                foreach (['debit_account_code', 'credit_account_code'] as $column) {
                    $code = trim((string) ($rule[$column] ?? ''));
                    if ($code !== '' && !str_starts_with($code, BankAnalyticAssigner::BANK_SYNTHETIC)) {
                        $codes[] = $code;
                    }
                }
            }
            $this->transferCodes[$supplierId] = array_values(array_unique($codes));
        }
        return $this->transferCodes[$supplierId];
    }

    /**
     * Rozdělí haléře podle vah. Kladný zbytek dostane největší váha, záporný
     * se od největších vah postupně odečte jen do výše jejich zaokrouhlených dílů.
     * Součet tak sedí přesně a kladný celek nikdy nevytvoří záporný díl.
     *
     * @param list<float> $weights
     * @return list<int>
     */
    public static function distributeCents(int $total, array $weights): array
    {
        $sign = $total < 0 ? -1 : 1;
        $total = abs($total);
        $sum = array_sum($weights);
        $out = [];
        $assigned = 0;
        foreach ($weights as $w) {
            $c = (int) round($total * ($w / $sum));
            $out[] = $c;
            $assigned += $c;
        }
        $residual = $total - $assigned;
        if ($residual > 0) {
            $biggest = array_keys($weights, max($weights), true)[0];
            $out[$biggest] += $residual;
        } elseif ($residual < 0) {
            $remaining = -$residual;
            $priority = array_keys($weights);
            usort($priority, static fn (int $a, int $b): int => ($weights[$b] <=> $weights[$a]) ?: ($a <=> $b));
            foreach ($priority as $i) {
                $deduction = min($out[$i], $remaining);
                $out[$i] -= $deduction;
                $remaining -= $deduction;
                if ($remaining === 0) {
                    break;
                }
            }
        }
        return $sign === 1 ? $out : array_map(static fn (int $part): int => -$part, $out);
    }

    /**
     * Hlavička, položky a rozpady dokladu. Rozpad se do map typ => hodnota vkládá jako
     * zástupná záporná hodnota, kterou po rozdělení řádků nahradí {@see expandSplits()}.
     *
     * @param array<int,int>|null $itemAccounts
     * Čtvrtý prvek = id položky => její vlastní dimenze (položka > produkt), bez hlavičky.
     *
     * Osmý prvek = výchozí dimenze vlastního bankovního účtu pohybu, devátý = dimenze pravidla
     * účtování zapsané k pohybu (obojí {@see fillBankAccount()}).
     *
     * Jedenáctý prvek = hlavička podle `$previousDocument` (jen `$pair`; položky pak nesou i `previous`, své dimenze
     * před změnou), dvanáctý = totéž přiřazení se zděděnými hodnotami pro {@see releasedTypes()}.
     *
     * @return array{0:array<int,int>, 1:list<array{dims:array<int,int>, weight:float, account_id:?int}>, 2:list<array<int,float>>, 3:array<int,array<int,int>>}
     */
    private function documentContext(int $supplierId, string $sourceType, int $sourceId, ?array $itemAccounts, bool $forUpdate = false, bool $includeInactiveBankAccount = false, ?array $previousHeader = null, ?array $previousDocument = null, bool $pair = false): array
    {
        [$docType, $itemTable, $itemColumn] = self::SOURCES[$sourceType];
        $defaults = $this->defaults();
        $docId = $docType === 'asset' ? $defaults->assetId($supplierId, $sourceType, $sourceId) : $sourceId;
        $assignments = new DimensionAssignmentRepository($this->db);
        $dims = $docType !== null && $docId !== null
            ? $assignments->documentDimensions($supplierId, $docType, $docId, $forUpdate)
            : ['header' => [], 'items' => []];
        $docOrigins = $docType !== null && $docId !== null ? $assignments->documentOrigins($supplierId, $docType, $docId, $forUpdate) : ['header' => [], 'items' => []];
        if ($docType === 'bank_transaction') {
            // Hodnoty z pravidla účtování nejsou vlastní dimenze pohybu (ty jdou na všechny
            // řádky): vrací je DimensionDefaults jako vrstvu `bank_rule` pro fillBankAccount().
            $dims['header'] = BankRuleDimensions::ownOnly($dims['header'], $docOrigins['header']);
            $docOrigins['header'] = array_intersect_key($docOrigins['header'], $dims['header']);
        }
        $docSplitOrigins = $docType !== null && $docId !== null ? $assignments->documentSplitOrigins($supplierId, $docType, $docId, $forUpdate) : [];
        $splits = [];
        $splitOrigins = [];
        $docSplits = $docType !== null && $docId !== null ? $assignments->documentSplits($supplierId, $docType, $docId, $forUpdate) : [];
        foreach ($docSplits as $itemNo => $byType) {
            foreach ($byType as $typeId => $shares) {
                $splits[] = $shares;
                $splitOrigins[] = $docSplitOrigins[$itemNo][$typeId] ?? [];
                if ($itemNo === 0) {
                    $dims['header'][$typeId] = -count($splits);
                } else {
                    $dims['items'][$itemNo][$typeId] = -count($splits);
                }
            }
        }
        ksort($dims['header']);
        // Rozpad dokladu před změnou dostane odkaz na shodný dnešní, jinak vlastní.
        $previousOwn = [];
        foreach ($pair ? $previousDocument ?? [] : [] as $itemNo => $byType) {
            foreach ($byType as $typeId => $value) {
                if (is_array($value)) {
                    $same = array_find_key($splits, static fn (array $shares): bool => DimensionAssignmentRepository::sameSplits([$typeId => $value], [$typeId => $shares]));
                    if ($same === null) {
                        $splits[] = $value;
                        $splitOrigins[] = [];
                        $same = count($splits) - 1;
                    }
                    $value = -($same + 1);
                }
                $previousOwn[$itemNo][$typeId] = $value;
            }
        }
        $items = $changedItems = [];
        $byItem = [];
        $byItemOrigins = [];
        if ($itemTable !== null) {
            // Pořadí položky = pořadí v editoru (order_index), číslováno od 1 — stejně
            // jako ho ukládá DimensionService::saveDocument().
            $issued = $itemTable === 'invoice_items';
            $stmt = $this->db->pdo()->prepare(
                'SELECT id, total_without_vat, stock_item_id, item_kind'
                . ($issued ? ', vat_rate_id, vat_classification_code, revenue_account_code' : '')
                . " FROM {$itemTable} WHERE {$itemColumn} = ? ORDER BY order_index, id" . ($forUpdate ? ' FOR UPDATE' : '')
            );
            $stmt->execute([$sourceId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            // Položka bez vlastní hodnoty typu dostane výchozí dimenzi svého produktu
            // (produkt > kategorie): položka > produkt > hlavička > zakázka > klient.
            $productDims = $defaults->forProducts(
                $supplierId,
                array_map(static fn (array $r): int => (int) ($r['stock_item_id'] ?? 0), $rows),
                true,
            );
            foreach ($rows as $i => $row) {
                $byItemOrigins[(int) $row['id']] = ($docOrigins['items'][$i + 1] ?? []) + ($productDims[(int) ($row['stock_item_id'] ?? 0)]['origins'] ?? []);
                $byItem[(int) $row['id']] = DimensionDefaults::fill(
                    $dims['items'][$i + 1] ?? [],
                    $productDims[(int) ($row['stock_item_id'] ?? 0)]['header'] ?? [],
                );
            }
            foreach ($previousDocument === null ? [] : $rows as $i => $row) {
                $product = $productDims[(int) ($row['stock_item_id'] ?? 0)]['header'] ?? [];
                if (!InvoiceItemKind::isText($row)) $changedItems[] = ['now' => $byItem[(int) $row['id']], 'before' => ($previousDocument[$i + 1] ?? []) + $product];
            }
            if ($dims['items'] !== [] || $productDims !== [] || array_diff_key($previousOwn, [0 => true]) !== []) {
                foreach ($rows as $i => $row) {
                    if (InvoiceItemKind::isText($row)) {
                        continue;
                    }
                    $items[$i] = [
                        'item_id' => (int) $row['id'],
                        'item_no' => $i + 1,
                        'dims' => DimensionDefaults::fill(
                            $dims['items'][$i + 1] ?? [],
                            $productDims[(int) ($row['stock_item_id'] ?? 0)]['header'] ?? [],
                        ),
                        'defaults' => $productDims[(int) ($row['stock_item_id'] ?? 0)]['header'] ?? [],
                        'origins' => $byItemOrigins[(int) $row['id']],
                        'weight' => round((float) $row['total_without_vat'], 2),
                        'account_id' => $itemAccounts[(int) $row['id']] ?? null,
                    ] + (!$pair || $previousDocument === null ? [] : ['previous' => DimensionDefaults::fill(
                        $previousOwn[$i + 1] ?? [],
                        $productDims[(int) ($row['stock_item_id'] ?? 0)]['header'] ?? [],
                    )]);
                }
                // foldIssuedDiscounts adresuje položky pozicí řádku, proto klíč $i až do něj.
                $items = $issued ? self::foldIssuedDiscounts($rows, $items) : array_values($items);
            }
        }
        // Zděděné dimenze (zápočet z faktury, karta z přijaté faktury) včetně rozpadu;
        // typ, který doklad má sám (hodnotou nebo rozpadem), zůstává.
        $inherited = $defaults->sourceDimensions($supplierId, $sourceType, $sourceId, $includeInactiveBankAccount);
        foreach ($inherited['splits'] as $typeId => $shares) {
            if (!isset($dims['header'][$typeId])) {
                $splits[] = $shares;
                $splitOrigins[] = $inherited['split_origins'][$typeId] ?? [];
                $dims['header'][$typeId] = -count($splits);
            }
        }
        $header = DimensionDefaults::fill($dims['header'], $inherited['header']);
        $headerOrigins = ($docOrigins['header'] ?? []) + ($inherited['origins'] ?? []);
        if ($previousHeader !== null) {
            $previousHeader = DimensionDefaults::fill(
                $previousHeader + array_filter($dims['header'], static fn (int $value): bool => $value < 0),
                $inherited['header'],
            );
        }
        return [$header, $items, $splits, $byItem, $headerOrigins, $splitOrigins, $byItemOrigins, $inherited['bank_account'] ?? null, $inherited['bank_rule'] ?? null, $previousHeader, $inherited['splits'] + $inherited['header'],
            !$pair || $previousDocument === null ? null : DimensionDefaults::fill($previousOwn[0] ?? [], $inherited['header']),
            $previousDocument === null ? null : ['header' => ($previousDocument[0] ?? []) + $inherited['splits'] + $inherited['header'], 'items' => $changedItems]];
    }

    /**
     * Slevový řádek z hlavičky vydané faktury nemá vlastní dimenze — zlevňuje položky své
     * sazby. Jeho základ se proto přičte (záporně) k zlevněným položkám v poměru, jakým ho
     * zaúčtování rozpustí do jejich účtů ({@see IssuedDiscountAllocation}), a jako samostatná
     * položka zmizí. Jinak by nesl dimenze hlavičky se zápornou vahou a výnosový řádek by se
     * mezi položky s různými dimenzemi nedal rozdělit.
     *
     * @param list<array<string,mixed>> $rows řádky invoice_items v pořadí $items
     * @param array<int,array{dims:array<int,int>, weight:float, account_id:?int}> $items klíč = pozice řádku v $rows
     *        (textový řádek bez položky chybí)
     * @return list<array{dims:array<int,int>, weight:float, account_id:?int}>
     */
    public static function foldIssuedDiscounts(array $rows, array $items): array
    {
        $index = [];
        foreach ($rows as $i => $row) {
            $index[(int) $row['id']] = $i;
        }
        $allocation = IssuedDiscountAllocation::allocate(array_values(array_filter(
            $rows,
            static fn (array $r): bool => ($r['item_kind'] ?? 'standard') !== 'discount'
                || trim((string) ($r['revenue_account_code'] ?? '')) === '',
        )));
        foreach ($allocation as $discountId => $shares) {
            $d = $index[$discountId];
            foreach ($shares as $targetId => $share) {
                $t = $index[$targetId];
                $items[$t]['weight'] = round($items[$t]['weight'] + $items[$d]['weight'] * $share, 2);
            }
            unset($items[$d]);
        }
        return array_values($items);
    }

    private function serviceCostAccounts(int $supplierId, string $sourceType, ?string $date, ?array $lines = null): array
    {
        if ($sourceType !== 'purchase_invoice' || $date === null) return [];
        if (!isset($this->serviceCostCandidates[$supplierId])) $this->accountTypes($supplierId);
        $candidates = $this->serviceCostCandidates[$supplierId];
        if ($lines !== null) $candidates = array_intersect_key($candidates, array_fill_keys(array_column($lines, 'account_id'), true));
        if ($candidates === []) return [];
        return \MyInvoice\Service\Accounting\AccountRoleResolver::fromConnection($this->db)->forDate($supplierId, $date)->framework === 'cz_504' ? $candidates : [];
    }

    private function accountTypes(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, account_type, account_code FROM chart_of_accounts WHERE supplier_id = ?');
        $stmt->execute([$supplierId]);
        $out = [];
        $this->serviceCostCandidates[$supplierId] = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = (string) $r['account_type'];
            if ($r['account_type'] === 'asset' && preg_match(\MyInvoice\Service\Property\Opening\OpeningRolePolicy::ROLES['service_cost'][2], $r['account_code']) === 1) {
                $this->serviceCostCandidates[$supplierId][(int) $r['id']] = true;
            }
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    private function syncLinkedColumns(int $supplierId, array $lines): array
    {
        $valueIds = [];
        foreach ($lines as $line) {
            foreach ((array) ($line['dimensions'] ?? []) as $valueId) {
                $valueIds[] = (int) $valueId;
            }
        }
        if ($valueIds === []) {
            return $lines;
        }
        $repo = new DimensionRepository($this->db);
        $values = $repo->valuesByIds($supplierId, $valueIds);
        $centers = $repo->costCenterCodes($supplierId, array_keys($values));
        foreach ($lines as $i => $line) {
            foreach ((array) ($line['dimensions'] ?? []) as $valueId) {
                $valueId = (int) $valueId;
                if (($line['cost_center'] ?? null) === null && isset($centers[$valueId])) {
                    $lines[$i]['cost_center'] = $centers[$valueId];
                }
                if (($line['project_id'] ?? null) === null && ($values[$valueId]['project_id'] ?? null) !== null) {
                    $lines[$i]['project_id'] = $values[$valueId]['project_id'];
                }
            }
        }
        return $lines;
    }

    /**
     * @param array<int,int> $base
     * @param array<int,int> $over
     * @return array<int,int>
     */
    private static function merge(array $base, array $over): array
    {
        foreach ($over as $typeId => $valueId) {
            $base[(int) $typeId] = (int) $valueId;
        }
        ksort($base);
        return $base;
    }

    /** @param array<int,int> $dims */
    private static function key(array $dims): string
    {
        ksort($dims);
        return json_encode($dims, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string,mixed> $line
     * @param array<int,int> $dims
     * @return array<string,mixed>
     */
    private static function withDims(array $line, array $dims, array $origins = []): array
    {
        if ($origins !== [] || isset($line['dimension_origins'])) {
            foreach ((array) ($line['dimensions'] ?? []) as $typeId => $_) $origins[$typeId] = DimensionAssignmentOrigin::normalize($line['dimension_origins'][$typeId] ?? []);
            $line['dimension_origins'] = array_intersect_key($origins, $dims);
        }
        unset($line['current_dimensions'], $line['current_dimension_origins'], $line['split_siblings']);
        if ($dims === []) {
            unset($line['dimensions']);
        } else {
            $line['dimensions'] = $dims;
        }
        return $line;
    }
}
