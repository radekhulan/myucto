<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Support\Sql\AdvanceDrawSql;
use PDO;

/**
 * Dobropisy k jednomu dokladu nesmí dohromady přesáhnout jeho částku.
 *
 * Opravný daňový doklad (§ 42 a 45 ZDPH) snižuje původní plnění. Dobropisy nad částku
 * dokladu by snížily daň i tržby o víc, než kolik doklad vůbec vyfakturoval. Platí pro každý
 * dobropis s vazbou na opravovaný doklad (`parent_invoice_id`), u drobného zákazníka (§ 45
 * odst. 2) stejně jako u běžného odběratele. Samostatný dobropis bez vazby se neřídí ničím.
 *
 * Kontroluje se vystavení dobropisu (ručně i schválením výkazu) a úprava vystaveného dobropisu,
 * která dobropisovanou částku zvyšuje. Převzatý doklad (import z e-shopu, převod z jiného
 * programu) se nekontroluje: dobropis už vystavil jiný systém a evidence ho musí převzít
 * takový, jaký je. Do součtu se ale počítá.
 *
 * Limitem je plnění opravovaného dokladu: k jeho částce se přičtou zpět odpočtové řádky
 * záloh ({@see AdvanceDrawSql::deductionLine()}). Konečná faktura po zúčtování daňového
 * dokladu k přijaté platbě má částku jen doplatek (i nulovou), dobropis na vrácené plnění
 * ale smí jít do výše celého plnění. Záporný řádek zadaný jako sleva se tím také přičte,
 * limit je pak mírnější, nikdy přísnější.
 *
 * Porovnávají se částky před zaokrouhlením na celé koruny (`total_with_vat - rounding`).
 * Zaokrouhlení hotovostní platby není součástí plnění: dva dobropisy po řádcích faktury
 * placené hotově by ji se zaokrouhlením přesáhly o korunu, i když vracejí přesně to, co
 * faktura prodala.
 */
final class CreditNoteLimit
{
    /**
     * Haléřová tolerance. DPH se zaokrouhluje po řádcích, takže řádek faktury rozdělený do
     * několika dobropisů dá v součtu až o haléř víc za každý dobropis. Stejná tolerance jako
     * u zápočtu dobropisu se zbytkem faktury.
     */
    public const TOLERANCE = CreditNoteOffsetService::TOLERANCE;

    public function __construct(private readonly Connection $db) {}

    /**
     * Odmítnutí dobropisu, se kterým by dobropisy k opravovanému dokladu přesáhly jeho částku.
     *
     * Opravovaný doklad zamkne (FOR UPDATE), takže v transakci volajícího dva souběžně
     * vystavované dobropisy k témuž dokladu projdou jen jeden po druhém. Volat hned po zamčení
     * dobropisu, před prvním čtením bez zámku: pod REPEATABLE READ by jinak součet četl snímek
     * z doby před vystavením souběžného dobropisu.
     *
     * @param float|null $amount částka dobropisu po úpravě (záporná jako na dokladu, bez
     *                           zaokrouhlení); null = uložená
     * @return array{code:string, message:string, status:int}|null
     */
    public function rejection(int $supplierId, int $creditNoteId, ?float $amount = null): ?array
    {
        $pdo = $this->db->pdo();
        // Zamykací čtení i tady: prosté čtení by pod REPEATABLE READ založilo snímek ještě
        // před čekáním na zámek dokladu a součet níž by souběžný dobropis neviděl.
        $stmt = $pdo->prepare(
            "SELECT parent_invoice_id, currency_id, status, total_with_vat - rounding AS amount, rounding
               FROM invoices WHERE id = ? AND supplier_id = ? AND invoice_type = 'credit_note' FOR UPDATE"
        );
        $stmt->execute([$creditNoteId, $supplierId]);
        $creditNote = $stmt->fetch(PDO::FETCH_ASSOC);
        $credit = $creditNote === false ? 0.0 : -($amount ?? (float) $creditNote['amount']);
        if ($creditNote === false || $creditNote['parent_invoice_id'] === null
            || $creditNote['status'] === 'cancelled' || $credit <= 0) {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT p.invoice_type, p.varsymbol, p.currency_id, p.total_with_vat - p.rounding AS amount, p.rounding,
                    (SELECT COALESCE(-SUM(ii.total_with_vat), 0) FROM invoice_items ii
                      WHERE ii.invoice_id = p.id AND ' . AdvanceDrawSql::deductionLine('ii') . ') AS deducted
               FROM invoices p WHERE p.id = ? AND p.supplier_id = ? FOR UPDATE'
        );
        $parentId = (int) $creditNote['parent_invoice_id'];
        $stmt->execute([$parentId, $supplierId]);
        $parent = $stmt->fetch(PDO::FETCH_ASSOC);
        // shortcut: dobropis v jiné měně než opravovaný doklad se nekontroluje (nejde porovnat
        // bez kurzu); kdyby se takové dobropisy objevily, porovnávat v Kč podle kurzů dokladů.
        if ($parent === false || (int) $parent['currency_id'] !== (int) $creditNote['currency_id']) {
            return null;
        }

        $stmt = $pdo->prepare(
            "SELECT varsymbol, total_with_vat - rounding AS amount, rounding
               FROM invoices
              WHERE supplier_id = ? AND parent_invoice_id = ? AND invoice_type = 'credit_note'
                AND status NOT IN ('draft', 'cancelled') AND id <> ? AND currency_id = ?
              ORDER BY issue_date, id"
        );
        $stmt->execute([$supplierId, $parentId, $creditNoteId, (int) $parent['currency_id']]);
        $earlier = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $limit = round((float) $parent['amount'] + max(0.0, (float) $parent['deducted']), 2);
        $credited = -array_sum(array_map(static fn (array $r): float => (float) $r['amount'], $earlier));
        if ($credited + $credit <= $limit + self::TOLERANCE) {
            return null;
        }

        $currency = $pdo->prepare("SELECT COALESCE(NULLIF(symbol, ''), code) FROM currencies WHERE id = ?");
        $currency->execute([(int) $parent['currency_id']]);
        $symbol = (string) ($currency->fetchColumn() ?: '');
        $money = static fn (float $value): string => trim(number_format($value, 2, ',', ' ') . ' ' . $symbol);
        $label = $parent['invoice_type'] === 'invoice' ? 'faktury' : 'dokladu';

        $message = sprintf(
            'Dobropis na %s by překročil částku %s %s (%s).',
            $money($credit),
            $label,
            (string) ($parent['varsymbol'] ?: '#' . $parentId),
            $money($limit),
        );
        if ((float) $parent['deducted'] > 0.005) {
            $message .= ' Částka je včetně odečtených záloh.';
        }
        if ($earlier !== []) {
            $message .= sprintf(
                ' Dříve vystavené dobropisy %s už dobropisují %s.',
                implode(', ', array_map(static fn (array $r): string => (string) $r['varsymbol'], $earlier)),
                $money($credited),
            );
        }
        $message .= sprintf(' Dobropisovat lze ještě nejvýš %s.', $money(max(0.0, round($limit - $credited, 2))));
        $rounded = array_filter([$parent, $creditNote, ...$earlier], static fn (array $r): bool => (float) $r['rounding'] != 0.0);
        if ($rounded !== []) {
            $message .= ' Částky jsou bez zaokrouhlení na celé koruny.';
        }

        return ['code' => 'credit_note_exceeds_invoice', 'message' => $message, 'status' => 409];
    }
}
