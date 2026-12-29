<?php

declare(strict_types=1);

namespace MyInvoice\Service;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\LoggingPdo;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Nonprofit\Membership\MembershipErasureService;

/**
 * Zřetězení auditní stopy hashem — § 33a ZoÚ.
 *
 * `activity_log` byla běžná tabulka: `JournalIntegrityService` sice hlídá nekonzistence
 * deníku, ale přepsání SAMOTNÉHO LOGU nezjistí. Každý nový záznam proto nese hash svého
 * obsahu zřetězený s hashem předchozího; změna nebo smazání kteréhokoli záznamu tím
 * rozbije všechny následující.
 *
 * ── Hranice toho, co to dokáže ──────────────────────────────────────────────────────
 * Nechrání to před útočníkem, který má právo zápisu a přepočítá celý řetěz znovu. Proti
 * tomu pomáhá až kotva mimo databázi (pravidelný export otisku, podepsaná záloha). Řetěz
 * dělá zásah PROKAZATELNÝM, ne nemožným — a tvrdit víc by bylo horší než netvrdit nic.
 *
 * ── Proč se historie nedopočítává ───────────────────────────────────────────────────
 * Záznamy z doby před zavedením řetězu zůstávají bez hashe. Dopočítat je zpětně by
 * vytvořilo řetěz, který nedokazuje nic — hash spočtený dnes nad daty, která mohla být
 * kdykoli změněna, jen dodává zdání důvěryhodnosti. {@see verify()} proto historii
 * výslovně odlišuje od chráněné části.
 *
 * ── Proč se pečetí až po commitu ────────────────────────────────────────────────────
 * Záznam vzniká v téže transakci jako zapisovaná mutace a s ní i zaniká, takže stopa
 * nemá díru u provedené změny ani článek u změny vrácené. Hlava řetězu je ale jeden
 * řádek pro celou instanci: dokud se zamykala uvnitř obchodní transakce, řadily se za
 * ni všechny auditované zápisy instance a pod REPEATABLE READ se snapshot isolation
 * končily chybou 1020 (vystavené faktury zůstávaly nezaúčtované). Hash proto doplní až
 * krátká samostatná transakce po commitu ({@see sealPending()}); pořadí řetězu určuje
 * `seal_seq`, ne `id`. Mezi commitem a zapečetěním je záznam bez hashe — normálně
 * milisekundy, po pádu procesu do dalšího pečetění (kterýkoli další zápis, cron).
 *
 * ── Retence ve spravovaném provozu ──────────────────────────────────────────────────
 * Na spravované instanci se stopa drží jen omezeně dlouho ({@see prune()}). Smazaný
 * začátek řetězu tím přestává být prokazatelný: `verify()` od hranice promazání
 * nekontroluje návaznost na předchozí článek, obsah ponechaných záznamů ano.
 */
final class ActivityLogHashChain
{
    /** Sloupce vstupující do hashe. Pořadí je součást definice — změna rozbije řetěz. */
    private const HASHED_COLUMNS = [
        'id', 'supplier_id', 'user_id', 'action', 'entity_type', 'entity_id',
        'payload', 'ip', 'user_agent', 'created_at',
    ];

    /**
     * Akce, které retence nemaže. Nejsou jen historií: aplikace z nich čte stav
     * (ručně upravený popis zápisu, automatické zaúčtování, ruční změna úhrady,
     * storno, přeúčtování, kurzový rozdíl převodu) a odeslané e-maily jsou doklad
     * o doručení dokladu. Smazáním by se změnilo chování, ne jen délka historie.
     * Opravy členské evidence (smazání člena, oprava kontaktu a čísla) jinou stopu
     * nemají; zrušení revize je sice v řetězu revizí, audit nese autora a IP.
     */
    public const RETAINED_ACTIONS = [
        'accounting.auto_posted',
        'bank_match.auto_posted',
        'accounting.description_edited',
        'accounting.reposted',
        'journal_entry.reposted',
        'accounting.reversed',
        'purchase_invoice.transitioned',
        'purchase_invoice.paid_decision',
        'bank_transfer.fx_residual',
        'invoice.sent',
        'invoice.send_failed',
        'invoice.reminder_sent',
        'invoice.reminder_failed',
        'invoice.approval_reminder_sent',
        'invoice.approval_reminder_failed',
        'invoice.payment_thanks_sent',
        'invoice.payment_thanks_failed',
        'recurring.reminder_sent',
        'recurring.reminder_failed',
        'nonprofit_membership_member_update',
        'nonprofit_membership_member_delete',
        'nonprofit_membership_revision_void',
        // Atestace redakce ({@see redact()}); bez ní by verify() redigovaný záznam nepřijal.
        self::REDACTION_ACTION,
        // Výmaz osobních údajů členů (#321, krok 10): kdo návrh sestavil, schválil a provedl, a kotva
        // pečetí, proti které se ověřují zapečetěné záznamy (MembershipErasureAnchor).
        'nonprofit_membership_erasure_created',
        'nonprofit_membership_erasure_approved',
        'nonprofit_membership_erasure_revoked',
        'nonprofit_membership_erasure_rejected',
        'nonprofit_membership_erasure_executed',
        'nonprofit_membership_erasure_sealed',
    ];

    /** Článek řetězu, který zapisuje každou redakci auditního záznamu. */
    public const REDACTION_ACTION = 'activity_log.redacted';

    /**
     * Akce, jejichž payload smí přepsat schválený výmaz osobních údajů ({@see redact()}).
     * Jen auditní stopa oprav členské evidence (#321, krok 7), která nese členské číslo, kontakt
     * a volný důvod, a založení a úprava kontaktu, který výmaz člena anonymizoval (název, IČO,
     * e-mailové kontakty). Po výmazu nesmí osobní údaj držet dál. Jiné akce redigovat nejde.
     */
    public const REDACTABLE_ACTIONS = [
        'nonprofit_membership_member_update',
        'nonprofit_membership_member_delete',
        'nonprofit_membership_revision_void',
        'client.created',
        'client.updated',
    ];

    /** Klíč `app_meta` s hranicí promazané části řetězu. */
    private const PRUNE_META_KEY = 'activity_log_pruned';

    /** Kolik záznamů zapečetí jedna krátká transakce. */
    private const SEAL_BATCH = 500;

    /** Kolik záznamů smaže jedna transakce retence. */
    private const PRUNE_BATCH = 2000;

    /**
     * `created_at` je TIMESTAMP, takže ho MariaDB renderuje podle zóny SESSION —
     * táž řádka vrátí jiný řetězec, jakmile se zóna zapečeťujícího a ověřujícího
     * spojení liší. To se dělo: `Connection` připínala session na PEVNÝ offset
     * (`date('P')`), takže po přechodu na zimní čas se všechny letní záznamy
     * renderovaly o hodinu jinak a `verify()` je hlásil jako pozměněné — auditní
     * stopa tvrdila, že s ní někdo manipuloval. Do hashe proto vstupuje hodnota
     * převedená do UTC, která je na zóně spojení nezávislá.
     *
     * `COALESCE` je pojistka pro session se zónou `SYSTEM`, nad kterou `CONVERT_TZ`
     * vrací NULL. Bez ní by se do hashe dostala prázdná hodnota — tedy stejný otisk
     * pro záznamy s různým časem.
     */
    private const CREATED_AT_UTC_SQL =
        "DATE_FORMAT(COALESCE(CONVERT_TZ(created_at, @@session.time_zone, '+00:00'), created_at), "
        . "'%Y-%m-%d %H:%i:%s') AS created_at";

    private ?int $watermark = null;
    private bool $watermarkResolved = false;
    private bool $sealing = false;
    private bool $shutdownSweep = false;

    public function __construct(private readonly Connection $db) {}

    /**
     * Seznam sloupců do SELECTu — `created_at` kanonizovaný do UTC, ostatní tak, jak jsou.
     */
    private static function selectList(): string
    {
        $columns = [];
        foreach (self::HASHED_COLUMNS as $col) {
            $columns[] = $col === 'created_at' ? self::CREATED_AT_UTC_SQL : $col;
        }

        return implode(', ', $columns);
    }

    public function isAvailable(): bool
    {
        return $this->db->hasColumn('activity_log', 'hash');
    }

    /** Pečetí se po commitu (migrace 2055)? */
    private function isDeferred(): bool
    {
        return $this->db->hasColumn('activity_log', 'seal_seq')
            && $this->db->hasColumn('activity_log_chain_head', 'deferred_from_id');
    }

    /**
     * Zapečetí čerstvě vložený záznam: mimo transakci hned, v transakci až po jejím
     * commitu. Hlavu řetězu obchodní transakce nezamyká, takže souběžné zápisy na ni
     * nečekají a pod snapshot isolation nekončí chybou 1020.
     */
    public function seal(int $id): void
    {
        $this->sealMany([$id]);
    }

    /** @param list<int> $ids */
    public function sealMany(array $ids): void
    {
        if ($ids === [] || !$this->isAvailable()) {
            return;
        }
        if (!$this->isDeferred()) {
            foreach ($ids as $id) {
                $this->sealInTransaction($id);
            }
            return;
        }
        $pdo = $this->db->pdo();
        if ($pdo instanceof LoggingPdo) {
            $pdo->afterCommit(self::class, function (): void {
                $this->sealPending();
            });
            return;
        }
        if (!$pdo->inTransaction()) {
            $this->sealPending();
            return;
        }
        // Spojení bez háčku po commitu: dopečetí se na konci procesu, jinak dalším zápisem.
        if (!$this->shutdownSweep) {
            $this->shutdownSweep = true;
            register_shutdown_function(function (): void {
                $this->sealPending();
            });
        }
    }

    /**
     * Zapečetí všechny commitnuté záznamy bez hashe od hranice `deferred_from_id`,
     * v pořadí id, každou dávku ve vlastní krátké transakci pod zámkem hlavy.
     *
     * READ COMMITTED: zámek hlavy čte poslední commitnutou verzi (pod REPEATABLE READ
     * by tu vznikla táž 1020) a nezacommitované záznamy cizích transakcí nejsou vidět,
     * zapečetí je až jejich vlastní commit. Uvnitř cizí transakce nedělá nic.
     *
     * @return int počet zapečetěných záznamů
     */
    public function sealPending(): int
    {
        if ($this->sealing || !$this->isAvailable() || !$this->isDeferred()) {
            return 0;
        }
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return 0;
        }

        $this->sealing = true;
        try {
            $sealed = 0;
            do {
                $batch = TransactionFailure::retrying($pdo, fn (): int => $this->sealBatch($pdo));
                $sealed += $batch;
            } while ($batch === self::SEAL_BATCH);

            return $sealed;
        } finally {
            $this->sealing = false;
        }
    }

    private function sealBatch(\PDO $pdo): int
    {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            $head = $pdo->query(
                'SELECT last_hash, last_seq, deferred_from_id FROM activity_log_chain_head WHERE id = 1 FOR UPDATE'
            )->fetch(\PDO::FETCH_ASSOC);
            if ($head === false || $head['deferred_from_id'] === null) {
                $pdo->commit();
                return 0;
            }

            // Zamykající čtení se SKIP LOCKED: řádek, který právě drží redakce ({@see redact()}) do commitu výmazu,
            // se přeskočí a zapečetí dalším během nad redigovaným obsahem. Prosté čtení by vzalo původní payload
            // a UPDATE by po čekání na redakci zapečetil obsah, který už v řádku není. Čekat (bez SKIP LOCKED) nejde:
            // pečetění by se řadilo za každou nedokončenou obchodní transakci. Pořadí pečetí na id nezávisí.
            $rows = $pdo->prepare(
                'SELECT ' . self::selectList() . ' FROM activity_log
                  WHERE hash IS NULL AND id >= ? ORDER BY id LIMIT ' . self::SEAL_BATCH . ' FOR UPDATE SKIP LOCKED'
            );
            $rows->execute([(int) $head['deferred_from_id']]);

            $prevHash = $head['last_hash'] === null ? null : (string) $head['last_hash'];
            $seq = (int) $head['last_seq'];
            $lastId = null;
            $count = 0;
            $update = $pdo->prepare('UPDATE activity_log SET prev_hash = ?, hash = ?, seal_seq = ? WHERE id = ? AND hash IS NULL');
            foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $hash = self::hashOf($row, $prevHash);
                $update->execute([$prevHash, $hash, ++$seq, (int) $row['id']]);
                $prevHash = $hash;
                $lastId = (int) $row['id'];
                $count++;
            }
            if ($count > 0) {
                $pdo->prepare('UPDATE activity_log_chain_head SET last_id = ?, last_hash = ?, last_seq = ? WHERE id = 1')
                    ->execute([$lastId, $prevHash, $seq]);
            }
            $pdo->commit();

            return $count;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Pečetění uvnitř zapisující transakce — instalace bez migrace 2055.
     *
     * Předchozí článek se čte pod zámkem: bez něj by dvě souběžné transakce přečetly týž
     * `prev_hash` a řetěz by se rozvětvil. Zamyká se jeden známý řádek hlavy řetězu
     * (`activity_log_chain_head`, migrace 1171), ne poslední záznam přes
     * `ORDER BY id DESC LIMIT 1`: ten dotaz bral gap locky a končil deadlockem 1213.
     */
    private function sealInTransaction(int $id): void
    {
        $pdo = $this->db->pdo();
        $inTx = $pdo->inTransaction();
        $useHead = $this->db->hasColumn('activity_log_chain_head', 'last_hash');

        if ($useHead) {
            $prevStmt = $pdo->prepare(
                'SELECT last_hash FROM activity_log_chain_head WHERE id = 1'
                . ($inTx ? ' FOR UPDATE' : '')
            );
            $prevStmt->execute();
        } else {
            // Fallback pro instalaci bez migrace 1171 — chová se jako dřív, včetně
            // rizika deadlocku. Tiše NEPŘESKAKUJE: bez `prev_hash` by se řetěz přerušil.
            $prevStmt = $pdo->prepare(
                'SELECT hash FROM activity_log
                  WHERE id < ? AND hash IS NOT NULL
               ORDER BY id DESC LIMIT 1' . ($inTx ? ' FOR UPDATE' : '')
            );
            $prevStmt->execute([$id]);
        }
        $prev = $prevStmt->fetchColumn();
        $prevHash = $prev === false || $prev === null ? null : (string) $prev;

        $rowStmt = $pdo->prepare(
            'SELECT ' . self::selectList() . ' FROM activity_log WHERE id = ?'
        );
        $rowStmt->execute([$id]);
        $row = $rowStmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return;
        }

        $hash = self::hashOf($row, $prevHash);
        $pdo->prepare('UPDATE activity_log SET prev_hash = ?, hash = ? WHERE id = ?')
            ->execute([$prevHash, $hash, $id]);

        if ($useHead) {
            // Posun hlavy je součástí TÉŽE transakce jako zapečetění — kdyby se rozešly,
            // ukazovala by hlava na článek, který po rollbacku neexistuje.
            $pdo->prepare('UPDATE activity_log_chain_head SET last_id = ?, last_hash = ? WHERE id = 1')
                ->execute([$id, $hash]);
        }
    }

    /**
     * Ověří zapečetěný řetěz v pořadí zapečetění.
     *
     * `$fromId` omezí ověření na úsek od daného záznamu. Používá se v testech, kde do
     * `activity_log` zapisují i jiné testy v transakcích, které se rollbacknou — článek,
     * na který mezitím navázal jiný, pak zmizí a globální ověření by hlásilo porušení
     * tam, kde v reálném provozu žádné není. Produkční ověření běží bez omezení.
     *
     * `pending` = commitnuté záznamy, které na zapečetění teprve čekají (nad hranicí
     * `deferred_from_id`); nejsou porušením ani nechráněnou historií.
     *
     * @return array{
     *   checked:int, unprotected:int, pending:int, first_protected_id:?int,
     *   broken:list<array{id:int, reason:string}>, ok:bool
     * }
     */
    public function verify(?int $fromId = null): array
    {
        if (!$this->isAvailable()) {
            return ['checked' => 0, 'unprotected' => 0, 'pending' => 0, 'first_protected_id' => null, 'broken' => [], 'ok' => true];
        }
        $pdo = $this->db->pdo();
        $deferred = $this->isDeferred();

        $where = $fromId === null ? '' : ' AND id >= ' . (int) $fromId;
        $deferredFrom = $deferred
            ? $pdo->query('SELECT deferred_from_id FROM activity_log_chain_head WHERE id = 1')->fetchColumn()
            : false;
        $deferredFrom = $deferredFrom === false || $deferredFrom === null ? null : (int) $deferredFrom;
        $unprotectedWhere = $deferredFrom === null ? '' : ' AND id < ' . $deferredFrom;
        $unprotected = (int) $pdo->query('SELECT COUNT(*) FROM activity_log WHERE hash IS NULL' . $where . $unprotectedWhere)->fetchColumn();
        $pending = $deferredFrom === null
            ? 0
            : (int) $pdo->query('SELECT COUNT(*) FROM activity_log WHERE hash IS NULL AND id >= ' . $deferredFrom . $where)->fetchColumn();

        $chainWhere = $where;
        if ($deferred && $fromId !== null) {
            $fromSeq = $pdo->query('SELECT seal_seq FROM activity_log WHERE id = ' . (int) $fromId)->fetchColumn();
            if ($fromSeq !== false && $fromSeq !== null) {
                $chainWhere = ' AND seal_seq >= ' . (int) $fromSeq;
            }
        }
        $redactions = $this->db->hasTable('activity_log_redactions')
            ? ', (SELECT r.redacted_digest FROM activity_log_redactions r WHERE r.activity_log_id = activity_log.id) AS redacted_digest'
              . ', (SELECT r.source FROM activity_log_redactions r WHERE r.activity_log_id = activity_log.id) AS redaction_source'
              . ', (SELECT r.source_id FROM activity_log_redactions r WHERE r.activity_log_id = activity_log.id) AS redaction_source_id'
            : ', NULL AS redacted_digest, NULL AS redaction_source, NULL AS redaction_source_id';
        $stmt = $pdo->query(
            'SELECT ' . self::selectList() . ', prev_hash, hash' . ($deferred ? ', seal_seq' : '') . $redactions . '
               FROM activity_log WHERE hash IS NOT NULL' . $chainWhere
            . ($deferred ? ' ORDER BY seal_seq, id' : ' ORDER BY id')
        );

        $prunedBelow = $deferred ? ($this->pruneMark()['below_seq'] ?? null) : null;
        $attestations = null;
        $erasures = null;
        $pastPruned = false;
        $checked = 0;
        $firstId = null;
        $broken = [];
        $expectedPrev = null;

        foreach ($stmt as $row) {
            $id = (int) $row['id'];
            $firstId ??= $id;
            $checked++;

            // V promazané části a u prvního článku za ní předchůdce chybí záměrně.
            $linkKnown = true;
            if ($prunedBelow !== null && $row['seal_seq'] !== null) {
                if ((int) $row['seal_seq'] < $prunedBelow) {
                    $linkKnown = false;
                } elseif (!$pastPruned) {
                    $pastPruned = true;
                    $linkKnown = false;
                }
            }

            // Prvnímu článku se předchozí hash neověřuje — žádný nemá.
            if ($checked > 1 && $linkKnown && (string) ($row['prev_hash'] ?? '') !== (string) $expectedPrev) {
                $broken[] = ['id' => $id, 'reason' => 'navazuje na jiný záznam, než na který má (řetěz přerušen)'];
            }

            $data = array_intersect_key($row, array_flip(self::HASHED_COLUMNS));
            $prevOfRow = $row['prev_hash'] !== null ? (string) $row['prev_hash'] : null;
            // Redigovaný záznam (schválený výmaz osobních údajů) drží původní hash, na který řetěz
            // navazuje; obsah dokládá otisk redakce svázaný s tímto hashem. Platí jen pro akci
            // z allowlistu a jen s atestací redakce zapsanou jako článek řetězu. Redakce musí navíc stát
            // na dokončené položce výmazu téže firmy a payload musí mít tvar, který výmaz zapisuje;
            // atestaci a otisk umí dopočítat každý, kdo může zapisovat do databáze.
            if ($row['redacted_digest'] !== null) {
                $attestations ??= $this->redactionAttestations($deferredFrom);
                $erasures ??= $this->completedErasureItems();
                $proven = in_array((string) $row['action'], self::REDACTABLE_ACTIONS, true)
                    && $row['redaction_source'] === MembershipErasureService::REDACTION_SOURCE
                    && isset($erasures[(int) $row['supplier_id'] . ':' . (int) $row['redaction_source_id']])
                    && self::redactedPayloadShape((string) $row['action'], $row['payload'])
                    && is_string($attestations[$id] ?? null)
                    && hash_equals((string) $attestations[$id], (string) $row['redacted_digest'])
                    && hash_equals((string) $row['redacted_digest'], self::redactionDigest((string) $row['hash'], $data, $prevOfRow));
            } else {
                $proven = in_array((string) $row['hash'], $this->hashCandidates($data, $prevOfRow), true);
            }
            if (!$proven) {
                $broken[] = ['id' => $id, 'reason' => 'obsah záznamu neodpovídá jeho hashi (byl změněn)'];
            }

            $expectedPrev = (string) $row['hash'];
        }

        return [
            'checked' => $checked,
            'unprotected' => $unprotected,
            'pending' => $pending,
            'first_protected_id' => $firstId,
            'broken' => $broken,
            'ok' => $broken === [],
        ];
    }

    /**
     * Přepíše payload auditního záznamu při schváleném výmazu osobních údajů a zachová průkaznost řetězu.
     *
     * Hash záznamu se nemění: následující článek na něj navazuje a přepočet by z řetězu udělal
     * tvrzení bez důkazní hodnoty. Před přepisem se ověří, že původní obsah odpovídá hashi;
     * nový obsah pak dokládá otisk redakce svázaný s původním hashem ({@see verify()}).
     * Nezapečetěný záznam se zapečetí až nad novým obsahem, otisk redakce proto nemá.
     * Volá se jen uvnitř transakce volajícího, který drží důvod (zdroj a jeho ID) v dokladu výmazu.
     *
     * @param array<string,mixed> $payload nový payload
     */
    public function redact(int $id, array $payload, string $source, int $sourceId): void
    {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Redakce auditního záznamu musí běžet v transakci výmazu.');
        }
        // Hlava řetězu se uvnitř obchodní transakce ZÁMĚRNĚ nezamyká (pod REPEATABLE READ by redakce končila
        // chybou 1020 a řadila za sebe pečetění celé instance, viz hlavička třídy). Redigovat jde i čerstvý,
        // ještě nezapečetěný záznam (úprava kontaktu těsně před výmazem): zámek řádku níže a SKIP LOCKED
        // v sealBatch() zajistí, že pečetění zapečetí buď původní obsah před redakcí, nebo redigovaný po ní.
        $stmt = $pdo->prepare('SELECT ' . self::selectList() . ', prev_hash, hash FROM activity_log WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \RuntimeException('Auditní záznam k redakci neexistuje.');
        }
        if (!in_array((string) $row['action'], self::REDACTABLE_ACTIONS, true)) {
            throw new \LogicException('Akci ' . (string) $row['action'] . ' redigovat nejde.');
        }
        $done = $pdo->prepare('SELECT 1 FROM activity_log_redactions WHERE activity_log_id = ?');
        $done->execute([$id]);
        if ($done->fetchColumn() !== false) {
            throw new \RuntimeException('Auditní záznam už byl redigovaný.');
        }
        $data = array_intersect_key($row, array_flip(self::HASHED_COLUMNS));
        $prev = $row['prev_hash'] !== null ? (string) $row['prev_hash'] : null;
        if ($row['hash'] !== null && !in_array((string) $row['hash'], $this->hashCandidates($data, $prev), true)) {
            throw new \RuntimeException('Auditní záznam neodpovídá svému hashi, redigovat ho nejde.');
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $pdo->prepare('UPDATE activity_log SET payload = ? WHERE id = ?')->execute([$encoded, $id]);
        $digest = $row['hash'] === null ? null : self::redactionDigest((string) $row['hash'], ['payload' => $encoded] + $data, $prev);
        $pdo->prepare('INSERT INTO activity_log_redactions (activity_log_id, supplier_id, redacted_digest, source, source_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $row['supplier_id'], $digest, $source, $sourceId]);
        // Redakce je sama článkem řetězu: bez zřetězené atestace by stačil jeden UPDATE a INSERT a zásah
        // do minulého záznamu by verify() nepoznal. Takhle je každá redakce vidět v auditní stopě.
        $pdo->prepare('INSERT INTO activity_log (supplier_id, user_id, action, entity_type, entity_id, payload, ip, user_agent) VALUES (?, NULL, ?, ?, ?, ?, NULL, NULL)')
            ->execute([$row['supplier_id'], self::REDACTION_ACTION, 'activity_log', $id,
                json_encode(['redacted_action' => (string) $row['action'], 'digest' => $digest, 'source' => $source, 'source_id' => $sourceId], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        $this->seal((int) $pdo->lastInsertId());
    }

    /**
     * Atestace redakcí: id redigovaného záznamu → otisk z atestačního článku řetězu.
     *
     * @return array<int,?string>
     */
    private function redactionAttestations(?int $deferredFrom): array
    {
        // Atestace musí být zapečetěný článek za redigovaným záznamem; nezapečetěnou uznáme jen v okně
        // odloženého pečetění (nad deferred_from_id), ne v mezeře pod ním, kam by šla podstrčit napořád.
        $pending = $deferredFrom === null ? '' : ' OR id >= ' . $deferredFrom;
        $stmt = $this->db->pdo()->prepare("SELECT entity_id, payload FROM activity_log FORCE INDEX(idx_al_action)
            WHERE action = ? AND entity_type = 'activity_log' AND id > entity_id AND (hash IS NOT NULL{$pending}) ORDER BY id");
        $stmt->execute([self::REDACTION_ACTION]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $payload = json_decode((string) $row['payload'], true);
            if (is_array($payload) && array_key_exists('digest', $payload)) $out[(int) $row['entity_id']] = is_string($payload['digest']) ? $payload['digest'] : null;
        }
        return $out;
    }

    /**
     * Dokončené položky výmazu, na které odkazuje některá redakce: "firma:id položky" → true.
     * Jeden dotaz pro všechny redakce (index zdroje redakce, primární klíč položky).
     *
     * @return array<string,true>
     */
    private function completedErasureItems(): array
    {
        if (!$this->db->hasTable('nonprofit_membership_erasure_items')) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare("SELECT DISTINCT i.supplier_id, i.id FROM activity_log_redactions r
            JOIN nonprofit_membership_erasure_items i ON i.id = r.source_id
            WHERE r.source = ? AND i.outcome = 'done'");
        $stmt->execute([MembershipErasureService::REDACTION_SOURCE]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$supplier, $item]) {
            $out[(int) $supplier . ':' . (int) $item] = true;
        }
        return $out;
    }

    /**
     * Má redigovaný payload tvar, který zapisuje výmaz? Kontakt nese jen značku výmazu, auditní stopa
     * oprav člena je pevným bodem {@see MembershipErasureService::redactAuditPayload()}: jiný obsah
     * (i s dopočítaným otiskem) redakcí není.
     */
    private static function redactedPayloadShape(string $action, mixed $payload): bool
    {
        $decoded = is_string($payload) ? json_decode($payload, true) : null;
        if (!is_array($decoded)) {
            return false;
        }
        if ($action === 'client.created' || $action === 'client.updated') {
            return $decoded === ['redacted' => MembershipErasureService::REDACTED];
        }
        return MembershipErasureService::redactAuditPayload($decoded) === $decoded;
    }

    /**
     * Smaže záznamy starší než `$days` dní kromě {@see self::RETAINED_ACTIONS}.
     *
     * Jen pro spravovaný provoz (`cron-cleanup.php`). Nezapečetěné záznamy nad hranicí
     * `deferred_from_id` nechává, na článek v řetězu teprve čekají. Hranici promazání
     * zapisuje do `app_meta` v téže transakci jako mazání, takže `verify()` nikdy
     * nevidí díru bez hranice.
     *
     * `$fromId` omezí úklid na záznamy od daného id (testy, stejně jako u `verify()`).
     *
     * @return int počet smazaných záznamů
     */
    public function prune(int $days, int $fromId = 0): int
    {
        if (!$this->isAvailable() || !$this->isDeferred() || !$this->db->hasTable('app_meta')) {
            return 0;
        }
        $pdo = $this->db->pdo();
        $before = (string) $pdo->query('SELECT NOW() - INTERVAL ' . max(1, $days) . ' DAY')->fetchColumn();
        $lastOld = $this->lastIdCreatedBefore($pdo, $before, $fromId);
        if ($lastOld === null) {
            return 0;
        }
        $deferredFrom = $pdo->query('SELECT deferred_from_id FROM activity_log_chain_head WHERE id = 1')->fetchColumn();
        $unsealedBelow = $deferredFrom === false || $deferredFrom === null ? PHP_INT_MAX : (int) $deferredFrom;

        $keep = implode(',', array_fill(0, count(self::RETAINED_ACTIONS), '?'));
        $select = $pdo->prepare(
            "SELECT id, seal_seq FROM activity_log
              WHERE id > ? AND id <= ? AND created_at < ? AND action NOT IN ($keep)
                AND (hash IS NOT NULL OR id < ?)
              ORDER BY id LIMIT " . self::PRUNE_BATCH
        );

        $deleted = 0;
        $cursor = $fromId - 1;
        do {
            $select->execute([$cursor, $lastOld, $before, ...self::RETAINED_ACTIONS, $unsealedBelow]);
            $rows = $select->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $maxSeq = max(array_map(static fn (array $r): int => (int) ($r['seal_seq'] ?? 0), $rows));
            $deleted += TransactionFailure::retrying($pdo, fn (): int => $this->pruneBatch($pdo, $ids, $maxSeq, $before));
            $cursor = $ids[count($ids) - 1];
        } while (count($rows) === self::PRUNE_BATCH);

        return $deleted;
    }

    /** Čas, před kterým už stopa není úplná (`null` = nic se nepromazalo). */
    public function prunedBefore(): ?string
    {
        $before = $this->pruneMark()['before'] ?? null;

        return is_string($before) && $before !== '' ? $before : null;
    }

    /**
     * @param list<int> $ids
     */
    private function pruneBatch(\PDO $pdo, array $ids, int $maxSeq, string $before): int
    {
        $pdo->beginTransaction();
        try {
            $mark = $this->pruneMark();
            $pdo->prepare('INSERT INTO app_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
                ->execute([self::PRUNE_META_KEY, json_encode([
                    'below_seq' => max((int) ($mark['below_seq'] ?? 0), $maxSeq + 1),
                    'before' => max((string) ($mark['before'] ?? ''), $before),
                ])]);
            $delete = $pdo->prepare('DELETE FROM activity_log WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $delete->execute($ids);
            $pdo->commit();

            return $delete->rowCount();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Nejvyšší id záznamu staršího než `$before`, půlením po primárním klíči. Tabulka
     * nemá index na samotném `created_at` a id roste s časem zápisu; drobné odchylky
     * pořadí jistí podmínka na `created_at` přímo v mazání.
     */
    private function lastIdCreatedBefore(\PDO $pdo, string $before, int $fromId): ?int
    {
        $bounds = $pdo->prepare('SELECT MIN(id), MAX(id) FROM activity_log WHERE id >= ?');
        $bounds->execute([$fromId]);
        [$lo, $hi] = $bounds->fetch(\PDO::FETCH_NUM);
        if ($lo === null) {
            return null;
        }
        $probe = $pdo->prepare('SELECT id, created_at < ? FROM activity_log WHERE id >= ? ORDER BY id LIMIT 1');
        $probe->execute([$before, (int) $lo]);
        $first = $probe->fetch(\PDO::FETCH_NUM);
        if ($first === false || !(int) $first[1]) {
            return null;
        }

        $lo = (int) $lo;
        $hi = (int) $hi;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            $probe->execute([$before, $mid]);
            $row = $probe->fetch(\PDO::FETCH_NUM);
            if ($row !== false && (int) $row[1]) {
                $lo = (int) $row[0];
            } else {
                $hi = $mid - 1;
            }
        }

        return $lo;
    }

    /** @return array{below_seq?:int, before?:string} */
    private function pruneMark(): array
    {
        if (!$this->db->hasTable('app_meta')) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare('SELECT v FROM app_meta WHERE k = ?');
        $stmt->execute([self::PRUNE_META_KEY]);
        $value = $stmt->fetchColumn();
        $mark = is_string($value) ? json_decode($value, true) : null;

        return is_array($mark) ? $mark : [];
    }

    /**
     * Hashe, které se u JIŽ ZAPEČETĚNÉHO článku uznávají.
     *
     * Články zapečetěné před kanonizací {@see self::CREATED_AT_UTC_SQL} mají v hashi
     * `created_at` vyrenderovaný v zóně session, ne v UTC. Zpětně je přepočítat nelze
     * (přepsat hash auditní stopy je přesně to, co má řetěz znemožnit), takže se
     * u nich uznává i tahle historická podoba.
     *
     * ⚠️ Výjimka MUSÍ mít hranici. Obě podoby popisují týž okamžik, takže tam, kde se
     * uznávají obě, projde ověřením i posun `created_at` přesně o offset zóny — a to
     * je díra v tom, co má řetěz dokazovat. Hranicí je watermark
     * `activity_log_chain_head.utc_created_at_from_id` (migrace 1528): pod ním leží
     * články zapečetěné starým kódem, od něj výš platí jediný, kanonický hash.
     *
     * Bez watermarku (instalace bez migrace 1528) se historická podoba uznává všem —
     * jinak by ověření po nasazení hlásilo celou existující stopu jako pozměněnou.
     *
     * @param array<string,mixed> $row  `created_at` už v UTC
     * @return list<string>
     */
    private function hashCandidates(array $row, ?string $prevHash): array
    {
        $candidates = [self::hashOf($row, $prevHash)];

        $watermark = $this->utcHashWatermark();
        if ($watermark !== null && (int) ($row['id'] ?? 0) >= $watermark) {
            return $candidates;
        }

        $utc = $row['created_at'] ?? null;
        if (is_string($utc) && $utc !== '') {
            try {
                $local = (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))
                    ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                    ->format('Y-m-d H:i:s');
                if ($local !== $utc) {
                    $candidates[] = self::hashOf(['created_at' => $local] + $row, $prevHash);
                }
            } catch (\Throwable) {
                // Nečitelné razítko — zůstane jen kanonický kandidát.
            }
        }

        return $candidates;
    }

    /**
     * Od kterého `id` platí výhradně kanonický UTC hash.
     *
     * `null` = watermark není k dispozici (instalace bez migrace 1528), pak se
     * historická podoba uznává všem článkům. Čte se jednou za instanci; během
     * ověření se hodnota měnit nemůže.
     */
    private function utcHashWatermark(): ?int
    {
        if ($this->watermarkResolved) {
            return $this->watermark;
        }
        $this->watermarkResolved = true;

        if (!$this->db->hasColumn('activity_log_chain_head', 'utc_created_at_from_id')) {
            return $this->watermark = null;
        }

        $value = $this->db->pdo()
            ->query('SELECT utc_created_at_from_id FROM activity_log_chain_head WHERE id = 1')
            ->fetchColumn();

        return $this->watermark = ($value === false || $value === null) ? null : (int) $value;
    }

    /**
     * Otisk redigovaného obsahu svázaný s původním hashem záznamu ({@see redact()}).
     *
     * @param array<string,mixed> $row  `created_at` v UTC
     */
    private static function redactionDigest(string $originalHash, array $row, ?string $prevHash): string
    {
        return hash('sha256', implode("\x1F", ['activity_log_redaction.v1', $originalHash, self::hashOf($row, $prevHash)]));
    }

    /**
     * @param array<string,mixed> $row
     */
    private static function hashOf(array $row, ?string $prevHash): string
    {
        $parts = [];
        foreach (self::HASHED_COLUMNS as $col) {
            // Oddělovač `\x1F` (unit separator) se v datech nevyskytuje, takže hodnoty
            // nejdou „přelít" jedna do druhé (payload končící tam, kde začíná ip).
            $parts[] = $row[$col] === null ? "\x00" : (string) $row[$col];
        }
        $parts[] = $prevHash ?? '';

        return hash('sha256', implode("\x1F", $parts));
    }
}
