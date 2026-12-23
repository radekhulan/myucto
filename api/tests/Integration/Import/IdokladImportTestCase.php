<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Service\Import\IdokladClient;
use MyInvoice\Service\Import\IdokladImportService;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Celý běh importu z iDokladu nad testovací DB; HTTP API nahrazuje handler v paměti,
 * takže se nic neposílá ven. Data jsou syntetická.
 */
abstract class IdokladImportTestCase extends StockTestCase
{
    protected const PARTNER = 777001;

    /** @var array<string,list<array<string,mixed>>> endpoint iDokladu => položky */
    protected array $api = [];
    /** @var list<string> cesty všech požadavků na falešné API */
    protected array $requests = [];
    protected int $supplierId = 0;
    protected int $clientId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = [];
        $this->requests = [];

        $this->supplierId = $this->createSupplier(stockEnabled: false);
        $this->clientId = $this->client($this->supplierId);
        $this->db->pdo()->prepare('UPDATE clients SET idoklad_id = ? WHERE id = ?')
            ->execute([self::PARTNER, $this->clientId]);
        $this->db->pdo()->prepare(
            "UPDATE supplier SET idoklad_access_token = 'test', idoklad_token_expires_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = ?"
        )->execute([$this->supplierId]);

        $handler = new HandlerStack(function (RequestInterface $request) {
            $path = preg_replace('~^/v[23]/~', '', $request->getUri()->getPath()) ?? '';
            $this->requests[] = $path;
            parse_str($request->getUri()->getQuery(), $query);
            $page = (int) ($query['Page'] ?? 1);
            $items = $page === 1 ? ($this->api[$path] ?? []) : [];
            return Create::promiseFor(new Response(200, [], (string) json_encode(['Data' => ['Items' => $items, 'TotalItems' => count($items)]])));
        });
        $client = $this->container->get(IdokladClient::class);
        (new \ReflectionProperty($client, 'http'))->setValue($client, new Client(['handler' => $handler, 'http_errors' => false]));
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            foreach ($this->supplierIds as $sid) {
                $this->db->pdo()->prepare('DELETE FROM import_jobs WHERE supplier_id = ?')->execute([$sid]);
            }
        }
        parent::tearDown();
    }

    /**
     * @param array<string,mixed> $params
     * @return string log úlohy
     */
    protected function runImport(array $params = []): string
    {
        $jobs = $this->container->get(ImportJobRepository::class);
        $jobId = $jobs->create($this->supplierId, 'idoklad', $params + [
            'include_bank_accounts' => false,
            'include_clients' => false,
            'include_issued' => false,
            'include_received' => false,
            'include_receipts' => false,
            'include_proformas' => false,
            'include_sales_receipts' => false,
            'include_quotes' => false,
        ], $this->userId);
        $this->container->get(IdokladImportService::class)->run($jobId);

        $job = $jobs->findById($jobId);
        self::assertSame('completed', $job['status'], (string) ($job['log_text'] ?? ''));
        return (string) $job['log_text'];
    }

    /**
     * Řádek s cenami, jaké vrací iDoklad (`Prices` po slevách).
     *
     * @return array<string,mixed>
     */
    protected static function line(string $name, float $amount, float $net, float $rate = 21.0): array
    {
        $vat = round($net * $rate / 100, 2);
        return [
            'Name' => $name, 'Amount' => $amount, 'Unit' => 'ks', 'VatRate' => $rate, 'PriceType' => 0,
            'Prices' => ['TotalWithoutVat' => $net, 'TotalVat' => $vat, 'TotalWithVat' => $net + $vat],
        ];
    }

    /**
     * @param list<array<string,mixed>> $items
     * @param array<string,mixed>       $over
     * @return array<string,mixed>
     */
    protected static function document(int $id, string $number, array $items, array $over = []): array
    {
        return $over + [
            'Id' => $id, 'DocumentNumber' => $number, 'PartnerId' => self::PARTNER,
            'DateOfIssue' => '2026-03-05', 'DateOfTaxing' => '2026-03-05',
            'DateOfMaturity' => '2026-03-19', 'PaymentStatus' => 0, 'Items' => $items,
        ];
    }

    /** @return list<array<string,mixed>> */
    protected function rows(string $table): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT * FROM {$table} WHERE supplier_id = ? ORDER BY id");
        $stmt->execute([$this->supplierId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
