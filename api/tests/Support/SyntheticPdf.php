<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

/** Malá syntetická PDF se zvolenou stavbou, kterou knihovny na generování nenabízejí. */
final class SyntheticPdf
{
    /**
     * Jedna strana na každý text. Objekty volajícího číslujte od 500.
     *
     * @param list<string> $texts
     * @param string $page další položky slovníku každé strany (např. `/Annots[500 0 R]`, `/Rotate 90`)
     * @param array<int,string> $objects další objekty
     * @param array{0:int,1:int} $size rozměr strany v bodech
     * @param ?SyntheticPdfEncryption $encryption zamčení souboru
     * @param list<int> $hybrid objekty dostupné jen přes komprimovanou část hybridní tabulky (/XRefStm)
     * @param bool $compressed PDF 1.5 s komprimovanou tabulkou odkazů a objekty v object streamu
     */
    public static function build(array $texts, string $page = '', array $objects = [], array $size = [595, 842], bool $compressed = false, string $catalog = '', ?string $contents = null, string $resources = '', ?SyntheticPdfEncryption $encryption = null, array $hybrid = []): string
    {
        $all = [1 => "<</Type/Catalog/Pages 2 0 R{$catalog}>>", 3 => '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>'];
        $kids = '';
        foreach ($texts as $i => $text) {
            $id = 10 + 2 * $i;
            $kids .= "{$id} 0 R ";
            $all[$id] = "<</Type/Page/Parent 2 0 R/MediaBox[0 0 {$size[0]} {$size[1]}]/Resources<</Font<</F 3 0 R>>{$resources}>>/Contents "
                . ($contents ?? ($id + 1) . ' 0 R') . "{$page}>>";
            $all[$id + 1] = self::stream("BT /F 12 Tf 40 40 Td ({$text}) Tj ET");
        }
        $all[2] = '<</Type/Pages/Kids[' . $kids . ']/Count ' . count($texts) . '>>';
        return self::assemble($objects + $all, $compressed, $encryption, $hybrid);
    }

    public static function stream(string $data, string $dictionary = ''): string
    {
        return "<<{$dictionary}/Length " . strlen($data) . ">>\nstream\n{$data}\nendstream";
    }

    /** @param array<int,string> $objects */
    private static function assemble(array $objects, bool $compressed, ?SyntheticPdfEncryption $encryption, array $hybrid): string
    {
        ksort($objects);
        $last = max(array_keys($objects));
        $packed = [];
        if ($compressed || $hybrid !== []) {
            $head = $body = '';
            foreach ($objects as $id => $object) {
                if ($hybrid === [] ? !str_contains($object, "stream\n") : in_array($id, $hybrid, true)) {
                    $packed[$id] = count($packed);
                    $head .= $id . ' ' . strlen($body) . ' ';
                    $body .= $object . "\n";
                }
            }
            $container = ++$last;
            $objects[$container] = self::stream((string) gzcompress($head . $body),
                '/Type/ObjStm/N ' . count($packed) . '/First ' . strlen($head) . '/Filter/FlateDecode');
        }
        $trailer = '/Root 1 0 R';
        if ($encryption !== null) {
            foreach ($objects as $id => $object) {
                $objects[$id] = $encryption->object($id, $object);
            }
            $objects[++$last] = $encryption->dictionary();
            $trailer .= '/ID[<' . bin2hex(SyntheticPdfEncryption::ID) . '><00>]/Encrypt ' . $last . ' 0 R';
        }
        $pdf = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $object) {
            if (!isset($packed[$id])) {
                $offsets[$id] = strlen($pdf);
                $pdf .= "{$id} 0 obj\n{$object}\nendobj\n";
            }
        }
        if ($hybrid !== []) {
            $rows = $index = '';
            foreach ($packed as $id => $position) {
                $index .= $id . ' 1 ';
                $rows .= pack('CNn', 2, $container, $position);
            }
            $trailer .= '/XRefStm ' . strlen($pdf);
            $pdf .= ($last + 1) . " 0 obj\n" . self::stream($rows, '/Type/XRef/Size ' . ($last + 2) . "/Index[{$index}]/Root 1 0 R/W[1 4 2]") . "\nendobj\n";
        }
        $start = strlen($pdf);
        if (!$compressed) {
            $pdf .= "xref\n0 " . ($last + 1) . "\n0000000000 65535 f \n";
            for ($id = 1; $id <= $last; $id++) {
                $pdf .= isset($offsets[$id]) ? sprintf("%010d 00000 n \n", $offsets[$id]) : "0000000000 65535 f \n";
            }
            return $pdf . 'trailer' . "\n<</Size " . ($last + 1) . "{$trailer}>>\nstartxref\n{$start}\n%%EOF\n";
        }
        $xref = $last + 1;
        $offsets[$xref] = $start;
        $rows = pack('CNn', 0, 0, 65535);
        for ($id = 1; $id <= $xref; $id++) {
            $rows .= match (true) {
                isset($packed[$id])  => pack('CNn', 2, $container, $packed[$id]),
                isset($offsets[$id]) => pack('CNn', 1, $offsets[$id], 0),
                default              => pack('CNn', 0, 0, 65535),
            };
        }
        $parameters = '';
        if ($encryption !== null) {
            // Zamčené soubory mají tabulku s prediktorem, jak ji zapisuje většina programů.
            $above = str_repeat("\0", 7);
            $predicted = '';
            foreach (str_split($rows, 7) as $row) {
                $predicted .= "\2";
                for ($i = 0; $i < 7; $i++) {
                    $predicted .= chr((ord($row[$i]) - ord($above[$i])) & 255);
                }
                $above = $row;
            }
            $rows = $predicted;
            $parameters = '/DecodeParms<</Predictor 12/Columns 7>>';
        }
        return $pdf . "{$xref} 0 obj\n" . self::stream((string) gzcompress($rows), '/Type/XRef/Size ' . ($xref + 1) . $trailer . '/W[1 4 2]/Filter/FlateDecode' . $parameters)
            . "\nendobj\nstartxref\n{$start}\n%%EOF\n";
    }
}
