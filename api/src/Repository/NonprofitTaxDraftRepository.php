<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6InBatch;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use PDO;

final class NonprofitTaxDraftRepository
{
    public const int MAX_BATCH = 500;

    public function __construct(private readonly Connection $db) {}

    public function open(int $supplierId, int $periodId, string $sourceInputHash, array $header, int $actor, ?int $sourceManifestId = null): array
    {
        $this->transactionRequired();
        $stmt = $this->db->pdo()->prepare('SELECT * FROM nonprofit_tax_drafts WHERE supplier_id=? AND period_id=? AND created_by=? FOR UPDATE');
        $stmt->execute([$supplierId, $periodId, $actor]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            $stmt = $this->db->pdo()->prepare('INSERT INTO nonprofit_tax_drafts(supplier_id,period_id,source_manifest_id,source_input_hash,header_json,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))');
            $stmt->execute([$supplierId, $periodId, $sourceManifestId, $sourceInputHash, NonprofitTaxRules::canonicalJson($header), $actor]);
            return $this->find($supplierId, (int) $this->db->pdo()->lastInsertId(), true);
        }
        return self::decode($row);
    }

    /** Rozpracovaný koncept daného uživatele pro období (nejvýše jeden, uq_ntd_owner). */
    public function ownedByActor(int $supplierId, int $periodId, int $actor): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM nonprofit_tax_drafts WHERE supplier_id=? AND period_id=? AND created_by=?');
        $stmt->execute([$supplierId, $periodId, $actor]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::decode($row);
    }

    public function find(int $supplierId, int $draftId, bool $currentRead = false): array
    {
        if ($currentRead) $this->transactionRequired();
        $stmt = $this->db->pdo()->prepare('SELECT * FROM nonprofit_tax_drafts WHERE supplier_id=? AND id=?' . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $draftId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_not_found', 'Koncept daňového posouzení nebyl nalezen.', 404);
        return self::decode($row);
    }

    public function reset(int $supplierId, int $draftId, int $expectedRevision, string $sourceInputHash, array $header, ?int $sourceManifestId = null): array
    {
        $this->advance($supplierId, $draftId, $expectedRevision, ['source_manifest_id' => $sourceManifestId, 'source_input_hash' => $sourceInputHash, 'header_json' => NonprofitTaxRules::canonicalJson($header)]);
        foreach (['nonprofit_tax_draft_funding_members', 'nonprofit_tax_draft_funding_links', 'nonprofit_tax_draft_funding_pools',
            'nonprofit_tax_draft_decisions', 'nonprofit_tax_draft_activities', 'nonprofit_tax_draft_carry_proposals'] as $table) {
            $this->db->pdo()->prepare("DELETE FROM {$table} WHERE supplier_id=? AND draft_id=?")->execute([$supplierId, $draftId]);
        }
        return $this->find($supplierId, $draftId, true);
    }

    /**
     * Hlava obnoveného konceptu: nový snímek podkladů a hlavička (revize +1). Záznamy konceptu
     * a návrhy přenosu zapíše plán obnovy (J6DraftRestorePlan::apply) ve stejné transakci.
     */
    public function restoreHead(int $supplierId, int $draftId, int $expectedRevision, string $sourceInputHash, array $header, int $sourceManifestId): array
    {
        $this->advance($supplierId, $draftId, $expectedRevision, ['source_manifest_id' => $sourceManifestId,
            'source_input_hash' => $sourceInputHash, 'header_json' => NonprofitTaxRules::canonicalJson($header)]);
        return $this->find($supplierId, $draftId, true);
    }

    public function pendingProposals(int $supplierId, int $draftId, bool $currentRead = false): int
    {
        if ($currentRead) $this->transactionRequired();
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM nonprofit_tax_draft_carry_proposals WHERE supplier_id=? AND draft_id=?'
            . ($currentRead ? ' LOCK IN SHARE MODE' : ''));
        $stmt->execute([$supplierId, $draftId]);
        return (int) $stmt->fetchColumn();
    }

    /** Stránka nevyřízených návrhů přenosu; kurzor = [record_kind, record_key] posledního řádku. */
    public function proposalPage(int $supplierId, int $draftId, ?array $after = null, int $limit = 100): array
    {
        if ($limit < 1 || $limit > self::MAX_BATCH) throw new \InvalidArgumentException('Draft page limit is invalid.');
        $params = [$supplierId, $draftId];
        $cursor = '';
        if ($after !== null) {
            $kind = $this->proposalKind($after['record_kind'] ?? null);
            $cursor = ' AND (record_kind>? OR (record_kind=? AND record_key>?))';
            array_push($params, $kind, $kind, $this->proposalKey($after['record_key'] ?? null));
        }
        $stmt = $this->db->pdo()->prepare("SELECT record_kind,record_key,candidate_key,reason,payload_json,detail_json,created_revision
            FROM nonprofit_tax_draft_carry_proposals WHERE supplier_id=? AND draft_id=?{$cursor} ORDER BY record_kind,record_key LIMIT {$limit}");
        $stmt->execute($params);
        return $this->withVanishedRows($supplierId, $draftId, $this->withPeriodRecordState($supplierId, array_map(static fn (array $row): array => ['record_kind' => $row['record_kind'], 'record_key' => $row['record_key'],
            'candidate_key' => $row['candidate_key'], 'reason' => $row['reason'],
            'payload' => json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR),
            'detail' => json_decode($row['detail_json'], true, flags: JSON_THROW_ON_ERROR),
            'created_revision' => (int) $row['created_revision']], $stmt->fetchAll(PDO::FETCH_ASSOC))));
    }

    /**
     * Zaniklá kotva fondu nebo konec vazby (`vanished`: řádek => souhrn): souhrn drží návrh zaniklého rozhodnutí téhož řádku.
     * Jeden dotaz po primárním klíči na stránku; v mapě chybí řádek, který takový návrh nemá
     * (bez rozhodnutí, rozhodnutí zůstalo u období nebo uživatel návrh zahodil).
     *
     * @param list<array<string,mixed>> $proposals
     * @return list<array<string,mixed>>
     */
    private function withVanishedRows(int $supplierId, int $draftId, array $proposals): array
    {
        $ends = static fn (array $row): array => match ($row['record_kind']) {
            'pool' => array_slice(explode('|', $row['record_key'], 2), 1),
            'link' => explode('|', $row['record_key'], 2),
            default => [],
        };
        $ids = array_values(array_unique(array_merge(...array_map($ends, $proposals))));
        if ($ids === []) return $proposals;
        $stmt = $this->db->pdo()->prepare("SELECT record_key,detail_json FROM nonprofit_tax_draft_carry_proposals
            WHERE supplier_id=? AND draft_id=? AND record_kind='decision' AND reason='vanished' AND record_key IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, $draftId, ...$ids]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $summary = json_decode((string) $row['detail_json'], true, flags: JSON_THROW_ON_ERROR)['row'] ?? null;
            if ($summary !== null) $rows[(string) $row['record_key']] = $summary;
        }
        foreach ($proposals as &$proposal) {
            $vanished = array_intersect_key($rows, array_flip($ends($proposal)));
            if ($vanished !== []) $proposal['vanished'] = $vanished;
        }
        unset($proposal);
        return $proposals;
    }

    /**
     * Dnešní stav rozhodnutí období, ze kterého návrh vznikl: `period_record` = `current` (platná verze), nebo `superseded`
     * (mezitím novější nebo zrušená). Změní se i po obnově, proto se čte s návrhem a neukládá do něj.
     *
     * @param list<array<string,mixed>> $proposals
     * @return list<array<string,mixed>>
     */
    private function withPeriodRecordState(int $supplierId, array $proposals): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $row): ?int => $row['detail']['period_record_id'] ?? null, $proposals))));
        $states = [];
        if ($ids !== []) {
            $stmt = $this->db->pdo()->prepare("SELECT r.id,r.record_kind,r.record_key," . NonprofitTaxPeriodRecordRepository::ORIGIN_STATE . " AS record_state
                FROM nonprofit_tax_period_records r WHERE r.supplier_id=? AND r.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute([$supplierId, ...$ids]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $states[(int) $row['id']] = $row;
        }
        foreach ($proposals as &$proposal) {
            $state = $states[$proposal['detail']['period_record_id'] ?? 0] ?? null;
            unset($proposal['detail']['period_record_id']);
            if ($state !== null && $state['record_kind'] === $proposal['record_kind'] && $state['record_key'] === $proposal['record_key']) {
                $proposal['detail']['period_record'] = $state['record_state'];
            }
        }
        unset($proposal);
        return $proposals;
    }

    /**
     * Vyřídí návrhy přenosu: použité zapíše do konceptu (rozhodnutí na kandidátní řádek, činnost, fond
     * s členy, vazbu) s původním obsahem, zahozené jen odebere. Platnost použitého obsahu ověří běžný náhled.
     *
     * @param list<array{record_kind:string, record_key:string}> $apply
     * @param list<array{record_kind:string, record_key:string}> $dismiss
     */
    public function resolveProposals(int $supplierId, int $draftId, int $expectedRevision, array $apply, array $dismiss): array
    {
        $this->assertBatch($apply, $dismiss);
        $this->advance($supplierId, $draftId, $expectedRevision);
        $select = $this->db->pdo()->prepare('SELECT record_kind,record_key,candidate_key,payload_json,detail_json FROM nonprofit_tax_draft_carry_proposals
            WHERE supplier_id=? AND draft_id=? AND record_kind=? AND record_key=? FOR UPDATE');
        $delete = $this->db->pdo()->prepare('DELETE FROM nonprofit_tax_draft_carry_proposals WHERE supplier_id=? AND draft_id=? AND record_kind=? AND record_key=?');
        foreach ([[$apply, true], [$dismiss, false]] as [$items, $use]) {
            foreach ($items as $item) {
                if (!is_array($item)) throw new \InvalidArgumentException('Proposal identity is invalid.');
                $kind = $this->proposalKind($item['record_kind'] ?? null);
                $key = $this->proposalKey($item['record_key'] ?? null);
                $select->execute([$supplierId, $draftId, $kind, $key]);
                $proposal = $select->fetch(PDO::FETCH_ASSOC);
                $select->closeCursor();
                if ($proposal === false) throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_proposal_not_found', 'Návrh přenosu nebyl nalezen.', 404);
                if ($use) $this->applyProposal($supplierId, $draftId, $kind, $proposal);
                $delete->execute([$supplierId, $draftId, $kind, $key]);
            }
        }
        return $this->find($supplierId, $draftId, true);
    }

    private function applyProposal(int $supplierId, int $draftId, string $kind, array $proposal): void
    {
        $candidate = $proposal['candidate_key'];
        if (!is_string($candidate) && $kind !== 'activity') {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_proposal_not_applicable',
                'Řádek návrhu už v podkladech není; návrh lze jen zahodit.', 409);
        }
        $payload = json_decode((string) $proposal['payload_json'], true, flags: JSON_THROW_ON_ERROR);
        $parts = explode('|', (string) ($candidate ?? $proposal['record_key']));
        // Návrh nese otisk záznamu, který po obnově v konceptu zůstal (null = odebraný). Úpravu provedenou
        // po obnově návrh bez upozornění nepřepíše.
        $detail = json_decode((string) $proposal['detail_json'], true, flags: JSON_THROW_ON_ERROR);
        if (is_array($detail) && array_key_exists('target_hash', $detail) && $this->recordHash($supplierId, $draftId, $kind, $parts) !== $detail['target_hash']) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_proposal_conflict',
                'Záznam jste po obnově konceptu upravili; návrh by úpravu přepsal. Návrh zahoďte, nebo úpravu vraťte.', 409);
        }
        match ($kind) {
            'decision' => $this->upsert('decision', [$candidate], $supplierId, $draftId, $payload),
            'activity' => $this->upsert('activity', [$proposal['record_key']], $supplierId, $draftId, $payload),
            'link' => $this->upsert('link', $parts, $supplierId, $draftId, $payload),
            'pool' => $this->applyPool($supplierId, $draftId, $parts, $payload),
        };
    }

    /** Otisk záznamu konceptu podle klíče návrhu; null = záznam v konceptu není. */
    private function recordHash(int $supplierId, int $draftId, string $kind, array $parts): ?string
    {
        $definition = $this->definition($kind === 'pool' ? 'pool' : $kind);
        if (count($parts) !== count($definition['keys'])) throw new \InvalidArgumentException('Proposal key is invalid.');
        $where = implode(' AND ', array_map(static fn (string $key): string => $key . '=?', $definition['keys']));
        $stmt = $this->db->pdo()->prepare("SELECT record_hash FROM {$definition['table']} WHERE supplier_id=? AND draft_id=? AND {$where} FOR UPDATE");
        $stmt->execute([$supplierId, $draftId, ...$parts]);
        $hash = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $hash === false ? null : (string) $hash;
    }

    private function applyPool(int $supplierId, int $draftId, array $parts, array $payload, ?int $periodRecord = null): void
    {
        if (count($parts) !== 2 || !is_array($payload['payload'] ?? null) || !is_array($payload['members'] ?? null)) {
            throw new \UnexpectedValueException('Funding pool proposal is invalid.');
        }
        $this->upsert('pool', $parts, $supplierId, $draftId, $payload['payload'], $periodRecord);
        $insert = $this->db->pdo()->prepare('INSERT IGNORE INTO nonprofit_tax_draft_funding_members(supplier_id,draft_id,pool_kind,anchor,member_id) VALUES(?,?,?,?,?)');
        foreach ($payload['members'] as $member) $insert->execute([$supplierId, $draftId, $this->poolKind($parts[0]), $this->identifier($parts[1], 'anchor'), $this->identifier($member, 'member_id')]);
    }

    private function proposalKind(mixed $value): string
    {
        return in_array($value, ['decision', 'activity', 'pool', 'link'], true) ? $value : throw new \InvalidArgumentException('Proposal kind is invalid.');
    }

    private function proposalKey(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9_.:-]{1,160}(\|[A-Za-z0-9_.:-]{1,160})?$/D', $value) !== 1) {
            throw new \InvalidArgumentException('Proposal key is invalid.');
        }
        return $value;
    }

    /** Nová hlavička bez změny podkladů a rozhodnutí (připnutí revize právního profilu). */
    public function replaceHeader(int $supplierId, int $draftId, int $expectedRevision, array $header): array
    {
        $this->advance($supplierId, $draftId, $expectedRevision, ['header_json' => NonprofitTaxRules::canonicalJson($header)]);
        return $this->find($supplierId, $draftId, true);
    }

    public function patchRecords(int $supplierId, int $draftId, int $expectedRevision, string $kind, array $upserts, array $deletes): array
    {
        $this->assertBatch($upserts, $deletes);
        $definition = $this->definition($kind);
        $this->advance($supplierId, $draftId, $expectedRevision);
        foreach ($upserts as $item) {
            if (!is_array($item)) throw new \InvalidArgumentException('Draft batch item is invalid.');
            $keys = [];
            foreach ($definition['keys'] as $key) $keys[] = $item[$key] ?? null;
            $payload = $item['payload'] ?? null;
            if (!is_array($payload)) throw new \InvalidArgumentException('Draft batch payload is invalid.');
            $this->upsert($kind, $keys, $supplierId, $draftId, $payload);
        }
        foreach ($deletes as $item) {
            if (!is_array($item)) throw new \InvalidArgumentException('Draft delete identity is invalid.');
            $where = [];
            $params = [$supplierId, $draftId];
            foreach ($definition['keys'] as $key) {
                $where[] = $key . '=?';
                $params[] = $this->identifier($item[$key] ?? null, $key);
            }
            $this->db->pdo()->prepare("DELETE FROM {$definition['table']} WHERE supplier_id=? AND draft_id=? AND " . implode(' AND ', $where))->execute($params);
        }
        return $this->find($supplierId, $draftId, true);
    }

    public function patchMembers(int $supplierId, int $draftId, int $expectedRevision, string $poolKind, string $anchor,
        array $upserts, array $deletes): array
    {
        $this->assertBatch($upserts, $deletes);
        $poolKind = $this->poolKind($poolKind);
        $anchor = $this->identifier($anchor, 'anchor');
        if ($expectedRevision <= 0) throw new \InvalidArgumentException('Draft expected revision is invalid.');
        $draft = $this->find($supplierId, $draftId, true);
        if ($draft['revision_no'] !== $expectedRevision) throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_changed', 'Koncept posouzení mezitím změnila jiná operace.', 409);
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM nonprofit_tax_draft_funding_pools WHERE supplier_id=? AND draft_id=? AND pool_kind=? AND anchor=? FOR UPDATE');
        $stmt->execute([$supplierId, $draftId, $poolKind, $anchor]);
        if ($stmt->fetchColumn() === false) throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_pool_not_found', 'Fond financování nebyl nalezen.', 404);
        $insert = $this->db->pdo()->prepare('INSERT IGNORE INTO nonprofit_tax_draft_funding_members(supplier_id,draft_id,pool_kind,anchor,member_id) VALUES(?,?,?,?,?)');
        $changed = 0;
        foreach ($upserts as $member) {
            $insert->execute([$supplierId, $draftId, $poolKind, $anchor, $this->identifier($member, 'member_id')]);
            $changed += $insert->rowCount();
        }
        $delete = $this->db->pdo()->prepare('DELETE FROM nonprofit_tax_draft_funding_members WHERE supplier_id=? AND draft_id=? AND pool_kind=? AND anchor=? AND member_id=?');
        foreach ($deletes as $member) {
            // Odebrat jde jen ostatní členy; kotva odchází s celým fondem.
            if ($this->identifier($member, 'member_id') === $anchor) continue;
            $delete->execute([$supplierId, $draftId, $poolKind, $anchor, $member]);
            $changed += $delete->rowCount();
        }
        $changed += $this->keepAnchor($supplierId, $draftId, $poolKind, $anchor);
        if ($changed === 0) return $draft;
        $this->advance($supplierId, $draftId, $expectedRevision);
        // Členové patří k obsahu fondu uloženého k období: jejich úprava je ruční, i když se otisk fondu v konceptu nemění.
        $this->db->pdo()->prepare('UPDATE nonprofit_tax_draft_funding_pools SET period_record_id=NULL WHERE supplier_id=? AND draft_id=? AND pool_kind=? AND anchor=?')
            ->execute([$supplierId, $draftId, $poolKind, $anchor]);
        return $this->find($supplierId, $draftId, true);
    }

    public function page(int $supplierId, int $draftId, string $kind, ?string $after = null, int $limit = 500): array
    {
        if ($limit < 1 || $limit > self::MAX_BATCH) throw new \InvalidArgumentException('Draft page limit is invalid.');
        $definition = $this->definition($kind);
        if (count($definition['keys']) !== 1) throw new \InvalidArgumentException('Composite draft records require their dedicated page.');
        $key = $definition['keys'][0];
        $params = [$supplierId, $draftId];
        $cursor = '';
        if ($after !== null) {
            $cursor = " AND {$key}>?";
            $params[] = $this->identifier($after, $key);
        }
        $stmt = $this->db->pdo()->prepare("SELECT {$key},payload_json,record_hash,period_record_id FROM {$definition['table']} WHERE supplier_id=? AND draft_id=?{$cursor} ORDER BY {$key} LIMIT {$limit}");
        $stmt->execute($params);
        return array_map(static function (array $row) use ($key): array {
            return [$key => $row[$key], 'payload' => json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR), 'record_hash' => $row['record_hash'],
                'period_record_id' => $row['period_record_id'] === null ? null : (int) $row['period_record_id']];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function fundingPoolPage(int $supplierId, int $draftId, ?array $after = null, int $limit = 500): array
    {
        if ($limit < 1 || $limit > self::MAX_BATCH) throw new \InvalidArgumentException('Draft page limit is invalid.');
        $params = [$supplierId, $draftId];
        $cursor = '';
        if ($after !== null) {
            $cursor = ' AND (pool_kind>? OR (pool_kind=? AND anchor>?))';
            array_push($params, $this->poolKind($after['pool_kind'] ?? ''), $this->poolKind($after['pool_kind'] ?? ''), $this->identifier($after['anchor'] ?? null, 'anchor'));
        }
        $stmt = $this->db->pdo()->prepare("SELECT pool_kind,anchor,payload_json,record_hash,period_record_id FROM nonprofit_tax_draft_funding_pools WHERE supplier_id=? AND draft_id=?{$cursor} ORDER BY pool_kind,anchor LIMIT {$limit}");
        $stmt->execute($params);
        return array_map(static fn (array $row): array => ['pool_kind' => $row['pool_kind'], 'anchor' => $row['anchor'],
            'payload' => json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR), 'record_hash' => $row['record_hash'],
            'period_record_id' => $row['period_record_id'] === null ? null : (int) $row['period_record_id']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function fundingMemberPoolPage(int $supplierId, int $draftId, string $poolKind, string $anchor,
        ?string $after = null, int $limit = 500): array
    {
        if ($limit < 1 || $limit > self::MAX_BATCH) throw new \InvalidArgumentException('Draft page limit is invalid.');
        $poolKind = $this->poolKind($poolKind);
        $anchor = $this->identifier($anchor, 'anchor');
        $params = [$supplierId, $draftId, $poolKind, $anchor];
        $cursor = '';
        if ($after !== null) {
            $cursor = ' AND member_id>?';
            $params[] = $this->identifier($after, 'member_id');
        }
        $stmt = $this->db->pdo()->prepare("SELECT member_id FROM nonprofit_tax_draft_funding_members
            WHERE supplier_id=? AND draft_id=? AND pool_kind=? AND anchor=?{$cursor} ORDER BY member_id LIMIT {$limit}");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    public function fundingMemberPage(int $supplierId, int $draftId, ?array $after = null, int $limit = 500): array
    {
        if ($limit < 1 || $limit > self::MAX_BATCH) throw new \InvalidArgumentException('Draft page limit is invalid.');
        $params = [$supplierId, $draftId];
        $cursor = '';
        if ($after !== null) {
            $poolKind = $this->poolKind($after['pool_kind'] ?? '');
            $anchor = $this->identifier($after['anchor'] ?? null, 'anchor');
            $member = $this->identifier($after['member_id'] ?? null, 'member_id');
            $cursor = ' AND (pool_kind>? OR (pool_kind=? AND anchor>?) OR (pool_kind=? AND anchor=? AND member_id>?))';
            array_push($params, $poolKind, $poolKind, $anchor, $poolKind, $anchor, $member);
        }
        $stmt = $this->db->pdo()->prepare("SELECT pool_kind,anchor,member_id FROM nonprofit_tax_draft_funding_members
            WHERE supplier_id=? AND draft_id=?{$cursor} ORDER BY pool_kind,anchor,member_id LIMIT {$limit}");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Členové zadaných fondů konceptu seřazení podle klíče.
     *
     * @param list<string> $pools klíče `pool_kind|anchor`
     * @return array<string,list<string>>
     */
    public function poolMembers(int $supplierId, int $draftId, array $pools): array
    {
        $definition = $this->definition('pool');
        $out = array_fill_keys($pools, []);
        foreach (J6InBatch::chunks($pools) as $batch) {
            [$where, $params] = $this->keysIn($definition, $batch);
            $stmt = $this->db->pdo()->prepare("SELECT pool_kind,anchor,member_id FROM nonprofit_tax_draft_funding_members
                WHERE supplier_id=? AND draft_id=? AND {$where} ORDER BY pool_kind,anchor,member_id");
            $stmt->execute([$supplierId, $draftId, ...$params]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$kind, $anchor, $member]) $out[$kind . '|' . $anchor][] = (string) $member;
        }
        return $out;
    }

    public function fundingLinkPage(int $supplierId, int $draftId, ?array $after = null, int $limit = 500): array
    {
        if ($limit < 1 || $limit > self::MAX_BATCH) throw new \InvalidArgumentException('Draft page limit is invalid.');
        $params = [$supplierId, $draftId];
        $cursor = '';
        if ($after !== null) {
            $cursor = ' AND (source_id>? OR (source_id=? AND cost_id>?))';
            $source = $this->identifier($after['source_id'] ?? null, 'source_id');
            array_push($params, $source, $source, $this->identifier($after['cost_id'] ?? null, 'cost_id'));
        }
        $stmt = $this->db->pdo()->prepare("SELECT source_id,cost_id,payload_json,record_hash,period_record_id FROM nonprofit_tax_draft_funding_links WHERE supplier_id=? AND draft_id=?{$cursor} ORDER BY source_id,cost_id LIMIT {$limit}");
        $stmt->execute($params);
        return array_map(static fn (array $row): array => ['source_id' => $row['source_id'], 'cost_id' => $row['cost_id'],
            'payload' => json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR), 'record_hash' => $row['record_hash'],
            'period_record_id' => $row['period_record_id'] === null ? null : (int) $row['period_record_id']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function advance(int $supplierId, int $draftId, int $expectedRevision, array $fields = []): void
    {
        $this->transactionRequired();
        if ($expectedRevision <= 0) throw new \InvalidArgumentException('Draft expected revision is invalid.');
        $set = ['revision_no=revision_no+1', 'updated_at=UTC_TIMESTAMP(6)'];
        $params = [];
        foreach ($fields as $field => $value) {
            if (!in_array($field, ['source_manifest_id', 'source_input_hash', 'header_json'], true)) throw new \LogicException('Unsupported draft field.');
            $set[] = $field . '=?';
            $params[] = $value;
        }
        array_push($params, $supplierId, $draftId, $expectedRevision);
        $stmt = $this->db->pdo()->prepare('UPDATE nonprofit_tax_drafts SET ' . implode(',', $set) . ' WHERE supplier_id=? AND id=? AND revision_no=?');
        $stmt->execute($params);
        if ($stmt->rowCount() !== 1) throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_changed', 'Koncept posouzení mezitím změnila jiná operace.', 409);
    }

    /**
     * Záznamy konceptu podle klíčů i s původem v záznamech uložených k období. Fond vrací bez členů ({@see poolMembers()}).
     *
     * @param 'decision'|'activity'|'pool'|'link' $kind
     * @param list<string> $ids
     * @return array<string,array{payload:array<string,mixed>, record_hash:string, period_record_id:?int}>
     */
    public function records(int $supplierId, int $draftId, string $kind, array $ids): array
    {
        $definition = $this->definition($kind);
        $columns = implode(',', $definition['keys']);
        $out = [];
        foreach (J6InBatch::chunks($ids) as $batch) {
            [$where, $params] = $this->keysIn($definition, $batch);
            $stmt = $this->db->pdo()->prepare("SELECT {$columns},payload_json,record_hash,period_record_id FROM {$definition['table']}
                WHERE supplier_id=? AND draft_id=? AND {$where}");
            $stmt->execute([$supplierId, $draftId, ...$params]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = implode('|', array_map(static fn (string $column): string => (string) $row[$column], $definition['keys']));
                $out[$key] = ['payload' => json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR), 'record_hash' => $row['record_hash'],
                    'period_record_id' => $row['period_record_id'] === null ? null : (int) $row['period_record_id']];
            }
        }
        return $out;
    }

    /**
     * Zkopíruje do konceptu záznamy uložené k období i s původem a odebere záznamy, které uložené už neplatí (revize +1).
     *
     * @param array<string,array<string,array<string,mixed>>> $writes druh => klíč => uložený záznam (id, payload, record_hash); id null = převzetí k úpravě, zapíše se jako ruční
     * @param array<string,list<string>> $deletes druh => klíče
     */
    public function copyPeriodRecords(int $supplierId, int $draftId, int $expectedRevision, array $writes, array $deletes): array
    {
        $this->advance($supplierId, $draftId, $expectedRevision);
        foreach ($deletes as $kind => $ids) {
            $definition = $this->definition($kind);
            foreach (J6InBatch::chunks($ids) as $batch) {
                [$where, $params] = $this->keysIn($definition, $batch);
                $this->db->pdo()->prepare("DELETE FROM {$definition['table']} WHERE supplier_id=? AND draft_id=? AND {$where}")
                    ->execute([$supplierId, $draftId, ...$params]);
            }
        }
        foreach ($writes as $kind => $records) {
            foreach ($records as $key => $record) {
                $parts = $this->keyParts($definition = $this->definition($kind), (string) $key);
                if ($kind === 'pool') {
                    // Fond se zapisuje celý: členové předchozí podoby se nesmějí smíchat s uloženými.
                    [$where, $params] = $this->keysIn($definition, [(string) $key]);
                    $this->db->pdo()->prepare("DELETE FROM {$definition['table']} WHERE supplier_id=? AND draft_id=? AND {$where}")
                        ->execute([$supplierId, $draftId, ...$params]);
                    $this->applyPool($supplierId, $draftId, $parts, $record['payload'], $record['id']);
                    continue;
                }
                $hash = $this->upsert($kind, $parts, $supplierId, $draftId, $record['payload'], $record['id']);
                if (!hash_equals($record['record_hash'], $hash)) throw new \UnexpectedValueException('Period record hash is invalid.');
            }
        }
        return $this->find($supplierId, $draftId, true);
    }

    /**
     * Připíše původ záznamům konceptu, jejichž obsah se s uloženým k období shoduje. Obsah ani revizi nemění.
     *
     * @param array<string,int> $origins klíč záznamu => id uloženého záznamu
     */
    public function linkPeriodRecords(int $supplierId, int $draftId, string $kind, array $origins): void
    {
        $this->transactionRequired();
        $definition = $this->definition($kind);
        $stmt = $this->db->pdo()->prepare("UPDATE {$definition['table']} SET period_record_id=? WHERE supplier_id=? AND draft_id=? AND "
            . implode(' AND ', array_map(static fn (string $key): string => $key . '=?', $definition['keys'])));
        foreach ($origins as $key => $record) $stmt->execute([$record, $supplierId, $draftId, ...$this->keyParts($definition, (string) $key)]);
    }

    /** Klíč záznamu v uložených k období: identifikátory konceptu spojené `|`, který v nich být nemůže ({@see identifier()}). @return list<string> */
    private function keyParts(array $definition, string $key): array
    {
        $parts = explode('|', $key);
        if (count($parts) !== count($definition['keys'])) throw new \InvalidArgumentException('Draft identity is invalid.');
        return array_map($this->identifier(...), $parts, $definition['keys']);
    }

    /** Podmínka na celé klíče dávky a její parametry. @param list<string> $keys @return array{0:string, 1:list<string>} */
    private function keysIn(array $definition, array $keys): array
    {
        $params = [];
        foreach ($keys as $key) array_push($params, ...$this->keyParts($definition, (string) $key));
        if (count($definition['keys']) === 1) return ["{$definition['keys'][0]} IN (" . J6InBatch::marks($keys) . ')', $params];
        // Porovnání n-tic `(a,b) IN (…)` MariaDB na rozsahy indexu nerozloží a četla by všechny záznamy konceptu.
        $row = '(' . implode(' AND ', array_map(static fn (string $key): string => $key . '=?', $definition['keys'])) . ')';
        return ['(' . implode(' OR ', array_fill(0, count($keys), $row)) . ')', $params];
    }

    /** Otisk záznamu konceptu. @param list<string> $keys @param array<string,mixed> $payload */
    public static function recordDigest(string $kind, array $keys, array $payload): string
    {
        return NonprofitTaxRules::hash(['domain' => 'J6DRAFT.' . $kind, 'keys' => $keys, 'payload' => $payload]);
    }

    /**
     * Zápis jednoho záznamu konceptu s otiskem (jediné místo pro PATCH, použití návrhu přenosu i kopii uloženého k období).
     * Původ v uložených rozhodnutích zapíše jen kopie; každý jiný zápis ho smaže, i se shodným obsahem.
     */
    private function upsert(string $kind, array $rawKeys, int $supplierId, int $draftId, array $payload, ?int $periodRecord = null): string
    {
        $definition = $this->definition($kind);
        if (count($rawKeys) !== count($definition['keys'])) throw new \InvalidArgumentException('Draft identity is invalid.');
        $keys = [];
        foreach ($definition['keys'] as $index => $key) $keys[] = $this->identifier($rawKeys[$index] ?? null, $key);
        $hash = self::recordDigest($kind, $keys, $payload);
        $columns = implode(',', $definition['keys']);
        $values = [$supplierId, $draftId, ...$keys, NonprofitTaxRules::canonicalJson($payload), $hash, $periodRecord];
        $updates = 'payload_json=VALUES(payload_json),record_hash=VALUES(record_hash),period_record_id=VALUES(period_record_id)';
        $stmt = $this->db->pdo()->prepare("INSERT INTO {$definition['table']}(supplier_id,draft_id,{$columns},payload_json,record_hash,period_record_id) VALUES("
            . J6InBatch::marks($values) . ") ON DUPLICATE KEY UPDATE {$updates}");
        $stmt->execute($values);
        if ($kind === 'pool') $this->keepAnchor($supplierId, $draftId, $keys[0], $keys[1]);
        return $hash;
    }

    /** Kotva je členem svého fondu vždy: bez ní výpočet fond odmítne ({@see \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6FundingResolver::assertPoolComposition()}). */
    private function keepAnchor(int $supplierId, int $draftId, string $poolKind, string $anchor): int
    {
        $statement = $this->db->pdo()->prepare('INSERT IGNORE INTO nonprofit_tax_draft_funding_members(supplier_id,draft_id,pool_kind,anchor,member_id) VALUES(?,?,?,?,?)');
        $statement->execute([$supplierId, $draftId, $poolKind, $anchor, $anchor]);
        return $statement->rowCount();
    }

    private function definition(string $kind): array
    {
        return match ($kind) {
            'activity' => ['table' => 'nonprofit_tax_draft_activities', 'keys' => ['activity_kind_id']],
            'decision' => ['table' => 'nonprofit_tax_draft_decisions', 'keys' => ['source_id']],
            'pool' => ['table' => 'nonprofit_tax_draft_funding_pools', 'keys' => ['pool_kind', 'anchor']],
            'link' => ['table' => 'nonprofit_tax_draft_funding_links', 'keys' => ['source_id', 'cost_id']],
            default => throw new \InvalidArgumentException('Draft record kind is invalid.'),
        };
    }

    private function assertBatch(array $upserts, array $deletes): void
    {
        if (count($upserts) + count($deletes) > self::MAX_BATCH) throw new \InvalidArgumentException('Draft mutation accepts at most 500 records.');
    }

    private function identifier(mixed $value, string $field): string
    {
        if (!is_string($value) && !is_int($value)) throw new \InvalidArgumentException('Draft identity is invalid.');
        $value = (string) $value;
        if (preg_match('/^[A-Za-z0-9_.:-]{1,160}$/D', $value) !== 1 || ($field === 'pool_kind' && !in_array($value, ['revenue', 'expense'], true))) {
            throw new \InvalidArgumentException('Draft identity is invalid.');
        }
        return $value;
    }

    private function poolKind(string $value): string
    {
        return in_array($value, ['revenue', 'expense'], true) ? $value : throw new \InvalidArgumentException('Funding pool kind is invalid.');
    }

    private function transactionRequired(): void
    {
        if (!$this->db->pdo()->inTransaction()) throw new \LogicException('Draft mutation or current read requires a transaction.');
    }

    private static function decode(array $row): array
    {
        foreach (['id', 'supplier_id', 'period_id', 'revision_no', 'created_by'] as $field) $row[$field] = (int) $row[$field];
        $row['source_manifest_id'] = isset($row['source_manifest_id']) ? (int) $row['source_manifest_id'] : null;
        $row['header'] = json_decode($row['header_json'], true, flags: JSON_THROW_ON_ERROR);
        unset($row['header_json']);
        return $row;
    }
}


