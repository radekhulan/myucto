<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use MyInvoice\Service\Import\AiPromptExampleAccount;
use MyInvoice\Service\Import\AnthropicClient;
use MyInvoice\Service\Import\InvoiceExtractionPrompt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Prompt AI vytěžení dřív nesl jako příklad konkrétní čísla účtů a model je u dokladu bez
 * účtu opisoval jako účet dodavatele. Prompt teď popisuje jen formát a import takové účty
 * zahazuje.
 */
final class AiPromptExampleAccountTest extends TestCase
{
    /** @return iterable<string, array{0:?string, 1:?string, 2:bool}> */
    public static function accounts(): iterable
    {
        yield 'příklad s předčíslím' => ['19-2000145399', '0800', true];
        yield 'příklad bez pomlčky' => ['192000145399', '0800', true];
        yield 'GPC tvar' => ['0000192000145399', '0800', true];
        yield 'druhý příklad' => ['2900123456', '2010', true];
        yield 'příklad bez kódu banky' => ['2900123456', null, true];
        yield 'stejné číslo, jiná banka' => ['2900123456', '0100', false];
        yield 'bez předčíslí jde o jiný účet' => ['2000145399', '0800', false];
        yield 'běžný účet' => ['1000000005', '0100', false];
        yield 'prázdné' => [null, null, false];
    }

    #[DataProvider('accounts')]
    public function testRecognisesFormerPromptExampleAccounts(?string $number, ?string $bank, bool $expected): void
    {
        self::assertSame($expected, AiPromptExampleAccount::isExampleAccount($number, $bank));
    }

    public function testRecognisesFormerPromptExampleIban(): void
    {
        self::assertTrue(AiPromptExampleAccount::isExampleIban('CZ6508000000192000145399'));
        self::assertTrue(AiPromptExampleAccount::isExampleIban('CZ65 0800 0000 1920 0014 5399'));
        self::assertFalse(AiPromptExampleAccount::isExampleIban('CZ6901000000001000000005'));
        self::assertFalse(AiPromptExampleAccount::isExampleIban(null));
    }

    public function testScrubDropsOnlyTheExampleParts(): void
    {
        [$payment, $dropped] = AiPromptExampleAccount::scrub([
            'account_number' => '19-2000145399', 'bank_code' => '0800',
            'iban' => 'CZ6508000000192000145399', 'bic' => 'GIBACZPX', 'variable_symbol' => '2026001',
        ]);
        self::assertTrue($dropped);
        self::assertNull($payment['account_number']);
        self::assertNull($payment['bank_code']);
        self::assertNull($payment['iban']);
        self::assertNull($payment['bic']);
        self::assertSame('2026001', $payment['variable_symbol']);

        [$real, $droppedReal] = AiPromptExampleAccount::scrub([
            'account_number' => '1000000005', 'bank_code' => '0100', 'iban' => null, 'bic' => null,
        ]);
        self::assertFalse($droppedReal);
        self::assertSame('1000000005', $real['account_number']);
        self::assertSame('0100', $real['bank_code']);
    }

    public function testPromptsCarryNoConcreteAccountExamples(): void
    {
        $file = (new ReflectionClass(AnthropicClient::class))->getFileName();
        self::assertIsString($file);
        $prompts = [
            'anthropic' => (string) file_get_contents($file),
            'sdílený' => InvoiceExtractionPrompt::invoiceSystem(),
        ];
        foreach ($prompts as $label => $prompt) {
            foreach (['2000145399', '2900123456', 'CZ65 0800', 'CZ6508000000', '27597075', 'NC Auto'] as $example) {
                self::assertStringNotContainsString($example, $prompt, "{$label}: prompt nese konkrétní příklad {$example}");
            }
            self::assertStringContainsString('[předčíslí-]číslo/kód_banky', $prompt, $label);
        }
    }
}
