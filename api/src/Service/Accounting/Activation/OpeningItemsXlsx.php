<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Activation;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\SaldoRepository;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Ares\AresClient;
use PDO;

final class OpeningItemsXlsx
{
    private const PREFIXES = ['issued' => ['311', '324'], 'purchase' => ['321', '314']];

    public function __construct(
        private readonly Connection $db,
        private readonly OpeningXlsx $xlsx,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly AresClient $ares,
        private readonly ClientRepository $clients,
        private readonly OpeningItemWriter $writer,
        private readonly SaldoRepository $saldo,
        private readonly ActivityLogger $logger,
    ) {}

    public function preview(int $supplierId, string $kind, string $content, bool $canCreate, bool $canUpdate): array
    {
        $hash = hash('sha256', $content);
        $opening = $this->opening($supplierId);
        return $this->plan($supplierId, $kind, $hash, $this->xlsx->rows($kind, $content), $opening, $canCreate, $canUpdate);
    }

    public function apply(
        int $supplierId, string $kind, string $content, string $previewHash, int $userId, bool $canCreate, bool $canUpdate, ?string $ip = null, ?string $userAgent = null,
    ): array {
        $file = $this->xlsx->rows($kind, $content);
        $hash = hash('sha256', $content);
        $plan = $this->plan($supplierId, $kind, $hash, $file, $this->opening($supplierId), $canCreate, $canUpdate);
        $this->assertPreview($plan, $previewHash);

        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare('SELECT id FROM supplier WHERE id = ? FOR UPDATE')->execute([$supplierId]);
            $opening = $this->opening($supplierId, true);
            $plan = $this->plan($supplierId, $kind, $hash, $file, $opening, $canCreate, $canUpdate, $plan['partners']);
            $this->assertPreview($plan, $previewHash);
            $this->xlsx->register($supplierId, $kind, $hash);
            $partners = $this->savePartners($supplierId, $kind, $plan['partners']);
            $vatRate = $pdo->query("SELECT id FROM vat_rates WHERE country = 'CZ' AND rate_percent = 0 ORDER BY id LIMIT 1")->fetchColumn();
            if ($vatRate === false) {
                throw new PostingException('opening_xlsx_vat_rate', 'V číselníku chybí česká nulová sazba DPH.', 409);
            }
            $documents = [];
            foreach ($plan['rows'] as $row) {
                $id = $this->writer->insert($supplierId, $kind, $row, $partners[$row['partner_key']], $opening, (int) $vatRate, $userId);
                $documents[] = ['id' => $id, 'row' => $row['row'], 'number' => $row['number']];
            }
            $this->logger->log(
                'accounting.opening_items_imported', $userId, 'supplier', $supplierId,
                ['kind' => $kind, 'count' => count($documents), 'opening_date' => $opening['entry_date'], 'file_hash' => $hash],
                $ip, $userAgent, $supplierId,
            );
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof \PDOException && ($e->errorInfo[1] ?? null) === 1062) {
                throw new PostingException('opening_xlsx_duplicate_document', 'Během importu vznikl doklad se stejným číslem. Spusťte znovu kontrolu nanečisto.', 409);
            }
            throw $e;
        }
        if ($kind === 'issued') {
            $this->writer->refreshClientStats(array_values($partners));
        }
        return $plan + ['documents' => $documents];
    }

    private function assertPreview(array $plan, string $previewHash): void
    {
        if ($plan['errors'] !== [] || !hash_equals($plan['preview_hash'], $previewHash)) {
            throw new PostingException('opening_xlsx_preview_changed', 'Podklady importu se změnily nebo obsahují chyby. Zopakujte kontrolu nanečisto.', 409);
        }
    }

    private function opening(int $supplierId, bool $lock = false): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT e.id, e.entry_date, e.period_id, p.status
               FROM supplier s
               JOIN journal_entries e ON e.supplier_id = s.id AND e.source_type = 'opening'
               JOIN accounting_periods p ON p.supplier_id = e.supplier_id AND p.id = e.period_id
               LEFT JOIN accounting_supplier_settings a ON a.supplier_id = s.id
              WHERE s.id = ? AND s.accounting_mode = 'double_entry'
                AND (s.accounting_starts_on IS NULL OR e.entry_date = s.accounting_starts_on)
                AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND (a.locked_until IS NULL OR e.entry_date > a.locked_until)
              ORDER BY e.entry_date, e.id LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row['status'] !== 'open') {
            throw new PostingException('opening_xlsx_entry_missing', 'Import vyžaduje zaúčtovanou otevírací rozvahu v otevřeném a nezamčeném období.', 409);
        }
        return $row;
    }

    private function plan(
        int $supplierId, string $kind, string $hash, array $source, array $opening, bool $canCreate, bool $canUpdate,
        ?array $previewPartners = null,
    ): array {
        if ($this->xlsx->wasImported($supplierId, $kind, $hash)) {
            throw new PostingException('opening_xlsx_duplicate', 'Tento soubor již byl importován.', 409);
        }
        $accounts = $this->accounts->codeToIdMap($supplierId, $opening['entry_date']);
        $stmt = $this->db->pdo()->prepare('SELECT code, id FROM currencies WHERE supplier_id = ? AND is_active = 1 ORDER BY is_default, id DESC');
        $stmt->execute([$supplierId]);
        $currencies = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $rows = [];
        $errors = [];
        $seen = [];
        foreach ($source as $line) {
            try {
                $row = $this->normalize($kind, $line, $opening['entry_date'], $accounts, $currencies);
                $key = self::documentKey($kind, $row['number'], $row['partner_key'], $row['issue_date']);
                if (isset($seen[$key])) {
                    throw new \InvalidArgumentException('duplicate_document');
                }
                $seen[$key] = true;
                $rows[] = $row;
            } catch (\InvalidArgumentException $e) {
                $errors[] = ['row' => $line['row_number'], 'code' => $e->getMessage()];
            }
        }
        $partners = $this->partners($supplierId, $kind, $rows, $canCreate, $canUpdate, $previewPartners);
        $duplicates = $this->documentDuplicates($supplierId, $kind, $rows, $partners);
        foreach ($rows as $row) {
            $partner = $partners[$row['partner_key']];
            if (isset($partner['error'])) {
                $errors[] = ['row' => $row['row'], 'code' => $partner['error']];
            }
            if (isset($duplicates[self::documentKey($kind, $row['number'], $row['partner_key'], $row['issue_date'])])) {
                $errors[] = ['row' => $row['row'], 'code' => 'duplicate_document'];
            }
        }
        $coverage = $this->coverage($supplierId, $kind, $opening, $rows, $accounts);
        $result = ['rows' => $rows, 'errors' => $errors, 'partners' => $partners, 'coverage' => $coverage, 'opening_date' => $opening['entry_date']];
        $result['preview_hash'] = hash('sha256', json_encode([$hash, $opening['id'], $result], JSON_THROW_ON_ERROR));
        return $result;
    }

    private function normalize(string $kind, array $line, string $start, array $accounts, array $currencies): array
    {
        $type = strtr(mb_strtolower($line['Typ']), ['á' => 'a', 'ř' => 'r', 'í' => 'i']);
        $advance = in_array($type, ['zaloha', 'advance'], true);
        $types = $kind === 'issued' ? ['vydana', 'issued'] : ['prijata', 'purchase'];
        if (!$advance && !in_array($type, $types, true)) {
            throw new \InvalidArgumentException('document_type');
        }
        $number = $line['Číslo dokladu'];
        $vs = $line['VS'];
        if ($number === '' || mb_strlen($number) > ($kind === 'issued' ? 20 : 50)
            || ($vs !== '' && !preg_match('/^\d{1,10}$/D', $vs))) {
            throw new \InvalidArgumentException('document_number');
        }
        $issue = OpeningXlsx::date($line['Datum vystavení']);
        $tax = $line['DUZP'] === '' ? $issue : OpeningXlsx::date($line['DUZP']);
        $due = OpeningXlsx::date($line['Splatnost']);
        if ($issue === null || $tax === null || $due === null || $issue >= $start || $tax >= $start) {
            throw new \InvalidArgumentException('document_date');
        }
        $currency = strtoupper($line['Měna']);
        $rate = $line['Kurz'] === '' && $currency === 'CZK' ? 1.0 : OpeningXlsx::number($line['Kurz'], 6);
        if (!isset($currencies[$currency]) || $rate === null || $rate <= 0.0 || $rate >= 1_000_000.0 || ($currency === 'CZK' && $rate !== 1.0)) {
            throw new \InvalidArgumentException('currency');
        }
        $total = OpeningXlsx::number($line['Částka celkem']);
        $remaining = OpeningXlsx::number($line['Zbývá uhradit']);
        if ($total === null || $remaining === null || $total <= 0.0 || $remaining > $total
            || (!$advance && $remaining <= 0.0) || $total * $rate >= 10_000_000_000.0) {
            throw new \InvalidArgumentException('document_amount');
        }
        $account = $line['Účet'];
        if (!($accounts[$account]['is_active'] ?? false) || substr($account, 0, 3) !== self::PREFIXES[$kind][(int) $advance]) {
            throw new \InvalidArgumentException('document_account');
        }
        $ic = preg_replace('/\s+/u', '', $line['IČO']) ?? '';
        $name = $line['Název partnera'];
        if (($ic !== '' && !preg_match('/^\d{1,8}$/D', $ic)) || ($ic === '' && $name === '') || mb_strlen($name) > 190) {
            throw new \InvalidArgumentException('partner_identity');
        }
        $ic = $ic === '' ? '' : str_pad($ic, 8, '0', STR_PAD_LEFT);
        return [
            'row' => $line['row_number'], 'number' => $number, 'vs' => $vs, 'advance' => $advance,
            'issue_date' => $issue, 'tax_date' => $tax, 'due_date' => $due, 'currency' => $currency,
            'currency_id' => (int) $currencies[$currency], 'rate' => $rate, 'total' => $total, 'remaining' => $remaining,
            'paid' => round($total - $remaining, 2), 'account' => $account, 'account_id' => $accounts[$account]['id'],
            'ic' => $ic, 'partner_name' => $name, 'partner_key' => $ic !== '' ? $ic : 'name:' . mb_strtolower($name),
        ];
    }

    private function partners(
        int $supplierId, string $kind, array $rows, bool $canCreate, bool $canUpdate, ?array $preview,
    ): array {
        $identifiers = array_column($rows, null, 'partner_key');
        if ($identifiers === []) {
            return [];
        }
        $pdo = $this->db->pdo();
        $lookup = [];
        foreach ($identifiers as $row) {
            if ($row['ic'] !== '') {
                $lookup[] = $row['ic'];
                $lookup[] = ltrim($row['ic'], '0');
            } else {
                $lookup[] = $row['partner_name'];
            }
        }
        $placeholders = implode(',', array_fill(0, count($lookup), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, company_name, ic, dic, street, city, zip, is_customer, is_vendor, archived_at
               FROM clients WHERE supplier_id = ? AND merged_into_client_id IS NULL
                AND (ic IN ({$placeholders}) OR ((ic IS NULL OR ic = '') AND company_name IN ({$placeholders}))) ORDER BY id"
        );
        $stmt->execute([$supplierId, ...$lookup, ...$lookup]);
        $existing = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = trim((string) $row['ic']) !== ''
                ? str_pad((string) $row['ic'], 8, '0', STR_PAD_LEFT) : 'name:' . mb_strtolower($row['company_name']);
            $existing[$key][] = $row;
        }

        $partners = [];
        $role = $kind === 'issued' ? 'is_customer' : 'is_vendor';
        $aresUnavailable = false;
        foreach ($identifiers as $key => $row) {
            $matches = $existing[$key] ?? [];
            if (count($matches) > 1 || ($matches !== [] && $matches[0]['archived_at'] !== null)) {
                $partners[$key] = ['error' => 'partner_ambiguous'];
                continue;
            }
            if ($matches !== []) {
                $partner = $matches[0];
                $partners[$key] = $partner + ['source' => 'existing', 'add_role' => !$partner[$role]];
                if (!$partner[$role] && !$canUpdate) {
                    $partners[$key]['error'] = 'partner_permission';
                }
                continue;
            }
            if (!$canCreate) {
                $partners[$key] = ['error' => 'partner_permission'];
                continue;
            }
            if (($preview[$key]['source'] ?? null) === 'existing') {
                $partners[$key] = ['error' => 'partner_changed'];
                continue;
            }
            if (isset($preview[$key])) {
                $partners[$key] = $preview[$key];
                continue;
            }
            $ares = $row['ic'] === '' || $aresUnavailable ? null : $this->ares->lookup($row['ic']);
            if ($row['ic'] !== '' && $ares === null) {
                $aresUnavailable = true;
                $partners[$key] = ['error' => 'ares_unavailable'];
                continue;
            }
            if (($ares['found'] ?? false) && !empty($ares['data']['company_name']) && ($ares['data']['ic'] ?? '') === $row['ic']) {
                $partners[$key] = array_intersect_key($ares['data'], array_flip(['company_name', 'ic', 'dic', 'street', 'city', 'zip', 'country_iso2', 'is_vat_payer'])) + ['source' => 'ares'];
                continue;
            }
            $partners[$key] = $row['partner_name'] === ''
                ? ['error' => 'partner_not_found']
                : ['company_name' => $row['partner_name'], 'ic' => $row['ic'], 'source' => $row['ic'] === '' ? 'file' : 'ares_not_found'];
        }
        return $partners;
    }

    private function savePartners(int $supplierId, string $kind, array $partners): array
    {
        $role = $kind === 'issued' ? 'is_customer' : 'is_vendor';
        $update = $this->db->pdo()->prepare("UPDATE clients SET {$role} = 1 WHERE supplier_id = ? AND id = ?");
        $ids = [];
        foreach ($partners as $key => $partner) {
            if ($partner['source'] === 'existing') {
                $ids[$key] = (int) $partner['id'];
                if ($partner['add_role']) {
                    $update->execute([$supplierId, $ids[$key]]);
                }
                continue;
            }
            $ids[$key] = $this->clients->create($partner + [
                'is_customer' => $kind === 'issued', 'is_vendor' => $kind === 'purchase',
            ], $supplierId);
        }
        return $ids;
    }

    private static function documentKey(string $kind, string $number, string $partnerKey, string $date): string
    {
        return $kind === 'issued' ? mb_strtolower($number) : json_encode([$partnerKey, mb_strtolower($number), $date], JSON_THROW_ON_ERROR);
    }

    private function documentDuplicates(int $supplierId, string $kind, array $rows, array $partners): array
    {
        if ($rows === []) {
            return [];
        }
        $issued = $kind === 'issued';
        $table = $issued ? 'invoices' : 'purchase_invoices';
        $number = $issued ? 'varsymbol' : 'vendor_invoice_number';
        $partner = $issued ? 'client_id' : 'vendor_id';
        $numbers = array_values(array_unique(array_column($rows, 'number')));
        $partnerKeys = [];
        foreach ($partners as $key => $client) {
            if (isset($client['id'])) {
                $partnerKeys[$client['id']] = (string) $key;
            }
        }
        if (!$issued && $partnerKeys === []) {
            return [];
        }
        $partnersFilter = $issued ? '' : ' AND vendor_id IN (' . implode(',', array_fill(0, count($partnerKeys), '?')) . ')';
        $stmt = $this->db->pdo()->prepare(
            "SELECT {$number}, {$partner}, issue_date FROM {$table} WHERE supplier_id = ? AND {$number} IN ("
            . implode(',', array_fill(0, count($numbers), '?')) . ')' . $partnersFilter
        );
        $stmt->execute([$supplierId, ...$numbers, ...($issued ? [] : array_keys($partnerKeys))]);
        $duplicates = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $record) {
            $key = $partnerKeys[$record[$partner]] ?? '';
            $duplicates[self::documentKey($kind, $record[$number], (string) $key, $record['issue_date'])] = true;
        }
        return $duplicates;
    }

    private function coverage(int $supplierId, string $kind, array $opening, array $rows, array $accounts): array
    {
        $statement = $this->db->pdo()->prepare(
            "SELECT a.account_code, SUM(IF(l.side = 'debit', l.signed_amount, -l.signed_amount))
               FROM journal_entry_lines l
               JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
              WHERE l.supplier_id = ? AND l.entry_id = ? GROUP BY a.account_code ORDER BY a.account_code"
        );
        $statement->execute([$supplierId, $opening['id']]);
        $balances = $statement->fetchAll(PDO::FETCH_KEY_PAIR);
        $totals = [];
        foreach ($rows as $row) {
            $prefix = substr($row['account'], 0, 3);
            $totals[$prefix] = ($totals[$prefix] ?? 0.0) + round(($row['advance'] ? $row['paid'] : $row['remaining']) * $row['rate'], 2);
        }
        $linked = $this->db->pdo()->prepare(
            'SELECT l.doc_id, l.opening_amount, a.account_code
               FROM journal_entry_document_links l
               LEFT JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.opening_account_id
              WHERE l.supplier_id = ? AND l.entry_id = ? AND l.doc_type = ?'
        );
        $linked->execute([$supplierId, $opening['id'], $kind === 'issued' ? 'invoice' : 'purchase_invoice']);
        $prior = array_column($linked->fetchAll(PDO::FETCH_ASSOC), null, 'doc_id');
        $coverage = [];
        foreach (self::PREFIXES[$kind] as $prefix) {
            $sign = in_array($prefix, ['321', '324'], true) ? -1 : 1;
            $openingTotal = 0.0;
            foreach ($balances as $code => $balance) {
                if (str_starts_with((string) $code, $prefix)) {
                    $openingTotal += (float) $balance * $sign;
                }
            }
            $existing = 0.0;
            foreach ($prior as $document) {
                if (str_starts_with((string) $document['account_code'], $prefix)) {
                    $existing += (float) $document['opening_amount'];
                }
            }
            if (isset($accounts[$prefix]) && array_filter($prior, static fn (array $doc): bool => $doc['opening_amount'] === null) !== []) {
                $existingItems = $this->saldo->openItems(
                    $supplierId, $accounts[$prefix]['id'], $opening['entry_date'], $prefix,
                );
                foreach ($existingItems as $item) {
                    $document = $prior[$item['doc_id']] ?? null;
                    if ($document !== null && $document['opening_amount'] === null && $item['doc_type'] === ($kind === 'issued' ? 'invoice' : 'purchase_invoice')) {
                        $existing += round((float) $item['booked_signed'] * (1.0 - (float) $item['paid_ratio']), 2) * $sign;
                    }
                }
            }
            $sum = round($existing + ($totals[$prefix] ?? 0.0), 2);
            if ($openingTotal !== 0.0 || $sum !== 0.0 || isset($totals[$prefix])) {
                $coverage[] = ['account' => $prefix, 'opening' => round($openingTotal, 2), 'documents' => $sum, 'difference' => round($sum - $openingTotal, 2)];
            }
        }
        return $coverage;
    }
}
