<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftRestorePlanner;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReceiptCandidates;
use MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard;
use PHPUnit\Framework\TestCase;

/**
 * Postavení, se kterým strážce volby daru posuzuje koncept, má jediný zdroj: NonprofitGiftElectionGuard::electionProfile().
 * Volá ho potvrzení (assertRevision, kontrola proti souhrnu výsledku), nabídka přijetí i náhled obnovy konceptu. Nabídka
 * dřív předávala doložený druh organizace (`asserted`), potvrzení u ruční metody `documented`: nabídka pak mohla nabídnout
 * přijetí, které potvrzení odmítne. Kontrola jde po tokenech kódu (komentář ji nesplní).
 */
final class J6GiftElectionProfileGuardTest extends TestCase
{
    public function testOfferRestoreAndConfirmationUseTheSameElectionProfile(): void
    {
        self::assertTrue(self::calls(new \ReflectionMethod(J6ReceiptCandidates::class, 'read'), 'electionProfile'), 'Nabídka přijetí');
        self::assertTrue(self::calls(new \ReflectionMethod(J6DraftRestorePlanner::class, 'plan'), 'electionProfile'), 'Náhled obnovy');
        self::assertTrue(self::calls(new \ReflectionMethod(NonprofitGiftElectionGuard::class, 'assertRevision'), 'electionProfile'), 'Potvrzení');
    }

    /** Volá metoda `$target` staticky (`Třída::cíl(` nebo `self::cíl(`)? */
    private static function calls(\ReflectionMethod $method, string $target): bool
    {
        $lines = file((string) $method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $tokens = array_values(array_filter(token_get_all("<?php\n" . $source),
            static fn (mixed $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== $target) continue;
            $previous = $tokens[$index - 1] ?? null;
            if (is_array($previous) && $previous[0] === T_DOUBLE_COLON && ($tokens[$index + 1] ?? null) === '(') return true;
        }
        return false;
    }
}
