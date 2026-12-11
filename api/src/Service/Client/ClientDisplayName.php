<?php

declare(strict_types=1);

namespace MyInvoice\Service\Client;

final class ClientDisplayName
{
    public static function resolve(array $data): string
    {
        $company = is_string($data['company_name'] ?? null) ? trim($data['company_name']) : '';
        if ($company !== '') {
            return $company;
        }
        $parts = [];
        foreach (['first_name', 'last_name'] as $key) {
            $value = is_scalar($data[$key] ?? null) ? trim((string) $data[$key]) : '';
            if ($value !== '') {
                $parts[] = $value;
            }
        }
        return implode(' ', $parts);
    }

    public static function fill(array $data): array
    {
        $company = is_string($data['company_name'] ?? null) ? trim($data['company_name']) : '';
        if ($company === '') {
            $name = self::resolve($data);
            if ($name !== '') {
                $data['company_name'] = $name;
            }
        }
        return $data;
    }
}
