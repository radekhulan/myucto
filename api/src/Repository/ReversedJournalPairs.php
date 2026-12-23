<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

/**
 * Stornovaný pár deníku: originál a jeho storno celého zápisu (`reversed_by`) uvnitř okna sestavy. SSOT pro hlavní
 * knihu bez stornovaných zápisů ({@see LedgerReportRepository}) i neutrální pár v podkladech J6
 * ({@see \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6ReversedPairs}). Výběr páru:
 * - oba zápisy leží v okně a ve stejném účetním období (pár přes hranici okna nebo roku zůstává, jeho polovina je
 *   v PS nebo v uzávěrce),
 * - originál není stornem zápisu z okna ani zápisu po něm (stornovaný zápis před oknem je v PS) a storno nemá vlastní
 *   storno datované do konce okna, ani před oknem (bez ohledu na účetní období, pojistky jen ponechávají víc řádků):
 *   řetězec A → B → C zůstává celý; je-li A před oknem (v PS), vypadne B + C,
 * - originál ani storno nemají storno vybraných dvojic (storno celého zápisu pak zrcadlí jen zbylé dvojice) a nejsou
 *   samy stornem dvojic (storno storna dvojice obnovuje dvojici, řetězec zůstává celý),
 * - na storno neukazuje jiný zápis (vazbu 1 : 1 drží jen dnešní cesty, ne import),
 * - nejde o otevírací ani závěrkový zápis (otevírací z `from` patří do PS).
 * Výběr páru neověřuje, že se pár vyruší: to doplní každý odběratel podle svých řádků (kniha na každém účtu, J6 navíc
 * v buňce členění).
 */
final class ReversedJournalPairs
{
    /**
     * Dotaz vrací `o_id` (originál) a `s_id` (storno); alias `o` a `s` lze dál omezit připojenou podmínkou `AND …`.
     * Parametry v pořadí {@see params()}. Vyloučení jsou levá spojení s `IS NULL`, ne `NOT EXISTS`: poddotaz MariaDB
     * (`exists_to_in`) převádí na materializaci všech storen firmy i z dalších let a stránka podkladů J6 by se s nimi
     * zdražovala. Spojení čtou jen záznamy k danému páru, proto má každé jednu rovnost a vynucený index.
     */
    public static function sql(): string
    {
        return self::entrySql('LEFT JOIN journal_pair_reversals po FORCE INDEX (PRIMARY) ON po.supplier_id = o.supplier_id AND po.entry_id = o.id
                  LEFT JOIN journal_pair_reversals ps FORCE INDEX (PRIMARY) ON ps.supplier_id = o.supplier_id AND ps.entry_id = s.id
                  LEFT JOIN journal_pair_reversals ro FORCE INDEX (idx_jpr_reversal) ON ro.supplier_id = o.supplier_id AND ro.reversal_entry_id = o.id',
            'po.entry_id IS NULL AND ps.entry_id IS NULL');
    }

    /**
     * Páry celých zápisů pro J6: jako {@see sql()}, ale i originál, jehož některé dvojice byly opravené dřív. Storno celého
     * zápisu zrcadlí jen zbylé dvojice (PostingService::reverseOnce) a po něm už opravit dvojici nejde, takže stranou páru
     * jsou řádky originálu mimo dvojice z `journal_pair_reversals`; opravená dvojice tvoří vlastní pár
     * ({@see correctedPairsSql()}). Hlavní kniha takový zápis nechává celý, dvojice nevyřazuje. Oprava dvojice storna datovaná
     * po okně pár neruší: podklady posouzeného roku by jinak měnil zápis z dalšího roku. Opravný zápis dvojic zápisu před
     * oknem a jeho storno pár tvoří, stejně jako B + C řetězce A → B → C s A před oknem.
     */
    public static function remainingEntriesSql(): string
    {
        return self::entrySql(self::correctionInWindow('ps', 'ps.entry_id = s.id') . self::correctedInWindow('ro', 'ro.reversal_entry_id = o.id'),
            'ps.entry_id IS NULL');
    }

    /** @return list<int|string> parametry {@see remainingEntriesSql()} pro okno `from`–`to` (včetně) */
    public static function remainingEntriesParams(int $supplierId, string $from, string $to): array
    {
        return [$from, $to, $to, $from, $supplierId, $from, $to, $from, $to];
    }

    /** Vazba opravené dvojice, jejíž opravný zápis je datovaný do konce okna (jeden parametr `to`). */
    private static function correctionInWindow(string $alias, string $on): string
    {
        return "LEFT JOIN (journal_pair_reversals {$alias} FORCE INDEX (PRIMARY)
                      JOIN journal_entries {$alias}e FORCE INDEX (uq_je_supplier_id) ON {$alias}e.supplier_id = {$alias}.supplier_id
                       AND {$alias}e.id = {$alias}.reversal_entry_id AND {$alias}e.posted_at IS NOT NULL AND {$alias}e.entry_date <= ?)
                    ON {$alias}.supplier_id = o.supplier_id AND {$on}";
    }

    /** Vazba dvojice opravené tímto zápisem, když opravený zápis neleží před oknem (jeden parametr `from`). */
    private static function correctedInWindow(string $alias, string $on): string
    {
        return "
                  LEFT JOIN (journal_pair_reversals {$alias} FORCE INDEX (idx_jpr_reversal)
                      JOIN journal_entries {$alias}e FORCE INDEX (uq_je_supplier_id) ON {$alias}e.supplier_id = {$alias}.supplier_id
                       AND {$alias}e.id = {$alias}.entry_id AND {$alias}e.entry_date >= ?)
                    ON {$alias}.supplier_id = o.supplier_id AND {$on}";
    }

    /** @param string $correctionJoins spojení na opravené dvojice (vždy i `ro`) @param string $corrections podmínka nad nimi mimo `ro` */
    private static function entrySql(string $correctionJoins, string $corrections): string
    {
        return "SELECT o.id AS o_id, s.id AS s_id
                  FROM journal_entries o
                  JOIN journal_entries s FORCE INDEX (uq_je_supplier_id) ON s.supplier_id = o.supplier_id AND s.id = o.reversed_by
                  LEFT JOIN journal_entries x FORCE INDEX (idx_je_supplier_reversed_by)
                    ON x.supplier_id = o.supplier_id AND x.reversed_by = o.id AND x.posted_at IS NOT NULL AND x.entry_date >= ?
                  LEFT JOIN journal_entries y FORCE INDEX (uq_je_supplier_id)
                    ON y.supplier_id = o.supplier_id AND y.id = s.reversed_by AND y.posted_at IS NOT NULL AND y.entry_date <= ?
                  LEFT JOIN journal_entries z FORCE INDEX (idx_je_supplier_reversed_by)
                    ON z.supplier_id = o.supplier_id AND z.reversed_by = s.id AND z.id <> o.id
                  {$correctionJoins}
                  LEFT JOIN journal_pair_reversals rs FORCE INDEX (idx_jpr_reversal) ON rs.supplier_id = o.supplier_id AND rs.reversal_entry_id = s.id
                 WHERE o.supplier_id = ? AND o.reversed_by IS NOT NULL
                   AND o.posted_at IS NOT NULL AND s.posted_at IS NOT NULL AND o.period_id = s.period_id
                   AND o.entry_date >= ? AND o.entry_date <= ? AND s.entry_date >= ? AND s.entry_date <= ?
                   AND o.source_type NOT IN ('opening', 'closing') AND s.source_type NOT IN ('opening', 'closing')
                   AND x.id IS NULL AND y.id IS NULL AND z.id IS NULL
                   AND {$corrections} AND ro.entry_id IS NULL AND rs.entry_id IS NULL";
    }

    /** @return list<int|string> parametry {@see sql()} pro okno `from`–`to` (včetně) */
    public static function params(int $supplierId, string $from, string $to): array
    {
        return [$from, $to, $supplierId, $from, $to, $from, $to];
    }

    /**
     * Stornovaná dvojice jednoduchého zápisu (`journal_pair_reversals`): dvojice originálu a její zrcadlo v opravném zápisu
     * (`o_id`, `o_pair`, `s_id`, `s_pair`), oba zápisy v okně a v témže účetním období. Nová dvojice přeúčtování
     * (`replacement_pair_no`) do páru nepatří. Hlavní kniha dvojice nevyřazuje, pravidlo používá jen J6. Stejně jako u celých
     * zápisů zůstává celý řetězec: stornovaná dvojice sama není stornem dvojice a její zápis stornem zápisu z okna ani
     * po něm (je-li první článek před oknem, vypadnou druhý a třetí), zrcadlo ani
     * opravný zápis nemají vlastní storno datované do konce okna (pozdější storno podklady posouzeného roku nemění)
     * a zrcadlo patří jediné dvojici. Alias `pr` lze dál omezit podmínkou `AND …`.
     */
    public static function correctedPairsSql(): string
    {
        $mirrorCorrection = self::correctionInWindow('ps', 'ps.entry_id = pr.reversal_entry_id AND ps.pair_no = pr.reversal_pair_no');
        $previousCorrection = self::correctedInWindow('po', 'po.reversal_entry_id = pr.entry_id AND po.reversal_pair_no = pr.pair_no');
        return "SELECT pr.entry_id AS o_id, pr.pair_no AS o_pair, pr.reversal_entry_id AS s_id, pr.reversal_pair_no AS s_pair
                  FROM journal_pair_reversals pr
                  JOIN journal_entries o FORCE INDEX (uq_je_supplier_id) ON o.supplier_id = pr.supplier_id AND o.id = pr.entry_id
                  JOIN journal_entries s FORCE INDEX (uq_je_supplier_id) ON s.supplier_id = pr.supplier_id AND s.id = pr.reversal_entry_id
                  LEFT JOIN journal_entries x FORCE INDEX (idx_je_supplier_reversed_by) ON x.supplier_id = pr.supplier_id AND x.reversed_by = o.id AND x.entry_date >= ?
                  LEFT JOIN journal_entries z FORCE INDEX (idx_je_supplier_reversed_by) ON z.supplier_id = pr.supplier_id AND z.reversed_by = s.id
                  {$previousCorrection}
                  LEFT JOIN journal_entries y FORCE INDEX (uq_je_supplier_id)
                    ON y.supplier_id = pr.supplier_id AND y.id = s.reversed_by AND y.posted_at IS NOT NULL AND y.entry_date <= ?
                  {$mirrorCorrection}
                  LEFT JOIN journal_pair_reversals pz FORCE INDEX (idx_jpr_reversal)
                    ON pz.supplier_id = pr.supplier_id AND pz.reversal_entry_id = pr.reversal_entry_id AND pz.reversal_pair_no = pr.reversal_pair_no
                       AND (pz.entry_id <> pr.entry_id OR pz.pair_no <> pr.pair_no)
                 WHERE pr.supplier_id = ?
                   AND o.posted_at IS NOT NULL AND s.posted_at IS NOT NULL AND o.period_id = s.period_id
                   AND o.entry_date >= ? AND o.entry_date <= ? AND s.entry_date >= ? AND s.entry_date <= ?
                   AND o.source_type NOT IN ('opening', 'closing') AND s.source_type NOT IN ('opening', 'closing')
                   AND x.id IS NULL AND y.id IS NULL AND z.id IS NULL AND po.entry_id IS NULL AND ps.entry_id IS NULL AND pz.entry_id IS NULL";
    }

    /** @return list<int|string> parametry {@see correctedPairsSql()} pro okno `from`–`to` (včetně) */
    public static function correctedPairsParams(int $supplierId, string $from, string $to): array
    {
        return [$from, $from, $to, $to, $supplierId, $from, $to, $from, $to];
    }
}
