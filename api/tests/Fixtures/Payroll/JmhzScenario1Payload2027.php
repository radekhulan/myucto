<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Fixtures\Payroll;

use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenario1NormalizedDocument;

final class JmhzScenario1Payload2027
{
    /**
     * Formulář bez příznaku za leden 2027 se všemi bloky, které verze 2027
     * mění: prohlášení s datem podpisu a slevou na studenta, samostatný
     * základ § 6 odst. 4, roční úhrny s úhrnem bonusů, výdělek OZP s daty
     * odvodů, adresa místa výkonu práce, riziková práce se směnami a § 18
     * v ELDP sekci (serializér ho přesune do `nemocenskePojisteni`).
     *
     * @return array<string,mixed>
     */
    public static function full(): array
    {
        return [
            'schema_reference' => JmhzScenario1NormalizedDocument::SCHEMA_REFERENCE,
            'scope' => [
                'period_start' => '2027-01-01',
                'period_end' => '2027-01-31',
                'scenario_set' => ['scenario_1'],
                'scenario_key' => 'scenario_1',
                'submission_kind' => 'regular',
                'office_id' => null,
            ],
            'header' => [
                'type' => 'R',
                'variable_symbol' => '1234567890',
                'year' => 2027,
                'month' => 1,
            ],
            'employer' => [
                'pvpoj' => ['values' => [
                    'pojistne' => [
                        'zakladZamestnavateleA' => 1_000,
                        'pojistneZamestnavateleA' => 248,
                        'pojistneZamestnavateleCelkem' => 248,
                        'pojistneZamestnance' => 71,
                        'pojistneCelkem' => 319,
                    ],
                    'pojistneUhrada' => 319,
                ]],
                'summary_totals' => ['advance_tax_after_credits' => 150, 'tax_bonus' => 0],
                'annual' => [
                    'ownership_form' => '1',
                    'ozp' => [],
                    'collective_agreement_types' => ['1'],
                ],
                'collective_agreement_types' => ['1'],
            ],
            'people' => [[
                'employee_id' => 11,
                'summary' => [
                    'income_total_czk' => 1_400,
                    'employer_contributions_czk' => ['10417' => 1_000, '10292' => 1_000],
                    'exempt_income_czk' => 1_000,
                    'net_income_czk' => 734,
                    'employee_health_czk' => 45,
                    'employer_health_czk' => 90,
                    'employee_social_czk' => 71,
                    'employer_social_czk' => 248,
                    'deductions_recorded' => false,
                    'taxpayer_declaration_signed' => true,
                    'taxpayer_declaration_signed_on' => '2026-12-15',
                    'tax_residence' => null,
                    'advance_tax_multi_month' => false,
                    'advance_tax_czk' => [
                        'base' => 1_000,
                        'computed' => 150,
                        'after_credits' => 0,
                        'bonus' => 0,
                        'taxable_income' => 1_000,
                    ],
                    'withholding_tax_czk' => ['base' => 400, 'tax' => 60],
                    'paragraph6_tax_czk' => ['base' => 400, 'withheld' => 60],
                    'tax_credits_czk' => [
                        'basic' => 150,
                        'disability_basic' => null,
                        'disability_extended' => null,
                        'ztp_p' => null,
                    ],
                    'student_credit' => ['amount_czk' => 335, 'doctoral' => false],
                    'child_credit' => null,
                    'annual' => [
                        'withholding' => ['paid_income_czk' => 400, 'withholding_tax_czk' => 60],
                        'monthly_bonus_total_czk' => 0,
                        'requested' => true,
                        'performed' => true,
                        'result' => [
                            'settlement_difference_czk' => 1_500,
                            'tax_difference_czk' => 1_000,
                            'bonus_difference_czk' => 500,
                            'spouse_credit_claimed' => false,
                            'child_credit_claimed' => false,
                        ],
                    ],
                    'ozp_wage' => [
                        'payment_date' => '2027-02-10',
                        'social_insurance_paid_on' => '2027-02-16',
                        'health_insurance_paid_on' => '2027-02-17',
                        'cash_paid' => false,
                        'employer_deductions_made' => true,
                        'employer_deductions_czk' => ['10352' => 500],
                    ],
                ],
                'employments' => [[
                    'employment_id' => 101,
                    'social_base' => [
                        'assessment_base_czk' => 1_000,
                        'reported_income_czk' => 1_000,
                        'paragraph5_letter' => 'a',
                    ],
                    'social_contributions' => null,
                    'part_time_discount' => null,
                    'primary' => true,
                    'taxable_income_czk' => 1_000,
                    'paragraph6_income_czk' => 0,
                    'reports_social_contributions' => true,
                    'employee_social_discount' => null,
                    'identity' => [
                        'person_external_identifier' => '1000000001',
                        'employment_external_identifier' => '2000000000000000000001',
                    ],
                    'selector' => [
                        'scenario_key' => 'scenario_1',
                        'activity_code' => '1',
                        'relationship_detail_code' => '1',
                    ],
                    'term' => [
                        'work_place' => 'Brno',
                        'jmhz_workplace_municipality_code' => '582786',
                        'jmhz_workplace_country_code' => 'CZ',
                        'jmhz_workplace_address_point_code' => '21000001',
                        'jmhz_workplace_street' => 'Náměstí Svobody',
                        'jmhz_workplace_house_number' => '120',
                        'jmhz_workplace_orientation_number' => '7a',
                        'jmhz_workplace_postal_code' => '60200',
                        'jmhz_apz_contribution_status' => 'no',
                        'jmhz_functional_benefits_status' => 'no',
                        'jmhz_temporary_assignment_status' => 'no',
                    ],
                    'risk_work' => [
                        'categorization_codes' => ['1'],
                        'categories' => [['code' => '1', 'worked_millihours' => 184_000, 'shift_count' => 23]],
                    ],
                    'jmhz_default_interpretations' => null,
                    'work_month' => ['jmhz_work_summary' => ['values' => [
                        'standard_fund_millihours' => 184_000,
                        'agreed_fund_millihours' => 184_000,
                        'weekly_work_centihours' => 4_000,
                        'evidence_days' => 31,
                        'worked_millihours' => 184_000,
                        'overtime_millihours' => 8_000,
                        'unworked_total_millihours' => null,
                        'employee_obstacle_paid_millihours' => null,
                        'employer_obstacle_millihours' => null,
                    ]]],
                    'eldp' => [
                        'insurance_interval' => [
                            'insurance_from' => '2027-01-01',
                            'insurance_to' => '2027-01-31',
                        ],
                        'eldp_sections' => [[
                            'ordinal' => 1,
                            'code' => '1++',
                            'valid_from' => '2027-01-01',
                            'valid_to' => '2027-01-31',
                            'insurance_days' => 31,
                            'assessment_base_czk' => 1_000,
                            'excluded_days_total' => 0,
                            'excluded_days' => [
                                'docasNeschopnost' => 0,
                                'penezitaPomocMaterstvi' => 0,
                                'osetrovaniClenaRodiny' => 0,
                                'otcovska' => 0,
                                'vyloucenePar16' => 0,
                            ],
                            'section18_days_total' => 3,
                            'section18_days' => [
                                'omluvenaNepritomnost' => 3,
                                'pracovniNeschopnost' => 0,
                                'vyplaceniDavek' => 0,
                            ],
                            'deducted_days' => null,
                        ]],
                    ],
                    'average_hourly' => ['minor_units' => 27_550, 'scale' => 2],
                    'earnings_by_attribute_czk' => [
                        '10328' => 1_000,
                        '10329' => 1_000,
                        '10330' => 0,
                        '10331' => 0,
                    ],
                ]],
            ]],
        ];
    }
}
