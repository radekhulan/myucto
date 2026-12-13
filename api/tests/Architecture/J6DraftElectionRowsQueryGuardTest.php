<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftElectionRows;
use PHPUnit\Framework\TestCase;

/**
 * Debety účtu fondu pro nabídku přijetí (J6DraftElectionRows::fundDebitLines) se čtou jen v rozsahu zápisů období
 * po indexu (firma, účet, zápis), ne přes debety všech let s filtrem období až ve spojení. Plán ověřený EXPLAIN na měřicí
 * databázi (range na ix_jel_closing_by_account, zápis eq_ref); hranice rozsahu jsou dvě čtení indexu (firma, období).
 * Kontrola jde po řetězcích SQL v kódu metody (komentář ji nesplní).
 */
final class J6DraftElectionRowsQueryGuardTest extends TestCase
{
    public function testFundDebitLinesAreBoundedToThePeriodByIndex(): void
    {
        $sql = self::sqlOf(new \ReflectionMethod(J6DraftElectionRows::class, 'fundDebitLines'));
        self::assertStringContainsString('FORCE INDEX (ix_jel_closing_by_account)', $sql);
        self::assertMatchesRegularExpression('/f\.entry_id BETWEEN \? AND \?/', $sql, 'Debety jen v rozsahu id zápisů období.');
        self::assertMatchesRegularExpression('/period_id=\? ORDER BY id LIMIT 1/', $sql, 'První zápis období po indexu.');
        self::assertMatchesRegularExpression('/period_id=\? ORDER BY id DESC LIMIT 1/', $sql, 'Poslední zápis období po indexu.');
    }

    /** Řetězce (SQL) v kódu metody bez komentářů. */
    private static function sqlOf(\ReflectionMethod $method): string
    {
        $lines = file((string) $method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $sql = '';
        foreach (token_get_all("<?php\n" . $source) as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) $sql .= ' ' . preg_replace('/\s+/', ' ', $token[1]);
        }
        return $sql;
    }
}
