<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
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
     *
     * @param array{id:int, period_id:int} $assessment
     * @param iterable<array<string,mixed>> $rows
     */
    public function record(int $supplierId, array $assessment, iterable $rows): void
    {
        if (!$this->db->pdo()->inTransaction()) throw new \LogicException('Fund decreases are recorded inside the assessment transaction.');
        $amounts = [];
        foreach ($rows as $row) {
            if (!($row['returned'] ?? false) || (int) ($row['amount'] ?? 0) <= 0) continue;
            $key = (int) $row['line'] . ':' . (int) $row['origin'];
            $amounts[$key] = ($amounts[$key] ?? 0) + (int) $row['amount'];
        }
        foreach (array_chunk($amounts, 500, true) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $key => $amount) {
                [$line, $receipt] = array_map('intval', explode(':', (string) $key));
                $values[] = '(?,?,?,?,?,?)';
                array_push($params, $supplierId, (int) $assessment['id'], (int) $assessment['period_id'], $line, $receipt, $amount);
            }
            $this->db->pdo()->prepare('INSERT INTO nonprofit_tax_fund_decreases
                (supplier_id,assessment_id,period_id,decrease_line_id,receipt_line_id,amount_cents) VALUES ' . implode(',', $values))
                ->execute($params);
        }
    }

    /**
     * Platné úbytky podle řádku přijetí, na který odkazují.
     *
     * @param list<int> $receiptLineIds
     * @param ?int $exceptPeriod období, jehož úbytky dodá volající sám (právě potvrzovaná revize)
     * @return array<int,int> řádek přijetí => úbytky v haléřích
     */
    public function returned(int $supplierId, array $receiptLineIds, ?int $exceptPeriod = null, bool $currentRead = false): array
    {
        $receiptLineIds = array_values(array_unique(array_map('intval', $receiptLineIds)));
        if ($receiptLineIds === []) return [];
        $marks = implode(',', array_fill(0, count($receiptLineIds), '?'));
        $stmt = $this->db->pdo()->prepare('SELECT d.receipt_line_id, SUM(d.amount_cents) AS amount
            FROM nonprofit_tax_fund_decreases d ' . self::validJoin() . "
            WHERE d.supplier_id=? AND d.receipt_line_id IN ({$marks})" . ($exceptPeriod === null ? '' : ' AND d.period_id<>?')
            . ' AND ' . self::validWhere() . ' GROUP BY d.receipt_line_id' . ($currentRead ? ' FOR UPDATE' : ''));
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
     * pak snižuje každý z nich (všechny čerpají z téhož daru).
     *
     * @param list<int> $sourceLineIds
     * @return array<int,int> řádek zdroje => úbytky v haléřích (jen nenulové)
     */
    public function returnedForSources(int $supplierId, array $sourceLineIds, bool $currentRead = false): array
    {
        $sourceLineIds = array_values(array_unique(array_map('intval', $sourceLineIds)));
        if ($sourceLineIds === []) return [];
        $carried = array_keys(NonprofitFundOpening::carriedLines($this->db, $supplierId, $sourceLineIds, $currentRead));
        $out = $this->returned($supplierId, array_values(array_diff($sourceLineIds, $carried)), null, $currentRead);
        if ($carried === []) return $out;
        $marks = implode(',', array_fill(0, count($carried), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT s.id, SUM(d.amount_cents) AS amount
            FROM journal_entry_lines s
            JOIN journal_entries se ON se.supplier_id=s.supplier_id AND se.id=s.entry_id
            JOIN nonprofit_tax_fund_decreases d ON d.supplier_id=s.supplier_id
            JOIN journal_entry_lines r ON r.supplier_id=d.supplier_id AND r.id=d.receipt_line_id AND r.account_id=s.account_id
            JOIN journal_entries re ON re.supplier_id=r.supplier_id AND re.id=r.entry_id AND (r.id=s.id OR re.entry_date<se.entry_date)
            " . self::validJoin() . "
            WHERE s.supplier_id=? AND s.id IN ({$marks}) AND e.entry_date>=se.entry_date AND " . self::validWhere()
            . ' GROUP BY s.id' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, ...$carried]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['id']] = (int) $row['amount'];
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
            WHERE l.supplier_id=? AND l.id IN ({$marks}) AND NOT (" . self::notReversed() . ')' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, ...$lineIds]);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** Řádek úbytku `l` a jeho zápis `e` (pro {@see validWhere()}). */
    private static function validJoin(): string
    {
        return 'JOIN journal_entry_lines l ON l.supplier_id=d.supplier_id AND l.id=d.decrease_line_id
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id';
    }

    /** Úbytek platí: posoudila ho poslední revize období a jeho řádek není stornovaný (zápis ani dvojice). */
    private static function validWhere(): string
    {
        return 'd.assessment_id=(SELECT a.id FROM nonprofit_tax_assessments a WHERE a.supplier_id=d.supplier_id
                AND a.period_id=d.period_id ORDER BY a.revision_no DESC LIMIT 1) AND ' . self::notReversed();
    }

    /** Řádek úbytku `l` zápisu `e` není stornovaný (celý zápis ani jeho dvojice). */
    private static function notReversed(): string
    {
        return '(e.reversed_by IS NULL AND NOT EXISTS (SELECT 1 FROM journal_pair_reversals pr WHERE pr.supplier_id=l.supplier_id
                AND pr.entry_id=l.entry_id AND pr.pair_no=l.pair_no))';
    }
}
