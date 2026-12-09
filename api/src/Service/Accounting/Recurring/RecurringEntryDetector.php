<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Recurring;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Návrhy „Udělat z toho opakovaný doklad": ruční zápisy deníku, které se v historii
 * opakují aspoň tři měsíce po sobě se stejnými účty MD/D a podobným popisem
 * (nájem, úroky ze zápůjček, daň z elektřiny, splátky úvěru 461+562+548/325).
 *
 * Podpis zápisu = množina dvojic (strana, účet) + klíč popisu. Klíč popisu bere první
 * dvě významová slova bez čísel, dat, názvů měsíců a označení dokladu před pomlčkou,
 * takže „KZ DEL26009 — daň z elektřiny 9/2026" i „… 11/2025" dají stejný klíč.
 *
 * Ruční zápisy, které vznikají v jiné agendě, se nenabízí: mzdy (331/336/342), DPH
 * a přenesená povinnost (343/349), kurzové rozdíly (563/663), odpisy (551 s 07x/08x),
 * časové rozlišení (381–385) a zápočty (395 nebo zápis jen mezi účty třídy 3). Tam patří
 * mzdy, evidence DPH, přecenění, majetek a agenda časového rozlišení, ne opakovaný
 * interní doklad. Nenabízí se ani vzor, který už pokrývá aktivní rozvrh (stejná množina
 * účtů), ani vzor, který účetní odmítla.
 *
 * Čte jen ruční zápisy jedné firmy za posledních {@see WINDOW_MONTHS} měsíců po indexu
 * (supplier_id, source_type, …) / (supplier_id, entry_date); řádky jedním dotazem.
 */
final class RecurringEntryDetector
{
    public const WINDOW_MONTHS = 13;
    public const MIN_RUN = 3;
    /** Poslední výskyt nejvýš tolik měsíců před kontrolovaným měsícem, jinak opakování skončilo. */
    private const MAX_IDLE_MONTHS = 2;
    private const EXCLUDED_PREFIXES = ['331', '336', '342', '343', '349', '563', '663', '395', '381', '382', '383', '384', '385'];
    private const STOP_WORDS = ['leden', 'ledna', 'únor', 'února', 'březen', 'března', 'duben', 'dubna', 'květen', 'května',
        'červen', 'června', 'červenec', 'července', 'srpen', 'srpna', 'září', 'říjen', 'října', 'listopad', 'listopadu',
        'prosinec', 'prosince', 'rok', 'roku', 'měsíc', 'měsíce', 'za', 'na', 'do', 'od', 'ze', 'the', 'spl', 'splátka',
        'interní', 'doklady', 'doklad'];

    public function __construct(private readonly Connection $db) {}

    /**
     * @return list<array{signature:string, label:string, accounts:list<array{side:string,account_code:string}>,
     *     months:list<string>, run:int, occurrences:int, last_entry_id:int, last_entry_date:string,
     *     last_description:string, last_amount:float, amount_varies:bool, day_of_month:int,
     *     lines:list<array{account_code:string,side:string,amount:float}>}>
     */
    public function detect(int $supplierId, string $asOf): array
    {
        $asOfDate = new \DateTimeImmutable($asOf);
        $from = $asOfDate->modify('first day of this month')->modify('-' . (self::WINDOW_MONTHS - 1) . ' months')->format('Y-m-d');
        $stmt = $this->db->pdo()->prepare(
            "SELECT je.id, je.entry_date, je.description, l.side, a.account_code, l.signed_amount
               FROM journal_entries je
               JOIN journal_entry_lines l ON l.entry_id = je.id AND l.supplier_id = je.supplier_id
               JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = je.supplier_id
              WHERE je.supplier_id = ? AND je.source_type = 'manual' AND je.source_id IS NULL
                AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL
                AND je.entry_date >= ? AND je.entry_date <= ?
              ORDER BY je.entry_date, je.id, l.line_no, l.id"
        );
        $stmt->execute([$supplierId, $from, $asOf]);

        /** @var array<int,array{date:string,description:string,lines:list<array{account_code:string,side:string,amount:float}>}> $entries */
        $entries = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $id = (int) $row['id'];
            $entries[$id] ??= ['date' => (string) $row['entry_date'], 'description' => (string) ($row['description'] ?? ''), 'lines' => []];
            $entries[$id]['lines'][] = [
                'account_code' => (string) $row['account_code'],
                'side' => (string) $row['side'],
                'amount' => (float) $row['signed_amount'],
            ];
        }

        $groups = [];
        foreach ($entries as $id => $entry) {
            $accounts = [];
            foreach ($entry['lines'] as $line) {
                $accounts[$line['side'] . ':' . $line['account_code']] = ['side' => $line['side'], 'account_code' => $line['account_code']];
            }
            if (self::excluded(array_column($accounts, 'account_code'))) continue;
            ksort($accounts);
            $textKey = self::textKey($entry['description']);
            $signature = sha1(implode(',', array_keys($accounts)) . '|' . $textKey);
            $groups[$signature] ??= ['accounts' => array_values($accounts), 'text' => $textKey, 'entries' => []];
            $groups[$signature]['entries'][$id] = $entry;
        }

        $dismissed = $this->dismissed($supplierId);
        $scheduled = $this->scheduledAccountSets($supplierId);
        $asOfMonth = $asOfDate->format('Y-m');
        $out = [];
        foreach ($groups as $signature => $group) {
            if (isset($dismissed[$signature])) continue;
            $accountKey = implode(',', array_map(static fn (array $a): string => $a['side'] . ':' . $a['account_code'], $group['accounts']));
            if (isset($scheduled[$accountKey])) continue;
            $months = array_values(array_unique(array_map(static fn (array $e): string => substr($e['date'], 0, 7), $group['entries'])));
            sort($months);
            $run = self::longestRun($months);
            if ($run < self::MIN_RUN) continue;
            $lastMonth = end($months);
            if (self::monthDiff($lastMonth, $asOfMonth) > self::MAX_IDLE_MONTHS) continue;

            $lastId = (int) array_key_last($group['entries']);
            $last = $group['entries'][$lastId];
            $totals = array_map(static fn (array $e): float => self::entryTotal($e['lines']), $group['entries']);
            $days = array_map(static fn (array $e): int => (int) substr($e['date'], 8, 2), $group['entries']);
            $lastAmount = self::entryTotal($last['lines']);
            $out[] = [
                'signature' => $signature,
                'label' => self::label($last['description']),
                'accounts' => $group['accounts'],
                'months' => $months,
                'run' => $run,
                'occurrences' => count($group['entries']),
                'last_entry_id' => $lastId,
                'last_entry_date' => $last['date'],
                'last_description' => $last['description'],
                'last_amount' => $lastAmount,
                'amount_varies' => max($totals) - min($totals) > 0.005,
                'day_of_month' => self::typicalDay($days),
                'lines' => self::templateLines($last['lines']),
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$b['run'], $b['occurrences']] <=> [$a['run'], $a['occurrences']]);
        return $out;
    }

    public function dismiss(int $supplierId, string $signature, ?int $userId): void
    {
        if (!preg_match('/^[0-9a-f]{40}$/', $signature)) {
            throw new \InvalidArgumentException('invalid_signature');
        }
        $this->db->pdo()->prepare('INSERT IGNORE INTO internal_document_schedule_dismissals (supplier_id, signature, dismissed_by)
            VALUES (?, ?, ?)')->execute([$supplierId, $signature, $userId]);
    }

    /** @param list<string> $codes */
    private static function excluded(array $codes): bool
    {
        $hasDepreciation = false;
        $hasAccumulated = false;
        $onlySettlement = true;
        foreach ($codes as $code) {
            if (!str_starts_with($code, '3')) $onlySettlement = false;
            $syn = substr($code, 0, 3);
            if (in_array($syn, self::EXCLUDED_PREFIXES, true)) return true;
            if ($syn === '551') $hasDepreciation = true;
            if (str_starts_with($syn, '07') || str_starts_with($syn, '08')) $hasAccumulated = true;
        }
        return $onlySettlement || ($hasDepreciation && $hasAccumulated);
    }

    /** Klíč popisu: první dvě významová slova bez označení dokladu, čísel a měsíců. */
    public static function textKey(string $description): string
    {
        $words = self::words($description);
        return implode(' ', array_slice($words, 0, 2));
    }

    /** @return list<string> */
    private static function words(string $description): array
    {
        $text = mb_strtolower($description);
        // „KZ SPL260073 — popis": označení dokladu z importu před pomlčkou nenese obsah.
        $parts = preg_split('/\s[—–-]\s/u', $text, 2);
        if ($parts !== false && count($parts) === 2 && preg_match('/\d/', $parts[0])) {
            $text = $parts[1];
        }
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [] as $word) {
            if ($word === '' || preg_match('/\d/', $word) || mb_strlen($word) < 3 || in_array($word, self::STOP_WORDS, true)) continue;
            $words[] = $word;
        }
        return $words;
    }

    private static function label(string $description): string
    {
        $parts = preg_split('/\s[—–]\s/u', $description, 2);
        $text = $parts !== false && count($parts) === 2 ? $parts[1] : $description;
        return mb_substr(trim($text), 0, 255);
    }

    /** @param list<string> $months seřazené RRRR-MM */
    private static function longestRun(array $months): int
    {
        $best = 0;
        $run = 0;
        $prev = null;
        foreach ($months as $month) {
            $run = $prev !== null && self::monthDiff($prev, $month) === 1 ? $run + 1 : 1;
            $best = max($best, $run);
            $prev = $month;
        }
        return $best;
    }

    private static function monthDiff(string $from, string $to): int
    {
        [$fy, $fm] = array_map('intval', explode('-', $from));
        [$ty, $tm] = array_map('intval', explode('-', $to));
        return ($ty - $fy) * 12 + ($tm - $fm);
    }

    /** @param list<array{account_code:string,side:string,amount:float}> $lines */
    private static function entryTotal(array $lines): float
    {
        $total = 0.0;
        foreach ($lines as $line) {
            if ($line['side'] === 'debit') $total += $line['amount'];
        }
        return round($total, 2);
    }

    /** @param list<int> $days */
    private static function typicalDay(array $days): int
    {
        $counts = array_count_values($days);
        arsort($counts);
        $day = (int) array_key_first($counts);
        // Konec měsíce (28.–31.) se v rozvrhu drží jako poslední den měsíce.
        return $day >= 28 ? 31 : max(1, $day);
    }

    /**
     * Řádky šablony z posledního zápisu. Červené storno se do šablony nepřenáší jako
     * záporná částka: obrátí se strana, ať šablona projde kontrolou kladných částek.
     *
     * @param list<array{account_code:string,side:string,amount:float}> $lines
     * @return list<array{account_code:string,side:string,amount:float}>
     */
    private static function templateLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $amount = round($line['amount'], 2);
            if (abs($amount) < 0.005) continue;
            $side = $line['side'];
            if ($amount < 0) {
                $side = $side === 'debit' ? 'credit' : 'debit';
                $amount = -$amount;
            }
            $out[] = ['account_code' => $line['account_code'], 'side' => $side, 'amount' => $amount];
        }
        return $out;
    }

    /** @return array<string,true> */
    private function dismissed(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT signature FROM internal_document_schedule_dismissals WHERE supplier_id = ?');
        $stmt->execute([$supplierId]);
        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /**
     * Množiny účtů MD/D aktivních rozvrhů: vzor, který už rozvrh má, se znovu nenabízí.
     *
     * @return array<string,true>
     */
    private function scheduledAccountSets(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT template_json FROM internal_document_schedules WHERE supplier_id = ? AND status = 'active'");
        $stmt->execute([$supplierId]);
        $sets = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $template = json_decode((string) $json, true);
            $accounts = [];
            foreach ((array) ($template['lines'] ?? []) as $line) {
                if (!is_array($line)) continue;
                $accounts[$line['side'] . ':' . $line['account_code']] = true;
            }
            ksort($accounts);
            $sets[implode(',', array_keys($accounts))] = true;
        }
        return $sets;
    }
}
