<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Dimension;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\JournalLineAmount;
use MyInvoice\Service\Accounting\Bulk\SetDimensionsOperation;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\ActivityLogHashChain;
use PDO;

/**
 * Dimenze zápisů navazujících na zápis dokladu, které zdroj (`source_id`) nemají:
 *
 *   • protizápis stornovaného dokladu ({@see CancelledDocumentPair}),
 *   • opravný zápis dvojice ({@see \MyInvoice\Service\Accounting\Pair\JournalPairCorrectionService},
 *     `journal_pair_reversals`): zrcadlo dvojice a nová dvojice, a cokoli na něj navazuje dál (další
 *     přeúčtování, storno nové dvojice při stornu dokladu, storno opravného zápisu, oprava protizápisu).
 *
 * Při vzniku přebírají dimenze z řádků, které ruší nebo nahrazují. Změna těch řádků uložením dokladu se
 * proto promítne i sem, jinak by se dvojice po dimenzi nevynulovala. Zámky má každý navazující zápis
 * vlastní a stejné jako živý zápis: období a zmrazení ({@see DimensionPeriodGuard::assertMutable()}),
 * systémové dimenze ({@see SystemDimensionWritePolicy::assertJournal()}), účtotvorná dimenze a moduly,
 * které řádky vlastní. Co nejde provést, odmítne uložení celé s čísly zápisů.
 */
final class LinkedEntryDimensions
{
    private readonly DimensionPeriodGuard $guard;

    private readonly DimensionAssignmentRepository $assignments;

    /** @var array<int,bool> zápis => dimenze jeho řádků někdo upravil v deníku */
    private array $editedByHand = [];

    /** @var array<int,array<int,true>> viz {@see keptEmpty()} */
    private array $keptEmpty = [];

    /**
     * @param array<string,string> $singleAnalytics syntetika => jediná analytika (přesměr PostingService)
     * @param array<int,array<int,true>>|null $restoredEmpty vrácení hromadné akce, stejně jako u úhrady, na kterou zápis navazuje ({@see DimensionStamper::restamp()}):
     *     řádek => typy, které mu smějí chybět, i když jsou povinné; hodnoty uzavřené až po akci se vracejí, ne přiřazují nově. null = běžné uložení
     */
    public function __construct(private readonly Connection $db, private readonly array $singleAnalytics = [], private readonly ?array $restoredEmpty = null)
    {
        $this->guard = new DimensionPeriodGuard($db);
        $this->assignments = new DimensionAssignmentRepository($db);
    }

    /**
     * Zápisy navazující na zápisy `$entryIds` (opravné zápisy dvojic, jejich další opravy a storna,
     * storno protizápisu), bez `$entryIds` samotných. Totéž, kam píše {@see followCorrections()}.
     *
     * @param list<int> $entryIds
     * @return list<int>
     */
    public function correctionEntryIds(int $supplierId, array $entryIds): array
    {
        $pdo = $this->db->pdo();
        $seen = array_fill_keys($entryIds, true);
        $out = [];
        $level = $entryIds;
        while ($level !== []) {
            $marks = implode(',', array_fill(0, count($level), '?'));
            $stmt = $pdo->prepare("SELECT DISTINCT reversal_entry_id FROM journal_pair_reversals WHERE supplier_id = ? AND entry_id IN ({$marks})");
            $stmt->execute([$supplierId, ...$level]);
            $found = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            // Storno navazujícího zápisu i samotného protizápisu; u živého zápisu dokladu je prázdné.
            $stmt = $pdo->prepare("SELECT reversed_by FROM journal_entries WHERE supplier_id = ? AND id IN ({$marks}) AND reversed_by IS NOT NULL");
            $stmt->execute([$supplierId, ...$level]);
            array_push($found, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
            $level = [];
            foreach (array_unique($found) as $id) {
                if (isset($seen[$id])) continue;
                $seen[$id] = $out[$id] = true;
                $level[] = $id;
            }
        }
        ksort($out);
        return array_keys($out);
    }

    /**
     * Povinné typy, které řádkům zápisu chyběly už před uložením: změně jiného typu nebrání. Platí pro zápisy, které
     * uložení ani přeúčtování dokladu doplnit neumí (stornovaný pár a opravné zápisy).
     *
     * @param list<array<string,mixed>> $rows všechny řádky zápisu
     * @param array<int,array<int,int>> $dims
     * @param array<int,array<int,array<int,float>>> $splits
     * @return array<int,array<int,true>> řádek => typy
     */
    public static function missingBefore(Connection $db, int $supplierId, array $rows, array $dims, array $splits): array
    {
        $before = [];
        foreach ($rows as $row) $before[(int) $row['id']] = ($dims[(int) $row['id']] ?? []) + ($splits[(int) $row['id']] ?? []);
        return SystemDimensionWritePolicy::missingInBaseline($before, array_column((new DimensionRepository($db))->listTypes($supplierId), 'id', 'id'));
    }

    /** @return array<int,array<int,true>> řádky změněných navazujících zápisů => typy, které jim chyběly už před uložením */
    public function keptEmpty(): array
    {
        return $this->keptEmpty;
    }

    /**
     * Zápisy přímo navazující na zápis a jejich řádky podle řádků, ze kterých vznikly. Zápis, jehož řádky přiřadit nejde, chybí.
     *
     * @return array<int,array<int,int>> navazující zápis => (jeho řádek => řádek zápisu `$entryId`)
     */
    public function followers(int $supplierId, int $entryId, bool $requireMatch = false): array
    {
        $out = [];
        foreach ($this->targets($supplierId, $entryId, true) as ['entry' => $target, 'map' => $map]) {
            if ($map === null && $requireMatch) {
                throw new DimensionException('pair_correction_mismatch',
                    CancelledDocumentPair::CORRECTION_MISMATCH_MESSAGE . '#' . $entryId . ', #' . $target['id'], 409);
            }
            if ($map !== null) $out[(int) $target['id']] = $map;
        }
        return $out;
    }

    /**
     * Typy, které uložení na řádcích `$touched` změnilo (hodnotu nebo rozpad).
     *
     * @param list<int> $touched
     * @param array<int,array<int,int>> $beforeDims
     * @param array<int,array<int,array<int,float>>> $beforeSplits
     * @return array<int,list<int>> id řádku => typy
     */
    public function changedTypes(int $supplierId, array $touched, array $beforeDims, array $beforeSplits): array
    {
        if ($touched === []) {
            return [];
        }
        $dims = $this->assignments->lineDimensions($supplierId, $touched, true);
        $splits = $this->assignments->lineSplits($supplierId, $touched, true);
        $out = [];
        foreach ($touched as $lineId) {
            $types = self::differentTypes($beforeDims[$lineId] ?? [], $beforeSplits[$lineId] ?? [], $dims[$lineId] ?? [], $splits[$lineId] ?? []);
            if ($types !== []) $out[$lineId] = $types;
        }
        return $out;
    }

    /**
     * Změna řádků stornovaného zápisu se promítne do jejich zrcadel v protizápisu. Přenáší se jen
     * typy, které uložení na řádku originálu změnilo (hodnota, rozpad i jejich původ); ostatní typy
     * řádku protizápisu, třeba ruční úprava v deníku, zůstanou. Řádek, který uložení na originálu
     * nezměnilo, se nemění ani v protizápisu: ruční rozdíl mezi zápisy páru (O2) opravuje uživatel
     * v deníku. Dvojice protizápisu přeúčtované opravným zápisem se promítnou i do něj.
     *
     * @param list<array<string,mixed>> $originalRows řádky originálu (pořadí line_no)
     * @param array<string,mixed> $reversal zamčený protizápis ({@see DimensionPeriodGuard::lockEntries()})
     * @param array<int,list<int>> $changed řádek originálu => změněné typy
     * @param array<int,array<int,list<?int>>> $released viz {@see followCorrections()}
     */
    public function mirrorReversal(int $supplierId, int $originalId, array $originalRows, array $reversal, array $changed, array $released = []): int
    {
        $reversalId = (int) $reversal['id'];
        $carried = $further = [];
        if ($changed !== [] || $released !== []) {
            $rows = $this->rows($supplierId, $reversalId);
            try {
                $map = CancelledDocumentPair::mirror($originalId, $this->withoutReversedPairs($supplierId, $originalId, $originalRows), $reversalId, $rows);
            } catch (DimensionException $e) {
                // Uložení na zápisu nic nemění a protizápis hodnotu dokladu před změnou nenese (uživatel oba zápisy
                // upravil v deníku, jak radí hláška): není co odmítat.
                if ($changed !== [] || $this->holdsReleased($supplierId, $reversalId, $rows, $originalRows, $released)) throw $e;
                $map = [];
            }
            $moves = [];
            // Řádky dvojice stornované nebo přeúčtované před stornem dokladu zrcadlo nemají
            // (storno celého zápisu je vynechá); mění se jen na originálu a v opravném zápisu.
            foreach (array_intersect_key($changed, $map) as $lineId => $types) {
                $moves[$map[$lineId]] = [$lineId, $types];
            }
            $moves = $this->withReleased($supplierId, $reversalId, array_flip($map), $moves, $released);
            $carried = $this->carry($supplierId, $reversal, $rows, $moves, static fn (): DimensionException => new DimensionException(
                'cancelled_document_repost', CancelledDocumentPair::REPOST_ACCOUNT_MESSAGE . '#' . $originalId . ', #' . $reversalId, 409));
            $further = $this->releasedFurther($supplierId, $originalId, $reversalId, array_flip($map), $released);
        }
        return count($carried) + $this->followCorrections($supplierId, $reversalId, $carried, $further, true);
    }

    /**
     * Promítne změny řádků zápisu do opravných zápisů jeho dvojic: do zrcadla (stejný účet, opačná
     * částka), aby se dvojice po dimenzi vynulovala, a do nové dvojice (stejná částka se znaménkem),
     * která obsah dvojice nese dál. Na zápis opravený dál navazuje stejně.
     *
     * Dva oddělené kroky: změna, kterou uložení dělá ({@see propagate()}), se provede v celém řetězu,
     * nebo se celé uložení odmítne. Dorovnání staršího stavu ({@see align()}) uložení nikdy nebrání.
     *
     * @param array<int,list<int>> $changed řádek zápisu `$entryId` => typy, které uložení změnilo
     * @param array<int,array<int,list<?int>>> $released řádek => typ => hodnoty dokladu před změnou: řádek
     *        změnu dokladu nesl už dřív (ruční úprava v deníku), navazující zápis s hodnotou před změnou ji převezme
     * @param bool $withReversal sledovat i storno samotného zápisu `$entryId` (protizápis stornovaného dokladu)
     */
    public function followCorrections(int $supplierId, int $entryId, array $changed, array $released = [], bool $withReversal = false): int
    {
        $lines = [];
        $this->propagate($supplierId, $entryId, $changed, $released, $withReversal, $lines);
        $this->align($supplierId, $entryId, $withReversal, $lines);
        return count($lines);
    }

    /**
     * Zápisy přímo navazující na zápis a přiřazení jejich řádků. `map` null = navazující zápis neodpovídá
     * (ručně upravený, nebo starší než zápis, který opravuje: vzniká vždy až po něm, vazba zpět je poškozený deník).
     *
     * @return list<array{entry:array<string,mixed>, rows:list<array<string,mixed>>, scope:array<int,int>, map:array<int,int>|null, backward:bool}>
     */
    private function targets(int $supplierId, int $entryId, bool $withReversal): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT pair_no, reversal_entry_id, reversal_pair_no, replacement_pair_no FROM journal_pair_reversals
              WHERE supplier_id = ? AND entry_id = ? ORDER BY reversal_entry_id, pair_no FOR UPDATE'
        );
        $stmt->execute([$supplierId, $entryId]);
        $links = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $link) {
            $links[(int) $link['reversal_entry_id']][] = $link;
        }
        if ($withReversal) {
            $reversedBy = $this->guard->lockEntries($supplierId, [$entryId])[$entryId]['reversed_by'] ?? null;
            if ($reversedBy !== null) $links[(int) $reversedBy] ??= [];
        }
        if ($links === []) {
            return [];
        }
        $sourceRows = $this->rows($supplierId, $entryId);
        $out = [];
        foreach ($this->guard->lockEntries($supplierId, array_keys($links)) as $targetId => $target) {
            $rows = $this->rows($supplierId, $targetId);
            $scope = $links[$targetId] === []
                ? $this->withoutReversedPairs($supplierId, $entryId, $sourceRows)
                : self::pairRows($sourceRows, array_map(static fn (array $l): int => (int) $l['pair_no'], $links[$targetId]));
            $out[] = [
                'entry' => $target,
                'rows' => $rows,
                'scope' => array_flip(array_map(static fn (array $r): int => (int) $r['id'], $scope)),
                'map' => match (true) {
                    $targetId <= $entryId => null,
                    $links[$targetId] === [] => self::reversalMap($entryId, $scope, $targetId, $rows),
                    default => self::correctionMap($sourceRows, $links[$targetId], $rows),
                },
                'backward' => $targetId <= $entryId,
            ];
        }
        return $out;
    }

    /**
     * Povinná změna: co uložení změnilo na řádcích zápisu, se promítne do celého řetězu, nebo se odmítne vše.
     *
     * @param array<int,list<int>> $changed
     * @param array<int,array<int,list<?int>>> $released
     * @param array<int,true> $lines změněné řádky navazujících zápisů (doplní)
     */
    private function propagate(int $supplierId, int $entryId, array $changed, array $released, bool $withReversal, array &$lines): void
    {
        if ($changed === [] && $released === []) {
            return;
        }
        foreach ($this->targets($supplierId, $entryId, $withReversal) as ['entry' => $target, 'rows' => $rows, 'scope' => $scope, 'map' => $map]) {
            $relevant = array_intersect_key($changed, $scope);
            if ($map === null) {
                if ($relevant === [] && !$this->holdsReleased($supplierId, (int) $target['id'], $rows, $this->rows($supplierId, $entryId), array_intersect_key($released, $scope))) continue;
                throw new DimensionException('pair_correction_mismatch', CancelledDocumentPair::CORRECTION_MISMATCH_MESSAGE . '#' . $entryId . ', #' . $target['id'], 409);
            }
            $moves = [];
            foreach ($map as $to => $from) {
                if (isset($relevant[$from])) $moves[$to] = [$from, $relevant[$from]];
            }
            $moves = $this->withReleased($supplierId, (int) $target['id'], $map, $moves, $released);
            $carried = $this->carryRequired($supplierId, $entryId, $target, $rows, $moves, $map);
            $lines += array_fill_keys(array_keys($carried), true);
            // Dál je povinné jen to, co změnilo uložení; typy dorovnané spolu s tím posoudí align().
            $required = [];
            foreach ($carried as $lineId => $types) {
                $types = array_values(array_intersect($types, $moves[$lineId][1] ?? []));
                if ($types !== []) $required[$lineId] = $types;
            }
            $this->propagate($supplierId, (int) $target['id'], $required, $this->releasedFurther($supplierId, $entryId, (int) $target['id'], $map, $released), true, $lines);
        }
    }

    /**
     * Doplní přesuny o typy, které doklad změnil, ale řádek zdroje je měl upravené už dřív: jen tam, kde
     * navazující řádek nese stav, který doklad určoval před změnou. Jiná (ruční) hodnota zůstane.
     *
     * @param array<int,int> $map řádek cíle => řádek zdroje
     * @param array<int,array{0:int,1:list<int>}> $moves
     * @param array<int,array<int,list<?int>>> $released
     * @return array<int,array{0:int,1:list<int>}>
     */
    private function withReleased(int $supplierId, int $targetId, array $map, array $moves, array $released): array
    {
        if (array_intersect_key($released, array_flip($map)) === []) {
            return $moves;
        }
        $state = $this->state($supplierId, $targetId);
        foreach ($map as $to => $from) {
            foreach ($released[$from] ?? [] as $typeId => $before) {
                if ($this->isReleased($supplierId, $targetId, $to, $typeId, $before, $state)) {
                    $moves[$to] = [$from, array_values(array_unique([...($moves[$to][1] ?? []), $typeId]))];
                }
            }
        }
        return $moves;
    }

    /** @return array{0:array<int,mixed>,1:array<int,mixed>,2:array<int,mixed>,3:array<int,mixed>} dimenze, rozpady a jejich původ */
    private function state(int $supplierId, int $entryId): array
    {
        $a = $this->assignments;
        return [$a->entryLineDimensions($supplierId, $entryId, true), $a->entryLineSplits($supplierId, $entryId, true),
            $a->entryLineOrigins($supplierId, $entryId, true), $a->entryLineSplitOrigins($supplierId, $entryId, true)];
    }

    /**
     * Nese řádek stav, který doklad určoval před změnou (null = rozpad, 0 = nic)? Stejnou, ale ručně zadanou
     * hodnotu nebo vlastní rozpad odliší původ.
     *
     * @param list<?int> $before
     * @param array{0:array<int,mixed>,1:array<int,mixed>,2:array<int,mixed>,3:array<int,mixed>} $state
     */
    private function isReleased(int $supplierId, int $entryId, int $lineId, int $typeId, array $before, array $state): bool
    {
        $value = isset($state[0][$lineId][$typeId]) ? (int) $state[0][$lineId][$typeId] : null;
        $empty = $value === null && empty($state[1][$lineId][$typeId]);
        return in_array($empty ? 0 : $value, $before, true)
            && !$this->isManual($supplierId, $entryId, $lineId, $typeId, $state);
    }

    /**
     * Zápis, jehož řádky přiřadit nejde: zůstala by na něm hodnota dokladu před změnou? Porovnávají se řádky
     * na stejném účtu, nemá-li zápis žádný takový, všechny.
     *
     * @param list<array<string,mixed>> $rows řádky navazujícího zápisu
     * @param list<array<string,mixed>> $sourceRows
     * @param array<int,array<int,list<?int>>> $released řádek zdroje => typ => hodnoty
     */
    private function holdsReleased(int $supplierId, int $targetId, array $rows, array $sourceRows, array $released): bool
    {
        if ($released === []) {
            return false;
        }
        $state = $this->state($supplierId, $targetId);
        foreach ($sourceRows as $source) {
            $types = $released[(int) $source['id']] ?? [];
            if ($types === []) continue;
            $same = array_filter($rows, static fn (array $row): bool => (int) $row['account_id'] === (int) $source['account_id']);
            foreach ($same === [] ? $rows : $same as $row) {
                foreach ($types as $typeId => $before) {
                    if ($this->isReleased($supplierId, $targetId, (int) $row['id'], $typeId, $before, $state)) return true;
                }
            }
        }
        return false;
    }

    /**
     * Hodnoty dokladu před změnou pro další článek řetězu: nese-li navazující řádek stejný stav jako jeho zdroj
     * (převzal ho teď, nebo ho měl už dřív z ruční úpravy), mohou je mít ještě zápisy, které navazují na něj.
     *
     * @param array<int,int> $map řádek cíle => řádek zdroje
     * @param array<int,array<int,list<?int>>> $released řádek zdroje => typ => hodnoty
     * @return array<int,array<int,list<?int>>> řádek cíle => typ => hodnoty
     */
    private function releasedFurther(int $supplierId, int $sourceId, int $targetId, array $map, array $released): array
    {
        $map = array_filter($map, static fn (int $from): bool => isset($released[$from]));
        if ($map === []) {
            return [];
        }
        $a = $this->assignments;
        [$dims, $splits] = [$a->entryLineDimensions($supplierId, $sourceId, true), $a->entryLineSplits($supplierId, $sourceId, true)];
        [$targetDims, $targetSplits] = [$a->entryLineDimensions($supplierId, $targetId, true), $a->entryLineSplits($supplierId, $targetId, true)];
        $out = [];
        foreach ($map as $to => $from) {
            $different = self::differentTypes($targetDims[$to] ?? [], $targetSplits[$to] ?? [], $dims[$from] ?? [], $splits[$from] ?? []);
            $same = array_diff_key($released[$from], array_flip($different));
            if ($same !== []) $out[$to] = $same;
        }
        return $out;
    }

    /**
     * @param array<int,array{0:int,1:list<int>}> $moves řádek cíle => [řádek zdroje, typy]
     * @param array<int,int> $map řádek cíle => řádek zdroje
     * @return array<int,list<int>> řádek cíle => změněné typy
     */
    private function carryRequired(int $supplierId, int $entryId, array $target, array $rows, array $moves, array $map): array
    {
        if ($moves === []) {
            return [];
        }
        $targetId = (int) $target['id'];
        $conflict = self::accountConflict($entryId, $targetId);
        try {
            return $this->guard->transaction(fn (): array => $this->carry($supplierId, $target, $rows, $moves, $conflict));
        } catch (PostingException|JointAllocationException|DimensionException $e) {
            // Změna sama neprojde, protože řádek nese starší hodnotu jiného typu: zkusí se i s dorovnáním.
            $all = $moves;
            foreach ($this->staleTypes($supplierId, $entryId, $targetId, $map) as $to => $types) {
                $all[$to] = [$map[$to], array_values(array_unique([...($moves[$to][1] ?? []), ...$types]))];
            }
            if ($all != $moves) {
                try {
                    return $this->guard->transaction(fn (): array => $this->carry($supplierId, $target, $rows, $all, $conflict));
                } catch (PostingException|JointAllocationException|DimensionException) {
                    // Rozhoduje původní důvod odmítnutí.
                }
            }
            // Navazující zápis se z detailu dokladu nenajde: hláška bez čísla zápisu dostane čísla obou.
            $message = $e->getMessage();
            if (!str_contains($message, '#')) $message .= ' Zápis: #' . $entryId . ', #' . $targetId;
            throw DimensionException::from($e, $message);
        }
    }

    /**
     * Dorovná navazující zápisy, které starší uložení dokladu minulo (před tím, než se sem dimenze promítaly),
     * podle řádků, na které navazují, i když se samy nemění ({@see staleTypes()}). Co kvůli zámku, ruční
     * úpravě nebo modulu vlastnícímu řádky nejde, zůstane, jak je; každý zápis řetězu se posuzuje zvlášť.
     *
     * @param array<int,true> $lines změněné řádky navazujících zápisů (doplní)
     */
    private function align(int $supplierId, int $entryId, bool $withReversal, array &$lines): void
    {
        foreach ($this->targets($supplierId, $entryId, $withReversal) as ['entry' => $target, 'rows' => $rows, 'map' => $map, 'backward' => $backward]) {
            if ($backward) {
                continue;
            }
            $targetId = (int) $target['id'];
            $moves = [];
            foreach ($map === null ? [] : $this->staleTypes($supplierId, $entryId, $targetId, $map) as $to => $types) {
                $moves[$to] = [$map[$to], $types];
            }
            if ($moves !== []) {
                try {
                    $lines += array_fill_keys(array_keys($this->guard->transaction(
                        fn (): array => $this->carry($supplierId, $target, $rows, $moves, self::accountConflict($entryId, $targetId)))), true);
                } catch (\RuntimeException $e) {
                    // Odmítnutí zámkem nebo modulem dorovnání jen vynechá; chyba databáze jde dál.
                    if ($e instanceof \PDOException || TransactionFailure::aborted($e)) throw $e;
                }
            }
            $this->align($supplierId, $targetId, true, $lines);
        }
    }

    /**
     * Které z typů na řádcích zápisu zadal uživatel v deníku nebo o nich rozhodl jiný modul ({@see isManual()})?
     *
     * @param array<int,list<int>> $types řádek => typy
     * @return array<int,list<int>>
     */
    public function manualTypes(int $supplierId, int $entryId, array $types): array
    {
        if ($types === []) {
            return [];
        }
        $state = $this->state($supplierId, $entryId);
        $out = [];
        foreach ($types as $lineId => $typeIds) {
            foreach ($typeIds as $typeId) {
                if ($this->isManual($supplierId, $entryId, $lineId, $typeId, $state)) $out[$lineId][] = $typeId;
            }
        }
        return $out;
    }

    /** @return \Closure():DimensionException */
    private static function accountConflict(int $entryId, int $targetId): \Closure
    {
        return static fn (): DimensionException => new DimensionException(
            'pair_correction_account', CancelledDocumentPair::CORRECTION_ACCOUNT_MESSAGE . '#' . $entryId . ', #' . $targetId, 409);
    }

    /**
     * Typy, ve kterých se řádek navazujícího zápisu liší od řádku, na který navazuje, a rozdíl nevznikl ruční
     * úpravou v deníku (O2) ani rozhodnutím jiného modulu, viz {@see isManual()}.
     *
     * @param array<int,int> $map řádek cíle => řádek zdroje
     * @return array<int,list<int>>
     */
    private function staleTypes(int $supplierId, int $entryId, int $targetId, array $map): array
    {
        $a = $this->assignments;
        $load = static fn (int $id): array => [$a->entryLineDimensions($supplierId, $id, true), $a->entryLineSplits($supplierId, $id, true)];
        $state = [$entryId => $load($entryId), $targetId => $load($targetId)];
        $out = [];
        foreach ($map as $to => $from) {
            foreach (self::differentTypes($state[$targetId][0][$to] ?? [], $state[$targetId][1][$to] ?? [],
                $state[$entryId][0][$from] ?? [], $state[$entryId][1][$from] ?? []) as $typeId) {
                foreach (isset($state[$entryId][2]) ? [] : [$entryId, $targetId] as $id) {
                    array_push($state[$id], $a->entryLineOrigins($supplierId, $id, true), $a->entryLineSplitOrigins($supplierId, $id, true));
                }
                if (!$this->isManual($supplierId, $entryId, $from, $typeId, $state[$entryId])
                    && !$this->isManual($supplierId, $targetId, $to, $typeId, $state[$targetId])) $out[$to][] = $typeId;
            }
        }
        return $out;
    }

    /**
     * Rozhodl o typu na řádku někdo jiný než doklad? Dorovnat jde jen stav, jehož původ je doložený z dokladu
     * a jeho výchozích hodnot (doklad, firma, klient, zakázka, pravidlo, karta):
     *   • ruční hodnota (`journal:<zápis>:…`) a hodnota s jiným původem (rozhodnutí J6, modul) se nemění,
     *   • hodnota odvozená implikací jde se svým zdrojem na řádku: k ručnímu středisku patří jeho Činnost,
     *   • chybějící hodnotu a hodnotu bez doloženého původu rozhodne záznam o úpravě řádků zápisu.
     *
     * @param array{0:array<int,array<int,int>>,1:array<int,array<int,array<int,float>>>,2:array<int,array<int,mixed>>,3:array<int,array<int,mixed>>} $state dimenze, rozpady a jejich původ
     */
    private function isManual(int $supplierId, int $entryId, int $lineId, int $typeId, array $state): bool
    {
        [$dims, $splits, $origins, $splitOrigins] = array_map(static fn (array $byLine): array => $byLine[$lineId] ?? [], $state);
        $assigned = isset($dims[$typeId]) ? [$origins[$typeId] ?? []] : [];
        foreach ($splits[$typeId] ?? [] as $valueId => $_) $assigned[] = $splitOrigins[$typeId][$valueId] ?? [];
        if ($assigned === []) {
            return $this->editedByHand($supplierId, $entryId);
        }
        foreach ($assigned as $origin) {
            [$kind, $ref] = [(string) ($origin['origin'] ?? 'unknown'), (string) ($origin['ref'] ?? '')];
            if ($kind === 'unknown' || ($kind === 'explicit' && $ref === '')) {
                if ($this->editedByHand($supplierId, $entryId)) return true;
            } elseif ($kind === 'derived' && preg_match('/^implication:(type:)?(\d+)$/D', $ref, $m) === 1) {
                $source = $m[1] !== '' ? (int) $m[2] : (array_search((int) $m[2], $dims, true)
                    ?: array_find_key($splits, static fn (array $shares): bool => isset($shares[(int) $m[2]])));
                if (!$source || (int) $source === $typeId || $this->isManual($supplierId, $entryId, $lineId, (int) $source, $state)) return true;
            } elseif ($kind === 'explicit') {
                // Zrcadlo převzalo i původ: ruční hodnota řádku, který ruší, tady ruční úprava není.
                if (!str_starts_with($ref, 'document:') && (!str_starts_with($ref, 'journal:') || str_starts_with($ref, 'journal:' . $entryId . ':'))) return true;
            } elseif (!in_array($kind, ['company_default', 'entity_default', 'rule_default', 'bank_rule_default', 'card_default'], true)
                || str_starts_with($ref, 'j6_bulk:')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Upravil někdo dimenze řádků zápisu v deníku (jednotlivě nebo hromadnou akcí)? Auditní stopu smí úklid
     * promazat ({@see ActivityLogHashChain::prune()}): zápis starší než její začátek se bere jako upravený,
     * protože opak už doložit nejde.
     */
    private function editedByHand(int $supplierId, int $entryId): bool
    {
        if (!isset($this->editedByHand[$entryId])) {
            $stmt = $this->db->pdo()->prepare(
                "SELECT EXISTS (SELECT 1 FROM activity_log WHERE entity_type = 'dimension' AND entity_id = ? AND action = 'dimension.journal_lines_updated' AND supplier_id = ?)
                     OR EXISTS (SELECT 1 FROM import_jobs j JOIN accounting_bulk_items i ON i.job_id = j.id AND i.source_type = 'journal_entry' AND i.source_id = ? AND i.status = 'applied'
                                 WHERE j.supplier_id = ? AND j.source = 'bulk_action' AND JSON_VALUE(j.params, '$.operation') = ?)
                     OR EXISTS (SELECT 1 FROM journal_entries WHERE id = ? AND supplier_id = ? AND created_at < ?)"
            );
            $stmt->execute([$entryId, $supplierId, $entryId, $supplierId, SetDimensionsOperation::KEY,
                $entryId, $supplierId, (new ActivityLogHashChain($this->db))->prunedBefore() ?? '1970-01-02 00:00:00']);
            $this->editedByHand[$entryId] = (bool) $stmt->fetchColumn();
        }
        return $this->editedByHand[$entryId];
    }

    /**
     * Přenese na řádky navazujícího zápisu dané typy z řádků zdroje: hodnotu, rozpad i jejich původ.
     * Ostatní typy cílového řádku zůstanou (ruční úprava v deníku, O2).
     *
     * @param array<string,mixed> $target zamčená hlavička cílového zápisu
     * @param list<array<string,mixed>> $rows všechny řádky cílového zápisu
     * @param array<int,array{0:int,1:list<int>}> $moves řádek cíle => [řádek zdroje, typy]
     * @param \Closure():DimensionException $accountConflict účtotvorná dimenze by na řádku cíle změnila účet
     * @return array<int,list<int>> řádek cíle => změněné typy
     */
    private function carry(int $supplierId, array $target, array $rows, array $moves, \Closure $accountConflict): array
    {
        if ($moves === []) {
            return [];
        }
        $targetId = (int) $target['id'];
        $a = $this->assignments;
        $sources = array_values(array_unique(array_column($moves, 0)));
        [$dims, $splits] = [$a->lineDimensions($supplierId, $sources, true), $a->lineSplits($supplierId, $sources, true)];
        [$origins, $splitOrigins] = [$a->lineOrigins($supplierId, $sources, true), $a->lineSplitOrigins($supplierId, $sources, true)];
        [$currentDims, $currentSplits] = [$a->entryLineDimensions($supplierId, $targetId, true), $a->entryLineSplits($supplierId, $targetId, true)];
        [$currentOrigins, $currentSplitOrigins] = [$a->entryLineOrigins($supplierId, $targetId, true), $a->entryLineSplitOrigins($supplierId, $targetId, true)];
        $plan = [];
        $changed = [];
        foreach ($moves as $id => [$lineId, $types]) {
            [$d, $s, $o, $so] = [$currentDims[$id] ?? [], $currentSplits[$id] ?? [], $currentOrigins[$id] ?? [], $currentSplitOrigins[$id] ?? []];
            foreach ($types as $typeId) {
                unset($d[$typeId], $s[$typeId], $o[$typeId], $so[$typeId]);
                if (isset($dims[$lineId][$typeId])) {
                    $d[$typeId] = $dims[$lineId][$typeId];
                    if (isset($origins[$lineId][$typeId])) $o[$typeId] = $origins[$lineId][$typeId];
                }
                if (isset($splits[$lineId][$typeId])) {
                    $s[$typeId] = $splits[$lineId][$typeId];
                    if (isset($splitOrigins[$lineId][$typeId])) $so[$typeId] = $splitOrigins[$lineId][$typeId];
                }
            }
            $different = self::differentTypes($currentDims[$id] ?? [], $currentSplits[$id] ?? [], $d, $s);
            if ($different === []) continue;
            ksort($d);
            ksort($s);
            $plan[$id] = [$d, $s, $o, $so];
            $changed[$id] = $different;
        }
        if ($plan === []) {
            return [];
        }
        $this->guard->assertMutable($target);
        $previous = [];
        $prospective = [];
        $old = [];
        foreach ($rows as $row) {
            unset($row['pair_no']);
            $id = (int) $row['id'];
            $old[$id] = ['dimensions' => $currentDims[$id] ?? [], 'dimension_splits' => $currentSplits[$id] ?? []];
            $previous[] = $row + $old[$id];
            $prospective[] = $row + (isset($plan[$id]) ? ['dimensions' => $plan[$id][0], 'dimension_splits' => $plan[$id][1]] : $old[$id]);
        }
        // Účtotvorná dimenze: nová hodnota by na řádku mohla chtít jinou analytiku (nová dvojice leží na
        // jiném účtu, mapa platí k datu zápisu). Tiše se nepřerazítkuje.
        $projected = (new DimensionAccountRouter($this->db))->projectForEntry($supplierId, (string) $target['entry_date'],
            array_values(array_filter($prospective, static fn (array $row): bool => isset($plan[(int) $row['id']]))), $this->singleAnalytics, $old, true);
        if ($projected['conflicts'] !== []) {
            throw $accountConflict();
        }
        $missing = self::missingBefore($this->db, $supplierId, $rows, $currentDims, $currentSplits);
        foreach ($this->restoredEmpty ?? [] as $lineId => $types) $missing[$lineId] = ($missing[$lineId] ?? []) + $types;
        (new SystemDimensionWritePolicy($this->db))->assertJournal($target + ['supplier_id' => $supplierId], $prospective, $this->restoredEmpty !== null ? $prospective : $previous, $missing);
        // Zápis se může v jednom uložení měnit vícekrát, platí stav před první změnou.
        $this->keptEmpty += $missing;
        foreach ($plan as $id => [$d, $s, $o, $so]) {
            $a->replaceLineDimensions($supplierId, $id, $d, $o);
            $a->replaceLineSplits($supplierId, $id, $s, $so);
        }
        return $changed;
    }

    /**
     * Řádky opravného zápisu k řádkům dvojic: zrcadlo podle účtu a opačné částky se znaménkem (pořadí
     * řádků mít nemusí), nová dvojice podle stejné částky se znaménkem. Řádky dvojice mají znaménka
     * opačná, červené storno i pořadí stran tak přiřazení nezmění. Účet nové dvojice smí být jakýkoli,
     * přeúčtování ho na místě mění. Neshoda (ručně upravený opravný zápis) = null.
     *
     * @param list<array<string,mixed>> $sourceRows
     * @param list<array<string,mixed>> $links
     * @param list<array<string,mixed>> $rows řádky opravného zápisu
     * @return array<int,int>|null řádek opravného zápisu => řádek dvojice
     */
    private static function correctionMap(array $sourceRows, array $links, array $rows): ?array
    {
        $out = [];
        foreach ($links as $link) {
            $pair = self::pairRows($sourceRows, [(int) $link['pair_no']]);
            $mirror = self::match($pair, self::pairRows($rows, [(int) $link['reversal_pair_no']]), -1, true);
            $replacement = $link['replacement_pair_no'] === null
                ? [] : self::match($pair, self::pairRows($rows, [(int) $link['replacement_pair_no']]), 1, false);
            if ($pair === [] || $mirror === null || $replacement === null) {
                return null;
            }
            $out += $mirror + $replacement;
        }
        return $out;
    }

    /**
     * Opravný zápis stornovaný celý: protizápis zrcadlí jeho řádky bez dvojic opravených dřív.
     *
     * @return array<int,int>|null řádek protizápisu => řádek opravného zápisu
     */
    private static function reversalMap(int $entryId, array $sourceRows, int $targetId, array $rows): ?array
    {
        try {
            return array_flip(CancelledDocumentPair::mirror($entryId, $sourceRows, $targetId, $rows));
        } catch (DimensionException) {
            return null;
        }
    }

    /**
     * @param list<array<string,mixed>> $pair
     * @param list<array<string,mixed>> $candidates
     * @return array<int,int>|null řádek kandidáta => řádek dvojice
     */
    private static function match(array $pair, array $candidates, int $sign, bool $sameAccount): ?array
    {
        if (count($pair) !== count($candidates)) {
            return null;
        }
        $signed = static fn (array $l): int => ($l['side'] === 'debit' ? 1 : -1) * JournalLineAmount::signedCents($l);
        $out = [];
        foreach ($pair as $line) {
            $found = array_find_key($candidates, static fn (array $c): bool => $signed($c) === $sign * $signed($line)
                && (!$sameAccount || (int) $c['account_id'] === (int) $line['account_id']));
            if ($found === null) return null;
            $out[(int) $candidates[$found]['id']] = (int) $line['id'];
            unset($candidates[$found]);
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $rows @param list<int> $pairNos @return list<array<string,mixed>> */
    private static function pairRows(array $rows, array $pairNos): array
    {
        return array_values(array_filter($rows, static fn (array $r): bool => $r['pair_no'] !== null && in_array((int) $r['pair_no'], $pairNos, true)));
    }

    /** @return list<int> typy, ve kterých se řádky liší hodnotou nebo rozpadem */
    private static function differentTypes(array $dims, array $splits, array $otherDims, array $otherSplits): array
    {
        return array_values(array_filter(
            array_unique([...array_keys($dims), ...array_keys($splits), ...array_keys($otherDims), ...array_keys($otherSplits)]),
            static fn (int $typeId): bool => ($dims[$typeId] ?? null) !== ($otherDims[$typeId] ?? null)
                || !DimensionAssignmentRepository::sameSplits([$typeId => $splits[$typeId] ?? []], [$typeId => $otherSplits[$typeId] ?? []]),
        ));
    }

    /** @return list<array<string,mixed>> */
    private function rows(int $supplierId, int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, account_id, side, amount, is_red_storno, currency_code, pair_no FROM journal_entry_lines
              WHERE supplier_id = ? AND entry_id = ? ORDER BY line_no, id FOR UPDATE'
        );
        $stmt->execute([$supplierId, $entryId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Řádky zápisu bez dvojic, které před stornem celého zápisu stornovalo nebo přeúčtovalo storno
     * dvojice (`journal_pair_reversals`): storno celého zápisu je nezrcadlí
     * ({@see \MyInvoice\Service\Accounting\PostingService} reverseOnce, `reversedPairNos`).
     *
     * @param list<array<string,mixed>> $rows řádky zápisu (pořadí line_no)
     * @return list<array<string,mixed>>
     */
    private function withoutReversedPairs(int $supplierId, int $entryId, array $rows): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT l.id FROM journal_entry_lines l
               JOIN journal_pair_reversals r ON r.supplier_id = l.supplier_id AND r.entry_id = l.entry_id AND r.pair_no = l.pair_no
              WHERE l.supplier_id = ? AND l.entry_id = ? FOR UPDATE'
        );
        $stmt->execute([$supplierId, $entryId]);
        $reversed = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        return $reversed === [] ? $rows : array_values(array_filter($rows, static fn (array $row): bool => !isset($reversed[(int) $row['id']])));
    }
}
