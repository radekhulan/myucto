<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Architecture;

use MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction;
use PHPUnit\Framework\TestCase;

/**
 * Souhrn skupin, seznam řádků skupiny a ověření šablony skupiny (#402 bod 6) čtou koncept a manifest jednou na volání
 * a rozhodnutí po chuncích (ověření: rozhodnuté řádky dávky); revizi konceptu proto ověří až po průchodu (J6AssessmentDraftQueryService::assertCurrent). Bez toho by uložení
 * rozhodnutí v jiné záložce během průchodu dalo souhrn smíchaný ze dvou revizí s kurzorem staré revize. Souběh v jednom
 * procesu integrační test nenasimuluje, proto strážce pořadí v kódu akcí (komentář ho nesplní); chování samotného
 * ověření drží J6SourceGroupsHttpTest::testRevisionChangedDuringTheWalkIsAConflict.
 */
final class J6SourceGroupRevisionGuardTest extends TestCase
{
    public function testGroupRoutesCheckTheRevisionAfterTheWalk(): void
    {
        foreach (['sourceGroups' => 'groupScan->summary(', 'sourceGroupRows' => 'groupScan->rows(', 'sourceGroupCheck' => 'groupCheck->check('] as $method => $walk) {
            $code = self::code(new \ReflectionMethod(J6NonprofitTaxAction::class, $method));
            $chunks = strpos($code, '$this->queries->sourceChunks($context)');
            $scan = strpos($code, '$this->' . $walk);
            $check = strpos($code, '$this->queries->assertCurrent($context);');
            $result = strpos($code, 'return [');
            self::assertNotFalse($chunks, $method);
            self::assertNotFalse($scan, $method);
            self::assertNotFalse($check, $method . ' ověřuje revizi konceptu.');
            self::assertNotFalse($result, $method);
            self::assertLessThan($check, $scan, $method . ': ověření revize až po průchodu.');
            self::assertLessThan($result, $check, $method . ': ověření revize před odpovědí.');
        }
    }

    /** Kód metody bez komentářů. */
    private static function code(\ReflectionMethod $method): string
    {
        $lines = file((string) $method->getFileName());
        $source = "<?php\n" . implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
            $out .= is_array($token) ? $token[1] : $token;
        }
        return $out;
    }
}
