<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Document;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Document\DocumentException;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Document\ZipImporter;
use PHPUnit\Framework\TestCase;

final class ZipImporterTest extends TestCase
{
    private string $tmpZip;

    protected function setUp(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('ext-zip není dostupné');
        }
        $this->tmpZip = (string) tempnam(sys_get_temp_dir(), 'ziptest') . '.zip';
    }

    protected function tearDown(): void
    {
        if (isset($this->tmpZip) && is_file($this->tmpZip)) @unlink($this->tmpZip);
    }

    private function importer(int $maxBytes = 50 * 1024 * 1024): ZipImporter
    {
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturnCallback(
            static fn(string $key, mixed $default = null) => $key === 'documents.max_file_bytes' ? $maxBytes : $default
        );
        return new ZipImporter(new DocumentStorage($config));
    }

    /** @param array<string,string> $entries name => content */
    private function makeZip(array $entries): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->tmpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }

    public function testExtractsFilesAndReconstructsFolders(): void
    {
        $this->makeZip([
            'readme.txt'        => 'hello',
            'sub/a.txt'         => 'aaa',
            'sub/deep/b.txt'    => 'bbb',
        ]);
        $entries = $this->importer()->extract($this->tmpZip)['entries'];

        // Indexuj podle názvu souboru pro stabilní asserty.
        $byName = [];
        foreach ($entries as $e) $byName[$e['name']] = $e;

        self::assertCount(3, $entries);
        self::assertSame([], $byName['readme.txt']['segments']);
        self::assertSame('hello', $byName['readme.txt']['bytes']);
        self::assertSame(['sub'], $byName['a.txt']['segments']);
        self::assertSame(['sub', 'deep'], $byName['b.txt']['segments']);
        self::assertSame('bbb', $byName['b.txt']['bytes']);
    }

    public function testSkipsDirectoryEntries(): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->tmpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addEmptyDir('emptyfolder');
        $zip->addFromString('emptyfolder/file.txt', 'x');
        $zip->close();

        $entries = $this->importer()->extract($this->tmpZip)['entries'];
        self::assertCount(1, $entries);
        self::assertSame('file.txt', $entries[0]['name']);
        self::assertSame(['emptyfolder'], $entries[0]['segments']);
    }

    public function testRejectsZipSlipPath(): void
    {
        $this->makeZip(['../escape.txt' => 'evil']);
        $this->expectException(DocumentException::class);
        $this->expectExceptionMessageMatches('/nebezpe/i');
        $this->importer()->extract($this->tmpZip);
    }

    /**
     * Soubor nad limit jednoho dokumentu import nezastaví: nerozbalí se, vrátí se mezi
     * přeskočenými s důvodem a velikostí a ostatní soubory archivu projdou.
     */
    public function testSkipsEntryOverSizeLimitAndKeepsTheRest(): void
    {
        $this->makeZip(['big.bak' => random_bytes(1024), 'sub/small.txt' => 'abc']);
        $result = $this->importer(512)->extract($this->tmpZip);

        self::assertSame(['small.txt'], array_column($result['entries'], 'name'));
        self::assertSame([['name' => 'big.bak', 'reason' => 'file_too_large', 'size' => 1024]], $result['skipped']);
    }

    /** Dekompresní bomba zastaví celý archiv, i když by se soubor pro velikost jen přeskočil. */
    public function testCompressionBombStillRejectsWholeArchive(): void
    {
        $this->makeZip(['bomb.txt' => str_repeat('A', 4 * 1024 * 1024), 'small.txt' => 'abc']);
        try {
            $this->importer(1024 * 1024)->extract($this->tmpZip);
            self::fail('Dekompresní bomba prošla.');
        } catch (DocumentException $e) {
            self::assertSame('zip_bomb', $e->errorCode);
        }
    }

    /** Archiv s víc soubory, než je strop, zastaví celý import dál. */
    public function testTooManyEntriesStillRejectsWholeArchive(): void
    {
        $entries = [];
        for ($i = 0; $i <= 5000; $i++) {
            $entries["f{$i}.txt"] = 'x';
        }
        $this->makeZip($entries);
        try {
            $this->importer()->extract($this->tmpZip);
            self::fail('Archiv s příliš mnoha soubory prošel.');
        } catch (DocumentException $e) {
            self::assertSame('zip_too_many', $e->errorCode);
        }
    }

    public function testNestedZipIsKeptNotRecursed(): void
    {
        // Vnořený .zip se vrátí jako jeden soubor (nerozbalujeme rekurzivně).
        $inner = (string) tempnam(sys_get_temp_dir(), 'inner') . '.zip';
        $iz = new \ZipArchive();
        $iz->open($inner, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $iz->addFromString('x.txt', 'y');
        $iz->close();

        $this->makeZip(['nested.zip' => (string) file_get_contents($inner)]);
        @unlink($inner);

        $entries = $this->importer()->extract($this->tmpZip)['entries'];
        self::assertCount(1, $entries);
        self::assertSame('nested.zip', $entries[0]['name']);
    }
}
