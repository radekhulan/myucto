<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\PurchaseInvoice;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxClient;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxMicrosoftBusiness;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxRemoteException;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CloudInboxClientTest extends TestCase
{
    #[DataProvider('oneDriveDownloadHosts')]
    public function testOneDriveDownloadDoesNotForwardGraphToken(string $host): void
    {
        $file = ['id' => 'one', 'name' => 'scan.pdf', 'size' => 5, 'file' => [],
            'cTag' => 'content', 'eTag' => '"metadata"', 'parentReference' => ['id' => 'input']];
        $history = [];
        $client = $this->client([
            $this->json(['value' => [$file]]),
            new Response(302, ['Location' => 'https://' . $host . '/signed']),
            new Response(200, [], 'bytes'), $this->json($file),
        ], $history);
        $item = $client->itemPages()->current()[0];
        self::assertSame('bytes', $client->download($item, 5));
        self::assertSame('Bearer test-token', $history[1]['request']->getHeaderLine('Authorization'));
        self::assertFalse($history[2]['request']->hasHeader('Authorization'));
    }

    public static function oneDriveDownloadHosts(): array
    {
        return [
            'OneDrive CDN' => ['example.files.1drv.com'],
            'personal OneDrive content' => ['my.microsoftpersonalcontent.com'],
        ];
    }

    public function testFolderVerificationReturnsProviderNamesForInputAndArchive(): void
    {
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'onedrive', 'drive_id' => 'drive-id', 'folder' => 'input', 'archive' => 'archive',
        ]);
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([
            $this->json(['id' => 'input', 'name' => 'Import', 'folder' => []]),
            $this->json(['id' => 'archive', 'name' => 'Importováno', 'folder' => []]),
        ]))]);
        $client = new CloudInboxClient($http, $source, 'test-token');

        self::assertSame(['folder_name' => 'Import', 'archive_name' => 'Importováno'], $client->verifyFolders());
    }

    public function testManagedSharePointUsesBrokerOnlyForMicrosoftGraphOperations(): void
    {
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'sharepoint', 'drive_id' => 'drive-id', 'folder' => 'input',
            'tenant_id' => '3af350d6-1860-4580-87aa-75822e79772e',
        ]);
        $file = ['id' => 'one', 'name' => 'scan.pdf', 'size' => 5, 'file' => [], 'cTag' => 'content',
            'eTag' => '"metadata"', 'parentReference' => ['id' => 'input']];
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            $this->json(['value' => [$file]]), new Response(302, ['Location' => 'https://example.sharepoint.com/signed']),
            new Response(200, [], 'bytes'), $this->json($file),
        ]));
        $stack->push(Middleware::history($history));
        $url = 'https://broker.example.test/api/public/purchase-cloud/microsoft';
        $client = new CloudInboxClient(new Client(['handler' => $stack]), $source, 'test-broker-token', $url);
        $item = $client->itemPages()->current()[0];
        self::assertSame('bytes', $client->download($item, 5));
        $request = $history[1]['request'];
        self::assertSame($url, (string) $request->getUri());
        self::assertSame('POST', $request->getMethod());
        self::assertSame('test-broker-token', $request->getHeaderLine(CloudInboxMicrosoftBusiness::TOKEN_HEADER));
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertSame('/v1.0/drives/drive-id/items/one/content', json_decode((string) $request->getBody(), true)['path']);
        self::assertSame('https://example.sharepoint.com/signed', (string) $history[2]['request']->getUri());
        self::assertFalse($history[2]['request']->hasHeader('Authorization'));
        self::assertFalse($history[2]['request']->hasHeader(CloudInboxMicrosoftBusiness::TOKEN_HEADER));
    }

    #[DataProvider('unexpectedDownloadHosts')]
    public function testDownloadRejectsUnexpectedDestinationWithoutRequestingIt(string $host): void
    {
        $file = ['id' => 'one', 'name' => 'scan.pdf', 'size' => 5, 'file' => [],
            'cTag' => 'content', 'eTag' => '"metadata"', 'parentReference' => ['id' => 'input']];
        $history = [];
        $client = $this->client([
            $this->json(['value' => [$file]]),
            new Response(302, ['Location' => 'https://' . $host . '/private']),
        ], $history);
        $item = $client->itemPages()->current()[0];
        try {
            $client->download($item, 5);
            self::fail('Unexpected download redirect accepted.');
        } catch (CloudInboxRemoteException $e) {
            self::assertSame('invalid_download_location', $e->errorCode);
        }
        self::assertCount(2, $history);
    }

    public static function unexpectedDownloadHosts(): array
    {
        return [
            'SharePoint lookalike' => ['sharepoint.com.example.test'],
            'personal OneDrive lookalike' => ['my.microsoftpersonalcontent.com.example.test'],
            'unrecognized personal OneDrive subdomain' => ['unrecognized.my.microsoftpersonalcontent.com'],
        ];
    }

    public function testArchiveCollisionUsesExclusiveMoveWithDeterministicAlternativeName(): void
    {
        $file = ['id' => 'one', 'name' => 'scan.pdf', 'size' => 5, 'file' => [],
            'cTag' => 'content', 'eTag' => '"metadata"', 'parentReference' => ['id' => 'input']];
        $history = [];
        $client = $this->client([
            $this->json($file), new Response(409),
            $this->json(array_replace($file, ['parentReference' => ['id' => 'archive']])),
        ], $history);
        $item = $client->get('one');
        self::assertNotNull($item);
        $client->archive($item);
        self::assertSame('"metadata"', $history[2]['request']->getHeaderLine('If-Match'));
        $update = json_decode((string) $history[2]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('archive', $update['parentReference']['id']);
        self::assertMatchesRegularExpression('/^scan-[a-f0-9]{24}\.pdf$/D', $update['name']);
    }

    public function testGoogleMoveUsesV2EtagWhenV3OmitsTheHeader(): void
    {
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'google', 'folder' => 'input', 'archive' => 'archive',
        ]);
        $v3 = ['id' => 'one', 'name' => 'test.pdf', 'size' => 5, 'headRevisionId' => 'revision', 'parents' => ['input']];
        $v2 = ['id' => 'one', 'etag' => '"metadata"', 'headRevisionId' => 'revision', 'parents' => [['id' => 'input']]];
        $mock = new MockHandler([
            $this->json($v3),
            $this->json($v2),
            $this->json(array_replace($v2, ['parents' => [['id' => 'archive']]])),
        ]);
        $client = new CloudInboxClient(new Client(['handler' => HandlerStack::create($mock)]), $source, 'token');

        $item = $client->get('one');
        self::assertNotNull($item);
        self::assertNull($item->etag);
        $client->archive($item);

        $request = $mock->getLastRequest();
        self::assertSame('PATCH', $request->getMethod());
        self::assertSame('/drive/v2/files/one', $request->getUri()->getPath());
        self::assertSame('"metadata"', $request->getHeaderLine('If-Match'));
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame('archive', $query['addParents']);
        self::assertSame('input', $query['removeParents']);
        self::assertCount(0, $mock);
    }

    public function testGoogleMoveDoesNotPatchAfterRevisionChangesBetweenMetadataRequests(): void
    {
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'google', 'folder' => 'input', 'archive' => 'archive',
        ]);
        $mock = new MockHandler([
            $this->json(['id' => 'one', 'name' => 'test.pdf', 'size' => 5, 'headRevisionId' => 'revision', 'parents' => ['input']]),
            $this->json(['id' => 'one', 'etag' => '"metadata"', 'headRevisionId' => 'new', 'parents' => [['id' => 'input']]]),
        ]);
        $client = new CloudInboxClient(new Client(['handler' => HandlerStack::create($mock)]), $source, 'token');
        $item = $client->get('one');
        self::assertNotNull($item);
        try {
            $client->archive($item);
            self::fail('A different revision must stay in the input folder.');
        } catch (CloudInboxRemoteException $e) {
            self::assertSame('content_changed', $e->errorCode);
        }
        self::assertSame('GET', $mock->getLastRequest()->getMethod());
    }

    public function testSharePointLibraryUrlIsResolvedViaGraphToStableIds(): void
    {
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'sharepoint', 'drive_id' => 'drive-id',
            'tenant_id' => '3af350d6-1860-4580-87aa-75822e79772e',
            'library_url' => 'https://example.sharepoint.com/sites/accounts/Shared%20Documents',
            'folder' => 'https://example.sharepoint.com/sites/accounts/Shared%20Documents/Forms/AllItems.aspx'
                . '?id=%2Fsites%2Faccounts%2FShared%20Documents%2FNew%20Scans',
        ]);
        $mock = new MockHandler([$this->json(['id' => 'stable-folder-id', 'folder' => [],
            'parentReference' => ['driveId' => 'drive-id']])]);
        $client = new CloudInboxClient(new Client(['handler' => HandlerStack::create($mock)]), $source, 'token');
        $resolved = $client->resolveFolderIds();
        self::assertSame('stable-folder-id', $resolved->folderId);
        self::assertSame('graph.microsoft.com', $mock->getLastRequest()->getUri()->getHost());
        self::assertSame('/v1.0/drives/drive-id/root:/New%20Scans', $mock->getLastRequest()->getUri()->getPath());
    }

    public function testBusinessOneDriveBrowserLinksResolveWithinTheInferredLibrary(): void
    {
        $browserUrl = 'https://example-my.sharepoint.com/my?id=';
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'sharepoint', 'drive_id' => 'drive-id',
            'tenant_id' => '3af350d6-1860-4580-87aa-75822e79772e',
            'folder' => $browserUrl . rawurlencode('/personal/finance_example_com/Documents/New Scans') . '&share=synthetic',
            'archive' => $browserUrl . rawurlencode('/personal/finance_example_com/Documents/New Scans/Importováno') . '&viewid=synthetic',
        ]);
        $mock = new MockHandler([
            $this->json(['id' => 'stable-folder-id', 'folder' => [], 'parentReference' => ['driveId' => 'drive-id']]),
            $this->json(['id' => 'stable-archive-id', 'folder' => [], 'parentReference' => ['driveId' => 'drive-id']]),
        ]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $resolved = new CloudInboxClient(new Client(['handler' => $stack]), $source, 'token')->resolveFolderIds();

        self::assertSame('stable-folder-id', $resolved->folderId);
        self::assertSame('stable-archive-id', $resolved->archiveId);
        self::assertSame('/v1.0/drives/drive-id/root:/New%20Scans', $history[0]['request']->getUri()->getPath());
        self::assertSame('/v1.0/drives/drive-id/root:/New%20Scans/Importov%C3%A1no', $history[1]['request']->getUri()->getPath());
        self::assertStringNotContainsString('synthetic', (string) $history[1]['request']->getUri());
    }

    public function testBusinessOneDriveBrowserLinkCannotSelectAnArchiveInAnotherLibrary(): void
    {
        $browserUrl = 'https://example-my.sharepoint.com/my?id=';
        $this->expectException(\InvalidArgumentException::class);
        CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'sharepoint', 'drive_id' => 'drive-id',
            'tenant_id' => '3af350d6-1860-4580-87aa-75822e79772e',
            'folder' => $browserUrl . rawurlencode('/personal/finance_example_com/Documents/Import'),
            'archive' => $browserUrl . rawurlencode('/personal/other_example_com/Documents/Archive'),
        ]);
    }

    public function testBusinessOneDriveLibraryLinkRejectsPathTraversal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CloudInboxSource::normalizeSharePointLinks([
            'provider' => 'sharepoint',
            'library_url' => 'https://example-my.sharepoint.com/my?id=' . rawurlencode('/personal/../Documents/Import'),
        ]);
    }

    public function testOneDriveCanDiscoverThePersonalDriveAfterConsent(): void
    {
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'onedrive', 'folder' => 'https://onedrive.live.com/?id=account%21folder',
        ]);
        $mock = new MockHandler([$this->json(['id' => 'personal-id', 'driveType' => 'personal'])]);
        $client = new CloudInboxClient(new Client(['handler' => HandlerStack::create($mock)]), $source, 'token');
        $resolved = $client->resolveFolderIds();
        self::assertSame('personal-id', $resolved->driveId);
        self::assertSame('account!folder', $resolved->folderId);
        self::assertSame('/v1.0/me/drive', $mock->getLastRequest()->getUri()->getPath());
    }

    public function testOneDriveResolvesBrowserPathsOnTheConnectedPersonalDrive(): void
    {
        $browser = 'https://onedrive.live.com/my?id=';
        $input = '/personal/0abc1234567890de/Documents/Import skenů';
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'onedrive',
            'folder' => $browser . rawurlencode($input) . '&viewid=synthetic',
            'archive' => $browser . rawurlencode($input . '/Importováno'),
        ]);
        $driveId = '0ABC1234567890DE';
        $mock = new MockHandler([
            $this->json(['id' => $driveId, 'driveType' => 'personal']),
            $this->json(['id' => 'input', 'folder' => [], 'parentReference' => ['driveId' => $driveId]]),
            $this->json(['id' => 'archive', 'folder' => [], 'parentReference' => ['driveId' => $driveId]]),
        ]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $resolved = new CloudInboxClient(new Client(['handler' => $stack]), $source, 'token')->resolveFolderIds();

        self::assertSame($driveId, $resolved->driveId);
        self::assertSame('input', $resolved->folderId);
        self::assertSame('archive', $resolved->archiveId);
        self::assertSame('/v1.0/me/drive', $history[0]['request']->getUri()->getPath());
        self::assertSame('/v1.0/drives/' . $driveId . '/root:/Import%20sken%C5%AF', $history[1]['request']->getUri()->getPath());
        self::assertSame('/v1.0/drives/' . $driveId . '/root:/Import%20sken%C5%AF/Importov%C3%A1no',
            $history[2]['request']->getUri()->getPath());
    }

    public function testOneDriveDoesNotResolveABrowserPathOnADifferentAccount(): void
    {
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'onedrive',
            'folder' => 'https://onedrive.live.com/my?id=%2Fpersonal%2F0abc1234567890de%2FDocuments%2FImport',
        ]);
        $mock = new MockHandler([$this->json(['id' => 'EEEEEEEEEEEEEEEE', 'driveType' => 'personal'])]);
        $client = new CloudInboxClient(new Client(['handler' => HandlerStack::create($mock)]), $source, 'token');
        try {
            $client->resolveFolderIds();
            self::fail('Browser path accepted for another personal account.');
        } catch (CloudInboxRemoteException $error) {
            self::assertSame('invalid_folder', $error->errorCode);
        }
        self::assertSame('/v1.0/me/drive', $mock->getLastRequest()->getUri()->getPath());
    }

    private function client(array $responses, array &$history): CloudInboxClient
    {
        $source = CloudInboxSource::fromConfig([
            'supplier_id' => 1, 'provider' => 'onedrive', 'drive_id' => 'drive-id',
            'folder' => 'https://graph.microsoft.com/v1.0/drives/drive-id/items/input', 'archive' => 'archive',
        ]);
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new CloudInboxClient(new Client(['handler' => $stack]), $source, 'test-token');
    }

    private function json(array $value): Response
    {
        return new Response(200, [], json_encode($value, JSON_THROW_ON_ERROR));
    }
}
