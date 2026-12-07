<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Submission;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;
use PDOException;
use MyInvoice\Support\PeriodFilter;

/**
 * Příchozí zprávy z datové schránky + stav dotazování (migrace 1381).
 *
 * `submission_inbox_polls` je tu proto, aby prázdný seznam a nefunkční dotaz
 * nevypadaly stejně. Bez toho záznamu znamená „0 nových zpráv" obojí a nikdo
 * si nevšimne, že se vyzvedávání protokolů zastavilo.
 */
final class SubmissionInboxRepository
{
    private const TABLE = 'submission_inbox_messages';
    private const POLL_TABLE = 'submission_inbox_polls';

    private const COLUMNS = 'id, supplier_id, environment, channel, external_message_id,
        sender_box_id, sender_name, subject, sender_ident, signature_status, classification, matched_outbox_id,
        document_id, delivered_at, accepted_at, raw_sha256, fetched_at, processed_at';

    /** Závěr o doručení (migrace 1394) — čte se jen tam, kde už migrace proběhla. */
    private const DELIVERY_COLUMNS = 'delivery_basis, delivered_on, fiction_statutory_on, fiction_due_on,
        fiction_days, fiction_days_source, sender_is_public_authority, delivery_resolved_at, delivery_note';

    private const PRIVACY_COLUMNS = 'hidden_at, hidden_by, local_content_state,
        local_content_purged_at, local_content_purged_by, lifecycle_row_version';
    private const PAYROLL_LINK_COLUMN = 'matched_payroll_submission_id';

    public function __construct(private readonly Connection $db) {}

    public function isAvailable(): bool
    {
        return $this->db->hasTable(self::TABLE);
    }

    /**
     * Umí databáze uložit závěr o doručení? Bez migrace 1394 se čtení i zápis
     * mlčky přeskočí — ale volající to musí vědět, aby uživateli neukázal
     * prázdno jako „nevíme" tam, kde je to ve skutečnosti „neumíme".
     */
    public function supportsDeliveryResolution(): bool
    {
        return $this->isAvailable() && $this->db->hasColumn(self::TABLE, 'delivery_basis');
    }

    private function columns(): string
    {
        $columns = $this->supportsDeliveryResolution()
            ? self::COLUMNS . ', ' . self::DELIVERY_COLUMNS
            : self::COLUMNS;
        $columns = $this->supportsPrivacyLifecycle()
            ? $columns . ', ' . self::PRIVACY_COLUMNS
            : $columns;
        return $this->supportsPayrollLink() ? $columns . ', ' . self::PAYROLL_LINK_COLUMN : $columns;
    }

    private function supportsPayrollLink(): bool
    {
        return $this->db->hasColumn(self::TABLE, self::PAYROLL_LINK_COLUMN);
    }

    public function supportsPrivacyLifecycle(): bool
    {
        return $this->isAvailable()
            && $this->db->hasColumn(self::TABLE, 'lifecycle_row_version');
    }

    public function exists(int $supplierId, string $channel, string $environment, string $messageId): bool
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND channel = ? AND environment = ? AND external_message_id = ?'
        );
        $stmt->execute([$supplierId, $channel, $environment, $messageId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array{
     *   supplier_id:int, environment:string, channel:string, external_message_id:string,
     *   sender_box_id:?string, sender_name:?string, subject:?string, sender_ident:?string,
     *   classification:string, matched_outbox_id:?int, document_id:?int,
     *   delivered_at:?string, accepted_at:?string, raw_sha256:?string, downloaded_via_isds?:bool
     * } $data
     * @return array<string,mixed> Uložený řádek (nebo existující při opakovaném stažení).
     */
    public function record(array $data): array
    {
        return $this->claim($data) ?? $this->find(
            $data['supplier_id'],
            $data['channel'],
            $data['environment'],
            $data['external_message_id'],
        ) ?? throw new \RuntimeException('Zprávu se nepodařilo uložit ani dohledat.');
    }

    /**
     * Založí záznam zprávy, pokud ještě neexistuje.
     *
     * Na rozdíl od {@see record()} vrací null, když zprávu už založil někdo jiný
     * (souběžné stažení). Volající tak pozná, že zpracování není jeho.
     *
     * @param array{
     *   supplier_id:int, environment:string, channel:string, external_message_id:string,
     *   sender_box_id:?string, sender_name:?string, subject:?string, sender_ident:?string,
     *   classification:string, matched_outbox_id:?int, document_id:?int,
     *   delivered_at:?string, accepted_at:?string, raw_sha256:?string, downloaded_via_isds?:bool
     * } $data
     * @return array<string,mixed>|null
     */
    public function claim(array $data): ?array
    {
        $this->assertAvailable();
        $canRecordSource = $this->supportsPayrollLink();
        try {
            $stmt = $this->db->pdo()->prepare(
                'INSERT INTO ' . self::TABLE . '
                    (supplier_id, environment, channel, external_message_id, sender_box_id,
                     sender_name, subject, sender_ident, classification, matched_outbox_id,
                     document_id, delivered_at, accepted_at, raw_sha256, processed_at'
                    . ($canRecordSource ? ', downloaded_via_isds' : '') . ')
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP()'
                    . ($canRecordSource ? ', ?' : '') . ')'
            );
            $stmt->execute([
                $data['supplier_id'],
                $data['environment'],
                $data['channel'],
                $data['external_message_id'],
                $data['sender_box_id'],
                $data['sender_name'],
                $data['subject'],
                $data['sender_ident'],
                $data['classification'],
                $data['matched_outbox_id'],
                $data['document_id'],
                $data['delivered_at'],
                $data['accepted_at'],
                $data['raw_sha256'],
                ...($canRecordSource ? [(int) ($data['downloaded_via_isds'] ?? false)] : []),
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }
            // Zpráva už je stažená — opakované stažení nesmí založit druhou.
            if (!$this->exists($data['supplier_id'], $data['channel'], $data['environment'], $data['external_message_id'])) {
                throw $e;
            }
            return null;
        }

        $found = $this->find($data['supplier_id'], $data['channel'], $data['environment'], $data['external_message_id']);
        if ($found === null) {
            throw new \RuntimeException('Zpráva se uložila, ale nepodařilo se ji načíst.');
        }
        return $found;
    }

    /** Doplní uložený dokument k zprávě založené přes {@see claim()}; vrátí aktuální řádek. */
    public function attachDocument(int $supplierId, int $messageId, ?int $documentId): ?array
    {
        $this->assertAvailable();
        if ($documentId !== null) {
            $this->db->pdo()->prepare(
                'UPDATE ' . self::TABLE . ' SET document_id = ?
                  WHERE supplier_id = ? AND id = ? AND document_id IS NULL'
            )->execute([$documentId, $supplierId, $messageId]);
        }
        return $this->findById($supplierId, $messageId);
    }

    /**
     * Zruší záznam zprávy, jejíž uložení selhalo výjimkou, aby se o ni další
     * stažení pokusilo znovu. Jen dokud k ní není navázaný dokument.
     */
    public function releaseClaim(int $supplierId, int $messageId): void
    {
        $this->assertAvailable();
        $this->db->pdo()->prepare(
            'DELETE FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND id = ? AND document_id IS NULL'
        )->execute([$supplierId, $messageId]);
    }

    /** @return array<string,mixed>|null */
    public function find(int $supplierId, string $channel, string $environment, string $messageId): ?array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . $this->columns() . ' FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND channel = ? AND environment = ? AND external_message_id = ?'
        );
        $stmt->execute([$supplierId, $channel, $environment, $messageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? self::normalize($row) : null;
    }

    /** Podle čeho se řadí i filtruje: den doručení, u nestažené zprávy stažení. */
    private const DATE_EXPRESSION = 'COALESCE(delivered_at, fetched_at)';

    public const LIST_DEFAULT_LIMIT = 25;
    public const LIST_MAX_LIMIT = 200;

    /** @return list<array<string,mixed>> */
    public function listRecent(
        int $supplierId,
        string $environment,
        ?string $classification = null,
        int $limit = 100,
        string $visibility = 'active',
    ): array
    {
        return $this->listRecentPage(
            $supplierId,
            $environment,
            $classification,
            $limit,
            0,
            $visibility,
        )['items'];
    }

    /**
     * Stránka příchozích zpráv, od NEJNOVĚJI DORUČENÉ.
     *
     * ── Proč se neřadí podle `id` ───────────────────────────────────────────
     * `id` je pořadí, v jakém zprávy stáhla aplikace, ne pořadí, v jakém přišly
     * do schránky. Stačí jedno vyzvednutí, které dotáhne starší zprávu později,
     * a seznam vypadá zpřeházeně: dnešní protokol nad červnovým oznámením a pod
     * ním zase dnešní doručenka. Účetní hledá „co přišlo naposled", takže se
     * řadí podle rozhodného doručení. `fetched_at` je záloha pro zprávu, u které
     * ISDS čas doručení nedodá; `id` rozsoudí shodu na sekundu.
     *
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public function listRecentPage(
        int $supplierId,
        string $environment,
        ?string $classification = null,
        int $limit = self::LIST_DEFAULT_LIMIT,
        int $offset = 0,
        string $visibility = 'active',
        ?PeriodFilter $period = null,
    ): array {
        $this->assertAvailable();
        $limit = max(1, min(self::LIST_MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        if (!in_array($visibility, ['active', 'hidden', 'all'], true)) {
            throw new \InvalidArgumentException('Neznámý pohled příchozích zpráv.');
        }
        $where = ' WHERE supplier_id = ? AND environment = ?';
        $params = [$supplierId, $environment];
        if ($this->supportsPrivacyLifecycle() && $visibility !== 'all') {
            $where .= $visibility === 'hidden'
                ? ' AND hidden_at IS NOT NULL'
                : ' AND hidden_at IS NULL';
        }
        if ($classification !== null) {
            $where .= ' AND classification = ?';
            $params[] = $classification;
        }
        // Filtruje se podle DATA ZPRÁVY, tedy podle toho, co je ve výpisu vidět
        // a podle čeho se i řadí — nestažená zpráva datum doručení ještě nemá.
        $filter = ($period ?? PeriodFilter::none())->sqlFor(self::DATE_EXPRESSION);
        $where .= $filter['sql'];
        $params = [...$params, ...$filter['params']];

        $countStmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM ' . self::TABLE . $where,
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . $this->columns() . ' FROM ' . self::TABLE . $where
            . ' ORDER BY ' . self::DATE_EXPRESSION . ' DESC, id DESC'
            . ' LIMIT ' . $limit . ' OFFSET ' . $offset,
        );
        $stmt->execute($params);

        return [
            'items' => array_values(array_map(
                self::normalize(...),
                $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
            )),
            'total' => $total,
            'years' => $this->availableYears($supplierId, $environment),
        ];
    }

    /**
     * Roky, ve kterých firma nějakou zprávu má — nabídka filtru se staví z dat,
     * ne z pevného rozsahu. Prázdný rok v nabídce vede jen k prázdnému seznamu.
     *
     * @return list<int>
     */
    private function availableYears(int $supplierId, string $environment): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT DISTINCT YEAR(' . self::DATE_EXPRESSION . ') AS y FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND environment = ?
              ORDER BY y DESC',
        );
        $stmt->execute([$supplierId, $environment]);

        return array_values(array_filter(array_map(
            static fn ($row): int => (int) $row,
            $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [],
        )));
    }

    /** Umí databáze kategorie, směr a přečtení zpráv (migrace 1982)? */
    public function supportsCategories(): bool
    {
        return $this->isAvailable()
            && $this->db->hasColumn(self::TABLE, 'category_id')
            && $this->db->hasTable('submission_inbox_categories');
    }

    /**
     * Obálka zprávy z DMS. Jeden řádek na kontejner; MIN(id) jen pojistí, že
     * případný duplicitní zápis metadat nezdvojí řádky seznamu.
     */
    private const ENVELOPE_JOIN = ' LEFT JOIN document_dms_messages dm ON dm.id = (
            SELECT MIN(envelope.id) FROM document_dms_messages envelope
             WHERE envelope.document_id = m.document_id
        )';

    private const CATEGORY_JOIN = ' LEFT JOIN submission_inbox_categories c
            ON c.id = m.category_id AND c.supplier_id = m.supplier_id';

    private const ATTACHMENTS_EXISTS = 'EXISTS (
            SELECT 1 FROM documents attachment
             WHERE attachment.parent_document_id = m.document_id
               AND attachment.supplier_id = m.supplier_id
               AND attachment.deleted_at IS NULL
        )';

    /**
     * Seznam s filtry, hledáním, řazením a počty po kategoriích.
     *
     * Počty (`facets`) se počítají se všemi filtry KROMĚ toho, který počítají:
     * u kategorií bez filtru kategorie, u směru bez filtru směru. Jinak by
     * zvolená kategorie ukázala u všech ostatních nulu a nešlo by z ní poznat,
     * kam přepnout.
     *
     * @return array{
     *   items:list<array<string,mixed>>, total:int, years:list<int>,
     *   facets:array{
     *     categories:list<array{category_id:?int,count:int,unread:int}>,
     *     directions:array{received:int,sent:int},
     *     classifications:array<string,int>,
     *     unread:int
     *   },
     *   senders:list<array{box_id:string,name:?string,count:int}>
     * }
     */
    public function browse(int $supplierId, string $environment, SubmissionInboxListQuery $query): array
    {
        $this->assertAvailable();
        if (!$this->supportsCategories()) {
            throw new \DomainException('Kategorie příchozích zpráv nejsou v databázi k dispozici (chybí migrace 1982).');
        }
        $from = ' FROM ' . self::TABLE . ' m' . self::CATEGORY_JOIN . self::ENVELOPE_JOIN;

        [$where, $params] = $this->browseWhere($supplierId, $environment, $query, null);
        $countStmt = $this->db->pdo()->prepare('SELECT COUNT(*)' . $from . $where);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $direction = $query->order === 'asc' ? 'ASC' : 'DESC';
        $dateOrder = 'COALESCE(m.delivered_at, m.fetched_at)';
        $orderBy = match ($query->sort) {
            'sender' => 'COALESCE(m.sender_name, m.sender_box_id) ' . $direction . ', ' . $dateOrder . ' DESC',
            'subject' => 'm.subject ' . $direction . ', ' . $dateOrder . ' DESC',
            'category' => 'c.sort_order ' . $direction . ', c.id ' . $direction . ', ' . $dateOrder . ' DESC',
            default => $dateOrder . ' ' . $direction,
        };
        $orderBy .= ', m.id ' . $direction;

        $columns = implode(', ', array_map(
            static fn (string $column): string => 'm.' . trim($column),
            explode(',', $this->columns()),
        ));
        $payrollLinkColumns = $this->supportsPayrollLink()
            ? ', po.period_start AS matched_payroll_period_start'
            : '';
        $payrollLinkJoin = $this->supportsPayrollLink() ? '
             LEFT JOIN payroll_submissions ps ON ps.id = m.matched_payroll_submission_id
                  AND ps.supplier_id = m.supplier_id AND ps.environment = m.environment
             LEFT JOIN payroll_obligations po ON po.id = ps.obligation_id
                  AND po.supplier_id = ps.supplier_id AND po.environment = ps.environment' : '';
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . $columns . ',
                    m.category_id, m.category_source, m.direction, m.read_at, m.read_by,
                    c.code AS category_code, c.name AS category_name,
                    dm.sender_ref_number, dm.recipient_ref_number, dm.recipient_ident,
                    mo.subject AS matched_outbox_subject,
                    mo.artifact_kind AS matched_outbox_artifact_kind,
                    mo.artifact_id AS matched_outbox_artifact_id,
                    (SELECT COUNT(*) FROM documents attachment
                      WHERE attachment.parent_document_id = m.document_id
                        AND attachment.supplier_id = m.supplier_id
                        AND attachment.deleted_at IS NULL) AS attachment_count' . $payrollLinkColumns
            . $from
            // Ke spárované zprávě (doručenka, protokol úřadu) se ukazuje podání,
            // ke kterému patří. Bez toho vypadala doručenka jako nezpracovaná.
            . ' LEFT JOIN submission_outbox mo ON mo.id = m.matched_outbox_id AND mo.supplier_id = m.supplier_id'
            . $payrollLinkJoin
            . $where
            . ' ORDER BY ' . $orderBy
            . ' LIMIT ' . $query->limit . ' OFFSET ' . $query->offset,
        );
        $stmt->execute($params);

        return [
            'items' => array_values(array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [])),
            'total' => $total,
            'years' => $this->availableYears($supplierId, $environment),
            'facets' => $this->browseFacets($supplierId, $environment, $query, $from),
            'senders' => $this->browseSenders($supplierId, $environment, $query),
        ];
    }

    /**
     * @return array{
     *   categories:list<array{category_id:?int,count:int,unread:int}>,
     *   directions:array{received:int,sent:int},
     *   classifications:array<string,int>,
     *   unread:int
     * }
     */
    private function browseFacets(int $supplierId, string $environment, SubmissionInboxListQuery $query, string $from): array
    {
        [$where, $params] = $this->browseWhere($supplierId, $environment, $query, 'category');
        $stmt = $this->db->pdo()->prepare(
            'SELECT m.category_id, COUNT(*) AS cnt, SUM(m.read_at IS NULL) AS unread'
            . $from . $where . ' GROUP BY m.category_id'
        );
        $stmt->execute($params);
        $categories = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $categories[] = [
                'category_id' => $row['category_id'] !== null ? (int) $row['category_id'] : null,
                'count' => (int) $row['cnt'],
                'unread' => (int) $row['unread'],
            ];
        }

        [$where, $params] = $this->browseWhere($supplierId, $environment, $query, 'direction');
        $stmt = $this->db->pdo()->prepare(
            'SELECT m.direction, COUNT(*) AS cnt' . $from . $where . ' GROUP BY m.direction'
        );
        $stmt->execute($params);
        $directions = ['received' => 0, 'sent' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $key = $row['direction'] === 'sent' ? 'sent' : 'received';
            $directions[$key] += (int) $row['cnt'];
        }

        [$where, $params] = $this->browseWhere($supplierId, $environment, $query, 'classification');
        $stmt = $this->db->pdo()->prepare(
            'SELECT m.classification, COUNT(*) AS cnt' . $from . $where . ' GROUP BY m.classification'
        );
        $stmt->execute($params);
        $classifications = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $classifications[(string) $row['classification']] = (int) $row['cnt'];
        }

        [$where, $params] = $this->browseWhere($supplierId, $environment, $query, 'read');
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*)' . $from . $where . ' AND m.read_at IS NULL');
        $stmt->execute($params);

        return [
            'categories' => $categories,
            'directions' => $directions,
            'classifications' => $classifications,
            'unread' => (int) $stmt->fetchColumn(),
        ];
    }

    /**
     * Odesílatelé pro nabídku filtru — v rámci pohledu (aktivní/skryté)
     * a prostředí, bez ostatních filtrů, ať nabídka nemizí pod rukama.
     *
     * @return list<array{box_id:string,name:?string,count:int}>
     */
    private function browseSenders(int $supplierId, string $environment, SubmissionInboxListQuery $query): array
    {
        $where = ' WHERE m.supplier_id = ? AND m.environment = ? AND m.sender_box_id IS NOT NULL';
        $params = [$supplierId, $environment];
        if ($this->supportsPrivacyLifecycle() && $query->visibility !== 'all') {
            $where .= $query->visibility === 'hidden' ? ' AND m.hidden_at IS NOT NULL' : ' AND m.hidden_at IS NULL';
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT m.sender_box_id, MAX(m.sender_name) AS sender_name, COUNT(*) AS cnt
               FROM ' . self::TABLE . ' m' . $where . '
              GROUP BY m.sender_box_id
              ORDER BY cnt DESC, sender_name
              LIMIT 300'
        );
        $stmt->execute($params);
        $senders = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $senders[] = [
                'box_id' => (string) $row['sender_box_id'],
                'name' => $row['sender_name'] !== null ? (string) $row['sender_name'] : null,
                'count' => (int) $row['cnt'],
            ];
        }
        return $senders;
    }

    /**
     * @param 'category'|'direction'|'classification'|'read'|null $except filtr, který se nepoužije (pro počty)
     * @return array{0:string,1:list<mixed>}
     */
    private function browseWhere(
        int $supplierId,
        string $environment,
        SubmissionInboxListQuery $query,
        ?string $except,
    ): array {
        $where = ' WHERE m.supplier_id = ? AND m.environment = ?';
        $params = [$supplierId, $environment];
        if ($this->supportsPrivacyLifecycle() && $query->visibility !== 'all') {
            $where .= $query->visibility === 'hidden' ? ' AND m.hidden_at IS NOT NULL' : ' AND m.hidden_at IS NULL';
        }
        if ($query->classification !== null && $except !== 'classification') {
            $where .= ' AND m.classification = ?';
            $params[] = $query->classification;
        }
        if ($query->categoryId !== null && $except !== 'category') {
            $where .= ' AND m.category_id = ?';
            $params[] = $query->categoryId;
        }
        if ($query->senderBoxId !== null) {
            $where .= ' AND m.sender_box_id = ?';
            $params[] = $query->senderBoxId;
        }
        if ($query->direction !== null && $except !== 'direction') {
            $where .= $query->direction === 'sent'
                ? ' AND m.direction = \'sent\''
                : ' AND (m.direction = \'received\' OR m.direction IS NULL)';
        }
        if ($query->read !== null && $except !== 'read') {
            $where .= $query->read ? ' AND m.read_at IS NOT NULL' : ' AND m.read_at IS NULL';
        }
        if ($query->hasAttachments !== null) {
            $where .= ($query->hasAttachments ? ' AND ' : ' AND NOT ') . self::ATTACHMENTS_EXISTS;
        }
        $filter = ($query->period ?? PeriodFilter::none())->sqlFor('COALESCE(m.delivered_at, m.fetched_at)');
        $where .= $filter['sql'];
        $params = [...$params, ...$filter['params']];

        // Každé slovo musí najít aspoň jedno pole. Porovnání nese collation
        // sloupců (utf8mb4_unicode_ci), takže nezáleží na velikosti písmen
        // ani na diakritice.
        foreach (self::searchTokens($query->search) as $token) {
            $like = '%' . addcslashes($token, '%_\\') . '%';
            // ID schránky a zprávy jsou ASCII sloupce; hledaný text s diakritikou
            // by se do nich nepřevedl a dotaz by spadl na míchání collation.
            $where .= ' AND (m.subject LIKE ? OR m.sender_name LIKE ?
                OR CONVERT(m.sender_box_id USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE ?
                OR m.sender_ident LIKE ?
                OR CONVERT(m.external_message_id USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE ?
                OR dm.sender_ref_number LIKE ? OR dm.recipient_ref_number LIKE ?
                OR dm.recipient_ident LIKE ?
                OR EXISTS (
                    SELECT 1 FROM documents attachment
                     WHERE attachment.parent_document_id = m.document_id
                       AND attachment.supplier_id = m.supplier_id
                       AND attachment.deleted_at IS NULL
                       AND attachment.original_name LIKE ?
                ))';
            array_push($params, ...array_fill(0, 9, $like));
        }

        return [$where, $params];
    }

    /** @return list<string> */
    private static function searchTokens(?string $search): array
    {
        if ($search === null) {
            return [];
        }
        $tokens = preg_split('/\s+/u', trim($search)) ?: [];

        return array_values(array_slice(array_filter($tokens, static fn (string $t): bool => $t !== ''), 0, 8));
    }

    /** Přečteno / nepřečteno — sdílený stav firmy, kdo a kdy zprávu otevřel. */
    public function markRead(int $supplierId, int $id, bool $read, ?int $userId): bool
    {
        $this->assertAvailable();
        if (!$this->supportsCategories()) {
            throw new \DomainException('Stav přečtení není v databázi k dispozici (chybí migrace 1982).');
        }
        $stmt = $this->db->pdo()->prepare(
            $read
                ? 'UPDATE ' . self::TABLE . ' SET read_at = COALESCE(read_at, UTC_TIMESTAMP()), read_by = COALESCE(read_by, ?)
                    WHERE supplier_id = ? AND id = ?'
                : 'UPDATE ' . self::TABLE . ' SET read_at = NULL, read_by = NULL WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute($read ? [$userId, $supplierId, $id] : [$supplierId, $id]);

        return $stmt->rowCount() > 0 || $this->findById($supplierId, $id) !== null;
    }

    /**
     * Označí za přečtené všechny nepřečtené zprávy, které odpovídají filtru seznamu.
     * Filtr „přečtené / nepřečtené" se nepoužije: týká se vždy jen nepřečtených.
     *
     * @return int počet změněných zpráv
     */
    public function markAllRead(int $supplierId, string $environment, SubmissionInboxListQuery $query, ?int $userId): int
    {
        $this->assertAvailable();
        if (!$this->supportsCategories()) {
            throw new \DomainException('Stav přečtení není v databázi k dispozici (chybí migrace 1982).');
        }
        [$where, $params] = $this->browseWhere($supplierId, $environment, $query, 'read');
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . ' m' . self::ENVELOPE_JOIN
            . ' SET m.read_at = UTC_TIMESTAMP(), m.read_by = ?'
            . $where . ' AND m.read_at IS NULL',
        );
        $stmt->execute([$userId, ...$params]);

        return $stmt->rowCount();
    }

    /** @return array<string,mixed>|null */
    public function findById(int $supplierId, int $id): ?array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . $this->columns() . ' FROM ' . self::TABLE . ' WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? self::normalize($row) : null;
    }

    public function linkJmhzVrepProtocol(
        int $supplierId,
        string $environment,
        int $messageId,
        string $externalMessageId,
        string $senderBoxId,
        string $originalHash,
        int $submissionId,
    ): bool {
        if (!$this->supportsPayrollLink()) {
            return false;
        }
        $statement = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . ' m
               JOIN payroll_submissions s
                 ON s.supplier_id = m.supplier_id AND s.environment = m.environment AND s.id = ?
                SET m.matched_payroll_submission_id = ?,
                    m.lifecycle_row_version = m.lifecycle_row_version + 1
              WHERE m.supplier_id = ? AND m.environment = ? AND m.id = ?
                AND m.external_message_id = ? AND m.sender_box_id = ? AND m.raw_sha256 = ?
                AND m.channel = "isds" AND (m.direction IS NULL OR m.direction = "received")
                AND m.local_content_state = "available"
                AND m.classification = "cssz_protocol"
                AND m.matched_outbox_id IS NULL AND m.matched_payroll_submission_id IS NULL
                AND (m.downloaded_via_isds = 1 OR EXISTS (
                    SELECT 1 FROM activity_log a
                     WHERE a.entity_type = "submission_inbox_message" AND a.entity_id = m.id
                       AND a.supplier_id = m.supplier_id AND a.action = "submission_inbox_message_processed"
                ))',
        );
        $statement->execute([
            $submissionId, $submissionId, $supplierId, $environment, $messageId,
            $externalMessageId, $senderBoxId, $originalHash,
        ]);
        if ($statement->rowCount() > 0) {
            return true;
        }
        $stored = $this->findById($supplierId, $messageId);
        return ($stored['environment'] ?? null) === $environment
            && ($stored['matched_payroll_submission_id'] ?? null) === $submissionId;
    }

    /**
     * @param list<int> $submissionIds
     * @return list<array{submission_id:int,message_id:int,external_message_id:string,received_at:string}>
     */
    public function jmhzProtocolMessages(int $supplierId, string $environment, array $submissionIds): array
    {
        if ($submissionIds === [] || !$this->supportsPayrollLink()) {
            return [];
        }
        $ids = implode(', ', array_fill(0, count($submissionIds), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT m.matched_payroll_submission_id AS submission_id, m.id AS message_id,
                    m.external_message_id, COALESCE(m.delivered_at, m.fetched_at) AS received_at
               FROM ' . self::TABLE . ' m
              WHERE m.supplier_id = ? AND m.environment = ?
                AND m.matched_payroll_submission_id IN (' . $ids . ')
            UNION DISTINCT
             SELECT r.submission_id, m.id, m.external_message_id, COALESCE(m.delivered_at, m.fetched_at)
               FROM payroll_submission_receipts r
               JOIN payroll_submissions s ON s.id = r.submission_id
                AND s.supplier_id = r.supplier_id AND s.environment = r.environment AND s.channel = "isds"
               JOIN ' . self::TABLE . ' m ON m.supplier_id = r.supplier_id AND m.environment = r.environment
                AND m.channel = "isds" AND m.external_message_id = r.receipt_reference
              WHERE r.supplier_id = ? AND r.environment = ? AND r.verification_status = "trusted"
                AND r.submission_id IN (' . $ids . ') AND m.classification = "cssz_protocol"
                AND (m.direction IS NULL OR m.direction = "received")
              ORDER BY received_at DESC, message_id DESC',
        );
        $statement->execute([$supplierId, $environment, ...$submissionIds, $supplierId, $environment, ...$submissionIds]);

        return array_map(static fn (array $row): array => [
            'submission_id' => (int) $row['submission_id'],
            'message_id' => (int) $row['message_id'],
            'external_message_id' => (string) $row['external_message_id'],
            'received_at' => (string) $row['received_at'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Uložený originál zprávy (kontejner ZFO) v DMS.
     *
     * Slouží k opakovanému zpracování už stažené zprávy — automat běží jen při
     * stahování, takže zprávu vyzvednutou dřív, než aplikace uměla protokol
     * navázat, by jinak nešlo dohnat jinak než novým vyzvednutím schránky.
     * A to je právní úkon, který se kvůli našemu nedodělku opakovat nemá.
     *
     * @return array{sha256:string,filename:string}|null
     */
    public function messageContainer(int $supplierId, int $id): ?array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            'SELECT d.sha256, d.filename
               FROM ' . self::TABLE . ' m
               JOIN documents d ON d.id = m.document_id AND d.supplier_id = m.supplier_id
              WHERE m.supplier_id = ? AND m.id = ? AND d.deleted_at IS NULL'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'sha256' => (string) $row['sha256'],
            'filename' => (string) $row['filename'],
        ];
    }

    /** @return array<string,mixed>|null */
    public function findByIdForUpdate(int $supplierId, int $id): ?array
    {
        $this->assertAvailable();
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . $this->columns() . ' FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND id = ? FOR UPDATE'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? self::normalize($row) : null;
    }

    /**
     * Doručenky, které se k žádnému podání nepřiřadily.
     *
     * Nespárovaná doručenka nesmí tiše zmizet: uživatel ji nahrál, aplikace ji
     * uložila, a když ji neumí přiřadit, musí ji aspoň umět ukázat. Prázdný
     * seznam tady znamená „všechno je spárované", ne „nic jsme nedostali".
     *
     * @return list<array<string,mixed>>
     */
    public function listUnmatchedReceipts(int $supplierId, string $environment, int $limit = 100): array
    {
        $this->assertAvailable();
        $limit = max(1, min(500, $limit));
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . $this->columns() . ' FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND environment = ?
                AND classification = \'delivery_receipt\' AND matched_outbox_id IS NULL
              ORDER BY id DESC LIMIT ' . $limit
        );
        $stmt->execute([$supplierId, $environment]);

        return array_values(array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []));
    }

    /**
     * Naváže zprávu na podání — jen pokud ještě navázaná není.
     *
     * Podmínka `matched_outbox_id IS NULL` je zámek idempotence: druhé
     * (i souběžné) potvrzení téže doručenky nezmění nic a volající se to dozví
     * z návratové hodnoty, místo aby přepsal existující vazbu.
     */
    public function linkToOutbox(int $supplierId, int $id, int $outboxId): bool
    {
        $this->assertAvailable();
        $privacy = $this->supportsPrivacyLifecycle()
            ? ', lifecycle_row_version = lifecycle_row_version + 1'
            : '';
        $guard = $this->supportsPrivacyLifecycle()
            ? ' AND hidden_at IS NULL AND local_content_state = \'available\''
            : '';
        if ($this->supportsPayrollLink()) {
            $guard .= ' AND matched_payroll_submission_id IS NULL';
        }
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . ' SET matched_outbox_id = ?, processed_at = UTC_TIMESTAMP()'
            . $privacy
            . ' WHERE id = ? AND supplier_id = ? AND matched_outbox_id IS NULL'
            . $guard
        );
        $stmt->execute([$outboxId, $id, $supplierId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Příchozí zprávy, které mohou patřit k daňovému podání: od finančního úřadu
     * nebo nerozpoznané, a dosud bez vazby (případně už navázané na tutéž zprávu).
     *
     * @return list<array<string,mixed>>
     */
    public function listTaxOfficeCandidates(int $supplierId, ?int $outboxId, int $limit = 50): array
    {
        $this->assertAvailable();
        $limit = max(1, min(200, $limit));
        $visible = $this->supportsPrivacyLifecycle() ? ' AND hidden_at IS NULL' : '';
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . $this->columns() . ' FROM ' . self::TABLE . "
              WHERE supplier_id = ? AND environment = 'production' AND channel = 'isds'
                AND classification IN ('tax_office_response','unclassified')
                AND (matched_outbox_id IS NULL OR matched_outbox_id = ?)"
            . $visible . '
              ORDER BY id DESC LIMIT ' . $limit
        );
        $stmt->execute([$supplierId, $outboxId ?? 0]);

        return array_values(array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []));
    }

    /** Ruční zařazení zprávy, kterou automat nepoznal. */
    public function reclassify(
        int $supplierId,
        int $id,
        string $classification,
        ?int $matchedOutboxId,
        ?int $expectedVersion = null,
    ): bool
    {
        $this->assertAvailable();
        $privacy = $this->supportsPrivacyLifecycle()
            ? ', lifecycle_row_version = lifecycle_row_version + 1'
            : '';
        $guard = $this->supportsPrivacyLifecycle()
            ? ' AND hidden_at IS NULL AND local_content_state = \'available\''
            : '';
        if ($this->supportsPayrollLink()
            && ($classification !== 'cssz_protocol' || $matchedOutboxId !== null)
        ) {
            $guard .= ' AND matched_payroll_submission_id IS NULL';
        }
        $params = [$classification, $matchedOutboxId, $id, $supplierId];
        if ($expectedVersion !== null) {
            $guard .= ' AND lifecycle_row_version = ?';
            $params[] = $expectedVersion;
        }
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . ' SET classification = ?, matched_outbox_id = ?'
            . $privacy
            . ' WHERE id = ? AND supplier_id = ?'
            . $guard
        );
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    /** @return list<string> */
    public function privacyBlockers(int $supplierId, int $id): array
    {
        $this->assertPrivacyLifecycle();
        $row = $this->findById($supplierId, $id);
        if ($row === null) {
            return ['not_found'];
        }
        $blockers = [];
        if ((string) $row['classification'] !== 'unclassified') {
            $blockers[] = 'classified';
        }
        if ($row['matched_outbox_id'] !== null) {
            $blockers[] = 'matched_outbox';
        }
        foreach ([
            'defect_notice' => 'SELECT 1 FROM submission_defect_notices WHERE supplier_id = ? AND inbox_message_id = ? LIMIT 1',
            'receipt' => 'SELECT 1 FROM submission_outbox WHERE supplier_id = ? AND receipt_inbox_message_id = ? LIMIT 1',
            'payroll_xmlzam_request' => 'SELECT 1 FROM payroll_enforcement_xmlzam_requests WHERE supplier_id = ? AND inbox_message_id = ? LIMIT 1',
        ] as $code => $sql) {
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute([$supplierId, $id]);
            if ($stmt->fetchColumn() !== false) {
                $blockers[] = $code;
            }
        }
        return $blockers;
    }

    public function setHidden(
        int $supplierId,
        int $id,
        bool $hidden,
        int $expectedVersion,
        ?int $userId,
    ): bool {
        $this->assertPrivacyLifecycle();
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . '
                SET hidden_at = ' . ($hidden ? 'UTC_TIMESTAMP()' : 'NULL') . ',
                    hidden_by = ?, lifecycle_row_version = lifecycle_row_version + 1
              WHERE supplier_id = ? AND id = ? AND lifecycle_row_version = ?'
            . ' AND classification = \'unclassified\' AND matched_outbox_id IS NULL'
            . ' AND NOT EXISTS (
                  SELECT 1 FROM payroll_enforcement_xmlzam_requests request_row
                   WHERE request_row.supplier_id = ' . self::TABLE . '.supplier_id
                     AND request_row.inbox_message_id = ' . self::TABLE . '.id
                )'
        );
        $stmt->execute([$hidden ? $userId : null, $supplierId, $id, $expectedVersion]);
        return $stmt->rowCount() === 1;
    }

    public function beginLocalContentPurge(
        int $supplierId,
        int $id,
        int $expectedVersion,
    ): bool {
        $this->assertPrivacyLifecycle();
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . '
                SET document_id = NULL, local_content_state = \'purging\',
                    lifecycle_row_version = lifecycle_row_version + 1
              WHERE supplier_id = ? AND id = ? AND lifecycle_row_version = ?
                AND local_content_state = \'available\'
                AND classification = \'unclassified\' AND matched_outbox_id IS NULL
                AND NOT EXISTS (
                  SELECT 1 FROM payroll_enforcement_xmlzam_requests request_row
                   WHERE request_row.supplier_id = ' . self::TABLE . '.supplier_id
                     AND request_row.inbox_message_id = ' . self::TABLE . '.id
                )'
        );
        $stmt->execute([$supplierId, $id, $expectedVersion]);
        return $stmt->rowCount() === 1;
    }

    public function finishLocalContentPurge(int $supplierId, int $id, ?int $userId): bool
    {
        $this->assertPrivacyLifecycle();
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . '
                SET local_content_state = \'purged\',
                    local_content_purged_at = UTC_TIMESTAMP(),
                    local_content_purged_by = ?,
                    lifecycle_row_version = lifecycle_row_version + 1
              WHERE supplier_id = ? AND id = ? AND local_content_state = \'purging\'
                AND NOT EXISTS (
                    SELECT 1 FROM submission_inbox_purge_manifest manifest
                     WHERE manifest.supplier_id = ? AND manifest.inbox_message_id = ?
                       AND manifest.status IN (\'pending\',\'failed\')
                )'
        );
        $stmt->execute([$userId, $supplierId, $id, $supplierId, $id]);
        return $stmt->rowCount() === 1;
    }

    /** @param list<array{sha256:string,filename:string,thumb_path:?string}> $entries */
    public function createPurgeManifest(int $supplierId, int $id, array $entries): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO submission_inbox_purge_manifest
                (supplier_id, inbox_message_id, entry_no, sha256, internal_filename, thumb_filename)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($entries as $index => $entry) {
            $stmt->execute([
                $supplierId,
                $id,
                $index + 1,
                $entry['sha256'],
                $entry['filename'],
                $entry['thumb_path'] !== null ? basename($entry['thumb_path']) : null,
            ]);
        }
    }

    /** @return list<array{id:int,sha256:string,internal_filename:string,thumb_filename:?string,status:string,attempts:int}> */
    public function pendingPurgeManifest(int $supplierId, int $id): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, sha256, internal_filename, thumb_filename, status, attempts
               FROM submission_inbox_purge_manifest
              WHERE supplier_id = ? AND inbox_message_id = ? AND status IN (\'pending\',\'failed\')
              ORDER BY entry_no'
        );
        $stmt->execute([$supplierId, $id]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException('Položka manifestu mazání nemá očekávaný tvar.');
            }
            $result[] = [
                'id' => self::databaseInt($row['id'] ?? null, 'id'),
                'sha256' => self::databaseString($row['sha256'] ?? null, 'sha256'),
                'internal_filename' => self::databaseString(
                    $row['internal_filename'] ?? null,
                    'internal_filename',
                ),
                'thumb_filename' => ($row['thumb_filename'] ?? null) !== null
                    ? self::databaseString($row['thumb_filename'], 'thumb_filename')
                    : null,
                'status' => self::databaseString($row['status'] ?? null, 'status'),
                'attempts' => self::databaseInt($row['attempts'] ?? null, 'attempts'),
            ];
        }
        return $result;
    }

    public function resolvePurgeManifestEntry(
        int $supplierId,
        int $manifestId,
        string $status,
        ?string $error = null,
    ): void {
        if (!in_array($status, ['deleted', 'retained_shared', 'failed'], true)) {
            throw new \InvalidArgumentException('Neznámý stav položky mazání.');
        }
        $resolved = $status === 'failed' ? 'NULL' : 'UTC_TIMESTAMP()';
        $stmt = $this->db->pdo()->prepare(
            'UPDATE submission_inbox_purge_manifest
                SET status = ?, attempts = attempts + 1, last_error = ?, resolved_at = ' . $resolved . '
              WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$status, $error, $supplierId, $manifestId]);
    }

    private static function databaseString(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            throw new \UnexpectedValueException("Databázové pole {$field} není text.");
        }
        return $value;
    }

    private static function databaseInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        throw new \UnexpectedValueException("Databázové pole {$field} není celé číslo.");
    }

    // ───────────────────────── rozhodný den doručení ─────────────────────────

    /**
     * Zapíše závěr o doručení (migrace 1394).
     *
     * Přepis je záměrně dovolený: závěr se mění, jak přibývají fakta — dodaná
     * zpráva nejdřív čeká (`pending`), po uplynutí lhůty se z ní stane `fiction`,
     * a když ISDS dodatečně vrátí čas přihlášení, přepíše to obojí na `login`.
     * Zamykat tenhle sloupec by znamenalo zakonzervovat první, nejméně
     * informovaný odhad. Auditní stopu drží `delivery_resolved_at` a
     * `activity_log`, ne nemožnost zápisu.
     *
     * @param array{
     *   delivery_basis:string, delivered_on:?string, fiction_statutory_on:?string,
     *   fiction_due_on:?string, fiction_days:?int, fiction_days_source:?string,
     *   sender_is_public_authority:?int, delivery_note:string
     * } $delivery
     */
    public function saveDeliveryResolution(int $supplierId, int $id, array $delivery): bool
    {
        if (!$this->supportsDeliveryResolution()) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . self::TABLE . '
                SET delivery_basis = ?, delivered_on = ?, fiction_statutory_on = ?, fiction_due_on = ?,
                    fiction_days = ?, fiction_days_source = ?, sender_is_public_authority = ?,
                    delivery_resolved_at = UTC_TIMESTAMP(), delivery_note = ?
              WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([
            $delivery['delivery_basis'],
            $delivery['delivered_on'],
            $delivery['fiction_statutory_on'],
            $delivery['fiction_due_on'],
            $delivery['fiction_days'],
            $delivery['fiction_days_source'],
            $delivery['sender_is_public_authority'],
            $delivery['delivery_note'],
            $id,
            $supplierId,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Zprávy, u kterých lhůta fikce běží nebo se nikdy nevyhodnotila.
     *
     * `unknown` je ve výběru schválně: zpráva, kterou aplikace neuměla posoudit,
     * se má znovu zkusit, až se doplní odesílatel do číselníku nebo se dorovná
     * migrace. Bez toho by „nevíme" bylo doživotní.
     *
     * @return list<array<string,mixed>>
     */
    public function listDeliveryPending(int $supplierId, string $environment, int $limit = 200): array
    {
        if (!$this->supportsDeliveryResolution()) {
            return [];
        }
        $limit = max(1, min(1000, $limit));
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . $this->columns() . ' FROM ' . self::TABLE . '
              WHERE supplier_id = ? AND environment = ?
                AND delivery_basis IN (\'pending\', \'unknown\')
                AND classification <> \'delivery_receipt\'
              ORDER BY id ASC LIMIT ' . $limit
        );
        $stmt->execute([$supplierId, $environment]);

        return array_values(array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []));
    }

    // ───────────────────────── stav dotazování ─────────────────────────

    public function recordPollSuccess(int $supplierId, string $channel, string $environment, int $count): void
    {
        $this->assertPollAvailable();
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO ' . self::POLL_TABLE . '
                (supplier_id, channel, environment, last_attempt_at, last_ok_at, last_ok_count,
                 consecutive_failures, last_error_code, last_error_message)
             VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, 0, NULL, NULL)
             ON DUPLICATE KEY UPDATE
                last_attempt_at = UTC_TIMESTAMP(), last_ok_at = UTC_TIMESTAMP(),
                last_ok_count = VALUES(last_ok_count), consecutive_failures = 0,
                last_error_code = NULL, last_error_message = NULL'
        );
        $stmt->execute([$supplierId, $channel, $environment, $count]);
    }

    public function recordPollFailure(int $supplierId, string $channel, string $environment, string $errorCode, string $errorMessage): void
    {
        $this->assertPollAvailable();
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO ' . self::POLL_TABLE . '
                (supplier_id, channel, environment, last_attempt_at, consecutive_failures,
                 last_error_code, last_error_message)
             VALUES (?, ?, ?, UTC_TIMESTAMP(), 1, ?, ?)
             ON DUPLICATE KEY UPDATE
                last_attempt_at = UTC_TIMESTAMP(),
                consecutive_failures = consecutive_failures + 1,
                last_error_code = VALUES(last_error_code),
                last_error_message = VALUES(last_error_message)'
        );
        $stmt->execute([$supplierId, $channel, $environment, $errorCode, mb_substr($errorMessage, 0, 500)]);
    }

    /** @return array<string,mixed>|null */
    public function pollState(int $supplierId, string $channel, string $environment): ?array
    {
        if (!$this->db->hasTable(self::POLL_TABLE)) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT supplier_id, channel, environment, last_attempt_at, last_ok_at, last_ok_count,
                    consecutive_failures, last_error_code, last_error_message
               FROM ' . self::POLL_TABLE . '
              WHERE supplier_id = ? AND channel = ? AND environment = ?'
        );
        $stmt->execute([$supplierId, $channel, $environment]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['supplier_id'] = (int) $row['supplier_id'];
        $row['consecutive_failures'] = (int) $row['consecutive_failures'];
        $row['last_ok_count'] = $row['last_ok_count'] !== null ? (int) $row['last_ok_count'] : null;
        return $row;
    }

    private function assertAvailable(): void
    {
        if (!$this->isAvailable()) {
            throw new \DomainException('Příchozí schránka není v databázi k dispozici (chybí migrace 1381).');
        }
    }

    private function assertPrivacyLifecycle(): void
    {
        if (!$this->supportsPrivacyLifecycle()) {
            throw new \DomainException('Soukromí příchozí ISDS není k dispozici (chybí migrace 1574).');
        }
    }

    private function assertPollAvailable(): void
    {
        if (!$this->db->hasTable(self::POLL_TABLE)) {
            throw new \DomainException('Stav dotazování schránky není v databázi k dispozici (chybí migrace 1381).');
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function normalize(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['supplier_id'] = (int) $row['supplier_id'];
        foreach (['matched_outbox_id', self::PAYROLL_LINK_COLUMN, 'document_id', 'fiction_days'] as $key) {
            if (array_key_exists($key, $row)) {
                $row[$key] = $row[$key] !== null ? (int) $row[$key] : null;
            }
        }
        foreach (['hidden_by', 'local_content_purged_by', 'lifecycle_row_version', 'category_id', 'read_by', 'attachment_count', 'matched_outbox_artifact_id'] as $key) {
            if (array_key_exists($key, $row)) {
                $row[$key] = $row[$key] !== null ? (int) $row[$key] : null;
            }
        }
        if (!array_key_exists('hidden_at', $row)) {
            $row['hidden_at'] = null;
            $row['hidden_by'] = null;
            $row['local_content_state'] = 'available';
            $row['local_content_purged_at'] = null;
            $row['local_content_purged_by'] = null;
            $row['lifecycle_row_version'] = 1;
        }
        if (array_key_exists('sender_is_public_authority', $row)) {
            $row['sender_is_public_authority'] = $row['sender_is_public_authority'] !== null
                ? (bool) $row['sender_is_public_authority']
                : null;
        }
        return $row;
    }
}
