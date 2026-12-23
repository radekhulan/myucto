<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Dimension;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\JournalLineAmount;
use PDO;

/**
 * Stornovaný doklad a jeho stornovaný pár zápisů (originál + protizápis).
 *
 * Doklad, který se stornoval (faktura, přijatá faktura, pokladní doklad, ostatní
 * položka), nemá živý zápis: jeho zápis má `reversed_by` a protizápis se zdrojem
 * spojuje jen touto vazbou (`source_id` NULL). Dimenze dokladu se po uložení promítnou
 * do obou zápisů páru stejnými pravidly jako do živého zápisu, jinak by se doklad
 * a deník rozešly a výkazy podle dimenze (které počítají oba řádky páru) by pár
 * nevynulovaly.
 *
 * Pár tvoří jen zápisy stornované AŽ po vzniku posledního zápisu zdroje: přeúčtovaný
 * doklad (starý pár + nový zápis, nebo storno, nový zápis a jeho storno) má starší
 * pár jako historii, ten se nemění. Stejně doklad, jehož zápis se jen stornoval a čeká
 * na nové zaúčtování (faktura se zápisem stornovaným v deníku, bankovní pohyb, karta
 * majetku, odpis nebo vyřazení po stornu zápisu v deníku): stav „stornovaný“ nemá,
 * dimenze dostane jeho nový zápis a stornovaný pár je historie. Stornuje-li se taková
 * faktura později, nový zápis nevznikne a její poslední pár je pár stornovaného dokladu.
 * Pár odpojený od dokladu (detachSource: oprava v uzavřeném období, bankovní odúčtování)
 * k dokladu nepatří a nehledá se; obě jeho strany drží stejnou starou hodnotu.
 * Převzatý doklad účtovaný po řádcích má zápisů víc ({@see DocumentPostingGroup}): stornovaných párů je
 * pak tolik, kolik jeho zápisů stornovalo zrušení dokladu.
 */
final class CancelledDocumentPair
{
    /** typ dokladu dimenzí => [tabulka, stavy stornovaného dokladu] */
    private const DOCUMENTS = [
        'invoice' => ['invoices', ['cancelled']],
        'purchase_invoice' => ['purchase_invoices', ['cancelled']],
        'cash_document' => ['cash_documents', ['reversed']],
        'other_item' => ['other_items', ['reversed', 'cancelled']],
    ];

    /** Prefix hlášky (ErrorCatalog ji přeloží i s čísly zápisů na konci). */
    public const MISMATCH_MESSAGE = 'Protizápis stornovaného dokladu neodpovídá jeho zápisu (řádky se liší účtem nebo částkou, '
        . 'např. ručně upravené storno), dimenze dokladu do něj proto nejde promítnout. Upravte dimenze přímo na řádcích '
        . 'obou zápisů v účetním deníku. Zápis a protizápis: ';

    /** Prefix hlášky (ErrorCatalog ji přeloží i s číslem zápisu na konci). */
    public const CORRECTION_MISMATCH_MESSAGE = 'Opravný zápis dvojice neodpovídá dvojici, kterou přeúčtoval (řádky se liší účtem, '
        . 'částkou nebo stranou, např. ručně upravený opravný zápis), dimenze dokladu do něj proto nejde promítnout. Upravte '
        . 'dimenze přímo na řádcích obou zápisů v účetním deníku. Zápis a opravný zápis: ';

    /** Prefix hlášky (ErrorCatalog ji přeloží i s čísly zápisů na konci). */
    public const CORRECTION_ACCOUNT_MESSAGE = 'Nové dimenze dokladu by na řádku navazujícího zápisu (opravný zápis dvojice nebo jeho '
        . 'storno) změnily analytický účet (účtotvorná dimenze). Ponechte dosavadní hodnotu této dimenze. Zápis a navazující zápis: ';

    public const REPOST_MESSAGE = 'Doklad je stornovaný a nové dimenze položek by u jeho zápisu vyžadovaly rozdělení řádků. '
        . 'Stornovaný zápis nejde přeúčtovat: ponechte dosavadní hodnotu, nebo upravte dimenze přímo na řádcích zápisu '
        . 'i protizápisu v účetním deníku. Zápis: ';

    /** Prefix hlášky; deník stejnou změnu taky odmítne, na úpravu řádků proto neodkazuje. */
    public const REPOST_ACCOUNT_MESSAGE = 'Doklad je stornovaný a nové dimenze by u jeho zápisu změnily analytický účet '
        . '(účtotvorná dimenze). Stornovaný zápis nejde přeúčtovat, ponechte dosavadní hodnotu této dimenze. Zápis: ';

    public function __construct(private readonly Connection $db) {}

    /** Je doklad stornovaný? Jen typy, u kterých se dimenze promítají do stornovaného páru. */
    public function isCancelled(int $supplierId, string $docType, int $docId, bool $forUpdate = false): bool
    {
        if (!isset(self::DOCUMENTS[$docType])) {
            return false;
        }
        [$table, $statuses] = self::DOCUMENTS[$docType];
        $stmt = $this->db->pdo()->prepare("SELECT status FROM {$table} WHERE id = ? AND supplier_id = ?" . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([$docId, $supplierId]);
        $status = $stmt->fetchColumn();
        return $status !== false && in_array((string) $status, $statuses, true);
    }

    /**
     * Stornované páry ze zápisů zdroje (přímý zápis i zápisy skupiny zaúčtování,
     * {@see DocumentPostingGroup::sourceEntries()}): originál => protizápis. Prázdné, má-li zdroj živý zápis.
     *
     * Invariant pořadí id (AUTO_INCREMENT `journal_entries`): protizápis se vkládá až po svém
     * originálu a nový zápis zdroje až po stornu předchozího (jedinečný aktivní zdroj,
     * `uq_je_supplier_active_source`). Protizápis s vyšším id než poslední zápis zdroje proto
     * stornoval zápis až po posledním zaúčtování: to je pár stornovaného dokladu. Protizápis
     * s nižším id patří ke staršímu přeúčtování a zůstává historií. Data, která tohle pořadí
     * nedodrží (ruční zásah do id), pár nenajdou a doklad se chová jako bez stornovaného páru.
     *
     * @param array<int,array<string,mixed>> $entries id => zápis (s `reversed_by`, `posted_at`)
     * @return array<int,int>
     */
    public static function select(array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        foreach ($entries as $entry) {
            if ($entry['reversed_by'] === null) {
                return [];
            }
        }
        $last = max(array_map('intval', array_keys($entries)));
        $out = [];
        foreach ($entries as $id => $entry) {
            if ($entry['posted_at'] !== null && (int) $entry['reversed_by'] > $last) {
                $out[(int) $id] = (int) $entry['reversed_by'];
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Stornovaný pár dokladu pro čtení (náhled, snímek hromadné akce).
     *
     * @return array<int,int> originál => protizápis
     */
    public function pairs(int $supplierId, string $docType, int $docId, string $sourceType): array
    {
        if (!$this->isCancelled($supplierId, $docType, $docId)) {
            return [];
        }
        $ids = array_keys((new DocumentPostingGroup($this->db))->sourceEntries($supplierId, $sourceType, $docId));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, reversed_by, posted_at FROM journal_entries WHERE supplier_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute([$supplierId, ...$ids]);
        $entries = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $entries[(int) $row['id']] = $row;
        }
        return self::select($entries);
    }

    /**
     * Řádky protizápisu k řádkům originálu podle pořadí (`line_no`), jak je skládá
     * {@see JournalLineAmount::mirrorLines()}: stejný účet a opačná částka se znaménkem
     * (běžné storno obrací stranu, červené storno znaménko). Dvojice stornované nebo
     * přeúčtované před stornem celého zápisu volající z originálu vynechá (storno je
     * nezrcadlí, {@see LinkedEntryDimensions}). Jakákoli další neshoda (ručně upravené storno) = výjimka.
     *
     * @param list<array<string,mixed>> $original řádky originálu (id, account_id, side, amount, is_red_storno)
     * @param list<array<string,mixed>> $reversal řádky protizápisu ve stejném tvaru
     * @return array<int,int> id řádku originálu => id řádku protizápisu
     * @throws DimensionException
     */
    public static function mirror(int $originalId, array $original, int $reversalId, array $reversal): array
    {
        $refuse = new DimensionException('cancelled_pair_mismatch', self::MISMATCH_MESSAGE . '#' . $originalId . ', #' . $reversalId, 409);
        if (count($original) !== count($reversal)) {
            throw $refuse;
        }
        $signed = static fn (array $l): int => ($l['side'] === 'debit' ? 1 : -1) * JournalLineAmount::signedCents($l);
        $out = [];
        foreach (array_values($original) as $k => $line) {
            $mirror = array_values($reversal)[$k];
            if ((int) $line['account_id'] !== (int) $mirror['account_id'] || $signed($line) !== -$signed($mirror)) {
                throw $refuse;
            }
            $out[(int) $line['id']] = (int) $mirror['id'];
        }
        return $out;
    }

    /** Odmítnutí s čísly zápisů páru, pokud je hláška ještě nenese (z detailu dokladu se protizápis nenajde). */
    public static function named(PostingException|JointAllocationException|DimensionException $e, int $originalId, int $reversalId): DimensionException
    {
        return DimensionException::from($e, str_contains($e->getMessage(), '#') ? null : $e->getMessage() . ' Zápis: #' . $originalId . ', #' . $reversalId);
    }
}
