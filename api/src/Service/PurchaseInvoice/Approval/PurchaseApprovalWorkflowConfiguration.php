<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

use MyInvoice\Http\IsoDate;

final class PurchaseApprovalWorkflowConfiguration
{
    public const INVOICE_DOCUMENT_KINDS = ['invoice', 'receipt', 'credit_note', 'advance', 'tax_document'];
    public const DOCUMENT_KINDS = [...self::INVOICE_DOCUMENT_KINDS, 'order', 'contract'];
    public const OPTIONS = ['managed', 'hold_payment', 'accountant_review', 'exclude_self'];

    public static function options(array $configuration): array
    {
        $managed = ($configuration['managed'] ?? false) === true;
        return [
            'managed' => $managed,
            'hold_payment' => $managed && ($configuration['hold_payment'] ?? false) === true,
            'accountant_review' => $managed && ($configuration['accountant_review'] ?? false) === true,
            'exclude_self' => $managed && ($configuration['exclude_self'] ?? true) === true,
        ];
    }

    /**
     * @param array<int,array{id:int,name:string}> $users
     * @param array<int,array{id:int,code:string,name:string,type_name:string}> $dimensions
     */
    public static function validate(array $body, array $users, array $dimensions, array $types = [], array $vendors = []): array
    {
        $enabled = $body['enabled'] ?? null;
        $revision = $body['revision'] ?? null;
        if (!is_bool($enabled)) self::invalid('enabled', 'Zapnutí schvalovacích cest musí být ano nebo ne.');
        if (!is_int($revision) || $revision < 0 || $revision >= 4_294_967_295) {
            self::invalid('revision', 'Chybí verze nastavení schvalování.');
        }
        $options = [];
        foreach (self::OPTIONS as $key) {
            $options[$key] = self::boolean($body, $key, $key === 'exclude_self');
        }
        $creditNoteAmount = $body['credit_note_amount'] ?? 'signed';
        if (!in_array($creditNoteAmount, ['signed', 'absolute'], true)) {
            self::invalid('credit_note_amount', 'Vyberte způsob porovnání částky dobropisu.');
        }

        $groups = [];
        foreach (self::list($body['groups'] ?? null, 'groups', 0, 40) as $index => $group) {
            $prefix = 'groups.' . $index;
            $id = self::id($group['id'] ?? null, "$prefix.id");
            if (isset($groups[$id])) self::invalid("$prefix.id", 'Identifikátor skupiny musí být jedinečný.');
            $memberIds = [];
            foreach (self::list($group['user_ids'] ?? null, "$prefix.user_ids", 1, 40) as $value) {
                $member = self::userId($users, $value, "$prefix.user_ids");
                $memberIds[$member] = $member;
            }
            $groups[$id] = [
                'id' => $id,
                'name' => self::name($group['name'] ?? null, "$prefix.name"),
                'user_ids' => array_values($memberIds),
            ];
        }

        $rules = [];
        foreach (self::list($body['rules'] ?? null, 'rules', $enabled && !$options['managed'] ? 1 : 0, 80) as $index => $rule) {
            $prefix = 'rules.' . $index;
            $id = self::id($rule['id'] ?? null, "$prefix.id");
            if (isset($rules[$id])) self::invalid("$prefix.id", 'Identifikátor pravidla musí být jedinečný.');
            $dimensionId = $rule['dimension_value_id'] ?? null;
            if ($dimensionId !== null) {
                $dimensionId = self::id($dimensionId, "$prefix.dimension_value_id");
                if (!isset($dimensions[$dimensionId])) {
                    self::invalid("$prefix.dimension_value_id", 'Vybraná dimenze není pro firmu dostupná.');
                }
            }
            $typeId = $rule['dimension_type_id'] ?? null;
            if ($typeId !== null) {
                $typeId = self::id($typeId, "$prefix.dimension_type_id");
                if ($dimensionId !== null || !isset($types[$typeId])) {
                    self::invalid("$prefix.dimension_type_id", 'Vyberte dostupný typ nebo konkrétní hodnotu dimenze.');
                }
            }
            $vendorId = $rule['vendor_id'] ?? null;
            if ($vendorId !== null) {
                $vendorId = self::id($vendorId, "$prefix.vendor_id");
                if (!isset($vendors[$vendorId])) self::invalid("$prefix.vendor_id", 'Vybraný dodavatel není pro firmu dostupný.');
            }
            $kind = $rule['document_kind'] ?? null;
            if ($kind !== null && !in_array($kind, self::DOCUMENT_KINDS, true)) {
                self::invalid("$prefix.document_kind", 'Vyberte platný druh dokladu.');
            }

            $steps = [];
            foreach (self::list($rule['steps'] ?? null, "$prefix.steps", 1, 12) as $stepIndex => $step) {
                $steps[] = self::step($step, "$prefix.steps.$stepIndex", $dimensionId !== null || $typeId !== null, $groups, $users);
            }
            $rules[$id] = [
                'id' => $id,
                'name' => self::name($rule['name'] ?? null, "$prefix.name"),
                'dimension_value_id' => $dimensionId,
                'dimension_type_id' => $typeId,
                'vendor_id' => $vendorId,
                'additional' => self::boolean(is_array($rule) ? $rule : [], 'additional', false, "$prefix.additional"),
                'document_kind' => $kind,
                'min_amount_czk' => self::amount($rule['min_amount_czk'] ?? null, "$prefix.min_amount_czk"),
                'steps' => $steps,
            ];
        }

        $fallback = [];
        foreach (self::list($body['fallback_steps'] ?? [], 'fallback_steps', $options['managed'] ? 1 : 0, 12) as $index => $step) {
            $fallback[] = self::step($step, "fallback_steps.$index", false, $groups, $users);
        }
        $delegations = self::delegations($body['delegations'] ?? null, $users);
        return [
            'enabled' => $enabled, 'revision' => $revision,
            'rules' => array_values($rules), 'groups' => array_values($groups), 'delegations' => $delegations,
            'fallback_steps' => $fallback, 'credit_note_amount' => $creditNoteAmount,
            'batch_limit_czk' => self::amount($body['batch_limit_czk'] ?? null, 'batch_limit_czk'),
            'procurement_review' => self::boolean($body, 'procurement_review', false),
            'procurement_budget_czk' => self::amount($body['procurement_budget_czk'] ?? null, 'procurement_budget_czk'),
            'procurement_qty_tolerance' => self::percent($body, 'procurement_qty_tolerance'),
            'procurement_price_tolerance' => self::percent($body, 'procurement_price_tolerance'),
        ] + $options;
    }

    public static function simulationModel(array $model, array $dimensions, array $vendors): array
    {
        $kind = $model['document_kind'] ?? null;
        if (!in_array($kind, self::DOCUMENT_KINDS, true)) self::invalid('model.document_kind', 'Vyberte platný druh dokladu.');
        $currency = $model['currency'] ?? null;
        if (!is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            self::invalid('model.currency', 'Zadejte třímístný kód měny.');
        }
        $rate = $model['exchange_rate'] ?? null;
        if ($rate !== null && ((!is_int($rate) && !is_float($rate)) || !is_finite((float) $rate) || $rate <= 0 || $rate >= 1_000_000)) {
            self::invalid('model.exchange_rate', 'Zadejte platný kladný směnný kurz.');
        }
        $vendorId = $model['vendor_id'] ?? null;
        if ($vendorId !== null && !isset($vendors[self::id($vendorId, 'model.vendor_id')])) {
            self::invalid('model.vendor_id', 'Vybraný dodavatel není pro firmu dostupný.');
        }
        $submitter = isset($model['submitted_by']) ? self::id($model['submitted_by'], 'model.submitted_by') : null;
        $total = self::simulationAmount($model['total_without_vat'] ?? null, 'model.total_without_vat');
        $values = [];
        $amounts = [];
        $scopes = [];
        foreach (self::list($model['dimensions'] ?? [], 'model.dimensions', 0, 100) as $i => $dimension) {
            $id = self::id($dimension['value_id'] ?? null, "model.dimensions.$i.value_id");
            if (!isset($dimensions[$id]) || isset($values[$id])) {
                self::invalid("model.dimensions.$i.value_id", 'Vyberte dostupnou hodnotu dimenze bez duplicit.');
            }
            $value = $dimensions[$id];
            $amount = self::simulationAmount($dimension['amount'] ?? null, "model.dimensions.$i.amount");
            $values[$id] = $value + [
                'active' => true, 'approver_user_id' => $value['owner_user_id'], 'approver_name' => null, 'approver_email' => null,
            ];
            $amounts[$value['type_id']][$id] = $amount;
            $scopes[$id] = [[$id, $amount]];
        }
        return [
            'invoice' => ['document_kind' => $kind, 'vendor_id' => $vendorId,
                'total_without_vat' => $total, 'currency' => $currency, 'created_by' => $submitter],
            'items' => [], 'amounts' => $amounts, 'values' => $values, 'scopes' => $scopes,
            'rate' => $currency === 'CZK' || $rate === null ? 1.0 : (float) $rate,
            'rate_known' => $currency === 'CZK' || $rate !== null,
        ];
    }

    private static function simulationAmount(mixed $value, string $field): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)
            || abs($value) > 9_999_999_999.99 || round((float) $value, 2) !== (float) $value) {
            self::invalid($field, 'Zadejte částku na dvě desetinná místa.');
        }
        return (float) $value;
    }

    private static function step(mixed $raw, string $prefix, bool $hasDimension, array $groups, array $users): array
    {
        $step = is_array($raw) ? $raw : [];
        $mode = $step['mode'] ?? null;
        if (!in_array($mode, ['any', 'all'], true)) {
            self::invalid("$prefix.mode", 'Určete, zda je potřeba jeden souhlas nebo souhlas všech.');
        }
        $approvers = [];
        foreach (self::list($step['approvers'] ?? null, "$prefix.approvers", 1, 40) as $index => $approver) {
            $field = "$prefix.approvers.$index";
            $kind = $approver['kind'] ?? null;
            $value = $approver['id'] ?? null;
            $id = match ($kind) {
                'dimension_owner' => $hasDimension && $value === null ? null
                    : self::invalid($field, 'Odpovědná osoba dimenze je dostupná jen v pravidle konkrétní dimenze.'),
                'user' => self::userId($users, $value, $field),
                'group' => self::id($value, $field),
                default => self::invalid($field, 'Vyberte osobu, skupinu nebo odpovědnou osobu dimenze.'),
            };
            if ($kind === 'group' && !isset($groups[$id])) self::invalid($field, 'Vybraná skupina neexistuje.');
            $approvers[$kind . ':' . $id] = $id === null ? ['kind' => $kind] : ['kind' => $kind, 'id' => $id];
        }

        return ['name' => self::name($step['name'] ?? null, "$prefix.name"), 'mode' => $mode, 'approvers' => array_values($approvers)];
    }

    private static function boolean(array $input, string $key, bool $default, ?string $field = null): bool
    {
        $value = array_key_exists($key, $input) ? $input[$key] : $default;
        if (!is_bool($value)) self::invalid($field ?? $key, 'Očekává se ano nebo ne.');
        return $value;
    }

    private static function percent(array $input, string $key): float
    {
        $percent = self::amount($input[$key] ?? null, $key) ?? 0.0;
        if ($percent > 100) self::invalid($key, 'Tolerance musí být mezi 0 a 100 %.');
        return $percent;
    }

    private static function delegations(mixed $raw, array $users): array
    {
        $delegations = [];
        $byUser = [];
        foreach (self::list($raw, 'delegations', 0, 100) as $index => $delegation) {
            $prefix = 'delegations.' . $index;
            $userId = self::userId($users, $delegation['user_id'] ?? null, "$prefix.user_id");
            $delegateId = self::userId($users, $delegation['delegate_user_id'] ?? null, "$prefix.delegate_user_id");
            if ($userId === $delegateId) self::invalid("$prefix.delegate_user_id", 'Uživatel se nemůže zastupovat sám.');
            $from = self::date($delegation['from'] ?? null, "$prefix.from");
            $to = self::date($delegation['to'] ?? null, "$prefix.to");
            if ($from > $to) self::invalid("$prefix.to", 'Zastupování nesmí končit před začátkem.');
            foreach ($byUser[$userId] ?? [] as $interval) {
                if ($from <= $interval['to'] && $to >= $interval['from']) {
                    self::invalid("$prefix.from", 'Zastupování téže osoby se v datech překrývá.');
                }
            }
            $byUser[$userId][] = ['from' => $from, 'to' => $to];
            $delegations[] = ['user_id' => $userId, 'delegate_user_id' => $delegateId, 'from' => $from, 'to' => $to];
        }
        return $delegations;
    }

    private static function list(mixed $value, string $field, int $min, int $max): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) < $min || count($value) > $max) {
            self::invalid($field, "Seznam musí mít $min až $max položek.");
        }
        return $value;
    }

    private static function id(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 1 || $value > 9_007_199_254_740_991) {
            self::invalid($field, 'Vyberte platný záznam.');
        }
        return $value;
    }

    private static function userId(array $users, mixed $value, string $field): int
    {
        $id = self::id($value, $field);
        if (!isset($users[$id])) self::invalid($field, 'Uživatel nemá právo schvalovat doklady této firmy.');
        return $id;
    }

    private static function date(mixed $value, string $field): string
    {
        if (!is_string($value) || !IsoDate::isValid($value)) self::invalid($field, 'Zadejte platné datum.');
        return $value;
    }

    private static function name(mixed $value, string $field): string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 120) {
            self::invalid($field, 'Zadejte název o délce 1 až 120 znaků.');
        }
        return $name;
    }

    private static function amount(mixed $value, string $field): ?float
    {
        if ($value === null) return null;
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)
            || $value < 0 || $value > 999_999_999_999.99 || round((float) $value, 2) !== (float) $value) {
            self::invalid($field, 'Limit musí být platná nezáporná částka v Kč na dvě desetinná místa.');
        }
        return (float) $value;
    }

    private static function invalid(string $field, string $message): never
    {
        throw new PurchaseApprovalException('invalid_workflow_settings', $message, details: ['field' => $field]);
    }
}
