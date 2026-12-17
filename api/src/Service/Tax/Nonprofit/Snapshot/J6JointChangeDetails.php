<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Snapshot;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\JournalLineAmount;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use PDO;

/**
 * Čitelný popis chyby nonprofit_tax_joint_changed: řádek společné alokace v deníku nesouhlasí s neměnnou alokací nebo
 * v něm chybí. Čtečky podkladů J6 předají v kontextu chyby (`joint`) jen dávku a řádek
 * ({@see \MyInvoice\Repository\NonprofitTaxSourceRepository::assertJointLedgerLine()}, `jointLineMissing()`); tady se
 * doplní alokace (datum, důvod, zrušení), zdrojový zápis (doklad nebo popis, datum), stav řádku v alokaci a v deníku
 * a postup nápravy. Text hlášky interní `id` neobsahuje, ta jsou jen v `details.joint` (odkazy aplikace).
 *
 * Náprava podle toho, co J6 dovolí: zdroj se ověřuje podle `id` řádku, účtu, strany a částky. Na místě (se stejným `id`)
 * jde změnit jen účet (přeúčtování řádků), takže zdroj zrušené alokace přeúčtovaný na jiný účet jde vrátit (`rebook`).
 * Změněnou stranu nebo částku na témže řádku ani smazaný či přepsaný řádek vrátit nejde (`support`).
 */
final class J6JointChangeDetails
{
    public const string REASON_ACCOUNT = 'account';
    public const string REASON_AMOUNT = 'amount';
    public const string REASON_MISSING = 'missing';

    /** Úvod hlášky podle nápravy; za ním následuje popis alokace a řádku (překlad úvodu viz ErrorCatalog, prefix „Týká se: “). */
    public const string MESSAGE_REBOOK = 'Zdrojový řádek společné alokace je v deníku na jiném účtu než při alokaci, proto podklady daňového posouzení činností nejde sestavit. Přeúčtujte řádek zpět na účet z alokace (Účetnictví → Přeúčtovat doklady), stranu a částku ponechte. Další opravu zdroje proveďte stornem zápisu a novým zápisem. Týká se: ';
    public const string MESSAGE_CHANGED = 'Řádek společné alokace v deníku nesouhlasí s alokací (účet, strana nebo částka), proto podklady daňového posouzení činností nejde sestavit. Stav z alokace na témže řádku vrátit nejde; podklady opraví jen zásah do dat, obraťte se na podporu MyÚčto. Týká se: ';
    public const string MESSAGE_MISSING = 'Zdrojový řádek společné alokace už v deníku není (zápis byl smazán nebo přepsán s novými řádky), proto podklady daňového posouzení činností nejde sestavit. Obnovit ho nejde; podklady opraví jen zásah do dat, obraťte se na podporu MyÚčto. Týká se: ';

    /** Chybu s kontextem `joint` doplní o popis; jinou chybu (i bez dohledatelné alokace) vrátí beze změny. */
    public static function describe(Connection $db, int $supplierId, NonprofitTaxAssessmentException $error): NonprofitTaxAssessmentException
    {
        $joint = $error->context['joint'] ?? null;
        if ($error->errorCode !== 'nonprofit_tax_joint_changed' || !is_array($joint) || (int) ($joint['line_id'] ?? 0) <= 0) return $error;
        try {
            $details = self::details($db, $supplierId, $joint);
        } catch (\PDOException|\JsonException) {
            // Popis je jen doplněk: chyba čtení nesmí zakrýt původní hlášku.
            return $error;
        }
        if ($details === null) return $error;
        $prefix = match (true) {
            $details['remedy'] === 'rebook' => self::MESSAGE_REBOOK,
            $details['reason'] === self::REASON_MISSING => self::MESSAGE_MISSING,
            default => self::MESSAGE_CHANGED,
        };
        return new NonprofitTaxAssessmentException($error->errorCode, $prefix . self::summary($details), $error->httpStatus,
            $error->field, $error->sourceId, $error, ['joint' => $details] + $error->context);
    }

    /** @param array<string,mixed> $joint @return ?array<string,mixed> */
    private static function details(Connection $db, int $supplierId, array $joint): ?array
    {
        $pdo = $db->pdo();
        $lineId = (int) $joint['line_id'];
        $batchId = (int) ($joint['batch_id'] ?? 0);
        $role = (string) ($joint['role'] ?? 'source');
        if ($batchId <= 0) {
            // Chybějící řádek: dávka podle snímku zdrojů (vazba zdroje na dávku po zrušení zaniká).
            $stmt = $pdo->prepare("SELECT b.id FROM joint_allocation_batches b
                JOIN JSON_TABLE(b.snapshot_json, '$.source_lines[*]' COLUMNS (id BIGINT UNSIGNED PATH '$.id')) s
                WHERE b.supplier_id = ? AND b.journal_entry_id IS NOT NULL AND s.id = ? ORDER BY b.id LIMIT 1");
            $stmt->execute([$supplierId, $lineId]);
            $batchId = (int) $stmt->fetchColumn();
            if ($batchId <= 0) return null;
        }
        $stmt = $pdo->prepare('SELECT b.id, b.target_date, b.reason, b.journal_entry_id, b.snapshot_json, c.target_date AS cancellation_date
            FROM joint_allocation_batches b
            LEFT JOIN joint_allocation_cancellations c ON c.supplier_id = b.supplier_id AND c.batch_id = b.id AND c.reversal_entry_id IS NOT NULL
            WHERE b.supplier_id = ? AND b.id = ?');
        $stmt->execute([$supplierId, $batchId]);
        $batch = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$batch) return null;
        $snapshot = json_decode((string) $batch['snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $source = null;
        foreach ($snapshot['source_lines'] ?? [] as $candidate) {
            if ((int) $candidate['id'] === $lineId) $source = $candidate;
        }
        $actual = self::ledgerLine($db, $supplierId, $lineId);
        $expected = $source !== null ? self::state((string) $source['account_code'], (string) $source['side'], $source)
            : self::projectedState($db, $supplierId, $batchId, $lineId);
        if ($expected === null) return null;
        $missing = $actual === null || ($joint['reason'] ?? null) === self::REASON_MISSING;
        $reason = $missing ? self::REASON_MISSING
            : ($actual['state']['side'] === $expected['side'] && $actual['state']['amount'] === $expected['amount'] ? self::REASON_ACCOUNT : self::REASON_AMOUNT);
        $isSource = $source !== null && in_array($role, ['source'], true);
        $entryId = $actual['entry_id'] ?? ($source !== null ? (int) $source['entry_id'] : null);
        $entry = $entryId === null ? null : self::entry($db, $supplierId, $entryId);
        return [
            'reason' => $reason,
            // Na místě jde vrátit jen účet zdroje alokace, jejíž zdroj už není vázaný (zrušená alokace).
            'remedy' => $reason === self::REASON_ACCOUNT && $isSource && $batch['cancellation_date'] !== null ? 'rebook' : 'support',
            'role' => $isSource ? 'source' : $role,
            'batch_id' => $batchId,
            'allocation_date' => (string) $batch['target_date'],
            'allocation_reason' => (string) $batch['reason'],
            'cancellation_date' => $batch['cancellation_date'] === null ? null : (string) $batch['cancellation_date'],
            'line_id' => $lineId,
            'line_ids' => array_values(array_map('intval', $joint['line_ids'] ?? [$lineId])),
            'entry_id' => $entry === null ? null : $entryId,
            'entry_date' => $entry['entry_date'] ?? ($source['source_date'] ?? null),
            'document_label' => $entry !== null ? self::label($entry['document_no'], $entry['description'])
                : ($source !== null ? self::label($source['document_no'] ?? null, $source['entry_description'] ?? null) : null),
            'expected' => $expected,
            'actual' => $missing ? null : $actual['state'],
        ];
    }

    /** @return ?array{entry_id:int,state:array{account_code:string,side:string,amount:string}} */
    private static function ledgerLine(Connection $db, int $supplierId, int $lineId): ?array
    {
        $stmt = $db->pdo()->prepare('SELECT l.entry_id, l.side, l.amount, l.is_red_storno, a.account_code
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.id = ?');
        $stmt->execute([$supplierId, $lineId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? ['entry_id' => (int) $row['entry_id'], 'state' => self::state((string) $row['account_code'], (string) $row['side'], $row)] : null;
    }

    /** Stav řádku alokačního zápisu (kompenzace, cíl, zrcadlo zrušení) podle projekce dávky. */
    private static function projectedState(Connection $db, int $supplierId, int $batchId, int $lineId): ?array
    {
        try {
            $projection = (new \MyInvoice\Repository\JointAllocationReadRepository($db))->ledgerProjection($supplierId, $batchId)[$lineId] ?? null;
        } catch (\MyInvoice\Service\Accounting\Allocation\JointAllocationException) {
            return null;
        }
        if ($projection === null) return null;
        $stmt = $db->pdo()->prepare('SELECT account_code FROM chart_of_accounts WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, (int) $projection['account_id']]);
        return ['account_code' => (string) $stmt->fetchColumn(), 'side' => (string) $projection['side'],
            'amount' => bcdiv((string) $projection['signed_amount_cents'], '100', 2)];
    }

    /** @return ?array{entry_date:string,document_no:?string,description:?string} */
    private static function entry(Connection $db, int $supplierId, int $entryId): ?array
    {
        $stmt = $db->pdo()->prepare('SELECT entry_date, document_no, description FROM journal_entries WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $entryId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @param array<string,mixed> $line @return array{account_code:string,side:string,amount:string} částka se znaménkem (červený řádek záporně) */
    private static function state(string $accountCode, string $side, array $line): array
    {
        return ['account_code' => $accountCode, 'side' => $side,
            'amount' => bcdiv((string) JournalLineAmount::signedCents(['amount' => (string) $line['amount'], 'is_red_storno' => !empty($line['is_red_storno'])]), '100', 2)];
    }

    private static function label(mixed $documentNo, mixed $description): ?string
    {
        foreach ([$documentNo, $description] as $value) {
            if (is_string($value) && trim($value) !== '') return trim($value);
        }
        return null;
    }

    /** Popis alokace a řádku česky, bez interních `id`. @param array<string,mixed> $details */
    private static function summary(array $details): string
    {
        $allocation = 'alokace ze dne ' . self::date($details['allocation_date']) . ' (' . $details['allocation_reason'] . ')'
            . ($details['cancellation_date'] !== null ? ', zrušená ke dni ' . self::date($details['cancellation_date']) : '');
        $entry = $details['role'] === 'source' ? 'zdrojový zápis' : 'zápis alokace';
        if ($details['document_label'] !== null) $entry .= ' ' . $details['document_label'];
        if ($details['entry_date'] !== null) $entry .= ' ze dne ' . self::date((string) $details['entry_date']);
        $line = 'v alokaci ' . self::line($details['expected']);
        if ($details['actual'] !== null) $line .= ', v deníku ' . self::line($details['actual']);
        return $allocation . '; ' . $entry . '; ' . $line . '.';
    }

    /** @param array{account_code:string,side:string,amount:string} $state */
    private static function line(array $state): string
    {
        return 'účet ' . $state['account_code'] . ' ' . ($state['side'] === 'debit' ? 'MD' : 'D') . ' '
            . number_format((float) $state['amount'], 2, ',', ' ') . ' Kč';
    }

    private static function date(string $date): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
        return $parsed === false ? $date : $parsed->format('j. n. Y');
    }
}
