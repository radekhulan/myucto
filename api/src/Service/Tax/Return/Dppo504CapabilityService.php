<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Http\IsoDate;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;

final class Dppo504CapabilityService
{
    public const COMPUTE = 'compute';
    public const FINALIZE = 'finalize';
    public const EXPORT_XML = 'export_xml';
    public const SUBMIT = 'submit';

    private const FORMS = [
        'dppdp9' => [
            'form_version' => '05.01.01', 'form_date' => '2025-10-21',
            'xsd_sha256' => '8b9a8c879cfd013bbce2f1872d40a625285a4fb0dae4bda553e6aa2d257f5fbf',
            'official_source' => 'https://adisspr.mfcr.cz/dpr/adis/idpr_pub/epo2_info/popis_struktury_detail.faces?zkratka=DPPDP9',
        ],
        'dppd10' => [
            'form_version' => '01.01.01', 'form_date' => '2026-09-23',
            'xsd_sha256' => '3089ca12dbadd2adac8230b80d130e722b8d3b4363242818d89536e4076e5020',
            'official_source' => 'https://mojedane.gov.cz/dpr/adis/idpr_pub/epo2_info/popis_struktury_detail.faces?zkratka=DPPD10',
        ],
    ];

    /**
     * $calculationAccepted = firma výslovně akceptovala výpočet pro aktuální verzi pravidel
     * a formuláře (NonprofitDppoAcceptanceService). Bez ní zůstává dostupný jen výpočet.
     */
    public function capabilities(string $startsOn, string $endsOn, string $returnType = 'A', bool $calculationAccepted = false): array
    {
        $formCode = EpoFormPeriods::dppoFormCode($startsOn, $returnType, $endsOn);
        $manifest = $formCode === null ? null : $this->manifest($formCode);
        $result = ['manifest' => $manifest];
        foreach ([self::COMPUTE, self::FINALIZE, self::EXPORT_XML, self::SUBMIT] as $operation) {
            $result[$operation] = $this->capability($operation, $startsOn, $endsOn, $manifest, $calculationAccepted);
        }
        return $result;
    }

    public function assert(string $operation, string $startsOn, string $endsOn, string $returnType = 'A', bool $calculationAccepted = false): array
    {
        $capability = $this->capabilities($startsOn, $endsOn, $returnType, $calculationAccepted)[$operation]
            ?? throw new \InvalidArgumentException('Unknown DPPO 504 capability.');
        if (!$capability['allowed']) {
            throw new TaxReturnException($capability['code'], $capability['message'], 422);
        }
        return $capability;
    }

    public function manifest(string $formCode = 'dppdp9'): array
    {
        $metadata = self::FORMS[$formCode] ?? throw new \InvalidArgumentException('Unknown DPPO 504 form.');
        $path = dirname(__DIR__, 4) . '/xsd/' . $formCode . '_epo2.xsd';
        $actual = is_file($path) ? hash_file('sha256', $path) : false;
        return ['form_code' => $formCode] + $metadata + [
            'xsd_verified' => is_string($actual) && hash_equals($metadata['xsd_sha256'], $actual),
        ];
    }

    public function assertManifest(array $manifest, bool $requireVerifiedSchema): void
    {
        $formCode = $manifest['form_code'] ?? null;
        if (!is_string($formCode) || !isset(self::FORMS[$formCode])) {
            throw new TaxReturnException('nonprofit_dppo_form_manifest_invalid', 'Zmrazený důkaz DPPO 504 neobsahuje podporovanou strukturu formuláře.', 409);
        }
        $expected = self::FORMS[$formCode];
        foreach ($expected as $key => $value) {
            if (($manifest[$key] ?? null) !== $value) {
                throw new TaxReturnException('nonprofit_dppo_form_manifest_invalid', 'Zmrazený důkaz DPPO 504 neodpovídá připnuté oficiální verzi formuláře.', 409);
            }
        }
        if (!is_bool($manifest['xsd_verified'] ?? null) || ($requireVerifiedSchema && (!$manifest['xsd_verified'] || !$this->manifest($formCode)['xsd_verified']))) {
            throw new TaxReturnException('nonprofit_dppo_form_manifest_invalid', 'Zmrazený důkaz DPPO 504 nemá ověřený otisk oficiálního schématu.', 409);
        }
    }

    private function capability(string $operation, string $startsOn, string $endsOn, ?array $manifest, bool $calculationAccepted): array
    {
        if (!IsoDate::isValid($startsOn) || !IsoDate::isValid($endsOn) || $startsOn > $endsOn) {
            return $this->blocked('nonprofit_dppo_period_required', 'DPPO 504 vyžaduje platný skutečný interval účetního období.');
        }
        if ($startsOn < NonprofitTaxRules::AUTOMATIC_FROM || $endsOn > NonprofitTaxRules::AUTOMATIC_TO) {
            return $this->blocked('nonprofit_dppo_ruleset_not_supported', 'Nativní výpočet DPPO 504 je ověřen pouze pro období celé uvnitř právního rulesetu 2024 až 2026.');
        }
        if ($operation === self::COMPUTE) {
            return $this->allowed();
        }
        if ($manifest === null) {
            return $this->blocked('nonprofit_dppo_form_period_not_supported', EpoFormPeriods::dppoUnsupportedWarning($startsOn));
        }
        $formLabel = strtoupper($manifest['form_code']);
        if (!$manifest['xsd_verified']) {
            return $this->blocked('nonprofit_dppo_form_schema_unverified', 'Připnuté oficiální schéma ' . $formLabel . ' neodpovídá ověřenému otisku.');
        }
        if (!$calculationAccepted) {
            return $this->blocked('nonprofit_dppo_calculation_not_accepted', 'Správce firmy musí akceptovat výpočet DPPO 504 pro formulář ' . $formLabel . ' před finalizací, exportem XML nebo podáním.');
        }
        return $this->allowed();
    }

    private function allowed(): array
    {
        return ['allowed' => true, 'code' => null, 'message' => null];
    }

    private function blocked(string $code, string $message): array
    {
        return ['allowed' => false, 'code' => $code, 'message' => $message];
    }
}
