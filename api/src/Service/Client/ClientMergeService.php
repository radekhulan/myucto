<?php

declare(strict_types=1);

namespace MyInvoice\Service\Client;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Support\CompanyIdNormalizer;
use PDO;
use PDOException;

/**
 * Sloučení duplicitní karty partnera (zdroj) do jiné karty téže firmy (cíl).
 *
 * Všechny vazby na `clients.id` se přepnou na cíl: vystavené a přijaté doklady,
 * objednávky, zápočty, ostatní položky, interní doklady, zakázky, opakované faktury,
 * ceny, párovací mapy banky, bankovní účty, e-mailové kontakty, dimenze, dokumenty…
 * Doklady si ponechávají snapshot partnera (Kniha DPH, KH i tisk berou údaje z něj),
 * mění se jen vazba. Účetní deník partnera nenese (saldo jde přes vazbu dokladu),
 * takže zaúčtované zápisy zůstávají beze změny a saldokonto se sečte pod cílem.
 *
 * Na cíl se doplní prázdné údaje ze zdroje, zdroj se archivuje a označí
 * `merged_into_client_id`. Vše běží v jedné transakci a zapíše se do auditu.
 * Náhled ({@see preview()}) vrací tytéž počty bez zápisu.
 *
 * Seznam vazeb je {@see REFERENCES}. Test `ClientMergeReferenceCoverageTest` selže,
 * když ve schématu přibude sloupec odkazující na klienta, o kterém tu nikdo nerozhodl.
 * Pro jistotu služba i za běhu odmítne sloučení, když zdroj drží cizí klíč, který nezná.
 */
final class ClientMergeService
{
    /** Vazba se přepne na cíl. */
    public const MOVE = 'move';
    /** Neměnná evidence (revize SVJ, kapitálové zdroje spolku): vazba na zdroj sloučení zastaví. */
    public const BLOCK = 'block';
    /** Vazba záměrně zůstává u archivované zdrojové karty (důvod v `reason`). */
    public const KEEP = 'keep';
    /** Vlastní obsluha ve službě (deduplikace, cache). */
    public const CUSTOM = 'custom';

    /** Konflikt unikátního klíče: řádek zdroje se zahodí, platí hodnota cíle (nastavení). */
    public const KEEP_TARGET = 'keep_target';
    /** Konflikt unikátního klíče: sloučení se odmítne (duplicitní doklad). */
    public const REFUSE = 'refuse';

    /**
     * Sloupce odkazující na `clients.id`.
     *
     * - `mode`: MOVE / BLOCK / KEEP / CUSTOM
     * - `unique`: ostatní sloupce unikátních klíčů s vazbou (bez `supplier_id`)
     * - `conflict`: KEEP_TARGET nebo REFUSE při shodě unikátního klíče
     * - `tenant`: false, když tabulka nemá `supplier_id` (zdroj je ověřený pro firmu)
     *
     * @var array<string, array{mode:string, unique?:list<list<string>>, conflict?:string, tenant?:bool, reason?:string}>
     */
    public const REFERENCES = [
        'accrual_items.partner_id' => ['mode' => self::MOVE],
        'bank_card_merchant_map.client_id' => ['mode' => self::MOVE, 'unique' => [['merchant_key']], 'conflict' => self::KEEP_TARGET],
        'bank_counterparty_map.client_id' => ['mode' => self::MOVE],
        'client_bank_accounts.client_id' => ['mode' => self::CUSTOM],
        'client_email_contacts.client_id' => ['mode' => self::CUSTOM, 'tenant' => false],
        'client_revenue_cache.client_id' => ['mode' => self::CUSTOM, 'tenant' => false],
        'clients.merged_into_client_id' => ['mode' => self::MOVE],
        'dimension_defaults.client_id' => ['mode' => self::MOVE, 'unique' => [['dimension_type_id']], 'conflict' => self::KEEP_TARGET],
        'expense_classification_rules.vendor_client_id' => ['mode' => self::MOVE],
        'fuelings.vendor_id' => ['mode' => self::MOVE],
        'internal_documents.partner_id' => ['mode' => self::MOVE],
        'invoice_counters.client_id' => ['mode' => self::KEEP,
            'reason' => 'Čítače vlastní číselné řady zdrojové karty zůstávají u archivované karty; nové doklady cíle číslují podle jeho nastavení.'],
        'invoices.client_id' => ['mode' => self::MOVE],
        'nonprofit_capital_sources.provider_id' => ['mode' => self::BLOCK],
        'nonprofit_funding_revisions.provider_id' => ['mode' => self::BLOCK],
        'nonprofit_funding_work_sources.provider_id' => ['mode' => self::MOVE],
        'nonprofit_members.client_id' => ['mode' => self::MOVE, 'unique' => [[]], 'conflict' => self::REFUSE],
        'nonprofit_membership_charge_claims.client_id' => ['mode' => self::BLOCK],
        'offset_agreements.partner_id' => ['mode' => self::MOVE],
        'other_items.partner_id' => ['mode' => self::MOVE],
        'price_list_customer_overrides.client_id' => ['mode' => self::MOVE, 'unique' => [['price_list_item_id', 'currency_code']], 'conflict' => self::KEEP_TARGET],
        'projects.client_id' => ['mode' => self::MOVE, 'tenant' => false],
        'property_claim_party_members.client_id' => ['mode' => self::BLOCK],
        'property_opening_parties.client_id' => ['mode' => self::BLOCK],
        'property_opening_recipients.client_id' => ['mode' => self::BLOCK],
        'property_revision_members.client_id' => ['mode' => self::BLOCK],
        'property_revision_roles.client_id' => ['mode' => self::BLOCK],
        'procurement_documents.vendor_id' => ['mode' => self::BLOCK],
        'purchase_invoices.vendor_id' => ['mode' => self::MOVE,
            'unique' => [['vendor_invoice_number', 'issue_date', 'vendor_number_seq']], 'conflict' => self::REFUSE],
        'purchase_orders.vendor_id' => ['mode' => self::MOVE],
        'purchase_recurring_contracts.vendor_id' => ['mode' => self::MOVE,
            'unique' => [['currency_id', 'document_kind', 'contract_reference']], 'conflict' => self::REFUSE],
        'recurring_invoice_templates.client_id' => ['mode' => self::MOVE],
        'sales_orders.client_id' => ['mode' => self::MOVE],
        'sales_quotes.client_id' => ['mode' => self::MOVE],
        'small_assets.vendor_client_id' => ['mode' => self::MOVE],
        'stock_item_customer_prices.client_id' => ['mode' => self::MOVE, 'unique' => [['stock_item_id', 'currency_code']], 'conflict' => self::KEEP_TARGET],
        'stock_item_vendors.client_id' => ['mode' => self::MOVE, 'unique' => [['stock_item_id']], 'conflict' => self::KEEP_TARGET],
        'stock_purchase_matches.vendor_id' => ['mode' => self::MOVE],
        'stock_return_matches.vendor_id' => ['mode' => self::MOVE],
        'stock_receipt_import_profiles.vendor_id' => ['mode' => self::MOVE],
        'tax_related_party_adjustments.client_id' => ['mode' => self::MOVE],
        'unit_charge_parties.client_id' => ['mode' => self::BLOCK],
        'unit_credit_parties.client_id' => ['mode' => self::BLOCK],
        'unit_payment_allocations.debtor_id' => ['mode' => self::BLOCK],
        'work_report_links.client_id' => ['mode' => self::MOVE],
    ];

    /**
     * Celočíselné sloupce bez cizího klíče, které se jménem podobají vazbě na klienta
     * (`client_id`, `*_client_id`, `vendor_id`, `partner_id`…), ale na kartu partnera
     * neodkazují. Klíč `tabulka.sloupec`, hodnota = důvod.
     *
     * @var array<string, string>
     */
    public const NOT_CLIENT_REFERENCES = [];

    /**
     * Vazby bez sloupce s cizím klíčem: polymorfní řádky (druh v jiném sloupci)
     * a mapy převodů. Tabulka => [sloupec ID, podmínka druhu].
     *
     * @var array<string, array{0:string, 1:string}>
     */
    public const POLYMORPHIC = [
        'document_links' => ['entity_id', "entity_type = 'client'"],
        'stereo_nx_import_map' => ['target_id', "kind = 'client'"],
        'helios_import_map' => ['target_id', "kind IN ('partner', 'partner_new')"],
    ];

    /** Šablony rozvrhů (JSON), které nesou `partner_id`. */
    public const TEMPLATE_JSON = ['other_item_schedules', 'internal_document_schedules'];

    /** Údaje, které se na cíl doplní ze zdroje, když je cíl nemá. */
    private const FILL_FIELDS = [
        'first_name', 'last_name', 'ic', 'dic', 'tax_number', 'main_email', 'phone', 'note',
        'default_expense_category_id', 'default_revenue_category_id', 'default_payment_method', 'price_level_id',
        'payable_account_code', 'receivable_account_code', 'advance_paid_account_code', 'advance_paid_vat_account_code',
    ];
    /** Adresa se převezme jen celá, když ji cíl nemá vůbec. */
    private const ADDRESS_FIELDS = ['street', 'city', 'zip', 'country_id'];
    /** Role partnera se sčítají (zákazník i dodavatel). */
    private const FLAG_FIELDS = ['is_customer', 'is_vendor', 'is_fuel_station'];

    /** @var array<string, true>|null */
    private ?array $knownForeignKeys = null;

    public function __construct(
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
        private readonly StatsRecomputer $stats,
    ) {}

    /**
     * Náhled sloučení: co se přesune, co se doplní a co sloučení brání. Nic nemění.
     *
     * @return array<string, mixed>
     */
    public function preview(int $supplierId, int $sourceId, int $targetId): array
    {
        [$source, $target] = $this->cards($supplierId, $sourceId, $targetId, false);

        return $this->plan($supplierId, $source, $target);
    }

    /**
     * Provede sloučení. Při překážce vyhodí {@see ClientMergeException} a nic nezmění.
     *
     * @return array<string, mixed> plán s počty skutečně přesunutých vazeb
     */
    public function merge(int $supplierId, int $sourceId, int $targetId, ?int $userId = null, ?string $ip = null, ?string $userAgent = null): array
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            [$source, $target] = $this->cards($supplierId, $sourceId, $targetId, true);
            $plan = $this->plan($supplierId, $source, $target, true);
            if ($plan['conflicts'] !== []) {
                throw new ClientMergeException('merge_conflict', (string) $plan['conflicts'][0]['message'], 409, $plan['conflicts']);
            }
            $this->apply($supplierId, $sourceId, $targetId, $plan);
            $this->logger->log('client.merged', $userId, 'client', $targetId, [
                'source_id'   => $sourceId,
                'source_name' => (string) $source['company_name'],
                'moved'       => self::countsBy($plan['references'], 'rows'),
                'discarded'   => self::countsBy($plan['references'], 'discarded'),
                'filled'      => array_keys($plan['fill']),
            ], $ip, $userAgent, $supplierId);
            $this->logger->log('client.merged_into', $userId, 'client', $sourceId, [
                'target_id'   => $targetId,
                'target_name' => (string) $target['company_name'],
            ], $ip, $userAgent, $supplierId);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Trigger neměnné evidence (SIGNAL 45000) = vazba, kterou nelze přepsat; ne chyba aplikace.
            if (!TransactionFailure::aborted($e) && $e instanceof PDOException && ($e->errorInfo[0] ?? '') === '45000') {
                throw new ClientMergeException('immutable_reference',
                    'Zdrojová karta je vedena v neměnné evidenci, kterou nelze převést na jinou kartu.', 409, [], $e);
            }
            throw $e;
        }

        // Cache obratů je vedlejší přepočet: chyba nesmí změnit výsledek provedeného sloučení.
        try {
            $this->stats->recomputeMany([$targetId, $sourceId]);
        } catch (\Throwable) {
        }

        return $plan;
    }

    /**
     * Načte obě karty firmy (při sloučení se zámkem) a ověří základní podmínky.
     *
     * @return array{0: array<string,mixed>, 1: array<string,mixed>}
     */
    private function cards(int $supplierId, int $sourceId, int $targetId, bool $lock): array
    {
        if ($sourceId <= 0 || $targetId <= 0) {
            throw new ClientMergeException('validation_failed', 'Vyberte zdrojovou i cílovou kartu.', 400);
        }
        if ($sourceId === $targetId) {
            throw new ClientMergeException('same_client', 'Kartu nelze sloučit samu se sebou.', 400);
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM clients WHERE supplier_id = ? AND id IN (?, ?) ORDER BY id' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $sourceId, $targetId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(int) $row['id']] = $row;
        }
        // Karta jiné firmy se chová stejně jako neexistující (nic o ní neprozradit).
        if (!isset($rows[$sourceId], $rows[$targetId])) {
            throw new ClientMergeException('not_found', 'Klient nenalezen.', 404);
        }

        return [$rows[$sourceId], $rows[$targetId]];
    }

    /**
     * @param array<string,mixed> $source
     * @param array<string,mixed> $target
     * @return array<string, mixed>
     */
    private function plan(int $supplierId, array $source, array $target, bool $lock = false): array
    {
        $sourceId = (int) $source['id'];
        $targetId = (int) $target['id'];
        $conflicts = [];
        $warnings = [];

        foreach ([$source, $target] as $card) {
            if ((int) $card['is_walk_in'] === 1) {
                $conflicts[] = self::conflict('walk_in', 'Systémovou kartu koncového zákazníka nelze slučovat.');
            }
        }
        if ($source['merged_into_client_id'] !== null) {
            $conflicts[] = self::conflict('already_merged', 'Zdrojová karta už byla sloučena do jiné karty.');
        }
        if ($target['merged_into_client_id'] !== null) {
            $conflicts[] = self::conflict('target_merged', 'Cílová karta byla sloučena do jiné karty; vyberte kartu, která zůstává.');
        }
        if ($target['archived_at'] !== null) {
            $conflicts[] = self::conflict('target_archived', 'Cílová karta je archivovaná. Vyberte aktivní kartu, nebo cílovou kartu nejdříve obnovte.');
        }
        foreach (['ic' => 'IČO', 'dic' => 'DIČ'] as $field => $label) {
            $a = CompanyIdNormalizer::$field($source[$field] ?? null);
            $b = CompanyIdNormalizer::$field($target[$field] ?? null);
            if ($a !== null && $b !== null && $a !== $b) {
                $conflicts[] = self::conflict('identity_mismatch', "Karty mají rozdílné {$label} ({$source[$field]} a {$target[$field]}); sloučit lze jen karty téhož subjektu.",
                    ['field' => $field, 'source' => (string) $source[$field], 'target' => (string) $target[$field]]);
            }
        }

        $settings = $this->db->pdo()->prepare('SELECT configuration FROM purchase_approval_workflow_settings
            WHERE supplier_id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $settings->execute([$supplierId]);
        $configuration = json_decode((string) ($settings->fetchColumn() ?: '{}'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($configuration['rules'] ?? [] as $rule) {
            if ((int) ($rule['vendor_id'] ?? 0) === $sourceId) {
                $conflicts[] = self::conflict('approval_vendor',
                    'Ve schvalovacích pravidlech nejprve nahraďte zdrojového dodavatele cílovou kartou a ověřte cestu schválení.');
                break;
            }
        }

        $references = [];
        $counts = $this->sourceCounts($supplierId, $sourceId);
        foreach (self::REFERENCES as $key => $definition) {
            [$table, $column] = explode('.', $key, 2);
            $rows = $counts[$key] ?? 0;
            if ($rows === 0) {
                continue;
            }
            $entry = ['table' => $table, 'column' => $column, 'rows' => $rows, 'discarded' => 0, 'merged' => 0, 'mode' => $definition['mode']];
            if ($definition['mode'] === self::BLOCK) {
                $conflicts[] = self::conflict('immutable_reference',
                    "Zdrojová karta je vedena v neměnné evidenci ({$table}), kterou nelze převést na jinou kartu.", ['table' => $table, 'count' => $rows]);
            } elseif ($definition['mode'] === self::MOVE && isset($definition['conflict'])) {
                $clashes = $this->uniqueClashes($supplierId, $table, $column, $definition, $sourceId, $targetId);
                if ($clashes > 0 && $definition['conflict'] === self::REFUSE) {
                    $conflicts[] = self::uniqueConflict($table, $clashes);
                } elseif ($clashes > 0) {
                    $entry['discarded'] = $clashes;
                    $entry['rows'] -= $clashes;
                }
            } elseif ($key === 'client_bank_accounts.client_id' || $key === 'client_email_contacts.client_id') {
                $entry['merged'] = $this->customDuplicates($table, $sourceId, $targetId);
                $entry['rows'] -= $entry['merged'];
            }
            // Zablokované vazby hlásí překážka, ponechané (čítače řady) varování; nepřecházejí.
            // Cache obratů se jen přepočte.
            if (($definition['mode'] === self::MOVE || $definition['mode'] === self::CUSTOM) && $table !== 'client_revenue_cache') {
                $references[] = $entry;
            }
        }

        if (($counts['nonprofit_members.client_id'] ?? 0) > 0 && $this->memberHasCharges($supplierId, $sourceId)) {
            $conflicts[] = self::conflict('immutable_reference',
                'Člen spolku vedený na zdrojové kartě má předepsané příspěvky; jeho kartu nelze změnit.', ['table' => 'nonprofit_membership_charge_cases']);
        }

        foreach (self::POLYMORPHIC as $table => [$column]) {
            $rows = $counts[$table . '.' . $column] ?? 0;
            if ($rows === 0) {
                continue;
            }
            $merged = $table === 'document_links' ? $this->documentLinkDuplicates($supplierId, $sourceId, $targetId) : 0;
            $references[] = ['table' => $table, 'column' => $column, 'rows' => $rows - $merged, 'discarded' => 0, 'merged' => $merged, 'mode' => self::MOVE];
        }
        foreach (self::TEMPLATE_JSON as $table) {
            $rows = count($this->templateRows($supplierId, $table, $sourceId));
            if ($rows > 0) {
                $references[] = ['table' => $table, 'column' => 'template_json', 'rows' => $rows, 'discarded' => 0, 'merged' => 0, 'mode' => self::MOVE];
            }
        }

        foreach ($this->unknownForeignKeys() as [$table, $column]) {
            $tenant = $this->db->hasColumn($table, 'supplier_id');
            $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM `{$table}` WHERE " . ($tenant ? 'supplier_id = ? AND ' : '') . "`{$column}` = ?");
            $stmt->execute($tenant ? [$supplierId, $sourceId] : [$sourceId]);
            if ((int) $stmt->fetchColumn() > 0) {
                $conflicts[] = self::conflict('unknown_reference',
                    "Zdrojovou kartu používá evidence ({$table}), kterou slučování zatím neumí převést.", ['table' => $table]);
            }
        }

        if ($this->hasOwnNumbering($supplierId, $source)) {
            $warnings[] = ['code' => 'own_numbering', 'message' => 'Zdrojová karta má vlastní číslování dokladů. Vydaná čísla se nemění, nové doklady cílové karty se číslují podle jejího nastavení.'];
        }
        foreach ($references as $entry) {
            if ($entry['discarded'] > 0) {
                $warnings[] = ['code' => 'discarded', 'message' => "Nastavení zdrojové karty v {$entry['table']} ({$entry['discarded']}×) se zahodí, cílová karta má vlastní.",
                    'params' => ['table' => $entry['table'], 'count' => $entry['discarded']]];
            }
        }

        return [
            'source'     => self::summary($source),
            'target'     => self::summary($target),
            'references' => $references,
            'total'      => array_sum(array_column($references, 'rows')),
            'fill'       => self::fill($source, $target),
            'conflicts'  => $conflicts,
            'warnings'   => $warnings,
            'can_merge'  => $conflicts === [],
        ];
    }

    /**
     * Počty řádků zdroje ve všech vazbách jedním dotazem (každý poddotaz po indexu vazby).
     *
     * @return array<string, int>
     */
    private function sourceCounts(int $supplierId, int $sourceId): array
    {
        $parts = [];
        $params = [];
        $keys = [];
        foreach (self::REFERENCES as $key => $definition) {
            [$table, $column] = explode('.', $key, 2);
            if ($definition['tenant'] ?? true) {
                $parts[] = "(SELECT COUNT(*) FROM `{$table}` WHERE supplier_id = ? AND `{$column}` = ?)";
                array_push($params, $supplierId, $sourceId);
            } else {
                $parts[] = "(SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = ?)";
                $params[] = $sourceId;
            }
            $keys[] = $key;
        }
        foreach (self::POLYMORPHIC as $table => [$column, $kind]) {
            $parts[] = "(SELECT COUNT(*) FROM `{$table}` WHERE supplier_id = ? AND {$kind} AND `{$column}` = ?)";
            array_push($params, $supplierId, $sourceId);
            $keys[] = $table . '.' . $column;
        }
        $stmt = $this->db->pdo()->prepare('SELECT ' . implode(', ', $parts));
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_NUM) ?: [];
        $out = [];
        foreach ($keys as $i => $key) {
            $out[$key] = (int) ($row[$i] ?? 0);
        }

        return $out;
    }

    /**
     * Kolik řádků zdroje by po přepnutí narazilo na unikátní klíč (cíl už má řádek se
     * stejným klíčem). NULL se jako v unikátním indexu nepovažuje za shodu.
     *
     * @param array{mode:string, unique?:list<list<string>>, conflict?:string, tenant?:bool} $definition
     */
    private function uniqueClashes(int $supplierId, string $table, string $column, array $definition, int $sourceId, int $targetId): int
    {
        $total = 0;
        foreach ($definition['unique'] ?? [] as $keyColumns) {
            [$join, $params] = $this->clashJoin($supplierId, $table, $column, $keyColumns, $definition['tenant'] ?? true, $sourceId, $targetId);
            $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM `{$table}` s {$join}");
            $stmt->execute($params);
            $total = max($total, (int) $stmt->fetchColumn());
        }

        return $total;
    }

    /**
     * JOIN řádků zdroje (`s`) na řádky cíle (`x`) se shodným unikátním klíčem.
     *
     * @param list<string> $keyColumns
     * @return array{0:string, 1:list<int>}
     */
    private function clashJoin(int $supplierId, string $table, string $column, array $keyColumns, bool $tenant, int $sourceId, int $targetId): array
    {
        $on = ["x.`{$column}` = ?"];
        foreach ($keyColumns as $key) {
            $on[] = "x.`{$key}` = s.`{$key}`";
        }
        if ($tenant) {
            $on[] = 'x.supplier_id = s.supplier_id';
        }
        $where = ($tenant ? 's.supplier_id = ? AND ' : '') . "s.`{$column}` = ?";

        return ["JOIN `{$table}` x ON " . implode(' AND ', $on) . " WHERE {$where}",
            $tenant ? [$targetId, $supplierId, $sourceId] : [$targetId, $sourceId]];
    }

    /** Bankovní účty / e-mailové kontakty zdroje, které cíl už má (sjednotí se). */
    private function customDuplicates(string $table, int $sourceId, int $targetId): int
    {
        $on = $table === 'client_bank_accounts'
            ? 'x.account_key = s.account_key AND x.bank_key = s.bank_key'
            : 'x.email = s.email';
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(DISTINCT s.id) FROM `{$table}` s JOIN `{$table}` x ON x.client_id = ? AND {$on} WHERE s.client_id = ?");
        $stmt->execute([$targetId, $sourceId]);

        return (int) $stmt->fetchColumn();
    }

    private function documentLinkDuplicates(int $supplierId, int $sourceId, int $targetId): int
    {
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM document_links s
            JOIN document_links x ON x.supplier_id = s.supplier_id AND x.document_id = s.document_id AND x.entity_type = 'client' AND x.entity_id = ?
            WHERE s.supplier_id = ? AND s.entity_type = 'client' AND s.entity_id = ?");
        $stmt->execute([$targetId, $supplierId, $sourceId]);

        return (int) $stmt->fetchColumn();
    }

    /** Člen s předpisem příspěvků je neměnný (trigger `trg_nm_immutable_update`). */
    private function memberHasCharges(int $supplierId, int $sourceId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT EXISTS(SELECT 1 FROM nonprofit_members m
            JOIN nonprofit_membership_charge_cases c ON c.supplier_id = m.supplier_id AND c.member_id = m.id
            WHERE m.supplier_id = ? AND m.client_id = ?)');
        $stmt->execute([$supplierId, $sourceId]);

        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * @param array<string,mixed> $source
     */
    private function hasOwnNumbering(int $supplierId, array $source): bool
    {
        foreach (['invoice_number_format', 'proforma_number_format', 'credit_note_number_format'] as $field) {
            if (trim((string) ($source[$field] ?? '')) !== '') {
                return true;
            }
        }
        $stmt = $this->db->pdo()->prepare("SELECT EXISTS(SELECT 1 FROM number_series WHERE supplier_id = ? AND scope_type = 'client' AND scope_id = ?)");
        $stmt->execute([$supplierId, (int) $source['id']]);

        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * Šablony rozvrhů, jejichž `partner_id` míří na zdroj.
     *
     * @return list<array{id:int, template_json:string}>
     */
    private function templateRows(int $supplierId, string $table, int $sourceId): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT id, template_json FROM `{$table}`
            WHERE supplier_id = ? AND JSON_VALUE(template_json, '$.partner_id') = ?");
        $stmt->execute([$supplierId, (string) $sourceId]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'template_json' => (string) $r['template_json']],
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Cizí klíče na `clients.id`, které {@see REFERENCES} nezná (nový modul nasazený
     * dřív než úprava slučování).
     *
     * @return list<array{0:string, 1:string}>
     */
    private function unknownForeignKeys(): array
    {
        if ($this->knownForeignKeys === null) {
            $this->knownForeignKeys = [];
            $stmt = $this->db->pdo()->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE()
                  AND REFERENCED_TABLE_NAME = 'clients' AND REFERENCED_COLUMN_NAME = 'id'");
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
                $this->knownForeignKeys[$table . '.' . $column] = true;
            }
        }
        $out = [];
        foreach (array_keys($this->knownForeignKeys) as $key) {
            if (!isset(self::REFERENCES[$key])) {
                $out[] = explode('.', $key, 2);
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $plan
     */
    private function apply(int $supplierId, int $sourceId, int $targetId, array $plan): void
    {
        $pdo = $this->db->pdo();

        $this->mergeBankAccounts($supplierId, $sourceId, $targetId);
        $pdo->prepare('DELETE s FROM client_email_contacts s JOIN client_email_contacts x ON x.client_id = ? AND x.email = s.email WHERE s.client_id = ?')
            ->execute([$targetId, $sourceId]);
        $pdo->prepare('UPDATE client_email_contacts SET client_id = ? WHERE client_id = ?')->execute([$targetId, $sourceId]);
        // Cache obratů se po commitu přepočte pro obě karty.
        $pdo->prepare('DELETE FROM client_revenue_cache WHERE client_id = ?')->execute([$sourceId]);

        foreach (self::REFERENCES as $key => $definition) {
            if ($definition['mode'] !== self::MOVE) {
                continue;
            }
            [$table, $column] = explode('.', $key, 2);
            $tenant = $definition['tenant'] ?? true;
            if (($definition['conflict'] ?? null) === self::KEEP_TARGET) {
                foreach ($definition['unique'] ?? [] as $keyColumns) {
                    [$join, $params] = $this->clashJoin($supplierId, $table, $column, $keyColumns, $tenant, $sourceId, $targetId);
                    $pdo->prepare("DELETE s FROM `{$table}` s {$join}")->execute($params);
                }
            }
            $pdo->prepare("UPDATE `{$table}` SET `{$column}` = ? WHERE " . ($tenant ? 'supplier_id = ? AND ' : '') . "`{$column}` = ?")
                ->execute($tenant ? [$targetId, $supplierId, $sourceId] : [$targetId, $sourceId]);
        }

        $pdo->prepare("DELETE s FROM document_links s
            JOIN document_links x ON x.supplier_id = s.supplier_id AND x.document_id = s.document_id AND x.entity_type = 'client' AND x.entity_id = ?
            WHERE s.supplier_id = ? AND s.entity_type = 'client' AND s.entity_id = ?")->execute([$targetId, $supplierId, $sourceId]);
        foreach (self::POLYMORPHIC as $table => [$column, $kind]) {
            $pdo->prepare("UPDATE `{$table}` SET `{$column}` = ? WHERE supplier_id = ? AND {$kind} AND `{$column}` = ?")
                ->execute([$targetId, $supplierId, $sourceId]);
        }
        foreach (self::TEMPLATE_JSON as $table) {
            $update = $pdo->prepare("UPDATE `{$table}` SET template_json = ? WHERE supplier_id = ? AND id = ?");
            foreach ($this->templateRows($supplierId, $table, $sourceId) as $row) {
                $template = json_decode($row['template_json'], true);
                if (!is_array($template)) {
                    continue;
                }
                $template['partner_id'] = $targetId;
                $update->execute([json_encode($template, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $supplierId, $row['id']]);
            }
        }

        $fill = $plan['fill'];
        $set = [];
        $params = [];
        foreach ($fill as $field => $value) {
            $set[] = "`{$field}` = ?";
            $params[] = $value;
        }
        if ($set !== []) {
            $params[] = $supplierId;
            $params[] = $targetId;
            $pdo->prepare('UPDATE clients SET ' . implode(', ', $set) . ' WHERE supplier_id = ? AND id = ?')->execute($params);
        }
        $pdo->prepare('UPDATE clients SET archived_at = COALESCE(archived_at, CURRENT_TIMESTAMP), merged_into_client_id = ?, merged_at = CURRENT_TIMESTAMP
            WHERE supplier_id = ? AND id = ?')->execute([$targetId, $supplierId, $sourceId]);
    }

    /**
     * Bankovní účty: účet, který cíl už má, se sjednotí (zdroje údaje se sečtou, párovací
     * mapa banky se přepne na účet cíle), ostatní účty se přesunou.
     */
    private function mergeBankAccounts(int $supplierId, int $sourceId, int $targetId): void
    {
        $pdo = $this->db->pdo();
        $pair = 'JOIN client_bank_accounts x ON x.client_id = ? AND x.account_key = s.account_key AND x.bank_key = s.bank_key';

        $pdo->prepare("UPDATE client_bank_accounts x
            JOIN client_bank_accounts s ON s.client_id = ? AND s.account_key = x.account_key AND s.bank_key = x.bank_key
            SET x.source_manual = GREATEST(x.source_manual, s.source_manual),
                x.source_vat_registry = GREATEST(x.source_vat_registry, s.source_vat_registry),
                x.source_bank_statement = GREATEST(x.source_bank_statement, s.source_bank_statement),
                x.is_active = GREATEST(x.is_active, s.is_active),
                x.iban = COALESCE(x.iban, s.iban),
                x.bank_code = COALESCE(x.bank_code, s.bank_code),
                x.last_bank_transaction_id = IF(s.last_seen_at > x.last_seen_at, COALESCE(s.last_bank_transaction_id, x.last_bank_transaction_id), COALESCE(x.last_bank_transaction_id, s.last_bank_transaction_id)),
                x.first_seen_at = LEAST(x.first_seen_at, s.first_seen_at),
                x.last_seen_at = GREATEST(x.last_seen_at, s.last_seen_at)
            WHERE x.supplier_id = ? AND x.client_id = ?")->execute([$sourceId, $supplierId, $targetId]);
        // Párovací mapa: strana, kterou účet cíle už mapuje, se u zdroje zahodí, zbytek se přepne.
        $pdo->prepare("DELETE m FROM bank_counterparty_map m
            JOIN client_bank_accounts s ON s.id = m.client_bank_account_id AND s.client_id = ?
            {$pair}
            JOIN bank_counterparty_map y ON y.supplier_id = m.supplier_id AND y.client_bank_account_id = x.id AND y.side = m.side
            WHERE m.supplier_id = ?")->execute([$sourceId, $targetId, $supplierId]);
        $pdo->prepare("UPDATE bank_counterparty_map m
            JOIN client_bank_accounts s ON s.id = m.client_bank_account_id AND s.client_id = ?
            {$pair}
            SET m.client_bank_account_id = x.id
            WHERE m.supplier_id = ?")->execute([$sourceId, $targetId, $supplierId]);
        $pdo->prepare("DELETE s FROM client_bank_accounts s {$pair} WHERE s.supplier_id = ? AND s.client_id = ?")
            ->execute([$targetId, $supplierId, $sourceId]);
        $pdo->prepare('UPDATE client_bank_accounts SET client_id = ? WHERE supplier_id = ? AND client_id = ?')
            ->execute([$targetId, $supplierId, $sourceId]);
    }

    /**
     * Prázdné údaje cíle doplněné ze zdroje.
     *
     * @param array<string,mixed> $source
     * @param array<string,mixed> $target
     * @return array<string, mixed>
     */
    private static function fill(array $source, array $target): array
    {
        $empty = static fn (mixed $v): bool => $v === null || (is_string($v) && trim($v) === '');
        $out = [];
        foreach (self::FILL_FIELDS as $field) {
            if ($empty($target[$field] ?? null) && !$empty($source[$field] ?? null)) {
                $out[$field] = $source[$field];
            }
        }
        $targetHasAddress = !$empty($target['street'] ?? null) || !$empty($target['city'] ?? null) || !$empty($target['zip'] ?? null);
        $sourceHasAddress = !$empty($source['street'] ?? null) || !$empty($source['city'] ?? null) || !$empty($source['zip'] ?? null);
        if (!$targetHasAddress && $sourceHasAddress) {
            foreach (self::ADDRESS_FIELDS as $field) {
                $out[$field] = $source[$field];
            }
        }
        if ($target['payment_due_default'] === null && $source['payment_due_default'] !== null) {
            $out['payment_due_default'] = $source['payment_due_default'];
            $out['payment_due_unit'] = $source['payment_due_unit'];
        }
        if ((int) $target['related_party'] === 0 && (int) $source['related_party'] === 1) {
            $out['related_party'] = 1;
            $out['related_party_type'] = $source['related_party_type'];
            $out['related_party_note'] = $source['related_party_note'];
        }
        foreach (self::FLAG_FIELDS as $field) {
            if ((int) $target[$field] === 0 && (int) $source[$field] === 1) {
                $out[$field] = 1;
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $card
     * @return array<string, mixed>
     */
    private static function summary(array $card): array
    {
        return [
            'id'           => (int) $card['id'],
            'company_name' => (string) $card['company_name'],
            'ic'           => $card['ic'],
            'dic'          => $card['dic'],
            'archived'     => $card['archived_at'] !== null,
        ];
    }

    /**
     * @param list<array<string,mixed>> $references
     * @return array<string, int>
     */
    private static function countsBy(array $references, string $field): array
    {
        $out = [];
        foreach ($references as $entry) {
            if ((int) $entry[$field] > 0) {
                $out[$entry['table'] . '.' . $entry['column']] = (int) $entry[$field];
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $params
     * @return array{code:string, message:string, params:array<string,mixed>}
     */
    private static function conflict(string $code, string $message, array $params = []): array
    {
        return ['code' => $code, 'message' => $message, 'params' => $params];
    }

    /** @return array{code:string, message:string, params:array<string,mixed>} */
    private static function uniqueConflict(string $table, int $count): array
    {
        return match ($table) {
            'purchase_invoices' => self::conflict('duplicate_document',
                "Obě karty mají přijatý doklad se stejným číslem dodavatele a datem ({$count}×). Duplicitní doklad nejdříve zrušte nebo opravte.",
                ['table' => $table, 'count' => $count]),
            'purchase_recurring_contracts' => self::conflict('duplicate_contract',
                'Obě karty mají smluvní pravidlo se stejnou referencí, měnou a druhem dokladu. Nejprve odlište reference smluv.',
                ['table' => $table, 'count' => $count]),
            'nonprofit_members' => self::conflict('duplicate_member',
                'Obě karty jsou vedeny jako člen spolku. Sloučit je lze, až bude členství vedeno jen na jedné z nich.',
                ['table' => $table, 'count' => $count]),
            default => self::conflict('unique_conflict', "Sloučení by vytvořilo duplicitní záznam ({$table}).", ['table' => $table, 'count' => $count]),
        };
    }
}
