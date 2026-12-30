<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

/**
 * Rozdělení dokladů do dílů sloučeného PDF. Dělí se mezi doklady; doklad, který se nevejde ani do
 * prázdného dílu, se rozdělí mezi soubory.
 */
final class DocumentMergePlan
{
    /** Rezerva na titulní strany s kontrolním seznamem. */
    private const COVER_PAGES = 20;

    /**
     * Soubor, který je sám nad stropem dílu, dostane vlastní díl.
     *
     * @param list<list<MergeSource>> $documents soubory každého dokladu
     * @return list<list<array{document:int, files:list<int>, continued:bool, last:bool}>> díly → části dokladů
     */
    public static function split(array $documents, DocumentMergeLimits $limits): array
    {
        $parts = [[]];
        $cost = 0;
        $pages = self::COVER_PAGES;
        $files = 0;
        $fits = static function (array $sources) use (&$cost, &$pages, &$files, $limits): bool {
            return $cost + array_sum(array_map(static fn (MergeSource $s): int => $s->cost, $sources)) <= $limits->partCost
                && $pages + 1 + array_sum(array_map(static fn (MergeSource $s): int => $s->pages + $s->textPages(), $sources)) <= $limits->partPages
                && $files + count(array_filter($sources, static fn (MergeSource $s): bool => $s->path !== null)) <= $limits->partFiles;
        };
        $open = static function () use (&$parts, &$cost, &$pages, &$files): void {
            $parts[] = [];
            $cost = 0;
            $pages = self::COVER_PAGES;
            $files = 0;
        };
        foreach ($documents as $index => $sources) {
            if ($parts[array_key_last($parts)] !== [] && !$fits($sources)) {
                $open();
            }
            $segment = ['document' => $index, 'files' => [], 'continued' => false, 'last' => false];
            $pages++;
            foreach ($sources as $n => $source) {
                // Oddělovací strana už je započtená, proto o stranu méně.
                $pages--;
                $fit = $fits([$source]);
                $pages++;
                if (!$fit && $segment['files'] !== []) {
                    $parts[array_key_last($parts)][] = $segment;
                    $open();
                    $segment = ['document' => $index, 'files' => [], 'continued' => true, 'last' => false];
                    $pages++;
                }
                $segment['files'][] = $n;
                $cost += $source->cost;
                $pages += $source->pages + $source->textPages();
                $files += $source->path !== null ? 1 : 0;
            }
            $segment['last'] = true;
            $parts[array_key_last($parts)][] = $segment;
        }
        return $parts;
    }
}
