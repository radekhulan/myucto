<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Pdf;

use Psr\Log\LoggerInterface;

/**
 * Parser PDF výpisu od ČSOB (Československá obchodní banka). ČSOB nabízí sice i jiné
 * formáty, ale uživatel má k dispozici jen PDF — parsujeme ho deterministicky (žádné
 * AI, finanční data). Text extrahuje registry (Smalot\PdfParser), tahle třída ho jen
 * rozparsuje. Protějšek {@see CreditasStatementPdfParser} pro layout ČSOB.
 *
 * Layout (ověřeno na reálných výpisech CZK i EUR): hlavička s labely „Účet:",
 * „Období:", „Počáteční/Konečný zůstatek:", „Celkové příjmy/výdaje:", pak tabulka
 * transakcí. Každá transakce začíná řádkem s datem ve tvaru „DD.MM." (rok NENÍ v řádku,
 * bere se z období výpisu). PRVNÍ řádek transakce nese `typ [\t protistrana] [\t] pořadí
 * částka zůstatek` — poslední dvě peněžní hodnoty na řádku jsou částka a běžný zůstatek.
 * Další (detailní) řádky nesou protiúčet/kód banky, VS/KS/SS, poznámku, u karetních
 * transakcí „Místo:"/„Částka:". Sloupce se v PDF textovém streamu slepují tabem nebo
 * mezerou (nekonzistentně) — parsování se proto neopírá o pozici, ale o tokeny.
 */
final class CsobStatementPdfParser implements BankStatementPdfParserInterface
{
    /** Peněžní hodnota: volitelné znaménko, tisíce oddělené mezerou/NBSP, čárka desetinná. */
    private const MONEY = '-?\d{1,3}(?:[\x{00A0} ]\d{3}){0,4}+,\d{2}';

    private const SKIP_LINE_PATTERNS = [
        // Opakovaná záhlaví sloupců (na každé stránce znovu).
        '/^Datum$/u',
        '/^Valuta$/u',
        '/^Označení platby$/u',
        '/^Protiúčet nebo poznámka$/u',
        '/^Název protiúčtu$/u',
        '/^VS\s+KS\s+SS$/u',
        '/^Identifikace\s+Částka\s+Zůstatek$/u',
        '/^Přehled pohybů na účtu/u',
        // Patičky / opakované hlavičky výpisu na dalších stránkách.
        '/^Strana:/u',
        '/^Období:/u',
        '/^Účet:/u',
        '/^Název účtu:/u',
        '/^VÝPIS Z ÚČTU/u',
    ];

    public function __construct(private readonly LoggerInterface $logger) {}

    public function key(): string
    {
        return 'csob';
    }

    public function supports(string $text): bool
    {
        return str_contains($text, 'VÝPIS Z ÚČTU')
            && (str_contains($text, 'www.csob.cz')
                || str_contains($text, 'CEKOCZPP')
                || str_contains($text, 'Československá obchodní banka'));
    }

    public function parse(string $pdfBytes, string $text, bool $includeType = false): array
    {
        $header = $this->parseHeaderFromText($text);
        $transactions = $this->parseTransactionsFromText($text, $includeType);
        $credit = $debit = 0;
        foreach ($transactions as $tx) {
            $cents = (int) round($tx['amount'] * 100);
            $credit += max(0, $cents);
            $debit += max(0, -$cents);
        }
        if ((int) round($header['prev_balance'] * 100) + $credit - $debit !== (int) round($header['curr_balance'] * 100)) {
            throw new \RuntimeException('ČSOB PDF: součet pohybů nesouhlasí s konečným zůstatkem výpisu.');
        }
        foreach (['credit_total' => $credit, 'debit_total' => $debit] as $key => $cents) {
            if ($header[$key] !== null && (int) round($header[$key] * 100) !== $cents) {
                $label = $key === 'credit_total' ? 'příjmů' : 'výdajů';
                throw new \RuntimeException("ČSOB PDF: součet {$label} nesouhlasí s hlavičkou výpisu.");
            }
            $header[$key] ??= $cents / 100.0;
        }

        $currency = $header['currency'] ?? 'CZK';
        foreach ($transactions as &$tx) {
            $tx['currency'] = $currency;
        }
        unset($tx);
        unset($header['currency']);

        return ['header' => $header, 'transactions' => $transactions];
    }

    private function turnover(string $text, string $label): ?float
    {
        if (!str_contains($text, $label)) {
            return null;
        }
        if (!preg_match('/' . $label . '\s*+(' . self::MONEY . ')(?!\d)/u', $text, $m)) {
            throw new \RuntimeException("ČSOB PDF: nečitelný údaj „{$label}“ v hlavičce výpisu.");
        }
        return $this->num($m[1]);
    }

    /**
     * @return array{account_number:string, statement_date:string, statement_number:string,
     *   prev_balance:float, curr_balance:float, debit_total:?float, credit_total:?float, currency:?string}
     */
    public function parseHeaderFromText(string $text): array
    {
        $money = '(' . self::MONEY . ')(?!\d)';

        if (!preg_match('/Účet:\s*([\d\-]+)\/(\d{3,4})/u', $text, $m)) {
            throw new \RuntimeException('ČSOB PDF: chybí "Účet:" v hlavičce.');
        }
        $accountNumber = $m[1];

        // Období: „1. 4. 2024 - 30. 4. 2024" (mezery kolem teček) → konec období = datum výpisu.
        if (!preg_match('/Období:\s*\d{1,2}\.\s*\d{1,2}\.\s*\d{4}\s*-\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})/u', $text, $m)) {
            throw new \RuntimeException('ČSOB PDF: chybí "Období:" v hlavičce.');
        }
        $statementDate = sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);

        // „Rok/č. výpisu:2024/2" → pořadové číslo výpisu.
        $statementNumber = preg_match('/Rok\/č\. výpisu:\s*\d{4}\/(\d+)/u', $text, $m) ? $m[1] : '';
        $currency = preg_match('/Měna:\s*([A-Z]{3})/u', $text, $m) ? $m[1] : null;

        if (!preg_match('/Počáteční zůstatek:\s*' . $money . '/u', $text, $m)) {
            throw new \RuntimeException('ČSOB PDF: chybí "Počáteční zůstatek:" v hlavičce.');
        }
        $prevBalance = $this->num($m[1]);

        if (!preg_match('/Konečný zůstatek:\s*' . $money . '/u', $text, $m)) {
            throw new \RuntimeException('ČSOB PDF: chybí "Konečný zůstatek:" v hlavičce.');
        }
        $currBalance = $this->num($m[1]);

        $summary = explode('Přehled pohybů na účtu', $text, 2)[0];
        $creditTotal = $this->turnover($summary, 'Celkové příjmy:');
        $debitTotal = $this->turnover($summary, 'Celkové výdaje:');

        return [
            'account_number'   => $accountNumber,
            'statement_date'   => $statementDate,
            'statement_number' => $statementNumber,
            'prev_balance'     => $prevBalance,
            'curr_balance'     => $currBalance,
            'debit_total'      => $debitTotal === null ? null : abs($debitTotal),
            'credit_total'     => $creditTotal,
            'currency'         => $currency,
        ];
    }

    /**
     * Testovací seam — vytěží transakce z prostého textu (bez PDF bytes / self-checku).
     * Rok transakcí (řádky nesou jen „DD.MM.") se bere z období výpisu v hlavičce textu.
     *
     * @return list<array<string,mixed>>
     */
    public function parseTransactionsFromText(string $text, bool $includeType = false): array
    {
        $year = preg_match('/Období:\s*\d{1,2}\.\s*\d{1,2}\.\s*\d{4}\s*-\s*\d{1,2}\.\s*\d{1,2}\.\s*(\d{4})/u', $text, $ym)
            ? (int) $ym[1]
            : (int) date('Y');

        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];

        // Tabulka začíná až za prvním sloupcovým záhlavím „Identifikace Částka Zůstatek".
        $startIdx = 0;
        foreach ($lines as $i => $ln) {
            if (preg_match('/^Identifikace\s+Částka\s+Zůstatek$/u', trim((string) $ln))) { $startIdx = $i + 1; break; }
        }
        $lines = array_slice($lines, $startIdx);

        $running = preg_match('/Počáteční zůstatek:\s*(' . self::MONEY . ')/u', $text, $pm)
            ? (int) round($this->num($pm[1]) * 100)
            : 0;
        $rows = [];
        $current = null;
        foreach ($lines as $raw) {
            if (strlen($raw) > 65536) {
                throw new \RuntimeException('ČSOB PDF: příliš dlouhý řádek výpisu.');
            }
            $line = trim(str_replace("\u{00A0}", ' ', $raw));
            if ($line === '' || $this->isSkipLine($line)) continue;
            if (str_starts_with($line, 'Prosíme Vás')) break;
            $movement = $this->movement($line, $year, $running);
            if ($movement === null) {
                if ($current !== null && preg_match('/^\d{1,2}\.\d{1,2}\.\h*Změna úrokové sazby/u', $line)) {
                    $rows[] = $this->parseSlice($current, $includeType);
                    $current = null;
                }
                if ($current !== null) {
                    $current['details'][] = $line;
                }
                continue;
            }
            if ($current !== null) {
                $rows[] = $this->parseSlice($current, $includeType);
            }
            $running = $movement['balance'];
            $current = $movement;
        }
        if ($current !== null) {
            $rows[] = $this->parseSlice($current, $includeType);
        }
        return $rows;
    }

    private function movement(string $line, int $year, int $running): ?array
    {
        if (!preg_match('/^(\d{1,2})\.(\d{1,2})\./', $line, $date)) {
            return null;
        }
        $match = preg_match('/,\d{2}\h++(' . self::MONEY . ')\z/u', $line, $tail, PREG_OFFSET_CAPTURE);
        if ($match === false) {
            throw new \RuntimeException('ČSOB PDF: nepodařilo se přečíst řádek pohybu.');
        }
        if ($match === 0) {
            return null;
        }
        $day = (int) $date[1];
        $month = (int) $date[2];
        if (!checkdate($month, $day, $year)) {
            throw new \RuntimeException('ČSOB PDF: neplatné datum pohybu.');
        }
        $balance = (int) round($this->num($tail[1][0]) * 100);
        $prefix = rtrim(substr($line, strlen($date[0]), $tail[1][1] - strlen($date[0])));
        $columns = '\d++\h++(' . self::MONEY . ')\z';
        $found = preg_match('/(?<=\t)' . $columns . '/u', $prefix, $fields, PREG_OFFSET_CAPTURE);
        if ($found === 0) {
            $found = preg_match('/(?<!\S)' . $columns . '/u', $prefix, $fields, PREG_OFFSET_CAPTURE);
        }
        if (!$found) {
            throw new \RuntimeException("ČSOB PDF: nelze oddělit identifikaci a částku pohybu ze dne {$date[0]}");
        }
        $amount = $this->num($fields[1][0]);
        if ((int) round($amount * 100) !== $balance - $running) {
            throw new \RuntimeException("ČSOB PDF: částka pohybu ze dne {$date[0]} nesouhlasí s průběžným zůstatkem.");
        }
        return [
            'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
            'amount' => $amount,
            'balance' => $balance,
            'label' => rtrim(substr($prefix, 0, $fields[0][1])),
            'details' => [],
        ];
    }

    private function isSkipLine(string $line): bool
    {
        foreach (self::SKIP_LINE_PATTERNS as $pat) {
            if (preg_match($pat, $line)) return true;
        }
        return false;
    }

    private function parseSlice(array $movement, bool $includeType): array
    {
        $rest = $movement['label'];
        $cells = array_values(array_filter(array_map('trim', explode("\t", $rest)), static fn ($c) => $c !== ''));
        $nameFromFirstLine = count($cells) >= 2 ? $cells[count($cells) - 1] : null;

        $account = null;
        $bankCode = null;
        $vs = null; $ks = null; $ss = null;
        $merchant = null;
        $texts = [];

        foreach ($movement['details'] as $line) {
            // Protiúčet/kód banky, volitelně + symboly (VS KS SS) za tabem/mezerou.
            if (preg_match('/^([\dA-Za-z][\dA-Za-z\-]+)\/(\d{3,4})(.*)$/u', $line, $acm)) {
                $account = $acm[1];
                $bankCode = $acm[2];
                $this->assignSymbols(trim($acm[3]), $vs, $ks, $ss);
                continue;
            }
            // Explicitní „VS 12345" v poznámce.
            if ($vs === null && preg_match('/^VS\s+(\d+)/u', $line, $vm)) {
                $vs = ltrim($vm[1], '0') ?: null;
                continue;
            }
            // Karetní transakce: obchodník v „Místo: …".
            if (preg_match('/^Místo:\s*(.+)$/u', $line, $cm)) {
                $merchant = trim($cm[1]);
                continue;
            }
            $texts[] = $line;
        }

        $counterpartyName = $nameFromFirstLine ?? $merchant;
        $descParts = $texts;
        if ($merchant !== null && $counterpartyName !== $merchant) $descParts[] = $merchant;
        $description = $descParts !== [] ? mb_substr(implode(' | ', $descParts), 0, 255) : null;

        return [
            'posted_at'            => $movement['date'],
            ...($includeType ? ['type' => $cells[0] ?? ''] : []),
            'variable_symbol'      => $vs,
            'constant_symbol'      => $ks,
            'specific_symbol'      => $ss,
            'counterparty_account' => $account,
            'counterparty_bank'    => $bankCode,
            'counterparty_name'    => $counterpartyName !== null ? mb_substr($counterpartyName, 0, 190) : null,
            'description'          => $description,
            'bank_ref'             => null,
            'amount'               => $movement['amount'],
        ];
    }

    /** Přiřadí VS/KS/SS z „1230001 0308 0" (mezerou/tabem oddělené) — jen dosud null pole. */
    private function assignSymbols(string $tail, ?string &$vs, ?string &$ks, ?string &$ss): void
    {
        if ($tail === '') return;
        $tokens = preg_split('/[\t ]+/u', $tail) ?: [];
        $nums = array_values(array_filter($tokens, static fn ($t) => preg_match('/^\d+$/', $t) === 1));
        if (isset($nums[0]) && $vs === null) $vs = ltrim($nums[0], '0') ?: null;
        if (isset($nums[1]) && $ks === null) $ks = ltrim($nums[1], '0') ?: null;
        if (isset($nums[2]) && $ss === null) $ss = ltrim($nums[2], '0') ?: null;
    }

    /** „1 234,56" / „-2 000 000,00" → float (mezery/NBSP oddělovač tisíců, čárka desetinná). */
    private function num(string $s): float
    {
        $s = str_replace(["\u{00A0}", ' '], '', $s);
        $s = str_replace(',', '.', $s);
        return (float) $s;
    }
}
