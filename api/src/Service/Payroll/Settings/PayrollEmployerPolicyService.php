<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Settings;

use MyInvoice\Repository\Payroll\PayrollEmployerPolicyRepository;
use MyInvoice\Repository\Payroll\PayrollComponentRepository;
use MyInvoice\Service\Payroll\Time\Surcharge\PayrollSurchargeKind;

final class PayrollEmployerPolicyService
{
    private const ENUMS = [
        'payday_business_day_rule' => [
            'none',
            'previous_business_day',
            'next_business_day',
        ],
        'balance_rounding_mode' => [
            'exact_minor_units',
            'nearest_crown',
            'up_to_crown',
        ],
        'home_office_policy' => [
            'not_used',
            'manual_review',
            'configured',
        ],
        'travel_expense_policy' => [
            'not_used',
            'manual_review',
            'configured',
        ],
        'delivery_channel' => [
            'disabled',
            'employee_portal',
            'smime_email',
            'manual_handover',
        ],
        'source_kind' => [
            'manual',
            'import',
            'migration',
            'system',
        ],
    ];

    /**
     * Neutrální výchozí hodnoty pro pole, u kterých „nevyplněno" znamená
     * „nepoužíváme". Zakládaná politika je tak úplná i z volání, které pošle
     * jen výplatní termín — chybějící přepínač nesmí být hádanka, když
     * existuje bezpečná nula.
     *
     * `balance_rounding_mode` tady schválně NENÍ: zaokrouhlení je peněžní
     * rozhodnutí zaměstnavatele a aplikace ho za něj vybírat nebude.
     */
    /** Kanál, který výčet zná, ale odesílání ho neumí. */
    public const UNIMPLEMENTED_DELIVERY_CHANNEL = 'smime_email';

    private const ENUM_DEFAULTS = [
        'payday_business_day_rule' => 'none',
        'home_office_policy' => 'not_used',
        'travel_expense_policy' => 'not_used',
        'delivery_channel' => 'disabled',
        'source_kind' => 'manual',
    ];

    public function __construct(
        private readonly PayrollEmployerPolicyRepository $repository,
        private readonly ?PayrollComponentRepository $components = null,
    ) {}

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function save(
        int $supplierId,
        ?int $id,
        array $input,
        int $expectedVersion,
        ?int $actorUserId,
    ): array {
        if ($supplierId <= 0) {
            throw new \InvalidArgumentException('Firma musí být určena.');
        }
        if ($expectedVersion < 0) {
            throw new \InvalidArgumentException('row_version nesmí být záporné.');
        }
        $data = $this->normalize($input);
        if ($data['pay_monthly_holiday_at_average'] ?? false) {
            $this->components?->ensureDefaults($supplierId);
        }

        if ($id === null) {
            if ($expectedVersion !== 0) {
                throw new \InvalidArgumentException(
                    'Nová politika musí mít row_version 0.',
                );
            }

            return $this->repository->create(
                $supplierId,
                $data,
                $actorUserId,
            );
        }
        if ($id <= 0 || $expectedVersion <= 0) {
            throw new \InvalidArgumentException(
                'Upravovaná politika musí mít platné ID a row_version.',
            );
        }

        return $this->repository->update(
            $supplierId,
            $id,
            $data,
            $expectedVersion,
            $actorUserId,
        ) ?? throw new \RuntimeException(
            'Zaměstnavatelská politika nebyla nalezena.',
        );
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function normalize(array $input): array
    {
        $validFrom = $this->date($input['valid_from'] ?? null, 'valid_from');
        $validTo = $this->nullableDate(
            $input['valid_to'] ?? null,
            'valid_to',
        );
        if ($validTo !== null && $validTo < $validFrom) {
            throw new \InvalidArgumentException(
                'Konec platnosti nesmí předcházet začátku.',
            );
        }
        $paydayDay = $this->integer($input, 'payday_day', 1, 31);
        $paydayMonthOffset = $this->integer(
            $input,
            'payday_month_offset',
            0,
            1,
        );

        $result = [
            'valid_from' => $validFrom,
            'valid_to' => $validTo,
            'payday_day' => $paydayDay,
            'payday_month_offset' => $paydayMonthOffset,
            'leave_entitlement_weeks' => $this->integer(
                $input + ['leave_entitlement_weeks' => 4],
                'leave_entitlement_weeks',
                4,
                12,
            ),
        ];
        if (array_key_exists('pay_monthly_holiday_at_average', $input)) {
            if (!is_bool($input['pay_monthly_holiday_at_average'])) {
                throw new \InvalidArgumentException('Způsob náhrady mzdy za svátek nemá platnou hodnotu.');
            }
            $result['pay_monthly_holiday_at_average'] = $input['pay_monthly_holiday_at_average'];
        }
        foreach (self::ENUMS as $field => $allowed) {
            $rawValue = $input[$field] ?? null;
            if (($rawValue === null || $rawValue === '')
                && array_key_exists($field, self::ENUM_DEFAULTS)) {
                $result[$field] = self::ENUM_DEFAULTS[$field];
                continue;
            }
            if (!is_string($rawValue)) {
                throw new \InvalidArgumentException(
                    "Vyplňte pole {$field}. Přípustné hodnoty: "
                    . implode(', ', $allowed) . '.',
                );
            }
            $value = trim($rawValue);
            if (!in_array($value, $allowed, true)) {
                // Hláška musí vypsat, co JDE poslat — jinak je jediná cesta
                // dál hádání, a to je přesně to, co uživatele zastavuje.
                throw new \InvalidArgumentException(
                    "Pole {$field} nemá podporovanou hodnotu „{$value}“. Přípustné hodnoty: "
                    . implode(', ', $allowed) . '.',
                );
            }
            $result[$field] = $value;
        }
        /*
         * Z politiky zbyl jediný přepínač automatiky, `automatic_posting_enabled`
         * — jako jediný má konzumenta (automatické zaúčtování schválené revize).
         * `four_eyes_required` bylo uzavřeným rozhodnutím trvale vypnuté a
         * `automatic_calculation_enabled` ani `automatic_payments_enabled`
         * nikdo nečetl, takže obrazovka nabízela tři přepínače, z nichž dva
         * nic nedělaly a jeden nešel zapnout. Vstup je snáší mlčky (starší
         * klienti je ještě posílají), ale neukládají se.
         */
        if (!is_bool($input['automatic_posting_enabled'] ?? null)) {
            throw new \InvalidArgumentException(
                'Pole automatic_posting_enabled musí být boolean.',
            );
        }
        $result['automatic_posting_enabled'] = $input['automatic_posting_enabled'];

        /*
         * Datum ověření doručovacího kanálu je NEPOVINNÉ.
         *
         * Vyžadovalo se k uložení politiky, jenže tím jediné, čeho se dosáhlo,
         * bylo, že se s vybraným kanálem neuložil ani výplatní den nebo
         * zaokrouhlení — a povinnost to není ničí, jen naše. Pojistka proti
         * odeslání výplatnice nepotvrzeným kanálem sedí jinde a drží
         * nezávisle: {@see PayrollSecureDeliveryPolicy::assertEmployerReady()}
         * bez `delivery_verified_on` neodešle nic, ani z fronty. Stejně tak
         * {@see PayrollSetupCheckService} hlásí kanál jako neověřený.
         *
         * Zůstává jen souhlasnost obou polí: vypnutý kanál nesmí nést datum
         * ověření, protože takový záznam neříká nic, co by se dalo přečíst.
         */
        $deliveryVerifiedOn = $this->nullableDate(
            $input['delivery_verified_on'] ?? null,
            'delivery_verified_on',
        );
        if ($result['delivery_channel'] === 'disabled' && $deliveryVerifiedOn !== null) {
            throw new \InvalidArgumentException(
                'Vypnutý kanál doručení nesmí nést datum ověření.',
            );
        }
        $result['delivery_verified_on'] = $deliveryVerifiedOn;

        /*
         * Šifrovaný e-mail (S/MIME) je ve výčtu kanálu jen kvůli dřív uloženým
         * politikám — odesílání ho neumí a
         * {@see \MyInvoice\Service\Payroll\Document\Delivery\PayrollSecureDeliveryPolicy}
         * každý dokument s ním odmítne. Uložit ho znovu by znamenalo tvrdit
         * zaměstnancům doručení, které se nikdy nestane.
         */
        if ($result['delivery_channel'] === self::UNIMPLEMENTED_DELIVERY_CHANNEL) {
            throw new \InvalidArgumentException(
                'Šifrovaný e-mail (S/MIME) zatím mzdové dokumenty neodesílá. '
                . 'Zvolte portál zaměstnance (zabezpečený odkaz), nebo ruční předání se záznamem.',
            );
        }

        /*
         * Výchozí sazby příplatků § 114 až § 118 (migrace 1846).
         *
         * Nepovinné: prázdné pole znamená „firma výchozí sazbu nemá" a použije
         * se zákonné minimum. Meze i vzájemné vyloučení procenta a pevné částky
         * jsou tytéž jako u sjednání na vztahu — dvojí pravidla pro tentýž údaj
         * by se dřív nebo později rozešla.
         */
        foreach (PayrollSurchargeKind::all() as $kind) {
            $rateField = "{$kind->value}_rate_bp";
            $fixedField = "{$kind->value}_fixed_hourly_minor";
            $rate = $this->nullableBounded($input, $rateField, 50_000);
            $fixed = $this->nullableBounded($input, $fixedField, 100_000);
            if ($rate !== null && $fixed !== null) {
                throw new \InvalidArgumentException(sprintf(
                    'Příplatek %s lze nastavit buď procentem, nebo pevnou částkou na hodinu, '
                    . 'ne obojím zároveň.',
                    $kind->section(),
                ));
            }
            $result[$rateField] = $rate;
            $result[$fixedField] = $fixed;
        }

        $rawSourceReference = $input['source_reference'] ?? null;
        if ($rawSourceReference !== null && !is_string($rawSourceReference)) {
            throw new \InvalidArgumentException(
                'Reference zdroje politiky musí být text.',
            );
        }
        $sourceReference = trim($rawSourceReference ?? '');
        if (mb_strlen($sourceReference) > 255) {
            throw new \InvalidArgumentException(
                'Reference zdroje politiky je příliš dlouhá.',
            );
        }
        $result['source_reference'] = $sourceReference === ''
            ? null
            : $sourceReference;

        return $result;
    }

    /**
     * Nepovinné kladné celé číslo se stropem, nebo `null`.
     *
     * Nula se odmítá schválně: „sjednáno nula procent" není totéž co
     * „nesjednáno" a u příplatku by to znamenalo vyplatit nic tam, kde zákon
     * přiznává minimum.
     *
     * @param array<string,mixed> $input
     */
    private function nullableBounded(array $input, string $field, int $maximum): ?int
    {
        $value = $input[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_int($value) || $value < 1 || $value > $maximum) {
            throw new \InvalidArgumentException(
                "Pole {$field} musí být celé číslo od 1 do {$maximum}, nebo prázdné.",
            );
        }

        return $value;
    }

    /** @param array<string,mixed> $input */
    private function integer(
        array $input,
        string $field,
        int $min,
        int $max,
    ): int {
        $value = $input[$field] ?? null;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException(
                "Pole {$field} musí být celé číslo od {$min} do {$max}.",
            );
        }

        return $value;
    }

    private function nullableDate(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->date($value, $field);
    }

    private function date(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException(
                "Pole {$field} musí být datum YYYY-MM-DD.",
            );
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false
            || ($errors !== false
                && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value
        ) {
            throw new \InvalidArgumentException(
                "Pole {$field} musí být datum YYYY-MM-DD.",
            );
        }

        return $value;
    }
}
