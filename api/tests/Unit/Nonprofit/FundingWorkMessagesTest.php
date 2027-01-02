<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Unit\Nonprofit;

use MyInvoice\I18n\ErrorCatalog;
use PHPUnit\Framework\TestCase;

/** Každá hláška průběžného čerpání, kterou uvidí uživatel, má anglický překlad. */
final class FundingWorkMessagesTest extends TestCase
{
    /** Důvody zapisované do historie a začátky skládaných hlášek, jejichž celek se ověřuje zvlášť. */
    private const NOT_MESSAGES = ['Náklady zdroje se nově berou z dimenzí.', 'Změna zdroje ruční částce ubrala.', 'Zdroj už nebere náklady z dimenzí.',
        'Náklad už čerpá zdroj s ručními vazbami.', 'Náklad už z dimenzí čerpá jiný zdroj.'];

    public function testEveryMessageIsTranslated(): void
    {
        $root = dirname(__DIR__, 3) . '/src/';
        $files = [$root . 'Action/Nonprofit/FundingWorkAction.php', ...(glob($root . 'Service/Nonprofit/Funding/Work/*.php') ?: [])];
        $messages = [];
        foreach ($files as $file) {
            // Vnitřní kontroly programátora uživatel nevidí.
            $code = preg_replace('/new \\\\(?:InvalidArgument|Logic)Exception\([^;]*;/', ';', (string) file_get_contents($file));
            foreach (token_get_all((string) $code) as $token) {
                if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) continue;
                $text = substr($token[1], 1, -1);
                if (preg_match('/^\p{Lu}[\p{Ll} ].* .*(?:\.|: )$/u', $text) === 1) $messages[$text] = basename($file);
            }
        }
        $messages = array_diff_key($messages, array_flip(self::NOT_MESSAGES));
        self::assertGreaterThan(90, count($messages), 'Hledání hlášky našlo.');
        foreach (['Náklad už čerpá zdroj s ručními vazbami. Volné zbývá: ', 'Náklad už z dimenzí čerpá jiný zdroj. Volné zbývá: '] as $text) $messages[$text] = 'capacityExceeded';
        $missing = array_filter($messages, static fn(string $file, string $text): bool => ErrorCatalog::lookup($text . (str_ends_with($text, ': ') ? '1' : ''), 'en') === $text . (str_ends_with($text, ': ') ? '1' : ''), ARRAY_FILTER_USE_BOTH);
        self::assertSame([], $missing);
    }
}
