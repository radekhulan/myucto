<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Ai;

use GuzzleHttp\Psr7\Response;
use MyInvoice\Service\Ai\AiProviderHttpClient;
use MyInvoice\Tests\Support\FakeAiProviderHttpClientFactory;
use PHPUnit\Framework\TestCase;

/**
 * Nástroje AI asistenta přes OpenAI chat/completions u modelů, které je s výchozím
 * uvažováním odmítají (HTTP 400 „Function tools with reasoning_effort are not supported").
 */
final class AiProviderHttpClientOpenAiToolsTest extends TestCase
{
    private const TOOLS = [['name' => 'search', 'description' => 'Hledání', 'parameters' => ['type' => 'object', 'properties' => []]]];

    protected function setUp(): void
    {
        AiProviderHttpClient::resetLearnedModelQuirks();
    }

    protected function tearDown(): void
    {
        AiProviderHttpClient::resetLearnedModelQuirks();
    }

    private static function rejected(): Response
    {
        return new Response(400, [], json_encode(['error' => [
            'message' => 'Function tools with reasoning_effort are not supported for gpt-test-model in /v1/chat/completions. '
                . "To use function tools, use /v1/responses or set reasoning_effort to 'none'.",
            'type' => 'invalid_request_error',
            'param' => 'reasoning_effort',
        ]]));
    }

    private static function answer(): Response
    {
        return new Response(200, [], json_encode([
            'model' => 'gpt-test-model',
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"answer":"ok"}']]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2],
        ]));
    }

    /** @param array<int, array<string,mixed>> $history @return array<string,mixed> */
    private static function sent(array $history, int $i): array
    {
        return json_decode((string) $history[$i]['request']->getBody(), true);
    }

    public function testRejectedReasoningIsRetriedOnceWithNoneAndRememberedForTheModel(): void
    {
        $history = [];
        $client = FakeAiProviderHttpClientFactory::create($this, 'openai', [self::rejected(), self::answer(), self::answer()], $history, 'gpt-test-model');
        $conversation = $client->startToolConversation(1, 'SYS', 'DOTAZ', self::TOOLS, ['type' => 'object'], 1000);

        $r = $client->toolRound($conversation, false);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertSame(['answer' => 'ok'], $r['data']);
        self::assertCount(2, $history);
        self::assertArrayNotHasKey('reasoning_effort', self::sent($history, 0));
        self::assertSame('none', self::sent($history, 1)['reasoning_effort']);
        self::assertNotEmpty(self::sent($history, 1)['tools']);

        // Další kolo už jde rovnou bez uvažování, bez zbytečné chyby 400.
        self::assertTrue($client->toolRound($conversation, true)['ok']);
        self::assertCount(3, $history);
        self::assertSame('none', self::sent($history, 2)['reasoning_effort']);
    }

    public function testOtherBadRequestIsNotRetried(): void
    {
        $history = [];
        $client = FakeAiProviderHttpClientFactory::create($this, 'openai', [
            new Response(400, [], json_encode(['error' => ['message' => 'Invalid schema', 'param' => 'response_format']])),
            self::answer(),
        ], $history, 'gpt-test-model');
        $conversation = $client->startToolConversation(1, 'SYS', 'DOTAZ', self::TOOLS, ['type' => 'object'], 1000);

        $r = $client->toolRound($conversation, false);

        self::assertFalse($r['ok']);
        self::assertSame('provider_http_400', $r['error']);
        self::assertCount(1, $history);
    }

    public function testModelThatAcceptsToolsKeepsDefaultReasoning(): void
    {
        $history = [];
        $client = FakeAiProviderHttpClientFactory::create($this, 'openai', [self::answer()], $history, 'gpt-test-model');
        $conversation = $client->startToolConversation(1, 'SYS', 'DOTAZ', self::TOOLS, ['type' => 'object'], 1000);

        self::assertTrue($client->toolRound($conversation, false)['ok']);
        self::assertCount(1, $history);
        self::assertArrayNotHasKey('reasoning_effort', self::sent($history, 0));
    }
}
