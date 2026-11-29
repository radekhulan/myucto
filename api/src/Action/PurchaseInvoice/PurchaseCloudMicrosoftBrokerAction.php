<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use MyInvoice\Http\Json;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxAuthorization;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxJournal;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxMicrosoftBusiness;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxRemoteException;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSource;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseCloudMicrosoftBrokerAction
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0';
    private const FIELDS = 'id,name,size,createdDateTime,parentReference,eTag,cTag,file,folder,remoteItem,deleted';
    private readonly ClientInterface $http;

    public function __construct(
        private readonly CloudInboxMicrosoftBusiness $business,
        private readonly CloudInboxJournal $journal,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? new Client();
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $response = $response->withHeader('Cache-Control', 'no-store');
        try {
            $token = $request->getHeaderLine(CloudInboxMicrosoftBusiness::TOKEN_HEADER);
            $body = $request->getParsedBody();
            if (($body['method'] ?? null) === 'CONSENT') {
                $registration = $this->business->centralRegistration($token);
                if ($registration === null) return Json::error($response, 'forbidden', 'Připojení není povoleno.', 403);
                return Json::ok($response, ['url' => $this->business->consentUrl($registration['tenant_id'],
                    $registration['client_id'], ($body['return_to_inbox'] ?? null) === true)]);
            }

            $source = $this->business->central($token);
            if ($source === null) return Json::error($response, 'forbidden', 'Připojení není povoleno.', 403);
            if (!is_array($body)) throw new \InvalidArgumentException();

            return $this->forward($response, $source, $body);
        } catch (CloudInboxRemoteException $error) {
            $status = $error->httpStatus ?? 502;
            return Json::error($response, $error->errorCode, 'Operace Microsoft Graph se nezdařila.', $status);
        } catch (\InvalidArgumentException) {
            return Json::error($response, 'invalid_request', 'Neplatný požadavek na OneDrive.', 400);
        } catch (GuzzleException) {
            return Json::error($response, 'network_error', 'Microsoft Graph není dostupný.', 502);
        }
    }

    public function consentReturn(Request $request, Response $response): Response
    {
        $response = $response->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
        $query = $request->getQueryParams();
        try {
            if ($this->business->validConsentReturn($query, returnToInbox: true)) {
                return $response->withStatus(303)->withHeader('Location', '/purchase-invoices/incoming?tab=cloud&microsoft=business');
            }
            $success = $this->business->validConsentReturn($query);
        } catch (CloudInboxRemoteException) {
            $success = false;
        }
        $response->getBody()->write($success
            ? 'Microsoft vrátil souhlas. Vraťte se do MyÚčta a ověřte přístup ke složce.'
            : 'Souhlas Microsoftu se nepodařilo potvrdit. Vraťte se do MyÚčta a spusťte ho znovu.');

        return $response->withStatus($success ? 200 : 400)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    private function forward(Response $response, CloudInboxSource $source, #[\SensitiveParameter] array $body): Response
    {
        $path = $body['path'] ?? null;
        $method = $body['method'] ?? '';
        if (!is_string($path) || !preg_match('~^/v1\.0/drives/([^/]+)/items/([^/]+)(?:/(children|content))?$~D', $path, $parts)
            || !in_array($method, ['GET', 'PATCH'], true)) {
            throw new \InvalidArgumentException();
        }
        $driveId = rawurldecode($parts[1]);
        $item = rawurldecode($parts[2]);
        $operation = $parts[3] ?? '';
        if ($driveId !== $source->driveId || !CloudInboxSource::isId($item)
            || ($operation === 'children' && ($item !== $source->folderId || $method !== 'GET'))
            || ($operation !== '' && $method === 'PATCH')) {
            throw new CloudInboxRemoteException('forbidden', 403);
        }

        $token = (new CloudInboxAuthorization($this->http, $this->journal))->accessToken($source);
        $base = self::GRAPH . '/drives/' . rawurlencode($source->driveId) . '/items/' . rawurlencode($item);
        $fields = ['$select' => self::FIELDS];
        if ($operation === 'children') {
            $cursor = $body['cursor'] ?? null;
            $query = $fields + ['$top' => 100];
            if ($cursor !== null) {
                if (!is_string($cursor) || strlen($cursor) > 4096 || preg_match('/[\x00-\x20\x7f]/', $cursor)) {
                    throw new \InvalidArgumentException();
                }
                $query['$skiptoken'] = $cursor;
            }
            return Json::ok($response, $this->json($this->graph('GET', $base . '/children', $token, ['query' => $query])));
        }

        $metadata = $this->json($this->graph('GET', $base, $token, ['query' => $fields]));
        $configuredFolder = $item === $source->folderId || $item === $source->archiveId;
        $parent = $metadata['parentReference']['id'] ?? null;
        if (($metadata['id'] ?? null) !== $item || isset($metadata['remoteItem']) || isset($metadata['deleted'])
            || (!$configuredFolder && ($parent === null || !in_array($parent, [$source->folderId, $source->archiveId], true)))) {
            throw new CloudInboxRemoteException('not_found', 404);
        }

        if ($method === 'GET' && $operation === '') return Json::ok($response, $metadata);
        if ($configuredFolder || $parent !== $source->folderId || !isset($metadata['file'])) {
            throw new CloudInboxRemoteException('forbidden', 403);
        }

        $etag = $metadata['eTag'] ?? null;
        $provided = $body['if_match'] ?? null;
        if (!is_string($etag) || $etag === '' || preg_match('/[\x00-\x1f\x7f]/', $etag)
            || ($provided !== null && $provided !== $etag) || ($method === 'PATCH' && $provided === null)) {
            throw new CloudInboxRemoteException('content_changed', 412);
        }
        $headers = ['If-Match' => $etag];

        if ($operation === 'content') {
            $download = $this->graph('GET', $base . '/content', $token, ['headers' => $headers], allowRedirect: true);
            $download->getBody()->close();
            $location = $download->getHeaderLine('Location');
            if ($download->getStatusCode() !== 302 || $location === '') throw new CloudInboxRemoteException('invalid_download_location');

            return $response->withStatus(302)->withHeader('Location', $location);
        }

        $archive = $source->archiveId;
        if ($archive === null || ($body['target'] ?? null) !== $archive) throw new CloudInboxRemoteException('forbidden', 403);
        $move = ['parentReference' => ['id' => $archive]];
        $name = $body['name'] ?? null;
        if ($name !== null) {
            $filename = pathinfo((string) ($metadata['name'] ?? ''));
            $extension = isset($filename['extension']) ? '.' . $filename['extension'] : '';
            $expected = mb_strcut($filename['filename'], 0, 140) . '-' . substr(hash('sha256', $item), 0, 24) . $extension;
            if ($name !== $expected) throw new CloudInboxRemoteException('forbidden', 403);
            $move['name'] = $expected;
        }
        $query = $fields + ['@microsoft.graph.conflictBehavior' => 'fail'];

        return Json::ok($response, $this->json($this->graph('PATCH', $base, $token,
            ['headers' => $headers, 'query' => $query, 'json' => $move])));
    }

    private function graph(string $method, string $url, #[\SensitiveParameter] string $token, array $options,
        bool $allowRedirect = false): Response
    {
        $options['headers']['Authorization'] = 'Bearer ' . $token;
        $response = $this->http->request($method, $url, $options + [
            'http_errors' => false, 'allow_redirects' => false, 'connect_timeout' => 5, 'timeout' => 20, 'stream' => true,
        ]);
        $status = $response->getStatusCode();
        if (($status < 200 || $status >= 300) && !($allowRedirect && $status === 302)) {
            $response->getBody()->close();
            throw new CloudInboxRemoteException('remote_http_' . $status, $status >= 400 ? $status : 502);
        }

        return $response;
    }

    private function json(Response $response): array
    {
        $body = $response->getBody();
        try {
            $json = '';
            while (!$body->eof() && strlen($json) <= 1024 * 1024) {
                $chunk = $body->read(8192);
                if ($chunk === '') break;
                $json .= $chunk;
            }
            $data = strlen($json) <= 1024 * 1024 ? json_decode($json, true) : null;
            if (!is_array($data)) throw new CloudInboxRemoteException('invalid_response');
            return $data;
        } finally {
            $body->close();
        }
    }
}
