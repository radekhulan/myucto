<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai\Assistant;

final class AssistantEvidence implements AssistantDataSource
{
    private const DETAIL = [
        'invoice' => ['get_invoice', 'Vydaná faktura', '/invoices/'],
        'purchase_invoice' => ['get_purchase_invoice', 'Přijatá faktura', '/purchase-invoices/'],
        'bank_transaction' => ['get_bank_transaction', 'Bankovní pohyb', '/bank'],
        'journal_entry' => ['get_journal_entry', 'Účetní zápis', '/accounting/journal?entry_id='],
        'stock' => ['get_stock_document', 'Skladový doklad', '/stock/documents/'],
        'cash' => ['get_cash_document', 'Pokladní doklad', '/accounting/cash'],
    ];
    private const REPORTS = [
        'monthly_check' => ['accounting_monthly_check', 'Měsíční kontrola', '/accounting/monthly-check'],
        'closing' => ['accounting_closing_status', 'Uzávěrka', '/accounting/periods'],
        'general_ledger' => ['general_ledger', 'Hlavní kniha', '/accounting/general-ledger'],
        'trial_balance' => ['trial_balance', 'Obratová předvaha', '/accounting/trial-balance'],
        'vat' => ['vat_return_preview', 'Náhled DPH', '/reports/dph'],
        'vat_control' => ['vat_control_statement_preview', 'Náhled KH', '/reports/kh'],
        'income_tax' => ['income_tax_preview_read_only', 'Daň z příjmů', '/reports/income-tax'],
    ];
    public array $facts = [];
    public array $warnings = [];
    public array $trace = [];
    public bool $missing = false;
    public bool $partial = false;
    public bool $read = false;
    public bool $sourceDocument = false;
    public ?string $clarification = null;
    public ?string $documentDate = null;
    private array $amounts = [];
    private array $differences = [];
    private int $calls = 0;

    public function __construct(private readonly ?AssistantDataSource $source, private readonly ?AssistantProgress $progress = null) {}

    public function catalog(): array
    {
        return $this->source?->catalog() ?? [];
    }

    public function call(string $name, array $arguments): array
    {
        $this->progress?->update('reading_data');
        if (!$this->source || ++$this->calls > 12 || !in_array($name, array_column($this->catalog(), 'name'), true)) {
            return ['ok' => false, 'text' => 'Zdroj není dostupný nebo byl dosažen limit čtení.'];
        }
        $r = $this->source->call($name, $arguments);
        if (!$r['ok']) return $r;
        $this->read = true;
        $payload = json_decode($r['text'], true);
        if (is_array($payload)) {
            if (in_array($name, array_column(self::DETAIL, 0), true)) $this->sourceDocument = true;
            if ($name === 'list_unpaid_invoices' && isset($payload['data'], $payload['meta']['total'])) {
                return $this->unpaid($payload, $arguments);
            }
            if ($name === 'saldo') $this->saldo($payload, $arguments);
            if ($name === 'unsettled_advances') $this->advances($payload, $arguments);
            if ($name === 'bank_transaction_posting_preview') $this->posting($payload, (int) ($arguments['id'] ?? 0));
            $kind = array_search($name, array_map(static fn ($r) => $r[0], self::REPORTS), true);
            if ($kind !== false || $name === 'accounting_period_check_findings' || ($name === 'vat_ledger' && isset($arguments['kh_section']))) {
                return ['ok'=>true, 'text'=>$this->report($kind ?: $name, $payload, $arguments)];
            }
            if (($payload['truncated'] ?? false) || ($payload['complete'] ?? true) === false
                || ($payload['meta']['pages'] ?? 1) > 1 || (isset($payload['items'], $payload['total']) && is_array($payload['items']) && count($payload['items']) < $payload['total'])) {
                $this->partial = true;
            }
            $r['text'] = json_encode(self::minimize($payload), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }
        if (mb_strlen($r['text']) > AssistantToolbox::MAX_RESULT_CHARS) $this->partial = true;
        return $r;
    }

    public function messages(array $messages, string $version): void
    {
        foreach ($messages as $row) {
            $this->fact($row['code'], $row['message'], $row['area'] . ' · v' . $version,
                AssistantAppRoutes::allows($row['route']) ? $row['route'] : null);
        }
        if ($messages) $this->warnings[] = 'Hlášení odpovídají kódu v této verzi. Konkrétní příčinu ověřte v podkladech dokladu.';
    }

    public function rule(array $rule): void
    {
        $state = $rule['verification'] ?? null;
        if (!$state) return;
        if (!$state['available']) {
            $this->warnings[] = $state['reason'];
            return;
        }
        $source = $rule['title'] . ' · v' . $rule['application_version'];
        foreach ($state['checks'] as $check) {
            $this->fact($check['label'], $check['passed'] ? 'Splněno' : 'Nesplněno', $source,
                AssistantAppRoutes::allows($rule['route']) ? $rule['route'] : null);
        }
    }

    public function locateInvoice(string $question): ?array
    {
        if (!preg_match('/\b(?:(přijat\w*|vydan\w*)\s+)?faktur[auyě]\s+(?:č(?:íslo|\.)\s*)?([a-z0-9][a-z0-9\/-]{3,48})\b/iu', $question, $m)
            || !preg_match('/\d{3}/', $m[2])) return null;
        $type = mb_strtolower($m[1]);
        $number = mb_strtoupper($m[2]);
        $args = ['query'=>$number, 'per_page'=>25];
        if (preg_match('/\b(?:rok[u]?|z|za)\s+(20\d{2})\b/iu', $question, $year)) $args['year'] = (int) $year[1];
        if (preg_match('/\b(CZK|USD|EUR|GBP|PLN|CHF)\b/u', $question, $currency)) $args['currency'] = $currency[1];
        $matches = [];
        $tools = ['invoice'=>'list_invoices', 'purchase_invoice'=>'list_purchase_invoices'];
        $incomplete = false;
        foreach ($tools as $kind => $tool) {
            if ($type && str_starts_with($type, 'přijat') !== ($kind === 'purchase_invoice')) continue;
            $result = $this->fetch($tool, $args, false);
            if (!isset($result['meta']['total'], $result['data']) || $result['meta']['total'] > 25) {
                $incomplete = true;
                continue;
            }
            foreach ($result['data'] as $group) {
                foreach ($group['invoices'] ?? [] as $row) {
                    if (!in_array($number, [mb_strtoupper((string) ($row['varsymbol'] ?? '')),
                        mb_strtoupper((string) ($row['vendor_invoice_number'] ?? ''))], true)) continue;
                    $id = (int) ($row['id'] ?? 0);
                    if ($id < 1) continue;
                    $matches[] = ['kind'=>$kind, 'id'=>$id, 'row'=>$row];
                }
            }
        }
        if (!$incomplete && count($matches) === 1) {
            return ['kind'=>$matches[0]['kind'], 'id'=>$matches[0]['id'], 'intent'=>'explain_document'];
        }
        $this->clarification = 'Doklad se nepodařilo jednoznačně určit. Upřesněte přijatou nebo vydanou fakturu a rok, případně otevřete dotaz z detailu dokladu.';
        foreach (array_slice($matches, 0, 10) as $match) {
            [, $label, $prefix] = self::DETAIL[$match['kind']];
            $row = $match['row'];
            $this->fact($label . ' ' . $number, implode(' · ', array_filter([$row['issue_date'] ?? '',
                $row['client_company_name'] ?? $row['vendor_company_name'] ?? '', $row['currency'] ?? ''])),
                'Detail #' . $match['id'], $prefix . $match['id']);
        }
        return null;
    }

    public function prepare(?array $context, ?callable $taxPreview = null): string
    {
        if (!$context || ($context['intent'] ?? '') === 'procedure') return '';
        $kind = $context['kind'];
        $id = $context['id'] ?? null;
        if (isset(self::DETAIL[$kind])) {
            $ids = $context['ids'] ?? ($id ? [$id] : []);
            if (!$ids) return '';
            [$name, $label, $prefix] = self::DETAIL[$kind];
            foreach ($ids as $key) {
                $doc = $this->fetch($name, ['id' => $key]);
                if (!$doc || (int) ($doc['id'] ?? 0) !== $key) {
                    $this->missing = true;
                    continue;
                }
                $url = match ($kind) {
                    'bank_transaction' => (int) ($doc['statement_id'] ?? 0) > 0
                        ? '/bank/' . (int) $doc['statement_id'] . '?tx=' . $key . '&detail=1' : '/bank',
                    'cash' => $prefix . '/' . $key . '/edit',
                    default => $prefix . $key,
                };
                $source = "$label #$key";
                $this->fact($label, (string) ($doc['document_no'] ?? $doc['varsymbol'] ?? $doc['number'] ?? "#$key"), $source, $url);
                $partner = $doc['vendor_company_name'] ?? $doc['client_company_name'] ?? null;
                if (is_string($partner) && $partner !== '') $this->fact('Protistrana', $partner, $source, $url);
                foreach (['status' => 'Stav', 'payment_status' => 'Úhrada', 'match_status' => 'Párování', 'issue_date' => 'Vystavení',
                    'posted_at' => 'Datum pohybu', 'entry_date' => 'Datum zápisu', 'due_date' => 'Splatnost', 'booked_at' => 'Zaúčtováno'] as $field => $title) {
                    if (is_string($doc[$field] ?? null)) $this->fact($title, $doc[$field], $source, $url);
                }
                if (count($ids) === 1) {
                    $date = substr((string) ($doc['tax_date'] ?? $doc['posted_at'] ?? $doc['entry_date'] ?? $doc['issue_date'] ?? $doc['doc_date'] ?? ''), 0, 10);
                    if (preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) $this->documentDate = $date;
                }
                foreach (['total_with_vat' => 'Celkem', 'amount' => 'Částka', 'paid_total' => 'Uhrazeno', 'remaining_amount' => 'Zbývá uhradit',
                    'paid_amount' => 'Uhrazeno', 'original_amount' => 'Původní částka', 'amount_czk' => 'V korunách'] as $field => $title) {
                    $currency = $field === 'amount_czk' ? 'CZK' : ($doc[$field === 'original_amount' ? 'original_currency' : 'currency'] ?? '');
                    $this->money($title, $doc[$field] ?? null, (string) $currency, $source, $url);
                }
                if ($kind === 'bank_transaction') {
                    $journalId = (int) ($doc['posting']['journal_entry_id'] ?? $doc['journal_entry_id'] ?? 0);
                    if ($journalId > 0) {
                        $this->fact('Zápis v deníku', "#$journalId", $source, '/accounting/journal?entry_id=' . $journalId);
                    } else {
                        $this->fetch('bank_transaction_posting_preview', ['id' => $key], false);
                    }
                }
                if ($kind === 'journal_entry') $this->journalLines($doc['lines'] ?? [], $source, $url);
                if ($kind === 'purchase_invoice') {
                    $this->payments($doc, $source, $url);
                } elseif ($kind === 'invoice' && count($ids) === 1 && in_array('list_invoice_payments', array_column($this->catalog(), 'name'), true)) {
                    $payments = $this->fetch('list_invoice_payments', ['id'=>$key], false);
                    if ($payments) $this->payments($payments + ['currency'=>$doc['currency'] ?? ''], $source, $url);
                }
                if (count($ids) === 1 && in_array($kind, ['invoice', 'purchase_invoice'], true)) {
                    $entries = $this->fetch('list_document_journal_entries', ['source' => trim($prefix, '/'), 'id' => $key], false);
                    foreach (array_slice($entries['entries'] ?? $entries['items'] ?? $entries ?? [], 0, 6) as $entry) {
                        if (is_array($entry) && ($entryId = (int) ($entry['id'] ?? 0)) > 0) {
                            $this->fact('Účetní zápis', '#' . $entryId . ' ' . ($entry['status'] ?? ''), $source, '/accounting/journal?entry_id=' . $entryId);
                        }
                    }
                }
            }
        } elseif ($kind === 'saldo') {
            $args = array_intersect_key($context, array_flip(['account', 'as_of', 'period_id','partner_id']));
            if (!isset($args['period_id'], $args['as_of']) || isset($context['currency']) || ($context['account_match'] ?? '') === 'exact') {
                $this->missing = true;
                $this->warnings[] = 'Saldokonto vyžaduje účetní období a porovnatelný rozsah analytik bez omezení měny.';
            } else {
                $this->fetch('saldo', $args);
                if (isset($this->differences[$args['account'] ?? '']) && !isset($args['partner_id']) && !$this->missing) {
                    $this->residualLines($args['account'], $args['as_of']);
                }
                if (in_array($args['account'] ?? '', ['314','324'], true) && !isset($args['partner_id']) && !$this->missing) {
                    $this->fetch('unsettled_advances', ['side' => $args['account'] === '324' ? 'issued' : 'received',
                        'as_of' => $args['as_of'], 'per_page' => 5], false);
                }
            }
        } elseif (isset(self::REPORTS[$kind])) {
            [$tool, $label] = self::REPORTS[$kind];
            $args = match ($kind) {
                'vat', 'vat_control' => array_intersect_key($context, array_flip(['year','month','period'])),
                'income_tax' => array_intersect_key($context, ['year'=>true]),
                'monthly_check' => array_intersect_key($context, array_flip(['period_id','date_from','date_to'])),
                'closing' => array_intersect_key($context, ['period_id'=>true]),
                default => array_filter(['period_id'=>$context['period_id'] ?? null, 'from'=>$context['date_from'] ?? null,
                    'to'=>$context['date_to'] ?? null, 'account_from'=>$context['account'] ?? null, 'account_to'=>$context['account'] ?? null]),
            };
            if ((!isset($args['period_id']) && !isset($args['year'])) || (in_array($kind, ['vat','vat_control'], true) && !isset($args['month']))
                || (isset($args['account_from']) && ($kind !== 'general_ledger' || isset($context['account_match'])))) {
                $this->missing = true;
            } else {
                if ($kind === 'income_tax') {
                    $this->progress?->update('reading_data');
                    try {
                        $report = $taxPreview && in_array('income_tax_analysis', array_column($this->catalog(), 'name'), true)
                            ? $taxPreview($args['year']) : null;
                    } catch (\Exception) {
                        $report = null;
                    }
                    $this->trace[] = ['kind'=>'data','tool'=>$tool,'label'=>$label,'detail'=>(string) $args['year'],'status'=>$report ? 'ok' : 'error'];
                    if (!$report) $this->missing = true;
                    else $this->read = true;
                } else {
                    $summary = $this->fetch($tool, $args);
                    return $summary ? $this->encode($summary, 10000) : '';
                }
                if (!$report) return '';
                return $this->report($kind, $report, $args);
            }
        }
        return $this->encode($this->facts, 12000);
    }

    private function payments(array $doc, string $source, string $url): void
    {
        foreach (['bank_payments'=>'Banka', 'cash_payments'=>'Pokladna', 'settlement_payments'=>'Zápočet', 'payments'=>'Úhrada'] as $field=>$label) {
            $items = $doc[$field] ?? [];
            if (!is_array($items)) continue;
            if (count($items) > 10) $this->partial = true;
            foreach (array_slice($items, 0, 10) as $payment) {
                $statement = (int) ($payment['statement_id'] ?? $payment['bank_statement_id'] ?? 0);
                $tx = (int) ($payment['bank_transaction_id'] ?? 0);
                $link = $tx > 0 && $statement > 0 ? "/bank/$statement?tx=$tx&detail=1" : $url;
                $date = $payment['date'] ?? $payment['posted_at'] ?? $payment['paid_at'] ?? '';
                $this->money(trim("$label $date"), $payment['amount'] ?? null, $payment['currency'] ?? $doc['currency'] ?? '', $source, $link);
                $this->money('Původní částka', $payment['original_amount'] ?? null, $payment['original_currency'] ?? '', $source, $link);
                $journal = (int) ($payment['journal_entry_id'] ?? 0);
                if ($journal > 0) {
                    $this->fact("$label · deník", "#$journal", $source, "/accounting/journal?entry_id=$journal");
                } elseif ($field === 'bank_payments' && ($payment['posted'] ?? null) === false) {
                    $this->fact("Pohyb #$tx", 'Spárován bez zápisu v deníku', $source, $link);
                }
            }
        }
    }

    private function report(string $kind, array $report, array $args): string
    {
        $result = AssistantReportEvidence::extract($kind, $report, $args);
        foreach ($result['facts'] as $row) {
            $this->fact($row['label'], $row['value'], $row['source'], $row['url'] ?? null, true);
        }
        $this->warnings = array_merge($this->warnings, $result['warnings']);
        $this->partial = $this->partial || $result['partial'];
        if (!($result['summary']['available'] ?? false)) $this->missing = true;
        $summary = $result['summary'];
        if (strlen(json_encode($summary)) > 9600) {
            unset($summary['examples'], $summary['drilldowns']);
            $this->partial = true;
        }
        $reference = array_map(static fn ($row) => [$row['id'], $row['label'], $row['value']], $this->facts);
        $response = ['výběr' => $args, 'podklady' => $reference, 'sestava' => $summary];
        if (mb_strlen(json_encode($response, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) > 10000) {
            $response['podklady'] = array_slice($reference, 0, 10);
            unset($response['sestava']['examples']);
            $this->partial = true;
        }
        return $this->encode($response, 10000);
    }

    private function fetch(string $name, array $args, bool $required = true): ?array
    {
        $r = $this->call($name, $args);
        $data = $r['ok'] ? json_decode($r['text'], true) : null;
        $ok = is_array($data);
        $this->trace[] = ['kind'=>'data', 'tool'=>$name, 'label'=>$name, 'detail'=>json_encode($args), 'status'=>$ok ? 'ok' : 'error'];
        if (!$ok) {
            if ($required) $this->missing = true;
            else $this->warnings[] = "Doplňující údaje nejsou dostupné ($name).";
            return null;
        }
        return $data;
    }

    private function saldo(array $data, array $args): void
    {
        $date = $data['as_of'] ?? null;
        if (!is_string($date) || (isset($args['as_of']) && $args['as_of'] !== $date)) {
            $this->missing = true;
            return;
        }
        $matched = false;
        foreach ($data['accounts'] ?? [] as $block) {
            $code = (string) ($block['account']['code'] ?? '');
            if (!preg_match('/^\d{3}[\d.]*$/D', $code) || !in_array((string) ($args['account'] ?? 'all'), ['all', $code], true)) continue;
            $matched = true;
            if (($block['matches'] ?? null) === false) $this->differences[$code] = true;
            $source = "Saldokonto $code k $date";
            $url = '/accounting/saldo?' . http_build_query($args);
            foreach (['gl_balance'=>'Hlavní kniha', 'open_items_total'=>'Otevřené položky', 'difference'=>'Rozdíl'] as $key => $label) {
                if (isset($args['partner_id']) && $key !== 'open_items_total') continue;
                $this->money($label, $block[$key] ?? null, 'CZK', $source, $url);
            }
            if (isset($block['open_items_count'])) $this->fact('Počet otevřených položek', (string) $block['open_items_count'], $source, $url);
        }
        if (!$matched && isset($args['account']) && $args['account'] !== 'all') $this->missing = true;
    }

    private function residualLines(string $account, string $date): void
    {
        $report = $this->fetch('list_saldo_settlements_residual_lines', ['account'=>$account, 'as_of'=>$date], false);
        if (!$report) return;
        $lines = $report['items'] ?? [];
        if (count($lines) > 10) $this->partial = true;
        foreach (array_slice($lines, 0, 10) as $line) {
            $id = (int) ($line['entry_id'] ?? 0);
            $code = (string) ($line['account_code'] ?? '');
            if ($id < 1 || !str_starts_with($code, $account) || ($line['entry_date'] ?? '9999') > $date) continue;
            $side = ($line['side'] ?? '') === 'debit' ? 'MD' : 'Dal';
            $this->money("K prověření · $side $code", $line['free_amount'] ?? null, 'CZK', "Zápis #$id k $date",
                '/accounting/journal?entry_id=' . $id);
        }
        if ($lines) $this->warnings[] = 'Volné části zápisů jsou podkladem ke kontrole. Samy o sobě nedokládají chybu.';
    }

    private function advances(array $data, array $args): void
    {
        $r = $data['reconciliation'] ?? null;
        if (!$r || isset($args['partner_id']) || isset($args['currency'])) return;
        $source = 'Nevyúčtované zálohy ' . ($r['account_code'] ?? '') . ' k ' . ($data['as_of'] ?? $args['as_of'] ?? '');
        $url = '/accounting/unsettled-advances?' . http_build_query(array_intersect_key($args, ['side'=>true,'as_of'=>true]));
        if (($r['fx_estimate'] ?? false) || ($r['missing_rate_count'] ?? 0) > 0) {
            $this->warnings[] = 'Porovnání záloh je orientační kvůli měnovému přepočtu nebo chybějícímu kurzu.';
            return;
        }
        foreach (['balance'=>'Účet', 'documents_total_czk'=>'Evidence záloh', 'difference'=>'Rozdíl vůči evidenci'] as $key => $label) {
            $this->money($label, $r[$key] ?? null, 'CZK', $source, $url);
        }
    }

    private function posting(array $data, int $id): void
    {
        $source = "Náhled účtování pohybu #$id";
        if (!empty($data['reason'])) $this->fact('Důvod', (string) $data['reason'], $source);
        if (!empty($data['message'])) $this->fact('Kontrola', (string) $data['message'], $source);
        if (($data['resolved'] ?? false) === true) $this->journalLines($data['lines'] ?? [], $source);
    }

    private function journalLines(array $lines, string $source, ?string $url = null): void
    {
        if (count($lines) > 20) $this->partial = true;
        foreach (array_slice($lines, 0, 20) as $line) {
            if (!in_array($line['side'] ?? '', ['debit','credit'], true)) continue;
            $this->money(($line['side'] === 'debit' ? 'MD ' : 'Dal ') . ($line['account_code'] ?? ''), $line['amount'] ?? null, 'CZK', $source, $url);
        }
    }

    private function unpaid(array $data, array $args): array
    {
        $total = (int) $data['meta']['total'];
        $totals = $rows = [];
        $page = (int) ($data['meta']['page'] ?? 1);
        $pages = (int) ($data['meta']['pages'] ?? 1);
        $complete = $page === 1;
        $ids = [];
        while (true) {
            foreach ($data['data'] as $group) {
                foreach ($group['invoices'] ?? [] as $row) {
                    $id = (int) ($row['id'] ?? 0);
                    $currency = (string) ($row['currency'] ?? '');
                    $amount = $row['remaining_amount'] ?? null;
                    if (!$id || isset($ids[$id]) || !self::decimal($amount) || !preg_match('/^[A-Z]{3}$/D', $currency)) {
                        $complete = false;
                        continue;
                    }
                    $ids[$id] = true;
                    $totals[$currency] = bcadd($totals[$currency] ?? '0.00', (string) $amount, 2);
                    if (count($rows) < 20) $rows[] = array_intersect_key($row, array_flip(['id','varsymbol','client_name','client_company_name','currency','remaining_amount','due_date']));
                }
            }
            if (!$complete || $page >= $pages) break;
            if ($this->calls >= 12 || $pages - $page > 12 - $this->calls) {
                $complete = false;
                break;
            }
            $arguments = array_replace($args, ['page'=>++$page]);
            $this->progress?->update('reading_data');
            $this->calls++;
            $next = $this->source->call('list_unpaid_invoices', $arguments);
            $data = $next['ok'] ? json_decode($next['text'], true) : null;
            $complete = isset($data['data']) && ($data['meta']['total'] ?? null) === $total
                && ($data['meta']['page'] ?? null) === $page && ($data['meta']['pages'] ?? null) === $pages;
            $this->trace[] = ['kind'=>'data','tool'=>'list_unpaid_invoices','label'=>'Neuhrazené faktury',
                'detail'=>"strana $page", 'status'=>$complete ? 'ok' : 'error'];
            if (!$complete) break;
        }
        $complete = $complete && count($ids) === $total;
        $source = !empty($args['overdue_only']) ? 'Po splatnosti' : 'Neuhrazené faktury';
        if (isset($args['client_id'])) $source .= ' · odběratel #' . (int) $args['client_id'];
        $this->fact('Doklady v ukázce / celkem', count($rows) . ' / ' . $total, $source, '/invoices');
        if ($complete) {
            foreach ($totals as $currency => $amount) $this->money('Zbývá uhradit', $amount, $currency, $source, '/invoices');
        } else {
            $this->partial = true;
        }
        return ['ok'=>true, 'text'=>$this->encode(['total'=>$total, 'complete'=>$complete, 'totals_by_currency'=>$complete ? $totals : null,
            'shown'=>min(20,count($rows)), 'examples'=>array_slice($rows,0,20)], 10000)];
    }

    private function money(string $label, mixed $amount, string $currency, string $source, ?string $url = null): void
    {
        if (!self::decimal($amount) || !preg_match('/^[A-Z]{3}$/D', $currency)) return;
        $canonical = bcadd((string) $amount, '0', 2);
        $this->amounts[$currency][$canonical] = true;
        [$whole, $fraction] = explode('.', $canonical);
        $this->fact($label, preg_replace('/\B(?=(\d{3})+$)/', ' ', $whole) . ',' . $fraction . ' ' . $currency, $source, $url);
    }

    private static function decimal(mixed $value): bool
    {
        return is_numeric($value) && preg_match('/^-?\d{1,24}(?:\.\d{1,2}0*)?$/D', (string) $value);
    }

    public function renderReferences(string $answer): ?string
    {
        $invalid = false;
        $text = preg_replace_callback('/\{\{f([0-9]+)\}\}/u', function ($match) use (&$invalid) {
            $fact = $this->facts[(int) $match[1] - 1] ?? null;
            if (!$fact || !preg_match('/^[-\d][\d\h.,]* [A-Z]{3}$/uD', $fact['value'])) {
                $invalid = true;
                return '';
            }
            $label = str_replace(['[', ']', "\r", "\n"], ' ', $fact['label']);
            $value = $label . ' ' . $fact['value'];
            return isset($fact['url']) ? '[' . $value . '](' . $fact['url'] . ')' : $value;
        }, $answer);
        return $invalid ? null : $text;
    }

    public function supportsAmounts(string $answer): bool
    {
        preg_match_all('/(?<![\d.,])([−-]?\h*\d+(?:\h\d{3})*(?:[,.]\d{1,2})?)\h*(Kč|CZK|EUR|€|USD|GBP|PLN|CHF)(?!\p{L})/iu', $answer, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $currency = match (mb_strtoupper($match[2])) {
                'KČ' => 'CZK', '€' => 'EUR', default => mb_strtoupper($match[2]),
            };
            $amount = str_replace(['−', ','], ['-', '.'], preg_replace('/\h+/u', '', $match[1]));
            if (!self::decimal($amount) || !isset($this->amounts[$currency][bcadd($amount, '0', 2)])) return false;
        }
        return true;
    }

    private function fact(string $label, string $value, string $source, ?string $url = null, bool $report = false): void
    {
        if (count($this->facts) >= 120) {
            $this->partial = true;
            return;
        }
        $this->facts[] = array_filter(['id'=>'f' . (count($this->facts) + 1), 'label'=>$label,
            'value'=>mb_substr($value, 0, 180), 'source'=>$source, 'url'=>$url], static fn ($v) => $v !== null);
        if ($report && preg_match('/^([−-]?[\d\h]+(?:[,.]\d{1,2})?)\h+(Kč|[A-Z]{3})$/uD', $value, $m)) {
            $amount = str_replace(['−', ','], ['-', '.'], preg_replace('/\h+/u', '', $m[1]));
            if (self::decimal($amount)) $this->amounts[$m[2] === 'Kč' ? 'CZK' : $m[2]][bcadd($amount, '0', 2)] = true;
        }
    }

    private function encode(array $value, int $limit): string
    {
        $text = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        if (mb_strlen($text) <= $limit) return $text;
        $this->partial = true;
        return mb_substr($text, 0, $limit) . "\n[… neúplný výřez, nelze sčítat …]";
    }

    private static function minimize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match('/token|password|secret|signature|base64|_path$/i', $key)) unset($value[$key]);
            elseif (is_array($item)) $value[$key] = self::minimize($item);
        }
        return $value;
    }
}
