<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use PDO;

/**
 * Úbytky fondu s odkazem na přijetí daru (vrácení daru, dar poskytnutý z fondu, jiné použití) z potvrzených
 * posouzení J6 (`nonprofit_tax_fund_decreases`). Úbytek snižuje, kolik lze z přijetí ještě čerpat.
 *
 * Jediné místo, které rozhoduje, který úbytek platí: posoudila ho poslední revize svého období (odvolané období
 * nečerpá) a jeho řádek deníku není stornovaný (storno celého zápisu ani dvojice). Volá ho strážce volby daru
 * ({@see NonprofitGiftElectionGuard}) i modul fondů (limit čerpání zdroje), aby obě kontroly viděly stejnou částku.
 * Úbytek, jehož období ještě nemá potvrzené posouzení, tu není: čerpání pak brzdí až strážce při potvrzení.
 */
final readonly class NonprofitFundDecreases
{
    public function __construct(private Connection $db) {}

    /**
     * Uloží úbytky potvrzované revize (řádky ve tvaru {@see NonprofitGiftElectionGuard::rowsOf()}); volá se ve stejné
     * transakci jako stránkované potvrzení J6. Původní snímek úbytek s odkazem na přijetí nepřipustí
     * (zjištění `fund_debit_requires_paged`), proto ho jeho potvrzení nezapisuje. Části téhož úbytku se sečtou.
     * Uloží i ruční zúčtování fondu navázané na přijetí (`kind = manual_release`, řádek fondu místo řádku úbytku): modul
     * fondů ho odsud odečte od zdroje. Záporné (ruční protizápis i stornovací řádek) se neukládá, strážce ho také
     * nepočítá; uložené zúčtování, jehož zápis je později stornovaný, se nepočítá ({@see voidedFundLines()}).
     *
     * @param array{id:int, period_id:int} $assessment
     * @param iterable<array<string,mixed>> $rows
     */
    public function record(int $supplierId, array $assessment, iterable $rows): void
    {
        if (!$this->db->pdo()->inTransaction()) throw new \LogicException('Fund decreases are recorded inside the assessment transaction.');
        $amounts = [];
        foreach ($rows as $row) {
            if ((int) ($row['amount'] ?? 0) <= 0) continue;
            if ($row['returned'] ?? false) $key = (int) $row['line'] . ':' . (int) $row['origin'] . ':decrease';
            elseif (($row['release'] ?? false) && ($row['fund_line'] ?? null) !== null) $key = (int) $row['fund_line'] . ':' . (int) $row['origin'] . ':manual_release';
            else continue;
            $amounts[$key] = ($amounts[$key] ?? 0) + (int) $row['amount'];
        }
        foreach (array_chunk($amounts, 500, true) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $key => $amount) {
                [$line, $receipt, $kind] = explode(':', (string) $key);
                $values[] = '(?,?,?,?,?,?,?)';
                array_push($params, $supplierId, (int) $assessment['id'], (int) $assessment['period_id'], (int) $line, (int) $receipt, $amount, $kind);
            }
            $this->db->pdo()->prepare('INSERT INTO nonprofit_tax_fund_decreases
                (supplier_id,assessment_id,period_id,decrease_line_id,receipt_line_id,amount_cents,kind) VALUES ' . implode(',', $values))
                ->execute($params);
        }
    }

    /**
     * Platné úbytky podle řádku přijetí, na který odkazují.
     *
     * @param list<int> $receiptLineIds
     * @param ?int $exceptPeriod období, jehož úbytky dodá volající sám (právě potvrzovaná revize)
     * @param bool $withManualReleases i ruční zúčtování fondu (modul fondů); strážce ho má z řádků revizí
     * @return array<int,int> řádek přijetí => úbytky v haléřích
     */
    public function returned(int $supplierId, array $receiptLineIds, ?int $exceptPeriod = null, bool $currentRead = false,
        bool $withManualReleases = false): array
    {
        $receiptLineIds = array_values(array_unique(array_map('intval', $receiptLineIds)));
        if ($receiptLineIds === []) return [];
        $marks = implode(',', array_fill(0, count($receiptLineIds), '?'));
        $stmt = $this->db->pdo()->prepare('SELECT d.receipt_line_id, SUM(d.amount_cents) AS amount
            FROM nonprofit_tax_fund_decreases d ' . self::validJoin() . "
            WHERE d.supplier_id=? AND d.receipt_line_id IN ({$marks})" . ($exceptPeriod === null ? '' : ' AND d.period_id<>?')
            . ($withManualReleases ? '' : " AND d.kind='decrease'")
            . ' AND ' . self::validWhere($supplierId) . ' GROUP BY d.receipt_line_id' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, ...$receiptLineIds, ...($exceptPeriod === null ? [] : [$exceptPeriod])]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['receipt_line_id']] = (int) $row['amount'];
        return $out;
    }

    /**
     * Platné úbytky, které snižují zdroje modulu fondů na řádcích `$sourceLineIds` (dva dotazy pro libovolný počet
     * zdrojů). Zdroj na počátečním stavu fondu, který převádí zůstatek z dřívějšího období, snižují úbytky po otevření
     * s odkazem na přijetí téže analytiky před ním (stejně, jako čerpání z takového zdroje odkazuje na původní přijetí);
     * úbytky před otevřením už zůstatek obsahuje. Úbytek potvrzený s odkazem přímo na otevření (dokud zůstatek
     * nepřeváděl) ho snižuje dál, i když otevření později získá předchozí pohyb. Nový zdroj na převedeném otevření registrace odmítá; zdroj na otevření
     * vedle zdroje na původním přijetí nebo na jiném otevření téže analytiky může pocházet jen ze starších dat a úbytek
     * pak snižuje každý z nich (všechny čerpají z téhož daru). Zdroj snižuje i ruční zúčtování fondu navázané v potvrzeném
     * posouzení na jeho přijetí (`manual_release`): čerpání mimo modul, které modul ve svých událostech nemá. Ruční
     * zúčtování s přepsaným (chybějícím) řádkem fondu se u zdroje na otevření datuje koncem období svého posouzení.
     *
     * @param list<int> $sourceLineIds
     * @return array<int,int> řádek zdroje => úbytky v haléřích (jen kladné)
     */
    public function returnedForSources(int $supplierId, array $sourceLineIds, bool $currentRead = false): array
    {
        $sourceLineIds = array_values(array_unique(array_map('intval', $sourceLineIds)));
        if ($sourceLineIds === []) return [];
        $carried = array_keys(NonprofitFundOpening::carriedLines($this->db, $supplierId, $sourceLineIds, $currentRead));
        $out = $this->returned($supplierId, array_values(array_diff($sourceLineIds, $carried)), null, $currentRead, true);
        if ($carried === []) return $out;
        $marks = implode(',', array_fill(0, count($carried), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT s.id, SUM(d.amount_cents) AS amount
            FROM journal_entry_lines s
            JOIN journal_entries se ON se.supplier_id=s.supplier_id AND se.id=s.entry_id
            JOIN nonprofit_tax_fund_decreases d ON d.supplier_id=s.supplier_id
            JOIN journal_entry_lines r ON r.supplier_id=d.supplier_id AND r.id=d.receipt_line_id AND r.account_id=s.account_id
            JOIN journal_entries re ON re.supplier_id=r.supplier_id AND re.id=r.entry_id AND (r.id=s.id OR re.entry_date<se.entry_date)
            " . self::validJoin() . "
            WHERE s.supplier_id=? AND s.id IN ({$marks})
                AND COALESCE(e.entry_date, (SELECT dp.ends_on FROM accounting_periods dp WHERE dp.supplier_id=d.supplier_id AND dp.id=d.period_id))>=se.entry_date
                AND " . self::validWhere($supplierId)
            . ' GROUP BY s.id' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, ...$carried]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['id']] = (int) $row['amount'];
        return $out;
    }

    /**
     * Debety účtu zdroje od jeho vzniku, které ještě nezpracovalo potvrzené posouzení J6: období posouzení nemá, jeho
     * poslední revize je odvolaná nebo úbytky fondu nezná, anebo zápis vznikl či se zaúčtoval až po ní. Mezi ně patří
     * ruční vrácení daru, o kterém J6 teprve rozhodne, zda snižuje přijetí ({@see returned()}), i ruční zúčtování
     * mimo modul. Jen upozornění modulu fondů: limit čerpání nemění.
     *
     * Nepočítá čerpání modulu fondů, uzávěrku, otevření ({@see NonprofitFundOpening::entrySql()}) ani rozdělení výsledku
     * (stejně jako úbytky čtečky J6), stornované řádky ani samotná storna (celého zápisu i dvojice). Účet sdílený více
     * zdroji ukáže debet u každého. Úbytek zpracuje jen stránkovaná revize podle pravidel fondu: legacy revize nemá
     * zmrazený zdroj (spojení s manifestem ji vyřadí) a řádky fondu odmítá, pravidla {@see J6SourceRules::BASE} je neznají
     * (hlavička bez klíče). Jen otevřená období (`open`, `closing` jako {@see Snapshot\J6RevisionRules}): do uzamčeného roku
     * novou revizi potvrdit nejde, upozornění by nešlo vyřešit (např. ruční zúčtování z let před registrací zdroje
     * v modulu). Čas revize (`created_at` v UTC) se porovnává v epoše s časem vzniku zápisu (`created_at`, hodiny databáze;
     * import nemění) a jeho zaúčtování (`posted_at`, koncept zaúčtovaný později); přečíslování ani převazba zápisu je
     * nemění. Přesnost je sekunda: zápis vzniklý ve stejné sekundě jako revize se bere za zpracovaný. `posted_at` je čas
     * v pásmu session; bez tabulek pásem v databázi je pásmo session pevný posun, takže zápis z druhé strany změny letního
     * času se může posunout o hodinu (jen upozornění, nic neblokuje).
     *
     * Debety se sečtou jednou za účet a den (`debits`) a teprve pak se spojí se zdroji, takže práce neroste se součinem
     * počtu zdrojů a debetů sdíleného účtu.
     *
     * @param list<int> $sourceLineIds
     * @return array<int,int> řádek zdroje => neposouzené debety v haléřích (jen kladné)
     */
    public function pendingForSources(int $supplierId, array $sourceLineIds): array
    {
        $sourceLineIds = array_values(array_unique(array_map('intval', $sourceLineIds)));
        if ($sourceLineIds === []) return [];
        $marks = implode(',', array_fill(0, count($sourceLineIds), '?'));
        $stmt = $this->db->pdo()->prepare("WITH src AS (
                SELECT s.id, s.account_id, se.entry_date FROM journal_entry_lines s
                JOIN journal_entries se ON se.supplier_id=s.supplier_id AND se.id=s.entry_id
                WHERE s.supplier_id=? AND s.id IN ({$marks})
            ), debits AS (
                SELECT l.account_id, e.entry_date, SUM(l.signed_amount) AS amount
                FROM journal_entry_lines l
                JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
                JOIN accounting_periods p ON p.supplier_id=e.supplier_id AND p.id=e.period_id AND p.status IN ('open','closing')
                WHERE l.supplier_id=? AND l.account_id IN (SELECT account_id FROM src) AND l.side='debit' AND e.posted_at IS NOT NULL
                    AND e.entry_date>=(SELECT MIN(entry_date) FROM src)
                    AND e.source_type NOT IN ('closing','profit_distribution','nonprofit_capital') AND NOT " . NonprofitFundOpening::entrySql('e') . "
                    AND " . self::notVoided($supplierId) . "
                    AND NOT EXISTS (SELECT 1 FROM nonprofit_tax_assessments a
                        JOIN nonprofit_tax_snapshot_manifests m ON m.supplier_id=a.supplier_id AND m.id=a.source_manifest_id
                        WHERE a.supplier_id=e.supplier_id AND a.period_id=e.period_id AND a.status<>'withdrawn'
                        AND JSON_VALUE(m.header_json, '$." . J6SourceRules::KEY . "') IS NOT NULL
                        AND TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', a.created_at)
                            >=GREATEST(UNIX_TIMESTAMP(e.created_at), UNIX_TIMESTAMP(e.posted_at))
                        AND a.revision_no=(SELECT MAX(a2.revision_no) FROM nonprofit_tax_assessments a2
                            WHERE a2.supplier_id=a.supplier_id AND a2.period_id=a.period_id))
                GROUP BY l.account_id, e.entry_date
            )
            SELECT src.id, SUM(d.amount) AS amount FROM src
            JOIN debits d ON d.account_id=src.account_id AND d.entry_date>=src.entry_date
            GROUP BY src.id");
        $stmt->execute([$supplierId, ...$sourceLineIds, $supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cents = (int) bcmul((string) $row['amount'], '100', 0);
            if ($cents > 0) $out[(int) $row['id']] = $cents;
        }
        return $out;
    }

    /**
     * Řádky úbytků potvrzované revize, jejichž storno (celého zápisu nebo dvojice) už je zaúčtované: takový úbytek
     * přijetí nesnižuje stejně jako ve {@see returned()}.
     *
     * @param list<int> $lineIds
     * @return array<int,true>
     */
    public function reversedLines(int $supplierId, array $lineIds, bool $currentRead = false): array
    {
        $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
        if ($lineIds === []) return [];
        $marks = implode(',', array_fill(0, count($lineIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT l.id FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            WHERE l.supplier_id=? AND l.id IN ({$marks}) AND NOT (" . self::notReversed($supplierId) . ')' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, ...$lineIds]);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /**
     * Řádek úbytku `l` a jeho zápis `e` (pro {@see validWhere()}). Odkaz na řádek deníku nemá cizí klíč: přepis řádků
     * zaúčtovaného zápisu úbytek vyřadí; nové řádky mají jiná id, která nesou i řádky podkladů J6, takže se podklady
     * období změní, a uzamčené období zápisy měnit nedovolí. Ruční zúčtování platí i po přepisu řádků (spojení je
     * LEFT JOIN): strážce volby daru ho čte z řádků revize, dokud ji nové posouzení nenahradí.
     */
    private static function validJoin(): string
    {
        return 'LEFT JOIN journal_entry_lines l ON l.supplier_id=d.supplier_id AND l.id=d.decrease_line_id
            LEFT JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id';
    }

    /**
     * Řádky fondu ručního zúčtování, které přijetí nečerpají: zápis (nebo dvojice) je stornovaný, nebo je sám stornem.
     * Storno ruší zúčtování celé bez ohledu na rok a na to, zda posouzení stornovací řádek navázalo; jinak by odvolání,
     * přenavázání nebo neposouzený rok zúčtování nechaly storno vyrovnávat cizí čerpání. Volá strážce volby daru.
     *
     * @param list<int> $fundLineIds
     * @return array<int,true>
     */
    public function voidedFundLines(int $supplierId, array $fundLineIds, bool $currentRead = false): array
    {
        $fundLineIds = array_values(array_unique(array_map('intval', $fundLineIds)));
        if ($fundLineIds === []) return [];
        $marks = implode(',', array_fill(0, count($fundLineIds), '?'));
        $stmt = $this->db->pdo()->prepare('SELECT l.id FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            WHERE l.supplier_id=? AND l.id IN (' . $marks . ') AND NOT (' . self::notVoided($supplierId) . ')' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, ...$fundLineIds]);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /**
     * Úbytek platí: posoudila ho poslední revize období a jeho řádek není stornovaný (zápis ani dvojice). Ruční zúčtování
     * platí, není-li jeho zápis stornovaný ({@see voidedFundLines()}, stejně jako ve strážci volby daru; podmínka „sám
     * stornem“ je jen pojistka, záporný stornovací řádek {@see record()} neukládá);
     * přepsané řádky zápisu (chybějící řádek) ho neruší, strážce ho čte z řádků revize. Storno zápisu s přepsanými řádky
     * se proto projeví až novým posouzením roku zúčtování, ve strážci i zde (limit zůstane nižší, ne vyšší).
     */
    private static function validWhere(int $supplierId): string
    {
        return 'd.assessment_id=(SELECT a.id FROM nonprofit_tax_assessments a WHERE a.supplier_id=d.supplier_id
                AND a.period_id=d.period_id ORDER BY a.revision_no DESC LIMIT 1) AND (CASE WHEN d.kind=' . "'manual_release'"
            . ' THEN l.id IS NULL OR (' . self::notVoided($supplierId) . ') ELSE l.id IS NOT NULL AND ' . self::notReversed($supplierId) . ' END)';
    }

    /**
     * Řádek `l` zápisu `e` není stornovaný ani sám stornem (celý zápis ani jeho dvojice). Firma je v poddotazech
     * konstantou, ne korelací: MariaDB (`exists_to_in`) je převádí na materializaci a korelaci vytáhne ven, takže by
     * materializace procházela storna všech firem.
     */
    private static function notVoided(int $supplierId): string
    {
        return self::notReversed($supplierId) . " AND NOT EXISTS (SELECT 1 FROM journal_entries o
                WHERE o.supplier_id={$supplierId} AND o.reversed_by IS NOT NULL AND o.reversed_by=e.id)
            AND NOT EXISTS (SELECT 1 FROM journal_pair_reversals rp WHERE rp.supplier_id={$supplierId}
                AND rp.reversal_entry_id=l.entry_id AND rp.reversal_pair_no=l.pair_no)";
    }

    /** Řádek úbytku `l` zápisu `e` není stornovaný (celý zápis ani jeho dvojice); firma jako v {@see notVoided()}. */
    private static function notReversed(int $supplierId): string
    {
        return "(e.reversed_by IS NULL AND NOT EXISTS (SELECT 1 FROM journal_pair_reversals pr WHERE pr.supplier_id={$supplierId}
                AND pr.entry_id=l.entry_id AND pr.pair_no=l.pair_no))";
    }
}
