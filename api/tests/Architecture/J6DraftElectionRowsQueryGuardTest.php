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

    /** Počty uložených rozhodnutí podle činnosti čtou jen záznamy období, ne celou tabulku (EXPLAIN bez vynucení dal ALL nad 220 000 záznamy). */
    public function testPeriodRecordCountsStayInThePeriodByIndex(): void
    {
        foreach (['dependents', 'cohorts'] as $method) {
            self::assertStringContainsString('nonprofit_tax_period_records r FORCE INDEX (ix_ntpr_state) WHERE r.supplier_id=? AND r.period_id=?',
                self::sqlOf(new \ReflectionMethod(\MyInvoice\Repository\NonprofitTaxPeriodRecordRepository::class, $method)), $method);
        }
        self::assertStringContainsString('nonprofit_tax_period_records r FORCE INDEX (ix_ntpr_state) WHERE r.supplier_id=? AND r.period_id=?',
            self::sqlOf(new \ReflectionMethod(\MyInvoice\Repository\NonprofitTaxPeriodRecordRepository::class, 'head')), 'head');
        $page = self::sqlOf(new \ReflectionMethod(\MyInvoice\Repository\NonprofitTaxPeriodRecordRepository::class, 'page'));
        self::assertMatchesRegularExpression('/nonprofit_tax_period_records r FORCE INDEX \(.*\) LEFT JOIN/', $page, 'page');
        foreach (['ix_ntpr_state', 'uq_ntpr_version'] as $index) self::assertStringContainsString($index, $page, 'page');
    }

    /** Pravidlo „platí nejvyšší verze klíče“ má jediné znění v úložišti záznamů; opis jinde by se při změně klíče nebo stavů rozešel. */
    public function testValidPeriodRecordVersionHasOneDefinition(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') continue;
            $code = (string) file_get_contents($file->getPathname());
            if (!str_contains($code, 'nonprofit_tax_period_records')) continue;
            $count = preg_match_all('/\bversion_no\s*(?:>|<)|MAX\(\s*(?:\w+\.)?version_no|ORDER\s+BY[^\'";]*\bversion_no/i', $code);
            if ($count > 0) $found[$file->getBasename('.php')] = $count;
        }
        // Druhý výskyt je řazení historie jednoho klíče (history()), platnou verzi neurčuje.
        self::assertSame(['NonprofitTaxPeriodRecordRepository' => 2], $found);
    }

    /**
     * Řádky snímku podle rozsahu klíče z dnešního deníku (bez průchodu snímkem a bez kontroly klíče) jsou správné jen nad
     * konceptem, jehož podklady odpovídají deníku. Čtou je tři místa. Nabídka přijetí před nimi ověří zastarání konceptu
     * (J6DraftSourceStaleness::assertCurrent), nebo převezme ověření v lhůtě. Ověření šablony skupiny (J6GroupTemplateCheck)
     * pracuje jen s nalezenými řádky (ověřené řádky snímku, správné i nad zastaralým konceptem) a chybějící řádek ověří
     * zastaráním hned po čtení (409), než dávku odmítne. Stejně rozhodnutí uložená k období (J6PeriodRecordService: zadané
     * řádky a výpis zaniklých; J6PeriodRecordsHttpTest::testStaleDraftDoesNotReportMovedRowAsVanished,
     * testVanishedPagesCarryTheSourceCheck). Strážce hlídá jen místo a pořadí; podmínku lhůty a nové ověření
     * chybějícího řádku drží integrační testy v J6WorkspaceReadHttpTest (testReceiptOfferChecksSourcesOncePerLoadWhileTheCheckIsValid,
     * testReceiptOfferRechecksSourcesBeforeRowNotFound) a J6SourceGroupsHttpTest::testCheckStaysWithinTheChunkBudgetAndDetectsStaleSources.
     */
    public function testRowsByLineAreReadOnlyAfterTheDraftSourceCheck(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        // Volání `->rowsByLine(` bez ohledu na název proměnné (služba snímku i řádky konceptu).
        $sites = ['new J6DraftElectionRows(' => [], '->rowsByLine(' => []];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') continue;
            $code = self::code((string) file_get_contents($file->getPathname()));
            foreach (array_keys($sites) as $needle) {
                if (str_contains($code, $needle)) $sites[$needle][] = basename($file->getPathname());
            }
        }
        foreach ($sites as &$files) sort($files);
        unset($files);
        self::assertSame(['new J6DraftElectionRows(' => ['J6ReceiptCandidates.php'], '->rowsByLine(' => ['J6DraftElectionRows.php', 'J6FundingTakeover.php', 'J6GroupTemplateCheck.php', 'J6PeriodFundingService.php', 'J6PeriodRecordService.php', 'J6ReceiptCandidates.php']], $sites);

        // Převzetí čerpání ověří podklady před výpočtem plánu v náhledu i pod zámkem v zápisu.
        foreach (['plan', 'write'] as $method) {
            $code = $this->method(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6FundingTakeover::class, $method);
            self::assertMatchesRegularExpression('/->staleness->assertCurrent\(\$draft\);.*->computed\(/s', $code, $method);
            self::assertSame(1, substr_count($code, '->computed('), $method);
        }

        $missing = 'if (count($found) !== count($lines)) $this->staleness->assertCurrent($draft);';
        // Výpis zaniklých ověří podklady jednou za průchod: další stránky nesou ověření v lhůtě, neplatné se zahodí před podmínkou.
        $listed = 'if ($check !== null && !$this->isChecked($context, $check)) $check = null; '
            . 'if ($gone !== [] && $check === null) { $this->staleness->assertCurrent($draft);';
        foreach ([[\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6GroupTemplateCheck::class, 'rows', $missing],
            [\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PeriodRecordService::class, 'rows', $missing],
            [\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PeriodRecordService::class, 'vanished', $listed]] as [$class, $method, $check]) {
            $this->assertRechecksMissingRows($class, $method, $check);
        }

        // Fondy a vazby období chybějící řádek neodmítají, ale vypíší jako zaniklý: podklady proto ověří vstup služby před čtením.
        // Zápis místo toho přijme jen ověření z náhledu v lhůtě. Seznam k odsouhlasení (missing) počítá náhled a potvrzení, které
        // deník porovnávají se snímkem samy.
        $funding = \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PeriodFundingService::class;
        foreach (['plan' => ['$this->staleness->assertCurrent($draft);', '$this->evaluate('], 'takePlan' => ['$this->staleness->assertCurrent($draft);', '$this->supports('],
            'write' => ['throw self::expired();', '$this->evaluate(']] as $method => [$check, $reads]) {
            $body = $this->method($funding, $method);
            self::assertNotFalse(strpos($body, $check), $method);
            self::assertNotFalse(strpos($body, $reads), $method);
            self::assertLessThan(strpos($body, $reads), strpos($body, $check), $method . ' ověří podklady dřív, než je čte.');
        }

        $read = new \ReflectionMethod(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReceiptCandidates::class, 'read');
        $lines = file((string) $read->getFileName());
        $code = self::code("<?php\n" . implode('', array_slice($lines, $read->getStartLine() - 1, $read->getEndLine() - $read->getStartLine() + 1)));
        // Úvodní ověření v bloku podmínky lhůty (ne opakované ověření v uzávěru pro chybějící řádek) před čtením snímku.
        $check = strpos($code, 'if ($verified) { $this->staleness->assertCurrent($draft);');
        $run = strpos($code, '$memo->run(');
        $rows = strpos($code, 'new J6DraftElectionRows(');
        self::assertNotFalse($check, 'Nabídka přijetí ověřuje zastarání konceptu v bloku podmínky lhůty.');
        self::assertNotFalse($run);
        self::assertNotFalse($rows);
        self::assertLessThan($run, $check, 'Ověření zastarání předchází čtení řádků snímku.');
        self::assertLessThan($rows, $run);
    }

    /** Kód jedné metody bez komentářů. */
    private function method(string $class, string $method): string
    {
        $reflection = new \ReflectionMethod($class, $method);
        $lines = file((string) $reflection->getFileName());
        return self::code("<?php\n" . implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)));
    }

    /** Metoda čte řádky podle rozsahu jednou a chybějící řádek hned ověří proti dnešnímu deníku. */
    private function assertRechecksMissingRows(string $class, string $method, string $check): void
    {
        $code = $this->method($class, $method);
        $found = strpos($code, '$found = $this->scan->rowsByLine(');
        $recheck = strpos($code, $check);
        self::assertNotFalse($found, $class . '::' . $method);
        self::assertNotFalse($recheck, $class . '::' . $method . ' ověří zastarání, když řádek ve snímku chybí.');
        self::assertLessThan($recheck, $found);
        self::assertSame(1, substr_count($code, '->rowsByLine('));
        self::assertStringNotContainsString('return', substr($code, $found, $recheck - $found), $class . '::' . $method . ' nevrátí řádky dřív, než ověří zastarání.');
    }

    /** Kód souboru bez komentářů, bílé znaky mezi tokeny jako jedna mezera. */
    private static function code(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
            $code .= !is_array($token) ? $token : ($token[0] === T_WHITESPACE ? ' ' : $token[1]);
        }
        return $code;
    }

    /** Řetězce (SQL) v kódu metody bez komentářů, i části řetězců s proměnnou. */
    private static function sqlOf(\ReflectionMethod $method): string
    {
        $lines = file((string) $method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $sql = '';
        foreach (token_get_all("<?php\n" . $source) as $token) {
            if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) $sql .= ' ' . preg_replace('/\s+/', ' ', $token[1]);
        }
        return $sql;
    }
}
