<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxPeriodRecordRepository;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxDecisionFields;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

/**
 * Plán obnovy konceptu J6 (#451): co z rozpracovaných dat platí pro aktuální podklady a cílové postavení.
 *
 * Řádek starého snímku konceptu a aktuálních podkladů se páruje jen podle id řádku deníku (line_id,
 * tj. source_id `line:<id>`); věcný otisk (J6SourceFactProjection) rozhodne, zda se řádek změnil.
 * Kontinuita řádku po přeúčtování dokladu (nové id řádků) do obnovy nepatří: takový řádek je zaniklý
 * a nový, rozhodnutí zaniklého čeká jako návrh.
 *
 * Třídy rozhodnutí:
 * - carried: řádek beze změny, postavení stejné (nebo rozhodnutí obsahuje jen fakta a pravidla cílového postavení dávají stejný výsledek),
 * - carried_result_changed: jen fakta, platná i pro cílové postavení, ale režim nebo uznatelná část se mění,
 * - review: změna postavení a rozhodnutí obsahuje volby nebo závěry (NonprofitTaxDecisionFields); přenesou se fakta, celé rozhodnutí je návrh,
 * - invalid: jen fakta, ale cílové postavení je nepřipouští (např. titul SVJ),
 * - changed / vanished / unverified: řádek se věcně změnil / v podkladech už není / koncept neměl neměnný snímek k porovnání.
 * Nepřevzaté se neztratí: jdou do návrhů přenosu (nonprofit_tax_draft_carry_proposals). Výjimka: změněný nebo zaniklý
 * záznam převzatý z platného rozhodnutí uloženého k období při stejném postavení návrh nemá, jeho obsah zůstal u období
 * (počet `period_kept`) a {@see J6PeriodRecordService} ho nabídne k potvrzení.
 *
 * Činnost se převezme, když se její druh v podkladech vyskytuje. Fond a vazba financování se převezmou
 * jen celé (všichni členové z období převzatí beze změny) a jen beze změny postavení; jinak jdou k revizi.
 * Fond a vazba převzaté z platné verze uložené k období návrh nedostanou, stejně jako rozhodnutí.
 * Členy a zdroje z dřívějších období obnova nemění, jejich platnost ověří běžný náhled výpočtu.
 */
final readonly class J6DraftRestorePlanner
{
    public const array DECISION_CLASSES = ['carried', 'carried_result_changed', 'review', 'invalid', 'changed', 'vanished', 'unverified'];
    /** Třídy rozhodnutí, která se z konceptu odeberou (zůstanou jen jako návrh). */
    public const array DROPPED = ['invalid', 'changed', 'vanished', 'unverified'];
    public const array PAGE_KINDS = ['carried', 'carried_result_changed', 'review', 'invalid', 'changed', 'vanished', 'unverified',
        'new', 'activity_carried', 'activity_vanished', 'pool_carried', 'pool_review', 'link_carried', 'link_review', 'blocking'];

    /** Původ záznamu v rozhodnutích uložených k období: `current` platná verze, `superseded` starší nebo zrušená, null ručně. */
    private const string PERIOD_RECORD_DECISION = "(SELECT " . NonprofitTaxPeriodRecordRepository::ORIGIN_STATE . " FROM nonprofit_tax_period_records r WHERE r.supplier_id=d.supplier_id AND r.id=d.period_record_id) AS period_record";
    private const string PERIOD_RECORD_ACTIVITY = "(SELECT " . NonprofitTaxPeriodRecordRepository::ORIGIN_STATE . " FROM nonprofit_tax_period_records r WHERE r.supplier_id=a.supplier_id AND r.id=a.period_record_id) AS period_record";
    private const string PERIOD_RECORD_POOL = "(SELECT " . NonprofitTaxPeriodRecordRepository::ORIGIN_STATE . " FROM nonprofit_tax_period_records r WHERE r.supplier_id=p.supplier_id AND r.id=p.period_record_id) AS period_record";
    private const string PERIOD_RECORD_LINK = "(SELECT " . NonprofitTaxPeriodRecordRepository::ORIGIN_STATE . " FROM nonprofit_tax_period_records r WHERE r.supplier_id=l.supplier_id AND r.id=l.period_record_id) AS period_record";

    public function __construct(
        private Connection $db,
        private NonprofitTaxSnapshotManifestRepository $snapshots,
        private NonprofitGiftElectionGuard $gifts,
    ) {}

    /**
     * @param callable(callable(list<array<string,mixed>>): void): string $feed předá stránky řádků aktuálních
     *        podkladů a vrátí jejich otisk (náhled z průchodu podkladů, obnova z právě zachyceného snímku)
     */
    public function plan(array $draft, array $targetHeader, callable $feed): J6DraftRestorePlan
    {
        $store = new J6RestoreStore($this->db->pdo());
        try {
            $supplierId = (int) $draft['supplier_id'];
            $draftId = (int) $draft['id'];
            $oldKnown = $this->loadOld($store, $supplierId, $draft);
            $targetInputHash = $feed(function (array $rows) use ($store): void { $this->loadRows($store, 'new_rows', $rows); });
            $old = self::posture($draft['header']);
            $new = self::posture($targetHeader);
            // Ruční koncept bez doložené identity (vznikl před profilem) si identitu jen doplní z profilu nebo modulu SVJ:
            // posuzované postavení se nemění, ruční závěry, fondy i vazby zůstanou.
            $postureChanged = $old['key'] !== $new['key'] && !($old['manual'] && $new['manual'] && $old['identity'] === null);
            // Blokuje jen dar, jehož volbu potvrzení s cílovým postavením opravdu musí dodržet (stejný výpočet jako zámek
            // při potvrzení, NonprofitGiftElectionGuard::lockedElections): opravu postavení v tomtéž období doloženou
            // profilem zámek nezavazuje, volba z jiného období s postavením, které volbu nese, nebo rozpor závazných voleb ano.
            $locked = [];
            if ($postureChanged && !in_array($new['asserted'], NonprofitTaxRules::PUBLIC_BENEFIT_PROFILES, true)) {
                $binding = $this->gifts->lockedElections($supplierId, (int) $draft['period_id'], NonprofitGiftElectionGuard::electionProfile($targetHeader));
                $exempt = static fn (mixed $choice): bool => $choice === true;
                // Volba osvobození závazná z historie nebo převzatá platným zúčtováním jiného roku: cílové postavení ji nepřipouští.
                $locked = array_filter($binding['elections'], $exempt) + array_filter($binding['released'], $exempt) + $binding['conflicts'];
                ksort($locked);
            }
            $this->decisions($store, $supplierId, $draftId, $oldKnown, $postureChanged, $old, $new, $locked);
            $this->activities($store, $supplierId, $draftId, $postureChanged);
            $this->pools($store, $supplierId, $draftId, $oldKnown, $postureChanged);
            $this->links($store, $supplierId, $draftId, $oldKnown, $postureChanged);
            $counts = $this->counts($store);
            $hash = $this->planHash($store, ['draft_id' => $draftId, 'revision_no' => (int) $draft['revision_no'],
                'source_manifest_id' => $draft['source_manifest_id'], 'source_input_hash' => $draft['source_input_hash'],
                'target_header' => $targetHeader, 'target_input_hash' => $targetInputHash, 'ruleset' => NonprofitTaxRules::VERSION,
                'locked_gifts' => array_keys($locked), 'counts' => $counts]);
            return new J6DraftRestorePlan($store, $counts, $hash, $postureChanged, $targetHeader, $targetInputHash);
        } catch (\Throwable $failure) {
            $store->close();
            throw $failure;
        }
    }

    /** Postavení hlavičky ve tvaru pro pravidla výpočtu (J6AuthoritativeCalculator::classifyDecision). */
    public static function posture(array $header): array
    {
        // Ruční metoda nese jen doložení (režim documented_manual, podklad, platnost; NonprofitTaxRules::documentedProfile),
        // pravidla výpočtu nemění. Klíč postavení ji proto nezahrnuje: změna jejího doložení není změnou postavení.
        $manual = array_key_exists('method', $header);
        $asserted = J6LegalProfileMatch::asserted($header);
        $profile = $manual ? 'documented' : (string) ($header['profile']['kind'] ?? '');
        return ['manual' => $manual, 'profile' => $profile, 'asserted' => $manual ? ($asserted ?? 'documented') : $profile,
            'identity' => $asserted, 'key' => ($manual ? 'manual:' : 'rules:') . ($asserted ?? '')];
    }

    private function loadOld(J6RestoreStore $store, int $supplierId, array $draft): bool
    {
        $manifestId = $draft['source_manifest_id'] ?? null;
        if (!is_int($manifestId) || $manifestId <= 0) return false;
        $manifest = $this->snapshots->manifest($supplierId, $manifestId);
        if ($manifest['period_id'] !== (int) $draft['period_id'] || !hash_equals($manifest['input_hash'], (string) $draft['source_input_hash'])) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_reconciliation_failed', 'Účetní podklad konceptu nelze ověřit.', 409);
        }
        foreach ($this->manifestRows($supplierId, $manifestId) as $rows) $this->loadRows($store, 'old_rows', $rows);
        return true;
    }

    /**
     * Řádky neměnného snímku podkladů po stránkách (jeden chunk = jedna stránka).
     *
     * @return iterable<list<array<string,mixed>>>
     */
    public function manifestRows(int $supplierId, int $manifestId): iterable
    {
        $after = -1;
        do {
            $chunks = $this->snapshots->chunkPage($supplierId, $manifestId, $after, 20);
            foreach ($chunks as $chunk) {
                if (!hash_equals((string) $chunk['link_hash'], (string) $chunk['chunk_hash'])) {
                    throw new NonprofitTaxAssessmentException('nonprofit_tax_reconciliation_failed', 'Účetní podklad konceptu nelze ověřit.', 409);
                }
                $payload = json_decode((string) $chunk['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                $after = (int) $chunk['ordinal'];
                yield (array) ($payload['rows'] ?? []);
            }
        } while (count($chunks) === 20);
    }

    private function loadRows(J6RestoreStore $store, string $table, array $rows): void
    {
        $values = [];
        foreach ($rows as $row) {
            $sourceId = (string) ($row['id'] ?? '');
            $hash = J6SourceFactProjection::hash($row);
            $json = NonprofitTaxRules::canonicalJson($row);
            $values[] = $table === 'new_rows'
                ? [$sourceId, $hash, isset($row['activity_kind_id']) ? (string) $row['activity_kind_id'] : null, $json]
                : [$sourceId, $hash, $json];
        }
        if ($values === []) return;
        $store->insert($table, $table === 'new_rows' ? ['source_id', 'fact_hash', 'activity_kind_id', 'row_json'] : ['source_id', 'fact_hash', 'row_json'], $values);
    }

    private function decisions(J6RestoreStore $store, int $supplierId, int $draftId, bool $oldKnown, bool $postureChanged,
        array $old, array $new, array $locked): void
    {
        $after = '';
        do {
            $rows = $store->rows("SELECT d.source_id,d.payload_json,d.period_record_id," . self::PERIOD_RECORD_DECISION . ",o.fact_hash AS old_hash,o.row_json AS old_row,n.fact_hash AS new_hash,n.row_json AS new_row
                FROM nonprofit_tax_draft_decisions d
                LEFT JOIN {old_rows} o ON o.source_id=d.source_id
                LEFT JOIN {new_rows} n ON n.source_id=d.source_id
                WHERE d.supplier_id=? AND d.draft_id=? AND d.source_id>? ORDER BY d.source_id LIMIT 500", [$supplierId, $draftId, $after]);
            $classes = $proposals = $blocking = [];
            $receipts = $this->receipts($store, $supplierId, $draftId, $rows);
            foreach ($rows as $row) {
                $after = (string) $row['source_id'];
                $payload = json_decode((string) $row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                $current = $row['new_row'] === null ? null : json_decode((string) $row['new_row'], true, flags: JSON_THROW_ON_ERROR);
                $previous = $row['old_row'] === null ? null : json_decode((string) $row['old_row'], true, flags: JSON_THROW_ON_ERROR);
                $summary = self::summary($current ?? $previous);
                $reference = $current === null ? null : J6AuthoritativeCalculator::receiptTestReference($current, $payload);
                $receipt = $reference === null ? null : ($receipts[$reference['receipt']] ?? null);
                [$class, $carry, $detail] = $this->classify($row, $payload, $current, $oldKnown, $postureChanged, $old, $new, $receipt);
                $detail['row'] = $summary;
                $detail['title'] = $payload['title'] ?? null;
                $kept = !$postureChanged && $row['period_record'] === 'current' && in_array($class, ['changed', 'vanished'], true);
                $carryJson = $carry === null ? null : NonprofitTaxRules::canonicalJson($carry);
                $carryHash = $carry === null ? null : NonprofitTaxRules::hash(['domain' => 'J6DRAFT.decision', 'keys' => [$after], 'payload' => $carry]);
                $classes[] = [$after, $class, $carryJson, $carryHash, NonprofitTaxRules::canonicalJson($detail)];
                if (!$kept && !in_array($class, ['carried', 'carried_result_changed'], true)) {
                    $proposals[] = ['decision', $after, $current === null ? null : $after, $class === 'review' ? 'posture_review' : $class,
                        NonprofitTaxRules::canonicalJson($payload), NonprofitTaxRules::canonicalJson($detail + ['target_hash' => $carryHash] + self::origin($row, $postureChanged))];
                }
                $origin = (int) (($current ?? $previous)['origin']['line_id'] ?? 0);
                if ($locked !== [] && ($payload['title'] ?? null) === 'gift' && isset($locked[$origin])) {
                    $blocking[] = [$after, 'gift_election_locked', NonprofitTaxRules::canonicalJson(['row' => $summary, 'origin_line_id' => $origin,
                        'target_posture' => $new['asserted']])];
                }
            }
            if ($classes !== []) $store->insert('decisions', ['source_id', 'class', 'carry_payload', 'carry_hash', 'detail_json'], $classes);
            if ($proposals !== []) $store->insert('proposals', ['record_kind', 'record_key', 'candidate_key', 'reason', 'payload_json', 'detail_json'], $proposals);
            if ($blocking !== []) $store->insert('blocking', ['source_id', 'code', 'detail_json'], $blocking);
        } while (count($rows) === 500);
    }

    /** @return array{0: string, 1: ?array, 2: array} třída, přenášený payload (null = odebrat), podrobnosti */
    private function classify(array $row, array $payload, ?array $current, bool $oldKnown, bool $postureChanged, array $old, array $new,
        ?array $receipt = null): array
    {
        if ($current === null) return ['vanished', null, []];
        if (!$oldKnown || $row['old_hash'] === null) return ['unverified', null, []];
        if (!hash_equals((string) $row['old_hash'], (string) $row['new_hash'])) return ['changed', null, []];
        if (!$postureChanged) return ['carried', $payload, []];
        $split = NonprofitTaxDecisionFields::split($payload);
        if ($split['review'] !== []) {
            // Volby se nepřenesou samy; náhled obnovy ale ukáže, zda by původní rozhodnutí cílové postavení
            // připustilo a s jakým výsledkem (např. titul SVJ po změně postavení).
            return ['review', $split['facts'] === [] ? null : $split['facts'], ['review_fields' => $split['review'],
                'before' => self::result($current, $payload, $old, $receipt), 'after' => self::result($current, $payload, $new, $receipt)]];
        }
        $before = self::result($current, $payload, $old, $receipt);
        $after = self::result($current, $payload, $new, $receipt);
        if (isset($after['error'])) return ['invalid', null, ['message' => $after['error']]];
        $detail = ['before' => $before, 'after' => $after];
        return [$before === $after ? 'carried' : 'carried_result_changed', $payload, $before === $after ? [] : $detail];
    }

    /**
     * Výsledek řádku podle pravidel výpočtu (SSOT), nebo chyba pravidel. Zúčtování daru převezme výsledek ročního testu
     * přijetí v témže konceptu jako výpočet ({@see J6AuthoritativeCalculator::classifyDecisionBeforeTest()}).
     *
     * @param ?array{0: array<string,mixed>, 1: array<string,mixed>} $receipt řádek podkladu a rozhodnutí přijetí v konceptu
     */
    private static function result(array $source, array $decision, array $posture, ?array $receipt = null): array
    {
        try {
            $classified = J6AuthoritativeCalculator::classifyDecisionBeforeTest($source, $decision, $posture['profile'], $posture['manual'],
                $posture['asserted'], $receipt);
            return ['regime' => $classified['classification']['regime'], 'method' => $classified['classification']['method'],
                'deductible_cents' => $classified['deductible_cents']];
        } catch (NonprofitTaxAssessmentException $error) {
            return ['error' => $error->getMessage()];
        }
    }

    /**
     * Přijetí, na která odkazují zúčtování dávky rozhodnutí ({@see J6AuthoritativeCalculator::receiptTestReference()}):
     * řádek nového podkladu a rozhodnutí v konceptu, jedním dotazem pro dávku. Jen z nového podkladu jako výpočet: přijetí,
     * které nový podklad nemá (např. odúčtované po vytvoření konceptu), výpočet mezi přijetími v ročním testu nenajde.
     *
     * @param list<array<string,mixed>> $rows dávka rozhodnutí (nejvýše 500)
     * @return array<string, array{0: array<string,mixed>, 1: array<string,mixed>}> `line:<id>` => [řádek, rozhodnutí]
     */
    private function receipts(J6RestoreStore $store, int $supplierId, int $draftId, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row['new_row'] === null) continue;
            $reference = J6AuthoritativeCalculator::receiptTestReference(json_decode((string) $row['new_row'], true, flags: JSON_THROW_ON_ERROR),
                json_decode((string) $row['payload_json'], true, flags: JSON_THROW_ON_ERROR));
            if ($reference !== null) $ids[$reference['receipt']] = true;
        }
        if ($ids === []) return [];
        $found = $store->rows("SELECT d.source_id,d.payload_json,n.row_json
            FROM nonprofit_tax_draft_decisions d
            JOIN {new_rows} n ON n.source_id=d.source_id
            WHERE d.supplier_id=? AND d.draft_id=? AND d.source_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')',
            [$supplierId, $draftId, ...array_map('strval', array_keys($ids))]);
        $out = [];
        foreach ($found as $receipt) {
            $out[(string) $receipt['source_id']] = [json_decode((string) $receipt['row_json'], true, flags: JSON_THROW_ON_ERROR),
                json_decode((string) $receipt['payload_json'], true, flags: JSON_THROW_ON_ERROR)];
        }
        return $out;
    }

    /** Souhrn řádku podkladu pro náhled obnovy a návrhy přenosu. */
    public static function summary(?array $row): ?array
    {
        if ($row === null) return null;
        return ['line_id' => $row['line_id'] ?? null, 'account_code' => $row['account_code'] ?? null, 'date' => $row['date'] ?? null,
            'kind' => $row['kind'] ?? null, 'amount_cents' => $row['amount_cents'] ?? null, 'activity_kind_id' => $row['activity_kind_id'] ?? null];
    }

    private function activities(J6RestoreStore $store, int $supplierId, int $draftId, bool $postureChanged): void
    {
        $store->run("INSERT INTO {activities}(activity_kind_id,class)
            SELECT a.activity_kind_id, CASE WHEN EXISTS(SELECT 1 FROM {new_rows} n WHERE n.activity_kind_id=a.activity_kind_id)
                THEN 'activity_carried' ELSE 'activity_vanished' END
            FROM nonprofit_tax_draft_activities a WHERE a.supplier_id=? AND a.draft_id=?", [$supplierId, $draftId]);
        $after = '';
        do {
            $rows = $store->rows("SELECT a.activity_kind_id,a.payload_json,a.period_record_id," . self::PERIOD_RECORD_ACTIVITY . " FROM nonprofit_tax_draft_activities a
                JOIN {activities} c ON c.activity_kind_id=a.activity_kind_id AND c.class='activity_vanished'
                WHERE a.supplier_id=? AND a.draft_id=? AND a.activity_kind_id>? ORDER BY a.activity_kind_id LIMIT 500", [$supplierId, $draftId, $after]);
            $proposals = [];
            foreach ($rows as $row) {
                $after = (string) $row['activity_kind_id'];
                if (!$postureChanged && $row['period_record'] === 'current') continue;
                $proposals[] = ['activity', $after, null, 'activity_vanished', (string) $row['payload_json'], NonprofitTaxRules::canonicalJson(['target_hash' => null] + self::origin($row, $postureChanged))];
            }
            if ($proposals !== []) $store->insert('proposals', ['record_kind', 'record_key', 'candidate_key', 'reason', 'payload_json', 'detail_json'], $proposals);
        } while (count($rows) === 500);
    }

    /**
     * Fond se převezme celý, když je každý člen z období převzatý beze změny (třída carried: shodný podklad
     * a rozhodnutí se stejným výsledkem i podle cílového postavení). Platí i při změně postavení: složení
     * fondu je skutečnost, jeho použitelnost určují rozhodnutí členů. Nerozhodnutý člen z období fond při změně
     * postavení blokuje (jeho výchozí zařazení se podle nového postavení může změnit). Člen, který ve starém snímku
     * konceptu nebyl (zdroj z dřívějšího období), fond neblokuje.
     */
    private function pools(J6RestoreStore $store, int $supplierId, int $draftId, bool $oldKnown, bool $postureChanged): void
    {
        $carry = $oldKnown ? 1 : 0;
        $store->run("INSERT INTO {pools}(pool_kind,anchor,class)
            SELECT p.pool_kind,p.anchor,
                CASE WHEN ? = 1 AND NOT EXISTS(
                    SELECT 1 FROM nonprofit_tax_draft_funding_members m
                    JOIN {old_rows} o ON o.source_id=m.member_id
                    LEFT JOIN {new_rows} n ON n.source_id=m.member_id
                    LEFT JOIN {decisions} c ON c.source_id=m.member_id
                    WHERE m.supplier_id=p.supplier_id AND m.draft_id=p.draft_id AND m.pool_kind=p.pool_kind AND m.anchor=p.anchor
                      AND (n.source_id IS NULL OR n.fact_hash<>o.fact_hash OR (c.source_id IS NOT NULL AND c.class<>'carried')
                        OR (c.source_id IS NULL AND ? = 1)))
                THEN 'pool_carried' ELSE 'pool_review' END
            FROM nonprofit_tax_draft_funding_pools p WHERE p.supplier_id=? AND p.draft_id=?", [$carry, $postureChanged ? 1 : 0, $supplierId, $draftId]);
        $after = ['', ''];
        do {
            $rows = $store->rows("SELECT p.pool_kind,p.anchor,p.payload_json,p.period_record_id," . self::PERIOD_RECORD_POOL . " FROM nonprofit_tax_draft_funding_pools p
                JOIN {pools} c ON c.pool_kind=p.pool_kind AND c.anchor=p.anchor AND c.class='pool_review'
                WHERE p.supplier_id=? AND p.draft_id=? AND (p.pool_kind>? OR (p.pool_kind=? AND p.anchor>?))
                ORDER BY p.pool_kind,p.anchor LIMIT 100", [$supplierId, $draftId, $after[0], $after[0], $after[1]]);
            $proposals = $members = [];
            if ($rows !== []) {
                $marks = implode(',', array_fill(0, count($rows), '(?,?)'));
                $stmt = $this->db->pdo()->prepare("SELECT pool_kind,anchor,member_id FROM nonprofit_tax_draft_funding_members
                    WHERE supplier_id=? AND draft_id=? AND (pool_kind,anchor) IN ({$marks}) ORDER BY pool_kind,anchor,member_id");
                $stmt->execute([$supplierId, $draftId, ...array_merge(...array_map(static fn (array $row): array => [$row['pool_kind'], $row['anchor']], $rows))]);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $member) $members[$member['pool_kind'] . '|' . $member['anchor']][] = $member['member_id'];
            }
            foreach ($rows as $row) {
                $after = [(string) $row['pool_kind'], (string) $row['anchor']];
                if (self::keptForPeriod($row, $oldKnown, $postureChanged)) continue;
                $key = $after[0] . '|' . $after[1];
                $proposals[] = ['pool', $key, $key, $postureChanged ? 'posture_review' : ($oldKnown ? 'pool_member_changed' : 'unverified'),
                    NonprofitTaxRules::canonicalJson(['payload' => json_decode((string) $row['payload_json'], true, flags: JSON_THROW_ON_ERROR),
                        'members' => $members[$key] ?? []]), NonprofitTaxRules::canonicalJson(['target_hash' => null] + self::origin($row, $postureChanged))];
            }
            if ($proposals !== []) $store->insert('proposals', ['record_kind', 'record_key', 'candidate_key', 'reason', 'payload_json', 'detail_json'], $proposals);
        } while (count($rows) === 100);
    }

    /**
     * Vazba se převezme, když jsou převzaté oba řádky z období (i při změně postavení jen se stejným výsledkem,
     * takže uznatelná část financovaného nákladu platí dál) a fondy, do kterých zdroj (výnosový fond)
     * a náklad (nákladový fond) patří.
     */
    private function links(J6RestoreStore $store, int $supplierId, int $draftId, bool $oldKnown, bool $postureChanged): void
    {
        $carry = $oldKnown ? 1 : 0;
        $store->run("INSERT INTO {links}(source_id,cost_id,class)
            SELECT l.source_id,l.cost_id,
                CASE WHEN ? = 1
                    AND NOT EXISTS(SELECT 1 FROM {old_rows} o LEFT JOIN {new_rows} n ON n.source_id=o.source_id
                        LEFT JOIN {decisions} c ON c.source_id=o.source_id
                        WHERE o.source_id IN (l.source_id,l.cost_id)
                          AND (n.source_id IS NULL OR n.fact_hash<>o.fact_hash OR (c.source_id IS NOT NULL AND c.class<>'carried')
                            OR (c.source_id IS NULL AND ? = 1)))
                    AND NOT EXISTS(SELECT 1 FROM nonprofit_tax_draft_funding_members m JOIN {pools} p ON p.pool_kind=m.pool_kind AND p.anchor=m.anchor
                        WHERE m.supplier_id=l.supplier_id AND m.draft_id=l.draft_id AND m.member_id=l.cost_id AND m.pool_kind='expense' AND p.class<>'pool_carried')
                    AND NOT EXISTS(SELECT 1 FROM nonprofit_tax_draft_funding_members m JOIN {pools} p ON p.pool_kind=m.pool_kind AND p.anchor=m.anchor
                        WHERE m.supplier_id=l.supplier_id AND m.draft_id=l.draft_id AND m.member_id=l.source_id AND m.pool_kind='revenue' AND p.class<>'pool_carried')
                THEN 'link_carried' ELSE 'link_review' END
            FROM nonprofit_tax_draft_funding_links l WHERE l.supplier_id=? AND l.draft_id=?", [$carry, $postureChanged ? 1 : 0, $supplierId, $draftId]);
        $after = ['', ''];
        do {
            $rows = $store->rows("SELECT l.source_id,l.cost_id,l.payload_json,l.period_record_id," . self::PERIOD_RECORD_LINK . " FROM nonprofit_tax_draft_funding_links l
                JOIN {links} c ON c.source_id=l.source_id AND c.cost_id=l.cost_id AND c.class='link_review'
                WHERE l.supplier_id=? AND l.draft_id=? AND (l.source_id>? OR (l.source_id=? AND l.cost_id>?))
                ORDER BY l.source_id,l.cost_id LIMIT 500", [$supplierId, $draftId, $after[0], $after[0], $after[1]]);
            $proposals = [];
            foreach ($rows as $row) {
                $after = [(string) $row['source_id'], (string) $row['cost_id']];
                if (self::keptForPeriod($row, $oldKnown, $postureChanged)) continue;
                $key = $after[0] . '|' . $after[1];
                $proposals[] = ['link', $key, $key, $postureChanged ? 'posture_review' : ($oldKnown ? 'link_endpoint_changed' : 'unverified'), (string) $row['payload_json'], NonprofitTaxRules::canonicalJson(['target_hash' => null] + self::origin($row, $postureChanged))];
            }
            if ($proposals !== []) $store->insert('proposals', ['record_kind', 'record_key', 'candidate_key', 'reason', 'payload_json', 'detail_json'], $proposals);
        } while (count($rows) === 500);
    }

    /** Nepřevzatý fond nebo vazba, jejichž obsah drží platná verze uložená k období; návrh pak nemají, stejně jako rozhodnutí. */
    private static function keptForPeriod(array $row, bool $oldKnown, bool $postureChanged): bool
    {
        return $oldKnown && !$postureChanged && $row['period_record'] === 'current';
    }

    /** Původ návrhu v rozhodnutích období; jeho dnešní stav doplní až čtení návrhů. Pro jiné postavení uložené rozhodnutí neplatí. */
    private static function origin(array $row, bool $postureChanged): array
    {
        return $postureChanged || $row['period_record_id'] === null ? [] : ['period_record_id' => (int) $row['period_record_id']];
    }

    private function counts(J6RestoreStore $store): array
    {
        $counts = array_fill_keys(self::PAGE_KINDS, 0);
        foreach ($store->rows('SELECT class,COUNT(*) AS c FROM {decisions} GROUP BY class') as $row) $counts[$row['class']] = (int) $row['c'];
        foreach (['activities', 'pools', 'links'] as $table) {
            foreach ($store->rows("SELECT class,COUNT(*) AS c FROM {{$table}} GROUP BY class") as $row) $counts[$row['class']] = (int) $row['c'];
        }
        $counts['new'] = (int) $store->scalar('SELECT COUNT(*) FROM {new_rows} n LEFT JOIN {decisions} d ON d.source_id=n.source_id WHERE d.source_id IS NULL');
        $counts['blocking'] = (int) $store->scalar('SELECT COUNT(*) FROM {blocking}');
        $counts['proposals'] = (int) $store->scalar('SELECT COUNT(*) FROM {proposals}');
        // Nepřevzaté záznamy bez návrhu: jejich obsah drží platná verze uložená k období.
        $proposed = array_column($store->rows('SELECT record_kind,COUNT(*) AS c FROM {proposals} GROUP BY record_kind'), 'c', 'record_kind');
        $counts['period_kept'] = $counts['review'] + $counts['invalid'] + $counts['changed'] + $counts['vanished'] + $counts['unverified']
            - (int) ($proposed['decision'] ?? 0) + $counts['activity_vanished'] - (int) ($proposed['activity'] ?? 0)
            + $counts['pool_review'] - (int) ($proposed['pool'] ?? 0) + $counts['link_review'] - (int) ($proposed['link'] ?? 0);
        return $counts;
    }

    /** Otisk plánu: kontext obnovy a seřazený obsah tříd i návrhů (náhled a obnova musí dát stejný). */
    private function planHash(J6RestoreStore $store, array $context): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, NonprofitTaxRules::canonicalJson(['domain' => 'J6RESTORE.plan.v1', 'context' => $context]));
        // Stránky po klíči tabulky (PK), aby se dočasné tabulky neprocházely znovu pro každou stránku.
        foreach ([
            ['{decisions}', ['source_id'], "class,COALESCE(carry_hash,'') AS h"],
            ['{activities}', ['activity_kind_id'], "class,'' AS h"],
            ['{pools}', ['pool_kind', 'anchor'], "class,'' AS h"],
            ['{links}', ['source_id', 'cost_id'], "class,'' AS h"],
            ['{proposals}', ['record_kind', 'record_key'], "reason AS class,SHA2(CONCAT(COALESCE(candidate_key,''),'|',payload_json),256) AS h"],
            ['{blocking}', ['source_id'], "code AS class,'' AS h"],
        ] as [$table, $keys, $columns]) {
            foreach (self::keysetPages($store, $table, $keys, $columns) as $row) {
                $key = implode('|', array_map(static fn (string $column): string => (string) $row[$column], $keys));
                hash_update($hash, $key . "\x1F" . $row['class'] . "\x1F" . $row['h'] . "\x1E");
            }
            hash_update($hash, "\x1D");
        }
        return hash_final($hash);
    }

    /**
     * Řádky dočasné tabulky plánu v pořadí jejího klíče, po stránkách přes kurzor n-tice klíče.
     *
     * @param list<string> $keys sloupce primárního klíče v pořadí
     * @return iterable<array<string,mixed>>
     */
    public static function keysetPages(J6RestoreStore $store, string $table, array $keys, string $columns, string $where = '1', array $params = []): iterable
    {
        $after = null;
        do {
            $cursor = '';
            $values = $params;
            if ($after !== null) {
                $parts = [];
                foreach ($keys as $index => $key) {
                    $equal = array_slice($keys, 0, $index);
                    $parts[] = '(' . implode(' AND ', [...array_map(static fn (string $column): string => $column . '=?', $equal), $key . '>?']) . ')';
                    foreach ($equal as $column) $values[] = $after[$column];
                    $values[] = $after[$key];
                }
                $cursor = ' AND (' . implode(' OR ', $parts) . ')';
            }
            $rows = $store->rows('SELECT ' . implode(',', $keys) . ',' . $columns . " FROM {$table} WHERE ({$where}){$cursor} ORDER BY " . implode(',', $keys) . ' LIMIT 500', $values);
            foreach ($rows as $row) {
                $after = $row;
                yield $row;
            }
        } while (count($rows) === 500);
    }
}
