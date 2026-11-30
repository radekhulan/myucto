<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use MyInvoice\Service\Import\AiTransportError;
use MyInvoice\Service\Import\AnthropicClient;
use MyInvoice\Service\Import\AzureOpenAiClient;
use MyInvoice\Service\Import\GeminiClient;
use MyInvoice\Service\Import\OpenAiClient;
use PHPUnit\Framework\TestCase;

/**
 * Časové limity požadavku, který čeká na AI (FORTOM 30. 11. 2026: OpenAI i nginx
 * vypršely ve stejné vteřině po 120 s a uživatel dostal holé 504). Platí pořadí
 * limit poskytovatele < PHP limit < čtení odpovědi webserverem.
 */
final class AiRequestTimeoutBudgetTest extends TestCase
{
    public function testProviderTimeoutsFitPhpAndNginxLimits(): void
    {
        foreach ([OpenAiClient::class, AzureOpenAiClient::class, GeminiClient::class, AnthropicClient::class] as $client) {
            $timeout = (int) (new \ReflectionClassConstant($client, 'TIMEOUT'))->getValue();
            self::assertLessThanOrEqual(AiTransportError::MAX_PROVIDER_TIMEOUT, $timeout, $client);
        }
        self::assertGreaterThan(AiTransportError::MAX_PROVIDER_TIMEOUT, AiTransportError::REQUEST_TIME_LIMIT);

        $nginx = (string) file_get_contents(dirname(__DIR__, 5) . '/docker/nginx.conf');
        self::assertSame(1, preg_match('/location @api \{(.*?)\n\s*\}/s', $nginx, $block));
        self::assertSame(1, preg_match('/fastcgi_read_timeout\s+(\d+)s;/', $block[1], $m));
        self::assertGreaterThan(AiTransportError::REQUEST_TIME_LIMIT, (int) $m[1], 'nginx musí na API čekat déle než PHP.');
    }

    public function testTimeoutBecomesReadableMessage(): void
    {
        $timeout = new ConnectException(
            'cURL error 28: Operation timed out after 120000 milliseconds with 0 bytes received',
            new Request('POST', 'https://api.example.invalid/v1/chat/completions'),
            null,
            ['errno' => 28],
        );
        $message = AiTransportError::message($timeout, 'OpenAI', 120);
        self::assertSame('OpenAI neodpověděl do 120 s. Zkuste to prosím znovu, případně později.', $message);
        self::assertStringNotContainsString('cURL', $message);

        $refused = new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'https://api.example.invalid'), null, ['errno' => 7]);
        self::assertStringStartsWith('Spojení s OpenAI se nepodařilo', AiTransportError::message($refused, 'OpenAI', 120));
        self::assertSame('Neplatný JSON', AiTransportError::message(new \RuntimeException('Neplatný JSON'), 'OpenAI', 120));
    }
}
