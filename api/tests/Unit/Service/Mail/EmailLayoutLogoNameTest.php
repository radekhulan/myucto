<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Mail;

use MyInvoice\Service\Mail\Mailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Volba `email_logo_show_name`: název firmy vedle loga v hlavičce e-mailu.
 * Skrýt se smí jen vedle loga, které se opravdu zobrazí.
 */
final class EmailLayoutLogoNameTest extends TestCase
{
    private const NAME = 'Syntetická značka';
    private const LOGO = ['logo_path' => 'storage/supplier-logos/sup-1.png', 'logo_display_width' => 96, 'logo_display_height' => 48];

    /** @param array<string,mixed> $supplier */
    #[DataProvider('headers')]
    public function testNameInHeader(array $supplier, bool $expected): void
    {
        $html = $this->render($supplier);
        self::assertSame($expected, str_contains($html, 'line-height:1.2;">' . self::NAME . '</div>'));
        // Slogan volba neřídí.
        self::assertStringContainsString('margin-top:2px;">Slogan</div>', $html);
    }

    /** @return iterable<string,array{array<string,mixed>,bool}> */
    public static function headers(): iterable
    {
        yield 'logo, volba zapnutá' => [self::LOGO + ['email_logo_show_name' => true], true];
        yield 'logo, volba vypnutá' => [self::LOGO + ['email_logo_show_name' => false], false];
        yield 'logo, vypnutá hodnotou z databáze' => [self::LOGO + ['email_logo_show_name' => 0], false];
        yield 'logo, kontext bez volby' => [self::LOGO, true];
        yield 'bez loga' => [['logo_path' => null, 'email_logo_show_name' => false], true];
        yield 'soubor loga chybí' => [
            ['logo_path' => 'storage/supplier-logos/sup-1.png', 'logo_display_width' => null, 'email_logo_show_name' => false], true,
        ];
    }

    public function testHiddenNameStaysInAltTextAndFooter(): void
    {
        $html = $this->render(self::LOGO + ['email_logo_show_name' => false]);
        self::assertStringContainsString('alt="' . self::NAME . '"', $html);
        self::assertSame(2, substr_count($html, self::NAME), 'Název má zůstat v alternativním textu loga a v patičce.');
    }

    /** @param array<string,mixed> $supplier */
    private function render(array $supplier): string
    {
        $mailer = (new \ReflectionClass(Mailer::class))->newInstanceWithoutConstructor();
        $twig = (new \ReflectionMethod(Mailer::class, 'sandboxedTwig'))->invoke($mailer);
        return $twig->createTemplate("{% extends '_layout.html.twig' %}{% block content %}Obsah{% endblock %}")->render([
            'locale' => 'cs',
            'subject' => 'Test',
            'supplier' => $supplier + [
                'company_name' => 'Synteticka s.r.o.', 'display_name' => self::NAME, 'tagline' => 'Slogan',
                'email_branding_enabled' => true,
            ],
        ]);
    }
}
