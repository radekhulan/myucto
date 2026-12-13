<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Pohoda;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Repository\PohodaImportRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Migration\Shared\MigratedPaymentWriter;
use MyInvoice\Service\TaxEvidence\TaxEvidenceYearLock;
use PDO;

/**
 * Oprava firmy, jejíž agendu daňové evidence z rychlého exportu POHODY (MDB) převod do verze
 * 7.1.1 nepoznal a převedl postupem podvojného účetnictví: firma přešla do podvojného
 * účetnictví, dostala účetní období, doklady se označily jako zaúčtované a úhrady se navázaly
 * pravidly podvojného převodu ({@see DocumentLinker::matchPayments()}).
 *
 * Oprava vrátí firmu do stavu, který by zapsal převod daňové evidence
 * ({@see PohodaTaxEvidenceImporter}), bez nového exportu:
 *
 *   - režim daňová evidence od 1. 1. roku agendy, bez účetního období, bez začátku účetnictví
 *     a s automatikou účtování ze stavu před převodem; zápisy deníku, které převod zaúčtoval
 *     sám (odvozené úhrady), a koncepty karet majetku z převodu se smažou,
 *   - doklady nejsou zaúčtované, doklad minulého období s výhradou ke členění DPH je koncept
 *     k ruční kontrole a poznámky dokladů a ostatních položek mají text daňové evidence,
 *   - úhrady: zbytek úhrady bez pohybu ({@see DocumentLinker::REMAINDER_NOTE}) a krytí přijatého
 *     dokladu roku agendy mimo evidenci se odstraní, vazby na doklad nebo pohyb v cizí měně se
 *     zruší a pokladní doklad zůstane navázaný jen tam, kde hradí jediný doklad přesně svou
 *     částkou ({@see MigratedPaymentWriter::attach()}). Stav úhrady dokladů se pak spočte jen
 *     z navázaných pohybů. Krytí přijatého dokladu minulého období (úhrada v minulém roce)
 *     a evidovaná úhrada minulého roku vydaného dokladu ({@see PohodaPriorYearPayments}) zůstávají.
 *
 * Bez exportu nejde zjistit částku jednotlivé úhrady přijatého dokladu pokladnou: pokladní
 * doklad se odpojí, když by doklad přeplatil, nebo když převod k dokladu roku agendy zapsal
 * krytí mimo evidenci (úhrada v POHODĚ byla vyšší než pokladní doklad). Doklady, které oprava
 * nechá neuhrazené, vypíše: úhradu účetní doplní ručně, stejně jako po převodu daňové evidence.
 *
 * Opraví jen firmu fyzické osoby s dokončeným převodem z POHODY postupem podvojného účetnictví,
 * která před převodem vedla daňovou evidenci a v deníku nemá nic jiného než zápisy, které převod
 * zaúčtoval sám. Bez `$commit` proběhne celá oprava v transakci, která se nakonec vrátí.
 * Opakované spuštění nic nezmění (rok agendy už je v mapě převodu jako daňová evidence).
 */
final class PohodaTaxEvidenceModeRepair
{
    public const AUDIT_ACTION = 'supplier.pohoda_tax_evidence_mode_repaired';
    public const PREVIOUS_NOTE = ' (doklad minulého období, zůstatek je v počátečních stavech)';
    public const PREVIOUS_REASONS = '. Členění DPH z POHODY, období už podané: ';
    public const REVIEW_REASONS = '. K ruční kontrole: ';
    public const OTHER_ITEM_NOTE = 'Agenda je vedená v daňové evidenci, položka se neúčtuje.';

    public function __construct(
        private readonly Connection $db,
        private readonly PohodaImportRepository $map,
        private readonly MigratedPaymentWriter $payments,
        private readonly AccountingModeRepository $modes,
        private readonly AccountingSupplierSettingsRepository $settings,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @return array{supplier_id:int,company:string,year:?int,status:'repaired'|'would_repair'|'nothing'|'refused',reason:?string,
     *               counts:array<string,int>,unpaid:list<string>,manual:list<string>,own_records:array<string,int>}
     */
    public function run(int $supplierId, bool $commit, ?int $userId = null): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT company_name, taxpayer_type, accounting_mode, auto_post_invoices, auto_post_purchases FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $supplier = $stmt->fetch(PDO::FETCH_ASSOC);
        $out = ['supplier_id' => $supplierId, 'company' => (string) ($supplier['company_name'] ?? ''), 'year' => null, 'status' => 'refused',
            'reason' => null, 'counts' => [], 'unpaid' => [], 'manual' => [], 'own_records' => []];
        if ($supplier === false) {
            return ['reason' => 'Firma neexistuje.'] + $out;
        }
        $run = $this->lastImport($supplierId);
        if ($run === null) {
            return ['reason' => 'Firma nemá dokončený převod z POHODY.'] + $out;
        }
        $year = (int) $run['agenda_year'];
        $out['year'] = $year;
        if ($this->map->get($supplierId, PohodaImportRepository::KIND_TAX_EVIDENCE_YEAR, (string) $year) !== null) {
            return ['status' => 'nothing', 'reason' => "Rok {$year} je převedený jako daňová evidence, není co opravit."] + $out;
        }
        $refused = $this->refusal($supplierId, $supplier, $run, $year);
        if ($refused !== null) {
            return ['reason' => $refused] + $out;
        }
        $out['own_records'] = $this->ownRecords($supplierId);

        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT pohoda_tax_evidence_repair');
        }
        try {
            $before = $this->paidDocuments($supplierId);
            $counts = $this->repair($supplierId, $year, $run, $userId, $out['manual']);
            $after = $this->paidDocuments($supplierId);
            $out['unpaid'] = array_values(array_diff($before, $after));
            sort($out['unpaid']);
            $out['counts'] = array_filter($counts, static fn (int $c): bool => $c > 0);
            $out['status'] = $commit ? 'repaired' : 'would_repair';
            if ($commit) {
                $this->activity->log(self::AUDIT_ACTION, $userId, 'supplier', $supplierId, [
                    'source' => 'pohoda_tax_evidence_mode_repair', 'year' => $year, 'import_run' => (int) $run['id'],
                    'counts' => $out['counts'], 'unpaid' => count($out['unpaid']),
                ], supplierId: $supplierId);
            }
            if ($own) {
                $commit ? $pdo->commit() : $pdo->rollBack();
            } elseif ($commit) {
                $pdo->exec('RELEASE SAVEPOINT pohoda_tax_evidence_repair');
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT pohoda_tax_evidence_repair');
            }
        } catch (\Throwable $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) {
                throw $e;
            }
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            } elseif (!$own) {
                $pdo->exec('ROLLBACK TO SAVEPOINT pohoda_tax_evidence_repair');
            }
            throw $e;
        }
        return $out;
    }

    /** @return array{id:int,agenda_year:int,protocol:?string,automation_snapshot:?string}|null poslední dokončený převod firmy */
    private function lastImport(int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare("SELECT id, agenda_year, protocol, automation_snapshot FROM pohoda_imports
             WHERE supplier_id = ? AND mode = 'import' AND status IN ('completed', 'completed_with_warnings')
             ORDER BY id DESC LIMIT 1");
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Stav automatiky před převodem: sloupec běhu, starší běhy ho nesou jen v protokolu.
     *
     * @param array{protocol:?string,automation_snapshot:?string} $run
     * @return array<string,mixed>|null
     */
    private static function snapshot(array $run): ?array
    {
        $snapshot = json_decode((string) ($run['automation_snapshot'] ?? ''), true);
        if (is_array($snapshot) && array_key_exists('was_double_entry', $snapshot)) {
            return $snapshot;
        }
        $protocol = json_decode((string) ($run['protocol'] ?? ''), true);
        $before = is_array($protocol) ? ($protocol['automation']['before'] ?? null) : null;
        return is_array($before) && array_key_exists('was_double_entry', $before) ? $before : null;
    }

    /**
     * @param array<string,mixed> $supplier
     * @param array{id:int,agenda_year:int,protocol:?string,automation_snapshot:?string} $run
     */
    private function refusal(int $supplierId, array $supplier, array $run, int $year): ?string
    {
        $pdo = $this->db->pdo();
        if (($supplier['taxpayer_type'] ?? null) !== 'fo') {
            return 'Daňovou evidenci vede jen fyzická osoba, firma není fyzická osoba.';
        }
        $snapshot = self::snapshot($run);
        if ($snapshot === null) {
            return 'Převod nemá uložený stav firmy před převodem, nejde ověřit, že firma vedla daňovou evidenci.';
        }
        if (!empty($snapshot['was_double_entry'])) {
            return 'Firma vedla podvojné účetnictví už před převodem, oprava se jí netýká.';
        }
        $periods = $this->map->targets($supplierId, PohodaImportRepository::KIND_PERIOD);
        if ($periods === []) {
            return 'Převod nezaložil účetní období, neproběhl postupem podvojného účetnictví.';
        }
        $foreignPeriods = $pdo->prepare('SELECT COUNT(*) FROM accounting_periods WHERE supplier_id = ? AND id NOT IN (' . self::in($periods) . ')');
        $foreignPeriods->execute([$supplierId]);
        if ((int) $foreignPeriods->fetchColumn() > 0) {
            return 'Firma má účetní období, které nezaložil převod. Opravu je potřeba udělat ručně.';
        }
        $closed = $pdo->prepare("SELECT COUNT(*) FROM accounting_periods WHERE supplier_id = ? AND status <> 'open'");
        $closed->execute([$supplierId]);
        if ((int) $closed->fetchColumn() > 0) {
            return 'Účetní období z převodu není otevřené. Opravu je potřeba udělat ručně.';
        }
        $derived = $this->map->targets($supplierId, PohodaImportRepository::KIND_DERIVED_ENTRY);
        $journal = $pdo->prepare('SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ?' . ($derived !== [] ? ' AND id NOT IN (' . self::in($derived) . ')' : ''));
        $journal->execute([$supplierId]);
        $foreignEntries = (int) $journal->fetchColumn();
        if ($foreignEntries > 0) {
            return "Deník firmy má {$foreignEntries} zápisů, které nezaúčtoval převod sám (zápisy z deníku POHODY nebo zadané v MyÚčtu). "
                . 'Agenda tak byla nejspíš opravdu účetnictvím, nebo už se ve firmě účtovalo; opravu je potřeba udělat ručně.';
        }
        $assets = $this->map->targets($supplierId, PohodaImportRepository::KIND_ASSET);
        if ($assets !== []) {
            $active = $pdo->prepare("SELECT COUNT(*) FROM assets WHERE supplier_id = ? AND status <> 'draft' AND id IN (" . self::in($assets) . ')');
            $active->execute([$supplierId]);
            if ((int) $active->fetchColumn() > 0) {
                return 'Karta majetku z převodu už není koncept (byla zařazena). Opravu je potřeba udělat ručně.';
            }
        }
        if (TaxEvidenceYearLock::isFinal($this->db, $supplierId, $year)) {
            return TaxEvidenceYearLock::message($year);
        }
        $lockedUntil = $this->settings->getLockedUntil($supplierId);
        if ($lockedUntil !== null && sprintf('%04d-01-01', $year) <= $lockedUntil) {
            return 'Doklady firmy jsou uzamčené do ' . $lockedUntil . ', oprava by měnila uzamčené období. Zámek zrušte a opravu spusťte znovu.';
        }
        return null;
    }

    /**
     * Záznamy roku zadané v MyÚčtu po převodu (nejsou v mapě převodu). Oprava je nemění,
     * hlásí je jen pro kontrolu.
     *
     * @return array<string,int>
     */
    private function ownRecords(int $supplierId): array
    {
        $out = [];
        foreach ([
            'vydané doklady' => ['invoices', PohodaImportRepository::KIND_INVOICE],
            'přijaté doklady' => ['purchase_invoices', PohodaImportRepository::KIND_PURCHASE_INVOICE],
            'pokladní doklady' => ['cash_documents', PohodaImportRepository::KIND_CASH_DOCUMENT],
        ] as $label => [$table, $kind]) {
            $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM {$table} d WHERE d.supplier_id = ?
                AND NOT EXISTS (SELECT 1 FROM pohoda_import_map m WHERE m.supplier_id = d.supplier_id AND m.kind = ? AND m.target_id = d.id)");
            $stmt->execute([$supplierId, $kind]);
            $count = (int) $stmt->fetchColumn();
            if ($count > 0) {
                $out[$label] = $count;
            }
        }
        return $out;
    }

    /**
     * @param array{id:int,agenda_year:int,protocol:?string,automation_snapshot:?string} $run
     * @param list<string> $manual
     * @return array<string,int>
     */
    private function repair(int $supplierId, int $year, array $run, ?int $userId, array &$manual): array
    {
        $pdo = $this->db->pdo();
        $s = $supplierId;
        $start = sprintf('%04d-01-01', $year);
        $c = [];
        $issuedIds = $this->map->targets($s, PohodaImportRepository::KIND_INVOICE);
        $purchaseIds = $this->map->targets($s, PohodaImportRepository::KIND_PURCHASE_INVOICE);
        $cashIds = $this->map->targets($s, PohodaImportRepository::KIND_CASH_DOCUMENT);
        $txIds = $this->map->targets($s, PohodaImportRepository::KIND_BANK_TRANSACTION);

        // Deník a účetní období: zápisy zaúčtované převodem (odvozené úhrady) a jejich návrhy.
        $entries = $this->map->targets($s, PohodaImportRepository::KIND_DERIVED_ENTRY);
        if ($entries !== []) {
            $pdo->prepare('DELETE FROM bank_posting_suggestions WHERE supplier_id = ? AND journal_entry_id IN (' . self::in($entries) . ')')->execute([$s]);
            $del = $pdo->prepare('DELETE FROM journal_entries WHERE supplier_id = ? AND id IN (' . self::in($entries) . ')');
            $del->execute([$s]);
            $c['journal_entries'] = $del->rowCount();
        }
        $c['derived_matches'] = $this->dropDerivedMatches($s);
        $periods = $this->map->targets($s, PohodaImportRepository::KIND_PERIOD);
        $del = $pdo->prepare('DELETE FROM accounting_periods WHERE supplier_id = ? AND id IN (' . self::in($periods) . ')');
        $del->execute([$s]);
        $c['accounting_periods'] = $del->rowCount();
        $assets = $this->map->targets($s, PohodaImportRepository::KIND_ASSET);
        if ($assets !== []) {
            $del = $pdo->prepare("DELETE FROM assets WHERE supplier_id = ? AND status = 'draft' AND id IN (" . self::in($assets) . ')');
            $del->execute([$s]);
            $c['asset_drafts'] = $del->rowCount();
        }
        $this->forget($s, [PohodaImportRepository::KIND_DERIVED_ENTRY, PohodaImportRepository::KIND_DERIVED_MATCH,
            PohodaImportRepository::KIND_PERIOD, PohodaImportRepository::KIND_ASSET]);

        // Režim firmy.
        $snapshot = self::snapshot($run) ?? [];
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'tax_evidence', accounting_starts_on = NULL, accounting_activation_status = 'none',
                auto_post_invoices = ?, auto_post_purchases = ? WHERE id = ?")
            ->execute([(int) ($snapshot['auto_post_invoices'] ?? 0), (int) ($snapshot['auto_post_purchases'] ?? 0), $s]);
        $pdo->prepare("DELETE FROM supplier_accounting_modes WHERE supplier_id = ? AND effective_from > ? AND accounting_mode = 'double_entry'")->execute([$s, $start]);
        $this->modes->record($s, $start, 'tax_evidence');
        $c['mode'] = 1;

        // Doklady: nezaúčtované, poznámky a koncepty k ruční kontrole jako v převodu daňové evidence.
        foreach (['invoices' => $issuedIds, 'purchase_invoices' => $purchaseIds] as $table => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $in = self::in($chunk);
                $upd = $pdo->prepare("UPDATE {$table} SET booked_at = NULL, booked_by = NULL WHERE supplier_id = ? AND booked_at IS NOT NULL AND id IN ({$in})");
                $upd->execute([$s]);
                $c[$table . '_unbooked'] = ($c[$table . '_unbooked'] ?? 0) + $upd->rowCount();
                $upd = $pdo->prepare("UPDATE {$table} SET status = 'draft' WHERE supplier_id = ? AND id IN ({$in})
                    AND status NOT IN ('draft', 'cancelled') AND LOCATE(?, note_below_items) > 0");
                $upd->execute([$s, self::PREVIOUS_REASONS]);
                $c[$table . '_review'] = ($c[$table . '_review'] ?? 0) + $upd->rowCount();
                $upd = $pdo->prepare("UPDATE {$table} SET note_below_items = REPLACE(REPLACE(note_below_items, ?, ''), ?, ?)
                    WHERE supplier_id = ? AND id IN ({$in}) AND (LOCATE(?, note_below_items) > 0 OR LOCATE(?, note_below_items) > 0)");
                $upd->execute([self::PREVIOUS_NOTE, self::PREVIOUS_REASONS, self::REVIEW_REASONS, $s, self::PREVIOUS_NOTE, self::PREVIOUS_REASONS]);
                $c[$table . '_notes'] = ($c[$table . '_notes'] ?? 0) + $upd->rowCount();
            }
        }
        foreach (array_chunk($cashIds, 500) as $chunk) {
            $upd = $pdo->prepare('UPDATE cash_documents SET rule_key = NULL WHERE supplier_id = ? AND rule_key IS NOT NULL AND id IN (' . self::in($chunk) . ')');
            $upd->execute([$s]);
            $c['cash_rule_keys'] = ($c['cash_rule_keys'] ?? 0) + $upd->rowCount();
        }
        $upd = $pdo->prepare("UPDATE other_items SET note = CONCAT(SUBSTRING_INDEX(note, '. V POHODĚ veden bez zaúčtování', 1), '. ', ?)
             WHERE supplier_id = ? AND note LIKE 'Převzato z POHODY, doklad %. V POHODĚ veden bez zaúčtování%'
               AND EXISTS (SELECT 1 FROM pohoda_import_map m WHERE m.supplier_id = other_items.supplier_id AND m.kind = 'other_item' AND m.target_id = other_items.id)");
        $upd->execute([self::OTHER_ITEM_NOTE, $s]);
        $c['other_item_notes'] = $upd->rowCount();

        // Úhrady.
        $del = $pdo->prepare("DELETE FROM invoice_payments WHERE supplier_id = ? AND source = 'settlement' AND note = ?");
        $del->execute([$s, DocumentLinker::REMAINDER_NOTE]);
        $c['remainder_payments'] = $del->rowCount();
        $touchedTx = [];
        $c += $this->dropForeignBankMatches($s, $touchedTx);
        $c += $this->dropAmbiguousCash($s, $start, $manual);
        $c += $this->resetPurchaseCoverage($s, $start, $purchaseIds);

        // Stav úhrady jen z navázaných úhrad ({@see PohodaTaxEvidenceImporter::payments()}).
        $home = ['invoices' => $this->homeIds($s, 'invoices', $issuedIds), 'purchase_invoices' => $this->homeIds($s, 'purchase_invoices', $purchaseIds)];
        $foreignIssued = array_values(array_diff($issuedIds, $home['invoices']));
        if ($foreignIssued !== []) {
            $manual[] = sprintf('%d vydaných dokladů v cizí měně: převod daňové evidence by je převzal v Kč bez úhrad, oprava jim nechává měnu i úhrady. Zkontrolujte je ručně (%s).',
                count($foreignIssued), implode(', ', $this->numbers($s, 'invoices', $foreignIssued)));
        }
        foreach (array_chunk($home['invoices'], 500) as $chunk) {
            $pdo->prepare("UPDATE invoices SET paid_total = 0, paid_at = NULL, status = IF(status = 'paid', 'sent', status)
                 WHERE supplier_id = ? AND invoice_type <> 'tax_document' AND status NOT IN ('draft', 'cancelled') AND id IN (" . self::in($chunk) . ')')->execute([$s]);
        }
        foreach (array_chunk($purchaseIds, 500) as $chunk) {
            $pdo->prepare("UPDATE purchase_invoices SET status = IF(status IN ('booked', 'paid'), 'received', status), paid_at = NULL, paid_amount_invoice_ccy = NULL
                 WHERE supplier_id = ? AND status NOT IN ('draft', 'cancelled') AND id IN (" . self::in($chunk) . ')')->execute([$s]);
        }
        $issued = $this->issuedToRefresh($s, $home['invoices']);
        $purchases = $this->purchasesToRefresh($s, $home['purchase_invoices']);
        $statements = $this->map->targets($s, PohodaImportRepository::KIND_BANK_STATEMENT);
        $this->payments->refreshBalances($s, $issued, $purchases, $statements);
        $this->settleRemainders($s, $issued, $purchases);
        foreach (array_chunk($txIds, 500) as $chunk) {
            $pdo->prepare('UPDATE bank_transactions SET matched_invoice_id = NULL WHERE matched_invoice_id IS NOT NULL AND id IN (' . self::in($chunk) . ')
                AND statement_id IN (SELECT id FROM bank_statements WHERE supplier_id = ?)')->execute([$s]);
        }
        $c['transactions_released'] = $this->releaseTransactions($s, array_keys($touchedTx));
        if ($touchedTx !== []) {
            $this->payments->refreshBalances($s, [], [], $statements);
        }

        $this->map->put($s, PohodaImportRepository::KIND_TAX_EVIDENCE_YEAR, (string) $year, $year, (int) $run['id']);
        return $c;
    }

    /** Spárování, která převod odvodil bez úhrady v POHODĚ ({@see UnbookedBankPayments}). */
    private function dropDerivedMatches(int $s): int
    {
        $matches = $this->map->targets($s, PohodaImportRepository::KIND_DERIVED_MATCH);
        if ($matches === []) {
            return 0;
        }
        $pdo = $this->db->pdo();
        $in = self::in($matches);
        $pdo->prepare("DELETE ip FROM invoice_payments ip JOIN payment_matches pm ON pm.supplier_id = ip.supplier_id AND pm.invoice_id = ip.invoice_id
                AND pm.bank_transaction_id = ip.bank_transaction_id WHERE ip.supplier_id = ? AND ip.source = 'bank' AND pm.id IN ({$in})")->execute([$s]);
        $del = $pdo->prepare("DELETE FROM payment_matches WHERE supplier_id = ? AND id IN ({$in})");
        $del->execute([$s]);
        return $del->rowCount();
    }

    /**
     * Spárování banky z převodu s dokladem nebo pohybem v cizí měně: úhrady POHODY jsou v Kč,
     * převod daňové evidence je nenaváže ({@see MigratedPaymentWriter::attach()}).
     *
     * @param array<int,true> $touchedTx
     * @return array<string,int>
     */
    private function dropForeignBankMatches(int $s, array &$touchedTx): array
    {
        $pdo = $this->db->pdo();
        $rows = $pdo->prepare("SELECT m.pohoda_key, pm.id, pm.bank_transaction_id, pm.invoice_id
              FROM pohoda_import_map m
              JOIN payment_matches pm ON pm.supplier_id = m.supplier_id AND pm.id = m.target_id
              JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
              LEFT JOIN invoices i ON i.id = pm.invoice_id AND i.supplier_id = pm.supplier_id
              LEFT JOIN purchase_invoices pi ON pi.id = pm.purchase_invoice_id AND pi.supplier_id = pm.supplier_id
              JOIN currencies c ON c.supplier_id = pm.supplier_id AND c.id = COALESCE(i.currency_id, pi.currency_id)
             WHERE m.supplier_id = ? AND m.kind = 'payment'
               AND (m.pohoda_key LIKE 'invoice|%' AND pm.invoice_id = SUBSTRING_INDEX(SUBSTRING_INDEX(m.pohoda_key, '|', 2), '|', -1)
                    OR m.pohoda_key LIKE 'purchase_invoice|%' AND pm.purchase_invoice_id = SUBSTRING_INDEX(SUBSTRING_INDEX(m.pohoda_key, '|', 2), '|', -1))
               AND (c.code <> 'CZK' OR bt.currency <> 'CZK')");
        $rows->execute([$s]);
        $dropped = 0;
        $delPayment = $pdo->prepare("DELETE FROM invoice_payments WHERE supplier_id = ? AND invoice_id = ? AND bank_transaction_id = ? AND source = 'bank'");
        $delMatch = $pdo->prepare('DELETE FROM payment_matches WHERE supplier_id = ? AND id = ?');
        $delKey = $pdo->prepare("DELETE FROM pohoda_import_map WHERE supplier_id = ? AND kind = 'payment' AND pohoda_key = ?");
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['invoice_id'] !== null) {
                $delPayment->execute([$s, (int) $r['invoice_id'], (int) $r['bank_transaction_id']]);
            }
            $delMatch->execute([$s, (int) $r['id']]);
            $delKey->execute([$s, $r['pohoda_key']]);
            $touchedTx[(int) $r['bank_transaction_id']] = true;
            $dropped++;
        }
        return ['foreign_bank_matches' => $dropped];
    }

    /**
     * Pokladní doklady z převodu navázané na doklad tak, jak by je převod daňové evidence
     * nenavázal ({@see MigratedPaymentWriter::attach()}): doklad v cizí měně, pokladní doklad
     * hradící víc dokladů nebo jinou částku. Vydaný doklad nese částku úhrady v evidované
     * platbě; u přijatého ji bez exportu nejde zjistit, pokladní doklad se odpojí, když by
     * doklad přeplatil, nebo když převod k dokladu roku agendy zapsal krytí mimo evidenci.
     *
     * @param list<string> $manual
     * @return array<string,int>
     */
    private function dropAmbiguousCash(int $s, string $start, array &$manual): array
    {
        $pdo = $this->db->pdo();
        $rows = $pdo->prepare("SELECT m.pohoda_key, cd.id AS cash_id, cd.doc_number, cd.doc_type, cd.total_amount, cd.invoice_id, cd.purchase_invoice_id, cd.invoice_payment_id
              FROM pohoda_import_map m JOIN cash_documents cd ON cd.supplier_id = m.supplier_id AND cd.id = m.target_id
             WHERE m.supplier_id = ? AND m.kind = 'payment' AND (m.pohoda_key LIKE 'invoice|%' OR m.pohoda_key LIKE 'purchase_invoice|%')
               AND NOT EXISTS (SELECT 1 FROM payment_matches pm WHERE pm.supplier_id = m.supplier_id AND pm.id = m.target_id
                     AND (pm.invoice_id = SUBSTRING_INDEX(SUBSTRING_INDEX(m.pohoda_key, '|', 2), '|', -1)
                          OR pm.purchase_invoice_id = SUBSTRING_INDEX(SUBSTRING_INDEX(m.pohoda_key, '|', 2), '|', -1)))
             ORDER BY cd.id, m.pohoda_key");
        $rows->execute([$s]);
        $byCash = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            [$doc, $id] = explode('|', (string) $r['pohoda_key']);
            $r['doc'] = $doc;
            $r['doc_id'] = (int) $id;
            $byCash[(int) $r['cash_id']][] = $r;
        }
        $issuedPayment = $pdo->prepare("SELECT id, amount FROM invoice_payments WHERE supplier_id = ? AND invoice_id = ? AND source = 'cash' AND (id <=> ? OR note = ?) ORDER BY id <=> ? DESC, id LIMIT 1");
        $currency = static fn (string $table): string => "SELECT c.code FROM {$table} d JOIN currencies c ON c.id = d.currency_id AND c.supplier_id = d.supplier_id WHERE d.supplier_id = ? AND d.id = ?";
        $issuedCurrency = $pdo->prepare($currency('invoices'));
        $purchase = $pdo->prepare("SELECT pi.amount_to_pay, pi.issue_date, pi.settled_outside_amount, c.code AS currency,
                COALESCE((SELECT SUM(pm.amount) FROM payment_matches pm WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id), 0)
                + COALESCE((SELECT SUM(cd.total_amount) FROM cash_documents cd WHERE cd.supplier_id = pi.supplier_id AND cd.purchase_invoice_id = pi.id AND cd.status = 'posted'), 0) AS linked,
                (SELECT COUNT(*) FROM payment_matches pm WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id)
                + (SELECT COUNT(*) FROM cash_documents cd WHERE cd.supplier_id = pi.supplier_id AND cd.purchase_invoice_id = pi.id AND cd.status = 'posted') AS links
              FROM purchase_invoices pi JOIN currencies c ON c.id = pi.currency_id AND c.supplier_id = pi.supplier_id WHERE pi.supplier_id = ? AND pi.id = ?");
        $delPayment = $pdo->prepare('DELETE FROM invoice_payments WHERE supplier_id = ? AND id = ?');
        $unlink = $pdo->prepare("UPDATE cash_documents SET invoice_id = NULL, purchase_invoice_id = NULL, invoice_payment_id = NULL,
                purpose = IF(doc_type = 'out', 'purchase', 'sale') WHERE supplier_id = ? AND id = ?");
        $delKey = $pdo->prepare("DELETE FROM pohoda_import_map WHERE supplier_id = ? AND kind = 'payment' AND pohoda_key = ?");
        $out = ['cash_links_removed' => 0, 'cash_multi_removed' => 0];
        $multi = [];
        foreach ($byCash as $cashId => $links) {
            $first = $links[0];
            $current = null;
            foreach ($links as $l) {
                if (($l['doc'] === 'invoice' && (int) $l['invoice_id'] === $l['doc_id']) || ($l['doc'] === 'purchase_invoice' && (int) $l['purchase_invoice_id'] === $l['doc_id'])) {
                    $current = $l;
                    break;
                }
            }
            $note = 'Převzato z POHODY, úhrada ' . $first['doc_number'];
            $keep = false;
            if ($current !== null && count($links) === 1) {
                if ($current['doc'] === 'invoice') {
                    $issuedCurrency->execute([$s, $current['doc_id']]);
                    $issuedPayment->execute([$s, $current['doc_id'], $current['invoice_payment_id'], $note, $current['invoice_payment_id']]);
                    $payment = $issuedPayment->fetch(PDO::FETCH_ASSOC);
                    $total = (float) $current['total_amount'];
                    $keep = $issuedCurrency->fetchColumn() === 'CZK' && $payment !== false
                        && (abs((float) $payment['amount'] - $total) <= 0.01 || ((float) $payment['amount'] < $total && $this->issuedCapped($s, $current['doc_id'])));
                    if ($keep && abs((float) $payment['amount'] - $total) > 0.01) {
                        // Přeplatek v hotovosti: podvojný převod platbu omezil do výše dokladu,
                        // převod daňové evidence ji naváže celou (peněžní deník přeplatek rozdělí).
                        $pdo->prepare('UPDATE invoice_payments SET amount = ? WHERE supplier_id = ? AND id = ?')
                            ->execute([number_format($total, 2, '.', ''), $s, (int) $payment['id']]);
                        $out['cash_overpayments'] = ($out['cash_overpayments'] ?? 0) + 1;
                    }
                } else {
                    $purchase->execute([$s, $current['doc_id']]);
                    $p = $purchase->fetch(PDO::FETCH_ASSOC);
                    $keep = $p !== false && $p['currency'] === 'CZK'
                        && (float) $p['linked'] <= abs((float) $p['amount_to_pay']) + 0.01
                        && !((int) $p['links'] === 1 && (string) $p['issue_date'] >= $start && (float) $p['settled_outside_amount'] >= 0.005);
                }
            }
            if ($keep) {
                continue;
            }
            foreach ($links as $l) {
                if ($l['doc'] === 'invoice') {
                    $issuedPayment->execute([$s, $l['doc_id'], $current === $l ? $l['invoice_payment_id'] : null, $note, $current === $l ? $l['invoice_payment_id'] : null]);
                    $payment = $issuedPayment->fetch(PDO::FETCH_ASSOC);
                    if ($payment !== false) {
                        $delPayment->execute([$s, (int) $payment['id']]);
                    }
                }
                $delKey->execute([$s, $l['pohoda_key']]);
            }
            $unlink->execute([$s, $cashId]);
            $out[count($links) > 1 ? 'cash_multi_removed' : 'cash_links_removed']++;
            if (count($links) > 1) {
                $multi[] = (string) $first['doc_number'];
            }
        }
        if ($multi !== []) {
            $manual[] = sprintf('%d pokladních dokladů hradí v POHODĚ víc dokladů, převod daňové evidence je nenavazuje (%s). Úhrady doplňte ručně.',
                count($multi), implode(', ', array_slice($multi, 0, 30)) . (count($multi) > 30 ? ' …' : ''));
        }
        return $out;
    }

    /**
     * Evidované platby vydaného dokladu ho kryjí celý: podvojný převod platbu pokladnou omezil
     * do výše dokladu ({@see DocumentLinker} zapisuje nejvýš uhrazenou částku dokladu), vyšší
     * pokladní doklad je přeplatek, ne úhrada jiné částky.
     */
    private function issuedCapped(int $s, int $invoiceId): bool
    {
        $stmt = $this->db->pdo()->prepare("SELECT COALESCE(SUM(ip.amount), 0) + i.advance_paid_amount >= ABS(i.total_with_vat) - 0.01
              FROM invoices i LEFT JOIN invoice_payments ip ON ip.supplier_id = i.supplier_id AND ip.invoice_id = i.id
                   AND NOT (ip.source = 'settlement' AND ip.note = ?)
             WHERE i.supplier_id = ? AND i.id = ? GROUP BY i.id, i.advance_paid_amount, i.total_with_vat");
        $stmt->execute([DocumentLinker::REMAINDER_NOTE, $s, $invoiceId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Krytí přijatého dokladu mimo evidenci ({@see PohodaTaxEvidenceImporter}: jen úhrady minulého
     * roku u dokladů v Kč). Doklad roku agendy úhradu minulého roku mít nemůže, krytí mu převod
     * podvojného účetnictví zapsal za úhrady bez navázaného pohybu.
     *
     * @param list<int> $purchaseIds
     * @return array<string,int>
     */
    private function resetPurchaseCoverage(int $s, string $start, array $purchaseIds): array
    {
        $pdo = $this->db->pdo();
        $n = 0;
        foreach (array_chunk($purchaseIds, 500) as $chunk) {
            $upd = $pdo->prepare("UPDATE purchase_invoices pi JOIN currencies c ON c.id = pi.currency_id AND c.supplier_id = pi.supplier_id
                   SET pi.settled_outside_amount = IF(c.code = 'CZK' AND pi.issue_date < ?, LEAST(pi.settled_outside_amount, GREATEST(pi.amount_to_pay, 0)), 0)
                 WHERE pi.supplier_id = ? AND pi.settled_outside_amount <> 0 AND pi.id IN (" . self::in($chunk) . ')
                   AND pi.settled_outside_amount <> IF(c.code = \'CZK\' AND pi.issue_date < ?, LEAST(pi.settled_outside_amount, GREATEST(pi.amount_to_pay, 0)), 0)');
            $upd->execute([$start, $s, $start]);
            $n += $upd->rowCount();
        }
        return ['purchase_coverage_removed' => $n];
    }

    /** @param list<int> $ids @return list<int> doklady v Kč */
    private function homeIds(int $s, string $table, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT d.id FROM {$table} d JOIN currencies c ON c.id = d.currency_id AND c.supplier_id = d.supplier_id
                 WHERE d.supplier_id = ? AND c.code = 'CZK' AND d.id IN (" . self::in($chunk) . ')');
            $stmt->execute([$s]);
            array_push($out, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        }
        return $out;
    }

    /** @param list<int> $ids @return list<int> vydané doklady, jejichž úhradu spočte převod daňové evidence */
    private function issuedToRefresh(int $s, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT id FROM invoices WHERE supplier_id = ? AND invoice_type <> 'tax_document'
                AND status NOT IN ('draft', 'cancelled') AND id IN (" . self::in($chunk) . ')');
            $stmt->execute([$s]);
            array_push($out, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        }
        return $out;
    }

    /** @param list<int> $ids @return list<int> přijaté doklady s navázanou úhradou nebo krytím mimo evidenci */
    private function purchasesToRefresh(int $s, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $stmt = $this->db->pdo()->prepare("SELECT pi.id FROM purchase_invoices pi WHERE pi.supplier_id = ? AND pi.status NOT IN ('draft', 'cancelled')
                AND pi.id IN (" . self::in($chunk) . ")
                AND (pi.settled_outside_amount <> 0
                     OR EXISTS (SELECT 1 FROM payment_matches pm WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id)
                     OR EXISTS (SELECT 1 FROM cash_documents cd WHERE cd.supplier_id = pi.supplier_id AND cd.purchase_invoice_id = pi.id))");
            $stmt->execute([$s]);
            array_push($out, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        }
        return $out;
    }

    /**
     * Doklad uhrazený navázanými úhradami spolu s odečtenou zálohou nebo úhradou z minulého
     * roku, stejně jako po převodu daňové evidence (PohodaTaxEvidenceImporter::settleRemainders()).
     *
     * @param list<int> $issued
     * @param list<int> $purchases
     */
    private function settleRemainders(int $s, array $issued, array $purchases): void
    {
        $pdo = $this->db->pdo();
        foreach (array_chunk($issued, 500) as $chunk) {
            $pdo->prepare("UPDATE invoices i
                   SET i.status = 'paid',
                       i.paid_at = (SELECT MAX(ip.paid_on) FROM invoice_payments ip WHERE ip.supplier_id = i.supplier_id AND ip.invoice_id = i.id AND ip.source IN ('bank', 'cash'))
                 WHERE i.supplier_id = ? AND i.id IN (" . self::in($chunk) . ") AND i.paid_at IS NULL AND i.status NOT IN ('draft', 'cancelled')
                   AND i.paid_total + i.advance_paid_amount >= ABS(i.total_with_vat) - 0.01
                   AND EXISTS (SELECT 1 FROM invoice_payments ip WHERE ip.supplier_id = i.supplier_id AND ip.invoice_id = i.id AND ip.source IN ('bank', 'cash'))")
                ->execute([$s]);
        }
        foreach (array_chunk($purchases, 500) as $chunk) {
            $pdo->prepare("UPDATE purchase_invoices pi
                   SET pi.status = 'paid',
                       pi.paid_at = NULLIF(GREATEST(
                           COALESCE((SELECT MAX(bt.posted_at) FROM payment_matches pm JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
                                      WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id), '1000-01-01'),
                           COALESCE((SELECT MAX(cd.issue_date) FROM cash_documents cd
                                      WHERE cd.supplier_id = pi.supplier_id AND cd.purchase_invoice_id = pi.id AND cd.status = 'posted'), '1000-01-01')
                       ), '1000-01-01')
                 WHERE pi.supplier_id = ? AND pi.id IN (" . self::in($chunk) . ") AND pi.paid_at IS NULL AND pi.status NOT IN ('draft', 'cancelled')
                   AND pi.paid_amount_invoice_ccy > 0
                   AND pi.paid_amount_invoice_ccy + pi.settled_outside_amount >= ABS(pi.amount_to_pay) - 0.01")
                ->execute([$s]);
        }
    }

    /**
     * Pohyby, kterým oprava vzala poslední spárování: zpět mezi nespárované, pokud je nedrží
     * přiřazení k ostatní položce nebo záloze na daň.
     *
     * @param list<int> $txIds
     */
    private function releaseTransactions(int $s, array $txIds): int
    {
        $n = 0;
        foreach (array_chunk($txIds, 500) as $chunk) {
            $upd = $this->db->pdo()->prepare("UPDATE bank_transactions t JOIN bank_statements bs ON bs.id = t.statement_id AND bs.supplier_id = ?
                   SET t.match_status = 'unmatched', t.matched_at = NULL, t.matched_by = NULL
                 WHERE t.id IN (" . self::in($chunk) . ") AND t.match_status = 'manual'
                   AND NOT EXISTS (SELECT 1 FROM payment_matches pm WHERE pm.supplier_id = bs.supplier_id AND pm.bank_transaction_id = t.id)
                   AND NOT EXISTS (SELECT 1 FROM other_item_allocations a WHERE a.supplier_id = bs.supplier_id AND a.bank_transaction_id = t.id AND a.reversed_on IS NULL)
                   AND NOT EXISTS (SELECT 1 FROM tax_advance_schedules ts WHERE ts.supplier_id = bs.supplier_id AND ts.matched_transaction_id = t.id)");
            $upd->execute([$s]);
            $n += $upd->rowCount();
        }
        return $n;
    }

    /** @return list<string> uhrazené doklady firmy (druh:číslo) */
    private function paidDocuments(int $s): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT CONCAT('vydaný ', varsymbol) FROM invoices WHERE supplier_id = ? AND status = 'paid'
            UNION ALL SELECT CONCAT('přijatý ', varsymbol) FROM purchase_invoices WHERE supplier_id = ? AND status = 'paid'");
        $stmt->execute([$s, $s]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<int> $ids @return list<string> */
    private function numbers(int $s, string $table, array $ids): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT varsymbol FROM {$table} WHERE supplier_id = ? AND id IN (" . self::in($ids) . ') ORDER BY varsymbol');
        $stmt->execute([$s]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<string> $kinds */
    private function forget(int $s, array $kinds): void
    {
        $this->db->pdo()->prepare('DELETE FROM pohoda_import_map WHERE supplier_id = ? AND kind IN (' . implode(',', array_fill(0, count($kinds), '?')) . ')')
            ->execute([$s, ...$kinds]);
    }

    /** @param list<int> $ids */
    private static function in(array $ids): string
    {
        return $ids === [] ? 'NULL' : implode(',', array_map('intval', $ids));
    }
}
