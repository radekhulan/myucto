<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Recurring;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Accounting\InternalDocumentException;
use MyInvoice\Service\Accounting\InternalDocumentService;
use MyInvoice\Service\Invoice\DescriptionPlaceholders;
use MyInvoice\Service\Invoice\MonthSynchronizer;
use MyInvoice\Http\IsoDate;
use PDO;

/**
 * Opakované interní doklady: rozvrh (měsíčně / čtvrtletně / ročně, den v měsíci, od–do)
 * nad šablonou interního dokladu. Vzor je opakování ostatních pohledávek a závazků
 * ({@see \MyInvoice\Service\Accounting\OtherItemScheduleService}) a opakované faktury.
 *
 * Termín výskytu i = měsíc začátku + i × krok, den = `day_of_month` zkrácený na konec
 * měsíce (31 = vždy poslední den). Výskyt se zakládá jen s datem do `through` (denní
 * úloha posílá dnešek), takže rozvrh nevytváří doklady do budoucna.
 *
 * Režim `post` doklad po založení rovnou zaúčtuje stejnou cestou jako tlačítko Zaúčtovat
 * ({@see InternalDocumentService::post()}). Když zaúčtování selže (zamčené nebo uzavřené
 * období, zrušený účet), doklad zůstane konceptem, důvod se uloží do `last_error`
 * a další běh to zkusí znovu. Založení výskytu se tím nevrací: koncept je vidět
 * v seznamu a účetní ho může opravit a zaúčtovat ručně.
 */
final class InternalDocumentScheduleService
{
    public const FREQUENCIES = ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12];
    public const MODES = ['draft', 'post'];
    /** Nejvýš tolik výskytů za jeden běh (rozvrh založený zpětně za deset let se dožene po částech). */
    private const MAX_PER_RUN = 120;

    public function __construct(
        private readonly Connection $db,
        private readonly InternalDocumentService $documents,
    ) {}

    /** @return list<array<string,mixed>> */
    public function list(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.*, u.name AS created_by_name,
                    (SELECT COUNT(*) FROM internal_document_schedule_occurrences o
                      WHERE o.supplier_id = s.supplier_id AND o.schedule_id = s.id) AS occurrence_count,
                    (SELECT MAX(o.occurs_on) FROM internal_document_schedule_occurrences o
                      WHERE o.supplier_id = s.supplier_id AND o.schedule_id = s.id) AS last_occurs_on
               FROM internal_document_schedules s
               LEFT JOIN users u ON u.id = s.created_by
              WHERE s.supplier_id = ?
              ORDER BY s.status, s.name, s.id"
        );
        $stmt->execute([$supplierId]);
        return array_map(self::decode(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string,mixed> */
    public function get(int $supplierId, int $id): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT s.*, u.name AS created_by_name, NULL AS occurrence_count, NULL AS last_occurs_on
               FROM internal_document_schedules s
               LEFT JOIN users u ON u.id = s.created_by
              WHERE s.supplier_id = ? AND s.id = ?'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new InternalDocumentException('schedule_not_found', 'Opakování nebylo nalezeno.', 404);
        }
        $schedule = self::decode($row);
        $occ = $this->db->pdo()->prepare(
            'SELECT o.occurrence_index, o.occurs_on, d.id, d.document_no, d.status, d.amount
               FROM internal_document_schedule_occurrences o
               JOIN internal_documents d ON d.id = o.internal_document_id AND d.supplier_id = o.supplier_id
              WHERE o.supplier_id = ? AND o.schedule_id = ?
              ORDER BY o.occurrence_index DESC
              LIMIT 120'
        );
        $occ->execute([$supplierId, $id]);
        $schedule['occurrences'] = array_map(static fn (array $r): array => [
            'occurrence_index' => (int) $r['occurrence_index'],
            'occurs_on' => (string) $r['occurs_on'],
            'internal_document_id' => (int) $r['id'],
            'document_no' => $r['document_no'],
            'status' => (string) $r['status'],
            'amount' => (float) $r['amount'],
        ], $occ->fetchAll(PDO::FETCH_ASSOC));
        $schedule['occurrence_count'] = count($schedule['occurrences']);
        return $schedule;
    }

    /**
     * Nový rozvrh. Šablona přijde buď přímo (`template`: druh, popis, partner, poznámka,
     * řádky), nebo se převezme z existujícího interního dokladu (`source_document_id`).
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function create(int $supplierId, array $input, ?int $userId): array
    {
        $sourceId = isset($input['source_document_id']) && $input['source_document_id'] !== null && $input['source_document_id'] !== ''
            ? (int) $input['source_document_id'] : null;
        $rawTemplate = is_array($input['template'] ?? null) ? $input['template'] : null;
        if ($rawTemplate === null && $sourceId !== null) {
            $source = $this->documents->get($supplierId, $sourceId);
            $rawTemplate = [
                'kind' => $source['kind'],
                'title' => $source['title'],
                'partner_id' => $source['partner_id'],
                'partner_name' => $source['partner_name'],
                'note' => $source['note'],
                'lines' => array_map(static fn (array $l): array => array_intersect_key($l,
                    ['account_code' => 1, 'side' => 1, 'amount' => 1, 'is_red_storno' => 1, 'cost_center' => 1, 'dimensions' => 1]),
                    $source['lines'] ?? []),
                'title_sync_period' => ($input['title_sync_period'] ?? false) === true,
            ];
        }
        if ($rawTemplate === null) {
            throw new InternalDocumentException('template_required', 'Zadejte šablonu dokladu nebo zdrojový doklad.', 422);
        }
        $template = $this->template($supplierId, $rawTemplate);
        $settings = self::settings($input, null);
        $name = self::name($input['name'] ?? null, $template['title']);
        $nextIndex = self::firstIndex($settings['starts_on'], $settings['day_of_month']);

        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO internal_document_schedules
                (supplier_id, source_document_id, name, frequency, day_of_month, starts_on, ends_on,
                 next_index, mode, status, template_json, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $supplierId, $sourceId, $name, $settings['frequency'], $settings['day_of_month'], $settings['starts_on'],
            $settings['ends_on'], $nextIndex, $settings['mode'], 'active',
            json_encode($template, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $userId,
        ]);
        return $this->get($supplierId, (int) $this->db->pdo()->lastInsertId());
    }

    /**
     * Úprava rozvrhu: název, den v měsíci, konec, režim, stav a šablona. Četnost a začátek
     * se nemění (pořadí výskytů by se rozjelo s už založenými doklady); jiný rytmus = nový
     * rozvrh. Už založené doklady se nemění.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function update(int $supplierId, int $id, array $input): array
    {
        $current = $this->get($supplierId, $id);
        $settings = self::settings($input + [
            'frequency' => $current['frequency'],
            'day_of_month' => $current['day_of_month'],
            'starts_on' => $current['starts_on'],
            'ends_on' => $current['ends_on'],
            'mode' => $current['mode'],
        ], $current);
        $status = (string) ($input['status'] ?? $current['status']);
        if (!in_array($status, ['active', 'paused'], true)) {
            throw new InternalDocumentException('invalid_status', 'Neplatný stav opakování.', 422);
        }
        $template = array_key_exists('template', $input)
            ? $this->template($supplierId, is_array($input['template']) ? $input['template'] : [])
            : $current['template'];
        $name = self::name($input['name'] ?? $current['name'], $template['title']);
        $this->db->pdo()->prepare(
            'UPDATE internal_document_schedules
                SET name = ?, day_of_month = ?, ends_on = ?, mode = ?, status = ?, template_json = ?, last_error = NULL
              WHERE supplier_id = ? AND id = ?'
        )->execute([$name, $settings['day_of_month'], $settings['ends_on'], $settings['mode'], $status,
            json_encode($template, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $supplierId, $id]);
        return $this->get($supplierId, $id);
    }

    /** Zruší rozvrh; založené doklady zůstávají jako samostatné interní doklady. */
    public function delete(int $supplierId, int $id): void
    {
        $this->get($supplierId, $id);
        $this->db->pdo()->prepare('DELETE FROM internal_document_schedules WHERE supplier_id = ? AND id = ?')
            ->execute([$supplierId, $id]);
    }

    /**
     * Založí výskyty s datem do `$through` (včetně). Idempotentní: výskyt nese unikátní
     * dvojici (rozvrh, pořadí), `next_index` se posouvá ve stejné transakci pod zámkem
     * rozvrhu, takže souběžný běh úlohy a ruční „Vytvořit teď" stejný termín nezaloží dvakrát.
     *
     * @param array<string,mixed> $audit user_id, posted_by, ip, user_agent pro zaúčtování
     * @return array{created_ids:list<int>, posted_ids:list<int>, errors:list<string>}
     */
    public function generate(int $supplierId, int $id, string $through, ?int $userId, array $audit = []): array
    {
        if (!IsoDate::isValid($through)) {
            throw new InternalDocumentException('invalid_date', 'Neplatné datum.', 422);
        }
        $pdo = $this->db->pdo();
        $created = TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $id, $through, $userId): array {
            $ownTx = !$pdo->inTransaction();
            if ($ownTx) $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('SELECT * FROM internal_document_schedules WHERE supplier_id = ? AND id = ? FOR UPDATE');
                $stmt->execute([$supplierId, $id]);
                $schedule = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($schedule === false) {
                    throw new InternalDocumentException('schedule_not_found', 'Opakování nebylo nalezeno.', 404);
                }
                if ($schedule['status'] !== 'active') {
                    throw new InternalDocumentException('schedule_paused', 'Pozastavené opakování nevytváří doklady.', 409);
                }
                $template = json_decode((string) $schedule['template_json'], true, 512, JSON_THROW_ON_ERROR);
                $step = self::FREQUENCIES[$schedule['frequency']];
                $index = (int) $schedule['next_index'];
                $ids = [];
                for ($n = 0; $n < self::MAX_PER_RUN; $n++, $index++) {
                    $date = self::occurrenceDate((string) $schedule['starts_on'], (int) $schedule['day_of_month'], $index * $step);
                    if ($date > $through || ($schedule['ends_on'] !== null && $date > $schedule['ends_on'])) break;
                    $doc = $this->documents->create($supplierId, [
                        'kind' => $template['kind'] ?? 'other',
                        'title' => self::occurrenceTitle($template, $date),
                        'document_date' => $date,
                        'entry_date' => $date,
                        'partner_id' => $template['partner_id'] ?? null,
                        'partner_name' => $template['partner_name'] ?? null,
                        'note' => $template['note'] ?? null,
                        'lines' => $template['lines'] ?? [],
                    ], $userId);
                    $pdo->prepare('INSERT INTO internal_document_schedule_occurrences
                        (supplier_id, schedule_id, occurrence_index, occurs_on, internal_document_id) VALUES (?,?,?,?,?)')
                        ->execute([$supplierId, $id, $index, $date, (int) $doc['id']]);
                    $ids[] = (int) $doc['id'];
                }
                $pdo->prepare('UPDATE internal_document_schedules SET next_index = ?, last_run_at = NOW() WHERE supplier_id = ? AND id = ?')
                    ->execute([$index, $supplierId, $id]);
                if ($ownTx) $pdo->commit();
                return ['ids' => $ids, 'mode' => (string) $schedule['mode'], 'created_by' => $schedule['created_by']];
            } catch (\Throwable $e) {
                if (!TransactionFailure::rollbackIfAborted($pdo, $e) && $ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        });

        $posted = [];
        $errors = [];
        if ($created['mode'] === 'post') {
            // Zaúčtují se i dřívější výskyty, které minule zůstaly konceptem (zamčené období…).
            $drafts = $pdo->prepare("SELECT d.id FROM internal_document_schedule_occurrences o
                JOIN internal_documents d ON d.id = o.internal_document_id AND d.supplier_id = o.supplier_id
               WHERE o.supplier_id = ? AND o.schedule_id = ? AND d.status = 'draft' AND o.occurs_on <= ?
               ORDER BY o.occurrence_index");
            $drafts->execute([$supplierId, $id, $through]);
            $postedBy = $audit['posted_by'] ?? ($created['created_by'] !== null ? (int) $created['created_by'] : null);
            foreach ($drafts->fetchAll(PDO::FETCH_COLUMN) as $docId) {
                try {
                    $this->documents->post($supplierId, (int) $docId, $audit + ['user_id' => $postedBy, 'posted_by' => $postedBy]);
                    $posted[] = (int) $docId;
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction() && TransactionFailure::aborted($e)) {
                        throw $e;
                    }
                    $errors[] = mb_substr($e->getMessage(), 0, 240);
                }
            }
        }
        $pdo->prepare('UPDATE internal_document_schedules SET last_error = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$errors === [] ? null : mb_substr(implode(' | ', array_unique($errors)), 0, 500), $supplierId, $id]);

        return ['created_ids' => $created['ids'], 'posted_ids' => $posted, 'errors' => array_values(array_unique($errors))];
    }

    /**
     * Náhled termínů a názvů nejbližších výskytů pro rozepsané nastavení; nic neukládá.
     *
     * @param array<string,mixed> $input
     * @return list<array{date:string,title:string}>
     */
    public function preview(array $input, int $count = 6): array
    {
        $settings = self::settings($input, null);
        $title = trim((string) ($input['title'] ?? ''));
        $template = ['title' => $title] + array_intersect_key($input, ['title_template' => 1, 'title_sync_period' => 1]);
        $template = self::titleSettings($template);
        $out = [];
        $index = self::firstIndex($settings['starts_on'], $settings['day_of_month']);
        $step = self::FREQUENCIES[$settings['frequency']];
        for ($i = 0; $i < $count; $i++, $index++) {
            $date = self::occurrenceDate($settings['starts_on'], $settings['day_of_month'], $index * $step);
            if ($settings['ends_on'] !== null && $date > $settings['ends_on']) break;
            $out[] = ['date' => $date, 'title' => self::occurrenceTitle($template, $date)];
        }
        return $out;
    }

    public static function occurrenceDate(string $startsOn, int $dayOfMonth, int $months): string
    {
        $first = (new \DateTimeImmutable($startsOn))->modify('first day of this month')->modify('+' . $months . ' months');
        $day = min($dayOfMonth, (int) $first->format('t'));
        return $first->setDate((int) $first->format('Y'), (int) $first->format('m'), $day)->format('Y-m-d');
    }

    /** První pořadí: termín v měsíci začátku, který leží před začátkem, se přeskočí. */
    public static function firstIndex(string $startsOn, int $dayOfMonth): int
    {
        return self::occurrenceDate($startsOn, $dayOfMonth, 0) < $startsOn ? 1 : 0;
    }

    /**
     * Popis výskytu: šablona popisu se zástupnými znaky ({MESIC}, {ROK}…) jako u opakované
     * faktury, volitelně srovnání „MM/RRRR" v textu na měsíc výskytu. Bez šablony popis
     * zdroje beze změny.
     *
     * @param array<string,mixed> $template
     */
    public static function occurrenceTitle(array $template, string $date): string
    {
        $ref = new \DateTimeImmutable($date);
        $custom = $template['title_template'] ?? null;
        $title = is_string($custom) && $custom !== '' ? DescriptionPlaceholders::apply($custom, $ref) : (string) ($template['title'] ?? '');
        if (($template['title_sync_period'] ?? false) === true) {
            $title = MonthSynchronizer::syncTo($title, $ref);
        }
        return mb_substr($title, 0, 255);
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    private function template(int $supplierId, array $raw): array
    {
        $data = $this->documents->normalizeTemplate($supplierId, $raw);
        if ($data['lines'] === []) {
            throw new InternalDocumentException('lines_required', 'Šablona nemá žádné řádky kontace.', 422);
        }
        $balance = 0;
        foreach ($data['lines'] as $line) {
            $cents = (int) round($line['amount'] * 100) * ($line['is_red_storno'] ? -1 : 1);
            $balance += $line['side'] === 'debit' ? $cents : -$cents;
        }
        if ($balance !== 0) {
            throw new InternalDocumentException('unbalanced', 'Strany MD a D šablony se nerovnají.', 422);
        }
        $template = [
            'kind' => $data['kind'],
            'title' => $data['title'],
            'partner_id' => $data['partner_id'],
            'partner_name' => $data['partner_name'],
            'note' => $data['note'],
            'lines' => $data['lines'],
        ];
        return self::titleSettings($template + array_intersect_key($raw, ['title_template' => 1, 'title_sync_period' => 1]));
    }

    /**
     * @param array<string,mixed> $template
     * @return array<string,mixed>
     */
    private static function titleSettings(array $template): array
    {
        $custom = $template['title_template'] ?? null;
        unset($template['title_template']);
        if ($custom !== null && !is_string($custom)) {
            throw new InternalDocumentException('invalid_title_template', 'Šablona popisu musí být text.', 422);
        }
        $custom = $custom === null ? '' : trim($custom);
        if ($custom !== '') {
            if (mb_strlen($custom) > 255) {
                throw new InternalDocumentException('invalid_title_template', 'Šablona popisu může mít nejvýše 255 znaků.', 422);
            }
            $unknown = DescriptionPlaceholders::unknownTokens($custom);
            if ($unknown !== []) {
                throw new InternalDocumentException('unknown_title_placeholder',
                    'Šablona popisu obsahuje neznámý zástupný znak ' . implode(', ', $unknown) . '.', 422);
            }
            $template['title_template'] = $custom;
        }
        $sync = $template['title_sync_period'] ?? false;
        unset($template['title_sync_period']);
        if ($sync === true || $sync === 1 || $sync === '1') {
            $template['title_sync_period'] = true;
        }
        return $template;
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $current
     * @return array{frequency:string, day_of_month:int, starts_on:string, ends_on:?string, mode:string}
     */
    private static function settings(array $input, ?array $current): array
    {
        $frequency = (string) ($input['frequency'] ?? '');
        if (!isset(self::FREQUENCIES[$frequency])) {
            throw new InternalDocumentException('invalid_frequency', 'Vyberte měsíční, čtvrtletní nebo roční opakování.', 422);
        }
        $day = filter_var($input['day_of_month'] ?? null, FILTER_VALIDATE_INT);
        if ($day === false || $day < 1 || $day > 31) {
            throw new InternalDocumentException('invalid_day', 'Den v měsíci musí být 1 až 31 (31 = poslední den měsíce).', 422);
        }
        $startsOn = (string) ($input['starts_on'] ?? '');
        if (!IsoDate::isValid($startsOn)) {
            throw new InternalDocumentException('invalid_date', 'Zadejte platné datum začátku.', 422);
        }
        $endsOn = $input['ends_on'] ?? null;
        $endsOn = $endsOn === null || $endsOn === '' ? null : (string) $endsOn;
        if ($endsOn !== null && !IsoDate::isValid($endsOn)) {
            throw new InternalDocumentException('invalid_date', 'Zadejte platné datum konce.', 422);
        }
        if ($endsOn !== null && $endsOn < $startsOn) {
            throw new InternalDocumentException('invalid_end', 'Konec opakování předchází začátku.', 422);
        }
        $mode = (string) ($input['mode'] ?? ($current['mode'] ?? 'draft'));
        if (!in_array($mode, self::MODES, true)) {
            throw new InternalDocumentException('invalid_mode', 'Vyberte koncept nebo zaúčtování.', 422);
        }
        return ['frequency' => $frequency, 'day_of_month' => (int) $day, 'starts_on' => $startsOn, 'ends_on' => $endsOn, 'mode' => $mode];
    }

    private static function name(mixed $name, string $fallback): string
    {
        $name = trim(is_string($name) ? $name : '');
        $name = $name === '' ? $fallback : $name;
        return mb_substr($name, 0, 255);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function decode(array $row): array
    {
        $template = json_decode((string) $row['template_json'], true, 512, JSON_THROW_ON_ERROR);
        $step = self::FREQUENCIES[$row['frequency']];
        $next = self::occurrenceDate((string) $row['starts_on'], (int) $row['day_of_month'], (int) $row['next_index'] * $step);
        $finished = $row['ends_on'] !== null && $next > $row['ends_on'];
        $amount = 0.0;
        foreach ((array) ($template['lines'] ?? []) as $line) {
            if (($line['side'] ?? '') === 'debit') $amount += (float) $line['amount'] * (!empty($line['is_red_storno']) ? -1 : 1);
        }
        return [
            'id' => (int) $row['id'],
            'source_document_id' => $row['source_document_id'] !== null ? (int) $row['source_document_id'] : null,
            'name' => (string) $row['name'],
            'frequency' => (string) $row['frequency'],
            'day_of_month' => (int) $row['day_of_month'],
            'starts_on' => (string) $row['starts_on'],
            'ends_on' => $row['ends_on'],
            'mode' => (string) $row['mode'],
            'status' => (string) $row['status'],
            'finished' => $finished,
            'next_on' => $row['status'] === 'active' && !$finished ? $next : null,
            'next_title' => $row['status'] === 'active' && !$finished ? self::occurrenceTitle($template, $next) : null,
            'amount' => round($amount, 2),
            'template' => $template,
            'last_run_at' => $row['last_run_at'],
            'last_error' => $row['last_error'],
            'occurrence_count' => $row['occurrence_count'] !== null ? (int) $row['occurrence_count'] : null,
            'last_occurs_on' => $row['last_occurs_on'],
            'created_by_name' => $row['created_by_name'],
            'created_at' => $row['created_at'],
        ];
    }
}
