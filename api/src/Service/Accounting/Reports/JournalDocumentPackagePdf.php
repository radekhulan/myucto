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

    public function __construct(private readonly DocumentMergeService $merger) {}

    /**
     * @param array<string,mixed> $list soupiska včetně `package` (stavy řádků, úhrady a kontrolní seznam)
     * @param list<array<string,mixed>> $items
     * @param array<int, list<array{path:string, entry:string, content:string}>> $files index řádku → soubory v ZIPu; `content` je u stejného obsahu stejné
     * @param \Closure():bool $alive
     * @return array{parts:list<array{path:string, name:string, pages:int, bytes:int}>, checklist:list<array{0:string,1:int,2:string}>}
     *         díly uklidí volající; `checklist` = řádky kontrolního seznamu soupisky o sloučeném PDF
     * @throws DocumentMergeException
     */
    public function build(array $list, array $items, array $files, string $directory, int $maxBytes, \Closure $alive): array
    {
        $documents = [];
        $first = [];
        foreach ($items as $n => $item) {
            $lines = self::lines($list['documents'][$n], $list['package']['rows'][$n]);
            $own = [];
            $elsewhere = 0;
            foreach ($files[$n] ?? [] as $file) {
                if (isset($first[$file['content']])) {
                    $lines[] = ['Soubor ' . self::inFolder($file['entry'], $item['folder']), 'je v tomto PDF už jednou, viz ' . $first[$file['content']]];
                    $elsewhere++;
                    continue;
                }
                $first[$file['content']] = $file['entry'];
                $own[] = ['path' => $file['path'], 'entry' => $file['entry']];
            }
            $documents[] = [
                'folder' => $item['folder'],
                'title'  => trim($item['index'] . '. ' . $list['documents'][$n]['kind_label'] . ' ' . $item['our_no']),
                'lines'  => $lines,
                'files'  => $own,
            ] + ($elsewhere > 0 || $item['status'] === JournalDocumentPackageService::STATUS_SHARED || array_intersect_key($item['shared_in'] ?? [], $first) !== [] ? ['empty' => 'Soubory k dokladu jsou v PDF u jiného dokladu, viz výše.'] : []);
        }
        $result = $this->merger->merge(self::cover($list), $documents, $directory, $maxBytes, $alive);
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

    /** Stačí místo na disku na ZIP s PDF? Při nedostatku se vynechá PDF, ne celý balíček. */
    public static function fitsDisk(int $packageBytes, float|false $free): bool
    {
        return $free === false || $packageBytes + self::DISK_RESERVE < $free;
    }

    private static function inFolder(string $entry, string $folder): string
    {
        return substr($entry, strlen($folder) + 1);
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
                $lines[] = ['Období', self::period($funding['period_from'], $funding['period_to'] ?? null)];
            }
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
