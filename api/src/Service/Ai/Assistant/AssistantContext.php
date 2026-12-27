<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai\Assistant;

use MyInvoice\Service\Ai\AccountingAssistantException;

final class AssistantContext
{
    private const KINDS = ['invoice', 'purchase_invoice', 'bank_transaction', 'journal_entry', 'saldo', 'monthly_check',
        'vat', 'closing', 'stock', 'cash', 'general_ledger', 'trial_balance', 'income_tax', 'vat_control'];

    public static function parse(mixed $raw): ?array
    {
        if ($raw === null || $raw === 'null') return null;
        if (is_string($raw) && strlen($raw) <= 4096) $raw = json_decode($raw, true);
        $error = AccountingAssistantException::invalid('Neplatný výběr dokladu nebo období pro asistenta.');
        if (!is_array($raw) || !in_array($raw['kind'] ?? null, self::KINDS, true)) throw $error;
        $out = ['kind' => $raw['kind']];
        foreach (['id', 'period_id', 'partner_id', 'year', 'month'] as $key) {
            if (!isset($raw[$key])) continue;
            $value = $raw[$key];
            if (!is_int($value) || $value < 1 || ($key === 'year' && ($value < 1900 || $value > 9999))
                || ($key === 'month' && $value > 12)) throw $error;
            $out[$key] = $value;
        }
        if (isset($raw['ids'])) {
            if (!in_array($raw['kind'], ['invoice', 'purchase_invoice'], true) || isset($out['id'])
                || !is_array($raw['ids']) || !array_is_list($raw['ids']) || count($raw['ids']) > 10 || !$raw['ids']) throw $error;
            foreach ($raw['ids'] as $id) {
                if (!is_int($id) || $id <= 0) throw $error;
            }
            $out['ids'] = array_values(array_unique($raw['ids']));
        }
        foreach (['as_of', 'date_from', 'date_to'] as $key) {
            if (!isset($raw[$key])) continue;
            if (!is_string($raw[$key]) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $raw[$key], $m)
                || (int) $m[1] < 1900 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) throw $error;
            $out[$key] = $raw[$key];
        }
        if (isset($out['date_from'], $out['date_to']) && $out['date_from'] > $out['date_to']) throw $error;
        foreach (['account' => '/^(?:all|[0-9]{3}[.0-9]{0,16})$/D', 'currency' => '/^[A-Z]{3}$/D',
            'account_match' => '/^(exact|prefix)$/D', 'period' => '/^(quarterly|monthly)$/D',
            'intent' => '/^(explain_difference|explain_document|diagnose|procedure)$/D'] as $key => $pattern) {
            if (!isset($raw[$key])) continue;
            if (!is_string($raw[$key]) || !preg_match($pattern, $raw[$key])) throw $error;
            $out[$key] = $raw[$key];
        }
        return $out;
    }

    public static function resolve(?array $context, string $question, string $today): ?array
    {
        if ($context === null && preg_match('/\b(?:saldo\w*|úč(?:tu|et)|záloh\w*)\b/iu', $question)
            && preg_match('/\b(311|321|314|324|315|325)\b(?!\.\d)/u', $question, $m)
            && !preg_match('/^(jak |kde |co je )/iu', $question)) {
            $context = ['kind' => 'saldo', 'account' => $m[1]];
        }
        if ($context === null) return null;
        if (isset($context['ids']) && preg_match('/\b(první|druh[ýaéou]+|třetí|čtvrt[ýaéou]+|pát[ýaéou]+|poslední)\b/iu', $question, $m)) {
            $index = match (mb_substr(mb_strtolower($m[1]), 0, 3)) {
                'prv'=>0, 'dru'=>1, 'tře'=>2, 'čtv'=>3, 'pát'=>4, default=>count($context['ids']) - 1,
            };
            if (!isset($context['ids'][$index])) throw AccountingAssistantException::invalid('Taková položka ve výběru není.');
            $context['id'] = $context['ids'][$index];
            unset($context['ids']);
        }
        if ($context['kind'] === 'income_tax') {
            if (preg_match('/\b(?:rok|za)\s+(20\d\d)\b/u', $question, $m)) $context['year'] = (int) $m[1];
            return $context;
        }
        if (!in_array($context['kind'], ['saldo','general_ledger','trial_balance','monthly_check','vat','vat_control'], true)) return $context;
        $date = $context['as_of'] ?? $context['date_to'] ?? $today;
        $months = ['led(?:en|na|nu)', 'únor[au]?', 'břez(?:en|na|nu)', 'dub(?:en|na|nu)', 'květ(?:en|na|nu)',
            'červ(?:en|na|nu)', 'červen(?:ec|ce|ci)', 'srp(?:en|na|nu)', 'září', 'říj(?:en|na|nu)', 'listopad[au]?', 'prosin(?:ec|ce|ci)'];
        $count = preg_match_all('/\b(' . implode('|', $months) . ')\b(?:\s+(\d{4}))?/iu', $question, $matches, PREG_SET_ORDER);
        if ($context['kind'] === 'saldo' && preg_match('/\b(\d{4})-(\d\d)-(\d\d)\b/u', $question, $m)) {
            $context['as_of'] = $m[0];
            unset($context['period_id'], $context['month'], $context['year']);
        } elseif ($context['kind'] === 'saldo' && preg_match('/\b(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\b/u', $question, $m)) {
            $context['as_of'] = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            unset($context['period_id'], $context['month'], $context['year']);
        } elseif ($count === 1) {
            $m = $matches[0];
            foreach ($months as $i => $pattern) {
                if (preg_match('/^' . $pattern . '$/iu', $m[1])) {
                    $month = $i + 1;
                    break;
                }
            }
            $year = (int) ($m[2] ?? $context['year'] ?? substr($date, 0, 4));
            $first = sprintf('%04d-%02d-01', $year, $month);
            $last = (new \DateTimeImmutable($first))->format('Y-m-t');
            unset($context['period_id'], $context['as_of'], $context['date_from'], $context['date_to']);
            $context['year'] = $year;
            $context['month'] = $month;
            if ($context['kind'] === 'saldo') $context['as_of'] = $last;
            elseif (in_array($context['kind'], ['monthly_check', 'general_ledger', 'trial_balance'], true)) {
                $context['date_from'] = $first;
                $context['date_to'] = $last;
            }
        }
        return self::parse($context);
    }

    public static function sourceBound(?array $context): bool
    {
        return isset($context['id']) || isset($context['ids']) || in_array($context['kind'] ?? '', [
            'bank_transaction', 'invoice', 'purchase_invoice', 'journal_entry', 'vat', 'vat_control', 'income_tax',
            'cash', 'stock', 'monthly_check', 'closing', 'saldo',
        ], true);
    }
}
