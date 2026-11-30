<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

final class CloudInboxSource
{
    public const PROVIDERS = ['google', 'sharepoint', 'onedrive'];

    public readonly string $key;
    public readonly string $folderId;
    public readonly ?string $archiveId;
    public readonly ?\DateTimeImmutable $importSince;

    public function __construct(
        public readonly int $supplierId,
        public readonly string $provider,
        public readonly string $driveId,
        string $folder,
        ?string $archive,
        public readonly string $tenant,
        public readonly string $clientId,
        public readonly string $credentialFile,
        public readonly string $certificateFile,
        ?string $importSince,
        private readonly ?string $libraryUrl = null,
        public readonly ?bool $workLibrary = null,
    ) {
        if ($supplierId < 1 || !in_array($provider, self::PROVIDERS, true)
            || ($workLibrary !== null && $provider !== 'sharepoint')
            || ($provider === 'sharepoint' && !self::isId($driveId))
            || ($driveId !== '' && !self::isId($driveId))
            || ($provider === 'sharepoint' && $workLibrary === null && !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $tenant))) {
            throw new \InvalidArgumentException('Neplatná firma, poskytovatel, knihovna nebo Microsoft tenant.');
        }
        $this->folderId = $this->folderId($folder);
        $this->archiveId = $archive !== null && $archive !== '' ? $this->folderId($archive) : null;
        if ($this->folderId === $this->archiveId) {
            throw new \InvalidArgumentException('Vstup a archiv musejí být různé složky.');
        }

        if ($importSince !== null && !preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2}))?$/D', $importSince)) {
            throw new \InvalidArgumentException('Datum začátku importu musí být v ISO formátu.');
        }
        $this->importSince = $importSince === null ? null : new \DateTimeImmutable($importSince);
        $this->key = hash('sha256', implode("\0", [
            $supplierId, $provider, strtolower($tenant), $provider === 'google' ? '' : $driveId, $this->folderId,
        ]));
    }

    public static function fromConfig(array $config): self
    {
        $config = self::normalizeSharePointLinks($config);

        return new self(
            (int) ($config['supplier_id'] ?? 0),
            (string) ($config['provider'] ?? ''),
            (string) ($config['drive_id'] ?? ''),
            (string) ($config['folder'] ?? ''),
            isset($config['archive']) ? (string) $config['archive'] : null,
            (string) ($config['tenant_id'] ?? ''),
            (string) ($config['client_id'] ?? ''),
            (string) ($config['credential_file'] ?? ''),
            (string) ($config['certificate_file'] ?? ''),
            isset($config['import_since']) ? (string) $config['import_since'] : null,
            isset($config['library_url']) ? (string) $config['library_url'] : null,
            is_bool($config['microsoft_work_library'] ?? null) ? $config['microsoft_work_library'] : null,
        );
    }

    public static function normalizeSharePointLinks(array $config): array
    {
        if (($config['provider'] ?? '') !== 'sharepoint') return $config;

        foreach (['library_url', 'folder', 'archive'] as $field) {
            $location = self::businessOneDriveLocation((string) ($config[$field] ?? ''));
            if ($location === null) continue;

            if ($field === 'library_url') {
                $config[$field] = $location['library'];
            } else {
                $config[$field] = $location['folder'];
                if (($config['library_url'] ?? '') === '') $config['library_url'] = $location['library'];
            }
        }

        return $config;
    }

    private static function businessOneDriveLocation(string $value): ?array
    {
        $url = parse_url($value);
        $host = strtolower($url['host'] ?? '');
        if (($url['scheme'] ?? '') !== 'https' || !preg_match('/^[a-z0-9-]+-my\.sharepoint\.com$/D', $host)
            || rtrim($url['path'] ?? '', '/') !== '/my' || isset($url['user']) || isset($url['pass'])
            || isset($url['port']) || isset($url['fragment'])) {
            return null;
        }

        parse_str($url['query'] ?? '', $query);
        $path = $query['id'] ?? null;
        if (!is_string($path) || !preg_match('~^/personal/[^/]+/Documents(?:/|$)~iD', $path)) return null;

        $components = self::folderPathComponents(substr(rtrim($path, '/'), 1));
        $encoded = array_map('rawurlencode', $components);
        $origin = 'https://' . $host . '/';

        return [
            'library' => $origin . implode('/', array_slice($encoded, 0, 3)),
            'folder' => $origin . implode('/', $encoded),
        ];
    }

    public function needsResolution(): bool
    {
        return ($this->provider === 'onedrive' && $this->driveId === '')
            || str_starts_with($this->folderId, '/') || str_starts_with($this->archiveId ?? '', '/');
    }

    public function withResolvedIds(string $input, ?string $archive, ?string $driveId = null): self
    {
        return new self($this->supplierId, $this->provider, $driveId ?? $this->driveId, $input, $archive, $this->tenant,
            $this->clientId, $this->credentialFile, $this->certificateFile, $this->importSince?->format(DATE_ATOM), workLibrary: $this->workLibrary);
    }

    public static function isId(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9_!.-]{1,255}$/D', $value) === 1 && $value !== '.' && $value !== '..';
    }

    public static function personalOneDrivePath(string $value): ?array
    {
        if (!preg_match('~^/personal/([a-f0-9]{16})/Documents(/.+)$~iD', $value, $parts)) return null;

        self::folderPathComponents(substr($parts[2], 1));

        return ['account' => $parts[1], 'path' => $parts[2]];
    }

    private function folderId(string $value): string
    {
        if (self::isId($value)) return $value;

        $url = parse_url($value);
        if (!is_array($url) || ($url['scheme'] ?? '') !== 'https'
            || isset($url['user']) || isset($url['pass']) || isset($url['port']) || isset($url['fragment'])) {
            throw new \InvalidArgumentException('Neplatná adresa cloudové složky.');
        }
        $host = strtolower($url['host'] ?? '');
        $path = $url['path'] ?? '';
        $id = '';
        if ($this->provider === 'google' && $host === 'drive.google.com'
            && preg_match('~^/drive/(?:u/\d+/)?folders/([^/]+)/?$~D', $path, $parts)) {
            $id = $parts[1];
        } elseif ($this->provider !== 'google' && $host === 'graph.microsoft.com'
            && preg_match('~^/v1\.0/drives/([^/]+)/items/([^/]+)/?$~D', $path, $parts)
            && rawurldecode($parts[1]) === $this->driveId) {
            $id = rawurldecode($parts[2]);
        } elseif ($this->provider === 'sharepoint' && $this->libraryUrl !== null) {
            return $this->sharePointPath($url);
        } elseif ($this->provider === 'onedrive' && $host === 'onedrive.live.com'
            && in_array($path, ['/', '/redir', '/my', '/my/'], true)) {
            parse_str($url['query'] ?? '', $query);
            $id = $query['id'] ?? $query['resid'] ?? '';
            if (($path === '/my' || $path === '/my/') && is_string($id)) {
                $id = rtrim($id, '/');
                if (self::personalOneDrivePath($id) !== null) return $id;
            }
        }
        if (!is_string($id) || !self::isId($id)) {
            throw new \InvalidArgumentException('Tento formát odkazu na složku nelze ověřit. Zadejte její ID.');
        }

        return $id;
    }

    private function sharePointPath(array $url): string
    {
        $library = parse_url($this->libraryUrl);
        $host = strtolower($url['host'] ?? '');
        if (!is_array($library) || ($library['scheme'] ?? '') !== 'https'
            || isset($library['user']) || isset($library['pass']) || isset($library['port'])
            || isset($library['query']) || isset($library['fragment'])
            || strtolower($library['host'] ?? '') !== $host || !str_ends_with($host, '.sharepoint.com')) {
            throw new \InvalidArgumentException('Odkaz musí být ve zvolené knihovně SharePointu.');
        }

        $base = rtrim(rawurldecode($library['path'] ?? ''), '/');
        $path = rawurldecode($url['path'] ?? '');
        if (str_ends_with(strtolower($path), '/forms/allitems.aspx')) {
            parse_str($url['query'] ?? '', $query);
            $path = $query['id'] ?? '';
        } elseif (str_starts_with($path, '/:f:/r/')) {
            $path = substr($path, strlen('/:f:/r'));
        }
        if (!is_string($path) || $base === '' || !str_starts_with($path, $base . '/')) {
            throw new \InvalidArgumentException('Odkaz musí být ve zvolené knihovně SharePointu.');
        }
        $relative = rtrim(substr($path, strlen($base)), '/');
        self::folderPathComponents(substr($relative, 1));

        return $relative;
    }

    private static function folderPathComponents(string $path): array
    {
        $components = explode('/', $path);
        foreach ($components as $component) {
            if ($component === '' || $component === '.' || $component === '..' || str_contains($component, '\\')
                || preg_match('/[\x00-\x1f\x7f]/', $component)) {
                throw new \InvalidArgumentException('Neplatná cesta ke cloudové složce.');
            }
        }

        return $components;
    }
}
