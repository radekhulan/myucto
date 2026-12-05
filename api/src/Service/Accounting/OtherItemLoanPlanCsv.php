<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

final class OtherItemLoanPlanCsv
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_RECORDS = 1500;

    public static function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) throw self::formatError();
        $bom = substr($content, 0, 2);
        $content = match ($bom) {
            "\xff\xfe" => mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE'),
            "\xfe\xff" => mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE'),
            default => mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'Windows-1250'),
        };
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        if (str_starts_with($content, "\xef\xbb\xbf")) $content = substr($content, 3);
        if (str_contains($content, "\0") || substr_count($content, '"') % 2 !== 0) throw self::formatError();
        $file = fopen('php://temp', 'w+b');
        if ($file === false) throw self::formatError();
        try {
            fwrite($file, $content);
            rewind($file);
            return self::read($file);
        } finally {
            fclose($file);
        }
    }

    private static function read($file): array
    {
        $header = fgetcsv($file, null, ';', '"', '');
        if ($header === false || count($header) > 24) throw self::formatError();
        $columns = array_map(self::normalizeLabel(...), $header);
        $reference = self::column($columns, '/^(uver|smlouva)$/', true);
        $due = self::column($columns, '/^splatnost$/', true);
        $currency = self::column($columns, '/^mena$/', true);
        $state = self::column($columns, '/^stav$/');
        $total = self::column($columns, '/^celkem(?:_|$)/');
        $parts = [
            'principal' => self::column($columns, '/^jistina(?:_|$)/', true),
            'interest' => self::column($columns, '/^urok(?:_|$)/'),
            'fee' => self::column($columns, '/^(poplatek|ostatni)(?:_|$)/'),
        ];
        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($file, null, ';', '"', '')) !== false) {
            if (++$line > self::MAX_RECORDS + 1) throw self::formatError();
            $cells = array_map(static fn (?string $value): string => trim($value ?? ''), $cells);
            if (!array_filter($cells, static fn (string $cell): bool => $cell !== '')) continue;
            if (count($cells) !== count($columns) || $cells[$reference] === '' || !self::validDate($cells[$due])
                || strtoupper($cells[$currency]) !== 'EUR') throw self::rowError($line);
            $estimate = $state !== null && preg_match('/^odhad(?:_|$)/', self::normalizeLabel($cells[$state])) === 1;
            $knownCents = 0;
            $containsUnknown = false;
            foreach ($parts as $component => $column) {
                if ($column === null) continue;
                $cents = self::amountCents($cells[$column], $line);
                if ($cents === 0) continue;
                $knownCents += $cents ?? 0;
                $containsUnknown = $containsUnknown || $cents === null;
                $quality = $cents === null ? 'unknown' : (($estimate || str_contains($columns[$column], 'odhad')) ? 'estimate' : 'documented');
                $rows[] = ['loan_reference' => $cells[$reference], 'due_on' => $cells[$due],
                    'component' => $component, 'amount' => $cents === null ? null : $cents / 100, 'quality' => $quality];
            }
            if ($total !== null && !$containsUnknown && $cells[$total] !== ''
                && self::amountCents($cells[$total], $line) !== $knownCents) throw self::rowError($line);
        }
        if ($rows === []) throw self::formatError();
        return $rows;
    }

    private static function normalizeLabel(?string $value): string
    {
        $value = mb_strtolower(trim($value ?? ''), 'UTF-8');
        if (class_exists(\Normalizer::class)) $value = \Normalizer::normalize($value, \Normalizer::FORM_D) ?: $value;
        $value = strtr($value, ['á'=>'a', 'č'=>'c', 'ď'=>'d', 'é'=>'e', 'ě'=>'e', 'í'=>'i',
            'ň'=>'n', 'ó'=>'o', 'ř'=>'r', 'š'=>'s', 'ť'=>'t', 'ú'=>'u', 'ů'=>'u', 'ý'=>'y', 'ž'=>'z']);
        $value = preg_replace('/\p{M}+/u', '', $value) ?? $value;
        return preg_replace('/[\s-]+/u', '_', $value) ?? $value;
    }

    private static function column(array $columns, string $pattern, bool $required = false): ?int
    {
        $keys = array_keys(preg_grep($pattern, $columns));
        if (count($keys) > 1 || ($required && $keys === [])) throw self::formatError();
        return $keys[0] ?? null;
    }

    private static function amountCents(string $value, int $line): ?int
    {
        if ($value === '') return null;
        if (!preg_match('/^(\d{1,12})(?:[.,](\d{1,2}))?$/D', $value, $parts)) throw self::rowError($line);
        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    private static function validDate(string $value): bool
    {
        return preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function formatError(): OtherItemException
    {
        return new OtherItemException('loan_plan_csv_format',
            'Použijte CSV se středníkem a sloupci Úvěr nebo Smlouva, Splatnost, Měna a Jistina.', 422, 'source_document_id');
    }

    private static function rowError(int $line): OtherItemException
    {
        return new OtherItemException('loan_plan_csv_row', "Zkontrolujte údaje CSV v záznamu číslo {$line}.", 422,
            'source_document_id', ['line' => $line]);
    }
}
