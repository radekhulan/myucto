<?php

declare(strict_types=1);

namespace MyInvoice\Service\Nonprofit\Membership;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Nonprofit\Membership\MembershipBalanceRepository;
use MyInvoice\Repository\Nonprofit\Membership\MembershipListRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Mail\RecipientResolver;
use MyInvoice\Service\Mail\SupplierEmailContext;
use MyInvoice\Service\Qr\QrPaymentGenerator;
use PDO;

/**
 * Upomínky neuhrazených členských předpisů po splatnosti: náhled a ruční odeslání jednomu členovi
 * nebo hromadně nad filtrem seznamu.
 *
 * Dluh určuje {@see MembershipReconciliationService::overdueOpenClaims()} stejně jako detail člena:
 * upomíná se jen prokazatelně otevřený zůstatek (nespárovaný nebo částečně uhrazený předpis po splatnosti),
 * předpis k prověření ne. Příjemce řeší sdílený {@see RecipientResolver} s účelem `reminders` (kontakty
 * „upomínky“, jinak „doklady“, jinak hlavní e-mail kontaktu) včetně kopie organizaci. Člen bez příjemce
 * je v náhledu i výsledku „přeskočený“.
 *
 * Odeslání se zapíše do nonprofit_membership_reminders (bez adres a textu) a do aktivity. Automatické
 * upomínky z cronu ({@see MembershipAutoReminderService}) jdou stejnou cestou s příznakem is_automatic.
 */
final class MembershipReminderService
{
    public const TEMPLATE = 'membership_reminder';
    public const MAX_MEMBERS = 500;
    public const AUDIT_SENT = 'nonprofit_membership.reminder_sent';
    public const AUDIT_FAILED = 'nonprofit_membership.reminder_failed';
    /** Pojistka proti dvojímu odeslání (dvojklik, souběžná dávka): členovi upomenutému před chvílí se znovu neposílá. */
    private const RESEND_GUARD_MINUTES = 5;

    private readonly MembershipReconciliationService $reconciliation;

    public function __construct(
        private readonly Connection $db,
        private readonly Mailer $mailer,
        private readonly RecipientResolver $recipients,
        private readonly QrPaymentGenerator $qr,
        private readonly ActivityLogger $activity,
        private readonly ?string $today = null,
    ) {
        $this->reconciliation = new MembershipReconciliationService(new MembershipBalanceRepository($db));
    }

    /**
     * Náhled: členové s dluhem po splatnosti (výběr ID, nebo všichni podle filtru seznamu), co se jim pošle,
     * a přeskočení (bez e-mailu, bez dluhu po splatnosti).
     * @param ?list<int> $memberIds
     */
    public function preview(int $supplier, ?array $memberIds, array $filter): array
    {
        [$ids, $truncated] = $memberIds === null ? $this->candidates($supplier, $filter) : [self::ids($memberIds), false];
        $debts = $ids === [] ? [] : $this->reconciliation->overdueOpenClaims($supplier, $ids, $this->today());
        $members = $this->members($supplier, $ids);
        $hasRecipient = $this->primaryRecipients($supplier, $members);
        $last = self::lastReminders($this->db, $supplier, $ids);
        $items = $skipped = [];
        $total = 0;
        foreach ($ids as $id) {
            $member = $members[$id] ?? null;
            if ($member === null || $member['erased']) {
                $skipped[] = ['member_id' => $id, 'member_number' => $member['member_number'] ?? null, 'name' => null, 'reason' => 'not_found'];
                continue;
            }
            $base = ['member_id' => $id, 'member_number' => $member['member_number'], 'name' => $member['name'], 'main_email' => $member['main_email'],
                'last_reminder_at' => $last[$id] ?? null];
            if (!isset($debts[$id])) {
                if ($memberIds !== null) $skipped[] = $base + ['reason' => 'no_overdue_debt'];
                continue;
            }
            if (!$hasRecipient[$id]) {
                $skipped[] = $base + ['reason' => 'no_email'];
                continue;
            }
            $claims = array_map(self::claimView(...), $debts[$id]);
            $open = array_sum(array_column($claims, 'open_cents'));
            $total += $open;
            $items[] = $base + ['claims' => $claims, 'open_cents' => $open];
        }
        return ['items' => $items, 'skipped' => $skipped, 'total_open_cents' => $total, 'truncated' => $truncated, 'as_of' => $this->today()];
    }

    /**
     * Odeslání vybraným členům (typicky ID z náhledu). Dluh i příjemce se počítají znovu, takže člen, který mezitím
     * zaplatil nebo přišel o e-mail, se přeskočí. Chyba odeslání jednomu členovi ostatní nezastaví.
     * @param list<int> $memberIds
     * @param ?int $actor uživatel; null u automatické upomínky z cronu
     */
    public function send(int $supplier, array $memberIds, ?int $actor, ?string $ip = null, string $agent = '', bool $automatic = false): array
    {
        $ids = self::ids($memberIds);
        if ($ids === []) throw new MembershipException('nonprofit_membership_reminder_invalid', 'Vyberte členy, kterým se má poslat upomínka.');
        $debts = $this->reconciliation->overdueOpenClaims($supplier, $ids, $this->today());
        $members = $this->members($supplier, $ids);
        $recent = $this->recentlyReminded($supplier, $ids);
        $context = (new SupplierEmailContext($this->db))->forSupplier($supplier);
        $payment = $this->paymentAccount($supplier);
        $sent = $skipped = $failed = [];
        foreach ($ids as $id) {
            $member = $members[$id] ?? null;
            if ($member === null || $member['erased']) { $skipped[] = ['member_id' => $id, 'reason' => 'not_found']; continue; }
            if (!isset($debts[$id])) { $skipped[] = ['member_id' => $id, 'reason' => 'no_overdue_debt']; continue; }
            if (isset($recent[$id])) { $skipped[] = ['member_id' => $id, 'reason' => 'recently_reminded']; continue; }
            $resolved = $this->recipients->resolve(RecipientResolver::TYPE_REMINDERS, [
                'client_id' => $member['client_id'], 'client_main_email' => $member['main_email'], 'supplier_id' => $supplier, 'project_id' => null,
            ]);
            if ($resolved['to'] === []) { $skipped[] = ['member_id' => $id, 'reason' => 'no_email']; continue; }
            $claims = array_map(self::claimView(...), $debts[$id]);
            $open = array_sum(array_column($claims, 'open_cents'));
            $recipientCount = count($resolved['to']) + count($resolved['cc']) + count($resolved['bcc']);
            $audit = ['member_id' => $id, 'claim_ids' => array_column($claims, 'claim_id'), 'open_cents' => $open, 'recipients' => $recipientCount, 'automatic' => $automatic];
            try {
                $locale = $member['language'] === 'en' ? 'en' : 'cs';
                $this->mailer->sendTemplate(self::TEMPLATE, $locale, $resolved['to'], $this->vars($member, $claims, $open, $context, $payment, $locale),
                    null, $resolved['cc'], $resolved['bcc'], [], $actor, templateSupplierId: $supplier);
            } catch (\Throwable $e) {
                $this->activity->log(self::AUDIT_FAILED, $actor, 'nonprofit_member', $id, $audit + ['error' => mb_substr($e->getMessage(), 0, 500)], $ip, $agent, $supplier);
                $failed[] = ['member_id' => $id, 'message' => mb_substr($e->getMessage(), 0, 300)];
                continue;
            }
            $this->db->pdo()->prepare('INSERT INTO nonprofit_membership_reminders(supplier_id,member_id,sent_by,claim_count,open_cents,recipient_count,is_automatic) VALUES(?,?,?,?,?,?,?)')
                ->execute([$supplier, $id, $actor, count($claims), $open, min($recipientCount, 65535), $automatic ? 1 : 0]);
            $this->activity->log(self::AUDIT_SENT, $actor, 'nonprofit_member', $id, $audit, $ip, $agent, $supplier);
            $sent[] = ['member_id' => $id, 'recipients' => count($resolved['to']), 'open_cents' => $open];
        }
        return ['sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];
    }

    /**
     * Datum poslední upomínky členů jedním dotazem přes ix_nmrem_member.
     * @param list<int> $memberIds @return array<int,string>
     */
    public static function lastReminders(Connection $db, int $supplier, array $memberIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($memberIds)), 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $q = $db->pdo()->prepare("SELECT member_id,MAX(sent_at) sent_at FROM nonprofit_membership_reminders FORCE INDEX(ix_nmrem_member)
                WHERE supplier_id=? AND member_id IN ({$marks}) GROUP BY member_id");
            $q->execute([$supplier, ...$chunk]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(int) $row['member_id']] = (string) $row['sent_at'];
        }
        return $out;
    }

    /**
     * Kandidáti hromadné upomínky: členové s nestornovaným předpisem po splatnosti v rozsahu filtru (rok, označení,
     * hledání), po dávkách v pořadí ID, dokud se nenaplní MAX_MEMBERS dlužníků. Vymazaní členové se vynechají.
     * @return array{0:list<int>,1:bool} ID dlužníků a příznak, že další zbyli
     */
    private function candidates(int $supplier, array $filter): array
    {
        $list = new MembershipListRepository($this->db);
        [$cases, $caseParams] = $list->caseCondition($filter, 'cc');
        [$search, $searchParams] = $list->searchCondition($filter);
        $erased = MembershipListRepository::erasedSql('m');
        $out = [];
        $after = 0;
        while (true) {
            $q = $this->db->pdo()->prepare("SELECT DISTINCT k.member_id FROM nonprofit_membership_charge_claims k FORCE INDEX(ix_nmclaim_member)
                JOIN nonprofit_membership_charge_operations o ON o.supplier_id=k.supplier_id AND o.id=k.operation_id AND o.operation='issue'
                JOIN nonprofit_membership_charge_cases cc ON cc.supplier_id=k.supplier_id AND cc.id=k.case_id
                JOIN nonprofit_members m ON m.supplier_id=k.supplier_id AND m.id=k.member_id
                JOIN clients c ON c.supplier_id=m.supplier_id AND c.id=m.client_id
                LEFT JOIN nonprofit_membership_charge_claims r ON r.supplier_id=k.supplier_id AND r.original_claim_id=k.id AND r.kind='reversal'
                WHERE k.supplier_id=? AND k.member_id>? AND k.kind='issue' AND r.id IS NULL AND o.due_date<? AND NOT {$erased}{$cases}{$search}
                ORDER BY k.member_id LIMIT " . self::MAX_MEMBERS);
            $q->execute([$supplier, $after, $this->today(), ...$caseParams, ...$searchParams]);
            $chunk = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            if ($chunk === []) return [$out, false];
            $debts = $this->reconciliation->overdueOpenClaims($supplier, $chunk, $this->today());
            foreach ($chunk as $id) {
                if (!isset($debts[$id])) continue;
                if (count($out) === self::MAX_MEMBERS) return [$out, true];
                $out[] = $id;
            }
            if (count($chunk) < self::MAX_MEMBERS) return [$out, false];
            $after = $chunk[array_key_last($chunk)];
        }
    }

    /** @param list<int> $ids @return array<int,array<string,mixed>> */
    private function members(int $supplier, array $ids): array
    {
        if ($ids === []) return [];
        $erased = MembershipListRepository::erasedSql('m');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->db->pdo()->prepare("SELECT m.id,m.member_number,m.client_id,{$erased} erased,c.main_email,c.language,
              COALESCE(NULLIF(TRIM(c.company_name),''),TRIM(CONCAT_WS(' ',c.first_name,c.last_name))) name
            FROM nonprofit_members m JOIN clients c ON c.supplier_id=m.supplier_id AND c.id=m.client_id
            WHERE m.supplier_id=? AND m.id IN ({$marks})");
        $q->execute([$supplier, ...$ids]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $erasedRow = (int) $row['erased'] === 1;
            $out[(int) $row['id']] = ['id' => (int) $row['id'], 'member_number' => $erasedRow ? null : $row['member_number'], 'client_id' => (int) $row['client_id'],
                'erased' => $erasedRow, 'main_email' => $erasedRow ? null : $row['main_email'], 'language' => (string) $row['language'],
                'name' => $erasedRow ? null : (string) $row['name']];
        }
        return $out;
    }

    /**
     * Má člen hlavního příjemce (náhled bez dotazu na člena): platný hlavní e-mail, nebo aktivní kontakt s účelem
     * upomínky či doklady v roli „komu“. Odeslání pak příjemce řeší přesně přes RecipientResolver.
     * @param array<int,array<string,mixed>> $members @return array<int,bool>
     */
    private function primaryRecipients(int $supplier, array $members): array
    {
        $out = [];
        foreach ($members as $id => $member) {
            $email = trim((string) ($member['main_email'] ?? ''));
            $out[$id] = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
        }
        $clients = array_values(array_unique(array_column(array_filter($members, static fn (array $m): bool => !$m['erased']), 'client_id')));
        if ($clients === []) return $out;
        $marks = implode(',', array_fill(0, count($clients), '?'));
        $q = $this->db->pdo()->prepare("SELECT ce.client_id,ce.email,ce.usages FROM client_email_contacts ce
            JOIN clients c ON c.id=ce.client_id AND c.supplier_id=? WHERE ce.client_id IN ({$marks}) AND ce.is_active=1");
        $q->execute([$supplier, ...$clients]);
        $withContact = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (filter_var(trim((string) $row['email']), FILTER_VALIDATE_EMAIL) === false) continue;
            foreach ((array) json_decode((string) $row['usages'], true) as $usage) {
                if (is_array($usage) && in_array($usage['usage'] ?? '', ['reminders', 'documents'], true) && ($usage['recipient'] ?? 'to') === 'to') {
                    $withContact[(int) $row['client_id']] = true;
                }
            }
        }
        foreach ($members as $id => $member) {
            if (isset($withContact[$member['client_id']])) $out[$id] = true;
        }
        return $out;
    }

    /** @param list<int> $ids @return array<int,true> */
    private function recentlyReminded(int $supplier, array $ids): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->db->pdo()->prepare("SELECT DISTINCT member_id FROM nonprofit_membership_reminders FORCE INDEX(ix_nmrem_member)
            WHERE supplier_id=? AND member_id IN ({$marks}) AND sent_at>(NOW() - INTERVAL " . self::RESEND_GUARD_MINUTES . ' MINUTE)');
        $q->execute([$supplier, ...$ids]);
        return array_fill_keys(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** Účet organizace v Kč pro platební údaje a QR: výchozí aktivní účet CZK firmy. */
    private function paymentAccount(int $supplier): ?array
    {
        $q = $this->db->pdo()->prepare("SELECT account_number,bank_code,bank_name,iban,bic FROM currencies
            WHERE supplier_id=? AND code='CZK' AND is_active=1 ORDER BY is_default DESC,id LIMIT 1");
        $q->execute([$supplier]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (trim((string) $row['account_number']) === '' && trim((string) $row['iban']) === '')) return null;
        return $row;
    }

    private function vars(array $member, array $claims, int $openCents, ?array $supplier, ?array $payment, string $locale): array
    {
        $symbols = array_values(array_unique(array_filter(array_column($claims, 'variable_symbol'), static fn (?string $vs): bool => $vs !== null && $vs !== '')));
        // Jeden VS pro celou částku jen tehdy, když ho nesou všechny předpisy; jinak se platí po předpisech.
        $commonVs = count($symbols) === 1 && count(array_filter($claims, static fn (array $c): bool => ($c['variable_symbol'] ?? '') === '')) === 0 ? $symbols[0] : null;
        $amount = round($openCents / 100, 2);
        $supplierName = (string) ($supplier['display_name'] ?? '') !== '' ? (string) $supplier['display_name'] : (string) ($supplier['company_name'] ?? '');
        $qr = null;
        if ($payment !== null && $commonVs !== null) {
            $qr = $this->qr->generate('CZK', $amount, $commonVs, $payment, $supplierName !== '' ? $supplierName : 'MyÚčto.cz',
                message: ($locale === 'en' ? 'Membership fee ' : 'Členský příspěvek ') . $commonVs);
        }
        $oldest = min(array_column($claims, 'due_date'));
        $days = (int) (new \DateTimeImmutable($this->today()))->diff(new \DateTimeImmutable($oldest))->days;
        $subject = ($locale === 'en' ? 'Membership fee reminder' : 'Upomínka členského příspěvku') . ($supplierName !== '' ? ' — ' . $supplierName : '');
        return [
            'subject' => $subject,
            'supplier' => $supplier,
            'client_name' => (string) $member['name'],
            'member_name' => (string) $member['name'],
            'member_number' => (string) $member['member_number'],
            'claims' => array_map(static fn (array $c): array => [
                'title' => $c['title_key'], 'period_from' => $c['period_from'], 'period_to' => $c['period_to'], 'due_date' => $c['due_date'],
                'amount' => round($c['amount_cents'] / 100, 2), 'open_amount' => round($c['open_cents'] / 100, 2), 'variable_symbol' => $c['variable_symbol'],
            ], $claims),
            'amount_to_pay' => $amount,
            'currency' => 'CZK',
            'payment_varsymbol' => $commonVs,
            'days_overdue' => $days,
            'bank_account' => $payment !== null && trim((string) $payment['account_number']) !== ''
                ? trim((string) $payment['account_number']) . (trim((string) $payment['bank_code']) !== '' ? '/' . trim((string) $payment['bank_code']) : '') : null,
            'iban' => $payment !== null && trim((string) $payment['iban']) !== '' ? trim((string) $payment['iban']) : null,
            'qr_data_uri' => $qr,
            'is_test' => false,
        ];
    }

    private static function claimView(array $claim): array
    {
        return ['claim_id' => $claim['claim_id'], 'title_key' => $claim['title_key'], 'period_from' => $claim['period_from'], 'period_to' => $claim['period_to'],
            'due_date' => $claim['due_date'], 'amount_cents' => $claim['amount_cents'], 'open_cents' => (int) $claim['settlement']['open_cents'],
            'variable_symbol' => $claim['variable_symbol']];
    }

    /** @return list<int> */
    private static function ids(array $memberIds): array
    {
        if (!array_is_list($memberIds) || count($memberIds) > self::MAX_MEMBERS) {
            throw new MembershipException('nonprofit_membership_reminder_invalid', 'Upomínku lze poslat nejvýše ' . self::MAX_MEMBERS . ' členům najednou.');
        }
        foreach ($memberIds as $id) {
            if (!is_int($id) || $id <= 0) throw new MembershipException('nonprofit_membership_reminder_invalid', 'Neplatný výběr členů.');
        }
        return array_values(array_unique($memberIds));
    }

    private function today(): string
    {
        return $this->today ?? date('Y-m-d');
    }
}
