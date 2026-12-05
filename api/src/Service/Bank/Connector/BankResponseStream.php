<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Connector;

use Psr\Http\Message\StreamInterface;

/**
 * Čtení streamované odpovědi banky. Chunkovaná odpověď vrací mezi kusy prázdné čtení
 * ještě před koncem streamu, takže prázdný kus chybou není. Vadná je až odpověď, která
 * se dlouho nehne ({@see MAX_EMPTY_READS} prázdných čtení po sobě).
 *
 * Stejné pravidlo mají vlastní smyčky v {@see CsasApiClient} a {@see FioBankConnector}.
 */
final class BankResponseStream
{
    public const MAX_EMPTY_READS = 200;

    /**
     * Načte nejvýš `$maxBytes + 1` bajtů; delší odpověď pozná volající podle délky.
     *
     * @throws \RuntimeException když se stream zastaví
     */
    public static function read(StreamInterface $stream, int $maxBytes, int $chunkSize = 8192): string
    {
        $body = '';
        $emptyStreak = 0;
        while (!$stream->eof() && strlen($body) <= $maxBytes) {
            $chunk = $stream->read(min($chunkSize, $maxBytes + 1 - strlen($body)));
            if ($chunk === '') {
                if (++$emptyStreak > self::MAX_EMPTY_READS) {
                    throw new \RuntimeException('Odpověď banky se zastavila.');
                }
                usleep(10_000);
                continue;
            }
            $emptyStreak = 0;
            $body .= $chunk;
        }
        return $body;
    }
}
