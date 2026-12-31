<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Pdf\DocumentMerge;

use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use MyInvoice\Service\Pdf\DocumentMerge\DocumentMergeException;
use MyInvoice\Service\Pdf\DocumentMerge\DocumentMergeLimits;
use MyInvoice\Service\Pdf\DocumentMerge\DocumentMergeService;
use MyInvoice\Service\Pdf\DocumentMerge\ImageStructure;
use MyInvoice\Service\Pdf\DocumentMerge\ImagickPdfWriter;
use MyInvoice\Service\Pdf\DocumentMerge\MergeSource;
use MyInvoice\Service\Pdf\DocumentMerge\MergeSourcePreparer;
use MyInvoice\Service\Pdf\DocumentMerge\PopplerPdfConverter;
use MyInvoice\Service\Pdf\DocumentMerge\TiffStructure;
use MyInvoice\Service\Pdf\MpdfFontConfig;
use MyInvoice\Tests\Support\SyntheticPdf;
use MyInvoice\Tests\Support\SyntheticPdfEncryption;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

final class DocumentMergeServiceTest extends TestCase
{
    private const MB = 1024 * 1024;
    private const NO_POPPLER = '/neexistuje/pdfunite';
    private const LOCKED = __DIR__ . '/../../../../Fixtures/pdf-encrypted/';
    private const METHODS = ['rc4-40', 'rc4-128', 'rc4-v4', 'aes-128', 'aes-256'];

    private string $in;
    private string $out;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/myucto-merge-' . bin2hex(random_bytes(6));
        $this->in = $base . '/in';
        $this->out = $base . '/out';
        mkdir($this->in, 0700, true);
        mkdir($this->out, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->in, $this->out] as $dir) {
            foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $file) {
                unlink($dir . '/' . $file);
            }
            rmdir($dir);
        }
        rmdir(dirname($this->in));
    }

    public function testPagesFollowTheChecklistDocumentByDocument(): void
    {
        $result = $this->merge([
            $this->document('0001-PF', ['faktura.pdf' => SyntheticPdf::build(['ALFA1', 'ALFA2']), 'uhrady/potvrzeni.pdf' => SyntheticPdf::build(['BETA'])]),
            ['folder' => '0002-FV', 'title' => 'Vydaná faktura', 'lines' => [['Stav podkladu', 'Vystavená v aplikaci']], 'files' => []],
            $this->document('0003-PF', ['faktura.pdf' => SyntheticPdf::build(['GAMA'])]),
        ]);

        self::assertSame(['podklady.pdf'], array_column($result['parts'], 'name'));
        $pages = $this->texts($result['parts'][0]['path']);
        self::assertSame($result['parts'][0]['pages'], count($pages));
        self::assertStringContainsString('Kontrolní seznam', $pages[0]);
        self::assertStringContainsString('2× Doklady bez originálu: 5, 7', $pages[0]);
        foreach (['0001-PF', 'ALFA1', 'ALFA2', 'BETA', 'Vystavená v aplikaci', '0003-PF', 'GAMA'] as $i => $expected) {
            self::assertStringContainsString($expected, $pages[$i + 1]);
        }
        self::assertSame(['reason' => null, 'signed' => false, 'missing' => [], 'part' => 1, 'from' => 3, 'to' => 4], $result['files']['0001-PF/faktura.pdf']);
        self::assertSame(5, $result['files']['0001-PF/uhrady/potvrzeni.pdf']['from']);
        self::assertSame(8, $result['files']['0003-PF/faktura.pdf']['from']);
        self::assertSame([basename($result['parts'][0]['path'])], $this->leftovers(), 'Zůstává jen hotový díl.');
    }

    /** Vzhled anotace: barevné plochy bez písem, aby výsledek nezávisel na písmech serveru. */
    private static function appearance(string $box = '0 0 80 20', string $extra = '', string $color = '1 0 0'): string
    {
        [$x, $y, $r, $t] = array_map(floatval(...), explode(' ', $box));
        [$w, $h] = [$r - $x, $t - $y];
        return SyntheticPdf::stream("{$color} rg {$x} {$y} {$w} {$h} re f 0 0 1 rg {$x} {$y} " . $w / 4 . ' ' . $h / 2 . ' re f',
            "/Type/XObject/Subtype/Form/BBox[{$box}]/Resources<<>>{$extra}");
    }

    /** @return iterable<string, array{0:array<int,string>, 1?:string, 2?:array{0:int,1:int}, 3?:bool, 4?:string}> */
    public static function drawnAnnotations(): iterable
    {
        $annotation = static fn (string $rest, string $flags = '/F 4'): string => '<</Type/Annot/Rect[100 300 260 360]' . $flags . $rest . '/AP<</N 600 0 R>>>>';
        $look = [600 => self::appearance()];
        yield 'vyplněné pole' => [[500 => $annotation('/Subtype/Widget/FT/Tx/T(a)/V(1200)')] + $look];
        yield 'razítko' => [[500 => $annotation('/Subtype/Stamp')] + $look];
        yield 'text' => [[500 => $annotation('/Subtype/FreeText/Contents(Schvaleno)')] + $look];
        yield 'podpis' => [[500 => $annotation('/Subtype/Widget/FT/Sig/V 501 0 R'), 501 => '<</Type/Sig>>'] + $look];
        yield 'posunutý BBox' => [[500 => $annotation('/Subtype/Stamp'), 600 => self::appearance('-30 50 10 90')]];
        yield 'otočení maticí' => [[500 => $annotation('/Subtype/Stamp'), 600 => self::appearance('10 20 90 40', '/Matrix[0 1 -1 0 35 -7]')]];
        yield 'zkosení maticí' => [[500 => $annotation('/Subtype/Stamp'), 600 => self::appearance('0 0 80 20', '/Matrix[1 0.3 0.5 1 5 5]')]];
        yield 'zaškrtnuté políčko' => [[500 => '<</Subtype/Widget/FT/Btn/AS/Ano/F 4/Rect[100 300 160 360]/AP<</N<</Ano 600 0 R/Off 601 0 R>>>>>>', 601 => self::appearance(color: '0 1 0')] + $look];
        yield 'nezaškrtnuté políčko' => [[500 => '<</Subtype/Widget/FT/Btn/AS/Off/F 4/Rect[100 300 160 360]/AP<</N<</Ano 600 0 R/Off 601 0 R>>>>>>', 601 => self::appearance(color: '0 1 0')] + $look];
        // Násobení barev: text pod zvýrazněním musí zůstat vidět.
        yield 'zvýraznění přes obsah' => [[500 => '<</Subtype/Highlight/F 4/Rect[90 290 300 380]/QuadPoints[90 380 300 380 90 290 300 290]/AP<</N 600 0 R>>>>',
            600 => SyntheticPdf::stream('/G gs 1 1 0 rg 0 0 80 20 re f', '/Type/XObject/Subtype/Form/BBox[0 0 80 20]/Resources<</ExtGState<</G<</BM/Multiply>>>>>>')]];
        foreach ([90, 180, 270] as $rotation) {
            yield "strana otočená o {$rotation}" => [[500 => $annotation('/Subtype/Stamp')] + $look, "/Rotate {$rotation}"];
            yield "neotáčená značka na straně {$rotation}" => [[500 => $annotation('/Subtype/Stamp', '/F 20')] + $look, "/Rotate {$rotation}"];
        }
        yield 'strana s posunutým počátkem' => [[500 => $annotation('/Subtype/Stamp')] + $look, '/CropBox[50 200 500 700]/Rotate 90'];
        yield 'strana na šířku' => [[500 => $annotation('/Subtype/Stamp')] + $look, '', [1191, 842]];
        $layer = '/OCProperties<</OCGs[700 0 R 701 0 R]/D<</OFF[701 0 R]>>>>';
        $layers = [700 => '<</Type/OCG/Name(a)>>', 701 => '<</Type/OCG/Name(b)>>'];
        yield 'zapnutá vrstva' => [[500 => $annotation('/Subtype/Stamp/OC 700 0 R')] + $look + $layers, '', [595, 842], false, $layer];
        yield 'skupina vrstev' => [[500 => $annotation('/Subtype/Stamp/OC<</Type/OCMD/OCGs[700 0 R 701 0 R]>>')] + $look + $layers, '', [595, 842], false, $layer];
        yield 'komprimované PDF' => [[500 => $annotation('/Subtype/Widget/FT/Tx/T(a)/V(1200)')] + $look, '', [595, 842], true];
    }

    /**
     * Vzor je vykreslení původního souboru Popplerem, který anotace umí.
     *
     * @param array<int,string> $objects
     * @param array{0:int,1:int} $size
     */
    #[DataProvider('drawnAnnotations')]
    public function testAnnotationsLookTheSameOnTheCopy(array $objects, string $page = '', array $size = [595, 842], bool $compressed = false, string $catalog = ''): void
    {
        $this->requirePoppler();
        $contents = SyntheticPdf::stream('0 0 0 rg 150 310 20 120 re f 0.5 0.5 0.5 rg 60 220 30 30 re f');
        $pdf = SyntheticPdf::build([''], $page . '/Annots[500 0 R]', $objects + [800 => $contents], $size, $compressed, $catalog, contents: '800 0 R');
        $result = $this->merge([$this->document('0001-X', ['a.pdf' => $pdf])], poppler: null);
        self::assertNull($result['files']['0001-X/a.pdf']['reason']);
        self::assertSame([], $result['files']['0001-X/a.pdf']['missing']);
        $this->assertSamePicture($this->in . '/0001-X-a.pdf', 1, $result['parts'][0]['path'], 3);

        // Kontrola vzoru: bez anotace strana vypadá jinak.
        file_put_contents($this->in . '/bez.pdf', SyntheticPdf::build([''], $page, [800 => $contents], $size, contents: '800 0 R'));
        self::assertGreaterThan(20, $this->difference($this->in . '/0001-X-a.pdf', 1, $this->in . '/bez.pdf', 1));
    }

    public function testStampInHiddenLayerStaysHidden(): void
    {
        $this->requirePoppler();
        $objects = [500 => '<</Subtype/Stamp/F 4/Rect[100 300 260 360]/OC 700 0 R/AP<</N 600 0 R>>>>', 600 => self::appearance(), 700 => '<</Type/OCG/Name(a)>>',
            800 => SyntheticPdf::stream('0 0 0 rg 150 310 20 120 re f')];
        $pdf = SyntheticPdf::build([''], '/Annots[500 0 R]', $objects, catalog: '/OCProperties<</OCGs[700 0 R]/D<</OFF[700 0 R]>>>>', contents: '800 0 R');
        $result = $this->merge([$this->document('0001-X', ['a.pdf' => $pdf])]);
        self::assertSame([], $result['files']['0001-X/a.pdf']['missing']);
        $this->assertSamePicture($this->in . '/0001-X-a.pdf', 1, $result['parts'][0]['path'], 3);
    }

    /** @return iterable<string, array{0:array<int,string>, 1:?string, 2?:?string, 3?:string}> */
    public static function describedAnnotations(): iterable
    {
        $widget = static fn (string $rest, string $flags = '/F 4'): string => '<</Type/Annot/Subtype/Widget/Rect[10 10 90 30]' . $flags . $rest . '>>';
        $markup = static fn (string $rest, string $flags = '/F 4'): string => '<</Type/Annot/Rect[10 10 90 30]' . $flags . $rest . '>>';
        $look = [600 => self::appearance()];
        yield 'pole bez vzhledu' => [[500 => $widget('/FT/Tx/T(castka)/V(1200)')], 'strana 1, pole „castka“: 1200'];
        yield 'text UTF-16' => [[500 => $widget('/FT/Tx/T(a)/V<FEFF017D006C0075016500FD>')], 'pole „a“: Žluťý'];
        yield 'text PDFDocEncoding' => [[500 => $widget("/FT/Tx/T(a)/V(\x9Dek \x9Eab)")], 'pole „a“: šek žab'];
        yield 'hodnota a název zděděné z rodiče' => [[500 => $widget('/T(b)/Parent 501 0 R'), 501 => '<</FT/Tx/T(a)/V(1200)/Kids[500 0 R]>>'], 'pole „a.b“: 1200'];
        yield 'výběr více hodnot' => [[500 => $widget('/FT/Ch/T(a)/V[(jedna)(dva)]')], 'pole „a“: jedna, dva'];
        yield 'zaškrtnuté políčko bez vzhledu' => [[500 => $widget('/FT/Btn/T(a)/AS/Ano')], 'pole „a“: zaškrtnuto (Ano)'];
        yield 'vzhled k překreslení' => [[500 => $widget('/FT/Tx/T(a)/V(1200)/AP<</N 600 0 R>>')] + $look, 'pole „a“: 1200', null, '/AcroForm<</NeedAppearances true>>'];
        yield 'vzhled bez písem' => [[500 => $widget('/FT/Tx/T(a)/V(1200)/AP<</N 600 0 R>>'), 600 => SyntheticPdf::stream('', '/Subtype/Form/BBox[0 0 9 9]')], 'pole „a“: 1200'];
        yield 'netisknutelné vyplněné pole' => [[500 => $widget('/FT/Tx/T(a)/V(1200)/AP<</N 600 0 R>>', '')] + $look, 'pole „a“: 1200 (v originálu není na tisku vidět)'];
        yield 'pole skryté na obrazovce' => [[500 => $widget('/FT/Tx/T(a)/V(1200)/AP<</N 600 0 R>>', '/F 36')] + $look, 'pole „a“: 1200 (v originálu není na obrazovce vidět)'];
        yield 'vzhled s chybějícím písmem' => [[500 => $widget('/FT/Tx/T(a)/V(1200)/AP<</N 600 0 R>>'), 600 => SyntheticPdf::stream('BT /Helv 9 Tf (1200) Tj ET', '/Subtype/Form/BBox[0 0 9 9]/Resources<</Font<<>>>>')], 'pole „a“: 1200'];
        yield 'políčko s chybějícím písmem' => [[500 => $widget('/FT/Btn/T(a)/AS/Ano/AP<</N<</Ano 600 0 R>>>>'), 600 => SyntheticPdf::stream('BT /ZaDb 9 Tf (4) Tj ET', '/Subtype/Form/BBox[0 0 9 9]')], 'pole „a“: zaškrtnuto (Ano)'];
        yield 'nakreslené políčko' => [[500 => $widget('/FT/Btn/T(a)/AS/Ano/AP<</N<</Ano 600 0 R>>>>')] + $look, null];
        yield 'komentář u zvýraznění' => [[500 => $markup('/Subtype/Highlight/Contents(neuznat 500)/AP<</N 600 0 R>>')] + $look, 'zvýraznění: neuznat 500'];
        yield 'podpis, který nejde nakreslit' => [[500 => $widget('/FT/Sig/T(a)/V 501 0 R/AP<</N 502 0 R>>'), 501 => '<</Type/Sig>>', 502 => '<<>>'], null, 'viditelný podpis'];
        yield 'netisknutelný podpis' => [[500 => $widget('/FT/Sig/T(a)/V 501 0 R/AP<</N 600 0 R>>', ''), 501 => '<</Type/Sig>>'] + $look, null, 'viditelný podpis (v originálu není na tisku vidět)'];
        yield 'netisknutelné tlačítko' => [[500 => $widget('/FT/Btn/Ff 65536/T(a)/AP<</N 600 0 R>>', '')] + $look, 'tlačítko (v originálu není na tisku vidět)'];
        yield 'hodnota jako proud' => [[500 => $widget('/FT/Tx/T(a)/V 501 0 R'), 501 => SyntheticPdf::stream('1200')], 'pole „a“: 1200'];
        yield 'vypnutá vrstva obsahu' => [[501 => '<</Type/OCG/Name(a)>>'], null, 'obsah vypnuté vrstvy', '/OCProperties<</OCGs[501 0 R]/D<</OFF[501 0 R]>>>>', '/Properties<</M 501 0 R>>'];
        yield 'zapnutá vrstva obsahu' => [[501 => '<</Type/OCG/Name(a)>>'], null, null, '/OCProperties<</OCGs[501 0 R]/D<</BaseState/OFF/ON[501 0 R]>>>>', '/Properties<</M 501 0 R>>'];
        yield 'heslo' => [[500 => $widget('/FT/Tx/T(a)/V(tajne)/Ff 8192')], 'pole „a“: (heslo se nevypisuje)'];
        yield 'poznámka se značkou' => [[500 => $markup('/Subtype/Text/Contents(Overit)/AP<</N 600 0 R>>')] + $look, 'poznámka: Overit'];
        yield 'text bez vzhledu' => [[500 => $markup('/Subtype/FreeText/Contents(Schvaleno)')], 'text: Schvaleno'];
        yield 'zvýraznění bez vzhledu' => [[500 => $markup('/Subtype/Highlight')], null, 'strana 1, zvýraznění'];
        yield 'razítko s nečitelným vzhledem' => [[500 => $markup('/Subtype/Stamp/AP<</N 501 0 R>>'), 501 => '[1 2]'], null, 'strana 1, razítko'];
        yield 'netisknutelné razítko' => [[500 => $markup('/Subtype/Stamp/AP<</N 600 0 R>>', '')] + $look, null, 'razítko (v originálu není na tisku vidět)'];
        yield 'přiložený soubor' => [[500 => $markup('/Subtype/FileAttachment/AP<</N 600 0 R>>')] + $look, null, 'přiložený soubor'];
        yield 'nečitelná anotace' => [[500 => '[1 2]'], null, 'anotace, kterou nejde přečíst'];
        yield 'dynamický formulář XFA' => [[501 => '1'], null, 'XFA', '/NeedsRendering true'];
        // Na straně nic neukazují, proto se o nich nepíše.
        yield 'odkaz' => [[500 => $markup('/Subtype/Link/A<</S/URI/URI(https://example.invalid)>>')], null];
        yield 'vyskakovací okno' => [[500 => $markup('/Subtype/Popup/Contents(x)')], null];
        yield 'prázdné pole' => [[500 => $widget('/FT/Tx/T(a)/V<FEFF>')], null];
        yield 'pole bez hodnoty' => [[500 => $widget('/FT/Tx/T(a)')], null];
        yield 'nezaškrtnuté políčko' => [[500 => $widget('/FT/Btn/T(a)/AS/Off')], null];
        yield 'tlačítko' => [[500 => $widget('/FT/Btn/T(a)/Ff 65536', '')], null];
        yield 'skryté vyplněné pole' => [[500 => $widget('/FT/Tx/T(a)/V(1)', '/F 2')], null];
        yield 'nepodepsané pole podpisu' => [[500 => $widget('/FT/Sig/T(a)')], null];
        yield 'smazaná anotace' => [[501 => '1'], null];
    }

    /** @param array<int,string> $objects */
    #[DataProvider('describedAnnotations')]
    public function testWhatCannotBeDrawnIsDescribed(array $objects, ?string $value, ?string $missing = null, string $catalog = '', string $resources = ''): void
    {
        foreach ([false, true] as $compressed) {
            $this->assertDescribed(SyntheticPdf::build(['OBSAH'], '/Annots[500 0 R]', $objects, compressed: $compressed, catalog: $catalog, resources: $resources), $value, $missing);
        }
    }

    private function assertDescribed(string $pdf, ?string $value, ?string $missing): void
    {
        $result = $this->merge([$this->document('0001-X', ['a.pdf' => $pdf])]);
        self::assertNull($result['files']['0001-X/a.pdf']['reason']);
        $pages = $this->texts($result['parts'][0]['path']);
        self::assertStringContainsString('OBSAH', $pages[2], 'Strana se kopíruje vždy.');
        if ($value !== null) {
            self::assertStringContainsString($value, $pages[1]);
        } else {
            self::assertStringNotContainsString('Údaje z polí', $pages[1]);
        }
        if ($missing !== null) {
            self::assertStringContainsString('Na kopii chybí nebo je jinak: ', $pages[1]);
            self::assertStringContainsString($missing, $pages[1]);
            self::assertStringContainsString('1× Soubory, jejichž kopie se od originálu liší', $pages[0]);
            self::assertStringContainsString($missing, implode(' ', $result['files']['0001-X/a.pdf']['missing']));
        } else {
            self::assertStringNotContainsString('Na kopii chybí', $pages[1]);
            self::assertSame([], $result['files']['0001-X/a.pdf']['missing']);
        }
    }

    public function testAnnotationsStayWithTheirPages(): void
    {
        $this->requirePoppler();
        $objects = [500 => '<</Subtype/Stamp/F 4/Rect[100 300 260 360]/AP<</N 600 0 R>>>>', 600 => self::appearance()];
        // Anotace jen na druhé straně; před hlavičkou PDF jsou cizí bajty.
        $pdf = SyntheticPdf::build(['PRVNI', 'DRUHA', 'TRETI'], objects: [12 => '<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]/Resources<</Font<</F 3 0 R>>>>/Contents 13 0 R/Annots[500 0 R]>>'] + $objects);
        foreach (['', "\n\n"] as $i => $junk) {
            $result = $this->merge([$this->document("000{$i}-X", ['a.pdf' => $junk . $pdf, 'b.pdf' => SyntheticPdf::build(['DALSI'])])]);
            $pages = $this->texts($result['parts'][0]['path']);
            self::assertCount(6, $pages);
            foreach (['PRVNI', 'DRUHA', 'TRETI', 'DALSI'] as $n => $text) {
                self::assertStringContainsString($text, $pages[$n + 2]);
            }
            foreach ([1, 2, 3] as $n) {
                $this->assertSamePicture($this->in . "/000{$i}-X-a.pdf", $n, $result['parts'][0]['path'], $n + 2);
            }
        }
    }

    /** @return iterable<string, array{0:string, 1:bool}> */
    public static function locked(): iterable
    {
        foreach (self::METHODS as $method) {
            yield $method => [$method, false];
            yield $method . ', komprimované' => [$method, true];
        }
    }

    /** Zamčené PDF, které se otevře bez hesla. Vzor vykreslil Poppler ze zamčeného originálu. */
    #[DataProvider('locked')]
    public function testPdfOpenWithoutPasswordIsCopied(string $method, bool $compressed): void
    {
        $this->requirePoppler();
        $objects = [
            500 => '<</Type/Annot/Subtype/Widget/FT/Tx/F 4/T(razeni)/V(A7)/Rect[100 300 260 360]/AP<</N 600 0 R>>>>',
            501 => '<</Type/Annot/Subtype/Widget/FT/Tx/F 4/T(castka)/V(1200)/Rect[10 10 90 30]>>',
            502 => '<</Type/Annot/Subtype/Widget/FT/Tx/F 4/T<FEFF010D>/V<FEFF017D006C0075>/Rect[10 10 90 30]>>',
            // Vlastní šifrování přílohy a metadat na kopii stran nemá vliv.
            503 => '<</Type/Metadata/Filter/Crypt/Length 3>>' . "\nstream\nxyz\nendstream",
            600 => self::appearance(),
        ];
        $pdf = SyntheticPdf::build(['OBSAH', 'DRUHA'], '/Annots[500 0 R 501 0 R 502 0 R]/Metadata 503 0 R', $objects, compressed: $compressed, encryption: new SyntheticPdfEncryption($method));
        self::assertStringNotContainsString('OBSAH', $pdf);
        $result = $this->merge([$this->document('0001-X', ['a.pdf' => $pdf])]);
        self::assertNull($result['files']['0001-X/a.pdf']['reason']);
        self::assertSame([], $result['files']['0001-X/a.pdf']['missing']);
        $original = $this->in . '/0001-X-a.pdf';
        self::assertSame(md5($pdf), md5_file($original), 'Originál se nesmí změnit.');
        file_put_contents($this->in . '/bila.pdf', SyntheticPdf::build(['']));
        self::assertGreaterThan(20, $this->difference($original, 1, $this->in . '/bila.pdf', 1), 'Vzor není prázdný.');
        $pages = $this->texts($result['parts'][0]['path']);
        self::assertCount(4, $pages);
        self::assertStringContainsString('pole „castka“: 1200', $pages[1]);
        self::assertStringContainsString('pole „č“: Žlu', $pages[1]);
        foreach (['OBSAH', 'DRUHA'] as $i => $text) {
            self::assertStringContainsString($text, $pages[$i + 2]);
            $this->assertSamePicture($original, $i + 1, $result['parts'][0]['path'], $i + 3);
        }
        // Se zrušenou úlohou nezůstane ani dešifrovaná kopie.
        $before = $this->leftovers();
        for ($stop = 1; $stop <= 12; $stop++) {
            $calls = 0;
            try {
                $this->merge([$this->document('0002-X', ['a.pdf' => $pdf])], alive: static function () use (&$calls, $stop): bool { return ++$calls < $stop; });
                self::fail('Zrušení se neprojevilo.');
            } catch (DocumentMergeException $e) {
                self::assertSame(DocumentMergeException::CANCELLED, $e->reason);
            }
            self::assertSame($before, $this->leftovers());
        }
    }

    public function testLockedFilesFromOtherPrograms(): void
    {
        $this->requirePoppler();
        foreach (['aes128', 'aes256-r5', 'aes256-r6'] as $i => $name) {
            $result = $this->merge([$this->document("000{$i}-X", ['a.pdf' => (string) file_get_contents(self::LOCKED . $name . '.pdf')])]);
            self::assertSame([null, []], [$result['files']["000{$i}-X/a.pdf"]['reason'], $result['files']["000{$i}-X/a.pdf"]['missing']], $name);
            $this->assertSamePicture($this->in . "/000{$i}-X-a.pdf", 1, $result['parts'][0]['path'], 3);
        }
    }

    public function testUnlockingHasTimeLimit(): void
    {
        $pdf = SyntheticPdf::build(['X'], encryption: new SyntheticPdfEncryption('rc4-128'));
        self::assertNull($this->single('a.pdf', $pdf)['reason']);
        self::assertSame(MergeSource::TOO_LARGE, $this->single('b.pdf', $pdf, new DocumentMergeLimits(convertFileSeconds: 0.0))['reason']);
        self::assertSame(MergeSource::TOO_LARGE, $this->single('c.pdf', $pdf, new DocumentMergeLimits(convertTotalSeconds: 0.0))['reason']);
    }

    public function testLockedSignedPdfKeepsTheNotice(): void
    {
        $objects = [500 => '<</Subtype/Widget/Rect[100 300 260 360]/F 4/FT/Sig/V 501 0 R/AP<</N 600 0 R>>>>',
            501 => '<</Type/Sig/ByteRange [0 10 20 30]/Contents<00>>>', 600 => self::appearance()];
        $result = $this->merge([$this->document('0001-X', ['a.pdf' => SyntheticPdf::build(['OBSAH'], '/Annots[500 0 R]', $objects, encryption: new SyntheticPdfEncryption('aes-128'))])]);
        self::assertSame([null, true], [$result['files']['0001-X/a.pdf']['reason'], $result['files']['0001-X/a.pdf']['signed']]);
        $pages = $this->texts($result['parts'][0]['path']);
        self::assertStringContainsString('platný podpis má jen originál', $pages[1]);
        self::assertStringContainsString('OBSAH', $pages[2]);
        self::assertStringContainsString('Platný elektronický podpis má jen originál', $pages[2]);
    }

    public function testPlaceholderNamesTheReason(): void
    {
        $result = $this->merge([$this->document('0001-PF', ['zprava.xml' => '<?xml version="1.0"?><Invoice/>'])]);
        $pages = $this->texts($result['parts'][0]['path']);
        self::assertCount(3, $pages);
        self::assertStringContainsString('1× Soubory, které nejsou ve sloučeném PDF', $pages[0]);
        self::assertStringContainsString('nevloženo', $pages[1]);
        self::assertStringContainsString('0001-PF/zprava.xml', $pages[2]);
        self::assertStringContainsString('soubor není PDF', $pages[2]);
        self::assertStringContainsString('Originál najdete v balíčku ZIP ve složce 0001-PF pod názvem zprava.xml', (string) preg_replace('/\s+/', ' ', $pages[2]));
    }

    public function testSignedPdfIsCopiedWithNoticeAboveThePage(): void
    {
        $signature = [500 => '<</Subtype/Widget/Rect[1 1 90 30]/F 4/FT/Sig/V 501 0 R>>', 501 => '<</Type/Sig/ByteRange [0 10 20 30]/Contents<00>>>',
            502 => '<</Subtype/Widget/Rect[1 1 90 30]/F 4/FT/Tx/T(castka)/V(1200)>>'];
        $result = $this->merge([$this->document('0001-PF', ['podepsana.pdf' => SyntheticPdf::build(['OBSAH'], '/Annots[500 0 R 502 0 R]', $signature)])]);
        self::assertTrue($result['files']['0001-PF/podepsana.pdf']['signed']);
        $pages = $this->texts($result['parts'][0]['path']);
        self::assertStringContainsString('platný podpis má jen originál', $pages[1]);
        self::assertStringContainsString('pole „castka“: 1200', $pages[1]);
        self::assertStringContainsString('OBSAH', $pages[2]);
        self::assertStringContainsString('Platný elektronický podpis má jen originál', $pages[2]);
        self::assertSame([210, 303], $this->sizes($result['parts'][0]['path'])[2]);
    }

    public function testPageContentIsCopiedWhateverItsSize(): void
    {
        $half = str_repeat(' ', 17 * self::MB);
        $mark = SyntheticPdf::stream((string) gzcompress('1 0 0 rg 100 300 200 200 re f'), '/Filter/FlateDecode');
        $big = SyntheticPdf::stream((string) gzcompress($half), '/Filter/FlateDecode');
        // Víc proudů nad 32 MB by FPDI bez hlášení vynechalo.
        $pdf = SyntheticPdf::build([''], objects: [500 => $big, 501 => $mark], contents: '[500 0 R 500 0 R 501 0 R]');
        $huge = SyntheticPdf::build([''], objects: [500 => SyntheticPdf::stream((string) gzcompress($half . $half . '0 1 0 rg 20 20 60 60 re f'), '/Filter/FlateDecode'), 501 => $mark],
            contents: '[500 0 R 501 0 R]');
        $result = $this->merge([$this->document('0001-X', ['a.pdf' => $pdf, 'b.pdf' => $huge])]);
        self::assertSame([[], []], array_column($result['files'], 'missing'));
        $this->requirePoppler();
        foreach (['a.pdf' => 3, 'b.pdf' => 4] as $name => $page) {
            $this->assertSamePicture($this->in . '/0001-X-' . $name, 1, $result['parts'][0]['path'], $page);
        }
    }

    /** @return iterable<string, array{0:string}> */
    public static function harmlessParameters(): iterable
    {
        foreach (['<<>>', '[null]', '<</Predictor 1>>'] as $parameters) {
            yield $parameters => [$parameters];
        }
    }

    #[DataProvider('harmlessParameters')]
    public function testHarmlessCompressionParameters(string $parameters): void
    {
        $content = SyntheticPdf::stream((string) gzcompress('BT /F 12 Tf 40 40 Td (OBSAH) Tj ET'), '/Filter/FlateDecode/DecodeParms' . $parameters);
        $file = $this->single('a.pdf', SyntheticPdf::build([''], objects: [500 => $content], contents: '500 0 R'));
        self::assertSame([null, []], [$file['reason'], $file['missing']]);
    }

    /** Rozbalený obsah nemá strop daný velikostí souboru: zrušení musí zabrat a práce skončit. */
    public function testDecompressionBombIsStopped(): void
    {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        $data = '';
        for ($i = 0; $i < 200; $i++) {
            $data .= deflate_add($deflate, str_repeat(' ', self::MB), ZLIB_NO_FLUSH);
        }
        $stream = SyntheticPdf::stream($data . deflate_add($deflate, '', ZLIB_FINISH), '/Filter/FlateDecode');

        // Společný obsah mnoha stran se rozbalí jen jednou. Ověření navíc proti stejnému PDF s krátkým obsahem patří rozbalování.
        $calls = [];
        foreach (['krátký' => SyntheticPdf::stream(' '), 'velký' => $stream] as $name => $contents) {
            $calls[$name] = 0;
            $result = $this->merge([$this->document('0001-X', ['a.pdf' => SyntheticPdf::build(array_fill(0, 40, ''), objects: [500 => $contents], contents: '500 0 R')])],
                alive: static function () use (&$calls, $name): bool { $calls[$name]++; return true; });
            self::assertNull($result['files']['0001-X/a.pdf']['reason']);
            $this->clean($result);
        }
        // Kolikrát se zrušení ověří, závisí i na velikosti dávek knihovny zlib; bez ověřování při rozbalování je rozdíl nulový.
        self::assertGreaterThanOrEqual($calls['krátký'] + 5, $calls['velký'], 'Během rozbalování jde úlohu zrušit.');
        self::assertLessThan(150, $calls['velký']);

        $six = SyntheticPdf::build([''], objects: array_fill(500, 6, $stream), contents: '[500 0 R 501 0 R 502 0 R 503 0 R 504 0 R 505 0 R]');
        self::assertSame(MergeSource::TOO_LARGE, $this->single('b.pdf', $six)['reason']);
    }

    /** @return iterable<string, array{0:\Closure():string, 1:?string}> */
    public static function memoryTraps(): iterable
    {
        $field = static fn (int $i): string => "<</Type/Annot/Subtype/Widget/F 4/Rect[10 10 90 30]/FT/Tx/T(a{$i})/V 499 0 R>>";
        yield 'dlouhá hodnota pole' => [static fn (): string => SyntheticPdf::build(['X'], '/Annots[500 0 R]',
            [499 => SyntheticPdf::stream((string) gzcompress(str_repeat('A', 20 * self::MB)), '/Filter/FlateDecode'), 500 => $field(1)]), null];
        yield 'mnoho polí s dlouhou hodnotou' => [static fn (): string => SyntheticPdf::build(['X'], '/Annots[' . implode(' 0 R ', range(500, 1099)) . ' 0 R]',
            [499 => SyntheticPdf::stream((string) gzcompress(str_repeat('A', self::MB / 2)), '/Filter/FlateDecode')] + array_combine(range(500, 1099), array_map($field, range(500, 1099)))), null];
        $noise = static fn (): string => SyntheticPdf::stream('%' . strtr(random_bytes(4 * self::MB), "\r\n", '  '));
        yield 'společný obsah stran' => [static fn (): string => SyntheticPdf::build(array_fill(0, 60, ''), objects: [500 => $noise()], contents: '500 0 R'), MergeSource::TOO_LARGE];
        yield 'společný obsah stran z víc proudů' => [static fn (): string => SyntheticPdf::build(array_fill(0, 60, ''), objects: [500 => $noise(), 501 => SyntheticPdf::stream(' ')], contents: '[500 0 R 501 0 R]'), MergeSource::TOO_LARGE];
        yield 'PNG z prázdných částí' => [static fn (): string => "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 9000, 9000) . "\x08\x02\0\0\0" . pack('N', 0)
            . str_repeat(pack('N', 0) . 'IDAT' . pack('N', 0), 800_000) . pack('N', 0) . 'IEND' . pack('N', 0), MergeSource::TOO_LARGE];
        yield 'otočená fotka s velkým souborem' => [static function (): string {
            $image = imagecreate(2000, 1700);
            imagecolorallocate($image, 255, 255, 255);
            ob_start();
            imagejpeg($image);
            $exif = "Exif\0\0MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, 6, 0) . pack('N', 0);
            return substr_replace((string) ob_get_clean(), "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif, 2, 0) . random_bytes(42 * self::MB);
        }, null];
        $wrap = static fn (string $stream): string => "%PDF-1.5\n1 0 obj\n{$stream}\nendobj\nstartxref\n9\n%%EOF";
        yield 'tabulka s miliony řádků' => [static fn (): string => $wrap(SyntheticPdf::stream((string) gzcompress(str_repeat("\1", 30 * self::MB)),
            '/Type/XRef/Root 1 0 R/Size ' . 30 * self::MB . '/W[0 1 0]/Filter/FlateDecode')), MergeSource::TOO_LARGE];
        yield 'object stream s dlouhou hlavičkou' => [static fn (): string => self::packed(str_repeat('1 0 2 0 ', 3 * self::MB)), MergeSource::TOO_LARGE];
        yield 'velké object streamy' => [static fn (): string => self::packed(str_repeat(' ', 60 * self::MB)), MergeSource::TOO_LARGE];
        $many = implode(' ', array_fill(0, 9000, '500 0 R'));
        yield 'totéž razítko na všech stranách' => [static fn (): string => SyntheticPdf::build(array_fill(0, 100, 'X'), '/Annots 499 0 R',
            [499 => "[{$many}]", 500 => '<</Subtype/Stamp/F 4/Rect[100 300 260 360]/AP<</N 600 0 R>>>>', 600 => self::appearance()]), MergeSource::TOO_LARGE];
        $body = "%PDF-1.4\n1 0 obj\n<</Type/Catalog/Pages 2 0 R>>\nendobj\n";
        $rows = static fn (string $row): string => $body . "xref\n0 1500000\n" . str_repeat($row, 1_500_000) . "trailer\n<</Root 1 0 R/Size 1500000>>\nstartxref\n" . strlen($body) . "\n%%EOF";
        yield 'klasická tabulka' => [static fn (): string => $rows("0000000009 00000 n \n"), MergeSource::TOO_LARGE];
        yield 'klasická tabulka s krátkými řádky' => [static fn (): string => $rows("9 0 n\n"), MergeSource::TOO_LARGE];
        foreach (['Length' => '', 'Filter' => '/Length 20'] as $key => $rest) {
            yield 'object stream s údajem ' . $key . ' v sobě samém' => [static function () use ($key, $rest): string {
                $pdf = "%PDF-1.5\n";
                $at = strlen($pdf);
                $pdf .= "5 0 obj\n<</Type/ObjStm/N 1/First 4/{$key} 7 0 R{$rest}>>stream\n7 0 20              \nendstream\nendobj\n";
                $xref = strlen($pdf);
                return $pdf . "6 0 obj\n" . SyntheticPdf::stream(pack('CNn', 2, 5, 0) . pack('CNn', 1, $at, 0) . pack('CNn', 2, 5, 0),
                    '/Type/XRef/Size 8/Index[1 1 5 1 7 1]/Root 1 0 R/W[1 4 2]') . "\nendobj\nstartxref\n{$xref}\n%%EOF";
            }, MergeSource::DAMAGED];
        }
        yield 'jména polí se zacykleným rodičem' => [static fn (): string => SyntheticPdf::build(['X'], '/Annots[' . implode(' 0 R ', range(500, 999)) . ' 0 R]',
            [499 => '<</Parent 499 0 R/T(' . str_repeat("\x80", 8000) . ')>>']
                + array_fill(500, 500, '<</Type/Annot/Subtype/Widget/F 4/Rect[10 10 90 30]/FT/Tx/Ff 0/V(' . str_repeat("\x80", 8000) . ')/Parent 499 0 R>>')), null];
        yield 'komentáře' => [static fn (): string => SyntheticPdf::build(['X'], '', [500 => '<</A ' . str_repeat("%\n", 2 * self::MB) . '1>>'], resources: '/G 500 0 R'), MergeSource::TOO_LARGE];
    }

    /** PDF 1.5, jehož object stream má v hlavičce daný text. */
    private static function packed(string $head): string
    {
        $pdf = "%PDF-1.5\n";
        $at = strlen($pdf);
        $pdf .= "5 0 obj\n" . SyntheticPdf::stream((string) gzcompress($head . '<</Type/Catalog>>'), '/Type/ObjStm/N 1/First ' . strlen($head) . '/Filter/FlateDecode') . "\nendobj\n";
        $xref = strlen($pdf);
        return $pdf . "6 0 obj\n" . SyntheticPdf::stream(pack('CNn', 2, 5, 0) . pack('CNn', 1, $at, 0), '/Type/XRef/Size 7/Index[1 1 5 1]/Root 1 0 R/W[1 4 2]') . "\nendobj\nstartxref\n{$xref}\n%%EOF";
    }

    /** Vyčerpání paměti nejde zachytit, proto se zkouší v samostatném procesu s malým limitem. */
    #[DataProvider('memoryTraps')]
    public function testMemoryIsNotExhausted(\Closure $bytes, ?string $reason): void
    {
        file_put_contents($this->in . '/vstup', $bytes());
        $code = 'require $argv[1]; $s = new ' . DocumentMergeService::class . '(new ' . MergeSourcePreparer::class . '(new ' . PopplerPdfConverter::class . '(' . var_export(self::NO_POPPLER, true) . '), new '
            . ImagickPdfWriter::class . '())); $r = $s->merge(["title" => "T"], [["folder" => "D", "title" => "D", "files" => [["path" => $argv[2] . "/vstup", "entry" => "D/a"]]]], $argv[3], PHP_INT_MAX, fn () => true);'
            . ' echo json_encode($r["files"]["D/a"]["reason"]);';
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=160M', '-d', 'display_errors=1', '-r', $code, '--', dirname(__DIR__, 5) . '/vendor/autoload.php', $this->in, $this->out],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $output = trim((string) stream_get_contents($pipes[1]));
        proc_close($process);
        self::assertSame(json_encode($reason), $output);
    }

    public function testManyLongValuesAreWritten(): void
    {
        $objects = [];
        for ($i = 500; $i < 1100; $i++) {
            $objects[$i] = "<</Type/Annot/Subtype/Widget/F 4/Rect[10 10 90 30]/FT/Tx/T(a{$i})/V(" . str_repeat('<', 900) . ')>>';
        }
        $file = $this->single('a.pdf', SyntheticPdf::build(['X'], '/Annots[' . implode(' 0 R ', array_keys($objects)) . ' 0 R]', $objects));
        self::assertSame([null, ['další údaje z polí a poznámek, vypsaná je jen část']], [$file['reason'], $file['missing']]);
    }

    public function testPagesAreCopiedEvenWhenAnnotationsCannotBeDrawn(): void
    {
        // Strom stran uložený přímo v katalogu nejde rozšířit o strany s anotacemi.
        $pdf = str_replace('/Pages 2 0 R', '/Pages<</Type/Pages/Kids[10 0 R]/Count 1>>', SyntheticPdf::build(['OBSAH'], '/Annots[500 0 R]',
            [500 => '<</Subtype/Stamp/F 4/Rect[100 300 260 360]/AP<</N 600 0 R>>>>', 600 => self::appearance()]));
        $pdf = (string) preg_replace_callback('/\nxref\n.*startxref\n\d+/s', static function () use ($pdf): string {
            $table = "xref\n0 1\n0000000000 65535 f \n";
            preg_match_all('/(?<=\n)(\d+) 0 obj/', $pdf, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[1] as [$id, $offset]) {
                $table .= sprintf("%d 1\n%010d 00000 n \n", $id, $offset);
            }
            return "\n" . $table . "trailer\n<</Root 1 0 R>>\nstartxref\n" . (strpos($pdf, "\nxref\n") + 1);
        }, $pdf);
        $result = $this->merge([$this->document('0001-X', ['a.pdf' => $pdf])]);
        self::assertSame([null, ['vyplněná pole, razítka a poznámky (strana 1)']], [$result['files']['0001-X/a.pdf']['reason'], $result['files']['0001-X/a.pdf']['missing']]);
        self::assertStringContainsString('OBSAH', $this->texts($result['parts'][0]['path'])[2]);
    }

    public function testFullDiskIsNotDamagedFile(): void
    {
        if (!file_exists('/dev/full')) {
            self::markTestSkipped('Plný disk umí předstírat jen Linux.');
        }
        $annotated = SyntheticPdf::build(['X'], '/Annots[500 0 R]', [500 => '<</Subtype/Stamp/F 4/Rect[100 300 260 360]/AP<</N 600 0 R>>>>', 600 => self::appearance()]);
        foreach ([$annotated, SyntheticPdf::build(['X'], compressed: true)] as $pdf) {
            file_put_contents($this->in . '/a.pdf', $pdf);
            $seconds = 10.0;
            $this->assertFails(DocumentMergeException::FAILED, fn () => (new MergeSourcePreparer(new PopplerPdfConverter(self::NO_POPPLER), new ImagickPdfWriter()))
                ->prepare($this->in . '/a.pdf', new DocumentMergeLimits(), $seconds, static fn (): string => '/dev/full', static fn () => null));
        }
    }

    public function testLockedAndDamagedFileIsReportedAsDamaged(): void
    {
        $locked = SyntheticPdf::build(['X'], encryption: new SyntheticPdfEncryption('aes-128'));
        self::assertSame(MergeSource::DAMAGED, $this->single('a.pdf', str_replace("\nendstream", 'xendstream', $locked))['reason']);
    }

    public function testIncompletePartIsNotReturned(): void
    {
        $complete = new \ReflectionMethod(DocumentMergeService::class, 'isComplete');
        $this->merge([$this->document('0001-X', ['a.pdf' => SyntheticPdf::build(['X'])])]);
        $path = $this->out . '/' . $this->leftovers()[0];
        self::assertTrue($complete->invoke(null, $path));
        $bytes = (string) file_get_contents($path);
        foreach (['useknutý konec' => substr($bytes, 0, -40), 'chybějící střed' => substr_replace($bytes, '', 500, 300), 'prázdný' => ''] as $name => $broken) {
            file_put_contents($path, $broken);
            self::assertFalse($complete->invoke(null, $path), $name);
        }
        unlink($path);
        if (!file_exists('/dev/full')) {
            return;
        }
        // Výstup služby na plný disk: tempnam() vrátí odkaz na /dev/full.
        $method = new \ReflectionMethod(DocumentMergeService::class, 'compose');
        $service = new DocumentMergeService(new MergeSourcePreparer(new PopplerPdfConverter(self::NO_POPPLER), new ImagickPdfWriter()));
        $files = [];
        $this->assertFails(DocumentMergeException::FAILED, static function () use ($method, $service, &$files): void {
            $method->invokeArgs($service, ['/dev/full', 0, [[['document' => 0, 'files' => [], 'continued' => false, 'last' => true]]], ['title' => 'T'],
                [['folder' => 'D', 'title' => 'D', 'files' => []]], [[]], &$files, static fn () => null]);
        });
    }

    /** Ve slovníku zdrojů je „FS“ nebo „Metadata“ obyčejné jméno. */
    public function testResourceNamesAreKept(): void
    {
        $this->requirePoppler();
        foreach (['FS', 'Metadata', 'XFA', 'G1'] as $name) {
            $pdf = SyntheticPdf::build([''], '', [500 => "<</{$name} 501 0 R>>", 501 => SyntheticPdf::stream('1 0 0 rg 0 0 400 400 re f', '/Type/XObject/Subtype/Form/BBox[0 0 400 400]'),
                502 => SyntheticPdf::stream("/{$name} Do")], compressed: true, contents: '502 0 R', resources: '/XObject 500 0 R');
            file_put_contents($this->in . '/vzor.pdf', $pdf);
            $result = $this->merge([$this->document('0001-X', ['a.pdf' => $pdf])]);
            $this->assertSamePicture($this->in . '/vzor.pdf', 1, $result['parts'][0]['path'], 3);
            $this->clean($result);
        }
    }

    public function testPagesFollowTheTreeNotTheCounts(): void
    {
        $page = static fn (int $i): string => "<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]/Resources<</Font<</F 3 0 R>>>>/Contents {$i} 0 R>>";
        $text = static fn (string $t): string => SyntheticPdf::stream("BT /F 12 Tf 40 40 Td ({$t}) Tj ET");
        $objects = [520 => '<</Type/Pages/Parent 2 0 R/Kids[530 0 R 531 0 R]/Count 2>>', 521 => '<</Type/Pages/Parent 2 0 R/Kids[532 0 R]/Count 1>>',
            522 => '<</Type/Pages/Parent 2 0 R/Kids[]/Count 0>>', 530 => $page(540), 531 => $page(541), 532 => $page(542), 540 => $text('PRVNI'), 541 => $text('DRUHA'), 542 => $text('TRETI')];
        foreach (['prázdný uzel' => '520 0 R 521 0 R 522 0 R]/Count 3', 'malý počet' => '530 0 R 531 0 R 532 0 R]/Count 1', 'uzly po jedné straně' => '530 0 R 531 0 R 521 0 R]/Count 3'] as $name => $kids) {
            foreach ([false, true] as $compressed) {
                $result = $this->merge([$this->document('0001-X', ['a.pdf' => SyntheticPdf::build(['X'], '', [2 => "<</Type/Pages/Kids[{$kids}>>"] + $objects, compressed: $compressed)])]);
                self::assertSame([null, []], [$result['files']['0001-X/a.pdf']['reason'], $result['files']['0001-X/a.pdf']['missing']], $name);
                self::assertSame(['PRVNI', 'DRUHA', 'TRETI'], array_map(trim(...), array_slice($this->texts($result['parts'][0]['path']), 2)), $name);
                $this->clean($result);
            }
        }
    }

    /**
     * Doba práce nesmí růst s druhou mocninou velikosti. Porovnává se procesorový čas dvou velikostí na témže stroji:
     * osminásobek dat dá u lineární práce nejvýš osminásobek času, u kvadratické až čtyřiašedesátinásobek.
     */
    public function testLargeStructuresAreReadInLinearTime(): void
    {
        $small = self::largeStructures(25);
        $large = self::largeStructures(200);
        $this->measure($small['objekty 1.5']); // Načtení tříd a písem do měření nepatří.
        $reference = null;
        foreach ($large as $name => $pdf) {
            // Vytížený stroj může jedno měření zkreslit, kvadratická práce neprojde žádným.
            for ($attempt = 1, $growth = INF; $attempt <= 3 && $growth >= 11; $attempt++) {
                // Hodiny procesorového času mají ve Windows krok 16 ms, krátká práce se proto měří opakovaně.
                for ($runs = 0, $before = 0.0; $before < 0.4 && $runs < 50; $runs++) {
                    $before += $this->measure($small[$name])[0];
                }
                [$time, $gap, $checks] = $this->measure($pdf);
                $growth = $time * $runs / max($before, 0.001);
            }
            self::assertLessThan(11, $growth, $name);
            // Jedna dlouhá hodnota se čte najednou a přerušit nejde. Úsek bez ověření se proto poměřuje s prací na celém velkém souboru.
            $reference ??= $time;
            self::assertLessThan(0.7, $gap / $reference, $name . ': zrušení se musí ověřovat průběžně');
            if (str_starts_with($name, 'objekty') || str_starts_with($name, 'části')) {
                // Přepis souboru ověřuje zrušení u každého z 20 000 objektů, následné čtení kopie po dvou stech.
                self::assertGreaterThan(20_050, $checks, $name . ': zrušení se musí ověřovat při přepisu i při čtení kopie');
            }
        }
    }

    /** @return array<string,string> PDF, jejichž velikost roste s počtem skupin po sto objektech */
    private static function largeStructures(int $groups): array
    {
        $objects = [];
        $resources = '';
        for ($group = 0; $group < $groups; $group++) {
            $id = 1000 + 200 * $group;
            $objects[$id] = '<<' . implode('', array_map(static fn (int $i): string => "/K{$i} " . ($id + $i) . ' 0 R', range(1, 99))) . '>>';
            $objects += array_fill($id + 1, 99, '<</A 1/B(x)>>');
            $resources .= "/G{$group} {$id} 0 R";
        }
        $sections = SyntheticPdf::build(['X'], '', $objects, resources: $resources);
        // Totéž PDF 1.4 s tabulkou odkazů po jednom řádku.
        $table = "xref\n0 1\n0000000000 65535 f \n";
        preg_match_all('/(?<=\n)(\d+) 0 obj/', $sections, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[1] as [$id, $offset]) {
            $table .= sprintf("%d 1\n%010d 00000 n \n", $id, $offset);
        }
        $at = strpos($sections, "\nxref\n") + 1;
        return ['objekty 1.5' => SyntheticPdf::build(['X'], '', $objects, compressed: true, resources: $resources),
            'části tabulky' => substr($sections, 0, $at) . $table . "trailer\n<</Root 1 0 R>>\nstartxref\n{$at}\n%%EOF",
            'dlouhé mezery' => SyntheticPdf::build(['X'], '', [500 => '<</A ' . str_repeat(' ', 40_000 * $groups) . '1>>'], resources: '/G 500 0 R'),
            'dlouhý řetězec' => SyntheticPdf::build(['X'], '', [500 => '<</A(' . str_repeat('x', 20_000 * $groups) . ')>>'], resources: '/G 500 0 R', compressed: true)];
    }

    /** @return array{0:float, 1:float, 2:int} procesorový čas sloučení, nejdelší úsek mezi ověřeními zrušení a jejich počet */
    private function measure(string $pdf): array
    {
        $documents = [$this->document('0001-X', ['a.pdf' => $pdf])];
        $last = $started = self::cpuTime();
        $gap = 0.0;
        $checks = 0;
        $result = $this->merge($documents, alive: static function () use (&$last, &$gap, &$checks): bool {
            $checks++;
            $now = self::cpuTime();
            $gap = max($gap, $now - $last);
            $last = $now;
            return true;
        });
        $end = self::cpuTime();
        $time = $end - $started;
        $gap = max($gap, $end - $last);
        self::assertNull($result['files']['0001-X/a.pdf']['reason']);
        $this->clean($result);
        return [$time, $gap, $checks];
    }

    private static function cpuTime(): float
    {
        $usage = getrusage();
        return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
    }

    public function testSlowDecryptionIsRefusedInAdvance(): void
    {
        $pdf = SyntheticPdf::build(['X'], '', [500 => SyntheticPdf::stream('%' . str_repeat('abcdefgh', self::MB))], contents: '[11 0 R 500 0 R]', encryption: new SyntheticPdfEncryption('rc4-128'));
        $started = microtime(true);
        self::assertSame(MergeSource::TOO_LARGE, $this->single('a.pdf', $pdf, new DocumentMergeLimits(convertFileSeconds: 1.5))['reason']);
        self::assertLessThan(1, microtime(true) - $started, 'Rozhoduje se předem, ne po dešifrování.');
    }

    public function testTextLikePlaceholderIsKept(): void
    {
        $pdf = SyntheticPdf::build(['X'], '/Annots[500 0 R]', [500 => '<</Subtype/Widget/FT/Tx/T(a)/F 4/Rect[1 1 9 9]/V({nb} {nbpg} {PAGENO} {DATE Y})>>']);
        $result = $this->merge([$this->document('0001-X', ['a.pdf' => $pdf])]);
        self::assertStringContainsString('{nb} {nbpg} {PAGENO} {DATE Y}', $this->texts($result['parts'][0]['path'])[1]);
    }

    public function testLongTextCountsIntoThePart(): void
    {
        $fields = [];
        for ($i = 500; $i < 900; $i++) {
            $fields[$i] = "<</Subtype/Widget/FT/Tx/T(a{$i})/F 4/Rect[1 1 9 9]/V(" . str_repeat('slovo ', 150) . ')>>';
        }
        $files = array_fill_keys(array_map(static fn (int $i): string => "{$i}.pdf", range(1, 4)), SyntheticPdf::build(['X'], '/Annots[' . implode(' 0 R ', array_keys($fields)) . ' 0 R]', $fields));
        $result = $this->merge([$this->document('0001-X', $files)], new DocumentMergeLimits(partPages: 220));
        self::assertGreaterThan(1, count($result['parts']));
        self::assertLessThan(300, max(array_column($result['parts'], 'pages')));
    }

    public function testDamagedPageContentIsReported(): void
    {
        $bad = SyntheticPdf::stream('neni zlib', '/Filter/FlateDecode');
        $pdf = SyntheticPdf::build(['OBSAH'], objects: [500 => $bad], contents: '[500 0 R 11 0 R]');
        $result = $this->merge([$this->document('0001-X', ['a.pdf' => $pdf])]);
        self::assertSame(['strana 1, část obsahu, kterou nejde rozbalit'], $result['files']['0001-X/a.pdf']['missing']);
        self::assertStringContainsString('OBSAH', $this->texts($result['parts'][0]['path'])[2]);
    }

    /** @return iterable<string, array{0:string, 1:string}> */
    public static function unusable(): iterable
    {
        yield 'heslo k otevření' => [(string) file_get_contents(self::LOCKED . 'rc4-128-user-password.pdf'), MergeSource::ENCRYPTED];
        foreach (self::METHODS as $method) {
            foreach (['' => false, ', komprimované' => true] as $suffix => $compressed) {
                yield "heslo k otevření, {$method}{$suffix}" => [SyntheticPdf::build(['X'], compressed: $compressed, encryption: new SyntheticPdfEncryption($method, 'tajne')), MergeSource::ENCRYPTED];
            }
        }
        $locked = SyntheticPdf::build(['X'], encryption: new SyntheticPdfEncryption('aes-128'));
        foreach (['jiný způsob zabezpečení' => ['/Filter/Standard', '/Filter/Neznamy1'], 'neznámá šifra' => ['/CFM/AESV2', '/CFM/AESV9'],
            'jiné šifrování řetězců' => ['/StrF/StdCF', '/StrF/Jinak'], 'neznámá verze' => ['/V 4/R 4', '/V 9/R 4'],
            ] as $name => [$from, $to]) {
            $changed = str_replace($from, $to, $locked, $count);
            self::assertGreaterThan(0, $count, $name);
            yield $name => [$changed, MergeSource::UNKNOWN_ENCRYPTION];
        }
        $good = SyntheticPdf::build(['OBSAH']);
        yield 'uříznuté' => [substr($good, 0, (int) (strlen($good) / 2)), MergeSource::DAMAGED];
        yield 'jen hlavička' => ["%PDF-1.4\n", MergeSource::DAMAGED];
        yield 'prázdný soubor' => ['', MergeSource::DAMAGED];
        yield 'XML' => ['<?xml version="1.0"?><Invoice/>', MergeSource::UNSUPPORTED_TYPE];
        yield 'poškozený obrázek' => ["\xFF\xD8\xFF" . str_repeat('x', 50), MergeSource::DAMAGED];
        yield 'chybějící konec proudu' => [str_replace('endstream', 'xxxxxxxxx', $good), MergeSource::DAMAGED];
        // Obrázek 60 000 × 60 000 bodů v souboru o pár bajtech, bez dat.
        yield 'obří bitmapa' => ["\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 60000, 60000) . "\x08\x02\0\0\0" . pack('N', 0), MergeSource::TOO_LARGE];
    }

    #[DataProvider('unusable')]
    public function testUnusableFileGetsPlaceholder(string $bytes, string $reason): void
    {
        self::assertSame($reason, $this->single('soubor.pdf', $bytes)['reason']);
    }

    public function testObjectsCountIntoTheCostOfTheFile(): void
    {
        $objects = [500 => '[' . implode(' ', array_map(static fn (int $i): string => (500 + $i) . ' 0 R', range(1, 9000))) . ']'];
        for ($i = 1; $i <= 9000; $i++) {
            $objects[500 + $i] = '1';
        }
        $pdf = SyntheticPdf::build(['OBSAH'], objects: $objects, resources: '/X 500 0 R');
        self::assertNull($this->single('a.pdf', $pdf)['reason']);
        self::assertSame(MergeSource::TOO_LARGE, $this->single('b.pdf', $pdf, new DocumentMergeLimits(fileCost: 5 * self::MB))['reason']);
    }

    public function testRotationAndPageSizeAreKept(): void
    {
        $result = $this->merge([$this->document('0001-PF', [
            'otocena.pdf' => SyntheticPdf::build(['OTOCENA'], '/Rotate 90'),
            'a3-sirka.pdf' => SyntheticPdf::build(['SIRKA'], size: [1191, 842]),
            'uctenka.pdf' => SyntheticPdf::build(['UCTENKA'], size: [227, 1200]),
        ])]);
        self::assertSame([[297, 210], [420, 297], [80, 423]], array_slice($this->sizes($result['parts'][0]['path']), 2));
        self::assertStringContainsString('OTOCENA', $this->texts($result['parts'][0]['path'])[2]);
    }

    public function testOrdinaryInvoicesAreCopied(): void
    {
        $mpdf = new Mpdf(['tempDir' => sys_get_temp_dir() . '/myucto-merge-mpdf', ...MpdfFontConfig::options()]);
        $mpdf->WriteHTML('<h1>FAKTURA SYN-1</h1><a href="https://example.invalid/platba">Zaplatit</a><table><tr><td>1 200,00</td></tr></table>');
        $files = ['aplikace.pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'bila-mista.pdf' => "\n\n" . SyntheticPdf::build(['MEZERA'])];
        $result = $this->merge([$this->document('0001-PF', $files)]);
        self::assertSame([null, null], array_column($result['files'], 'reason'));
        self::assertStringContainsString('FAKTURA SYN-1', $this->texts($result['parts'][0]['path'])[2]);
    }

    /** @return iterable<string, array{0:string, 1:?DocumentMergeLimits}> */
    public static function images(): iterable
    {
        $image = imagecreatetruecolor(300, 400);
        imagefilledrectangle($image, 0, 0, 299, 399, 0xFFFFFF);
        imagefilledrectangle($image, 20, 30, 140, 90, 0xFF0000);
        imagefilledrectangle($image, 200, 300, 280, 380, 0x0000FF);
        $palette = imagecreatetruecolor(300, 400);
        imagecopy($palette, $image, 0, 0, 0, 0, 300, 400);
        imagetruecolortopalette($palette, false, 16);
        $limit = new DocumentMergeLimits(imagePixels: 1000);
        foreach (['jpeg' => [$image, imagejpeg(...)], 'png' => [$image, imagepng(...)], 'png s paletou' => [$palette, imagepng(...)], 'webp' => [$image, imagewebp(...)],
            'gif' => [$palette, imagegif(...)], 'bmp' => [$image, imagebmp(...)]] as $name => [$source, $write]) {
            ob_start();
            $write($source);
            $bytes = (string) ob_get_clean();
            yield $name => [$bytes, null];
            yield $name . ' nad strop dekódování' => [$bytes, $limit];
        }
        yield 'tiff' => [self::imagick(static function () use ($image): string {
            ob_start();
            imagepng($image);
            $converted = new \Imagick();
            $converted->readImageBlob((string) ob_get_clean());
            $converted->setImageFormat('tiff');
            return $converted->getImageBlob();
        }), null];
        // Hotový soubor: zapsat HEIC umí jen server s kodérem HEVC, aplikace ho potřebuje jen číst.
        // photo.heic vznikl z obrázku nakresleného výše převodem v Imagicku 7 (libheif s kodérem HEVC), bez metadat.
        $heic = (string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/Imaging/photo.heic');
        yield 'heic' => [$heic, null];
        yield 'heif' => [substr_replace($heic, 'mif1', 8, 4), null];
    }

    #[DataProvider('images')]
    public function testPhotoBecomesPage(string $bytes, ?DocumentMergeLimits $limits): void
    {
        $heic = substr($bytes, 4, 4) === 'ftyp';
        if (!class_exists(\Imagick::class) && ($bytes === '' || $heic || ($limits !== null && preg_match('/^(RIFF|GIF|BM)/', $bytes) === 1))) {
            self::markTestSkipped('Tento obrázek převádí Imagick.');
        }
        self::assertNotSame('', $bytes, 'Imagick formát nezapsal.');
        if ($heic && ($error = $this->heicError($bytes)) !== null) {
            self::assertSame(MergeSource::DAMAGED, $this->single('foto', $bytes)['reason'], 'Nečitelná fotka dostane oddělovací stranu.');
            self::markTestSkipped('Imagick na tomto serveru nemá dekodér HEVC: ' . $error);
        }
        $this->requirePoppler();
        $result = $this->merge([$this->document('0001-X', ['foto' => $bytes])], $limits);
        self::assertNull($result['files']['0001-X/foto']['reason']);
        $picture = $this->picture($result['parts'][0]['path'], 3);
        $width = imagesx($picture);
        self::assertEqualsWithDelta(400 / 300, imagesy($picture) / $width, 0.02);
        foreach ([[80, 60, 0xFF0000], [240, 340, 0x0000FF], [240, 60, 0xFFFFFF]] as [$x, $y, $color]) {
            $actual = imagecolorat($picture, (int) ($x * $width / 300), (int) ($y * $width / 300));
            foreach ([16, 8, 0] as $shift) {
                self::assertEqualsWithDelta(($color >> $shift) & 255, ($actual >> $shift) & 255, 25);
            }
        }
    }

    /** Sken zvedá strop počtu snímků; po zrušení i chybě musí platit původní, jinak by zůstal zvednutý celému procesu. */
    public function testImagickLimitsAreRestored(): void
    {
        $this->requireImagick();
        if (!defined('Imagick::RESOURCETYPE_LISTLENGTH')) {
            self::markTestSkipped('Imagick nemá strop počtu snímků.');
        }
        $type = (int) constant('Imagick::RESOURCETYPE_LISTLENGTH');
        $before = \Imagick::getResourceLimit($type);
        $path = $this->in . '/sken.tiff';
        file_put_contents($path, self::tiff([[100, 100], [100, 100]], static fn () => null));
        $writer = new ImagickPdfWriter();
        $write = fn (\Closure $temp, \Closure $tick): mixed => $writer->write($path, 'tiff', $this->in . '/cil.pdf', 30.0, self::MB, $temp, $tick);
        $temp = fn (): string => $this->in . '/strana-' . bin2hex(random_bytes(4));
        $count = 0;
        foreach (['zrušení' => [$temp, static function () use (&$count): void { if (++$count === 2) throw DocumentMergeException::cancelled(); }],
            'nezapsatelný soubor' => [static fn (): string => '/neexistuje/strana', static fn () => null]] as $name => [$file, $tick]) {
            try {
                $write($file, $tick);
            } catch (\Throwable) {
            }
            self::assertSame($before, \Imagick::getResourceLimit($type), $name);
        }
        self::assertSame(2, $count);

        // Chyba uprostřed práce s Imagickem.
        $guarded = new \ReflectionMethod(ImagickPdfWriter::class, 'guarded');
        $during = null;
        try {
            $guarded->invoke(null, static function () use ($type, &$during): never { $during = \Imagick::getResourceLimit($type); throw new \RuntimeException('chyba'); });
        } catch (\RuntimeException $e) {
            self::assertSame('chyba', $e->getMessage());
        }
        self::assertGreaterThan(1000, $during);
        self::assertSame($before, \Imagick::getResourceLimit($type));
    }

    /** Chyba dotazu na úlohu (výpadek databáze) není vada dokladu. */
    public function testFailedJobQueryIsNotADamagedFile(): void
    {
        // Razítko s mnoha objekty: jeho čtení má vlastní zachycení chyb a dotaz se volá i uvnitř.
        $links = '/Resources<</XObject<<' . implode('', array_map(static fn (int $i): string => "/X{$i} {$i} 0 R", range(1000, 1300))) . '>>>>';
        $objects = [502 => '<</Type/Annot/Subtype/Stamp/F 4/Rect[100 300 260 360]/AP<</N 600 0 R>>>>', 600 => str_replace('/Resources<<>>', $links, self::appearance())]
            + array_fill_keys(range(1000, 1300), self::appearance());
        $stamped = SyntheticPdf::build(['A'], '/Annots[502 0 R]', $objects);
        foreach (range(2, 14) as $failAt) {
            $calls = 0;
            $alive = static function () use (&$calls, $failAt): bool {
                return ++$calls === $failAt ? throw new \RuntimeException('výpadek databáze') : true;
            };
            $documents = [$this->document('0001-X', ['a.pdf' => $stamped, 'b.pdf' => SyntheticPdf::build(['C'], compressed: true)])];
            $this->assertFails(DocumentMergeException::FAILED, fn () => $this->merge($documents, alive: $alive));
        }
    }

    /** Řada 6 měří čas od začátku procesu nebo po překročení ukončí PHP; jednu stranu smí omezit jen řada 7. */
    public function testImagickTimeLimitDependsOnVersion(): void
    {
        $timeout = new \ReflectionMethod(ImagickPdfWriter::class, 'timeout');
        self::assertSame(30, $timeout->invoke(null, 0x712));
        self::assertGreaterThan(86_400 * 365, $timeout->invoke(null, 0x69C));
    }

    /** Drobný text musí zůstat čitelný: obrázek se nezmenšuje jako pro AI vytěžení. */
    public function testImagesKeepTheirResolution(): void
    {
        $receipt = imagecreatetruecolor(800, 5000);
        $photo = imagecreatetruecolor(4000, 3000);
        for ($i = 0; $i < 40_000; $i++) {
            imagefilledrectangle($photo, $x = random_int(0, 3999), $y = random_int(0, 2999), $x + 9, $y + 9, random_int(0, 0xFFFFFF));
        }
        foreach (['uctenka.png' => [$receipt, imagepng(...), 800, 5000], 'uctenka.webp' => [$receipt, imagewebp(...), 800, 5000], 'uctenka.jpg' => [$receipt, imagejpeg(...), 800, 5000],
            'fotka.jpg' => [$photo, static fn ($i) => imagejpeg($i, null, 95), 3464, 2598]] as $name => [$image, $write, $width, $height]) {
            ob_start();
            $write($image);
            $result = $this->merge([$this->document('0001-X', [$name => (string) ob_get_clean()])]);
            self::assertSame([null, []], [$result['files']['0001-X/' . $name]['reason'], $result['files']['0001-X/' . $name]['missing']], $name);
            self::assertMatchesRegularExpression("~/Width {$width}\\s*/Height {$height}|/Height {$height}\\s*/Width {$width}~", (string) file_get_contents($result['parts'][0]['path']), $name);
            $this->clean($result);
        }
    }

    public function testTransparentImageHasWhiteBackground(): void
    {
        $this->requirePoppler();
        $image = imagecreatetruecolor(300, 400);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, 299, 399, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 0, 0, 100, 100, imagecolorallocatealpha($image, 0, 0, 0, 0));
        foreach (['png' => imagepng(...), 'webp' => imagewebp(...)] as $name => $write) {
            ob_start();
            $write($image);
            $result = $this->merge([$this->document('0001-X', ['a.' . $name => (string) ob_get_clean()])]);
            [$dark, $light] = $this->corner($result['parts'][0]['path'], 3);
            self::assertLessThan(60, $dark, $name);
            self::assertGreaterThan(230, $light, $name);
            $this->clean($result);
        }
    }

    public function testCutOffImageIsReported(): void
    {
        $image = imagecreatetruecolor(300, 400);
        imagefilledellipse($image, 150, 200, 200, 300, 0xFF8800);
        $progressive = imagecreatetruecolor(300, 400);
        imagecopy($progressive, $image, 0, 0, 0, 0, 300, 400);
        imageinterlace($progressive, true);
        $noise = imagecreatetruecolor(600, 600);
        mt_srand(1);
        for ($i = 0; $i < 360_000; $i++) {
            imagesetpixel($noise, $i % 600, intdiv($i, 600), mt_rand(0, 0xFFFFFF));
        }
        foreach (['a.jpg' => [$image, imagejpeg(...)], 'b.jpg' => [$progressive, imagejpeg(...)], 'c.gif' => [$image, imagegif(...)], 'd.gif' => [$noise, imagegif(...)]] as $name => [$source, $write]) {
            ob_start();
            $write($source);
            $bytes = (string) ob_get_clean();
            // Nad stropem pixelů se JPEG vkládá bez dekódování, i tam se ale úplnost pozná.
            foreach (str_ends_with($name, 'jpg') ? [null, new DocumentMergeLimits(imagePixels: 1000)] : [null] as $limits) {
                self::assertSame(['konec obrázku, soubor není celý'], $this->single($name, substr($bytes, 0, intdiv(strlen($bytes) * 2, 3)), $limits)['missing'], $name);
                // Pohyblivá fotka má za obrázkem video, ve kterém jsou stejné dvojice bajtů náhodně.
                self::assertSame([], $this->single($name, $bytes . "video\xFF\xD9\xFF\xDAvideo", $limits)['missing'], $name);
            }
        }
        foreach (['png' => imagepng(...), 'webp' => imagewebp(...)] as $name => $write) {
            ob_start();
            $write($image);
            $bytes = (string) ob_get_clean();
            self::assertSame(MergeSource::DAMAGED, $this->single('c.' . $name, substr($bytes, 0, intdiv(strlen($bytes) * 2, 3)))['reason'], $name);
        }
    }

    /**
     * Značka, která do obrazových dat nepatří: dekodéry po ní část obrázku tiše vynechají, a to i u obrázku,
     * který se jinak načte. Na oddělovací straně o tom musí být poznámka, u zdravého obrázku naopak ne.
     */
    public function testDamagedImageDataIsReported(): void
    {
        // BypassFinals nahrazuje čtení souborů a GD přes ně vady nehlásí; aplikace čte soubory přímo.
        $wrapped = stream_get_meta_data(fopen(__FILE__, 'rb'))['wrapper_type'] !== 'plainfile';
        stream_wrapper_restore('file');
        try {
            $this->checkDamagedImages();
        } finally {
            if ($wrapped) {
                stream_wrapper_unregister('file');
                stream_wrapper_register('file', \DG\BypassFinals\MutatingWrapper::class);
            }
        }
    }

    private function checkDamagedImages(): void
    {
        $setting = ini_get('gd.jpeg_ignore_warning');
        // Hotový soubor nezávisí na knihovně, která zapisuje JPEG. Systémová libgd (PHP z balíčků, i v CI) vrátí v obou případech obrázek
        // a vadu jen ohlásí varováním; GD vestavěná v PHP soubor odmítne. Zachycení varování proto hlídá jen běh se systémovou libgd.
        $fixed = (string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/Imaging/restart-markers.jpg');
        $middle = strpos($fixed, "\xFF\x00", intdiv(strlen($fixed), 2));
        self::assertIsInt($middle);
        self::assertSame(['část obrázku, soubor je poškozený'], $this->single('a.jpg', substr_replace($fixed, "\xD9", $middle + 1, 1))['missing'], 'předčasný konec');
        $zeroed = substr_replace($fixed, str_repeat("\0", 600), (int) strpos($fixed, "\xFF\xD3") + 2, 600);
        self::assertSame(['možná část obrázku, soubor není v pořádku'], $this->single('a.jpg', $zeroed)['missing'], 'vynulovaná data');
        // Nad stropem se obrázek nedekóduje a vloží se beze změny: takovou vadu nejde poznat, kopie ale nic neztratí a vypadá jako originál.
        $file = $this->single('a.jpg', $zeroed, new DocumentMergeLimits(imagePixels: 1000));
        self::assertSame([null, []], [$file['reason'], $file['missing']], 'vynulovaná data nad stropem');
        self::assertSame([], $this->single('a.jpg', $fixed)['missing'], 'zdravý soubor');
        $image = imagecreatetruecolor(320, 320);
        mt_srand(1);
        for ($i = 0; $i < 6400; $i++) {
            imagefilledrectangle($image, $x = $i % 80 * 4, $y = intdiv($i, 80) * 4, $x + 3, $y + 3, mt_rand(0, 0xFFFFFF));
        }
        ob_start();
        imagejpeg($image, null, 90);
        $plain = (string) ob_get_clean();
        imageinterlace($image, true);
        ob_start();
        imagejpeg($image, null, 90);
        $progressive = (string) ob_get_clean();
        foreach (['obyčejný' => $plain, 'restart značky' => (string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/Imaging/restart-markers.jpg'), 'progresivní' => $progressive] as $kind => $jpeg) {
            $scan = (int) strpos($jpeg, "\xFF\xDA");
            preg_match_all('/\xFF[\x00\xD0-\xD7]/', substr($jpeg, $scan), $marks, PREG_OFFSET_CAPTURE);
            // Mezi bajtem FF a jeho doplňkem by vložená značka nebyla vadou navíc, ale jinou vadou.
            $positions = array_map(static fn (int $n): int => $scan + $marks[0][intdiv(count($marks[0]) * $n, 6)][1], range(1, 5));
            foreach ([null, new DocumentMergeLimits(imagePixels: 1000)] as $limits) {
                self::assertSame([null, []], array_values(array_intersect_key($this->single('a.jpg', $jpeg, $limits), ['reason' => 0, 'missing' => 0])), $kind);
                foreach ($positions as $position) {
                    foreach (["\x02", "\xC4", "\xC5", "\xD8", "\xD9", "\xDA", "\xDC", "\xE0", "\xFE"] as $code) {
                        foreach (['místo' => substr_replace($jpeg, $code, $position + 1, 1), 'navíc' => substr_replace($jpeg, "\xFF" . $code, $position, 0)] as $change => $bytes) {
                            $file = $this->single('a.jpg', $bytes, $limits);
                            $label = "{$kind}, FF " . bin2hex($code) . " {$change} @{$position}, " . ($limits === null ? 'dekódovaný' : 'nad stropem');
                            if ($file['reason'] === MergeSource::DAMAGED) {
                                // Který dekodér soubor odmítne, záleží na jeho verzi. Bez dekódování kopie vznikne vždy.
                                self::assertNull($limits, $label);
                                continue;
                            }
                            self::assertNull($file['reason'], $label);
                            self::assertContains($file['missing'], [['část obrázku, soubor je poškozený'], ['konec obrázku, soubor není celý']], $label);
                        }
                    }
                }
            }
            // Vadu bez porušené značky pozná jen dekodér.
            $zeros = substr_replace($jpeg, str_repeat("\0", 600), $positions[2] + 2, 600);
            self::assertSame(['možná část obrázku, soubor není v pořádku'], $this->single('a.jpg', $zeros)['missing'], $kind);
            if ($kind === 'restart značky') {
                self::assertSame(['část obrázku, soubor je poškozený'], $this->single('a.jpg', substr_replace($jpeg, "\0", (int) strrpos($jpeg, "\xFF\xD2") + 1, 1), new DocumentMergeLimits(imagePixels: 1000))['missing']);
            }
        }
        // Zdravé soubory s odchylkou, kterou dekodér buď nehlásí, nebo obrázku nic neubrala.
        $zero = substr_replace($plain, "\0\0\0", (int) strpos($plain, "\xFF\xDA") + 11, 3);
        self::assertNotSame($plain, $zero);
        // Náhled v EXIF píše stejný program, má tedy stejnou odchylku.
        $small = substr($zero, 0, 2) . substr($zero, 20);
        $thumbnail = substr($small, 0, (int) strpos($small, "\xFF\xDA") + 14) . "a\xFF\xD9";
        $exif = "Exif\0\0II*\0" . pack('V', 8) . "\0\0" . pack('V', 0) . $thumbnail;
        $withThumbnail = substr_replace($zero, "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif, 2, 0);
        foreach (['nuly v hlavičce dat' => $zero, 'nuly i v náhledu' => $withThumbnail, 'výplň před koncem' => substr_replace($plain, "\0\0\0", -2, 0), 'text za koncem' => $plain . "popis\r\n\xFF\xD9"] as $name => $bytes) {
            self::assertSame([], $this->single('a.jpg', $bytes)['missing'], $name);
        }
        $middle = intdiv(strlen($zero), 2);
        self::assertSame(['možná část obrázku, soubor není v pořádku'], $this->single('a.jpg', substr_replace($zero, str_repeat("\0", 600), $middle, 600))['missing']);
        self::assertSame($setting, ini_get('gd.jpeg_ignore_warning'), 'Nastavení GD se musí vrátit.');
    }

    /** Všechny orientace EXIF: černý roh obrázku musí skončit tam, kde ho ukáže prohlížeč. */
    public function testPhotoOrientations(): void
    {
        $this->requirePoppler();
        $image = imagecreatetruecolor(300, 200);
        imagefilledrectangle($image, 0, 0, 299, 199, 0xFFFFFF);
        imagefilledrectangle($image, 0, 0, 99, 66, 0x000000);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        ob_start();
        imagewebp($image);
        $webp = (string) ob_get_clean();
        // orientace → [na výšku, černá vpravo, černá dole]
        foreach ([1 => [false, false, false], 2 => [false, true, false], 3 => [false, true, true], 4 => [false, false, true],
            5 => [true, false, false], 6 => [true, true, false], 7 => [true, true, true], 8 => [true, false, true]] as $orientation => [$portrait, $right, $bottom]) {
            // Fotoaparáty píší EXIF v pořadí bajtů Intel (II) i Motorola (MM), WebP a PNG v části se zarovnáním nebo součtem.
            $motorola = "MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, $orientation, 0) . pack('N', 0);
            $intel = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
            $segment = static fn (string $exif): string => "\xFF\xE1" . pack('n', strlen($exif) + 8) . "Exif\0\0" . $exif;
            $files = [
                'motorola.jpg' => substr_replace($jpeg, $segment($motorola), 2, 0),
                'intel.jpg'    => substr_replace($jpeg, "\xFF\xFE\x00\x02ab" . $segment($intel), 2, 0),
                'foto.png'     => substr_replace($png, pack('N', strlen($motorola)) . 'eXIf' . $motorola . pack('N', crc32('eXIf' . $motorola)), 33, 0),
                'foto.webp'    => substr_replace($webp . 'EXIF' . pack('V', strlen($intel)) . $intel, pack('V', strlen($webp) + strlen($intel)), 4, 4),
            ];
            $result = $this->merge([$this->document('0001-X', $files)]);
            self::assertSame([null, null, null, null], array_column($result['files'], 'reason'));
            foreach (array_keys($files) as $n => $name) {
                $picture = $this->picture($result['parts'][0]['path'], 3 + $n);
                [$w, $h] = [imagesx($picture), imagesy($picture)];
                self::assertSame($portrait, $h > $w, "{$name} {$orientation}");
                foreach ([[false, false], [true, false], [false, true], [true, true]] as [$x, $y]) {
                    $dark = (imagecolorat($picture, (int) ($w * ($x ? 0.9 : 0.1)), (int) ($h * ($y ? 0.9 : 0.1))) & 255) < 100;
                    self::assertSame([$x, $y] === [$right, $bottom], $dark, "{$name} {$orientation}, vpravo " . (int) $x . ', dole ' . (int) $y);
                }
            }
            $this->clean($result);
        }
    }

    /** Programy Adobe ukládají CMYK obráceně a značku o tom píší až za barevný profil, který mívá stovky KB. */
    public function testCmykPhotoIsNotNegative(): void
    {
        $this->requireImagick();
        $this->requirePoppler();
        $image = new \Imagick();
        $image->newImage(300, 400, 'blue');
        $image->transformImageColorspace(\Imagick::COLORSPACE_CMYK);
        $image->setImageFormat('jpeg');
        $jpeg = $image->getImageBlob();
        self::assertStringContainsString("Adobe\0", substr($jpeg, 0, 200));
        $profile = "\xFF\xE2" . pack('n', 60_002) . str_repeat("\0", 60_000);
        foreach (['krátký.jpg' => $jpeg, 'dlouhý.jpg' => substr_replace($jpeg, $profile . $profile, 2, 0)] as $name => $bytes) {
            $result = $this->merge([$this->document('0001-X', [$name => $bytes])]);
            $picture = $this->picture($result['parts'][0]['path'], 3);
            $color = imagecolorsforindex($picture, (int) imagecolorat($picture, intdiv(imagesx($picture), 2), intdiv(imagesy($picture), 2)));
            self::assertGreaterThan($color['red'] + 60, $color['blue'], $name . json_encode($color));
            self::assertGreaterThan($color['green'] + 60, $color['blue'], $name);
            $this->clean($result);
        }
        // Bez značky Adobe platí hodnoty tak, jak jsou: obrácená modrá je skoro černá.
        $start = (int) strpos($jpeg, "\xFF\xEE");
        $result = $this->merge([$this->document('0001-X', ['bez-znacky.jpg' => substr_replace($jpeg, '', $start, 16)])]);
        $picture = $this->picture($result['parts'][0]['path'], 3);
        $color = imagecolorsforindex($picture, (int) imagecolorat($picture, intdiv(imagesx($picture), 2), intdiv(imagesy($picture), 2)));
        self::assertLessThan(60, max($color['red'], $color['green'], $color['blue']), (string) json_encode($color));
        $this->clean($result);
    }

    /** Aritmetickou kompresi PDF nezná: prohlížeče by ukázaly prázdnou stranu, proto se obrázek převede. */
    public function testArithmeticJpegIsConverted(): void
    {
        $this->requirePoppler();
        $jpeg = (string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/Imaging/arithmetic.jpg');
        self::assertStringContainsString("\xFF\xC9", $jpeg);
        $result = $this->merge([$this->document('0001-X', ['a.jpg' => $jpeg])]);
        $file = $result['files']['0001-X/a.jpg'];
        // Vady v této kompresi dekodér nehlásí, pozná je stavba souboru.
        $cut = $this->single('a.jpg', substr_replace($jpeg, "\xFF\xD9", intdiv(strlen($jpeg), 2), 0));
        if ($file['reason'] === null) {
            self::assertSame([[], ['část obrázku, soubor je poškozený']], [$file['missing'], $cut['missing']]);
            self::assertStringNotContainsString(substr($jpeg, -200), (string) file_get_contents($result['parts'][0]['path']));
            [$dark, $light] = $this->corner($result['parts'][0]['path'], 3);
            self::assertGreaterThan(100, $light - $dark);
        } else {
            // Sestavení bez aritmetického dekodéru.
            self::assertSame(MergeSource::DAMAGED, $file['reason']);
        }
        $this->clean($result);
        self::assertSame(MergeSource::TOO_LARGE, $this->single('a.jpg', $jpeg, new DocumentMergeLimits(imagePixels: 1000), imagick: false)['reason']);
    }

    /** Podvržený obrázek nesmí úlohu zaseknout, protože v ní mezitím nejde nic hlásit ani zrušit. */
    public function testCraftedImageDoesNotBlockTheJob(): void
    {
        $exif = "Exif\0\0II*\0" . pack('V', 8) . "\xFF\xFF";
        foreach ([
            'části obrázku' => [str_repeat("\xFF\xDA\x00\x02", 2_500_000), true],
            'skryté části'  => ["\xFF\xDA\x00\x02a\xFF\x02\xFF\xFF" . str_repeat("\xFF\xDA\x00\x02", 200), true],
            'EXIF'          => [str_repeat("\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif, 40_000), false],
            'APP14'         => [str_repeat("\xFF\xEE\x00\x02", 90_000), false],
            'segmenty'      => [str_repeat("\xFF\xE0\x00\x02", 10_000_000), true],
        ] as $name => [$body, $endless]) {
            file_put_contents($this->in . '/x', "\xFF\xD8" . $body);
            $started = microtime(true);
            self::assertSame($endless, ImageStructure::of($this->in . '/x', 'jpeg')->endless, $name);
            self::assertLessThan(3.0, microtime(true) - $started, $name);
        }

        // Platný obrázek, jehož každá další část znamená průchod celou bitmapou: nedekóduje se ani nevkládá.
        $image = imagecreatetruecolor(300, 400);
        imageinterlace($image, true);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        self::assertNull($this->single('zdravy.jpg', $jpeg)['reason']);
        $scan = substr($jpeg, (int) strrpos($jpeg, "\xFF\xDA"), -2);
        $crafted = substr($jpeg, 0, -2) . str_repeat($scan, 200) . "\xFF\xD9";
        foreach ([null, new DocumentMergeLimits(imagePixels: 1000)] as $limits) {
            self::assertSame(MergeSource::TOO_LARGE, $this->single('podvrzeny.jpg', $crafted, $limits)['reason']);
        }
    }

    /** Různé stavby souboru JPEG: úplnost ani konec se nesmí splést podle náhledu, výplně nebo restart značek. */
    public function testJpegStructure(): void
    {
        $scan = "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00";
        $frame = "\xFF\xC0\x00\x03\x08" . $scan;
        $thumbnail = "\xFF\xE1" . pack('n', 14) . "Exif\0\0\xFF\xD8\xFF\xD9\0\0";
        $restarts = "\xFF\xDD\x00\x04\x00\x05";
        // název => [soubor bez začátku, má konec, poškozená data]
        foreach ([
            'náhled'          => [$thumbnail . $frame . "data\xFF\xD9", true, false],
            'useknutý náhled' => [$thumbnail . $frame . 'data', false, false],
            'výplň'           => ["\xFF\xFF\xFF\xE0\x00\x02" . $frame . "data\xFF\xFF\xD9", true, false],
            'restart značky'  => [$restarts . $frame . "a\xFF\xD0b\xFF\xD1c\xFF\xD2d\xFF\xD3e\xFF\xD4f\xFF\xD5g\xFF\xD6h\xFF\xD7i\xFF\xD0a\xFF\x00b\xFF\xD9", true, false],
            'více částí'      => [$restarts . $frame . "a\xFF\xD0b\xFF\xC4\x00\x02\xFF\xFE\x00\x02{$scan}c\xFF\xD0d\xFF\xD9", true, false],
            'restart značky mimo pořadí' => [$restarts . $frame . "a\xFF\xD0b\xFF\xD2c\xFF\xD9", true, true],
            'neohlášená restart značka' => [$frame . "da\xFF\xD0ta\xFF\xD9", true, true],
            'zrušené restart značky' => [$restarts . "\xFF\xDD\x00\x04\x00\x00" . $frame . "da\xFF\xD0ta\xFF\xD9", true, true],
            'neplatná značka v datech' => [$frame . "da\xFF\x02\xFF\xFFta\xFF\xD9", true, true],
            'neplatná značka na hranici bloku' => [$frame . str_repeat('a', 65_535) . "\xFF\x02b\xFF\xD9", true, true],
            'cizí hlavička v datech' => [$frame . "da\xFF\xC5\x00\x02ta\xFF\xD9", true, true],
            'neplatná další část' => [$frame . "da\xFF\xDA\x00\x04tatata\xFF\xD9", true, true],
            'krátká data za hlavičkou' => [$frame . "da\xFF\xFE\x00\x04tatata\xFF\xD9", true, true],
            'cizí hlavička až ke značce' => [$frame . "da\xFF\xC5\x00\x04ta\xFF\xD9", true, true],
            'data za hlavičkou' => [$frame . "da\xFF\xFE\x00\x04tata\xFF\x00ta\xFF\xD9", true, true],
            'bez konce'       => [$frame . "da\xFF\x00ta\xFF", false, false],
            'délka 0'         => ["\xFF\xE0\x00\x00" . $frame . "\xFF\xD9", false, false],
            'délka za konec'  => ["\xFF\xE0\xFF\xFF" . $frame . "\xFF\xD9", false, false],
            'půl hlavičky'    => ["\xFF\xE0\x00", false, false],
            'značka na hranici bloku' => [$frame . str_repeat('a', 65_535) . "\xFF\xD9", true, false],
        ] as $name => [$body, $complete, $damaged]) {
            $bytes = "\xFF\xD8" . $body;
            file_put_contents($this->in . '/x', $bytes . 'video');
            $structure = ImageStructure::of($this->in . '/x', 'jpeg');
            self::assertSame([$complete, $complete ? strlen($bytes) : null, $damaged], [$structure->complete, $structure->end, $structure->damaged], $name);
        }
        // Za koncem: video, druhá fotka a výplň jsou v pořádku, pokračování obrazových dat ne.
        $table = "\xFF\xC4\x00\x13\x10" . str_repeat("\0", 16);
        foreach ([
            'nic' => ['', false], 'výplň' => [str_repeat("\0", 70_000), false], 'zdvojený konec' => ["\xFF\xD9", false], 'text' => ['data bez značky', false],
            'video' => ["\0\0\0\x18ftypmp42\xFF\0\xFF\x7F\xFF\xD9", false], 'značka ve videu' => ["\0\0\0\x18ftypmp42\xFF\xD9 další data", false],
            'tabulka ve videu' => ["ftyp\xFF\xC4\x00\x02", false], 'část ve videu' => ["ftyp\xFF\xDA\x7F\x02", false],
            'druhá fotka' => ["\0\0\xFF\xD8" . $frame . "a\xFF\0\xFF\xD9", false],
            'data' => ["a\xFF\0b\xFF\xD0c\xFF\xD9", true], 'data bez FF 00' => ["a\xFF\xD9", true], 'dlouhá data' => [str_repeat('b', 65_535) . "\xFF\xD9", true],
            'další část' => ['a' . $scan . "c\xFF\xD9", true], 'další úseky' => ['a' . $restarts . $scan . "c\xFF\xD9", true], 'aritmetická tabulka' => ['a' . "\xFF\xCC\x00\x04\x00\x10" . $scan . "c\xFF\xD9", true], 'další tabulka' => ['a' . $table . $scan . "c\xFF\xD9", true],
        ] as $name => [$rest, $damaged]) {
            file_put_contents($this->in . '/x', "\xFF\xD8" . $frame . "data\xFF\xD9" . $rest);
            $structure = ImageStructure::of($this->in . '/x', 'jpeg');
            self::assertSame([true, $damaged], [$structure->complete, $structure->damaged], $name);
        }
        // Počet restart značek: 40×24 bodů, barva 2×1, úsek po dvou jednotkách.
        $size = "\xFF\xDD\x00\x04\x00\x02\xFF\xC0\x00\x11\x08\x00\x18\x00\x28\x03\x01\x21\0\x02\x11\0\x03\x11\0";
        $all = "\xFF\xDA\x00\x0C\x03\x01\0\x02\0\x03\0\0\x3F\0";
        foreach (['barva 9 jednotek' => [$all, 4], 'jas 15 bloků' => [$scan, 7], 'odstín 9 bloků' => [str_replace("\x01\x01", "\x01\x02", $scan), 4]] as $name => [$header, $expected]) {
            foreach ([-1, 0, 1] as $extra) {
                $body = 'a' . implode('', array_map(static fn (int $i): string => "\xFF" . chr(0xD0 + $i) . 'a', range(0, $expected + $extra - 1)));
                file_put_contents($this->in . '/x', "\xFF\xD8" . $size . $header . $body . "\xFF\xD9");
                self::assertSame($extra !== 0, ImageStructure::of($this->in . '/x', 'jpeg')->damaged, "{$name} {$extra}");
            }
        }
        // Poškozený EXIF: orientace mimo rozsah a adresář za koncem.
        foreach ([pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, 9, 0), pack('N', 5000), pack('N', 8) . "\xFF\xFF"] as $exif) {
            file_put_contents($this->in . '/x', "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 12) . "Exif\0\0MM\0*" . $exif . $frame . "\xFF\xD9");
            $structure = ImageStructure::of($this->in . '/x', 'jpeg');
            self::assertSame([1, true], [$structure->orientation, $structure->complete]);
        }
    }

    /** Zdravé animované WebP GD nepřečte; bez Imagicku se nesmí vydávat za poškozené. */
    public function testAnimatedWebpWithoutImagick(): void
    {
        $this->requireImagick();
        $animation = new \Imagick();
        foreach (['red', 'blue'] as $color) {
            $animation->newImage(60, 60, $color, 'webp');
            $animation->setImageDelay(10);
        }
        // Velký barevný profil leží mezi hlavičkou a značkou animace.
        $webp = $animation->getImagesBlob();
        $webp = substr_replace($webp, 'ICCP' . pack('V', 6000) . str_repeat("\0", 6000), 30, 0);
        $webp = substr_replace($webp, pack('V', strlen($webp) - 8), 4, 4);
        $service = new DocumentMergeService(new MergeSourcePreparer(new PopplerPdfConverter(self::NO_POPPLER), new ImagickPdfWriter(false)));
        $result = $service->merge(['title' => 'T'], [$this->document('0001-X', ['a.webp' => $webp])], $this->out, 1 << 30, static fn (): bool => true);
        self::assertSame(MergeSource::UNSUPPORTED_TYPE, $result['files']['0001-X/a.webp']['reason']);
    }

    /** GD bez podpory formátu (závisí na sestavení PHP): zdravý soubor se nevydává za poškozený. */
    public function testImageWithoutGdSupport(): void
    {
        $image = imagecreatetruecolor(30, 40);
        $files = [];
        foreach (['jpg' => imagejpeg(...), 'png' => imagepng(...), 'webp' => imagewebp(...)] as $name => $write) {
            ob_start();
            $write($image);
            $files['a.' . $name] = (string) ob_get_clean();
        }
        $service = new DocumentMergeService(new MergeSourcePreparer(new PopplerPdfConverter(self::NO_POPPLER), new ImagickPdfWriter(false), 0));
        $result = $service->merge(['title' => 'T'], [$this->document('0001-X', $files)], $this->out, 1 << 30, static fn (): bool => true);
        self::assertSame([null, null, MergeSource::UNSUPPORTED_TYPE], array_column($result['files'], 'reason'));
    }

    /** Opakovaný soubor uvede díl, ve kterém opravdu je. */
    public function testRepeatedFileNamesItsPart(): void
    {
        $second = $this->document('0002-B', ['b.pdf' => SyntheticPdf::build(range('A', 'X'))]);
        $second['repeated'] = [['entry' => '0002-B/spolecny.pdf', 'first' => '0001-A/a.pdf']];
        $result = $this->merge([$this->document('0001-A', ['a.pdf' => SyntheticPdf::build(range('A', 'X'))]), $second], new DocumentMergeLimits(partPages: 26));
        self::assertCount(2, $result['parts']);
        self::assertStringContainsString('stejný soubor jako 0001-A/a.pdf, je jen tam (podklady-1.pdf)', $this->texts($result['parts'][1]['path'])[1]);
        self::assertSame([1, 2, 1], [$result['files']['0001-A/a.pdf']['part'], $result['files']['0002-B/b.pdf']['part'], $result['files']['0002-B/spolecny.pdf']['part']]);
    }

    /** Poškozenou fotku nesmí test výše přeskočit jako chybějící dekodér. */
    public function testDamagedHeicIsNotAMissingDecoder(): void
    {
        $this->requireImagick();
        $cut = substr((string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/Imaging/photo.heic'), 0, 300);
        self::assertNull($this->heicError($cut));
        self::assertSame(MergeSource::DAMAGED, $this->single('foto', $cut)['reason']);
    }

    /** Chybí-li dekodér, vrátí hlášení Imagicku. Jiná chyba čtení není vlastnost serveru a test má selhat. */
    private function heicError(string $bytes): ?string
    {
        file_put_contents($path = $this->in . '/zkouska', $bytes);
        try {
            (new \Imagick('heic:' . $path))->clear();
            return null;
        } catch (\ImagickException $e) {
            return preg_match('/unsupported codec|no decode delegate|no decoding plugin installed|error while loading plugin/i', $e->getMessage()) === 1 ? $e->getMessage() : null;
        } finally {
            unlink($path);
        }
    }

    /** Vstup z Imagicku; bez něj prázdný a test se přeskočí. */
    private static function imagick(\Closure $create): string
    {
        if (!class_exists(\Imagick::class)) {
            return '';
        }
        try {
            return $create();
        } catch (\ImagickException) {
            return '';
        }
    }

    /**
     * TIFF ze stran s černým čtvercem v levém horním rohu.
     *
     * @param list<array{0:int,1:int}> $sizes
     * @param \Closure(\Imagick,int):mixed $set nastavení strany
     */
    private static function tiff(array $sizes, \Closure $set): string
    {
        $tiff = new \Imagick();
        foreach ($sizes as $n => [$width, $height]) {
            $page = new \Imagick();
            $page->newImage($width, $height, 'white');
            $mark = new \Imagick();
            $mark->newImage(intdiv($width, 4), intdiv($height, 4), 'black');
            $page->compositeImage($mark, \Imagick::COMPOSITE_OVER, 0, 0);
            $page->setImageFormat('tiff');
            $set($page, $n);
            $tiff->addImage($page);
        }
        $tiff->setImageFormat('tiff');
        return $tiff->getImagesBlob();
    }

    private static function fax(\Imagick $page, float $x = 100, ?float $y = null): void
    {
        $page->setImageType(\Imagick::IMGTYPE_BILEVEL);
        $page->setImageUnits(\Imagick::RESOLUTION_PIXELSPERINCH);
        $page->setImageResolution($x, $y ?? $x);
        $page->setImageCompression(\Imagick::COMPRESSION_GROUP4);
    }

    /** @return array{0:int,1:int} [barva v levém horním rohu, barva uprostřed] */
    private function corner(string $pdf, int $page, bool $right = false): array
    {
        $picture = $this->picture($pdf, $page);
        [$w, $h] = [imagesx($picture), imagesy($picture)];
        return [imagecolorat($picture, (int) ($w * ($right ? 0.9 : 0.1)), (int) ($h * 0.1)) & 255, imagecolorat($picture, intdiv($w, 2), intdiv($h, 2)) & 255];
    }

    public function testAllPagesOfScanAreCopied(): void
    {
        $this->requireImagick();
        $this->requirePoppler();
        // 40 stran je víc, než dovolí běžná pojistka na počet snímků.
        $sizes = array_map(static fn (int $n): array => [400, 500 + 10 * $n], range(0, 39));
        $scan = self::tiff($sizes, static fn (\Imagick $page) => self::fax($page));
        $limit = \Imagick::getResourceLimit((int) constant('Imagick::RESOURCETYPE_LISTLENGTH'));
        $result = $this->merge([$this->document('0001-X', ['sken.tif' => $scan, 'b.pdf' => SyntheticPdf::build(['DALSI'])])]);
        self::assertSame([null, []], [$result['files']['0001-X/sken.tif']['reason'], $result['files']['0001-X/sken.tif']['missing']]);
        self::assertSame($limit, \Imagick::getResourceLimit((int) constant('Imagick::RESOURCETYPE_LISTLENGTH')), 'Pojistka se musí vrátit.');
        $expected = array_map(static fn (array $s): array => [(int) round($s[0] * 0.254), (int) round($s[1] * 0.254)], $sizes);
        self::assertSame($expected, array_slice($this->sizes($result['parts'][0]['path']), 2, 40));
        foreach ([3, 42] as $page) {
            [$dark, $light] = $this->corner($result['parts'][0]['path'], $page);
            self::assertLessThan(10, $dark);
            self::assertGreaterThan(245, $light);
        }
        self::assertStringContainsString('DALSI', $this->texts($result['parts'][0]['path'])[42]);
    }

    /** @return iterable<string, array{0:\Closure, 1:array{0:int,1:int}, 2?:bool}> */
    public static function scans(): iterable
    {
        yield 'černobílý' => [static fn (\Imagick $p) => self::fax($p), [102, 152]];
        yield 'faxové rozlišení' => [static fn (\Imagick $p) => self::fax($p, 200, 100), [51, 152]];
        yield 'rozlišení na centimetr' => [static function (\Imagick $p): void {
            $p->setImageUnits(\Imagick::RESOLUTION_PIXELSPERCENTIMETER);
            $p->setImageResolution(40, 40);
        }, [100, 150]];
        yield 'bez rozlišení' => [static fn (\Imagick $p) => $p->setImageResolution(0, 0), [198, 297]];
        yield 'velký obraz s výchozími 72 body' => [static function (\Imagick $p): void {
            $p->resizeImage(1600, 2400, \Imagick::FILTER_POINT, 1);
            self::fax($p, 72);
        }, [198, 297]];
        yield 'barevný LZW' => [static fn (\Imagick $p) => $p->setImageCompression(\Imagick::COMPRESSION_LZW), [198, 297]];
        yield 'barevný JPEG' => [static fn (\Imagick $p) => $p->setImageCompression(\Imagick::COMPRESSION_JPEG), [198, 297]];
        yield 'CMYK' => [static fn (\Imagick $p) => $p->transformImageColorspace(\Imagick::COLORSPACE_CMYK), [198, 297]];
        yield 'průhledný' => [static fn (\Imagick $p) => $p->transparentPaintImage('white', 0.0, 0.0, false), [198, 297]];
        yield 'otočený' => [static function (\Imagick $p): void {
            self::fax($p, 200, 100);
            $p->setImageOrientation(\Imagick::ORIENTATION_RIGHTTOP);
        }, [152, 51], true];
    }

    /** @param array{0:int,1:int} $size očekávaný rozměr strany v mm */
    #[DataProvider('scans')]
    public function testScanKeepsSizeAndOrientation(\Closure $set, array $size, bool $right = false): void
    {
        $this->requireImagick();
        $this->requirePoppler();
        $result = $this->merge([$this->document('0001-X', ['sken.tif' => self::tiff([[400, 600]], $set)])]);
        self::assertSame([null, []], [$result['files']['0001-X/sken.tif']['reason'], $result['files']['0001-X/sken.tif']['missing']]);
        foreach ($this->sizes($result['parts'][0]['path'])[2] as $i => $mm) {
            self::assertEqualsWithDelta($size[$i], $mm, 1);
        }
        [$dark, $light] = $this->corner($result['parts'][0]['path'], 3, $right);
        self::assertLessThan(60, $dark);
        self::assertGreaterThan(230, $light);
    }

    public function testCutOffScanIsReported(): void
    {
        $this->requireImagick();
        $scan = self::tiff([[400, 600], [404, 604], [408, 608]], static fn (\Imagick $page) => self::fax($page));
        self::assertSame([], $this->single('cely.tif', $scan)['missing']);
        // Imagick zapisuje data strany před její tabulku, druhá strana proto začíná za první tabulkou.
        $first = unpack('V', $scan, 4)[1];
        $second = unpack('V', $scan, $first + 2 + unpack('v', $scan, $first)[1] * 12)[1];
        $file = $this->single('uriznuty.tif', substr($scan, 0, $second));
        self::assertNull($file['reason']);
        self::assertSame(0, $file['to'] - $file['from'], 'Zbyla jen první strana.');
        self::assertSame(['další strany, soubor není celý'], $file['missing']);
    }

    /** Tabulka stojí před daty, uříznutá část proto patří obrazu. */
    public function testCutOffScanDataAreReported(): void
    {
        $this->requireImagick();
        $rows = str_repeat("\xFF", 100 * 200);
        $entry = static fn (int $tag, int $value): string => pack('vvVV', $tag, 4, 1, $value);
        $tags = [[256, 100], [257, 200], [258, 8], [259, 1], [262, 1], [273, 122], [277, 1], [278, 200], [279, strlen($rows)]];
        $scan = "II*\0" . pack('V', 8) . pack('v', count($tags)) . implode('', array_map(static fn (array $t): string => $entry(...$t), $tags)) . pack('V', 0) . $rows;
        self::assertSame(122, strlen($scan) - strlen($rows));
        self::assertSame([], $this->single('cely.tif', $scan)['missing']);
        self::assertTrue(TiffStructure::of($this->in . '/0001-X-cely.tif')->complete);
        file_put_contents($this->in . '/uriznuty.tif', substr($scan, 0, 122 + 7000));
        self::assertSame([[0], true], [TiffStructure::of($this->in . '/uriznuty.tif')->cut, TiffStructure::of($this->in . '/uriznuty.tif')->complete]);
        $file = $this->single('b.tif', substr($scan, 0, 122 + 7000));
        self::assertTrue($file['reason'] !== null || $file['missing'] === ['část strany 1, soubor není celý'], json_encode($file, JSON_UNESCAPED_UNICODE));
        // Tabulka ukazující sama na sebe smyčku neudělá.
        file_put_contents($this->in . '/cyklus.tif', substr_replace($scan, pack('V', 8), 118, 4));
        self::assertFalse(TiffStructure::of($this->in . '/cyklus.tif')->complete);
    }

    public function testChainOfEmptyTablesIsNotReadByFpdi(): void
    {
        $pdf = SyntheticPdf::build(['X']);
        preg_match('/startxref\s+(\d+)/', $pdf, $m);
        $previous = (int) $m[1];
        for ($i = 0; $i < 20_000; $i++) {
            $at = strlen($pdf);
            $pdf .= "xref\n0 0\ntrailer\n<</Root 1 0 R/Size 9/Prev {$previous}>>\n";
            $previous = $at;
        }
        $started = self::cpuTime();
        self::assertNotNull($this->single('a.pdf', $pdf . "startxref\n{$previous}\n%%EOF")['reason']);
        self::assertLessThan(3.0, self::cpuTime() - $started);
    }

    public function testSharedListOfSilentAnnotationsIsLimited(): void
    {
        $links = implode(' ', array_fill(0, 30_000, '500 0 R'));
        $pdf = SyntheticPdf::build(array_fill(0, 200, 'X'), '/Annots 499 0 R', [499 => "[{$links}]", 500 => '<</Subtype/Link/Rect[1 1 9 9]>>']);
        self::assertSame(MergeSource::TOO_LARGE, $this->single('a.pdf', $pdf)['reason']);
    }

    public function testUnreadableScanPageIsReported(): void
    {
        $this->requireImagick();
        $scan = self::tiff([[400, 600], [404, 604], [408, 608]], static fn (\Imagick $page) => self::fax($page));
        // Šířka druhé strany (značka 256) nad povolený rozměr.
        $damaged = (string) preg_replace('/\x00\x01(\x03\x00\x01\x00\x00\x00)\x94\x01\x00\x00/', "\x00\x01\x04\x00\x01\x00\x00\x00\x94\x01\x01\x00", $scan, -1, $count);
        self::assertSame(1, $count);
        $file = $this->single('sken.tif', $damaged);
        self::assertNull($file['reason']);
        self::assertCount(1, $file['missing']);
        self::assertStringContainsString('strana 2, kter', $file['missing'][0]);
        self::assertSame(1, $file['to'] - $file['from'], 'Ostatní strany se zkopírují.');
        self::assertSame(MergeSource::DAMAGED, $this->single('x.tif', "II*\0" . str_repeat('x', 50))['reason']);
        foreach ([new DocumentMergeLimits(scanFileSeconds: 0.0), new DocumentMergeLimits(convertTotalSeconds: 0.0)] as $i => $limits) {
            self::assertSame(MergeSource::TOO_LARGE, $this->single("y{$i}.tif", $scan, $limits)['reason']);
        }
    }

    public function testAnimationIsReported(): void
    {
        $this->requireImagick();
        foreach (['gif', 'webp'] as $format) {
            $animation = new \Imagick();
            foreach (['red', 'blue', 'green'] as $color) {
                $frame = new \Imagick();
                $frame->newImage(60, 80, $color);
                $frame->setImageFormat($format);
                $frame->setImageDelay(10);
                $animation->addImage($frame);
            }
            $file = $this->single('a.' . $format, $animation->getImagesBlob());
            self::assertSame([null, ['další snímky animace, vložený je jen první']], [$file['reason'], $file['missing']], $format);
        }
    }

    /** Podoba instalace na Windows: ani Poppler, ani Imagick. */
    public function testWithoutOtherProgramsOnlyScansArePlaceholders(): void
    {
        $image = imagecreatetruecolor(30, 40);
        ob_start();
        imagejpeg($image);
        $files = ['a.jpg' => (string) ob_get_clean(), 'b.pdf' => SyntheticPdf::build(['B']), 'c.pdf' => SyntheticPdf::build(['C'], compressed: true),
            'd.pdf' => SyntheticPdf::build(['D'], encryption: new SyntheticPdfEncryption('aes-256')), 'e.tif' => "II*\0" . str_repeat("\0", 20), 'f.heic' => "\0\0\0\x18ftypheic" . str_repeat("\0", 20)];
        $result = $this->merge([$this->document('0001-X', $files)], poppler: self::NO_POPPLER, imagick: false);
        self::assertSame([null, null, null, null, MergeSource::UNSUPPORTED_TYPE, MergeSource::UNSUPPORTED_TYPE], array_column($result['files'], 'reason'));
    }

    public function testRotatedPhotoAboveTheLimit(): void
    {
        $image = imagecreatetruecolor(300, 200);
        ob_start();
        imagejpeg($image);
        // EXIF s orientací 6 (fotka z telefonu na výšku).
        $exif = "Exif\0\0MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, 6, 0) . pack('N', 0);
        $jpeg = substr_replace((string) ob_get_clean(), "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif, 2, 0);
        foreach ([null, new DocumentMergeLimits(imagePixels: 1000)] as $i => $limits) {
            $result = $this->merge([$this->document("000{$i}-X", ['foto.jpg' => $jpeg])], $limits);
            self::assertSame([198, 297], $this->sizes($result['parts'][0]['path'])[2]);
        }
    }

    public function testNewerPdfNeedsNoOtherProgram(): void
    {
        $this->requirePoppler();
        $objects = [500 => '<</Type/Annot/Subtype/Widget/Rect[10 10 90 30]/T(b)/Parent 501 0 R>>', 501 => '<</FT/Tx/T(a)/V(1200)/Kids[500 0 R]>>',
            502 => '<</Type/Annot/Subtype/Stamp/F 4/Rect[100 300 260 360]/AP<</N 600 0 R>>>>', 600 => self::appearance()];
        foreach (['komprimované' => ['compressed' => true], 'hybridní' => ['hybrid' => [500, 501, 502]]] as $name => $options) {
            $result = $this->merge([$this->document($name, ['a.pdf' => SyntheticPdf::build(['OBSAH'], '/Annots[500 0 R 502 0 R]', $objects, ...$options)])]);
            self::assertSame([null, []], [$result['files'][$name . '/a.pdf']['reason'], $result['files'][$name . '/a.pdf']['missing']]);
            $pages = $this->texts($result['parts'][0]['path']);
            self::assertStringContainsString('pole „a.b“: 1200', $pages[1]);
            self::assertStringContainsString('OBSAH', $pages[2]);
            // Vzor je vždy komprimovaný soubor: hybridní tabulku čte Poppler jen částečně.
            $this->assertSamePicture($this->in . '/komprimované-a.pdf', 1, $result['parts'][0]['path'], 3);
        }
        self::assertSame(MergeSource::TOO_LARGE, $this->single('c.pdf', SyntheticPdf::build(['X'], compressed: true), new DocumentMergeLimits(convertTotalSeconds: 0.0))['reason'], 'Vyčerpaný čas balíčku.');
    }

    public function testDamagedPdfIsRepaired(): void
    {
        $this->requirePoppler();
        // Nepravdivá pozice tabulky odkazů: Poppler ji sestaví znovu.
        $pdf = (string) preg_replace('/startxref\n\d+/', "startxref\n7", SyntheticPdf::build(['OBSAH']));
        self::assertSame(MergeSource::DAMAGED, $this->single('a.pdf', $pdf)['reason']);
        $file = $this->single('a.pdf', $pdf, poppler: null);
        self::assertSame([null, ['soubor byl poškozený a před vložením se opravil, údaje z polí a poznámky nemusí být úplné']], [$file['reason'], $file['missing']]);
    }

    public function testPopplerTimeoutAndFailure(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Náhradní nástroj je skript shellu.');
        }
        $pdf = "%PDF-1.4\npoškozený";
        $started = microtime(true);
        self::assertSame(MergeSource::DAMAGED,
            $this->single('a.pdf', $pdf, new DocumentMergeLimits(convertFileSeconds: 0.3), $this->tool('exec sleep 20'))['reason']);
        self::assertLessThan(5, microtime(true) - $started);
        self::assertSame(MergeSource::DAMAGED, $this->single('b.pdf', $pdf, poppler: $this->tool('cp "$1" "$2"; exit 1'))['reason']);
        $converted = $this->in . '/hotove.pdf';
        file_put_contents($converted, SyntheticPdf::build(['OBSAH']));
        self::assertNull($this->single('c.pdf', $pdf, poppler: $this->tool("cp '{$converted}' \"\$2\""))['reason']);
        self::assertSame(MergeSource::DAMAGED,
            $this->single('d.pdf', $pdf, poppler: $this->tool("cp '{$converted}' \"\$2\"; echo 'Syntax Error: Page 2 missing' >&2"))['reason'], 'Neúplná oprava.');

        // Zrušení úlohy převod přeruší.
        $calls = 0;
        $started = microtime(true);
        $this->assertFails(DocumentMergeException::CANCELLED, fn () => $this->merge([$this->document('0001-PF', ['a.pdf' => $pdf])],
            alive: static function () use (&$calls): bool { return ++$calls < 6; }, poppler: $this->tool('exec sleep 20')));
        self::assertLessThan(5, microtime(true) - $started);
    }

    public function testLargePackageIsSplitBetweenDocuments(): void
    {
        $limits = new DocumentMergeLimits(partPages: 26);
        $result = $this->merge([
            $this->document('0001-A', ['a.pdf' => SyntheticPdf::build(['A1', 'A2'])]),
            $this->document('0002-B', ['b.pdf' => SyntheticPdf::build(['B1', 'B2', 'B3'])]),
            $this->document('0003-C', ['c1.pdf' => SyntheticPdf::build(['C1', 'C2', 'C3']), 'c2.pdf' => SyntheticPdf::build(['C4', 'C5', 'C6', 'C7'])]),
        ], limits: $limits);

        self::assertSame(['podklady-1.pdf', 'podklady-2.pdf', 'podklady-3.pdf', 'podklady-4.pdf'], array_column($result['parts'], 'name'));
        self::assertSame([1, 2, 3, 4], array_column($result['files'], 'part'));
        $first = $this->texts($result['parts'][0]['path'])[0];
        self::assertStringContainsString('Počet dílů: 4', $first);
        self::assertMatchesRegularExpression('/Díl 2 \(podklady-2\.pdf\): 0002-B/u', $first);
        self::assertMatchesRegularExpression('/Díl 4 \(podklady-4\.pdf\): 0003-C \(část\)/u', $first);
        self::assertStringContainsString('Další soubory dokladu jsou v dílu podklady-4.pdf', $this->texts($result['parts'][2]['path'])[1]);
        $last = $this->texts($result['parts'][3]['path']);
        self::assertStringContainsString('pokračování z předchozího dílu', $last[1]);
        self::assertStringContainsString('C4', $last[2]);
        $long = $this->merge([$this->document('0001-A', ['a.pdf' => SyntheticPdf::build(['A']), 'd.pdf' => SyntheticPdf::build(range('B', 'Z')), 'e.pdf' => SyntheticPdf::build(['X'])])], $limits);
        self::assertSame([1, 2, 3], array_column($long['files'], 'part'), 'Soubor nad strop dílu má vlastní díl.');
        self::assertCount(2, $this->merge([
            $this->document('0001-A', ['a.pdf' => SyntheticPdf::build(['A']), 'b.pdf' => SyntheticPdf::build(['B'])]),
        ], limits: new DocumentMergeLimits(partFiles: 1))['parts'], 'Strop otevřených souborů.');
    }

    public function testNothingRemainsWhenOnePartFails(): void
    {
        $documents = [
            $this->document('0001-A', ['a.pdf' => SyntheticPdf::build(['A1', 'A2'])]),
            $this->document('0002-B', ['b.pdf' => SyntheticPdf::build(['B1', 'B2', 'B3'])]),
        ];
        // Soubor druhého dílu zmizí, až když je první díl hotový.
        $alive = function () use ($documents): bool {
            foreach ($this->leftovers() as $file) {
                clearstatcache();
                if (filesize($this->out . '/' . $file) > 0) {
                    @unlink($documents[1]['files'][0]['path']);
                }
            }
            return true;
        };
        $this->assertFails(DocumentMergeException::FAILED, fn () => $this->merge($documents, limits: new DocumentMergeLimits(partPages: 25), alive: $alive));
        self::assertFileDoesNotExist($documents[1]['files'][0]['path']);
    }

    public function testCancellationWorksAtEveryStep(): void
    {
        $image = imagecreatetruecolor(30, 40);
        ob_start();
        imagepng($image);
        $documents = [$this->document('0001-A', ['a.png' => (string) ob_get_clean(), 'b.pdf' => SyntheticPdf::build(array_fill(0, 60, 'B'))])];
        $total = 0;
        $this->clean($this->merge($documents, alive: static function () use (&$total): bool { $total++; return true; }));
        self::assertGreaterThan(7, $total);
        for ($stop = 1; $stop <= $total; $stop++) {
            $calls = 0;
            $this->assertFails(DocumentMergeException::CANCELLED,
                fn () => $this->merge($documents, alive: static function () use (&$calls, $stop): bool { return ++$calls < $stop; }));
        }
    }

    public function testLimitsStopTheWholePdf(): void
    {
        $documents = [$this->document('0001-A', ['a.pdf' => SyntheticPdf::build(['A'])])];
        $this->assertFails(DocumentMergeException::TOO_LARGE, fn () => $this->merge($documents, maxBytes: 100));
        // Vstup se vejde, hotové PDF s titulní stranou už ne.
        $this->assertFails(DocumentMergeException::TOO_LARGE, fn () => $this->merge($documents, maxBytes: (int) filesize($documents[0]['files'][0]['path'])));

        $limits = new DocumentMergeLimits();
        self::assertSame($limits, $limits->within(null));
        self::assertSame([100 * self::MB, 200 * self::MB], [$limits->within(480 * self::MB)->partCost, $limits->within(480 * self::MB)->fileCost]);
        self::assertLessThan(100 * self::MB, $limits->within(200 * self::MB)->fileCost);
        self::assertNull($limits->within(70 * self::MB));
    }

    /** @param array<string,string> $files */
    private function document(string $folder, array $files): array
    {
        $out = [];
        foreach ($files as $name => $bytes) {
            $path = $this->in . '/' . $folder . '-' . str_replace('/', '-', $name);
            file_put_contents($path, $bytes);
            $out[] = ['path' => $path, 'entry' => $folder . '/' . $name];
        }
        return ['folder' => $folder, 'title' => 'Doklad ' . $folder, 'lines' => [['K doložení', '1 200,00 Kč']], 'files' => $out];
    }

    /** @param list<array<string,mixed>> $documents */
    private function merge(array $documents, ?DocumentMergeLimits $limits = null, ?\Closure $alive = null, ?string $poppler = self::NO_POPPLER, int $maxBytes = 500 * self::MB, ?bool $imagick = null): array
    {
        $service = new DocumentMergeService(new MergeSourcePreparer(new PopplerPdfConverter($poppler), new ImagickPdfWriter($imagick)));
        return $service->merge(['title' => 'Podklady k vyúčtování', 'lines' => [['Období', '2026']], 'checklist' => [['Doklady bez originálu', 2, '5, 7']]],
            $documents, $this->out, $maxBytes, $alive ?? static fn (): bool => true, $limits ?? new DocumentMergeLimits());
    }

    /** @return array{reason:?string, signed:bool, part:int, from:int, to:int} */
    private function single(string $name, string $bytes, ?DocumentMergeLimits $limits = null, ?string $poppler = self::NO_POPPLER, ?bool $imagick = null): array
    {
        $before = $this->leftovers();
        $result = $this->merge([$this->document('0001-X', [$name => $bytes])], $limits, poppler: $poppler, imagick: $imagick);
        $this->clean($result, $before);
        return $result['files']['0001-X/' . $name];
    }

    /** @param list<string> $before soubory předchozího běhu */
    private function clean(array $result, array $before = []): void
    {
        foreach ($result['parts'] as $part) {
            unlink($part['path']);
        }
        self::assertSame($before, $this->leftovers());
    }

    private function assertFails(string $reason, \Closure $run): void
    {
        try {
            $run();
        } catch (DocumentMergeException $e) {
            self::assertSame($reason, $e->reason, (string) $e->getPrevious());
            self::assertSame([], $this->leftovers(), 'Po chybě nesmí zůstat žádný soubor.');
            return;
        }
        self::fail('Skládání mělo skončit důvodem ' . $reason . '.');
    }

    /** @return list<string> */
    private function leftovers(): array
    {
        return array_values(array_diff(scandir($this->out) ?: [], ['.', '..']));
    }

    /** @return list<string> */
    private function texts(string $path): array
    {
        return array_map(static fn ($page): string => (string) preg_replace('/\s+/u', ' ', $page->getText()), (new Parser())->parseFile($path)->getPages());
    }

    /** @return list<array{0:int,1:int}> rozměry stran v mm */
    private function sizes(string $path): array
    {
        return array_map(static function ($page): array {
            $box = $page->getDetails()['MediaBox'];
            return [(int) round($box[2] * 25.4 / 72), (int) round($box[3] * 25.4 / 72)];
        }, (new Parser())->parseFile($path)->getPages());
    }

    private function picture(string $path, int $page): \GdImage
    {
        $target = $this->in . '/obraz-' . bin2hex(random_bytes(4));
        exec('pdftoppm -png -cropbox -r 36 -singlefile -f ' . $page . ' -l ' . $page . ' ' . escapeshellarg($path) . ' ' . escapeshellarg($target) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
        $image = imagecreatefrompng($target . '.png');
        self::assertNotFalse($image);
        return $image;
    }

    /** Počet bodů, které se na dvou stranách zřetelně liší; vyhlazené hrany se nepočítají. */
    private function difference(string $a, int $pageA, string $b, int $pageB): int
    {
        [$first, $second] = [$this->picture($a, $pageA), $this->picture($b, $pageB)];
        self::assertEqualsWithDelta(imagesx($first), imagesx($second), 1);
        self::assertEqualsWithDelta(imagesy($first), imagesy($second), 1);
        $count = 0;
        for ($y = 1; $y < min(imagesy($first), imagesy($second)) - 1; $y++) {
            for ($x = 1; $x < min(imagesx($first), imagesx($second)) - 1; $x++) {
                $near = false;
                foreach ([[0, 0], [1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
                    $near = $near || self::close(imagecolorat($first, $x, $y), imagecolorat($second, $x + $dx, $y + $dy));
                }
                $count += $near ? 0 : 1;
            }
        }
        return $count;
    }

    private static function close(int $a, int $b): bool
    {
        return abs(($a >> 16 & 255) - ($b >> 16 & 255)) < 60 && abs(($a >> 8 & 255) - ($b >> 8 & 255)) < 60 && abs(($a & 255) - ($b & 255)) < 60;
    }

    private function assertSamePicture(string $original, int $originalPage, string $copy, int $copyPage): void
    {
        self::assertLessThan(20, $this->difference($original, $originalPage, $copy, $copyPage), 'Kopie strany vypadá jinak než originál.');
    }

    private function tool(string $script): string
    {
        $path = $this->in . '/nastroj-' . bin2hex(random_bytes(4));
        file_put_contents($path, "#!/bin/sh\n{$script}\n");
        chmod($path, 0700);
        return $path;
    }

    private function requireImagick(): void
    {
        if (!class_exists(\Imagick::class)) {
            self::markTestSkipped('Imagick není nainstalovaný.');
        }
    }

    private function requirePoppler(): void
    {
        exec('command -v pdfunite 2>&1', $output, $code);
        if ($code !== 0) {
            self::markTestSkipped('Poppler není nainstalovaný.');
        }
    }
}
