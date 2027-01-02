<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Dimension;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\BankStatementOwnershipResolver;
use MyInvoice\Repository\CostCenterRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\DimensionDefaultRepository;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\DocumentRepostService;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Accounting\Allocation\JointAllocationUseGuard;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use PDO;

/**
 * Firma → Dimenze: číselník typů a stromů hodnot, dimenze dokladů a řádků deníku.
 *
 * Středisko je dimenze navázaná na číselník `cost_centers`: nová hodnota typu
 * Středisko si středisko se stejným kódem najde nebo založí, uzavření hodnoty
 * středisko deaktivuje. Textový `cost_center` na řádcích (mzdy, ruční zápisy) tak
 * zůstává platný a sestavy po středisku ho započítají ({@see DimensionFilter}).
 */
final class DimensionService
{
    /** Výchozí typy: kód => [název, druh, globální je-li firma ve skupině]. */
    public const DEFAULT_TYPES = [
        'stredisko' => ['Středisko', 'cost_center', false],
        'projekt' => ['Projekt', 'project', true],
        'vozidlo' => ['Vozidlo', 'vehicle', false],
        'lokalita' => ['Lokalita', 'location', true],
        'obchodni_pripad' => ['Obchodní případ', 'deal', false],
    ];

    /** Typ dokladu => [tabulka, zdroj zápisu v deníku]. */
    private const DOCUMENTS = [
        'purchase_invoice' => ['purchase_invoices', 'purchase_invoice'],
        'invoice' => ['invoices', 'invoice'],
        'cash_document' => ['cash_documents', 'cash'],
        'bank_transaction' => [null, 'bank'],
        'journal_template' => ['journal_entry_templates', null],
        'recurring_template' => ['recurring_invoice_templates', null],
        'other_item' => ['other_items', 'other_item'],
        'asset' => ['assets', 'asset'],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly DimensionRepository $repo,
        private readonly DimensionAssignmentRepository $assignments,
        private readonly CostCenterRepository $costCenters,
        private readonly PostingService $posting,
        private readonly DimensionDefaultRepository $defaults,
        private readonly DimensionDefaults $defaultsResolver,
    ) {}

    /** @return array<string,mixed> */
    public function overview(int $supplierId): array
    {
        $groupId = $this->repo->groupIdOf($supplierId);
        $group = $groupId !== null ? $this->repo->findGroup($groupId) : null;
        return [
            'enabled' => $this->repo->enabled($supplierId),
            'group' => $group === null ? null : $group + ['members' => $this->repo->groupMembers($groupId)],
            'types' => $this->repo->listTypes($supplierId),
            'values' => $this->repo->listValues($supplierId),
            'implications' => (new DimensionImplicationService($this->db))->list($supplierId),
            'system' => $this->systemStatus($supplierId),
        ];
    }

    /**
     * Systémové dimenze rámce 504: zda firma k dnešku účtuje podle vyhlášky 504 a které
     * systémové typy jí chybí (tlačítko Založit systémové dimenze ve Firma → Dimenze).
     *
     * @return array{framework_504:bool, missing:list<string>}
     */
    public function systemStatus(int $supplierId): array
    {
        $framework = (new \MyInvoice\Service\Accounting\AccountingFrameworkService($this->db, new \MyInvoice\Repository\AccountingFrameworkRepository($this->db)))
            ->forDate($supplierId, date('Y-m-d'));
        $stmt = $this->db->pdo()->prepare('SELECT system_key FROM dimension_types WHERE supplier_id = ? AND system_key IS NOT NULL');
        $stmt->execute([$supplierId]);
        $present = array_flip(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        return [
            'framework_504' => $framework === \MyInvoice\Service\Accounting\AccountingFrameworkService::CZ_504,
            'missing' => array_values(array_filter(array_keys(SystemDimensionCatalog::DEFINITIONS), static fn (string $key): bool => !isset($present[$key]))),
        ];
    }

    /**
     * Založí systémové dimenze rámce 504 firmě, která účtuje podle vyhlášky 504, ale nemá je
     * (nativní 504 od založení, starší změna rámce). Jen 504 k dnešku; zapne i sekci dimenzí.
     *
     * @return array<string,array{id:int, values:array<string,int>}>
     */
    public function ensureSystemDimensions(int $supplierId, ?int $actor = null): array
    {
        if (!$this->systemStatus($supplierId)['framework_504']) {
            throw new DimensionException('system_dimensions_not_504', 'Systémové dimenze patří jen k účetnictví podle vyhlášky 504. Firma k dnešnímu dni účtuje v jiném rámci.', 409);
        }
        return (new SystemDimensionCatalog($this->db))->ensureForFramework($supplierId, date('Y-m-d'), $actor);
    }

    public function enabled(int $supplierId): bool
    {
        return $this->repo->enabled($supplierId);
    }

    /** Úklid dimenzí smazaného dokladu (vazba je polymorfní, bez FK na doklad). */
    public function forgetDocument(int $supplierId, string $docType, int $docId): void
    {
        $this->assignments->deleteDocument($supplierId, $docType, $docId);
    }

    public function setEnabled(int $supplierId, bool $enabled): void
    {
        $this->repo->setEnabled($supplierId, $enabled);
    }

    /**
     * Založí výchozí typy, které firma (nebo její skupina) ještě nemá. Projekt
     * a Lokalita jsou u firmy ve skupině globální, jinak firemní.
     *
     * @param list<string>|null $only kódy výchozích typů (null = všechny)
     * @return array<string,int> druh => id typu
     */
    public function ensureDefaultTypes(int $supplierId, ?array $only = null): array
    {
        $inGroup = $this->repo->groupIdOf($supplierId) !== null;
        $out = [];
        $order = 0;
        foreach (self::DEFAULT_TYPES as $code => [$name, $kind, $globalInGroup]) {
            $order += 10;
            if ($only !== null && !in_array($code, $only, true)) {
                continue;
            }
            $global = $globalInGroup && $inGroup;
            $existing = $this->repo->findTypeByKind($supplierId, $kind, $global);
            if ($existing === null && !$global) {
                // Firma bez skupiny může mít projekt i lokalitu jako firemní typ.
                $existing = $this->repo->findTypeByKind($supplierId, $kind, false);
            }
            $out[$kind] = $existing !== null
                ? (int) $existing['id']
                : $this->repo->createType($supplierId, $global, [
                    'code' => $code, 'name' => $name, 'kind' => $kind, 'sort_order' => $order,
                ]);
        }
        return $out;
    }

    // ── typy ─────────────────────────────────────────────────────────────────

    /** @param array<string,mixed> $body */
    public function createType(int $supplierId, array $body): array
    {
        $code = strtolower(trim((string) ($body['code'] ?? '')));
        $name = trim((string) ($body['name'] ?? ''));
        $kind = (string) ($body['kind'] ?? 'custom');
        $global = ($body['level'] ?? 'company') === 'global';
        if (preg_match('/^[a-z0-9_-]{1,30}$/', $code) !== 1) {
            throw new DimensionException('validation_failed', 'Kód typu: povolené znaky a-z, 0-9, _ a - (nejvýš 30).');
        }
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DimensionException('validation_failed', 'Název typu musí mít 1–100 znaků.');
        }
        if (!in_array($kind, DimensionRepository::KINDS, true)) {
            throw new DimensionException('validation_failed', 'Neznámý druh dimenze.');
        }
        if ($global && $this->repo->groupIdOf($supplierId) === null) {
            throw new DimensionException('no_supplier_group', 'Globální typ vyžaduje, aby firma patřila do skupiny firem.', 409);
        }
        foreach ($this->repo->listTypes($supplierId) as $t) {
            if ($t['code'] === $code && ($t['level'] === 'global') === $global) {
                throw new DimensionException('duplicate_code', "Typ s kódem '{$code}' už existuje.", 409);
            }
        }
        $id = $this->repo->createType($supplierId, $global, [
            'code' => $code,
            'name' => $name,
            'kind' => $kind,
            'show_on_documents' => (bool) ($body['show_on_documents'] ?? true),
            'sort_order' => (int) ($body['sort_order'] ?? 100),
        ]);
        return (array) $this->repo->findType($supplierId, $id);
    }

    /** @param array<string,mixed> $body */
    public function updateType(int $supplierId, int $typeId, array $body, ?int $actor = null, string $source = 'service'): array
    {
        $type = $this->requireType($supplierId, $typeId);
        $changes = array_intersect_key($body, array_flip(['name', 'is_active', 'show_on_documents', 'sort_order']));
        // Účtotvorná dimenze (migrace 1952): nejvýš jeden typ na firmu, maska jen třídy 5 a 6.
        $changes += (new DimensionAccountMapService($this->db))->typeChanges($supplierId, $type, $body);
        $changes += self::approvalChanges($body);
        if (array_key_exists('name', $changes)) {
            $changes['name'] = trim((string) $changes['name']);
            if ($changes['name'] === '' || mb_strlen($changes['name']) > 100) {
                throw new DimensionException('validation_failed', 'Název typu musí mít 1–100 znaků.');
            }
        }
        $this->repo->updateType($supplierId, $typeId, $changes, $actor, $source);
        return (array) $this->repo->findType($supplierId, $typeId);
    }

    /**
     * Schvalování přijatých dokladů odpovědnou osobou hodnoty (F6, migrace 1959):
     * `requires_approval` a limit `approval_threshold` (Kč bez DPH, null/0 = vždy).
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private static function approvalChanges(array $body): array
    {
        $out = [];
        if (array_key_exists('requires_approval', $body)) {
            $out['requires_approval'] = (bool) $body['requires_approval'];
        }
        if (array_key_exists('approval_threshold', $body)) {
            $raw = $body['approval_threshold'];
            if ($raw === null || $raw === '') {
                $out['approval_threshold'] = null;
            } elseif (!is_numeric($raw) || (float) $raw < 0 || (float) $raw > 9999999999999.99) {
                throw new DimensionException('validation_failed', 'Limit schvalování musí být nezáporná částka v Kč.');
            } else {
                $out['approval_threshold'] = round((float) $raw, 2);
            }
        }
        return $out;
    }

    /** @return array{deleted:bool} */
    public function deleteType(int $supplierId, int $typeId): array
    {
        $this->requireType($supplierId, $typeId);
        if ($this->repo->typeInUse($typeId)) {
            $this->repo->updateType($supplierId, $typeId, ['is_active' => false]);
            return ['deleted' => false];
        }
        return ['deleted' => $this->repo->deleteType($supplierId, $typeId)];
    }

    // ── hodnoty ──────────────────────────────────────────────────────────────

    /** @param array<string,mixed> $body */
    public function createValue(int $supplierId, int $typeId, array $body, ?int $actor = null, string $source = 'service'): array
    {
        $type = $this->requireType($supplierId, $typeId);
        $code = trim((string) ($body['code'] ?? ''));
        if ($code === '' || mb_strlen($code) > 50 || preg_match('/[\x00-\x1F\x7F]/u', $code) === 1) {
            throw new DimensionException('validation_failed', 'Kód hodnoty musí mít 1–50 znaků bez řídicích znaků.');
        }
        if ($this->repo->findValueByCode($typeId, $code) !== null) {
            throw new DimensionException('duplicate_code', "Hodnota s kódem '{$code}' už v typu existuje.", 409);
        }
        $data = $this->valueData($supplierId, $type, $body, null) + ['code' => $code];
        if (!isset($data['name'])) {
            throw new DimensionException('validation_failed', 'Název hodnoty je povinný.');
        }
        if ($type['kind'] === 'cost_center' && $type['level'] === 'company' && !array_key_exists('cost_center_id', $body)) {
            $data['cost_center_id'] = $this->costCenterFor($supplierId, $code, (string) $data['name']);
        }
        $id = $this->repo->createValue($type, $data, $actor, $source);
        return (array) $this->repo->findValue($supplierId, $id);
    }

    /** @param array<string,mixed> $body */
    public function updateValue(int $supplierId, int $valueId, array $body, ?int $actor = null, string $source = 'service'): array
    {
        $value = $this->requireValue($supplierId, $valueId);
        $type = $this->requireType($supplierId, $value['type_id']);
        $changes = $this->valueData($supplierId, $type, $body, $value);
        $this->repo->updateValue($supplierId, $valueId, $changes, $actor, $source);
        if (array_key_exists('is_active', $changes) && $value['cost_center_id'] !== null && $value['supplier_id'] !== null) {
            $this->costCenters->update($supplierId, $value['cost_center_id'], ['is_active' => (bool) $changes['is_active']]);
        }
        return (array) $this->repo->findValue($supplierId, $valueId);
    }

    /** @return array{deleted:bool} */
    public function deleteValue(int $supplierId, int $valueId, ?int $actor = null, string $source = 'service'): array
    {
        $this->requireValue($supplierId, $valueId);
        if ($this->repo->valueInUse($valueId)) {
            $this->repo->updateValue($supplierId, $valueId, ['is_active' => false], $actor, $source);
            return ['deleted' => false];
        }
        return ['deleted' => $this->repo->deleteValue($supplierId, $valueId, $actor, $source)];
    }

    /**
     * Uživatelé firmy, které lze vybrat jako odpovědnou osobu hodnoty: přiřazení k firmě
     * a superadmin, který má přístup ke všem firmám bez přiřazení.
     *
     * Odpovědná osoba je zároveň schvalovatel přijatých dokladů (F6), proto i e-mail.
     *
     * @return list<array{id:int,name:string,email:string}>
     */
    public function responsibleCandidates(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT u.id, COALESCE(NULLIF(u.name, ''), u.email) AS name, u.email
               FROM users u
          LEFT JOIN roles r ON r.id = u.role_id
              WHERE u.is_active = 1
                AND (EXISTS (SELECT 1 FROM user_suppliers us WHERE us.user_id = u.id AND us.supplier_id = ?)
                     OR (r.role_type = 'superadmin' AND r.system_key = 'superadmin'))
              ORDER BY name"
        );
        $stmt->execute([$supplierId]);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'email' => (string) ($r['email'] ?? ''),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ── přiřazení ────────────────────────────────────────────────────────────

    /**
     * Ověří mapu typ => hodnota (nebo seznam id hodnot) proti číselníku firmy.
     * Prázdná hodnota typ z mapy vypustí. Neaktivní hodnotu odmítne jen u nové
     * volby — uzavřený projekt na starém dokladu zůstat smí.
     *
     * @param array<int|string,mixed> $raw
     * @param array<int,int> $current dosavadní hodnoty (pro povolení uzavřených)
     * @return array<int,int> typ => hodnota
     */
    public function normalize(int $supplierId, array $raw, array $current = []): array
    {
        $pairs = [];
        foreach ($raw as $key => $valueId) {
            if ($valueId === null || $valueId === '' || (int) $valueId <= 0) {
                continue;
            }
            $pairs[] = [array_is_list($raw) ? null : (int) $key, (int) $valueId];
        }
        $values = $this->repo->valuesByIds($supplierId, array_column($pairs, 1));
        $types = [];
        foreach ($this->repo->listTypes($supplierId) as $t) {
            $types[$t['id']] = $t;
        }
        $out = [];
        foreach ($pairs as [$typeId, $valueId]) {
            $value = $values[$valueId] ?? null;
            if ($value === null || ($typeId !== null && $value['type_id'] !== $typeId) || !isset($types[$value['type_id']])) {
                throw new DimensionException('invalid_dimension', 'Neplatná hodnota dimenze #' . $valueId . '.', 400);
            }
            if (!$value['is_active'] && !in_array($valueId, $current, true)) {
                throw new DimensionException('dimension_closed', 'Hodnota dimenze „' . $value['name'] . '" je uzavřená.', 422);
            }
            if (isset($out[$value['type_id']])) {
                throw new DimensionException('invalid_dimension', 'Za jeden typ dimenze lze vybrat jen jednu hodnotu.', 400);
            }
            $out[$value['type_id']] = $valueId;
        }
        ksort($out);
        return $out;
    }

    /**
     * Ověří rozpad řádku nebo dokladu mezi víc hodnot typu. Vstup je typ => seznam
     * `{value_id, share}` (nebo typ => hodnota => podíl); podíl 0–1, aspoň dvě hodnoty,
     * součet 1 (tolerance miliontiny kvůli převodu částky na podíl). Prázdný typ se vypustí.
     *
     * @param array<int|string,mixed> $raw
     * @param list<int> $current dosavadní hodnoty (smí zůstat i uzavřené)
     * @return array<int,array<int,float>> typ => hodnota => podíl
     */
    public function normalizeSplits(int $supplierId, array $raw, array $current = []): array
    {
        $types = [];
        foreach ($this->repo->listTypes($supplierId) as $t) {
            $types[$t['id']] = $t;
        }
        $out = [];
        foreach ($raw as $typeId => $entries) {
            $typeId = (int) $typeId;
            if (!is_array($entries) || $entries === []) {
                continue;
            }
            if (!isset($types[$typeId])) {
                throw new DimensionException('invalid_dimension', 'Neplatný typ dimenze #' . $typeId . ' v rozpadu.', 400);
            }
            $shares = [];
            foreach ($entries as $key => $entry) {
                [$valueId, $share] = is_array($entry)
                    ? [(int) ($entry['value_id'] ?? 0), (float) ($entry['share'] ?? 0)]
                    : [(int) $key, (float) $entry];
                if ($valueId <= 0) {
                    continue;
                }
                if (isset($shares[$valueId])) {
                    throw new DimensionException('invalid_split', 'Hodnota se v rozpadu opakuje.', 400);
                }
                if ($share <= 0 || $share > 1) {
                    throw new DimensionException('invalid_split', 'Podíl v rozpadu musí být větší než 0 % a nejvýš 100 %.', 422);
                }
                $shares[$valueId] = round($share, 10);
            }
            if ($shares === []) {
                continue;
            }
            $values = $this->repo->valuesByIds($supplierId, array_keys($shares));
            foreach (array_keys($shares) as $valueId) {
                $value = $values[$valueId] ?? null;
                if ($value === null || $value['type_id'] !== $typeId) {
                    throw new DimensionException('invalid_dimension', 'Neplatná hodnota dimenze #' . $valueId . ' v rozpadu.', 400);
                }
                if (!$value['is_active'] && !in_array($valueId, $current, true)) {
                    throw new DimensionException('dimension_closed', 'Hodnota dimenze „' . $value['name'] . '" je uzavřená.', 422);
                }
            }
            if (count($shares) < 2) {
                throw new DimensionException('invalid_split', 'Rozpad typu „' . $types[$typeId]['name'] . '" potřebuje aspoň dvě hodnoty.', 422);
            }
            if (abs(array_sum($shares) - 1.0) > 0.000001) {
                throw new DimensionException(
                    'invalid_split',
                    'Rozpad typu „' . $types[$typeId]['name'] . '" musí dát dohromady 100 % (je '
                        . number_format(array_sum($shares) * 100, 2, ',', ' ') . ' %).',
                    422,
                );
            }
            ksort($shares);
            $out[$typeId] = $shares;
        }
        ksort($out);
        return $out;
    }

    /**
     * Rozpad pro API: typ => seznam `{value_id, share}` (JSON objekt podle typu).
     *
     * @param array<int,array<int,float>> $splits typ => hodnota => podíl
     * @return array<int,list<array{value_id:int, share:float}>>
     */
    public static function splitsForApi(array $splits): array
    {
        $out = [];
        foreach ($splits as $typeId => $shares) {
            foreach ($shares as $valueId => $share) {
                $out[(int) $typeId][] = ['value_id' => (int) $valueId, 'share' => (float) $share];
            }
        }
        return $out;
    }

    /**
     * `splits` = pořadí položky (0 = hlavička) => typ => seznam `{value_id, share}`.
     *
     * @return array{header:array<int,int>, items:array<int,array<int,int>>, splits:array<int,array<int,list<array{value_id:int, share:float}>>>}
     */
    public function documentDimensions(int $supplierId, string $docType, int $docId): array
    {
        $this->requireDocument($supplierId, $docType, $docId);
        return $this->assignments->documentDimensions($supplierId, $docType, $docId)
            + ['splits' => array_map([self::class, 'splitsForApi'], $this->assignments->documentSplits($supplierId, $docType, $docId))];
    }

    /**
     * Uloží dimenze dokladu (hlavička + položky podle pořadí od 1) a promítne je do
     * už zaúčtovaných řádků dokladu.
     *
     * Změna dimenzí je možná před uzavřením knih, i při zámku účetního data.
     * Uzavřené knihy uchovávají dimenzované zůstatky závěrky a počátečních stavů.
     * Bezezměnové uložení zůstává povolené. Rozdělení řádků či změna analytického
     * účtu vyžadují přeúčtování; v zamčeném období se takové uložení odmítne.
     * `$forRepost` = volá přeúčtování, které řádky hned potom zapíše znovu a rozdělí.
     *
     * `$splits` = rozpad hlavičky (0) a položek (pořadí od 1) mezi víc hodnot typu,
     * pořadí => typ => seznam `{value_id, share}`; null = ponechat dosavadní. Typ
     * s rozpadem nemá jedinou hodnotu a naopak — novější volba vyhrává.
     *
     * @param array<int|string,mixed> $header
     * @param array<int|string,mixed>|null $items pořadí položky => mapa typ => hodnota; null = ponechat
     * @param array<int|string,mixed>|null $splits
     * @return array{header:array<int,int>, items:array<int,array<int,int>>, splits:array<int,array<int,list<array{value_id:int, share:float}>>>, restamp:array{lines:int,needs_repost:bool,account_change:bool,locked:bool}}
     */
    public function saveDocument(int $supplierId, string $docType, int $docId, array $header, ?array $items, bool $forRepost = false, ?array $splits = null): array
    {
        $this->requireEnabled($supplierId);
        return $this->atomically(fn (): array => array_diff_key(self::refuseLockedRepost(
            $this->applyDocument($supplierId, $docType, $docId, $header, $items, $splits),
            $forRepost,
        ), ['kept_empty' => true]));
    }

    /**
     * Změní jen vybrané typy dimenzí hlavičky dokladu, ostatní ponechá. Hromadná úprava
     * ze seznamu dokladů: dosavadní hlavička se čte až pod zámky uložení, takže souběžná
     * změna jiného typu se nepřepíše. Odebraný typ zmizí z hlavičky i z jejího rozpadu;
     * dimenze položek zůstávají. Pravidla zámků i promítnutí do deníku jsou tatáž jako
     * u {@see saveDocument()}.
     *
     * @param array<int,int> $set typ => nová hodnota
     * @param list<int> $remove typy k odebrání
     * @return array{header:array<int,int>, items:array<int,array<int,int>>, splits:array<int,array<int,list<array{value_id:int, share:float}>>>, restamp:array{lines:int,needs_repost:bool,account_change:bool,locked:bool}, changed:bool}
     */
    public function patchDocumentHeader(int $supplierId, string $docType, int $docId, array $set, array $remove): array
    {
        $this->requireEnabled($supplierId);
        $patch = static function (array $current) use ($set, $remove): array {
            $header = array_replace($current, $set);
            foreach ($remove as $typeId) {
                unset($header[$typeId]);
            }
            return $header;
        };
        return $this->atomically(fn (): array => array_diff_key(self::refuseLockedRepost(
            $this->applyDocument($supplierId, $docType, $docId, $patch, null, null, $remove),
            false,
        ), ['kept_empty' => true]));
    }

    /**
     * @template T of array{restamp:array{needs_repost:bool,account_change?:bool,locked:bool}}
     * @param T $result
     * @return T
     */
    private static function refuseLockedRepost(array $result, bool $forRepost): array
    {
        if (!$forRepost && $result['restamp']['needs_repost'] && $result['restamp']['locked']) {
            throw !empty($result['restamp']['account_change'])
                ? new DimensionException('account_change_in_locked_period', self::ACCOUNT_CHANGE_LOCKED_MESSAGE, 409)
                : new DimensionException('split_in_locked_period', self::SPLIT_LOCKED_MESSAGE, 409);
        }
        return $result;
    }

    public const SPLIT_LOCKED_MESSAGE = 'Položky dokladu mají různé dimenze, ale zaúčtovaný řádek je jen jeden a zápis '
        . 'leží v uzavřeném nebo zamčeném období — rozdělit ho podle položek by změnilo částky řádků, a to jde jen '
        . 'přeúčtováním. Dejte položkám stejnou dimenzi (nebo ji zadejte jen v hlavičce dokladu), případně upravte '
        . 'dimenze přímo na řádcích zápisu v účetním deníku.';

    public const ACCOUNT_CHANGE_LOCKED_MESSAGE = 'Změna dimenze by přesunula zaúčtovaný řádek na jiný analytický účet '
        . '(účtotvorná dimenze), ale zápis leží v uzavřeném nebo zamčeném období — změnit účet jde jen přeúčtováním. '
        . 'Ponechte dosavadní hodnotu účtotvorné dimenze, nebo doklad stornujte a zaúčtujte znovu.';

    public const ACCOUNT_CHANGE_MESSAGE = 'Změna dimenze by přesunula řádek na jiný analytický účet (účtotvorná dimenze) — '
        . 'účet zaúčtovaného řádku se mění jen přeúčtováním. Přeúčtujte doklad, nebo ponechte dosavadní hodnotu.';

    /**
     * Náhled uložení dimenzí dokladu: co by po uložení neslo každý řádek jeho živých
     * zápisů. Počítá se TOUTÉŽ cestou jako {@see saveDocument()} (zápis + rollback),
     * takže se náhled s výsledkem nemůže rozejít.
     *
     * @param array<int|string,mixed> $header
     * @param array<int|string,mixed>|null $items
     * @param array<int|string,mixed>|null $splits
     * @return array{header:array<int,int>, items:array<int,array<int,int>>,
     *               restamp:array{lines:int,needs_repost:bool,account_change:bool,locked:bool}, refused:bool,
     *               lines:list<array{id:int, entry_id:int, account_code:?string, account_name:?string, side:string, amount:float, is_red_storno:bool, dimensions:array<int,int>}>}
     */
    public function previewDocument(int $supplierId, string $docType, int $docId, array $header, ?array $items, ?array $splits = null): array
    {
        $this->requireEnabled($supplierId);
        return $this->atomically(function () use ($supplierId, $docType, $docId, $header, $items, $splits): array {
            $result = $this->applyDocument($supplierId, $docType, $docId, $header, $items, $splits);
            $result['refused'] = $result['restamp']['needs_repost'] && $result['restamp']['locked'];
            // Náhled ukáže i zápisy, které dimenze dokladu přebírají (úhrady, zápočty, karty).
            $result['lines'] = [];
            $sources = $this->postingSources($supplierId, $docType, $docId);
            foreach ($sources as [$sourceType, $sourceId]) {
                array_push($result['lines'], ...$this->postedLines($supplierId, $sourceType, $sourceId, $this->cancelledPairEntryIds($supplierId, $docType, $docId, $sourceType)));
            }
            foreach ($this->cascadeSources($supplierId, $docType, $docId) as [$sourceType, $sourceId]) {
                array_push($result['lines'], ...$this->postedLines($supplierId, $sourceType, $sourceId));
            }
            unset($result['kept_empty']);
            return $result;
        }, true);
    }

    /**
     * `$header` jako closure dostane dosavadní hlavičku (přečtenou pod zámky) a vrátí
     * novou. `$dropHeaderSplitTypes` = typy, kterým se při ponechaném rozpadu
     * (`$splits` null) zahodí rozpad hlavičky.
     *
     * `$items` jako closure dostane dosavadní dimenze položek a pořadí všech položek
     * dokladu a vrátí úplnou novou mapu. `$dropItemSplitTypes` = typy, kterým se při
     * ponechaném rozpadu zahodí rozpad položek. `$allowIds` = další hodnoty, které smí
     * projít, i když už nejsou aktivní (vrácení hromadné akce do původního stavu).
     *
     * @param array<int|string,mixed>|\Closure(array<int,int>):array<int|string,mixed> $header
     * @param array<int|string,mixed>|\Closure(array<int,array<int,int>>, list<int>):array<int,array<int,int>>|null $items
     * @param array<int|string,mixed>|null $splits
     * @param list<int> $dropHeaderSplitTypes
     * @param list<int> $dropItemSplitTypes
     * @param list<int> $allowIds
     * @param array<int,array<int,true>>|null $restoredEmpty vrácení hromadné akce nad převzatým nebo stornovaným dokladem
     *     ({@see DimensionStamper::restamp()}): řádek úhrady => typy, které mu smějí chybět. null = běžné uložení i vrácení na dokladu z MyÚčta
     * @param list<int> $restoredEntries zápisy, kterým hodnoty vrátí snímek hromadné akce ({@see DimensionStamper::restamp()})
     * @param list<int> $fillTypes typy, které se jen doplňují: převzatý řádek s vlastní hodnotou si ji ponechá
     * @return array{header:array<int,int>, items:array<int,array<int,int>>, splits:array<int,array<int,list<array{value_id:int, share:float}>>>, restamp:array{lines:int,needs_repost:bool,account_change:bool,locked:bool}, changed:bool, kept_empty:array<int,array<int,true>>}
     */
    private function applyDocument(int $supplierId, string $docType, int $docId, array|\Closure $header, array|\Closure|null $items, ?array $splits = null, array $dropHeaderSplitTypes = [], array $dropItemSplitTypes = [], array $allowIds = [], array $fillTypes = [], ?array $restoredEmpty = null, array $restoredEntries = [], bool $keepManual = false): array
    {
        $guard = new DimensionPeriodGuard($this->db);
        (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->lockClaims($supplierId);
        (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->acquire($supplierId);
        $context = (new DocumentDimensionContext($this->db))->lockCurrent($supplierId, $docType, $docId);
        $sources = $this->postingSources($supplierId, $docType, $docId, true);
        $cascade = $this->cascadeSources($supplierId, $docType, $docId, true);
        $lockedEntries = $guard->lockSources($supplierId, [...$sources, ...$cascade]);
        $current = $this->assignments->documentDimensions($supplierId, $docType, $docId, true);
        $currentSplits = $this->assignments->documentSplits($supplierId, $docType, $docId, true);
        $currentIds = array_values($current['header']);
        foreach ($current['items'] as $dims) {
            array_push($currentIds, ...array_values($dims));
        }
        foreach ($currentSplits as $byType) {
            foreach ($byType as $shares) {
                array_push($currentIds, ...array_keys($shares));
            }
        }
        array_push($currentIds, ...$allowIds);
        if ($header instanceof \Closure) {
            $header = $header($current['header']);
        }
        if ($items instanceof \Closure) {
            $items = $items($current['items'], array_keys($context['items']));
        }
        $normHeader = $this->normalize($supplierId, $header, $currentIds);
        $normItems = $items === null ? $current['items'] : [];
        foreach ($items ?? [] as $itemNo => $dims) {
            if ((int) $itemNo <= 0 || !is_array($dims)) {
                continue;
            }
            $norm = $this->normalize($supplierId, $dims, $currentIds);
            if ($norm !== []) {
                $normItems[(int) $itemNo] = $norm;
            }
        }
        if ($splits === null) {
            // Rozpad se ponechá, jen typ, kterému teď volba dala jedinou hodnotu, ho ztratí.
            $normSplits = $currentSplits;
            foreach ($normSplits as $itemNo => $byType) {
                $single = $itemNo === 0
                    ? $normHeader + array_fill_keys($dropHeaderSplitTypes, 0)
                    : ($normItems[$itemNo] ?? []) + array_fill_keys($dropItemSplitTypes, 0);
                $normSplits[$itemNo] = array_diff_key($byType, $single);
            }
        } else {
            $normSplits = [];
            foreach ($splits as $itemNo => $byType) {
                if ((int) $itemNo < 0 || !is_array($byType)) {
                    continue;
                }
                $norm = $this->normalizeSplits($supplierId, $byType, $currentIds);
                if ($norm !== []) {
                    $normSplits[(int) $itemNo] = $norm;
                }
            }
            foreach ($normSplits as $itemNo => $byType) {
                if ($itemNo === 0) {
                    $normHeader = array_diff_key($normHeader, $byType);
                } elseif (isset($normItems[$itemNo])) {
                    $normItems[$itemNo] = array_diff_key($normItems[$itemNo], $byType);
                }
            }
        }
        $normSplits = array_filter($normSplits, static fn (array $byType): bool => $byType !== []);
        ksort($normSplits);
        $itemNos = array_keys($context['items']);
        $prospective = DocumentDimensionContext::identify(self::documentAssignmentLines($normHeader, $normItems, $normSplits, $itemNos), $context, $normHeader, $normItems, $normSplits);
        $previous = DocumentDimensionContext::identify(self::documentAssignmentLines($current['header'], $current['items'], $currentSplits, $itemNos), $context, $current['header'], $current['items'], $currentSplits);
        $sourceKeys = array_fill_keys(array_map(static fn (array $source): string => $source[0] . ':' . $source[1], $sources), true);
        // Stornovaný doklad: dimenze se promítnou do jeho stornovaného páru ({@see CancelledDocumentPair}).
        $cancelled = (new CancelledDocumentPair($this->db))->isCancelled($supplierId, $docType, $docId, true);
        $own = array_filter($lockedEntries, static fn (array $entry): bool => isset($sourceKeys[$entry['posting_source']]));
        $pairs = $cancelled ? CancelledDocumentPair::select($own) : [];
        $dates = [];
        foreach ($own as $entryId => $entry) {
            if ($entry['reversed_by'] === null || isset($pairs[$entryId])) $dates[(string) $entry['entry_date']] = (string) $entry['entry_date'];
        }
        if ($dates === []) $dates = [$context['date']];
        $changed = $normHeader != $current['header'] || $normItems != $current['items'] || $normSplits != $currentSplits;
        try {
            if ($changed) {
                (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->assertSourcesMutable($supplierId, [...$sources, ...$cascade]);
                (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->assertSourcesMutable($supplierId, [...$sources, ...$cascade]);
                (new JointAllocationUseGuard($this->db))->assertSourcesMutable($supplierId, [...$sources, ...$cascade]);
                // Vrácení hromadné akce nepřiřazuje nově: hodnotu uzavřenou až po akci doklad nesl už před ní.
                foreach ($dates as $date) {
                    try {
                        (new SystemDimensionWritePolicy($this->db))->assertDocumentAssignments($supplierId, $prospective, $date, $restoredEmpty !== null ? $prospective : $previous);
                    } catch (PostingException|DimensionException $e) {
                        $blocked = array_filter($pairs, static fn (int $entryId): bool => (string) $own[$entryId]['entry_date'] === $date, ARRAY_FILTER_USE_KEY);
                        throw $blocked === [] ? $e : DimensionException::from($e, self::withEntryNumbers($e->getMessage(), self::pairIds($blocked)));
                    }
                }
            }
        } catch (PostingException|JointAllocationException $e) {
            throw DimensionException::from($e, self::withEntryNumbers($e->getMessage(), !$cancelled ? [] : $this->refusingEntries($supplierId, $pairs, array_keys($lockedEntries))));
        }
        $ref = 'document:' . $docType . ':' . $docId . ':';
        $itemOrigins = [];
        foreach ($normItems as $itemNo => $dims) $itemOrigins[$itemNo] = self::explicitOrigins($dims, $ref . $itemNo);
        $splitOrigins = [];
        foreach ($normSplits as $itemNo => $byType) {
            foreach ($byType as $typeId => $values) $splitOrigins[$itemNo][$typeId] = self::explicitOrigins($values, $ref . $itemNo);
        }
        $this->assignments->replaceDocumentDimensions($supplierId, $docType, $docId, $normHeader, $normItems,
            self::explicitOrigins($normHeader, $ref . '0'), $itemOrigins);
        if ($normSplits !== [] || $currentSplits !== []) {
            $this->assignments->replaceDocumentSplits($supplierId, $docType, $docId, $normSplits, $splitOrigins);
        }
        // Co doklad určoval před uložením: typ, který teď neurčuje, se z řádků zápisů
        // odebere jen tam, kde je pořád tato hodnota (ruční dimenze řádku zůstane).
        $released = $current['header'];
        foreach ($currentSplits[0] ?? [] as $typeId => $_) {
            $released[$typeId] = null;
        }
        // Převzaté zaúčtování přepisuje na řádcích jen typy, které toto uložení změnilo.
        // Doplnění prázdných údajů je taky změna, ale hodnotu, kterou řádek už nese, nepřepíše.
        $documentChange = self::documentChange([0 => $current['header']] + $current['items'], $currentSplits, [0 => $normHeader] + $normItems, $normSplits);
        foreach (array_intersect(array_keys($documentChange), $fillTypes) as $typeId) $documentChange[$typeId] = ['before' => [], 'after' => []] + $documentChange[$typeId];
        // Stornovaný pár zachovává typy, které doklad neurčuje ({@see DimensionStamper::restamp()}); uvolní se
        // proto i hodnoty a rozpady položek, jinak by odebraná dimenze položky na páru zůstala (živá faktura
        // dostává celou sadu dokladu a o ni přijde).
        // Typ může mít na dokladu hodnotu i rozpad (hlavička a položky), uvolňuje se obojí. Typ, který uložení
        // nezměnilo, se neuvolňuje: hodnota, kterou na řádek doplnil uživatel, zůstane.
        $releasedPair = array_map(static fn (?int $valueId): array => [$valueId], $released);
        foreach ($current['items'] as $dims) {
            foreach ($dims as $typeId => $valueId) $releasedPair[$typeId][] = (int) $valueId;
        }
        foreach ($current['header'] as $typeId => $valueId) $releasedPair[$typeId][] = (int) $valueId;
        foreach ($currentSplits as $byType) {
            foreach (array_keys($byType) as $typeId) $releasedPair[$typeId][] = null;
        }
        $releasedPair = array_intersect_key($releasedPair, $documentChange);
        $restamp = ['lines' => 0, 'needs_repost' => false, 'account_change' => false, 'locked' => false];
        $keptEmpty = [];
        foreach ($sources as [$source, $sourceId]) {
            $previousHeader = in_array($docType, ['invoice', 'purchase_invoice'], true) && $source === $docType
                && $sourceId === $docId && $normItems == $current['items'] && $normSplits == $currentSplits
                ? $current['header'] : null;
            try {
                $one = $this->posting->restampDimensions($supplierId, $source, $sourceId, false, $cancelled ? $releasedPair : $released, previousHeader: $previousHeader, documentChange: $documentChange, restoredEntries: $restoredEntries, cancelledPair: $cancelled, keepManual: $keepManual,
                    previousDocument: self::previousDocument([0 => $current['header']] + $current['items'], $currentSplits));
            } catch (PostingException|JointAllocationException|DimensionException $e) {
                // Protizápis nemá source_id, předkontroly dokladu výše ho nevidí; jeho zámky (systémové
                // dimenze v roce protizápisu, moduly vlastnící řádky v replaceLineDimensions) proto odmítají
                // až tady. Odmítnutí s kódem a hláškou jako u dokladu, ať ho hromadná akce přeskočí;
                // hláška bez čísla zápisu dostane čísla páru (protizápis z detailu dokladu nenajdete).
                if (!$cancelled) throw $e;
                throw DimensionException::from($e, self::withEntryNumbers($e->getMessage(), self::pairIds($pairs)));
            }
            $keptEmpty += $one['kept_empty'];
            $restamp['lines'] += $one['lines'];
            $restamp['needs_repost'] = $restamp['needs_repost'] || $one['needs_repost'];
            $restamp['account_change'] = $restamp['account_change'] || !empty($one['account_change']);
            $restamp['locked'] = $restamp['locked'] || $this->postedOutsideOpenPeriod($supplierId, $source, $sourceId);
        }
        // Úhrady a zápočty přebírají hlavičku dokladu, hodnoty položek se jich netýkají; karta majetku má dimenze položky.
        $headerChange = self::documentChange([0 => $current['header']], array_intersect_key($currentSplits, [0 => true]), [0 => $normHeader], array_intersect_key($normSplits, [0 => true]));
        // Karta neví, ze které položky vznikla: stav „nic“ změněné položky se proto uvádí mezi hodnotami před změnou.
        $assetChange = $documentChange;
        foreach ($assetChange as $typeId => $change) {
            $had = static fn (int $no): bool => isset($current['header'][$typeId]) || isset($currentSplits[0][$typeId]) || isset($current['items'][$no][$typeId]) || isset($currentSplits[$no][$typeId]);
            $gained = array_filter([0 => $normHeader] + $normItems + $normSplits, static fn (array $byType, int $no): bool
                => (isset($byType[$typeId]) || isset($normSplits[$no][$typeId])) && !$had($no), ARRAY_FILTER_USE_BOTH);
            if ($change['before'] !== [] && $gained !== []) $assetChange[$typeId]['before'][] = 0;
        }
        foreach ($cascade as [$source, $sourceId, $keep]) {
            try {
                $one = $this->posting->restampDimensions($supplierId, $source, $sourceId, $keep, $keep ? $released : [],
                    documentChange: in_array($source, ['bank', 'cash', 'settlement', 'offset'], true) ? $headerChange : $assetChange, restoredEmpty: $restoredEmpty, restoredEntries: $restoredEntries);
            } catch (PostingException|JointAllocationException|DimensionException $e) {
                if (!$cancelled) throw $e;
                $paid = array_keys(array_filter($lockedEntries, static fn (array $entry): bool => $entry['posting_source'] === $source . ':' . $sourceId && $entry['reversed_by'] === null));
                throw DimensionException::from($e, self::withEntryNumbers($e->getMessage(), $paid));
            }
            $keptEmpty += $one['kept_empty'];
            $restamp['lines'] += $one['lines'];
            // Účtotvorná dimenze i v kaskádě: zápis úhrady / zápočtu, jehož řádek by změnil
            // analytiku, se nepřerazítkoval — doklad (a jeho úhrada) potřebuje přeúčtovat.
            if (!empty($one['account_change'])) {
                $restamp['needs_repost'] = true;
                $restamp['account_change'] = true;
                $restamp['locked'] = $restamp['locked'] || $this->postedOutsideOpenPeriod($supplierId, $source, $sourceId);
            }
        }
        if ($docType === 'other_item') {
            $this->syncScheduleDrafts($supplierId, $docId);
        }
        return [
            'header' => $normHeader,
            'items' => $normItems,
            'splits' => array_map([self::class, 'splitsForApi'], $normSplits),
            'restamp' => $restamp,
            'changed' => $changed,
            'kept_empty' => $keptEmpty,
        ];
    }

    /**
     * Zápisy, které odmítla předkontrola dokladu: stornovaný pár, nebo zápis úhrady, jehož řádky vlastní jiný modul.
     *
     * @param array<int,int> $pairs originál => protizápis
     * @param list<int> $entryIds zápisy dokladu a jeho úhrad
     * @return list<int> není-li poznat, všechny páry
     */
    private function refusingEntries(int $supplierId, array $pairs, array $entryIds): array
    {
        foreach (array_unique([...array_keys($pairs), ...$entryIds]) as $entryId) {
            try {
                (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->assertPostingEntriesMutable($supplierId, [$entryId]);
                (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->assertEntriesMutable($supplierId, [$entryId]);
                (new JointAllocationUseGuard($this->db))->assertEntriesMutable($supplierId, [$entryId]);
            } catch (PostingException|JointAllocationException) {
                return isset($pairs[$entryId]) ? [$entryId, $pairs[$entryId]] : [$entryId];
            }
        }
        return self::pairIds($pairs);
    }

    /**
     * @param array<int,int> $pairs originál => protizápis
     * @return list<int>
     */
    private static function pairIds(array $pairs): array
    {
        $ids = [];
        foreach ($pairs as $originalId => $reversalId) array_push($ids, $originalId, $reversalId);
        return $ids;
    }

    /**
     * Hláška bez čísla zápisu dostane čísla zápisů stornovaného dokladu: z jeho detailu je uživatel nenajde.
     *
     * @param list<int> $entryIds
     */
    private static function withEntryNumbers(string $message, array $entryIds): string
    {
        return $entryIds === [] || str_contains($message, '#') ? $message
            : $message . ' Zápis: ' . implode(', ', array_map(static fn (int $id): string => '#' . $id, $entryIds));
    }

    /**
     * Přiřazení dokladu před změnou, hodnoty i rozpady pohromadě ({@see DimensionStamper::restamp()}).
     *
     * @param array<int,array<int,int>> $dims pořadí položky (0 = hlavička) => typ => hodnota
     * @param array<int,array<int,array<int,float>>> $splits
     * @return array<int,array<int,int|array<int,float>>>
     */
    private static function previousDocument(array $dims, array $splits): array
    {
        foreach ($splits as $no => $byType) $dims[$no] = $byType + ($dims[$no] ?? []);
        return $dims;
    }

    /**
     * Typy, jejichž přiřazení na dokladu (hlavička, položky, rozpady) se uložením změnilo, s vlastními
     * hodnotami dokladu před a po ({@see DimensionStamper::takenOverLine()}); null = rozpad. `was` = hodnota
     * nebo rozpad před uložením podle pořadí položky (0 = hlavička).
     *
     * @param array<int,array<int,int>> $before pořadí položky (0 = hlavička) => typ => hodnota
     * @param array<int,array<int,array<int,float>>> $beforeSplits
     * @param array<int,array<int,int>> $after
     * @param array<int,array<int,array<int,float>>> $afterSplits
     * @return array<int,array{before:list<?int>, after:list<?int>, was:array<int,int|array<int,float>>}>
     */
    private static function documentChange(array $before, array $beforeSplits, array $after, array $afterSplits): array
    {
        $collect = static function (array $dims, array $splits): array {
            $byType = [];
            foreach ($dims as $no => $values) {
                foreach ($values as $typeId => $valueId) $byType[$typeId][$no] = (int) $valueId;
            }
            foreach ($splits as $no => $types) {
                foreach ($types as $typeId => $shares) $byType[$typeId][$no] = $shares;
            }
            return $byType;
        };
        [$old, $new] = [$collect($before, $beforeSplits), $collect($after, $afterSplits)];
        $values = static fn (array $byItem): array => array_values(array_unique(
            array_map(static fn (int|array $v): ?int => is_array($v) ? null : $v, $byItem), SORT_REGULAR));
        $out = [];
        foreach (array_keys($old + $new) as $typeId) {
            if (($old[$typeId] ?? []) != ($new[$typeId] ?? [])) {
                $out[$typeId] = ['before' => $values($old[$typeId] ?? []), 'after' => $values($new[$typeId] ?? []), 'was' => $old[$typeId] ?? []];
            }
        }
        return $out;
    }

    /**
     * Zápisy jiných dokladů, které dimenze dokladu přebírají, a proto se s jeho změnou
     * přerazítkují:
     *   • faktura: bankovní a pokladní úhrady (dosavadní chování, přepíšou celou sadu),
     *     zápočty proti účtu a vzájemné zápočty (ruční typy řádků zůstanou),
     *   • přijatá faktura navíc karty majetku, které z ní vznikly a vlastní dimenze nemají,
     *   • ostatní pohledávka / závazek: jejich bankovní a pokladní úhrady.
     *
     * Vracejí se jen zdroje bez skupiny zaúčtování (banka, pokladna, zápočty, majetek), takže jejich
     * zápisy určuje přímo source_id; skupinu mají jen faktury ({@see DocumentPostingGroup}).
     *
     * @return list<array{0:string, 1:int, 2:bool}> zdroj, id, zachovat ruční typy řádků
     */
    private function cascadeSources(int $supplierId, string $docType, int $docId, bool $forUpdate = false): array
    {
        $pdo = $this->db->pdo();
        $out = [];
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        if ($docType === 'other_item') {
            $stmt = $pdo->prepare(
                'SELECT DISTINCT bank_transaction_id, cash_document_id FROM other_item_allocations
                  WHERE supplier_id = ? AND other_item_id = ?' . $lock
            );
            $stmt->execute([$supplierId, $docId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[] = $r['bank_transaction_id'] !== null
                    ? ['bank', (int) $r['bank_transaction_id'], true]
                    : ['cash', (int) $r['cash_document_id'], true];
            }
            return $out;
        }
        if ($docType !== 'invoice' && $docType !== 'purchase_invoice') {
            return [];
        }
        $settlements = $pdo->prepare('SELECT id FROM invoice_settlements WHERE supplier_id = ? AND doc_type = ? AND doc_id = ?' . $lock);
        $settlements->execute([$supplierId, $docType, $docId]);
        foreach ($settlements->fetchAll(PDO::FETCH_COLUMN) as $settlementId) {
            $out[] = ['settlement', (int) $settlementId, true];
        }
        $offsets = $pdo->prepare('SELECT DISTINCT agreement_id FROM offset_agreement_items WHERE supplier_id = ? AND doc_type = ? AND doc_id = ?' . $lock);
        $offsets->execute([$supplierId, $docType, $docId]);
        foreach ($offsets->fetchAll(PDO::FETCH_COLUMN) as $agreementId) {
            $out[] = ['offset', (int) $agreementId, true];
        }
        $bankIds = [];
        if ($docType === 'invoice') {
            foreach ([
                ['SELECT ip.bank_transaction_id FROM invoice_payments ip
                   JOIN invoices i ON i.id = ip.invoice_id AND i.supplier_id = ?
                  WHERE ip.invoice_id = ? AND ip.bank_transaction_id IS NOT NULL', [$supplierId, $docId]],
                ['SELECT bank_transaction_id FROM payment_matches WHERE supplier_id = ? AND invoice_id = ?', [$supplierId, $docId]],
                ['SELECT bt.id FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
                  WHERE bt.matched_invoice_id = ? AND ' . BankStatementOwnershipResolver::sql(currentRead: $forUpdate), [$docId, ...BankStatementOwnershipResolver::params($supplierId)]],
            ] as [$sql, $params]) {
                $bank = $pdo->prepare($sql . $lock);
                $bank->execute($params);
                array_push($bankIds, ...$bank->fetchAll(PDO::FETCH_COLUMN));
            }
            $bankIds = array_unique($bankIds);
            $cashColumn = 'invoice_id';
        } else {
            $bank = $pdo->prepare('SELECT DISTINCT bank_transaction_id FROM payment_matches WHERE supplier_id = ? AND purchase_invoice_id = ?' . $lock);
            $bank->execute([$supplierId, $docId]);
            $bankIds = $bank->fetchAll(PDO::FETCH_COLUMN);
            $cashColumn = 'purchase_invoice_id';
        }
        $cash = $pdo->prepare("SELECT id FROM cash_documents WHERE supplier_id = ? AND {$cashColumn} = ?" . $lock);
        $cash->execute([$supplierId, $docId]);
        foreach ($bankIds as $txId) {
            $out[] = ['bank', (int) $txId, false];
        }
        foreach ($cash->fetchAll(PDO::FETCH_COLUMN) as $cashId) {
            $out[] = ['cash', (int) $cashId, false];
        }
        if ($docType === 'purchase_invoice') {
            $assets = $pdo->prepare(
                "SELECT a.id FROM assets a
                  WHERE a.supplier_id = ? AND a.purchase_invoice_id = ?
                  ORDER BY a.id" . $lock
            );
            $assets->execute([$supplierId, $docId]);
            foreach ($assets->fetchAll(PDO::FETCH_COLUMN) as $assetId) {
                $own = $this->assignments->documentDimensions($supplierId, 'asset', (int) $assetId, $forUpdate);
                if ($own['header'] !== [] || $own['items'] !== []
                    || $this->assignments->documentSplits($supplierId, 'asset', (int) $assetId, $forUpdate) !== []) {
                    continue;
                }
                foreach ($this->postingSources($supplierId, 'asset', (int) $assetId, $forUpdate) as [$source, $sourceId]) {
                    $out[] = [$source, $sourceId, true];
                }
            }
        }
        return $out;
    }

    /**
     * Rozvrh opakování: nezaúčtované koncepty výskytů dostanou dimenze zdrojového
     * dokladu znovu (jsou to jeho kopie, generátor je kopíroval při vzniku).
     */
    private function syncScheduleDrafts(int $supplierId, int $sourceItemId): void
    {
        // Jen výskyty živého rozvrhu (JOIN na rozvrh): koncepty zrušeného opakování jsou samostatné
        // doklady a změna dimenzí zdroje je už nemění.
        $stmt = $this->db->pdo()->prepare(
            "SELECT o.item_id FROM other_item_schedules s
               JOIN other_item_schedule_occurrences o ON o.schedule_id = s.id AND o.supplier_id = s.supplier_id
               JOIN other_items oi ON oi.id = o.item_id AND oi.supplier_id = o.supplier_id
              WHERE s.supplier_id = ? AND s.source_item_id = ? AND o.item_id <> s.source_item_id
                AND oi.status = 'draft' AND oi.deleted_at IS NULL ORDER BY o.item_id FOR UPDATE"
        );
        $stmt->execute([$supplierId, $sourceItemId]);
        $targets = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $source = $this->assignments->documentDimensions($supplierId, 'other_item', $sourceItemId, true);
        $sourceSplits = $this->assignments->documentSplits($supplierId, 'other_item', $sourceItemId, true);
        $guard = new DimensionPeriodGuard($this->db);
        foreach ($targets as $itemId) {
            $context = (new DocumentDimensionContext($this->db))->lockCurrent($supplierId, 'other_item', $itemId);
            $entries = $guard->lockSources($supplierId, [['other_item', $itemId]]);
            $dates = [];
            foreach ($entries as $entry) if ($entry['reversed_by'] === null) {
                $guard->assertMutable($entry);
                $dates[(string) $entry['entry_date']] = (string) $entry['entry_date'];
            }
            if ($dates === []) $dates = [$context['date']];
            $old = $this->assignments->documentDimensions($supplierId, 'other_item', $itemId, true);
            $oldSplits = $this->assignments->documentSplits($supplierId, 'other_item', $itemId, true);
            $lines = DocumentDimensionContext::identify(self::documentAssignmentLines($source['header'], $source['items'], $sourceSplits), $context, $source['header'], $source['items'], $sourceSplits);
            $previous = DocumentDimensionContext::identify(self::documentAssignmentLines($old['header'], $old['items'], $oldSplits), $context, $old['header'], $old['items'], $oldSplits);
            try {
                foreach ($dates as $date) (new SystemDimensionWritePolicy($this->db))->assertDocumentAssignments($supplierId, $lines, $date, $previous);
            } catch (PostingException $e) {
                throw DimensionException::from($e);
            }
        }
        foreach ($targets as $itemId) {
            $this->assignments->deleteDocument($supplierId, 'other_item', $itemId);
            $this->assignments->copyDocument($supplierId, 'other_item', $sourceItemId, $itemId);
        }
    }

    /**
     * Zdroje zápisů v deníku, které nesou dimenze dokladu: karta majetku zařazení,
     * vyřazení a všechny účetní odpisy, ostatní doklady jen sebe.
     *
     * @return list<array{0:string, 1:int}>
     */
    private function postingSources(int $supplierId, string $docType, int $docId, bool $forUpdate = false): array
    {
        if ($docType === 'asset') {
            $stmt = $this->db->pdo()->prepare(
                "SELECT id FROM depreciation_entries WHERE supplier_id = ? AND asset_id = ? AND kind = 'accounting' ORDER BY id" . ($forUpdate ? ' FOR UPDATE' : '')
            );
            $stmt->execute([$supplierId, $docId]);
            return [
                ['asset', $docId],
                ...array_map(static fn (mixed $id): array => ['depreciation', (int) $id], $stmt->fetchAll(PDO::FETCH_COLUMN)),
                ['asset_disposal', $docId],
            ];
        }
        $sourceType = self::DOCUMENTS[$docType][1];
        return $sourceType === null ? [] : [[$sourceType, $docId]];
    }

    /**
     * Leží některý živý zápis dokladu tam, kde ho nejde přepsat na místě (uzavřené
     * období, zamčené datum)? Rozhoduje totéž pravidlo jako dialog Přeúčtovat.
     */
    public function postedOutsideOpenPeriod(int $supplierId, string $sourceType, int $docId): bool
    {
        $pdo = $this->db->pdo();
        $entryIds = array_keys((new DocumentPostingGroup($this->db))->sourceEntries($supplierId, $sourceType, $docId, liveOnly: true));
        if ($entryIds === []) {
            return false;
        }
        $stmt = $pdo->prepare(
            'SELECT je.entry_date, ap.status
               FROM journal_entries je
               LEFT JOIN accounting_periods ap ON ap.id = je.period_id AND ap.supplier_id = je.supplier_id
              WHERE je.supplier_id = ? AND je.id IN (' . implode(',', array_fill(0, count($entryIds), '?')) . ')'
        );
        $stmt->execute([$supplierId, ...$entryIds]);
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $lock = $pdo->prepare('SELECT locked_until FROM accounting_supplier_settings WHERE supplier_id = ?');
        $lock->execute([$supplierId]);
        $lockedUntil = $lock->fetchColumn();
        $lockedUntil = $lockedUntil === false || $lockedUntil === null ? null : (string) $lockedUntil;
        $today = date('Y-m-d');
        foreach ($entries as $entry) {
            $decision = DocumentRepostService::decide(
                false,
                $entry['status'] === null ? null : (string) $entry['status'],
                (string) $entry['entry_date'],
                $lockedUntil,
                null,
                $today,
            );
            if ($decision['strategy'] !== DocumentRepostService::STRATEGY_REPLACE) {
                return true;
            }
        }
        return false;
    }

    /**
     * Zápisy stornovaného páru dokladu (originály i protizápisy, {@see CancelledDocumentPair}),
     * kam se promítají jeho dimenze; prázdné u dokladu, který stornovaný není nebo má živý zápis.
     *
     * @return list<int>
     */
    private function cancelledPairEntryIds(int $supplierId, string $docType, int $docId, ?string $sourceType): array
    {
        if ($sourceType === null) {
            return [];
        }
        $ids = [];
        foreach ((new CancelledDocumentPair($this->db))->pairs($supplierId, $docType, $docId, $sourceType) as $original => $reversal) {
            array_push($ids, $original, $reversal);
        }
        return $ids;
    }

    /**
     * Řádky živých (nestornovaných) zápisů dokladu včetně skupiny zaúčtování i s dimenzemi, u stornovaného dokladu
     * řádky jeho stornovaného páru (`$pairEntryIds`), a řádky opravných zápisů jejich dvojic
     * ({@see LinkedEntryDimensions}).
     *
     * @param list<int> $pairEntryIds
     * @return list<array{id:int, entry_id:int, account_code:?string, account_name:?string, side:string, amount:float, is_red_storno:bool, dimensions:array<int,int>}>
     */
    private function postedLines(int $supplierId, ?string $sourceType, int $docId, array $pairEntryIds = []): array
    {
        if ($sourceType === null) {
            return [];
        }
        if ($pairEntryIds === []) {
            $pairEntryIds = array_keys((new DocumentPostingGroup($this->db))->sourceEntries($supplierId, $sourceType, $docId, liveOnly: true));
        }
        if ($pairEntryIds === []) {
            return [];
        }
        // Uložení se promítne i do opravných zápisů přeúčtovaných dvojic, náhled je proto ukazuje také.
        $entryIds = [...$pairEntryIds, ...(new LinkedEntryDimensions($this->db))->correctionEntryIds($supplierId, $pairEntryIds)];
        $stmt = $this->db->pdo()->prepare(
            'SELECT l.id, l.entry_id, a.account_code, a.name AS account_name, l.side, l.amount, l.is_red_storno
               FROM journal_entry_lines l
               LEFT JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.entry_id IN (' . implode(',', array_fill(0, count($entryIds), '?')) . ')
              ORDER BY l.entry_id, l.line_no, l.id'
        );
        $stmt->execute([$supplierId, ...$entryIds]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $dims = $this->assignments->lineDimensions($supplierId, array_map(static fn (array $r): int => (int) $r['id'], $rows));
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'entry_id' => (int) $r['entry_id'],
            'account_code' => $r['account_code'] === null ? null : (string) $r['account_code'],
            'account_name' => $r['account_name'] === null ? null : (string) $r['account_name'],
            'side' => (string) $r['side'],
            'amount' => (float) $r['amount'],
            'is_red_storno' => (bool) $r['is_red_storno'],
            'dimensions' => $dims[(int) $r['id']] ?? [],
        ], $rows);
    }

    /**
     * Provede `$fn` atomicky: ve vlastní transakci, nebo uvnitř transakce volajícího
     * přes savepoint (odmítnuté uložení tak po sobě nenechá půlku změn ani tam).
     * `$discard` = výsledek jen spočítat a změny zahodit (náhled).
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function atomically(callable $fn, bool $discard = false): mixed
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        $ownTx ? $pdo->beginTransaction() : $pdo->exec('SAVEPOINT dimension_document');
        try {
            $result = $fn();
        } catch (\Throwable $e) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $e) && $pdo->inTransaction()) {
                $ownTx ? $pdo->rollBack() : $pdo->exec('ROLLBACK TO SAVEPOINT dimension_document');
            }
            if ($e instanceof PostingException && str_starts_with($e->errorCode, 'allocation_')) {
                throw DimensionException::from($e);
            }
            throw $e;
        }
        if ($discard) {
            $ownTx ? $pdo->rollBack() : $pdo->exec('ROLLBACK TO SAVEPOINT dimension_document');
        } else {
            $ownTx ? $pdo->commit() : $pdo->exec('RELEASE SAVEPOINT dimension_document');
        }
        return $result;
    }

    // ── hromadné akce (Hromadné akce v seznamech, operace set_dimensions) ─────────

    /**
     * Hromadná změna dimenzí dokladu. Každý typ má režim `set` (přepsat), `fill` (jen kde
     * je prázdné) nebo `clear` (vymazat). Ukládá se toutéž cestou jako panel Dimenze na
     * detailu ({@see applyDocument()}: zámky, promítnutí do zaúčtovaných řádků, kaskáda
     * na úhrady), navíc se:
     *   • odmítne doklad, jehož živý zápis leží v uzavřeném období nebo v období se
     *     zmrazenými dimenzemi (uzavřené knihy),
     *   • odmítne změna, po které by řádek zápisu porušil pravidlo povinné dimenze.
     *
     * Rozsah `document` mění hlavičku dokladu (platí pro všechny řádky zápisu) a u typů
     * `set`/`clear` zruší vlastní hodnoty a rozpady položek, aby celý doklad nesl jednu
     * hodnotu. Rozsah `items` mění jen položky; do deníku se pak promítnou jen na
     * nákladové a výnosové řádky (pravidlo {@see DimensionStamper::assign()}), rozvahové
     * řádky (311/321/343) hodnotu nedostanou.
     *
     * `$dryRun` = jen spočítat a vrátit, nic neuložit. `$expected` = otisk stavu, který
     * musí doklad mít (ostrý běh navazuje na běh nanečisto). `$onlyItemIds` (jen rozsah
     * `items`) = změnit jen tyto položky dokladu (agenda Položky dokladů), ostatní položky
     * i jejich rozpady zůstanou; id jiných dokladů se přeskočí.
     *
     * @param list<array{type_id:int, mode:string, value_id:?int}> $changes
     * @param list<int>|null $onlyItemIds
     * @return array{changed:bool, before:list<array<string,mixed>>, after:list<array<string,mixed>>, fingerprint_before:string, fingerprint_after:string}
     * @throws DimensionException
     */
    public function bulkPatchDocument(int $supplierId, string $docType, int $docId, array $changes, string $scope, bool $dryRun, ?string $expected = null, ?array $onlyItemIds = null): array
    {
        $this->requireEnabled($supplierId);
        $this->requireDocument($supplierId, $docType, $docId);
        return $this->atomically(function () use ($supplierId, $docType, $docId, $changes, $scope, $expected, $onlyItemIds): array {
            $sourceType = self::DOCUMENTS[$docType][1];
            $onlyNos = $scope === 'items' && $onlyItemIds !== null ? $this->itemNumbers($docType, $docId, $onlyItemIds) : null;
            $this->assertBulkMutable($supplierId, [[$sourceType, $docId]]);
            $before = $this->documentSnapshot($supplierId, $docType, $docId);
            if ($expected !== null && self::snapshotFingerprint($before) !== $expected) {
                throw new DimensionException('changed_after_dry_run', 'Dimenze dokladu se od běhu nanečisto změnily.', 409);
            }
            $cascadeBefore = $this->cascadeLineSnapshot($supplierId, $docType, $docId);
            $header = $before[0];
            $set = [];
            $remove = [];
            $dropItemTypes = [];
            foreach ($changes as $change) {
                $typeId = (int) $change['type_id'];
                $mode = (string) $change['mode'];
                if ($scope === 'items') {
                    if ($mode !== 'fill') $dropItemTypes[] = $typeId;
                    continue;
                }
                $headerEmpty = !isset($header['dimensions'][$typeId]) && !isset($header['splits'][$typeId]);
                if ($mode === 'set' || ($mode === 'fill' && $headerEmpty)) {
                    $set[$typeId] = (int) $change['value_id'];
                }
                if ($mode === 'clear') {
                    $remove[] = $typeId;
                }
                if ($mode !== 'fill') {
                    $dropItemTypes[] = $typeId;
                }
            }
            $splitsByItem = [];
            foreach ($before as $row) {
                if ($row['kind'] === 'item') $splitsByItem[(int) $row['no']] = $row['splits'];
            }
            $headerPatch = static function (array $current) use ($set, $remove): array {
                $out = array_replace($current, $set);
                foreach ($remove as $typeId) unset($out[$typeId]);
                return $out;
            };
            $itemsPatch = static function (array $current, array $itemNos) use ($changes, $scope, $dropItemTypes, $header, $splitsByItem, $onlyNos): array {
                $out = [];
                foreach ($itemNos as $no) {
                    $dims = $current[$no] ?? [];
                    if ($onlyNos !== null && !in_array((int) $no, $onlyNos, true)) {
                        if ($dims !== []) $out[(int) $no] = $dims;
                        continue;
                    }
                    if ($scope === 'items') {
                        foreach ($changes as $change) {
                            $typeId = (int) $change['type_id'];
                            $empty = !isset($dims[$typeId]) && !isset($splitsByItem[$no][$typeId])
                                && !isset($header['dimensions'][$typeId]) && !isset($header['splits'][$typeId]);
                            if ($change['mode'] === 'set' || ($change['mode'] === 'fill' && $empty)) {
                                $dims[$typeId] = (int) $change['value_id'];
                            } elseif ($change['mode'] === 'clear') {
                                unset($dims[$typeId]);
                            }
                        }
                    } else {
                        foreach ($dropItemTypes as $typeId) unset($dims[$typeId]);
                    }
                    if ($dims !== []) $out[(int) $no] = $dims;
                }
                return $out;
            };
            $result = self::refuseLockedRepost($this->applyDocument(
                $supplierId, $docType, $docId, $headerPatch, $itemsPatch, null,
                $scope === 'items' ? [] : array_values(array_unique([...$remove, ...array_keys($set)])),
                $onlyNos !== null ? [] : array_values(array_unique($dropItemTypes)),
                // „Jen kde je prázdné" platí i pro řádky převzatého zaúčtování, které hodnotu mají mimo doklad.
                fillTypes: array_map(static fn (array $c): int => (int) $c['type_id'], array_values(array_filter($changes, static fn (array $c): bool => $c['mode'] === 'fill'))),
            ), false);
            $after = $this->documentSnapshot($supplierId, $docType, $docId);
            $typeIds = array_map(static fn (array $c): int => (int) $c['type_id'], $changes);
            $this->assertBulkRules($supplierId, $sourceType, $before, $after, $result['kept_empty'], assigned: true, types: $typeIds);
            $this->assertBulkCascadeRules($supplierId, $docType, $docId, $cascadeBefore, types: $typeIds, keptEmpty: $result['kept_empty']);
            // Otisk dokladu opravné zápisy úhrad nehlídá, tady se ale porovnávají.
            $linked = static fn (array $rows): string => self::snapshotFingerprint(array_map(static fn (array $r): array => ['cascade' => false] + $r,
                array_values(array_filter($rows, static fn (array $r): bool => !empty($r['linked'])))));
            $aligned = $linked($before) !== $linked($after);
            [$before, $after] = self::changedPayments($before, $after);
            return [
                // Uložení stejných hodnot může dorovnat navazující zápisy: i to je změna, kterou má uživatel vidět.
                'changed' => $result['changed'] || $aligned,
                'aligned' => $aligned,
                'before' => $before,
                'after' => $after,
                'fingerprint_before' => self::snapshotFingerprint($before),
                'fingerprint_after' => self::snapshotFingerprint($after),
            ];
        }, $dryRun);
    }

    /**
     * Vrácení hromadné změny: doklad dostane přesně dimenze hlavičky, položek a rozpadů
     * ze snímku `$target` (i „bez hodnoty"), jen když má pořád stav `$expected`.
     *
     * @param list<array<string,mixed>> $target
     * @param list<array<string,mixed>> $applied snímek po akci; podle něj se na opravných zápisech úhrad pozná, co
     *        změnila akce (bez něj se tyto řádky jen dorovnají podle vráceného dokladu)
     * @return array{changed:bool, before:list<array<string,mixed>>, after:list<array<string,mixed>>, fingerprint_before:string, fingerprint_after:string}
     * @throws DimensionException
     */
    public function bulkRestoreDocument(int $supplierId, string $docType, int $docId, array $target, string $expected, array $applied = []): array
    {
        $this->requireEnabled($supplierId);
        $this->requireDocument($supplierId, $docType, $docId);
        return $this->atomically(function () use ($supplierId, $docType, $docId, $target, $expected, $applied): array {
            $sourceType = self::DOCUMENTS[$docType][1];
            $this->assertBulkMutable($supplierId, [[$sourceType, $docId]]);
            $before = $this->documentSnapshot($supplierId, $docType, $docId);
            if (!$this->snapshotMatches($supplierId, $docType, $docId, $before, $expected)) {
                throw new DimensionException('changed_after_apply', 'Dimenze dokladu se od hromadné změny znovu změnily.', 409);
            }
            $cascadeBefore = $this->cascadeLineSnapshot($supplierId, $docType, $docId);
            $header = [];
            $items = [];
            $splits = [];
            $allow = [];
            foreach ($target as $row) {
                if ($row['kind'] === 'line') continue;
                $dims = self::intMap((array) $row['dimensions']);
                $rowSplits = self::splitMap((array) $row['splits']);
                array_push($allow, ...array_values($dims));
                foreach ($rowSplits as $shares) array_push($allow, ...array_keys($shares));
                if ($row['kind'] === 'header') {
                    $header = $dims;
                } elseif ($dims !== []) {
                    $items[(int) $row['no']] = $dims;
                }
                if ($rowSplits !== []) $splits[(int) $row['no']] = $rowSplits;
            }
            // Zápisům dokladu, i stornovanému páru, vrátí hodnoty rovnou snímek. Mezistav dopočtený z dokladu by se neposuzoval
            // proti stavu před akcí: chyběla by v něm hodnota, kterou řádek nesl (převzatá, nebo zadaná v deníku) a doklad nezná.
            $group = new DocumentPostingGroup($this->db);
            $takenOver = array_any($group->sourceEntries($supplierId, $sourceType, $docId), static fn (array $entry): bool => $entry['taken_over']);
            $originals = array_keys((new CancelledDocumentPair($this->db))->pairs($supplierId, $docType, $docId, $sourceType));
            $own = $originals;
            foreach ($originals !== [] ? [] : $this->postingSources($supplierId, $docType, $docId) as [$source, $sourceId]) {
                array_push($own, ...array_keys($group->sourceEntries($supplierId, $source, $sourceId, liveOnly: true)));
            }
            // Snímek akce z doby, kdy se dimenze do stornovaného páru nepromítaly, jeho řádky nemá: srovná je uložení vráceného dokladu.
            $fromSnapshot = array_intersect(array_column($target, 'line_id'), $this->entryLineIds($supplierId, $own)) !== [];
            // Úhradám a jejich opravným zápisům vrátí hodnoty taky snímek ({@see paymentGoals()}), uložení dokladu je vynechá. Úhradu, kterou
            // snímek nenese (starší akce, později spárovaná platba), srovná uložení dokladu a u převzatého nebo stornovaného dokladu jí smí
            // chybět, co jí chybí už teď. Známá je jen úhrada se stejnými řádky: přeúčtovanou na místě srovná taky uložení dokladu.
            $now = self::cascadeRows($before);
            [$known, $was, $done] = [self::paymentEntries($now), (array) ($target[0]['payments'] ?? []), (array) ($applied[0]['payments'] ?? [])];
            $payments = array_keys(array_filter($known, static fn (array $entry, int $id): bool => $entry['lines'] === ($was[$id]['lines'] ?? null)
                && $entry['lines'] === ($done[$id]['lines'] ?? null), ARRAY_FILTER_USE_BOTH));
            // Uložení dokladu srovná s neznámou úhradou i zápisy, které na ni navazují.
            $linked = new LinkedEntryDimensions($this->db);
            $payments = array_values(array_diff($payments, $linked->correctionEntryIds($supplierId, array_values(array_diff(array_keys($known), $payments)))));
            [$old, $new] = [self::cascadeRows($target), self::cascadeRows($applied)];
            // Úhradu, kterou od akce změnil někdo jiný, posoudí {@see paymentGoals()} podle toho, co by jí dal doklad před vrácením a po něm.
            $shared = array_values(array_filter($payments, static fn (int $id): bool => $known[$id]['state'] !== $done[$id]['state']));
            // Opravný zápis zdroj nemá, dopočítá ho úhrada, na kterou navazuje.
            foreach ($shared === [] ? [] : $payments as $id) {
                if (array_intersect($shared, $linked->correctionEntryIds($supplierId, [$id])) !== []) $shared[] = $id;
            }
            $missingNow = $this->missingInSnapshot($supplierId, $now);
            $paymentEmpty = $takenOver || $originals !== [] ? $missingNow : null;
            try {
                $documented = $this->documentedPayments($supplierId, $docType, $docId, $shared, []);
                $result = $this->applyDocument($supplierId, $docType, $docId, $header, $items, $splits, [], [], $allow, restoredEmpty: $paymentEmpty,
                    restoredEntries: [...$payments, ...($fromSnapshot ? $own : [])], keepManual: !$fromSnapshot);
                $recomputed = $this->documentedPayments($supplierId, $docType, $docId, $shared, $before[0]['dimensions'] + array_map(static fn (): mixed => null, $before[0]['splits']));
            } catch (PostingException|JointAllocationException $e) {
                throw DimensionException::from($e);
            }
            $known = array_filter($now, static fn (array $row): bool => in_array($row['entry_id'], $payments, true));
            $goals = $this->followerGoals($supplierId, $payments, self::paymentGoals($known, $old, $new, $documented, $recomputed), $known);
            // Povinný typ smí úhradě po vrácení chybět, jen když jí chyběl už před akcí nebo chybí před vrácením. Navazující zápisy
            // přeúčtováním doplnit nejde: těm smí chybět, co chybí řádku, podle kterého se vracejí.
            $allowEmpty = self::addTypes($missingNow, $this->missingInSnapshot($supplierId, $old));
            $allowEmpty = self::addTypes($allowEmpty, $this->missingInSnapshot($supplierId, array_filter($goals,
                static fn (array $row, int $lineId): bool => !isset($known[$lineId]) || !empty($known[$lineId]['linked']), ARRAY_FILTER_USE_BOTH)));
            // Totéž platí pro převzaté zápisy, stornovaný pár (i zápisy z MyÚčta) a opravné zápisy dokladu. Živý doklad z MyÚčta výjimku nemá.
            $ownGoals = $this->ownGoals($supplierId, $own, $fromSnapshot, $target);
            $ownLines = $takenOver || $originals !== [] ? [] : array_flip($this->entryLineIds($supplierId, $own));
            $allowEmpty = self::addTypes($allowEmpty, $this->missingInSnapshot($supplierId, array_diff_key($ownGoals, $ownLines)));
            $goals += $ownGoals;
            // Řádek z MyÚčta, který povinný typ před akcí nenesl, ho dostane z vráceného dokladu.
            $documentedOwn = null;
            $require = function (array $wanted, array $violations) use (&$documentedOwn, $supplierId, $docType, $docId, $before, $ownLines): array {
                $documentedOwn ??= $this->documentedLines($supplierId, $docType, $docId, $before[0], array_keys($ownLines));
                return $this->withRequiredTypes($supplierId, $wanted, $documentedOwn, $violations);
            };
            // Navazující zápis má vždy vyšší číslo, vrací se tedy až po zápisu, podle kterého se mu typ doplní.
            $entryIds = array_values(array_unique(array_column($goals, 'entry_id')));
            sort($entryIds);
            $restoredLines = $this->restoreEntryLines($supplierId, $entryIds, $goals, $allowEmpty, [$docType, $docId], $ownLines === [] ? null : $require);
            $after = $this->documentSnapshot($supplierId, $docType, $docId);
            self::refuseLockedRepost($result, false);
            // Řádky vrácené ze snímku a systémové typy úhrad zkontrolovalo už jejich vrácení. Zápisům, které přeúčtovat nejde,
            // smí chybět, co jim chybělo před vrácením.
            $linkedLines = array_column(array_filter($before, static fn (array $row): bool => $row['kind'] === 'line' && ($originals !== [] || !empty($row['linked']))), 'line_id', 'line_id');
            $final = array_intersect_key(self::addTypes($allowEmpty, $result['kept_empty']), $linkedLines);
            if (!$fromSnapshot || $ownLines !== []) $this->assertBulkRules($supplierId, $sourceType, $before, $after, $final, assigned: true);
            $this->assertBulkCascadeRules($supplierId, $docType, $docId, $cascadeBefore, keptEmpty: self::addTypes($paymentEmpty ?? [], $final), restoredEntries: $payments);
            [$before, $after] = self::changedPayments($before, $after);
            return [
                'changed' => $result['changed'] || $restoredLines,
                'before' => $before,
                'after' => $after,
                'fingerprint_before' => self::snapshotFingerprint($before),
                'fingerprint_after' => self::snapshotFingerprint($after),
            ];
        });
    }

    /**
     * Cílový stav řádků, které vrácení hromadné akce nastaví přímo: zápisy dokladu (`$own`, jen s `$fromSnapshot`; jinak
     * je srovnalo už jeho uložení) a zápisy, které na ně navazují (protizápis, opravné zápisy). Ty mohly nést ruční hodnotu,
     * kterou akce přepsala a z dokladu se nedopočítá. Řádek dokladu, který snímek nemá, zůstane, jak je; navazující zápis se srovná
     * podle řádku, ze kterého vznikl ({@see followerGoals()}).
     *
     * @param list<int> $own
     * @param list<array<string,mixed>> $target stav před hromadnou akcí
     * @return array<int,array<string,mixed>> řádek => cílový stav s `entry_id`
     */
    private function ownGoals(int $supplierId, array $own, bool $fromSnapshot, array $target): array
    {
        $wanted = $goals = [];
        foreach ($target as $row) {
            if ($row['kind'] === 'line' && empty($row['cascade'])) $wanted[(int) $row['line_id']] = $row;
        }
        $chain = [...$own, ...array_diff((new LinkedEntryDimensions($this->db))->correctionEntryIds($supplierId, $own), $own)];
        $lines = array_values(array_intersect($this->entryLineIds($supplierId, $fromSnapshot ? $chain : array_values(array_diff($chain, $own))), array_keys($wanted)));
        foreach ($this->lineSnapshotRows($supplierId, $lines) as $row) $goals[$row['line_id']] = ['entry_id' => $row['entry_id']] + $wanted[$row['line_id']];
        return $fromSnapshot && $chain !== $own ? $this->followerGoals($supplierId, $chain, $goals, $goals) : $goals;
    }

    /**
     * Doplní cílový stav řádků zápisů, které na vracené navazují a snímek je nemá (vznikly až po akci, nebo je starší akce
     * nesledovala): typ, ve kterém řádek souhlasí s řádkem, ze kterého vznikl, se vrátí s ním, jiná (ruční) hodnota zůstane.
     *
     * @param list<int> $entryIds vracené zápisy
     * @param array<int,array<string,mixed>> $goals řádek => cílový stav s `entry_id`
     * @param array<int,mixed> $known řádky, o kterých rozhodl snímek
     * @return array<int,array<string,mixed>>
     */
    private function followerGoals(int $supplierId, array $entryIds, array $goals, array $known): array
    {
        if ($goals === []) return [];
        $linked = new LinkedEntryDimensions($this->db);
        // Navazující zápis má vždy vyšší číslo než ten, na který navazuje.
        $chain = array_unique([...$entryIds, ...$linked->correctionEntryIds($supplierId, $entryIds)]);
        sort($chain);
        foreach ($chain as $entryId) {
            $rows = array_column($this->entrySnapshot($supplierId, $entryId), null, 'line_id');
            if (array_intersect_key($goals, $rows) === []) continue;
            foreach ($linked->followers($supplierId, $entryId) as $followerId => $map) {
                $current = array_column($this->entrySnapshot($supplierId, $followerId), null, 'line_id');
                foreach ($map as $lineId => $from) {
                    if (isset($known[$lineId]) || !isset($goals[$from])) continue;
                    $goal = self::followedRow($current[$lineId], $rows[$from], $goals[$from]);
                    // Původ hodnot ze staršího snímku se dohledá podle dokladu ({@see restoredOrigins()}).
                    if (!isset($goals[$from]['origins'])) unset($goal['origins'], $goal['split_origins']);
                    $goals[$lineId] = $goal;
                }
            }
        }
        return $goals;
    }

    /**
     * Co by řádkům zápisů dokladu dal už vrácený doklad; nic se nezapíše. Prázdné, když doklad hodnoty promítnout nemůže
     * (chybí mu povinný typ, změnil by účet řádku): z řádku by se jinak přečetla hodnota vracené akce.
     *
     * @param array<string,mixed> $header hlavička dokladu před vrácením
     * @param list<int> $lineIds
     * @return array<int,array<string,mixed>> řádek => řádek snímku
     */
    private function documentedLines(int $supplierId, string $docType, int $docId, array $header, array $lineIds): array
    {
        $pdo = $this->db->pdo();
        $released = $header['dimensions'] + array_map(static fn (): mixed => null, $header['splits']);
        $pdo->exec('SAVEPOINT dimension_lines');
        try {
            $applied = array_all($this->postingSources($supplierId, $docType, $docId),
                fn (array $source): bool => !$this->posting->restampDimensions($supplierId, $source[0], $source[1], false, $released)['account_change']);
        } catch (PostingException|JointAllocationException|DimensionException $e) {
            if (TransactionFailure::rollbackIfAborted($pdo, $e)) throw $e;
            $applied = false;
        }
        $rows = $applied ? array_column($this->lineSnapshotRows($supplierId, $lineIds), null, 'line_id') : [];
        $pdo->exec('ROLLBACK TO SAVEPOINT dimension_lines');
        return $rows;
    }

    /**
     * Doplní cílovému stavu řádků chybějící povinné typy podle vráceného dokladu, ostatní zůstanou, jak byly před akcí.
     * Nemá-li je doklad všechny, vrátí stav beze změny.
     *
     * @param array<int,array<string,mixed>> $goals řádek => cílový stav s `entry_id`
     * @param array<int,array<string,mixed>> $documented viz {@see documentedLines()}
     * @param list<array<string,mixed>> $violations porušená pravidla s `line_id` a `type_id`
     * @return array<int,array<string,mixed>>
     */
    private function withRequiredTypes(int $supplierId, array $goals, array $documented, array $violations): array
    {
        $out = $goals;
        foreach ($violations as $violation) {
            [$lineId, $typeId] = [(int) ($violation['line_id'] ?? 0), (int) $violation['type_id']];
            $row = $documented[$lineId] ?? null;
            if (!isset($out[$lineId]) || !isset($row['dimensions'][$typeId]) && !isset($row['splits'][$typeId])) return $goals;
            // Hodnota odvozená ze zdroje, který doklad řádku už nedává, není hodnota dokladu.
            $origin = $row['origins'][$typeId] ?? array_first((array) ($row['split_origins'][$typeId] ?? [])) ?? [];
            if (($origin['origin'] ?? '') === 'derived' && preg_match('/(?:^|:)implication:(type:)?(\d+)$/D', (string) ($origin['ref'] ?? ''), $m) === 1) {
                $values = [...array_values($row['dimensions']), ...array_merge(...array_map(array_keys(...), array_values($row['splits'])))];
                if ($m[1] !== '' ? !isset($row['dimensions'][(int) $m[2]]) && !isset($row['splits'][(int) $m[2]]) : !in_array((int) $m[2], $values, true)) return $goals;
            }
            $out = $this->withTypeOf($supplierId, $out, $lineId, $typeId, $row);
        }
        return $out;
    }

    /**
     * Dá řádku typ podle `$row`, a s ním řádkům navazujících zápisů, kterým chybí taky.
     *
     * @param array<int,array<string,mixed>> $goals
     * @param array<string,mixed> $row
     * @return array<int,array<string,mixed>>
     */
    private function withTypeOf(int $supplierId, array $goals, int $lineId, int $typeId, array $row): array
    {
        if (isset($goals[$lineId]['dimensions'][$typeId]) || isset($goals[$lineId]['splits'][$typeId])) return $goals;
        foreach (isset($goals[$lineId]['origins']) ? ['dimensions', 'splits', 'origins', 'split_origins'] : ['dimensions', 'splits'] as $part) {
            if (!isset($row[$part][$typeId])) continue;
            $goals[$lineId][$part][$typeId] = $row[$part][$typeId];
            ksort($goals[$lineId][$part]);
        }
        foreach ((new LinkedEntryDimensions($this->db))->followers($supplierId, (int) $goals[$lineId]['entry_id']) as $map) {
            foreach (array_keys($map, $lineId, true) as $follower) {
                if (isset($goals[$follower])) $goals = $this->withTypeOf($supplierId, $goals, $follower, $typeId, $row);
            }
        }
        return $goals;
    }

    /**
     * @param array<int,array<int,true>> $types řádek => typy
     * @param array<int,array<int,true>> $more
     * @return array<int,array<int,true>>
     */
    private static function addTypes(array $types, array $more): array
    {
        foreach ($more as $lineId => $byType) $types[$lineId] = ($types[$lineId] ?? []) + $byType;
        return $types;
    }

    /**
     * @param list<int> $entryIds
     * @return list<int>
     */
    private function entryLineIds(int $supplierId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($entryIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id FROM journal_entry_lines WHERE supplier_id = ? AND entry_id IN ({$marks})");
        $stmt->execute([$supplierId, ...$entryIds]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Typy, které řádkům chyběly ve snímku před hromadnou akcí, takže po jejím vrácení chybí znovu.
     *
     * @param list<array<string,mixed>> $snapshot řádky snímku; pozdější výskyt téhož řádku platí
     * @return array<int,array<int,true>> řádek => typy
     */
    private function missingInSnapshot(int $supplierId, array $snapshot): array
    {
        $baseline = [];
        foreach ($snapshot as $row) {
            if ($row['kind'] === 'line') $baseline[(int) $row['line_id']] = self::intMap((array) $row['dimensions']) + self::splitMap((array) $row['splits']);
        }
        return SystemDimensionWritePolicy::missingInBaseline($baseline, array_column((new DimensionRepository($this->db))->listTypes($supplierId), 'id', 'id'));
    }

    /**
     * Snímky před změnou a po ní bez řádků úhrad, které změna nechala být: společnou úhradu by jinak nesl každý její doklad celou.
     * Hlavička si pamatuje všechny zápisy úhrad (`payments`), aby je vrácení nepřerazítkovalo podle dokladu.
     *
     * @param list<array<string,mixed>> $before
     * @param list<array<string,mixed>> $after
     * @return array{0:list<array<string,mixed>>, 1:list<array<string,mixed>>}
     */
    private static function changedPayments(array $before, array $after): array
    {
        [$old, $new] = [self::cascadeRows($before), self::cascadeRows($after)];
        return array_map(static function (array $rows) use ($old, $new): array {
            $payments = self::paymentEntries(self::cascadeRows($rows));
            $rows = array_values(array_filter($rows, static fn (array $row): bool => empty($row['cascade']) || ($old[$row['line_id']] ?? null) !== ($new[$row['line_id']] ?? null)));
            $rows[0]['payments'] = $payments;
            return $rows;
        }, [$before, $after]);
    }

    /**
     * @param list<array<string,mixed>> $snapshot
     * @return array<int,array<string,mixed>> řádek úhrady => jeho řádek snímku
     */
    private static function cascadeRows(array $snapshot): array
    {
        $rows = [];
        foreach ($snapshot as $row) {
            if (!empty($row['cascade'])) $rows[(int) $row['line_id']] = array_diff_key($row, ['cascade' => 1]);
        }
        return $rows;
    }

    /**
     * Otisky zápisů úhrad: `lines` = řádky (přeúčtování na místě nechá zápis, ale vymění je), `state` = jejich dimenze.
     *
     * @param array<int,array<string,mixed>> $rows viz {@see cascadeRows()}
     * @return array<int,array{lines:string, state:string}> zápis => otisky
     */
    private static function paymentEntries(array $rows): array
    {
        ksort($rows);
        $entries = [];
        foreach ($rows as $row) $entries[(int) $row['entry_id']][] = $row;
        return array_map(static fn (array $lines): array => [
            'lines' => sha1(implode(',', array_column($lines, 'line_id'))), 'state' => self::snapshotFingerprint($lines),
        ], $entries);
    }

    /**
     * Co by řádkům zápisů úhrad daly doklady v tomto okamžiku; nic se nezapíše. Řádek společné úhrady (banka) nese hodnoty
     * všech jejích dokladů, takže ho mění i uložení jiného z nich.
     *
     * @param list<int> $entryIds
     * @param array<int,?int> $released viz {@see DimensionStamper::restamp()}
     * @return array<int,array<string,mixed>> řádek => řádek snímku
     */
    private function documentedPayments(int $supplierId, string $docType, int $docId, array $entryIds, array $released): array
    {
        if ($entryIds === []) return [];
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT DISTINCT source_type, source_id FROM journal_entries WHERE supplier_id = ? AND id IN (' . implode(',', array_fill(0, count($entryIds), '?')) . ')');
        $stmt->execute([$supplierId, ...$entryIds]);
        $sources = array_map(static fn (array $r): string => $r['source_type'] . ':' . $r['source_id'], $stmt->fetchAll(PDO::FETCH_ASSOC));
        $lineIds = array_keys(self::cascadeRows($this->documentSnapshot($supplierId, $docType, $docId)));
        $types = array_fill_keys(array_column((new DimensionRepository($this->db))->listTypes($supplierId), 'id'), true);
        $pdo->exec('SAVEPOINT dimension_payments');
        foreach ($this->cascadeSources($supplierId, $docType, $docId, true) as [$source, $sourceId, $keep]) {
            if (in_array($source . ':' . $sourceId, $sources, true)) {
                $this->posting->restampDimensions($supplierId, $source, $sourceId, $keep, $keep ? $released : [], restoredEmpty: array_fill_keys($lineIds, $types));
            }
        }
        $rows = array_column($this->lineSnapshotRows($supplierId, $lineIds), null, 'line_id');
        $pdo->exec('ROLLBACK TO SAVEPOINT dimension_payments');
        return $rows;
    }

    /**
     * Cílový stav řádků úhrad po vrácení hromadné akce, typ po typu: řádek dostane stav před akcí. Co se od ní změnilo podle
     * jiného dokladu téže úhrady, dopočítá se znovu z dokladů; co zadal uživatel v deníku nebo přišlo převodem, zůstane.
     *
     * @param array<int,array<string,mixed>> $now stav před vrácením
     * @param array<int,array<string,mixed>> $target stav před hromadnou akcí, jen řádky, které změnila
     * @param array<int,array<string,mixed>> $applied stav po hromadné akci, jen řádky, které změnila
     * @param array<int,array<string,mixed>> $documented co dávaly doklady před vrácením ({@see documentedPayments()})
     * @param array<int,array<string,mixed>> $recomputed co dávají doklady po vrácení
     * @return array<int,array<string,mixed>> řádek => cílový stav
     */
    private static function paymentGoals(array $now, array $target, array $applied, array $documented, array $recomputed): array
    {
        $manual = static fn (array $origin): bool => ($origin['ref'] ?? null) === DimensionStamper::TAKEN_OVER_REF || ($origin['origin'] ?? 'unknown') === 'unknown'
            || ($origin['origin'] === 'explicit' && !str_starts_with((string) ($origin['ref'] ?? ''), 'document:'));
        $goals = [];
        foreach ($now as $lineId => $row) {
            [$old, $new, $before, $after] = [$target[$lineId] ?? null, $applied[$lineId] ?? null, $documented[$lineId] ?? null, $recomputed[$lineId] ?? null];
            $states = array_filter([$row, $old, $new, $before, $after]);
            $own = [];
            foreach ($row['origins'] as $typeId => $origin) $own[$typeId] = $manual($origin);
            foreach ($row['split_origins'] as $typeId => $byValue) $own[$typeId] = array_any($byValue, $manual);
            // Odvozená hodnota sdílí osud zdroje: z ručně zadané zůstane, z dopočtené se dopočítá znovu.
            foreach ($row['origins'] + array_map(static fn (array $byValue): array => (array) reset($byValue), $row['split_origins']) as $typeId => $origin) {
                if (($origin['origin'] ?? '') !== 'derived' || preg_match('/(?:^|:)implication:(type:)?(\d+)$/D', (string) ($origin['ref'] ?? ''), $m) !== 1) continue;
                $from = $m[1] !== '' ? (int) $m[2] : array_search((int) $m[2], self::intMap($row['dimensions']), true);
                $own[$typeId] = $from !== false && !empty($own[$from]);
            }
            $types = [];
            foreach ($states as $state) $types += $state['dimensions'] + $state['splits'];
            $goal = $row;
            foreach (array_keys($types) as $typeId) {
                $source = match (true) {
                    $old !== null && $new !== null && !self::sameType($old, $new, $typeId) && self::sameType($row, $new, $typeId) => $old,
                    $before !== null && $after !== null && empty($own[$typeId]) && self::sameType($row, $before, $typeId) => $after,
                    default => $row,
                };
                foreach (['dimensions', 'splits', 'origins', 'split_origins'] as $part) {
                    unset($goal[$part][$typeId]);
                    if (isset($source[$part][$typeId])) $goal[$part][$typeId] = $source[$part][$typeId];
                }
            }
            if (self::snapshotFingerprint([$goal]) !== self::snapshotFingerprint([$row])) $goals[$lineId] = $goal;
        }
        return $goals;
    }

    /**
     * Vrátí řádkům předaných zápisů přesně dimenze a jejich původ ze snímku před hromadnou akcí. Okruh zápisů
     * určuje volající a řádek, který snímek neobsahuje, zůstane, jak je. Ukládá se jako úprava řádků v deníku
     * ({@see applyEntryLines()}: zámek období, povinné dimenze, účtotvorná dimenze); oprávnění a auditní stopu
     * řeší hromadná akce.
     *
     * @param list<int> $entryIds
     * @param list<array<string,mixed>> $target stav před hromadnou akcí
     * @param array<int,array<int,true>> $allowEmpty povinné typy, které řádku smějí chybět ({@see missingInSnapshot()})
     * @param array{0:string,1:int}|null $document už vrácený doklad zápisů; určí původ hodnot, který starší snímek nenese
     * @param \Closure(array<int,array<string,mixed>>,list<array<string,mixed>>):array<int,array<string,mixed>>|null $require doplní cílovému
     *     stavu chybějící povinné typy; vrátí-li ho beze změny, vrácení se odmítne
     * @return bool změnil se některý řádek
     */
    private function restoreEntryLines(int $supplierId, array $entryIds, array $target, array $allowEmpty, ?array $document = null, ?\Closure $require = null): bool
    {
        $wanted = [];
        foreach ($target as $row) {
            if ($row['kind'] === 'line') $wanted[(int) $row['line_id']] = $row;
        }
        $restored = false;
        foreach ($entryIds as $entryId) {
            do {
                $retry = false;
                $lines = $splits = $origins = $splitOrigins = [];
                foreach ($this->entrySnapshot($supplierId, $entryId) as $row) {
                    $lineId = (int) $row['line_id'];
                    $goal = $wanted[$lineId] ?? null;
                    if ($goal === null) continue;
                    // Akce původ nezměněné hodnoty nemění; doplnil-li ho někdo mezitím, zůstane.
                    if (self::snapshotFingerprint([$row]) === self::snapshotFingerprint([$goal])) continue;
                    $lines[$lineId] = self::intMap((array) $goal['dimensions']);
                    $splits[$lineId] = self::splitMap((array) $goal['splits']);
                    [$origins[$lineId], $splitOrigins[$lineId]] = isset($goal['origins'])
                        ? [(array) $goal['origins'], (array) ($goal['split_origins'] ?? [])]
                        : $this->restoredOrigins($supplierId, $row, $lines[$lineId], $splits[$lineId], $document);
                }
                if ($lines === []) break;
                try {
                    $this->applyEntryLines($supplierId, $entryId, $lines, $splits, $origins, $splitOrigins, restore: true, allowEmpty: $allowEmpty);
                    $restored = true;
                } catch (DimensionException $e) {
                    // Povinné typy se kontrolují před zápisem, zápis je tedy beze změny.
                    $filled = $require !== null && $e->errorCode === 'dimension_required' ? $require($wanted, (array) ($e->context['violations'] ?? [])) : $wanted;
                    $retry = $filled !== $wanted;
                    $wanted = $filled;
                    if (!$retry) throw $this->restoreRefusal($supplierId, $entryId, $e);
                }
            } while ($retry);
        }
        return $restored;
    }

    /** Odmítnuté vrácení s číslem zápisu. Účet na stornovaném páru a opravném zápisu přeúčtováním změnit nejde, hláška k němu proto neradí. */
    private function restoreRefusal(int $supplierId, int $entryId, DimensionException $e): DimensionException
    {
        if ($e->errorCode === 'account_change_needs_repost') {
            $stmt = $this->db->pdo()->prepare('SELECT EXISTS (SELECT 1 FROM journal_pair_reversals WHERE supplier_id = ? AND reversal_entry_id = ?) AS correction,
                (EXISTS (SELECT 1 FROM journal_entries WHERE supplier_id = ? AND reversed_by = ?)
                 OR EXISTS (SELECT 1 FROM journal_entries WHERE supplier_id = ? AND id = ? AND reversed_by IS NOT NULL)) AS cancelled');
            $stmt->execute([$supplierId, $entryId, $supplierId, $entryId, $supplierId, $entryId]);
            $entry = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($entry['correction']) return new DimensionException('pair_correction_account', CancelledDocumentPair::CORRECTION_ACCOUNT_MESSAGE . '#' . $entryId, 409, previous: $e);
            if ($entry['cancelled']) return new DimensionException('cancelled_document_repost', CancelledDocumentPair::REPOST_ACCOUNT_MESSAGE . '#' . $entryId, 409, previous: $e);
        }
        // Znak # může nést i název účtu nebo dimenze v hlášce.
        return DimensionException::from($e, preg_match('/#' . $entryId . '(?!\d)/', $e->getMessage()) === 1 ? null : $e->getMessage() . ' Zápis: #' . $entryId);
    }

    /**
     * Cílový stav řádku, který se vrací se svým zdrojem, typ po typu ({@see followerGoals()}).
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $source dnešní stav zdroje
     * @param array<string,mixed> $goal cílový stav zdroje
     * @return array<string,mixed>
     */
    private static function followedRow(array $row, array $source, array $goal): array
    {
        $types = [];
        foreach ([$row, $source, $goal] as $state) $types += (array) $state['dimensions'] + (array) $state['splits'];
        foreach (array_keys($types) as $typeId) {
            if (!self::sameType($row, $source, $typeId)) continue;
            foreach (['dimensions', 'splits', 'origins', 'split_origins'] as $part) {
                unset($row[$part][$typeId]);
                if (isset($goal[$part][$typeId])) $row[$part][$typeId] = $goal[$part][$typeId];
            }
        }
        return $row;
    }

    /**
     * Nesou řádky snímku stejnou hodnotu (i rozpad) typu?
     *
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    private static function sameType(array $a, array $b, int $typeId): bool
    {
        return (int) ($a['dimensions'][$typeId] ?? 0) === (int) ($b['dimensions'][$typeId] ?? 0)
            && DimensionAssignmentRepository::sameSplits(array_intersect_key(self::splitMap((array) $a['splits']), [$typeId => true]),
                array_intersect_key(self::splitMap((array) $b['splits']), [$typeId => true]));
    }

    /**
     * Původ hodnot řádku ze snímku z doby před evidencí původu: nezměněná hodnota si ho nechá, jinak ho určí doklad,
     * implikace nebo výchozí hodnota pravidla, které by řádku daly totéž. Co neurčí nic, má původ neznámý;
     * bez dokladu (hromadná úprava řádků v deníku) platí ruční zadání.
     *
     * @param array<string,mixed> $row řádek před vrácením
     * @param array<int,int> $dims
     * @param array<int,array<int,float>> $splits
     * @param array{0:string,1:int}|null $document
     * @return array{0:array<int,array<string,mixed>>, 1:array<int,array<int,array<string,mixed>>>}
     */
    private function restoredOrigins(int $supplierId, array $row, array $dims, array $splits, ?array $document): array
    {
        $origins = $splitOrigins = [];
        $rowDims = self::intMap((array) $row['dimensions']);
        $rowSplits = self::splitMap((array) $row['splits']);
        $line = ['id' => (int) $row['line_id'], 'account_id' => (int) $row['account_id'], 'side' => $row['side'], 'amount' => $row['amount'], 'dimensions' => [], 'dimension_splits' => []];
        if ($document !== null) {
            $own = $this->assignments->documentDimensions($supplierId, $document[0], $document[1], true);
            $ownOrigins = $this->assignments->documentOrigins($supplierId, $document[0], $document[1], true);
            $ownSplits = $this->assignments->documentSplits($supplierId, $document[0], $document[1], true);
            $ownSplitOrigins = $this->assignments->documentSplitOrigins($supplierId, $document[0], $document[1], true);
            foreach ([0 => $own['header']] + $own['items'] as $no => $values) {
                foreach (array_intersect_assoc($values, $dims) as $typeId => $valueId) {
                    $line['dimensions'][$typeId] = $valueId;
                    $line['dimension_origins'][$typeId] ??= ($no === 0 ? $ownOrigins['header'] : $ownOrigins['items'][$no] ?? [])[$typeId] ?? null;
                }
            }
            foreach ($ownSplits as $no => $byType) {
                foreach (array_intersect_key($byType, $splits) as $typeId => $shares) {
                    if (!DimensionAssignmentRepository::sameSplits([$typeId => $shares], [$typeId => $splits[$typeId]])) continue;
                    $line['dimension_splits'][$typeId] = $shares;
                    $line['dimension_split_origins'][$typeId] ??= $ownSplitOrigins[$no][$typeId] ?? null;
                }
            }
            $implications = new DimensionImplicationService($this->db);
            $line = $implications->apply($supplierId, [$line])[0];
            $line = $this->ruleService()->applyDefaults($supplierId, self::DOCUMENTS[$document[0]][1], $document[1], [$line], (string) $row['entry_date'])[0];
            $line = $implications->apply($supplierId, [$line])[0];
        }
        $unknown = ['origin' => 'unknown', 'ref' => null];
        foreach ($dims as $typeId => $valueId) {
            $origin = (($rowDims[$typeId] ?? null) === $valueId ? $row['origins'][$typeId] ?? null : null)
                ?? ((int) ($line['dimensions'][$typeId] ?? 0) === $valueId ? $line['dimension_origins'][$typeId] ?? null : null)
                ?? ($document === null ? null : $unknown);
            if ($origin !== null) $origins[$typeId] = $origin;
        }
        foreach ($splits as $typeId => $shares) {
            $same = static fn (?array $other): bool => $other !== null && DimensionAssignmentRepository::sameSplits([$typeId => $shares], [$typeId => $other]);
            $origin = ($same($rowSplits[$typeId] ?? null) ? $row['split_origins'][$typeId] ?? null : null)
                ?? ($same($line['dimension_splits'][$typeId] ?? null) ? $line['dimension_split_origins'][$typeId] ?? null : null)
                ?? ($document === null ? null : array_fill_keys(array_keys($shares), $unknown));
            if ($origin !== null) $splitOrigins[$typeId] = $origin;
        }
        return [$origins, $splitOrigins];
    }

    /**
     * Hromadná změna dimenzí na řádcích jednoho zápisu deníku (zápis vybraný přímo
     * v Účetním deníku). Mění jen řádky na účtech s některým z prefixů `$accountPrefixes`
     * (prázdné = všechny řádky) a ukládá se toutéž cestou jako úprava dimenzí řádků
     * v deníku ({@see applyEntryLines()}: zámek období, povinné dimenze, účtotvorná
     * dimenze). Zápis v uzavřeném období nebo se zmrazenými dimenzemi se odmítne.
     *
     * @param list<array{type_id:int, mode:string, value_id:?int}> $changes
     * @param list<string> $accountPrefixes
     * @return array{changed:bool, matched:int, before:list<array<string,mixed>>, after:list<array<string,mixed>>, fingerprint_before:string, fingerprint_after:string}
     * @throws DimensionException
     */
    public function bulkPatchEntryLines(int $supplierId, int $entryId, array $changes, array $accountPrefixes, bool $dryRun, ?string $expected = null): array
    {
        $this->requireEnabled($supplierId);
        return $this->atomically(function () use ($supplierId, $entryId, $changes, $accountPrefixes, $expected): array {
            $this->assertBulkEntryMutable($supplierId, $entryId);
            $before = $this->entrySnapshot($supplierId, $entryId);
            if ($expected !== null && self::snapshotFingerprint($before) !== $expected) {
                throw new DimensionException('changed_after_dry_run', 'Dimenze zápisu se od běhu nanečisto změnily.', 409);
            }
            $lines = [];
            $splits = [];
            $matched = 0;
            foreach ($before as $row) {
                if (!self::matchesPrefix((string) ($row['account_code'] ?? ''), $accountPrefixes)) continue;
                $matched++;
                $dims = self::intMap((array) $row['dimensions']);
                $rowSplits = self::splitMap((array) $row['splits']);
                foreach ($changes as $change) {
                    $typeId = (int) $change['type_id'];
                    $empty = !isset($dims[$typeId]) && !isset($rowSplits[$typeId]);
                    if ($change['mode'] === 'set' || ($change['mode'] === 'fill' && $empty)) {
                        $dims[$typeId] = (int) $change['value_id'];
                        unset($rowSplits[$typeId]);
                    } elseif ($change['mode'] === 'clear') {
                        unset($dims[$typeId], $rowSplits[$typeId]);
                    }
                }
                ksort($dims);
                if ($dims != self::intMap((array) $row['dimensions']) || $rowSplits != self::splitMap((array) $row['splits'])) {
                    $lines[(int) $row['line_id']] = $dims;
                    $splits[(int) $row['line_id']] = $rowSplits;
                }
            }
            if ($lines !== []) {
                $this->applyEntryLines($supplierId, $entryId, $lines, $splits, derive: true);
            }
            $after = $this->entrySnapshot($supplierId, $entryId);
            return [
                'changed' => $lines !== [],
                'matched' => $matched,
                'before' => $before,
                'after' => $after,
                'fingerprint_before' => self::snapshotFingerprint($before),
                'fingerprint_after' => self::snapshotFingerprint($after),
            ];
        }, $dryRun);
    }

    /**
     * Vrácení hromadné změny řádků zápisu do snímku `$target`, jen když má zápis pořád
     * stav `$expected`.
     *
     * @param list<array<string,mixed>> $target
     * @return array{changed:bool, before:list<array<string,mixed>>, after:list<array<string,mixed>>, fingerprint_before:string, fingerprint_after:string}
     * @throws DimensionException
     */
    public function bulkRestoreEntryLines(int $supplierId, int $entryId, array $target, string $expected): array
    {
        $this->requireEnabled($supplierId);
        return $this->atomically(function () use ($supplierId, $entryId, $target, $expected): array {
            $this->assertBulkEntryMutable($supplierId, $entryId);
            $before = $this->entrySnapshot($supplierId, $entryId);
            if (self::snapshotFingerprint($before) !== $expected) {
                throw new DimensionException('changed_after_apply', 'Dimenze zápisu se od hromadné změny znovu změnily.', 409);
            }
            // Povinný typ, který převzatému řádku chyběl před akcí, smí po jejím vrácení chybět zase.
            $group = new DocumentPostingGroup($this->db);
            $owner = $group->owner($supplierId, $entryId);
            $takenOver = $owner !== null && array_any($group->sourceEntries($supplierId, $owner['doc_type'], $owner['doc_id']), static fn (array $entry): bool => $entry['taken_over']);
            // Totéž platí pro protizápis a opravný zápis dvojice, i když vznikly v MyÚčtu: živému zápisu dimenzi doplní přeúčtování, jim ne.
            $final = $takenOver || $this->isLinked($supplierId, $entryId);
            $changed = $this->restoreEntryLines($supplierId, [$entryId], $target, $final ? $this->missingInSnapshot($supplierId, $target) : []);
            $after = $this->entrySnapshot($supplierId, $entryId);
            return [
                'changed' => $changed,
                'before' => $before,
                'after' => $after,
                'fingerprint_before' => self::snapshotFingerprint($before),
                'fingerprint_after' => self::snapshotFingerprint($after),
            ];
        });
    }

    /** Je zápis protizápisem jiného nebo opravným zápisem dvojice? (Stornovaný zápis hromadná úprava řádků v deníku odmítá sama.) */
    private function isLinked(int $supplierId, int $entryId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT EXISTS (SELECT 1 FROM journal_entries WHERE supplier_id = ? AND reversed_by = ?)
            OR EXISTS (SELECT 1 FROM journal_pair_reversals WHERE supplier_id = ? AND reversal_entry_id = ?)');
        $stmt->execute([$supplierId, $entryId, $supplierId, $entryId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Otisk snímku dimenzí ({@see documentSnapshot()}, {@see entrySnapshot()}), bez řádků úhrad a jejich opravných zápisů.
     *
     * @param list<array<string,mixed>> $snapshot
     */
    public static function snapshotFingerprint(array $snapshot): string
    {
        $norm = array_map(static fn (array $row): array => [
            $row['kind'], $row['no'], $row['line_id'],
            self::intMap((array) $row['dimensions']),
            array_map(static fn (array $shares): array => array_map(static fn (mixed $v): string => number_format((float) $v, 10, '.', ''), $shares), self::splitMap((array) $row['splits'])),
        ], array_values(array_filter($snapshot, static fn (array $row): bool => empty($row['cascade']))));
        return hash('sha256', json_encode($norm, JSON_THROW_ON_ERROR));
    }

    /**
     * Názvy typů a hodnot pro zobrazení snímků.
     *
     * @param list<int> $valueIds
     * @return array{types:array<int,string>, values:array<int,string>}
     */
    public function labels(int $supplierId, array $valueIds): array
    {
        $types = [];
        foreach ($this->repo->listTypes($supplierId) as $type) {
            $types[(int) $type['id']] = (string) $type['name'];
        }
        $values = [];
        foreach ($this->repo->valuesByIds($supplierId, $valueIds) as $id => $value) {
            $values[(int) $id] = trim(((string) ($value['code'] ?? '')) . ' ' . (string) ($value['name'] ?? ''));
        }
        return ['types' => $types, 'values' => $values];
    }

    /**
     * Hlavička, položky a živé řádky zápisů dokladu s dimenzemi a rozpady, čtené pod
     * zámky probíhající transakce.
     *
     * @return list<array<string,mixed>>
     */
    /**
     * Pořadová čísla položek (`item_no`, od 1 podle order_index a id) pro vybraná id
     * položek dokladu; id jiného dokladu se vynechá.
     *
     * @param list<int> $itemIds
     * @return list<int>
     */
    private function itemNumbers(string $docType, int $docId, array $itemIds): array
    {
        [$table, $parent] = match ($docType) {
            'invoice' => ['invoice_items', 'invoice_id'],
            'purchase_invoice' => ['purchase_invoice_items', 'purchase_invoice_id'],
            default => throw new DimensionException('validation_failed', 'Položky jde vybrat jen u faktur.', 422),
        };
        $stmt = $this->db->pdo()->prepare("SELECT id FROM {$table} WHERE {$parent} = ? ORDER BY order_index, id");
        $stmt->execute([$docId]);
        $wanted = array_flip(array_map('intval', $itemIds));
        $out = [];
        foreach (array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) as $index => $id) {
            if (isset($wanted[$id])) $out[] = $index + 1;
        }
        return $out;
    }

    /** Tvary snímku, ve kterých mohla otisk uložit starší akce ({@see documentSnapshot()}). */
    private const OLDER_SNAPSHOTS = ['live', 'direct'];

    /**
     * Má doklad stav, který uložila provedená hromadná akce? Snímek nese i řádky zápisů, které doklad jen
     * vlastní ve skupině zaúčtování, stornovaného páru ({@see CancelledDocumentPair}) a opravných zápisů
     * dvojic ({@see LinkedEntryDimensions}). Otisk akce provedené dřív, než se do snímku dostaly, je nemá;
     * porovná se se snímkem ve starších tvarech, aby šla akce vrátit. Změnu hlavičky, položek a živých
     * zápisů od akce odhalí stejně jako dřív. Běh nanečisto starší tvar neuznává: ostrý běh by
     * změnil řádky, které náhled neukázal.
     *
     * @param list<array<string,mixed>> $snapshot {@see documentSnapshot()}
     */
    private function snapshotMatches(int $supplierId, string $docType, int $docId, array $snapshot, string $expected): bool
    {
        return self::snapshotFingerprint($snapshot) === $expected
            || array_any(self::OLDER_SNAPSHOTS, fn (string $shape): bool
                => self::snapshotFingerprint($this->documentSnapshot($supplierId, $docType, $docId, $shape)) === $expected);
    }

    /**
     * Stav dokladu pro hromadnou akci: hlavička, položky a řádky všech zápisů, kam se dimenze dokladu promítnou.
     * `$shape` = tvar starších akcí: `live` jen živé zápisy i se skupinou, `direct` jen živé přímé zápisy.
     *
     * @return list<array<string,mixed>>
     */
    private function documentSnapshot(int $supplierId, string $docType, int $docId, string $shape = 'full'): array
    {
        $dims = $this->assignments->documentDimensions($supplierId, $docType, $docId, true);
        $splits = $this->assignments->documentSplits($supplierId, $docType, $docId, true);
        $rows = [self::snapshotRow('header', 0, null, $dims['header'], $splits[0] ?? [])];
        $itemNos = array_unique([...array_keys($dims['items']), ...array_filter(array_keys($splits), static fn (int $no): bool => $no > 0)]);
        sort($itemNos);
        foreach ($itemNos as $no) {
            $rows[] = self::snapshotRow('item', (int) $no, null, $dims['items'][$no] ?? [], $splits[$no] ?? []);
        }
        foreach ($this->postingSources($supplierId, $docType, $docId) as [$sourceType, $sourceId]) {
            // Stornovaný doklad: řádky jeho stornovaného páru, na které uložení dimenze promítne.
            $entryIds = $pair = $shape === 'full' ? $this->cancelledPairEntryIds($supplierId, $docType, $docId, $sourceType) : [];
            if ($pair === []) {
                $entries = (new DocumentPostingGroup($this->db))->sourceEntries($supplierId, $sourceType, $sourceId, liveOnly: true);
                $entryIds = array_keys($shape === 'direct' ? array_filter($entries, static fn (array $e): bool => !$e['owned']) : $entries);
            }
            if ($entryIds === []) {
                continue;
            }
            $stmt = $this->db->pdo()->prepare(
                'SELECT l.id FROM journal_entry_lines l
                  WHERE l.supplier_id = ? AND l.entry_id IN (' . implode(',', array_fill(0, count($entryIds), '?')) . ')
                  ORDER BY l.entry_id, l.line_no, l.id'
            );
            $stmt->execute([$supplierId, ...$entryIds]);
            $lineIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            // Protizápis a opravné zápisy se od vlastních zápisů dokladu odlišují ({@see assertBulkRules()}).
            $own = $pair === [] ? array_flip($lineIds) : [];
            foreach ($this->lineSnapshotRows($supplierId, $shape === 'full' ? $this->withCorrectionLines($supplierId, $lineIds) : $lineIds) as $row) {
                $rows[] = $row + ['linked' => !isset($own[$row['line_id']])];
            }
        }
        // Úhrady a jejich opravné zápisy: uložení je mění taky a vrácení musí obnovit, co nesly. Do otisku nevstupují
        // ({@see snapshotFingerprint()}): společnou úhradu mění i ostatní doklady téže hromadné akce.
        foreach ($shape === 'full' ? $this->cascadeLineSnapshot($supplierId, $docType, $docId) : [] as $lines) {
            foreach ($lines as $row) {
                $rows[] = $row + ['cascade' => true];
            }
        }
        return $rows;
    }

    /**
     * Řádky zápisů a za nimi řádky opravných zápisů jejich dvojic, kam se dimenze dokladu promítnou taky.
     *
     * @param list<int> $lineIds
     * @return list<int>
     */
    private function withCorrectionLines(int $supplierId, array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT DISTINCT entry_id FROM journal_entry_lines WHERE supplier_id = ? AND id IN (' . implode(',', array_fill(0, count($lineIds), '?')) . ')');
        $stmt->execute([$supplierId, ...$lineIds]);
        $corrections = (new LinkedEntryDimensions($this->db))->correctionEntryIds($supplierId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        if ($corrections === []) {
            return $lineIds;
        }
        $stmt = $pdo->prepare('SELECT id FROM journal_entry_lines WHERE supplier_id = ? AND entry_id IN (' . implode(',', array_fill(0, count($corrections), '?')) . ') ORDER BY entry_id, line_no, id');
        $stmt->execute([$supplierId, ...$corrections]);
        return [...$lineIds, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))];
    }

    /** @return list<array<string,mixed>> */
    private function entrySnapshot(int $supplierId, int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ? ORDER BY line_no, id');
        $stmt->execute([$supplierId, $entryId]);
        return $this->lineSnapshotRows($supplierId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * @param list<int> $lineIds
     * @return list<array<string,mixed>>
     */
    private function lineSnapshotRows(int $supplierId, array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($lineIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT l.id, l.entry_id, l.account_id, a.account_code, l.side, l.amount, je.entry_date
               FROM journal_entry_lines l
               JOIN journal_entries je ON je.id = l.entry_id AND je.supplier_id = l.supplier_id
          LEFT JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.id IN ({$marks})"
        );
        $stmt->execute([$supplierId, ...$lineIds]);
        $byId = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $byId[(int) $r['id']] = $r;
        $dims = $this->assignments->lineDimensions($supplierId, $lineIds, true);
        $splits = $this->assignments->lineSplits($supplierId, $lineIds, true);
        // Původ hodnot pro přesné vrácení; do otisku nevstupuje, takže starší otisky platí dál.
        $origins = $this->assignments->lineOrigins($supplierId, $lineIds, true);
        $splitOrigins = $this->assignments->lineSplitOrigins($supplierId, $lineIds, true);
        $rows = [];
        foreach ($lineIds as $lineId) {
            $r = $byId[$lineId] ?? null;
            if ($r === null) continue;
            $rows[] = array_merge(self::snapshotRow('line', null, $lineId, $dims[$lineId] ?? [], $splits[$lineId] ?? []), [
                'entry_id' => (int) $r['entry_id'],
                'account_id' => (int) $r['account_id'],
                'account_code' => $r['account_code'] === null ? null : (string) $r['account_code'],
                'side' => (string) $r['side'],
                'amount' => round((float) $r['amount'], 2),
                'entry_date' => (string) $r['entry_date'],
                'origins' => $origins[$lineId] ?? [],
                'split_origins' => $splitOrigins[$lineId] ?? [],
            ]);
        }
        return $rows;
    }

    /**
     * @param array<int,int> $dims
     * @param array<int,array<int,float>> $splits
     * @return array<string,mixed>
     */
    private static function snapshotRow(string $kind, ?int $no, ?int $lineId, array $dims, array $splits): array
    {
        ksort($dims);
        ksort($splits);
        return [
            'kind' => $kind, 'no' => $no, 'line_id' => $lineId, 'account_code' => null, 'side' => null, 'amount' => null,
            'dimensions' => $dims, 'splits' => $splits,
        ];
    }

    /**
     * Mapa typ => hodnota ze snímku (i po průchodu JSON).
     *
     * @param array<int|string,mixed> $raw
     * @return array<int,int>
     */
    private static function intMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $typeId => $valueId) $out[(int) $typeId] = (int) $valueId;
        ksort($out);
        return $out;
    }

    /**
     * Rozpad typ => hodnota => podíl ze snímku (i po průchodu JSON).
     *
     * @param array<int|string,mixed> $raw
     * @return array<int,array<int,float>>
     */
    private static function splitMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $typeId => $shares) {
            $byValue = [];
            foreach ((array) $shares as $valueId => $share) $byValue[(int) $valueId] = round((float) $share, 10);
            if ($byValue === []) continue;
            ksort($byValue);
            $out[(int) $typeId] = $byValue;
        }
        ksort($out);
        return $out;
    }

    /** @param list<string> $prefixes */
    private static function matchesPrefix(string $code, array $prefixes): bool
    {
        if ($prefixes === []) return true;
        foreach ($prefixes as $prefix) {
            if (str_starts_with($code, $prefix)) return true;
        }
        return false;
    }

    /**
     * Hromadná změna nesmí do uzavřeného období ani do období se zmrazenými dimenzemi
     * (uzavřené knihy). Zamyká zápisy zdrojů do konce transakce.
     *
     * @param list<array{0:?string, 1:int}> $sources
     */
    private function assertBulkMutable(int $supplierId, array $sources): void
    {
        $sources = array_values(array_filter($sources, static fn (array $s): bool => $s[0] !== null));
        foreach ((new DimensionPeriodGuard($this->db))->lockSources($supplierId, $sources) as $entry) {
            if ($entry['reversed_by'] === null && $entry['posted_at'] !== null) {
                self::assertBulkEntryState($entry);
            }
        }
    }

    private function assertBulkEntryMutable(int $supplierId, int $entryId): void
    {
        $entries = (new DimensionPeriodGuard($this->db))->lockEntries($supplierId, [$entryId]);
        if (!isset($entries[$entryId])) {
            throw new DimensionException('not_found', 'Účetní zápis nenalezen.', 404);
        }
        if ($entries[$entryId]['reversed_by'] !== null) {
            throw new DimensionException('entry_reversed', 'Stornovaný zápis se hromadně nemění.', 409);
        }
        self::assertBulkEntryState($entries[$entryId]);
    }

    /** @param array<string,mixed> $entry */
    private static function assertBulkEntryState(array $entry): void
    {
        if (\MyInvoice\Service\Accounting\AccountingPeriodStatus::isClosed((string) $entry['period_status'])) {
            throw new DimensionException('period_not_open', 'Zápis leží v uzavřeném účetním období. Zápis: #' . $entry['id'], 409);
        }
        if (!empty($entry['dimensions_frozen'])) {
            throw new DimensionException('dimensions_frozen', 'Dimenze období jsou zmrazené uzavřením knih. Zápis: #' . $entry['id'], 409);
        }
    }

    /**
     * Pravidla povinných dimenzí ({@see DimensionRuleService::check()}) nad řádky zápisů,
     * kterým hromadná změna dimenze změnila. Řádky, které změna nezasáhla, se neposuzují:
     * starší porušení jinde nesmí zablokovat opravu.
     *
     * @param list<array<string,mixed>> $before
     * @param list<array<string,mixed>> $after
     * @param array<int,array<int,true>> $keptEmpty řádek => typy, které řádku chyběly už před změnou a smějí chybět dál
     * @param list<int>|null $types typy, které mění akce: navazující řádek, na kterém se žádný z nich
     *        nezměnil, jen dorovnal starší stav a také se neposuzuje (null = posoudit všechny změněné)
     */
    private function assertBulkRules(int $supplierId, ?string $sourceType, array $before, array $after, array $keptEmpty = [], bool $assigned = false, ?array $types = null): void
    {
        if ($sourceType === null) {
            return;
        }
        $previous = [];
        foreach ($before as $row) {
            if ($row['kind'] === 'line') $previous[(int) $row['line_id']] = $row;
        }
        $dates = $byEntry = $prevByEntry = [];
        foreach ($after as $row) {
            if ($row['kind'] !== 'line' || !empty($row['cascade'])) continue;
            $old = $previous[(int) $row['line_id']] ?? null;
            if ($old !== null && self::intMap((array) $old['dimensions']) == self::intMap((array) $row['dimensions'])
                && self::splitMap((array) $old['splits']) == self::splitMap((array) $row['splits'])) {
                continue;
            }
            $values = static fn (array $r): array => $types === null ? []
                : [array_intersect_key(self::intMap((array) $r['dimensions']), array_flip($types)), array_intersect_key(self::splitMap((array) $r['splits']), array_flip($types))];
            if ($types !== null && $old !== null && !empty($row['linked']) && $values($old) == $values($row)) {
                continue;
            }
            $line = static fn (array $r): array => [
                'id' => (int) $r['line_id'], 'account_id' => (int) $r['account_id'], 'side' => (string) $r['side'],
                'amount' => (float) $r['amount'], 'dimensions' => self::intMap((array) $r['dimensions']),
                'dimension_splits' => self::splitMap((array) $r['splits']),
            ];
            // Po zápisech, ať odmítnutí řekne, kterého se týká.
            $dates[(int) $row['entry_id']] = (string) $row['entry_date'];
            $byEntry[(int) $row['entry_id']][] = $line($row);
            // `$assigned`: hodnoty už posoudilo jejich přiřazení na řádek, tady se hlídají jen povinné typy.
            if ($assigned || $old !== null) $prevByEntry[(int) $row['entry_id']][] = $line($assigned ? $row : $old);
        }
        foreach ($byEntry as $entryId => $lines) {
            try {
                $this->ruleService()->check($supplierId, $sourceType, $lines, $dates[$entryId], $prevByEntry[$entryId] ?? [], $keptEmpty);
            } catch (PostingException $e) {
                throw DimensionException::from($e, $e->getMessage() . (str_contains($e->getMessage(), '#') ? '' : ' Zápis: #' . $entryId));
            }
        }
    }

    /**
     * Řádky živých zápisů, které uložení dimenzí dokladu přerazítkuje mimo jeho vlastní
     * zápis ({@see cascadeSources()}: bankovní a pokladní úhrady, zápočty, karty majetku),
     * podle zdroje zápisu. Hromadná změna je ověřuje stejnými pravidly povinných dimenzí
     * jako řádky dokladu: uložení dimenzí jednoho dokladu je přerazítkuje taky.
     *
     * @return array<string,list<array<string,mixed>>> zdroj zápisu => řádky
     */
    private function cascadeLineSnapshot(int $supplierId, string $docType, int $docId): array
    {
        $bySource = [];
        foreach ($this->cascadeSources($supplierId, $docType, $docId) as [$source, $sourceId]) {
            $bySource[(string) $source][] = (int) $sourceId;
        }
        $out = [];
        foreach ($bySource as $source => $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT l.id FROM journal_entries je
                   JOIN journal_entry_lines l ON l.entry_id = je.id AND l.supplier_id = je.supplier_id
                  WHERE je.supplier_id = ? AND je.source_type = ? AND je.source_id IN ({$marks})
                    AND je.reversed_by IS NULL AND je.posted_at IS NOT NULL
                  ORDER BY je.id, l.line_no, l.id"
            );
            $stmt->execute([$supplierId, $source, ...$ids]);
            $lineIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $own = array_flip($lineIds);
            foreach ($this->lineSnapshotRows($supplierId, $this->withCorrectionLines($supplierId, $lineIds)) as $row) {
                $out[$source][] = $row + ['linked' => !isset($own[$row['line_id']])];
            }
        }
        return $out;
    }

    /**
     * @param array<string,list<array<string,mixed>>> $before {@see cascadeLineSnapshot()} před uložením
     * @param list<int>|null $types viz {@see assertBulkRules()}; null = vrácení akce
     * @param array<int,array<int,true>> $keptEmpty viz {@see assertBulkRules()}
     * @param list<int> $restoredEntries zápisy vrácené ze snímku, zkontrolovalo je už jejich vrácení ({@see restoreEntryLines()})
     */
    private function assertBulkCascadeRules(int $supplierId, string $docType, int $docId, array $before, ?array $types = null, array $keptEmpty = [], array $restoredEntries = []): void
    {
        foreach ($this->cascadeLineSnapshot($supplierId, $docType, $docId) as $source => $after) {
            $after = array_values(array_filter($after, static fn (array $row): bool => !in_array($row['entry_id'], $restoredEntries, true)));
            $this->assertBulkRules($supplierId, $source, $before[$source] ?? [], $after, $keptEmpty, $types === null, $types);
        }
    }

    /** @return array<int,array<int,int>> řádek => typ => hodnota */
    public function entryLineDimensions(int $supplierId, int $entryId): array
    {
        return $this->assignments->entryLineDimensions($supplierId, $entryId);
    }

    private static function documentAssignmentLines(array $header, array $items, array $splits, array $itemNos = []): array
    {
        $out = [['line_no' => 0, 'dimensions' => $header, 'dimension_splits' => $splits[0] ?? []]];
        foreach (array_unique([...array_keys($items), ...array_keys($splits), ...$itemNos]) as $itemNo) {
            if ((int) $itemNo === 0) {
                continue;
            }
            $dimensions = $header;
            $shares = $splits[0] ?? [];
            foreach ($items[$itemNo] ?? [] as $typeId => $valueId) {
                $dimensions[$typeId] = $valueId;
                unset($shares[$typeId]);
            }
            foreach ($splits[$itemNo] ?? [] as $typeId => $values) {
                $shares[$typeId] = $values;
                unset($dimensions[$typeId]);
            }
            $out[] = ['line_no' => (int) $itemNo, 'dimensions' => $dimensions, 'dimension_splits' => $shares];
        }
        return $out;
    }

    /**
     * Ruční změna dimenzí řádků zápisu před uzavřením účetních knih.
     *
     * `$splits` = id řádku => typ => seznam `{value_id, share}` (rozpad řádku mezi víc
     * hodnot typu); null = rozpady ponechat. Typ s rozpadem jedinou hodnotu nemá
     * a naopak: jediná hodnota zvolená teď rozpad téhož typu zruší. Povinnou dimenzi
     * pravidla s vynucením `error` z řádku odebrat nejde (DimensionRuleService).
     *
     * @param array<int|string,mixed> $lines id řádku => mapa typ => hodnota
     * @param array<int|string,mixed>|null $splits
     * @return int počet změněných řádků
     */
    public function saveEntryLines(int $supplierId, int $entryId, array $lines, ?array $splits = null): int
    {
        $this->requireEnabled($supplierId);
        return (new DimensionPeriodGuard($this->db))->transaction(
            fn (): int => $this->applyEntryLines($supplierId, $entryId, $lines, $splits, derive: true),
        );
    }

    /**
     * Hromadné doplnění systémového členění řádků jednoho zápisu s doloženým původem
     * ({@see \MyInvoice\Service\Tax\Nonprofit\NonprofitSourceClassificationService}). Jde stejnou
     * cestou jako ruční úprava zápisu (zámky období, zmrazení uzávěrkou, povinné dimenze,
     * účtotvorná dimenze, moduly vlastnící řádky), jen s původem z rozhodnutí. Hodnota, kterou
     * řádek už nese s neznámým původem, se nepřepisuje: rozhodnutí jí jen doloží původ.
     *
     * Přiřazení s `shares` (hodnota => podíl) místo `value_id` zapíše rozpad typu (činnost odvozená
     * z rozpadu střediska); řádek, který typ už nese, ho nemění.
     *
     * @param array<int,array<int,array{value_id?:int, shares?:array<int,float>, origin:string, ref:?string}>> $assignments řádek => typ => hodnota (nebo rozpad) s původem
     * @return array{changed:int, documented:int}
     */
    public function classifyEntryLines(int $supplierId, int $entryId, array $assignments): array
    {
        $this->requireEnabled($supplierId);
        return (new DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $entryId, $assignments): array {
            $guard = new DimensionPeriodGuard($this->db);
            $entries = $guard->lockEntries($supplierId, [$entryId]);
            if (!isset($entries[$entryId])) {
                throw new DimensionException('not_found', 'Účetní zápis nenalezen.', 404);
            }
            $guard->assertMutable($entries[$entryId]);
            $current = $this->assignments->entryLineDimensions($supplierId, $entryId, true);
            $currentSplits = $this->assignments->entryLineSplits($supplierId, $entryId, true);
            $origins = $this->assignments->entryLineOrigins($supplierId, $entryId, true);
            $lines = $lineOrigins = $documented = $splits = $splitOrigins = [];
            foreach ($assignments as $lineId => $byType) {
                foreach ($byType as $typeId => $assignment) {
                    $origin = DimensionAssignmentOrigin::normalize(['origin' => $assignment['origin'], 'ref' => $assignment['ref']]);
                    if (isset($assignment['shares'])) {
                        if (isset($current[$lineId][$typeId]) || isset($currentSplits[$lineId][$typeId])) {
                            continue;
                        }
                        $splits[$lineId] ??= self::splitsForApi($currentSplits[$lineId] ?? []);
                        foreach ($assignment['shares'] as $valueId => $share) {
                            $splits[$lineId][(int) $typeId][] = ['value_id' => (int) $valueId, 'share' => (float) $share];
                            $splitOrigins[$lineId][(int) $typeId][(int) $valueId] = $origin;
                        }
                        continue;
                    }
                    $valueId = (int) $assignment['value_id'];
                    if (($current[$lineId][$typeId] ?? null) === $valueId) {
                        if (($origins[$lineId][$typeId]['origin'] ?? 'unknown') === 'unknown') $documented[$lineId][$typeId] = ['value_id' => $valueId] + $origin;
                        continue;
                    }
                    $lines[$lineId] ??= $current[$lineId] ?? [];
                    $lines[$lineId][$typeId] = $valueId;
                    $lineOrigins[$lineId][$typeId] = $origin;
                }
            }
            foreach (array_keys($splits) as $lineId) {
                $lines[$lineId] ??= $current[$lineId] ?? [];
            }
            $changed = $lines === [] ? 0 : $this->applyEntryLines($supplierId, $entryId, $lines, $splits === [] ? null : $splits, $lineOrigins, $splitOrigins);
            $count = 0;
            foreach ($documented as $lineId => $byType) {
                if (!array_key_exists($lineId, $current)) {
                    throw new DimensionException('invalid_line', 'Řádek #' . $lineId . ' do zápisu nepatří.', 400);
                }
                $count += $this->assignments->documentLineOrigins($supplierId, (int) $lineId, $byType);
            }
            return ['changed' => $changed, 'documented' => $count];
        });
    }

    /**
     * @param array<int,array<int,array{origin:string, ref:?string}>> $origins řádek => typ => původ nově přiřazené hodnoty (jinak ruční volba v zápisu)
     * @param array<int,array<int,array<int,array{origin:string, ref:?string}>>> $splitOrigins řádek => typ => hodnota => původ nového podílu rozpadu
     * @param bool $derive upraveným řádkům bez Činnosti ji doplní implikace ({@see DimensionImplicationService})
     * @param list<int> $allowIds hodnoty, které smí řádek dostat, i když jsou mezitím neaktivní (vrácení akce)
     */
    private function applyEntryLines(int $supplierId, int $entryId, array $lines, ?array $splits, array $origins = [], array $splitOrigins = [], bool $derive = false, bool $restore = false, array $allowEmpty = []): int
    {
        (new SystemDimensionWritePolicy($this->db))->lockContext($supplierId);
        (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->lockClaims($supplierId);
        (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->acquire($supplierId);
        $guard = new DimensionPeriodGuard($this->db);
        $entries = $guard->lockEntries($supplierId, [$entryId]);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT l.id, l.account_id, l.side, l.amount, l.cost_center, je.source_type, je.entry_date
               FROM journal_entry_lines l
               JOIN journal_entries je ON je.id = l.entry_id AND je.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.entry_id = ?
              ORDER BY l.line_no, l.id FOR UPDATE'
        );
        $stmt->execute([$supplierId, $entryId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        if ($rows === []) {
            throw new DimensionException('not_found', 'Účetní zápis nenalezen.', 404);
        }
        $current = $this->assignments->entryLineDimensions($supplierId, $entryId, true);
        $currentSplits = $this->assignments->entryLineSplits($supplierId, $entryId, true);
        // Vracené řádky hodnoty nesly už před akcí, takže smějí dostat i hodnotu, která se mezitím uzavřela.
        $allowIds = [];
        foreach ($restore ? $lines : [] as $dims) array_push($allowIds, ...array_values($dims));
        foreach ($restore ? $splits ?? [] : [] as $byType) foreach ($byType as $shares) array_push($allowIds, ...array_keys($shares));
        $newDims = $current;
        $newSplits = $currentSplits;
        foreach ($lines as $lineId => $dims) {
            $lineId = (int) $lineId;
            if (!isset($rows[$lineId]) || !is_array($dims)) {
                throw new DimensionException('invalid_line', 'Řádek #' . $lineId . ' do zápisu nepatří.', 400);
            }
            $newDims[$lineId] = $this->normalize($supplierId, $dims, [...array_values($current[$lineId] ?? []), ...$allowIds]);
            if ($splits === null && isset($newSplits[$lineId])) {
                $newSplits[$lineId] = array_diff_key($newSplits[$lineId], $newDims[$lineId]);
            }
        }
        foreach ($splits ?? [] as $lineId => $byType) {
            $lineId = (int) $lineId;
            if (!isset($rows[$lineId]) || !is_array($byType)) {
                throw new DimensionException('invalid_line', 'Řádek #' . $lineId . ' do zápisu nepatří.', 400);
            }
            $currentIds = $allowIds;
            foreach ($currentSplits[$lineId] ?? [] as $shares) {
                array_push($currentIds, ...array_keys($shares));
            }
            $newSplits[$lineId] = $this->normalizeSplits($supplierId, $byType, $currentIds);
            $newDims[$lineId] = array_diff_key($newDims[$lineId] ?? [], $newSplits[$lineId]);
        }
        if ($derive) {
            $requested = array_values(array_unique(array_map('intval', [...array_keys($lines), ...array_keys($splits ?? [])])));
            $derived = (new DimensionImplicationService($this->db))->apply($supplierId, array_map(static fn (int $id): array => [
                'id' => $id,
                'account_id' => (int) $rows[$id]['account_id'],
                'cost_center' => $rows[$id]['cost_center'],
                'dimensions' => $newDims[$id] ?? [],
                'dimension_splits' => $newSplits[$id] ?? [],
            ], array_values(array_filter($requested, static fn (int $id): bool => isset($rows[$id])))));
            foreach ($derived as $line) {
                $id = (int) $line['id'];
                foreach ($line['dimension_origins'] ?? [] as $typeId => $origin) {
                    $newDims[$id][$typeId] = (int) $line['dimensions'][$typeId];
                    ksort($newDims[$id]);
                    $origins[$id][$typeId] = $origin;
                }
                foreach ($line['dimension_split_origins'] ?? [] as $typeId => $byValue) {
                    $newSplits[$id][$typeId] = $line['dimension_splits'][$typeId];
                    ksort($newSplits[$id]);
                    $splitOrigins[$id][$typeId] = $byValue;
                    $splits ??= [];
                }
            }
        }

        // Kontrolují se jen upravované řádky — starší řádek bez povinné dimenze
        // (převzatá historie) nesmí zablokovat opravu jiného řádku téhož zápisu.
        $first = reset($rows);
        $touched = array_filter($rows, static function (array $r) use ($current, $newDims, $currentSplits, $newSplits): bool {
            $id = (int) $r['id'];
            $before = $current[$id] ?? [];
            $after = $newDims[$id] ?? [];
            ksort($before);
            ksort($after);
            return $before !== $after
                || !DimensionAssignmentRepository::sameSplits($currentSplits[$id] ?? [], $newSplits[$id] ?? []);
        });
        if ($touched !== []) {
            $guard->assertMutable($entries[$entryId]);
        }
        $previousLines = array_map(static fn (array $row): array => $row + [
            'dimensions' => $current[(int) $row['id']] ?? [],
            'dimension_splits' => $currentSplits[(int) $row['id']] ?? [],
        ], array_values($rows));
        $prospective = array_map(static fn (array $row): array => $row + [
            'dimensions' => $newDims[(int) $row['id']] ?? [],
            'dimension_splits' => $newSplits[(int) $row['id']] ?? [],
        ], array_values($rows));
        if ($restore) $previousLines = $prospective;
        if ($touched !== []) {
            try {
                (new \MyInvoice\Service\Property\Charges\Issuance\IssuanceUseGuard($this->db))->assertPostingLinesMutable($supplierId, array_map('intval', array_keys($touched)));
                (new \MyInvoice\Service\Property\Payments\Workflow\PaymentMutationContext($this->db))->assertLinesMutable($supplierId, array_map('intval', array_keys($touched)));
                (new JointAllocationUseGuard($this->db))->assertLinesMutable($supplierId, array_map('intval', array_keys($touched)));
                (new SystemDimensionWritePolicy($this->db))->assertJournal(
                    $entries[$entryId] + ['supplier_id' => $supplierId], $prospective, $previousLines, $allowEmpty,
                );
            } catch (PostingException|JointAllocationException $e) {
                throw DimensionException::from($e);
            }
        }
        $this->ruleService()->assertLines(
            $supplierId,
            (string) $first['source_type'],
            array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'account_id' => (int) $r['account_id'],
                'side' => (string) $r['side'],
                'amount' => (float) $r['amount'],
                'dimensions' => $newDims[(int) $r['id']] ?? [],
                'dimension_splits' => $newSplits[(int) $r['id']] ?? [],
            ], array_values($touched)),
            (string) $first['entry_date'],
            $previousLines,
            $allowEmpty,
        );

        // Účtotvorná dimenze: nová hodnota nesmí tiše přesunout řádek na jinou analytiku.
        if ($touched !== []) {
            $projected = (new DimensionAccountRouter($this->db))->projectForEntry(
                $supplierId,
                (string) $first['entry_date'],
                array_map(static fn (array $r): array => [
                    'id' => (int) $r['id'],
                    'account_id' => (int) $r['account_id'],
                    'side' => (string) $r['side'],
                    'amount' => (float) $r['amount'],
                    'dimensions' => $newDims[(int) $r['id']] ?? [],
                    'dimension_splits' => $newSplits[(int) $r['id']] ?? [],
                ], array_values($rows)),
                $this->posting->singleAnalyticRedirects($supplierId),
                array_map(static fn (array $r): array => [
                    'dimensions' => $current[(int) $r['id']] ?? [],
                    'dimension_splits' => $currentSplits[(int) $r['id']] ?? [],
                ], $rows),
            );
            if (array_intersect($projected['conflicts'], array_map('intval', array_keys($touched))) !== []) {
                throw new DimensionException('account_change_needs_repost', self::ACCOUNT_CHANGE_MESSAGE, 409);
            }
        }

        $changed = 0;
        foreach (array_keys($touched) as $lineId) {
            $dimsChanged = isset($newDims[$lineId])
                && $this->assignments->replaceLineDimensions($supplierId, $lineId, $newDims[$lineId],
                    ($origins[$lineId] ?? []) + self::explicitOrigins($newDims[$lineId], 'journal:' . $entryId . ':' . $lineId));
            $splitsChanged = ($splits !== null || isset($currentSplits[$lineId]))
                && $this->assignments->replaceLineSplits($supplierId, $lineId, $newSplits[$lineId] ?? [],
                    array_replace(
                        array_map(static fn (array $values): array => self::explicitOrigins($values, 'journal:' . $entryId . ':' . $lineId), $newSplits[$lineId] ?? []),
                        $splitOrigins[$lineId] ?? [],
                    ));
            if ($dimsChanged || $splitsChanged) {
                $changed++;
            }
        }
        return $changed;
    }

    /** @return array<int,array<int,list<array{value_id:int, share:float}>>> řádek => typ => rozpad */
    public function entryLineSplits(int $supplierId, int $entryId): array
    {
        return array_map([self::class, 'splitsForApi'], $this->assignments->entryLineSplits($supplierId, $entryId));
    }

    /**
     * @param list<int> $lineIds
     * @return array<int,array<int,list<array{value_id:int, share:float}>>> řádek => typ => rozpad
     */
    public function lineSplits(int $supplierId, array $lineIds): array
    {
        return array_map([self::class, 'splitsForApi'], $this->assignments->lineSplits($supplierId, $lineIds));
    }

    private function ruleService(): DimensionRuleService
    {
        return new DimensionRuleService($this->db);
    }

    // ── výchozí dimenze klienta a zakázky ─────────────────────────────────────

    /**
     * @param 'client'|'project'|'product'|'product_category'|'bank_account' $entity
     * @return array<int,int> typ => hodnota
     */
    public function entityDefaults(int $supplierId, string $entity, int $entityId): array
    {
        $this->requireEntity($supplierId, $entity, $entityId);
        return $this->defaults->forEntity($supplierId, $entity, $entityId);
    }

    /**
     * Uloží výchozí dimenze klienta, zakázky, produktu, kategorie nebo bankovního účtu. Zaúčtované doklady se nemění —
     * výchozí hodnoty se uplatní až u dokladů, které se budou účtovat.
     *
     * @param 'client'|'project'|'product'|'product_category'|'bank_account' $entity
     * @param array<int|string,mixed> $raw typ => hodnota
     * @return array<int,int>
     */
    public function saveEntityDefaults(int $supplierId, string $entity, int $entityId, array $raw): array
    {
        $this->requireEnabled($supplierId);
        $this->requireEntity($supplierId, $entity, $entityId);
        $current = $this->defaults->forEntity($supplierId, $entity, $entityId);
        $norm = $this->normalize($supplierId, $raw, array_values($current));
        $this->defaults->replace($supplierId, $entity, $entityId, $norm);
        return $norm;
    }

    /**
     * Předvyplnění hlavičky dokladu v editoru: zakázka > klient, u platby dimenze
     * placeného dokladu. Klient/zakázka cizí firmy nic nevrátí (predikát firmy).
     *
     * `$vendorHistory` (přijatý doklad, F5) doplní typy, které zbyly prázdné, hodnotami
     * z posledního dokladu téhož dodavatele (`$clientId`) — zdroj `history` je jen návrh
     * a má nejnižší přednost. `$excludePurchaseInvoiceId` = doklad, který se právě
     * kontroluje (sám sobě návrhem není).
     *
     * @return array{header:array<int,int>, sources:array<int,string>}
     */
    public function prefill(int $supplierId, ?int $clientId, ?int $projectId, ?string $linkedDocType = null, ?int $linkedDocId = null, bool $vendorHistory = false, ?int $excludePurchaseInvoiceId = null): array
    {
        if (!$this->repo->enabled($supplierId)) {
            return ['header' => [], 'sources' => []];
        }
        $result = $this->defaultsResolver->resolve($supplierId, $clientId, $projectId);
        if ($linkedDocType !== null && $linkedDocId !== null && $linkedDocId > 0
            && in_array($linkedDocType, ['invoice', 'purchase_invoice'], true)) {
            foreach ($this->defaultsResolver->effectiveHeader($supplierId, $linkedDocType, $linkedDocId) as $typeId => $valueId) {
                if (!isset($result['header'][$typeId])) {
                    $result['header'][$typeId] = $valueId;
                    $result['sources'][$typeId] = 'document';
                }
            }
            ksort($result['header']);
            ksort($result['sources']);
        }
        if ($vendorHistory && $clientId !== null) {
            $history = (new VendorDimensionHistory($this->db))->lastHeader($supplierId, $clientId, $excludePurchaseInvoiceId);
            foreach ($history as $typeId => $valueId) {
                if (!isset($result['header'][$typeId])) {
                    $result['header'][$typeId] = $valueId;
                    $result['sources'][$typeId] = 'history';
                }
            }
            ksort($result['header']);
            ksort($result['sources']);
        }
        return $result;
    }

    /**
     * Předvyplnění dimenzí položky z produktu (produkt > kategorie). Totéž doplní
     * zaúčtování položce, která vlastní hodnotu typu nemá ({@see DimensionStamper}).
     *
     * @return array{header:array<int,int>, sources:array<int,string>}
     */
    public function productPrefill(int $supplierId, int $productId): array
    {
        if (!$this->repo->enabled($supplierId)) {
            return ['header' => [], 'sources' => []];
        }
        return $this->defaultsResolver->forProducts($supplierId, [$productId])[$productId] ?? ['header' => [], 'sources' => []];
    }

    /**
     * Filtr sestav na hodnotu dimenze včetně podřízených hodnot.
     */
    public function filter(int $supplierId, int $valueId, bool $withDescendants = true): DimensionFilter
    {
        return $this->valueFilters($supplierId, [$valueId], $withDescendants)[$valueId] ?? throw self::valueNotFound();
    }

    /**
     * Filtr sestav na víc hodnot: hodnoty stejného typu se sčítají (stačí kterákoli),
     * různé typy musí platit zároveň ({@see DimensionFilter::all()}).
     *
     * @param non-empty-list<int> $valueIds
     */
    public function filters(int $supplierId, array $valueIds, bool $withDescendants = true): DimensionFilter
    {
        return $this->filtersFor($supplierId, [$valueIds], $withDescendants)[0] ?? throw self::valueNotFound();
    }

    /**
     * Více filtrů {@see filters()} najednou se stálým počtem dotazů. Sada s hodnotou, kterou firma nevidí
     * (smazaná, nebo hodnota skupiny, ze které firma odešla), je null a ostatní sady neovlivní.
     *
     * @template K of array-key
     * @param array<K,non-empty-list<int>> $sets
     * @return array<K,?DimensionFilter>
     */
    public function filtersFor(int $supplierId, array $sets, bool $withDescendants = true): array
    {
        $types = [];
        $known = $sets === [] ? [] : $this->valueFilters($supplierId, array_merge(...array_values($sets)), $withDescendants, $types);
        $out = [];
        foreach ($sets as $key => $valueIds) {
            $byType = [];
            foreach (array_unique($valueIds) as $valueId) {
                if (!isset($known[$valueId])) {
                    $out[$key] = null;
                    continue 2;
                }
                $byType[$known[$valueId]->typeId][] = $known[$valueId];
            }
            $out[$key] = self::combine($byType, $types);
        }
        return $out;
    }

    /**
     * @param list<int> $valueIds
     * @param array<int,array<string,mixed>> $types typy firmy podle id (výstup)
     * @return array<int,DimensionFilter> hodnota => její filtr; nedostupné hodnoty chybí
     */
    private function valueFilters(int $supplierId, array $valueIds, bool $withDescendants, array &$types = []): array
    {
        $values = $this->repo->valuesByIds($supplierId, $valueIds);
        if ($values === []) {
            return [];
        }
        $types = array_column($this->repo->listTypes($supplierId), null, 'id');
        $branches = $withDescendants ? $this->repo->branches(array_column($values, 'type_id', 'id'))
            : array_map(static fn (array $value): array => [$value['id']], $values);
        $codes = $this->repo->costCenterCodes($supplierId, array_merge(...array_values($branches)));
        $out = [];
        foreach ($values as $id => $value) {
            $type = $types[$value['type_id']] ?? null;
            $out[$id] = new DimensionFilter(
                $value['type_id'],
                $id,
                $branches[$id],
                array_values(array_intersect_key($codes, array_flip($branches[$id]))),
                trim(($type !== null ? $type['name'] . ': ' : '') . DimensionValueLabel::full($value))
                    . ($withDescendants && count($branches[$id]) > 1 ? ' (vč. podřízených)' : ''),
            );
        }
        return $out;
    }

    /**
     * @param array<int,non-empty-list<DimensionFilter>> $byType
     * @param array<int,array<string,mixed>> $types
     */
    private static function combine(array $byType, array $types): DimensionFilter
    {
        $criteria = [];
        foreach ($byType as $filters) {
            $first = $filters[0];
            if (count($filters) === 1) {
                $criteria[] = $first;
                continue;
            }
            $type = $types[$first->typeId] ?? null;
            $prefix = $type !== null ? $type['name'] . ': ' : '';
            $criteria[] = new DimensionFilter(
                $first->typeId,
                $first->valueId,
                array_values(array_unique(array_merge(...array_map(static fn (DimensionFilter $f): array => $f->valueIds, $filters)))),
                array_values(array_unique(array_merge(...array_map(static fn (DimensionFilter $f): array => $f->costCenterCodes, $filters)))),
                $prefix . implode(', ', array_map(
                    static fn (DimensionFilter $f): string => $prefix !== '' && str_starts_with((string) $f->label, $prefix) ? substr((string) $f->label, strlen($prefix)) : (string) $f->label,
                    $filters,
                )),
            );
        }
        if (count($criteria) > DimensionFilter::MAX_TYPES) {
            throw new DimensionException('dimension_value_invalid', 'Filtr může kombinovat nejvýše ' . DimensionFilter::MAX_TYPES . ' typy dimenzí.');
        }
        return DimensionFilter::all($criteria);
    }

    // ── skupina firem ────────────────────────────────────────────────────────

    /**
     * @param list<int> $accessibleSupplierIds firmy, do kterých má uživatel přístup
     * @return array<string,mixed>
     */
    public function groupInfo(int $supplierId, array $accessibleSupplierIds): array
    {
        $groupId = $this->repo->groupIdOf($supplierId);
        $group = $groupId !== null ? $this->repo->findGroup($groupId) : null;
        return [
            'group' => $group === null ? null : $group + ['members' => $this->repo->groupMembers($groupId)],
            'candidates' => array_values(array_filter(
                $this->repo->groupsOfSuppliers($accessibleSupplierIds),
                static fn (array $g): bool => $g['id'] !== $groupId,
            )),
        ];
    }

    public function createGroup(int $supplierId, string $name): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 190) {
            throw new DimensionException('validation_failed', 'Název skupiny musí mít 1–190 znaků.');
        }
        if ($this->repo->groupIdOf($supplierId) !== null) {
            throw new DimensionException('already_in_group', 'Firma už do skupiny patří.', 409);
        }
        $id = $this->repo->createGroup($name);
        $this->repo->setSupplierGroup($supplierId, $id);
        return $id;
    }

    /**
     * Připojí firmu k existující skupině. Smí jen ten, kdo má přístup aspoň k jedné
     * firmě té skupiny — jinak by se cizí firma připojila ke globálním dimenzím
     * skupiny, kterou nevidí.
     *
     * @param list<int> $accessibleSupplierIds
     */
    public function joinGroup(int $supplierId, int $groupId, array $accessibleSupplierIds, bool $superadmin): void
    {
        if ($this->repo->findGroup($groupId) === null) {
            throw new DimensionException('not_found', 'Skupina nenalezena.', 404);
        }
        $members = array_column($this->repo->groupMembers($groupId), 'id');
        if (!$superadmin && array_intersect($members, $accessibleSupplierIds) === []) {
            throw new DimensionException('not_found', 'Skupina nenalezena.', 404);
        }
        $this->repo->setSupplierGroup($supplierId, $groupId);
    }

    public function leaveGroup(int $supplierId): void
    {
        $this->repo->setSupplierGroup($supplierId, null);
    }

    public function renameGroup(int $supplierId, string $name): void
    {
        $groupId = $this->repo->groupIdOf($supplierId);
        $name = trim($name);
        if ($groupId === null) {
            throw new DimensionException('no_supplier_group', 'Firma nepatří do skupiny firem.', 409);
        }
        if ($name === '' || mb_strlen($name) > 190) {
            throw new DimensionException('validation_failed', 'Název skupiny musí mít 1–190 znaků.');
        }
        $this->repo->renameGroup($groupId, $name);
    }

    // ── interní ──────────────────────────────────────────────────────────────

    public function requireType(int $supplierId, int $typeId): array
    {
        $type = $this->repo->findType($supplierId, $typeId);
        if ($type === null) {
            throw new DimensionException('not_found', 'Typ dimenze nenalezen.', 404);
        }
        return $type;
    }

    public function requireValue(int $supplierId, int $valueId): array
    {
        $value = $this->repo->findValue($supplierId, $valueId);
        return $value ?? throw self::valueNotFound();
    }

    private static function valueNotFound(): DimensionException
    {
        return new DimensionException('not_found', 'Hodnota dimenze nenalezena.', 404);
    }

    /** Zápis hodnot dimenzí mimo doklady (pravidlo bankovních pohybů) jen se zapnutými dimenzemi. */
    public function requireEnabledFor(int $supplierId): void
    {
        $this->requireEnabled($supplierId);
    }

    private function requireEnabled(int $supplierId): void
    {
        if (!$this->repo->enabled($supplierId)) {
            throw new DimensionException('dimensions_disabled', 'Dimenze nejsou u firmy zapnuté (Nastavení firmy).', 409);
        }
    }

    private function requireEntity(int $supplierId, string $entity, int $entityId): void
    {
        if (!in_array($entity, DimensionDefaultRepository::ENTITIES, true)
            || !$this->defaults->ownsEntity($supplierId, $entity, $entityId)) {
            throw new DimensionException('not_found', match ($entity) {
                'project' => 'Zakázka nenalezena.',
                'product' => 'Skladová karta nenalezena.',
                'product_category' => 'Kategorie nenalezena.',
                'bank_account' => 'Bankovní účet nenalezen.',
                default => 'Klient nenalezen.',
            }, 404);
        }
    }

    public function requireDocument(int $supplierId, string $docType, int $docId): void
    {
        if (!isset(self::DOCUMENTS[$docType])) {
            throw new DimensionException('not_found', 'Neznámý typ dokladu.', 404);
        }
        $table = self::DOCUMENTS[$docType][0];
        if ($table === null) {
            // Výpis nemusí mít supplier_id vyplněné (starší import, avízo) a firmě
            // patří přes číslo účtu. Vlastnictví proto rozhoduje týž resolver jako
            // detail výpisu, jinak by se dimenze pohybu nedaly načíst ani uložit.
            $stmt = $this->db->pdo()->prepare(
                'SELECT 1 FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
                  WHERE bt.id = ? AND ' . BankStatementOwnershipResolver::sql()
            );
            $stmt->execute([$docId, ...BankStatementOwnershipResolver::params($supplierId)]);
        } else {
            $stmt = $this->db->pdo()->prepare("SELECT 1 FROM {$table} WHERE id = ? AND supplier_id = ?");
            $stmt->execute([$docId, $supplierId]);
        }
        if ($stmt->fetchColumn() === false) {
            throw new DimensionException('not_found', 'Doklad nenalezen.', 404);
        }
    }

    /**
     * Zvaliduje a připraví pole hodnoty (create i update).
     *
     * @param array<string,mixed> $type
     * @param array<string,mixed> $body
     * @param array<string,mixed>|null $current
     * @return array<string,mixed>
     */
    private function valueData(int $supplierId, array $type, array $body, ?array $current): array
    {
        $data = [];
        if (array_key_exists('name', $body) || $current === null) {
            $name = trim((string) ($body['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 190) {
                throw new DimensionException('validation_failed', 'Název hodnoty musí mít 1–190 znaků.');
            }
            $data['name'] = $name;
        }
        if (array_key_exists('is_active', $body)) {
            $data['is_active'] = (bool) $body['is_active'];
        }
        if (array_key_exists('parent_id', $body)) {
            $parentId = $body['parent_id'] !== null && (int) $body['parent_id'] > 0 ? (int) $body['parent_id'] : null;
            if ($parentId !== null) {
                $parent = $this->repo->findValue($supplierId, $parentId);
                if ($parent === null || $parent['type_id'] !== (int) $type['id']) {
                    throw new DimensionException('invalid_parent', 'Nadřízená hodnota musí patřit ke stejnému typu.', 400);
                }
                if ($current !== null && in_array($parentId, $this->repo->descendantIds($supplierId, (int) $current['id']), true)) {
                    throw new DimensionException('invalid_parent', 'Hodnotu nelze přesunout pod sebe ani pod svou podřízenou.', 400);
                }
            }
            $data['parent_id'] = $parentId;
        }
        foreach (['responsible_note' => 190, 'note' => 500] as $field => $max) {
            if (array_key_exists($field, $body)) {
                $text = trim((string) ($body[$field] ?? ''));
                if (mb_strlen($text) > $max) {
                    throw new DimensionException('validation_failed', "Pole {$field} je delší než {$max} znaků.");
                }
                $data[$field] = $text === '' ? null : $text;
            }
        }
        if (array_key_exists('sort_order', $body)) {
            $data['sort_order'] = (int) $body['sort_order'];
        }
        if (array_key_exists('responsible_user_id', $body)) {
            $userId = (int) ($body['responsible_user_id'] ?? 0);
            if ($userId > 0 && !in_array($userId, array_column($this->responsibleCandidates($supplierId), 'id'), true)) {
                throw new DimensionException('invalid_reference', 'Odpovědná osoba musí být uživatelem firmy.', 400);
            }
            $data['responsible_user_id'] = $userId > 0 ? $userId : null;
        }
        // Vazby na vůz, zakázku a středisko jsou firemní záznamy — globální hodnota
        // (sdílená skupinou) je nést nemůže.
        $links = [
            'car_id' => 'SELECT 1 FROM cars WHERE id = ? AND supplier_id = ?',
            'project_id' => 'SELECT 1 FROM projects p JOIN clients c ON c.id = p.client_id WHERE p.id = ? AND c.supplier_id = ?',
            'cost_center_id' => 'SELECT 1 FROM cost_centers WHERE id = ? AND supplier_id = ?',
        ];
        foreach ($links as $field => $sql) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            $id = (int) ($body[$field] ?? 0);
            if ($id > 0) {
                if ($type['level'] === 'global') {
                    throw new DimensionException('invalid_reference', 'Globální hodnota nemůže odkazovat na záznam jedné firmy.', 400);
                }
                $stmt = $this->db->pdo()->prepare($sql);
                $stmt->execute([$id, $supplierId]);
                if ($stmt->fetchColumn() === false) {
                    throw new DimensionException('invalid_reference', 'Odkazovaný záznam nepatří firmě.', 400);
                }
            }
            $data[$field] = $id > 0 ? $id : null;
        }
        return $data;
    }

    private static function explicitOrigins(array $values, string $reference): array
    {
        return array_fill_keys(array_keys($values), ['origin' => 'explicit', 'ref' => $reference]);
    }

    private function costCenterFor(int $supplierId, string $code, string $name): int
    {
        $existing = $this->costCenters->findByCode($supplierId, $code);
        return $existing !== null ? (int) $existing['id'] : $this->costCenters->create($supplierId, $code, $name);
    }
}
