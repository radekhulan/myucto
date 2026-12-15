<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pos;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;

final class ComgateTerminalClient
{
    private const API = 'https://payments.comgate.cz/v2.0/';
    private readonly ClientInterface $http;

    public function __construct(?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client();
    }

    /** @param array{login:string,secret:string} $credential */
    public function start(array $credential, string $reference, int $cents): string
    {
        $payload = $this->request('POST', 'terminalPayment.json', $credential, [
            'refId' => $reference,
            'price' => $cents,
            'curr' => 'CZK',
        ]);
        if (!self::validId($payload['transId'] ?? null)) {
            throw new \RuntimeException('Terminal transaction reference missing.');
        }
        return $payload['transId'];
    }

    /** @param array{login:string,secret:string} $credential */
    public function status(array $credential, string $transaction, string $reference, int $cents): string
    {
        $payload = $this->verifiedPayment($credential, $transaction, $reference, $cents);
        if ($payload['reversed']) {
            return 'cancelled';
        }
        return match ($payload['status'] ?? null) {
            'PENDING' => 'pending',
            'PAID' => 'paid',
            'CANCELLED' => 'cancelled',
            default => throw new \RuntimeException('Unexpected terminal payment state.'),
        };
    }

    public function reversalStatus(array $credential, string $transaction, string $reference, int $cents): ?string
    {
        $payment = $this->verifiedPayment($credential, $transaction, $reference, $cents);
        if (!in_array($payment['amountRefunded'] ?? 0, [0, '0'], true)) {
            return null;
        }
        $status = $payment['status'] ?? null;
        if ($payment['reversed']) {
            return in_array($status, ['PAID', 'CANCELLED'], true) ? 'reversed' : null;
        }
        return $status === 'PAID' ? 'paid' : null;
    }

    public function reverseSale(array $credential, string $transaction): ?string
    {
        try {
            $response = $this->request('DELETE', self::paymentPath($transaction), $credential, allowReverseRejection: true);
            return $response['code'] === 1400 ? 'rejected' : 'acknowledged';
        } catch (\RuntimeException | \InvalidArgumentException) {
            return null;
        }
    }

    private function verifiedPayment(array $credential, string $transaction, string $reference, int $cents): array
    {
        $payload = $this->request('GET', self::paymentPath($transaction), $credential);
        if (($payload['transId'] ?? null) !== $transaction || ($payload['refId'] ?? null) !== $reference
            || ($payload['price'] ?? null) !== $cents || ($payload['curr'] ?? null) !== 'CZK'
            || ($payload['tip'] ?? 0) !== 0 || !is_bool($payload['reversed'] ?? null)) {
            throw new \RuntimeException('Terminal transaction does not match the sale.');
        }
        return $payload;
    }

    private static function paymentPath(string $transaction): string
    {
        if (!self::validId($transaction)) {
            throw new \InvalidArgumentException('Invalid terminal transaction reference.');
        }
        return 'terminalPayment/transId/' . rawurlencode($transaction) . '.json';
    }

    public static function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9-]{4,64}$/D', $value) === 1;
    }

    /** @param array{login:string,secret:string} $credential */
    private function request(string $method, string $path, array $credential, ?array $payload = null, bool $allowReverseRejection = false): array
    {
        $options = [
            'auth' => [$credential['login'], $credential['secret']],
            'allow_redirects' => false,
            'http_errors' => false,
            'connect_timeout' => 4,
            'timeout' => 12,
            'headers' => ['Accept' => 'application/json'],
        ];
        if ($payload !== null) {
            $options['json'] = $payload;
        }
        try {
            $response = $this->http->request($method, self::API . $path, $options);
            return self::decode($response, $allowReverseRejection);
        } catch (\Throwable) {
            throw new \RuntimeException('The terminal provider did not return a verifiable result.');
        }
    }

    private static function decode(ResponseInterface $response, bool $allowReverseRejection): array
    {
        if ($response->getStatusCode() !== 200 || $response->getBody()->getSize() > 32768) {
            throw new \RuntimeException('Invalid terminal provider response.');
        }
        $decoded = json_decode($response->getBody()->read(32769), true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !in_array($decoded['code'] ?? null, $allowReverseRejection ? [0, 1400] : [0], true)) {
            throw new \RuntimeException('Terminal provider rejected the request.');
        }
        return $decoded;
    }
}
