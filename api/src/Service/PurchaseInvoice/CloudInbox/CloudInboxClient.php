<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

final class CloudInboxClient
{
    private const GOOGLE_FILES = 'https://www.googleapis.com/drive/v3/files';
    private const GOOGLE_FILES_V2 = 'https://www.googleapis.com/drive/v2/files';
    private const GOOGLE_MOVE_FIELDS = 'id,etag,headRevisionId,parents(id)';
    private const GRAPH = 'https://graph.microsoft.com/v1.0';
    private const GOOGLE_FIELDS = 'id,name,size,createdTime,parents,headRevisionId,sha256Checksum,mimeType,trashed,driveId';
    private const GRAPH_FIELDS = 'id,name,size,createdDateTime,parentReference,eTag,cTag,file,folder,remoteItem,deleted';

    public function __construct(
        private readonly ClientInterface $http,
        private readonly CloudInboxSource $source,
        #[\SensitiveParameter] private readonly string $token,
        private readonly ?string $brokerUrl = null,
    ) {}

    public function resolveFolderIds(): CloudInboxSource
    {
        if (!$this->source->needsResolution()) return $this->source;
        $driveId = $this->source->driveId;
        if ($this->source->provider === 'onedrive' && $driveId === '') {
            $drive = $this->json($this->request('GET', self::GRAPH . '/me/drive', ['query' => ['$select' => 'id,driveType']]));
            $driveId = $drive['id'] ?? null;
            if (!is_string($driveId) || !CloudInboxSource::isId($driveId) || ($drive['driveType'] ?? null) !== 'personal') {
                throw new CloudInboxRemoteException('invalid_personal_drive');
            }
        }

        $archive = $this->source->archiveId;
        return $this->source->withResolvedIds(
            $this->resolvePath($this->source->folderId, $driveId),
            $archive === null ? null : $this->resolvePath($archive, $driveId), $driveId,
        );
    }

    /** @return array{folder_name: ?string, archive_name: ?string} */
    public function verifyFolders(bool $includeArchive = true): array
    {
        $input = $this->folder($this->source->folderId, $includeArchive);
        if ($this->isGoogle() && $this->source->driveId !== '' && ($input['driveId'] ?? null) !== $this->source->driveId) {
            throw new CloudInboxRemoteException('invalid_input_drive');
        }
        $archive = $includeArchive && $this->source->archiveId !== null ? $this->folder($this->source->archiveId) : null;
        if ($archive !== null && $this->isGoogle() && ($input['driveId'] ?? null) !== ($archive['driveId'] ?? null)) {
            throw new CloudInboxRemoteException('different_archive_drive');
        }

        return [
            'folder_name' => is_string($input['name'] ?? null) && $input['name'] !== '' ? $input['name'] : null,
            'archive_name' => is_string($archive['name'] ?? null) && $archive['name'] !== '' ? $archive['name'] : null,
        ];
    }

    /** @return \Generator<int,list<CloudInboxItem>> */
    public function itemPages(): \Generator
    {
        $folderId = $this->source->folderId;
        $url = $this->isGoogle() ? self::GOOGLE_FILES : $this->itemUrl($folderId) . '/children';
        $query = $this->isGoogle()
            ? [
                'q' => "'{$folderId}' in parents and trashed = false",
                'fields' => 'nextPageToken,incompleteSearch,files(' . self::GOOGLE_FIELDS . ')',
                'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true', 'pageSize' => 100,
            ]
            : ['$select' => self::GRAPH_FIELDS, '$top' => 100];
        if ($this->isGoogle() && $this->source->driveId !== '') {
            $query += ['corpora' => 'drive', 'driveId' => $this->source->driveId];
        }

        for ($pages = 0; $pages < 100; ++$pages) {
            $data = $this->json($this->request('GET', $url, ['query' => $query]));
            if (($data['incompleteSearch'] ?? false) === true) throw new CloudInboxRemoteException('incomplete_listing');
            $files = $data[$this->isGoogle() ? 'files' : 'value'] ?? null;
            if (!is_array($files)) throw new CloudInboxRemoteException('invalid_listing');
            $page = [];
            foreach ($files as $file) {
                $item = is_array($file) ? $this->parseItem($file, null) : null;
                if ($item !== null && $item->parentId === $folderId) $page[] = $item;
            }
            yield $page;

            $next = $data[$this->isGoogle() ? 'nextPageToken' : '@odata.nextLink'] ?? null;
            if (!is_string($next) || $next === '') return;
            if ($this->isGoogle()) {
                $query['pageToken'] = $next;
            } else {
                $parts = parse_url($next);
                if (!is_array($parts) || !self::trustedHost($parts, ['graph.microsoft.com'])
                    || rawurldecode($parts['path'] ?? '') !== rawurldecode((string) parse_url($url, PHP_URL_PATH))) {
                    throw new CloudInboxRemoteException('invalid_pagination');
                }
                $url = $next;
                $query = null;
            }
        }

        throw new CloudInboxRemoteException('listing_limit');
    }

    public function get(string $id): ?CloudInboxItem
    {
        $query = $this->isGoogle()
            ? ['fields' => self::GOOGLE_FIELDS, 'supportsAllDrives' => 'true']
            : ['$select' => self::GRAPH_FIELDS];
        try {
            $response = $this->request('GET', $this->itemUrl($id), ['query' => $query]);
        } catch (CloudInboxRemoteException $e) {
            if ($e->httpStatus === 404) return null;
            throw $e;
        }
        $etag = $response->getHeaderLine('ETag');

        return $this->parseItem($this->json($response), $etag !== '' ? $etag : null);
    }

    public function download(CloudInboxItem $item, int $maxBytes): string
    {
        $options = ['stream' => true];
        if ($item->etag !== null) $options['headers']['If-Match'] = $item->etag;
        if ($this->isGoogle()) {
            $options['query'] = ['alt' => 'media', 'supportsAllDrives' => 'true'];
            $response = $this->request('GET', $this->itemUrl($item->id), $options);
        } else {
            $response = $this->request('GET', $this->itemUrl($item->id) . '/content', $options, allowDownloadRedirect: true);
            if ($response->getStatusCode() === 302) {
                $url = $response->getHeaderLine('Location');
                $response->getBody()->close();
                $parts = parse_url($url);
                if (!is_array($parts) || !$this->trustedDownloadHost($parts)) {
                    throw new CloudInboxRemoteException('invalid_download_location');
                }
                $response = $this->request('GET', $url, ['stream' => true], authenticated: false);
            }
        }
        $bytes = self::read($response, $maxBytes);
        if (!$item->contains($bytes)) throw new CloudInboxRemoteException('content_changed');
        $current = $this->get($item->id);
        if ($current === null || $current->revision !== $item->revision || $current->parentId !== $this->source->folderId) {
            throw new CloudInboxRemoteException('content_changed');
        }

        return $bytes;
    }

    public function archive(CloudInboxItem $item): void
    {
        $archiveId = $this->source->archiveId;
        if ($archiveId === null) throw new \LogicException('Archive is not configured.');
        if ($this->isGoogle() && $item->etag === null) {
            $this->archiveGoogleV2($item, $archiveId);
            return;
        }
        if ($item->etag === null) throw new CloudInboxRemoteException('missing_move_precondition');
        $options = ['headers' => ['If-Match' => $item->etag]];
        if ($this->isGoogle()) {
            $options['query'] = [
                'addParents' => $archiveId, 'removeParents' => $this->source->folderId, 'supportsAllDrives' => 'true',
                'fields' => self::GOOGLE_FIELDS,
            ];
            $options['json'] = (object) [];
        } else {
            $options['query'] = ['$select' => self::GRAPH_FIELDS, '@microsoft.graph.conflictBehavior' => 'fail'];
            $options['json'] = ['parentReference' => ['id' => $archiveId]];
        }
        try {
            $response = $this->request('PATCH', $this->itemUrl($item->id), $options);
        } catch (CloudInboxRemoteException $e) {
            if ($this->isGoogle() || $e->httpStatus !== 409) throw $e;

            $info = pathinfo($item->name);
            $extension = isset($info['extension']) ? '.' . $info['extension'] : '';
            $options['json']['name'] = mb_strcut($info['filename'], 0, 140) . '-'
                . substr(hash('sha256', $item->id), 0, 24) . $extension;
            $response = $this->request('PATCH', $this->itemUrl($item->id), $options);
        }
        $moved = $this->parseItem($this->json($response), null);
        if ($moved === null || $moved->parentId !== $archiveId || $moved->revision !== $item->revision) {
            throw new CloudInboxRemoteException('archive_confirmation_failed');
        }
    }

    private function archiveGoogleV2(CloudInboxItem $item, string $archiveId): void
    {
        $url = self::GOOGLE_FILES_V2 . '/' . rawurlencode($item->id);
        $query = ['supportsAllDrives' => 'true', 'fields' => self::GOOGLE_MOVE_FIELDS];
        $current = $this->json($this->request('GET', $url, ['query' => $query]));
        if (!$this->matchesGoogleV2Version($current, $item, $this->source->folderId)) {
            throw new CloudInboxRemoteException('content_changed');
        }

        $etag = $current['etag'] ?? null;
        if (!is_string($etag) || !preg_match('/^"[!#-~]+"$/D', $etag)) {
            throw new CloudInboxRemoteException('missing_move_precondition');
        }
        $response = $this->request('PATCH', $url, [
            'headers' => ['If-Match' => $etag],
            'query' => $query + ['addParents' => $archiveId, 'removeParents' => $this->source->folderId],
            'json' => (object) [],
        ]);
        if (!$this->matchesGoogleV2Version($this->json($response), $item, $archiveId)) {
            throw new CloudInboxRemoteException('archive_confirmation_failed');
        }
    }

    private function matchesGoogleV2Version(array $data, CloudInboxItem $item, string $parent): bool
    {
        return ($data['id'] ?? null) === $item->id
            && ($data['headRevisionId'] ?? null) === $item->revision
            && ($data['parents'][0]['id'] ?? null) === $parent;
    }

    private function resolvePath(string $idOrPath, string $driveId): string
    {
        if (CloudInboxSource::isId($idOrPath)) return $idOrPath;

        if ($this->source->provider === 'onedrive') {
            $location = CloudInboxSource::personalOneDrivePath($idOrPath);
            if ($location === null || strcasecmp($location['account'], $driveId) !== 0) {
                throw new CloudInboxRemoteException('invalid_folder');
            }
            $idOrPath = $location['path'];
        }

        $path = implode('/', array_map('rawurlencode', explode('/', substr($idOrPath, 1))));
        $url = self::GRAPH . '/drives/' . rawurlencode($driveId) . '/root:/' . $path;
        $data = $this->json($this->request('GET', $url, ['query' => [
            '$select' => 'id,folder,parentReference,remoteItem,deleted',
        ]]));
        $id = $data['id'] ?? null;
        $itemDriveId = $data['parentReference']['driveId'] ?? null;
        $matchesDrive = $itemDriveId === $driveId || ($this->source->provider === 'onedrive'
            && is_string($itemDriveId) && strcasecmp($itemDriveId, $driveId) === 0);
        if (!is_string($id) || !CloudInboxSource::isId($id)
            || !isset($data['folder']) || isset($data['remoteItem']) || isset($data['deleted']) || !$matchesDrive) {
            throw new CloudInboxRemoteException('invalid_folder');
        }

        return $id;
    }

    private function folder(string $id, bool $includeArchive = true): array
    {
        $query = $this->isGoogle() ? [
            'fields' => 'id,name,mimeType,driveId,trashed,capabilities(canListChildren,canAddChildren,canMoveChildrenWithinDrive)',
            'supportsAllDrives' => 'true',
        ] : ['$select' => 'id,name,folder,remoteItem,deleted'];
        $folder = $this->json($this->request('GET', $this->itemUrl($id), ['query' => $query]));
        $valid = $this->isGoogle()
            ? ($folder['mimeType'] ?? '') === 'application/vnd.google-apps.folder' && !($folder['trashed'] ?? false)
            : isset($folder['folder']) && !isset($folder['remoteItem']) && !isset($folder['deleted']);
        if (!$valid || ($folder['id'] ?? null) !== $id) throw new CloudInboxRemoteException('invalid_folder');
        if ($this->isGoogle()) {
            $capabilities = $folder['capabilities'] ?? [];
            if ($id === $this->source->folderId && !($capabilities['canListChildren'] ?? false)) {
                throw new CloudInboxRemoteException('cannot_list_folder');
            }
            if ($id === $this->source->archiveId && !($capabilities['canAddChildren'] ?? false)) {
                throw new CloudInboxRemoteException('cannot_write_archive');
            }
            if ($includeArchive && $id === $this->source->folderId && $this->source->archiveId !== null
                && !($capabilities['canMoveChildrenWithinDrive'] ?? false)) {
                throw new CloudInboxRemoteException('cannot_move_from_input');
            }
        }

        return $folder;
    }

    private function parseItem(array $data, ?string $responseEtag): ?CloudInboxItem
    {
        $google = $this->isGoogle();
        $id = $data['id'] ?? '';
        $name = $data['name'] ?? '';
        $size = filter_var($data['size'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($id) || !CloudInboxSource::isId($id) || !is_string($name) || $name === '' || $size === false || $size < 0) {
            return null;
        }
        if ($google) {
            if (($data['trashed'] ?? false) || str_starts_with((string) ($data['mimeType'] ?? ''), 'application/vnd.google-apps.')) {
                return null;
            }
            $revision = $data['headRevisionId'] ?? $data['sha256Checksum'] ?? null;
            $etag = $responseEtag;
            $parent = $data['parents'][0] ?? null;
            $created = $data['createdTime'] ?? '';
            $checksum = $data['sha256Checksum'] ?? null;
        } else {
            if (!isset($data['file']) || isset($data['remoteItem']) || isset($data['deleted'])) return null;
            $revision = $data['cTag'] ?? null;
            $etag = $data['eTag'] ?? $responseEtag;
            $parent = $data['parentReference']['id'] ?? null;
            $created = $data['createdDateTime'] ?? '';
            $checksum = null;
        }
        if (!is_string($revision) || $revision === '') return null;

        return new CloudInboxItem($id, $name, $revision, is_string($etag) && $etag !== '' ? $etag : null, $size,
            (string) $created, is_string($parent) ? $parent : null, is_string($checksum) ? strtolower($checksum) : null);
    }

    private function itemUrl(string $id): string
    {
        return $this->isGoogle()
            ? self::GOOGLE_FILES . '/' . rawurlencode($id)
            : self::GRAPH . '/drives/' . rawurlencode($this->source->driveId) . '/items/' . rawurlencode($id);
    }

    private function isGoogle(): bool
    {
        return $this->source->provider === 'google';
    }

    private function request(string $method, string $url, array $options, bool $authenticated = true, bool $allowDownloadRedirect = false): ResponseInterface
    {
        if ($authenticated && $this->brokerUrl !== null) {
            $parts = parse_url($url);
            parse_str($parts['query'] ?? '', $query);
            $options = ['json' => [
                'method' => $method, 'path' => $parts['path'] ?? '',
                'cursor' => $query['$skiptoken'] ?? null, 'if_match' => $options['headers']['If-Match'] ?? null,
                'target' => $options['json']['parentReference']['id'] ?? null, 'name' => $options['json']['name'] ?? null,
            ], 'headers' => [CloudInboxMicrosoftBusiness::TOKEN_HEADER => $this->token]];
            $method = 'POST';
            $url = $this->brokerUrl;
        } elseif ($authenticated) {
            $options['headers']['Authorization'] = 'Bearer ' . $this->token;
        }
        try {
            $response = $this->http->request($method, $url, $options + [
                'allow_redirects' => false, 'http_errors' => false, 'connect_timeout' => 5,
                'timeout' => 25, 'read_timeout' => 10, 'stream' => true,
            ]);
        } catch (GuzzleException) {
            throw new CloudInboxRemoteException('network_error');
        }
        $status = $response->getStatusCode();
        if (($status < 200 || $status >= 300) && !($allowDownloadRedirect && $status === 302)) {
            $response->getBody()->close();
            throw new CloudInboxRemoteException('remote_http_' . $status, $status);
        }

        return $response;
    }

    private function json(ResponseInterface $response): array
    {
        $data = json_decode(self::read($response, 1024 * 1024), true);
        if (!is_array($data)) throw new CloudInboxRemoteException('invalid_response');

        return $data;
    }

    private static function read(ResponseInterface $response, int $limit): string
    {
        $body = $response->getBody();
        $bytes = '';
        try {
            while (!$body->eof()) {
                $chunk = $body->read(min(65536, $limit - strlen($bytes) + 1));
                if ($chunk === '' && !$body->eof()) throw new CloudInboxRemoteException('incomplete_download');
                $bytes .= $chunk;
                if (strlen($bytes) > $limit) throw new CloudInboxRemoteException('download_limit');
            }
        } catch (\RuntimeException $e) {
            if ($e instanceof CloudInboxRemoteException) throw $e;
            throw new CloudInboxRemoteException('incomplete_download');
        } finally {
            $body->close();
        }

        return $bytes;
    }

    private function trustedDownloadHost(array $url): bool
    {
        return self::trustedHost($url, ['sharepoint.com', '1drv.com', 'sharepoint-df.com'], allowSubdomains: true)
            || ($this->source->provider === 'onedrive' && self::trustedHost($url, ['my.microsoftpersonalcontent.com']));
    }

    private static function trustedHost(array $url, array $domains, bool $allowSubdomains = false): bool
    {
        if (($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass'])
            || isset($url['port']) || isset($url['fragment'])) return false;
        $host = strtolower($url['host'] ?? '');
        foreach ($domains as $domain) {
            if ($host === $domain || ($allowSubdomains && str_ends_with($host, '.' . $domain))) return true;
        }

        return false;
    }
}
