<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use GuzzleHttp\Exception\TransferException;

/**
 * Čitelná chyba spojení s poskytovatelem AI místo surového textu cURL
 * („cURL error 28: Operation timed out after 120000 milliseconds…“). Jedna definice
 * pro všechny klienty vytěžování; původní text zůstává v logu volajícího.
 */
final class AiTransportError
{
    /**
     * Nejdelší časový limit volání poskytovatele AI ({@see AnthropicClient}, 300 s).
     * Požadavek, který na AI čeká, musí mít PHP limit i čtení odpovědi webserverem
     * (`fastcgi_read_timeout` v `docker/nginx.conf`) delší, jinak webserver vrátí holé
     * 504 dřív, než aplikace stihne odpovědět čitelnou chybou. Hlídá to
     * `AiRequestTimeoutBudgetTest`.
     */
    public const MAX_PROVIDER_TIMEOUT = 300;

    /** PHP limit pro požadavek, který synchronně čeká na AI. */
    public const REQUEST_TIME_LIMIT = self::MAX_PROVIDER_TIMEOUT + 30;

    public static function message(\Throwable $e, string $provider, int $timeoutSeconds): string
    {
        if (self::isTimeout($e)) {
            return sprintf('%s neodpověděl do %d s. Zkuste to prosím znovu, případně později.', $provider, $timeoutSeconds);
        }
        if ($e instanceof TransferException) {
            return sprintf('Spojení s %s se nepodařilo. Zkuste to prosím znovu, případně později.', $provider);
        }
        return $e->getMessage();
    }

    public static function isTimeout(\Throwable $e): bool
    {
        if ($e instanceof TransferException && method_exists($e, 'getHandlerContext')
            && (int) ($e->getHandlerContext()['errno'] ?? 0) === 28) {
            return true;
        }
        $message = $e->getMessage();
        return str_contains($message, 'cURL error 28') || stripos($message, 'timed out') !== false;
    }
}
