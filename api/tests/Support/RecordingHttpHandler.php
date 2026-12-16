<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle handler bez sítě: odpovídá podle fronty a zaznamenává adresy a timeouty požadavků.
 *
 * Položka fronty je Response, výjimka (např. {@see ConnectException} pro timeout) nebo
 * dvojice [status, body]. Požadavek nad rámec fronty test shodí, takže zachytí i dotaz,
 * který se vůbec neměl poslat.
 */
final class RecordingHttpHandler
{
    /** @var list<array{url:string, connect_timeout:mixed, timeout:mixed}> */
    public array $requests = [];

    /** @var list<Response|\Throwable|array{0:int,1:string}> */
    private array $queue;

    /** @param list<Response|\Throwable|array{0:int,1:string}|string> $queue `'timeout'` = vypršené spojení */
    public function __construct(array $queue = [])
    {
        $this->queue = $queue;
    }

    /** @param array<string,mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $this->requests[] = [
            'url' => (string) $request->getUri(),
            'connect_timeout' => $options['connect_timeout'] ?? null,
            'timeout' => $options['timeout'] ?? null,
        ];
        if ($this->queue === []) {
            throw new \LogicException('Neočekávaný HTTP požadavek: ' . $request->getUri());
        }
        $next = array_shift($this->queue);
        if ($next === 'timeout') {
            $next = new ConnectException('cURL error 28: Connection timed out', $request);
        }
        if ($next instanceof \Throwable) {
            return Create::rejectionFor($next);
        }
        if (is_array($next)) {
            $next = new Response($next[0], [], $next[1]);
        }
        return Create::promiseFor($next);
    }

    /** @return list<string> */
    public function urls(): array
    {
        return array_column($this->requests, 'url');
    }
}
