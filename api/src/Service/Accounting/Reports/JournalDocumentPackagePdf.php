<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

use MyInvoice\Service\Pdf\DocumentMerge\DocumentMergeException;
use MyInvoice\Service\Pdf\DocumentMerge\DocumentMergeService;

/**
 * Sloučené PDF balíčku podkladů (#356): převede soupisku a soubory uložené do ZIPu na vstup
 * {@see DocumentMergeService}. Práva neřeší; co v ZIPu není, nedostane, ani jeho název.
 *
 * Stejný obsah (potvrzení platby společné pro víc dokladů) je v PDF jednou, u dalších dokladů je
 * odkaz na první výskyt. V ZIPu zůstává v každé složce, kam patří.
 */
final class JournalDocumentPackagePdf
{
    /** Soupiska a hlavičky ZIPu. */
    private const DISK_RESERVE = 16 * 1024 * 1024;

    /** @var \Closure(string):(float|false) */
    private readonly \Closure $freeSpace;

    /** @param ?\Closure(string):(float|false) $freeSpace volné místo ve složce; test ho nahrazuje */
    public function __construct(private readonly DocumentMergeService $merger, ?\Closure $freeSpace = null)
    {
        $this->freeSpace = $freeSpace ?? static fn (string $directory): float|false => function_exists('disk_free_space') ? @disk_free_space($directory) : false;
    }

    /**
     * @param array<string,mixed> $list soupiska včetně `package` (stavy řádků, úhrady a kontrolní seznam)
     * @param list<array<string,mixed>> $items
     * @param array<int, list<array{path:string, entry:string}>> $files index řádku → soubory v ZIPu
     * @param int $packageBytes velikost souborů v ZIPu bez PDF
     * @param int $maxBytes nejvyšší velikost balíčku i s PDF
     * @param \Closure():bool $alive
     * @return array{parts:list<array{path:string, name:string, pages:int, bytes:int}>, checklist:list<array{0:string,1:int,2:string}>}
     *         díly uklidí volající; `checklist` = řádky kontrolního seznamu soupisky o sloučeném PDF
     * @throws DocumentMergeException
     */
    public function build(array $list, array $items, array $files, string $directory, int $packageBytes, int $maxBytes, \Closure $alive): array
    {
        // PDF s kopiemi bude zhruba tak velké jako soubory balíčku; bez místa na obojí se ani nezačne skládat.
        if (!$this->fits($directory, 2 * $packageBytes)) {
            throw DocumentMergeException::noDiskSpace();
        }
        $documents = [];
        $first = [];
        foreach ($items as $n => $item) {
            $lines = self::lines($list['documents'][$n], $list['package']['rows'][$n]);
            $own = [];
            $repeated = [];
            foreach ($files[$n] ?? [] as $file) {
                if (!$alive()) {
                    throw DocumentMergeException::cancelled();
                }
                // Otisk skutečného souboru: evidence u převedených příloh vede otisk jejich předlohy.
                $content = @hash_file('sha256', $file['path']) ?: $file['path'];
                if (isset($first[$content])) {
                    $repeated[] = ['entry' => $file['entry'], 'first' => $first[$content]];
                    continue;
                }
                $first[$content] = $file['entry'];
                $own[] = $file;
            }
            $documents[] = [
                'folder' => $item['folder'],
                'title'  => trim($item['index'] . '. ' . $list['documents'][$n]['kind_label'] . ' ' . $item['our_no']),
                'lines'  => $lines,
                'files'  => $own,
                'repeated' => $repeated,
            ] + ($item['status'] === JournalDocumentPackageService::STATUS_SHARED || ($item['shared_in'] ?? []) !== [] ? ['empty' => 'Soubory k dokladu jsou v balíčku u jiného dokladu, viz Stav podkladu.'] : []);
        }
        $result = $this->merger->merge(self::cover($list), $documents, $directory, max(0, $maxBytes - $packageBytes), $alive);
        // ZIP se teprve uloží: při nedostatku místa ustoupí PDF, ne celý balíček.
        try {
            if (!$this->fits($directory, $packageBytes + array_sum(array_column($result['parts'], 'bytes')))) {
                throw DocumentMergeException::noDiskSpace();
            }
        } catch (\Throwable $e) {
            foreach ($result['parts'] as $part) {
                @unlink($part['path']);
            }
            throw $e;
        }
        $skipped = $changed = [];
        foreach ($result['files'] as $entry => $file) {
            if ($file['reason'] !== null) {
                $skipped[] = $entry;
            } elseif ($file['missing'] !== []) {
                $changed[] = $entry;
            }
        }
        return ['parts' => $result['parts'], 'checklist' => [
            ['Soubory, které nejsou ve sloučeném PDF (jsou jen ve složkách balíčku, důvod uvádí PDF)', count($skipped), JournalDocumentPackageService::cellList($skipped)],
            ['Soubory, jejichž kopie ve sloučeném PDF se od originálu liší (rozdíl uvádí PDF)', count($changed), JournalDocumentPackageService::cellList($changed)],
        ]];
    }

    private function fits(string $directory, int $bytes): bool
    {
        $free = ($this->freeSpace)($directory);
        return $free === false || $bytes + self::DISK_RESERVE < $free;
    }

    /**
     * @param array<string,mixed> $list
     * @return array{title:string, lines:list<array{0:string,1:string}>, checklist:list<array{0:string,1:int,2:string}>}
     */
    private static function cover(array $list): array
    {
        $entity = $list['entity'] ?? [];
        $filters = $list['filters'] ?? [];
        $funding = $list['funding'] ?? null;
        $lines = [['Firma', trim(($entity['name'] ?? '') . ', IČO: ' . ($entity['ico'] ?? ''), ', ')]];
        if ($funding !== null) {
            $lines[] = ['Zdroj', (string) $funding['title']];
            $lines[] = ['Evidence', (string) $funding['basis']];
            if (($funding['period_from'] ?? null) !== null) {
                $lines[] = ['Účetní období', self::period($funding['period_from'], $funding['period_to'] ?? null)];
            }
            $lines[] = ['Způsobilé náklady', self::period($funding['valid_from'] ?? null, $funding['valid_to'] ?? null)];
            $lines[] = ['Stav zdroje', (string) $funding['status']];
        } else {
            $lines[] = ['Období', self::period($filters['date_from'] ?? null, $filters['date_to'] ?? null)];
            $lines[] = ['Účty soupisky', ($filters['line_account_from'] ?? '') . ' až ' . ($filters['line_account_to'] ?? '')];
            if (!empty($filters['dimension'])) {
                $lines[] = ['Dimenze', $filters['dimension'] . (($filters['dimension_descendants'] ?? true) ? '' : ' (bez podřízených)')];
            }
            if (($filters['journal'] ?? []) !== []) {
                $lines[] = ['Další filtr Deníku', implode(' · ', (array) $filters['journal'])];
            }
        }
        $lines[] = ['Stav k', (string) ($entity['prepared_at'] ?? '')];
        if (!empty($entity['prepared_by'])) {
            $lines[] = ['Vytvořil', (string) $entity['prepared_by']];
        }
        $lines[] = ['Počet dokladů', (string) count($list['documents'])];
        $lines[] = ['K doložení celkem', self::amount((float) ($list['totals']['amount'] ?? 0)) . ' Kč'];
        if ((float) ($list['totals']['review'] ?? 0) !== 0.0) {
            $lines[] = ['Ke kontrole celkem', self::amount((float) $list['totals']['review']) . ' Kč'];
        }
        return ['title' => 'Podklady k vyúčtování', 'lines' => $lines, 'checklist' => $list['package']['checklist']];
    }

    /**
     * Údaje řádku soupisky na oddělovací straně; prázdné se vynechají.
     *
     * @param array<string,mixed> $document
     * @param array<string,mixed> $row
     * @return list<array{0:string,1:string}>
     */
    private static function lines(array $document, array $row): array
    {
        $total = $document['document_total'] ?? null;
        return array_values(array_filter([
            ['Číslo protistrany', (string) ($document['counterparty_no'] ?? '')],
            ['Protistrana', (string) ($document['partner_name'] ?? '')],
            ['Datum', self::date($document['date'] ?? null)],
            ['Popis', (string) ($document['description'] ?? '')],
            ['Celkem dokladu', $total === null ? '' : trim(self::amount((float) $total) . ' ' . ($document['document_currency'] ?? ''))],
            ['K doložení', self::amount((float) $document['amount']) . ' Kč'],
            ['Ke kontrole', (float) ($document['review_amount'] ?? 0) === 0.0 ? '' : self::amount((float) $document['review_amount']) . ' Kč'],
            ['Stav podkladu', (string) ($row['status'] ?? '')],
            ['Úhrada', (string) ($row['payment'] ?? '')],
            ['Doložení úhrady', (string) ($row['evidence'] ?? '')],
            ['K ověření', implode('; ', $document['checks'] ?? [])],
        ], static fn (array $line): bool => $line[1] !== ''));
    }

    private static function period(?string $from, ?string $to): string
    {
        return JournalSourceLabel::period(self::date($from), self::date($to));
    }

    private static function date(?string $date): string
    {
        return $date === null || $date === '' ? '' : (new \DateTimeImmutable($date))->format('j. n. Y');
    }

    private static function amount(float $amount): string
    {
        return number_format($amount, 2, ',', ' ');
    }
}
