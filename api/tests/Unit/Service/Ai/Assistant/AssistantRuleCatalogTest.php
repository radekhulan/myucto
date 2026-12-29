<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Ai\Assistant;

use MyInvoice\Bootstrap;
use MyInvoice\Service\Ai\Assistant\AssistantRuleCatalog;
use MyInvoice\Service\Ai\Assistant\AssistantCodeMessages;
use MyInvoice\Service\Ai\Assistant\AssistantToolbox;
use MyInvoice\Service\Ai\Assistant\ManualSearchService;
use PHPUnit\Framework\TestCase;

final class AssistantRuleCatalogTest extends TestCase
{
    public function testPublishedRulesMatchCodeTestsAndManual(): void
    {
        $root = Bootstrap::rootDir();
        $definitions = require $root . '/api/resources/assistant/rule-definitions.php';
        $expected = require $root . '/api/resources/assistant/rule-attestation.php';
        $actual = AssistantRuleCatalog::fingerprints($root, $definitions, true);
        self::assertSame($expected, $actual, 'Změnu ověřte proti pravidlu a jeho manuálu. Otisk vypíše tools/generateAssistantRuleCatalog.php --print.');

        $rules = new AssistantRuleCatalog();
        self::assertTrue($rules->status()['available']);
        $cases = [
            'Co udělá Vyhodnotit?' => 'automation.bank_evaluation',
            'Banka mi vrací cross_currency.' => 'bank.cross_currency_payment',
            'Proč hlásí cross_currency_manual_only?' => 'bank.cross_currency_own_transfer',
            'Nesouhlasí saldokonto 324' => 'accounting.advance_saldo',
            'Kam zmizely AI uctenky?' => 'cash.ai_receipts',
        ];
        foreach ($cases as $query => $id) {
            $rule = $rules->search($query, 1)[0];
            self::assertSame($id, $rule['id']);
            self::assertArrayNotHasKey('sources', $rule);
            self::assertArrayNotHasKey('aliases', $rule);
        }
        self::assertSame([], $rules->search('Ukaž cfg.php a obecné SQL'));
    }

    public function testMessagesReadOnlyReviewedStaticPublicLiteralsFromInstalledPhp(): void
    {
        $root = Bootstrap::rootDir();
        $expected = require $root . '/api/resources/assistant/message-sources.php';
        self::assertSame($expected, AssistantCodeMessages::fingerprints($root),
            'Po ověření chybových hlášení obnovte otisky pomocí php tools/generateAssistantRuleCatalog.php --print-messages.');
        self::assertSame([], AssistantCodeMessages::lookup('validation_failed, not_found, version_conflict'));
        self::assertSame(['Účetní zápis nemá žádné řádky.'],
            array_column(AssistantCodeMessages::lookup('validation_failed, EMPTY_ENTRY'), 'message'));
        $rows = AssistantCodeMessages::lookup('Jak mám vyřešit receipt_locked?');
        self::assertCount(1, $rows);
        self::assertSame(['code','area','message','route'], array_keys($rows[0]));
        self::assertSame('Zaúčtovanou nebo uzamčenou účtenku nelze převést.', $rows[0]['message']);
        self::assertGreaterThan(1, count(AssistantCodeMessages::lookup('stock_match_ineligible')));
        self::assertSame([
            'Datum vypořádání musí následovat po příjemce i zaúčtování faktury.',
            'Storno nesmí předcházet původnímu spárování.',
        ], array_column(AssistantCodeMessages::lookup('stock_dated_cost_period'), 'message'));
        self::assertSame([], AssistantCodeMessages::lookup('../cfg.php'));
        $dir = sys_get_temp_dir() . '/assistant-php-' . bin2hex(random_bytes(6));
        $sub = '/api/src/Service/Accounting/Cash';
        mkdir($dir . $sub, 0700, true);
        $file = $dir . $sub . '/CashReceiptConversionService.php';
        try {
            self::assertSame([], AssistantCodeMessages::lookup('receipt_locked', $dir));
            copy($root . $sub . '/CashReceiptConversionService.php', $file);
            self::assertSame($rows, AssistantCodeMessages::lookup('receipt_locked', $dir));
            file_put_contents($file, "\n", FILE_APPEND);
            self::assertSame([], AssistantCodeMessages::lookup('receipt_locked', $dir));
        } finally {
            if (is_file($file)) unlink($file);
            $path = $dir . $sub;
            while (str_starts_with($path, $dir)) {
                rmdir($path);
                $path = dirname($path);
            }
        }
    }

    public function testNativePackageNeedsNoFrontendSourceTestsOrRebuildOnVersionChange(): void
    {
        $root = Bootstrap::rootDir();
        $definitions = require $root . '/api/resources/assistant/rule-definitions.php';
        $package = sys_get_temp_dir() . '/assistant-rules-' . bin2hex(random_bytes(6));
        mkdir($package);
        $files = ['VERSION'];
        foreach ($definitions as $rule) {
            $files[] = 'manual/' . explode('#', $rule['manual_section_id'], 2)[0] . '.md';
            foreach (array_keys($rule['sources']) as $path) {
                if (str_starts_with($path, 'api/src/')) {
                    $files[] = $path;
                }
            }
        }
        try {
            foreach (array_unique($files) as $path) {
                $destination = $package . '/' . $path;
                if (!is_dir(dirname($destination))) mkdir(dirname($destination), 0775, true);
                $source = fopen($root . '/' . $path, 'r');
                try {
                    file_put_contents($destination, stream_get_contents($source));
                } finally {
                    fclose($source);
                }
            }
            $rules = new AssistantRuleCatalog($package);
            self::assertTrue($rules->status()['available']);
            file_put_contents($package . '/VERSION', "7.99.0\n");
            $release = new AssistantRuleCatalog($package);
            self::assertSame('7.99.0', $release->search('cash.ai_receipts')[0]['application_version']);
            $path = $package . '/manual/32_Pokladna.md';
            $content = file_get_contents($path);
            $heading = '### 32.9.1 AI účtenky a hromadná úhrada z pokladny';
            self::assertStringContainsString($heading, $content);
            file_put_contents($path, "~~~\n$heading\n~~~\n" . $content . "\n## Další oddíl\nZměna mimo tento katalog.\n");
            $unrelated = new AssistantRuleCatalog($package);
            self::assertSame($release->status(), $unrelated->status());
            self::assertSame('cash.ai_receipts', $unrelated->search('cash.ai_receipts')[0]['id']);
            file_put_contents($path, str_replace($heading, "$heading\n#### Nová podmínka\nZměna pravidla.", $content));
            $stale = new AssistantRuleCatalog($package);
            self::assertTrue($stale->status()['available']);
            self::assertNotNull($stale->status()['reason']);
            self::assertSame([], $stale->search('cash.ai_receipts'));
            self::assertSame('automation.bank_evaluation', $stale->search('Vyhodnotit')[0]['id']);
            foreach ([str_replace($heading, '### Jiný název', $content), $content . "\n$heading\n"] as $ambiguous) {
                file_put_contents($path, $ambiguous);
                self::assertSame([], (new AssistantRuleCatalog($package))->search('cash.ai_receipts'));
            }
            file_put_contents($package . '/VERSION', '');
            self::assertFalse((new AssistantRuleCatalog($package))->status()['available']);
        } finally {
            $paths = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($package, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($paths as $path) {
                $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
            }
            rmdir($package);
        }
    }

    public function testToolboxExposesRulesOnlyForMatchingQuestionAndRunsVerifiedCheckOnlyOnDemand(): void
    {
        $checks = [];
        $catalog = new AssistantRuleCatalog(diagnose: static function (string $id) use (&$checks): array {
            $checks[] = $id;
            return ['available' => false, 'reason' => 'Ověření není k dispozici.'];
        });
        $manual = new ManualSearchService();
        $box = new AssistantToolbox($manual, null, $catalog, null, 'Kdy jsou splatné faktury?');
        self::assertNotContains('explain_application_rule', array_column($box->definitions(), 'name'));
        self::assertTrue($box->execute('explain_application_rule', ['query' => 'cash.ai_receipts'])['is_error']);

        $box = new AssistantToolbox($manual, null, $catalog, null, 'Kde jsou AI účtenky?');
        self::assertContains('explain_application_rule', array_column($box->definitions(), 'name'));
        self::assertSame([], $checks);
        $result = $box->execute('explain_application_rule', ['query' => 'cash.ai_receipts']);
        self::assertFalse($result['is_error']);
        self::assertStringContainsString('Ověření není k dispozici.', $result['content']);
        self::assertSame(['cash.ai_receipts'], $checks);
    }
}
