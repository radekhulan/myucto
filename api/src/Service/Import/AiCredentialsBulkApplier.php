<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Ai\AiDpaGate;
use MyInvoice\Service\Ai\AiJobService;
use MyInvoice\Service\Tenant\CrossSupplierCopyPolicy;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * „Uložit nastavení do všech firem" v AI extrakci: rozkopíruje klíč, model a volbu
 * brány aktuální firmy do dalších firem uživatele.
 *
 * Cílové firmy počítá výhradně server. Kandidáti jsou firmy z přepínače (superadmin
 * všechny, ostatní jen přiřazené) a každá zvlášť projde stejnou resolucí jako běžný
 * požadavek do té firmy: membership, per-firemní role, vázaný token i zamčená doména.
 * Zapisuje se jen tam, kde výsledná role smí `settings.ai_provider` zapisovat.
 *
 * Totéž právo musí platit i ve zdrojové firmě: klíč se dešifruje a čte jen z firmy,
 * kde uživatel AI nastavení spravuje. O obou stranách rozhoduje
 * {@see CrossSupplierAuthorization}, vlastní výklad role tu nevzniká.
 *
 * Klíč se nekopíruje jako šifrovaný blob: zdroj se dešifruje a každá firma dostane
 * vlastní šifrovanou kopii přes setCredentials klienta, stejně jako při ručním uložení.
 * Poznámky k extrakci jsou per firma a nekopírují se.
 */
final class AiCredentialsBulkApplier
{
    public const PERMISSION = 'settings.ai_provider';

    public const STATUS_UPDATED = 'updated';
    public const STATUS_CONFIGURED = 'configured';
    public const STATUS_FORBIDDEN = 'forbidden';
    public const STATUS_EU_RESIDENCY = 'eu_residency';

    public function __construct(
        private readonly AnthropicClient $anthropic,
        private readonly AzureOpenAiClient $azure,
        private readonly OpenAiClient $openai,
        private readonly GeminiClient $gemini,
        private readonly OllamaClient $ollama,
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
        private readonly SupplierAccessResolver $supplierAccess,
        private readonly CrossSupplierAuthorization $authorization,
        private readonly AiDpaGate $dpa,
        private readonly AiJobService $jobs,
        private readonly Config $config,
    ) {}

    /**
     * @return array{
     *     updated: list<array{id:int, name:string}>,
     *     skipped_configured: list<array{id:int, name:string}>,
     *     skipped_forbidden: list<array{id:int, name:string}>,
     *     skipped_constraint: list<array{id:int, name:string, reason:string}>
     * }
     */
    public function apply(
        Request $request,
        int $sourceSupplierId,
        string $provider,
        bool $onlyUnconfigured,
        ?string $ip = null,
        string $userAgent = '',
    ): array {
        $out = ['updated' => [], 'skipped_configured' => [], 'skipped_forbidden' => [], 'skipped_constraint' => []];
        // Zdrojem je aktuální firma, kterou autorizovala akce. Kdyby v ní právo přesto
        // chybělo, nic se nerozkopíruje; výjimka by tu jen shodila už uložený klíč na 500.
        if (!$this->sourceAllowed($request, $sourceSupplierId)) {
            return $out;
        }
        $source = $this->sourceFor($sourceSupplierId, $provider);

        $user   = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);

        $candidateIds = $this->authorization->candidateSupplierIds($request);
        $this->supplierAccess->preloadSupplierIds($candidateIds);
        foreach ($candidateIds as $targetId) {
            if ($targetId === $sourceSupplierId) continue;
            // Firma, do které se uživatel v tomhle kontextu nepřepne (zamčená doména,
            // vázaný token), se nevypisuje ani jménem — v přepínači ji taky nevidí.
            if ($this->authorization->scopedRequest($request, $targetId) === null) continue;
            $target = $this->gatewayRow($targetId);
            if ($target === null) continue;
            $entry = ['id' => $targetId, 'name' => $target['name']];
            if (!$this->authorization->allowsIn($request, $targetId, [self::PERMISSION], AccessLevel::WRITE)) {
                $out['skipped_forbidden'][] = $entry;
                continue;
            }

            $status = $this->applyToTarget(
                $source,
                $targetId,
                $target,
                $onlyUnconfigured,
                $userId,
                ['provider' => $provider, 'bulk_source_supplier_id' => $sourceSupplierId],
                $ip,
                $userAgent,
            );
            match ($status) {
                self::STATUS_UPDATED    => $out['updated'][] = $entry,
                self::STATUS_CONFIGURED => $out['skipped_configured'][] = $entry,
                default                 => $out['skipped_constraint'][] = $entry + ['reason' => 'eu_residency'],
            };
        }

        return $out;
    }

    /**
     * Převzetí do jedné výslovně určené firmy, typicky právě založené.
     *
     * Cíl se nebere z přepínače firem: superadmin bez členství v nové firmě v ní
     * žádný řádek `user_suppliers` nemá, a přesto ji má dostat. Oprávnění se ale
     * vyhodnotí stejně jako u hromadné akce, tedy rolí přepnutou do cílové firmy.
     * Zdroj se ověří znovu, než se jeho klíč dešifruje: volající ho vybral z porovnání,
     * mezi náhledem a uložením se ale role mohla změnit.
     *
     * Má-li zdrojová firma zapnutou AI asistenci účtování, převezme se i ta: rozsah,
     * potvrzení DPA téhož poskytovatele a vlastní pseudonymizační sůl nové firmy.
     *
     * @return self::STATUS_* výsledek; zdroj nebo cíl bez práva zápisu = STATUS_FORBIDDEN
     */
    public function applyToSupplier(
        Request $request,
        int $sourceSupplierId,
        string $provider,
        int $targetSupplierId,
        ?string $ip = null,
        string $userAgent = '',
    ): string {
        if ($targetSupplierId === $sourceSupplierId
            || !$this->sourceAllowed($request, $sourceSupplierId)
            || !$this->authorization->allowsIn($request, $targetSupplierId, [self::PERMISSION], AccessLevel::WRITE)) {
            return self::STATUS_FORBIDDEN;
        }
        $target = $this->gatewayRow($targetSupplierId);
        if ($target === null) {
            return self::STATUS_FORBIDDEN;
        }
        $source = $this->sourceFor($sourceSupplierId, $provider);
        $user   = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);

        return $this->applyToTarget(
            $source,
            $targetSupplierId,
            $target,
            false,
            $userId,
            ['provider' => $provider, 'carry_over_source_supplier_id' => $sourceSupplierId],
            $ip,
            $userAgent,
            $sourceSupplierId,
        );
    }

    /**
     * Smí uživatel v dané firmě AI nastavení spravovat, a tedy z ní klíč převzít?
     * Rozhoduje role přepnutá do té firmy včetně přepsané role, zámku domény,
     * vázaného tokenu i režimu jen ke čtení.
     */
    public function sourceAllowed(Request $request, int $supplierId): bool
    {
        return CrossSupplierCopyPolicy::allows($this->config)
            && $this->authorization->allowsIn($request, $supplierId, [self::PERMISSION], AccessLevel::WRITE);
    }

    /**
     * Mají všechny zadané firmy, které AI nastavenou mají a kde ji uživatel smí
     * spravovat, totéž nastavení? Firma bez práva `settings.ai_provider` (zápis) se
     * vynechá dřív, než se její klíč dešifruje, a do výsledku ani porovnání nevstoupí.
     *
     * „Nastavená AI" = aktivní poskytovatel firmy má použitelný klíč (stejně jako
     * odznak „Aktivní" v UI). Porovnává se dešifrovaný klíč, model nebo endpoint
     * poskytovatele, region, EU rezidence a effort. Hodnoty zůstávají v paměti
     * serveru; ven jde jen poskytovatel a seznam firem.
     *
     * @param list<int> $supplierIds
     * @return array{status:'none'|'different'|'same', provider:?string, source_supplier_id:?int, supplier_ids:list<int>}
     */
    public function uniformConfiguration(Request $request, array $supplierIds): array
    {
        $configured = [];
        $fingerprints = [];
        $provider = null;
        foreach ($supplierIds as $supplierId) {
            if (!$this->sourceAllowed($request, $supplierId)) continue;
            $row = $this->gatewayRow($supplierId);
            if ($row === null) continue;
            $creds = $this->clientFor($row['ai_provider'])->getCredentials($supplierId);
            if ($creds === null) continue;
            ksort($creds);
            $fingerprints[hash('sha256', json_encode([
                $row['ai_provider'],
                $creds,
                $row['ai_data_region'],
                $row['ai_eu_residency_required'],
                $row['ai_effort'],
            ], JSON_THROW_ON_ERROR))] = true;
            $configured[] = $supplierId;
            $provider ??= $row['ai_provider'];
        }

        $status = match (true) {
            $configured === []       => 'none',
            count($fingerprints) > 1 => 'different',
            default                  => 'same',
        };

        return [
            'status'             => $status,
            'provider'           => $status === 'same' ? $provider : null,
            'source_supplier_id' => $status === 'same' ? $configured[0] : null,
            'supplier_ids'       => $configured,
        ];
    }

    /**
     * @return array{provider:string, client:LlmGatewayInterface, creds:array<string,string>, row:array{name:string, ai_provider:string, ai_data_region:string, ai_eu_residency_required:bool, ai_effort:string}, region:string}
     */
    private function sourceFor(int $sourceSupplierId, string $provider): array
    {
        $client = $this->clientFor($provider);
        $creds  = $client->getCredentials($sourceSupplierId);
        $row    = $this->gatewayRow($sourceSupplierId);
        if ($creds === null || $row === null) {
            throw new \DomainException('Aktuální firma nemá pro poskytovatele uložený klíč.');
        }

        return [
            'provider' => $provider,
            'client'   => $client,
            'creds'    => $creds,
            'row'      => $row,
            'region'   => $client->capabilities($sourceSupplierId)->dataRegion,
        ];
    }

    /**
     * Zápis do jedné cílové firmy: EU rezidence, šifrovaná kopie klíče a nastavení
     * brány, audit. Oprávnění ve zdroji i cíli ověřuje volající přes
     * {@see CrossSupplierAuthorization}. Firma atomicky; uvnitř cizí transakce přes savepoint.
     *
     * @param array{provider:string, client:LlmGatewayInterface, creds:array<string,string>, row:array{name:string, ai_provider:string, ai_data_region:string, ai_eu_residency_required:bool, ai_effort:string}, region:string} $source
     * @param array{name:string, ai_provider:string, ai_data_region:string, ai_eu_residency_required:bool, ai_effort:string} $target
     * @param array<string,mixed> $auditPayload
     * @return self::STATUS_*
     */
    private function applyToTarget(
        array $source,
        int $targetId,
        array $target,
        bool $onlyUnconfigured,
        int $userId,
        array $auditPayload,
        ?string $ip,
        string $userAgent,
        ?int $assistSourceId = null,
    ): string {
        $provider = $source['provider'];
        $client   = $source['client'];

        // „Nastavená AI" = aktivní poskytovatel firmy má použitelný klíč — stejná
        // definice jako odznak „Aktivní" v UI.
        if ($onlyUnconfigured
            && $this->clientFor($target['ai_provider'])->getCredentials($targetId) !== null) {
            return self::STATUS_CONFIGURED;
        }

        // EU rezidence se nikdy nesnižuje: firma, která ji vyžaduje, ji vyžaduje dál.
        $euRequired = $source['row']['ai_eu_residency_required'] || $target['ai_eu_residency_required'];
        if ($euRequired && strtolower($source['region']) !== 'eu') {
            return self::STATUS_EU_RESIDENCY;
        }

        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        $ownsTransaction ? $pdo->beginTransaction() : $pdo->exec('SAVEPOINT ai_bulk_target');
        $rollback = static function () use ($pdo, $ownsTransaction): void {
            if ($ownsTransaction) {
                if ($pdo->inTransaction()) $pdo->rollBack();
            } elseif ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ai_bulk_target');
            }
        };
        try {
            $this->persist($provider, $targetId, $source['creds']);
            $sets   = ['ai_provider = ?', 'ai_data_region = ?', 'ai_eu_residency_required = ?'];
            $params = [$provider, $source['row']['ai_data_region'], (int) $euRequired];
            if ($this->db->hasColumn('supplier', 'ai_effort')) {
                $sets[]   = 'ai_effort = ?';
                $params[] = $source['row']['ai_effort'];
            }
            $params[] = $targetId;
            $pdo->prepare('UPDATE supplier SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);

            // Pojistka po zápisu: region se počítá z uložené konfigurace cílové firmy.
            (new ResidencyPolicy())->assertAllowed($provider, $client->capabilities($targetId)->dataRegion, $euRequired);

            if ($assistSourceId !== null) {
                $assistScope = $this->carryAssist($assistSourceId, $targetId, $provider, $userId);
                if ($assistScope !== null) {
                    $auditPayload['ai_assist_scope'] = $assistScope;
                }
            }

            $this->logger->log(
                'import.ai_credentials_set',
                $userId,
                'supplier',
                $targetId,
                $auditPayload,
                $ip,
                $userAgent,
                $targetId,
            );
            $ownsTransaction ? $pdo->commit() : $pdo->exec('RELEASE SAVEPOINT ai_bulk_target');
        } catch (ResidencyViolationException) {
            $rollback();
            return self::STATUS_EU_RESIDENCY;
        } catch (\Throwable $e) {
            $rollback();
            throw $e;
        }

        return self::STATUS_UPDATED;
    }

    /**
     * AI asistence účtování zdrojové firmy do cílové, volá se uvnitř transakce cíle.
     * Převezme se jen zapnutá asistence s potvrzeným DPA téhož poskytovatele (nebo
     * s výjimkou lokální Ollamy). Sůl se nekopíruje, každá firma má vlastní.
     *
     * @return string|null převzatý rozsah, null = nic se nepřevzalo
     */
    private function carryAssist(int $sourceId, int $targetId, string $provider, int $userId): ?string
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT ai_assist_enabled, ai_assist_scope FROM supplier WHERE id = ?');
        $stmt->execute([$sourceId]);
        $source = $stmt->fetch(\PDO::FETCH_ASSOC);
        $scope = is_array($source) ? (string) $source['ai_assist_scope'] : '';
        if (!is_array($source) || (int) $source['ai_assist_enabled'] !== 1 || $scope === '') {
            return null;
        }
        $sourceConfirmed = $this->dpa->confirmations($sourceId)[$provider] ?? null;
        if ($sourceConfirmed === null && !$this->dpa->isExempt($targetId, $provider)) {
            return null;
        }

        $stmt = $pdo->prepare('SELECT ai_pseudo_salt, ai_dpa_confirmations FROM supplier WHERE id = ? FOR UPDATE');
        $stmt->execute([$targetId]);
        $target = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $confirmations = json_decode((string) ($target['ai_dpa_confirmations'] ?? '{}'), true);
        if (!is_array($confirmations)) {
            $confirmations = [];
        }
        if ($sourceConfirmed !== null) {
            $confirmations[$provider] = [
                'confirmed_at'             => gmdate('c'),
                'user_id'                  => $userId,
                'carried_from_supplier_id' => $sourceId,
            ];
        }
        $salt = $target['ai_pseudo_salt'] ?? null;
        if (!is_string($salt) || strlen($salt) !== 32) {
            $salt = random_bytes(32);
        }
        $pdo->prepare(
            'UPDATE supplier SET ai_assist_enabled = 1, ai_assist_scope = ?, ai_pseudo_salt = ?, ai_dpa_confirmations = ? WHERE id = ?'
        )->execute([
            $scope, $salt, json_encode($confirmations, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $targetId,
        ]);

        $scopes = explode(',', $scope);
        if (in_array('bank_tx', $scopes, true)) {
            $this->jobs->enqueue($targetId, 'embed_backfill', 'bank_transaction', 0);
        }
        if (in_array('purchase_invoices', $scopes, true)) {
            $this->jobs->enqueue($targetId, 'embed_backfill', 'purchase_invoice', 0);
        }

        return $scope;
    }

    /** @param array<string,?string> $creds */
    private function persist(string $provider, int $supplierId, array $creds): void
    {
        match ($provider) {
            'anthropic'    => $this->anthropic->setCredentials(
                $supplierId, $creds['api_key'], $creds['stored_model'] ?? $creds['default_model'] ?? null, (string) ($creds['workspace_id'] ?? ''),
            ),
            'azure_openai' => $this->azure->setCredentials(
                $supplierId, $creds['api_key'], $creds['endpoint'] ?? null, $creds['deployment'] ?? null, $creds['api_version'] ?? null,
            ),
            'openai'       => $this->openai->setCredentials($supplierId, $creds['api_key'], $creds['stored_model'] ?? $creds['default_model'] ?? null, $creds['base_url'] ?? null),
            'gemini'       => $this->gemini->setCredentials($supplierId, $creds['api_key'], $creds['stored_model'] ?? $creds['default_model'] ?? null),
            'ollama'       => $this->ollama->setCredentials($supplierId, $creds['base_url'], $creds['default_model'], $creds['api_key']),
        };
    }

    private function clientFor(string $provider): LlmGatewayInterface
    {
        return match ($provider) {
            'azure_openai' => $this->azure,
            'openai'       => $this->openai,
            'gemini'       => $this->gemini,
            'ollama'       => $this->ollama,
            default        => $this->anthropic,
        };
    }

    /** @return array{name:string, ai_provider:string, ai_data_region:string, ai_eu_residency_required:bool, ai_effort:string}|null */
    private function gatewayRow(int $supplierId): ?array
    {
        $effort = $this->db->hasColumn('supplier', 'ai_effort') ? 'ai_effort' : 'NULL AS ai_effort';
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(NULLIF(display_name, ''), company_name) AS name,
                    ai_provider, ai_data_region, ai_eu_residency_required, {$effort}
               FROM supplier WHERE id = ?"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) return null;
        $effortValue = (string) ($row['ai_effort'] ?? '');
        return [
            'name'                     => (string) $row['name'],
            'ai_provider'              => (string) ($row['ai_provider'] ?: 'anthropic'),
            'ai_data_region'           => (string) ($row['ai_data_region'] ?: 'us'),
            'ai_eu_residency_required' => (bool) $row['ai_eu_residency_required'],
            'ai_effort'                => in_array($effortValue, LlmProviderCapabilities::EFFORTS, true)
                ? $effortValue
                : LlmProviderCapabilities::EFFORT_DEFAULT,
        ];
    }
}
