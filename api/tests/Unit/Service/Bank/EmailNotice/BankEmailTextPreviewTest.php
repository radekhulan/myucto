<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank\EmailNotice;

use MyInvoice\Service\Bank\EmailNotice\BankEmailTextPreview;
use PHPUnit\Framework\TestCase;

final class BankEmailTextPreviewTest extends TestCase
{
    public function testHtmlFallsBackToReadableTextWithRowsAndNoEmbeddedResources(): void
    {
        $html = '<head><title>Metadatový titulek</title></head><style>Vzhled stránky</style>'
            . '<p>Bankovní avízo</p><table><tr><td>Částka</td><td>50&nbsp;EUR</td></tr>'
            . '<tr><td>Účet</td><td>Test</td></tr></table><img src="https://example.invalid/pixel.png">';
        $preview = BankEmailTextPreview::limit(BankEmailTextPreview::fromBody('', $html));
        self::assertSame("Bankovní avízo\n\nČástka 50 EUR\n\nÚčet Test", $preview['text']);
        self::assertFalse($preview['truncated']);
    }

    public function testPlainTextTakesPrecedenceAndUsesValidUtf8AtByteLimit(): void
    {
        $text = "První odstavec\r\n\r\nDruhý \u{202E}odstavec.\n" . str_repeat('ž', 6_000);
        $preview = BankEmailTextPreview::limit(BankEmailTextPreview::fromBody($text, '<p>Jiná MIME část</p>'));
        self::assertTrue($preview['truncated']);
        self::assertTrue(mb_check_encoding($preview['text'], 'UTF-8'));
        self::assertLessThanOrEqual(8_192, strlen($preview['text']));
        self::assertStringStartsWith("První odstavec\n\nDruhý odstavec.\n", $preview['text']);
    }
}
