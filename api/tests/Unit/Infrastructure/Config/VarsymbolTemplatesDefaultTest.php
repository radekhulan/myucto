<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Infrastructure\Config;

use MyInvoice\Infrastructure\Config\Config;
use PHPUnit\Framework\TestCase;

/**
 * Výchozí šablony čísla dokladu.
 *
 * ENV-only instalace má prázdný `cfg.php` (`return [];`). Bez výchozích šablon v `Config`
 * neměl generátor čísla z čeho vystavit první fakturu, dokud si firma číslování sama
 * nenastavila, a vystavení skončilo chybou.
 */
final class VarsymbolTemplatesDefaultTest extends TestCase
{
    private string $tmpRoot;

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir() . '/myinvoice-varsymbol-' . bin2hex(random_bytes(6));
        mkdir($this->tmpRoot, 0700, true);
        file_put_contents($this->tmpRoot . '/cfg.php', "<?php\n\nreturn [];\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->tmpRoot . '/cfg.php');
        @rmdir($this->tmpRoot);
    }

    public function testEmptyConfigGetsDefaultTemplatesForEveryDocumentType(): void
    {
        $config = Config::load($this->tmpRoot);

        self::assertSame('{YY}{MM}{CCC}', $config->get('varsymbol.templates.invoice'));
        self::assertSame('9{YY}{MM}{CCC}', $config->get('varsymbol.templates.proforma'));
        self::assertSame('7{YY}{MM}{CCC}', $config->get('varsymbol.templates.credit_note'));
    }

    public function testExplicitTemplateWinsAndOthersKeepDefaults(): void
    {
        file_put_contents(
            $this->tmpRoot . '/cfg.php',
            "<?php\n\nreturn ['varsymbol' => ['templates' => ['invoice' => 'FA{YYYY}{CCCC}']]];\n"
        );

        $config = Config::load($this->tmpRoot);

        self::assertSame('FA{YYYY}{CCCC}', $config->get('varsymbol.templates.invoice'));
        self::assertSame('9{YY}{MM}{CCC}', $config->get('varsymbol.templates.proforma'));
    }

    /** Ukázkový soubor a výchozí hodnoty nesmí rozjet, jinak se každému dokumentuje něco jiného. */
    public function testDefaultsMatchSampleConfig(): void
    {
        $sample = require dirname(__DIR__, 5) . '/cfg.sample.php';
        $config = Config::load($this->tmpRoot);

        self::assertSame($sample['varsymbol']['templates'], $config->get('varsymbol.templates'));
    }
}
