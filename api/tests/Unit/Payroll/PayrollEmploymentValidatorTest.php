<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll;

use MyInvoice\Service\Payroll\CzIscoCodebook;
use MyInvoice\Service\Payroll\PayrollEmploymentValidator;
use MyInvoice\Service\Payroll\PayrollEmploymentJmhzEvidenceCatalog;
use MyInvoice\Service\Payroll\PayrollEmploymentTermsBody;
use MyInvoice\Service\Payroll\PayrollFieldValidationException;
use MyInvoice\Service\Payroll\Import\Registration\RegistrationImportWriter;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecPackageCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzExternalCodebookCatalog;
use PHPUnit\Framework\TestCase;

final class PayrollEmploymentValidatorTest extends TestCase
{
    public function testHourlyTermsRequireRateBasisAndSupportedRelationship(): void
    {
        $input = $this->terms();
        $input['remuneration_type'] = 'hourly';
        $input['hourly_rate_minor'] = 18750;
        $input['remuneration_basis_kind'] = 'wage_statement';
        $input['remuneration_basis'] = '  Mzdový výměr 1  ';
        $result = $this->validator()->terms($input, relationType: 'employment');
        self::assertSame('hourly', $result['remuneration_type']);
        self::assertSame(18750, $result['hourly_rate_minor']);
        self::assertSame('Mzdový výměr 1', $result['remuneration_basis']);
        self::assertNull($result['monthly_gross_minor']);

        $input['activity_code'] = null;
        $input['jmhz_relationship_detail_code'] = null;
        foreach (['dpp', 'dpc', 'small_scale_employment'] as $type) {
            self::assertSame('hourly', $this->validator()->terms($input, relationType: $type)['remuneration_type']);
        }
    }

    /** Překlep v roce (2016 místo 2026) se zachytí u pole, ne uloží. */
    public function testActualStartMustNotPrecedeOrigin(): void
    {
        self::assertSame('2026-01-05', $this->validator()->terms(['actual_start_on' => '2026-01-05'] + $this->terms())['actual_start_on']);
        try {
            $this->validator()->terms(['actual_start_on' => '2016-01-05'] + $this->terms());
            self::fail('Skutečný nástup před vznikem vztahu musí neprojít.');
        } catch (PayrollFieldValidationException $e) {
            self::assertSame('actual_start_on', $e->field);
        }
        $correction = $this->validator()->actualStartCorrection(['row_version' => 3, 'actual_start_on' => '2026-02-01', 'note' => ' Překlep ']);
        self::assertSame(['row_version' => 3, 'actual_start_on' => '2026-02-01', 'note' => 'Překlep'], $correction);
    }

    public function testHourlyValidationRejectsInvalidCombinations(): void
    {
        $valid = $this->terms() + ['remuneration_type' => 'hourly', 'hourly_rate_minor' => 20000, 'remuneration_basis_kind' => 'agreement', 'remuneration_basis' => 'Dohoda'];
        foreach ([
            ['hourly_rate_minor' => 0], ['hourly_rate_minor' => 1.5],
            ['hourly_rate_minor' => '20000'], ['hourly_rate_minor' => PHP_INT_MAX], ['remuneration_basis' => ' '],
            ['remuneration_basis' => 123],
            ['remuneration_basis' => str_repeat('x', 256)], ['monthly_gross_minor' => 1],
            ['remuneration_type' => 'monthly'], ['remuneration_type' => 'other'], ['remuneration_type' => null],
            ['remuneration_basis_kind' => null], ['remuneration_basis_kind' => 'unknown'],
        ] as $changes) {
            try {
                $this->validator()->terms(array_replace($valid, $changes), relationType: 'employment');
                self::fail('Neplatná kombinace byla přijata: ' . json_encode($changes));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $valid['activity_code'] = null;
        $valid['jmhz_relationship_detail_code'] = null;
        $this->expectException(\InvalidArgumentException::class);
        $this->validator()->terms($valid, relationType: 'statutory_body');
    }

    public function testLegacyTermsRemainUnspecified(): void
    {
        $terms = $this->validator()->terms($this->terms());
        self::assertNull($terms['remuneration_type']);
        self::assertNull($terms['hourly_rate_minor']);
        self::assertNull($terms['remuneration_basis_kind']);
        self::assertNull($terms['remuneration_basis']);
        $explicit = $this->terms();
        $explicit['remuneration_type'] = null;
        self::assertNull($this->validator()->terms($explicit)['remuneration_type']);
    }

    public function testInternalCorrectionBodiesPreserveHourlyTerms(): void
    {
        $current = [
            'remuneration_type' => 'hourly',
            'hourly_rate_minor' => 18750,
            'remuneration_basis_kind' => 'agreement',
            'remuneration_basis' => 'Syntetická dohoda',
        ];
        foreach ([
            PayrollEmploymentTermsBody::fromCurrent($current, 'Oprava'),
            RegistrationImportWriter::termsBody($current),
        ] as $body) {
            self::assertSame('hourly', $body['remuneration_type']);
            self::assertSame(18750, $body['hourly_rate_minor']);
            self::assertSame('agreement', $body['remuneration_basis_kind']);
            self::assertSame('Syntetická dohoda', $body['remuneration_basis']);
        }
    }

    public function testAcceptsSmallScaleEmploymentAndHistoricalInputs(): void
    {
        $result = $this->validator()->create([
            'code' => 'ZMR-2026-01',
            'relation_type' => 'small_scale_employment',
            'monthly_gross_minor' => 450000,
            'terms' => $this->terms(),
        ]);

        self::assertSame('small_scale_employment', $result['relation_type']);
        self::assertSame('20.00', $result['terms']['weekly_hours']);
        self::assertSame('CZ', $result['terms']['foreign_legislation_country_code']);
        self::assertTrue($result['terms']['is_primary']);
    }

    /**
     * Příznak člena družstva nebo SVJ (§ 5 písm. a) body 4 a 5 zákona
     * č. 48/1997 Sb.) se uloží u pracovního vztahu i u člena orgánu; dohody
     * mají vlastní hranici příjmu a příznak u nich nedává smysl.
     */
    public function testAssociationMemberFlagIsStoredButNotForAgreements(): void
    {
        $terms = $this->terms();
        self::assertFalse($this->validator()->terms($terms)['health_association_member']);
        $terms['activity_code'] = null;
        $terms['jmhz_relationship_detail_code'] = null;
        $terms['health_association_member'] = true;
        self::assertTrue(
            $this->validator()->terms($terms, relationType: 'statutory_body')['health_association_member'],
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DPP a DPČ');
        $this->validator()->terms($terms, relationType: 'dpc');
    }

    public function testLeaveAllowanceOverrideIsOptionalAndMustRespectStatutoryMinimum(): void
    {
        $terms = $this->terms();
        $terms['leave_entitlement_weeks_override'] = 5;
        self::assertSame(5, $this->validator()->terms($terms)['leave_entitlement_weeks_override']);

        $terms['leave_entitlement_weeks_override'] = 3;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('nejméně 4 týdny');
        $this->validator()->terms($terms);
    }

    /**
     * Pravděpodobný výdělek (§ 355 ZP) je nepovinný, ale nikdy sám: bez
     * odůvodnění, z čeho ho zaměstnavatel stanovil (§ 355 odst. 2), ho odmítne
     * i databázová podmínka `chk_payroll_employment_term_probable_earning`.
     */
    public function testProbableEarningIsOptionalButNeverWithoutRationale(): void
    {
        $terms = $this->terms();
        self::assertNull($this->validator()->terms($terms)['probable_hourly_earning_minor']);
        self::assertNull($this->validator()->terms($terms)['probable_earning_rationale']);

        $terms['probable_hourly_earning_minor'] = 28_000;
        $terms['probable_earning_rationale'] = 'Sjednaná odměna 280 Kč/hod.';
        $accepted = $this->validator()->terms($terms);
        self::assertSame(28_000, $accepted['probable_hourly_earning_minor']);
        self::assertSame('Sjednaná odměna 280 Kč/hod.', $accepted['probable_earning_rationale']);

        $terms['probable_earning_rationale'] = '   ';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('doplňte odůvodnění');
        $this->validator()->terms($terms);
    }

    public function testProbableEarningRejectsNonPositiveAmount(): void
    {
        $terms = $this->terms();
        $terms['probable_hourly_earning_minor'] = 0;
        $terms['probable_earning_rationale'] = 'Nesmysl';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('kladná částka');
        $this->validator()->terms($terms);
    }

    public function testAcceptsActivityFamilyMatchingAgreement(): void
    {
        foreach ([['dpc', 'A'], ['dpp', 'T']] as [$relationType, $activityCode]) {
            $terms = $this->terms();
            $terms['activity_code'] = $activityCode;
            $terms['jmhz_relationship_detail_code'] = null;

            $result = $this->validator()->create([
                'code' => strtoupper($relationType) . '-1',
                'relation_type' => $relationType,
                'monthly_gross_minor' => 640_000,
                'terms' => $terms,
            ]);

            self::assertSame($activityCode, $result['terms']['activity_code']);
        }
    }

    public function testRejectsActivityFamilyMismatchingRelation(): void
    {
        foreach ([
            ['dpc', 'T'],
            ['dpp', 'A'],
            ['dpp', '1'],
            ['partner_dependent', '1'],
        ] as [$relationType, $activityCode]) {
            $terms = $this->terms();
            $terms['activity_code'] = $activityCode;
            $terms['jmhz_relationship_detail_code'] = $activityCode === '1' ? '1' : null;

            try {
                $this->validator()->create([
                    'code' => strtoupper($relationType) . '-1',
                    'relation_type' => $relationType,
                    'monthly_gross_minor' => 640_000,
                    'terms' => $terms,
                ]);
                self::fail("Kód {$activityCode} pro vztah {$relationType} měl být odmítnut.");
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('neodpovídá druhu pracovního vztahu', $exception->getMessage());
            }
        }
    }

    public function testForeignModeRequiresCountry(): void
    {
        $terms = $this->terms();
        $terms['foreign_legislation_country_code'] = null;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('kód státu');
        $this->validator()->terms($terms);
    }

    public function testRejectsInvalidDatesAndWorkload(): void
    {
        $terms = $this->terms();
        $terms['fixed_term_end_on'] = '2025-12-31';
        $terms['workload_basis_points'] = 0;

        $this->expectException(\InvalidArgumentException::class);
        $this->validator()->terms($terms);
    }

    public function testInitialTermsDeriveWorkloadFromAgreedHoursOnlyWithoutAnExplicitOverride(): void
    {
        $terms = $this->terms();
        unset($terms['workload_basis_points']);
        $terms['weekly_hours'] = '12.50';
        $terms['activity_code'] = null;
        $terms['jmhz_relationship_detail_code'] = null;
        $payload = ['code' => 'DPC-1', 'relation_type' => 'dpc'];
        $validator = $this->validator();
        $result = $validator->create($payload + ['terms' => $terms]);
        self::assertSame(3125, $result['terms']['workload_basis_points']);
        $terms['workload_basis_points'] = 2500;
        self::assertSame(2500, $validator->create($payload + ['terms' => $terms])['terms']['workload_basis_points']);
    }

    public function testInitialCreateCannotBypassActualStartTransition(): void
    {
        $terms = $this->terms();
        $terms['actual_start_on'] = '2026-01-01';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Skutečný nástup');
        $this->validator()->create([
            'code' => 'HPP-1',
            'relation_type' => 'employment',
            'monthly_gross_minor' => 4000000,
            'terms' => $terms,
        ]);
    }

    public function testAcceptsCompleteJmhzCoreEvidenceAndCanonicalizesIt(): void
    {
        $terms = $this->terms();
        $terms['work_place'] = '  Hlavní město Praha  ';
        $terms['jmhz_workplace_municipality_code'] = '554782';
        $terms['jmhz_workplace_country_code'] = 'cz';
        $terms['jmhz_apz_contribution_status'] = 'yes';
        $terms['jmhz_apz_instrument_code'] = '3';
        $terms['jmhz_functional_benefits_status'] = 'no';
        $terms['jmhz_temporary_assignment_status'] = 'unverified';

        $result = $this->validator()->terms($terms);

        self::assertSame('Hlavní město Praha', $result['work_place']);
        self::assertSame('554782', $result['jmhz_workplace_municipality_code']);
        self::assertSame('CZ', $result['jmhz_workplace_country_code']);
        self::assertSame('3', $result['jmhz_apz_instrument_code']);
        self::assertSame(
            JmhzExternalCodebookCatalog::AUGUST_2026_MANIFEST_SHA256,
            $result['jmhz_external_codebook_manifest_sha256'],
        );
    }

    /**
     * Zdroj pravdy je kód obce. Volný text „Praha" (import, generátor ukázek)
     * uložení nezastaví; vrátí varování s úředním názvem a provenience CISOB
     * se nezapíše, takže příprava JMHZ nesoulad dál hlídá.
     */
    public function testWorkplaceNameMismatchIsAWarningWithoutProvenance(): void
    {
        $terms = $this->terms();
        $terms['effective_from'] = '2026-09-01';
        $terms['work_place'] = 'Praha';
        $terms['jmhz_workplace_municipality_code'] = '554782';
        $terms['jmhz_workplace_country_code'] = 'CZ';

        $warnings = null;
        $result = $this->validator()->terms($terms, warnings: $warnings);

        self::assertSame('Praha', $result['work_place']);
        self::assertSame('554782', $result['jmhz_workplace_municipality_code']);
        self::assertNull($result['jmhz_external_codebook_manifest_sha256']);
        self::assertNull($result['jmhz_external_codebook_overlay_key']);
        self::assertCount(1, $warnings);
        self::assertSame('work_place', $warnings[0]['field']);
        self::assertSame('workplace_name_mismatch', $warnings[0]['code']);
        self::assertStringContainsString('Místo výkonu práce „Praha"', $warnings[0]['message']);
        self::assertStringContainsString('„Hlavní město Praha"', $warnings[0]['message']);
    }

    public function testEmptyWorkplaceIsFilledWithOfficialMunicipalityName(): void
    {
        $terms = $this->terms();
        $terms['effective_from'] = '2026-09-01';
        $terms['work_place'] = null;
        $terms['jmhz_workplace_municipality_code'] = '554782';
        $terms['jmhz_workplace_country_code'] = 'CZ';

        $warnings = null;
        $result = $this->validator()->terms($terms, warnings: $warnings);

        self::assertSame('Hlavní město Praha', $result['work_place']);
        self::assertSame(JmhzExternalCodebookCatalog::DEFAULT_MANIFEST_SHA256, $result['jmhz_external_codebook_manifest_sha256']);
        self::assertSame([], $warnings);
    }

    /**
     * Nový nebo změněný kód obce se ověřuje tvrdě a chyba nese pole; stejný
     * kód, který už je uložený, uložení jiného pole nezablokuje.
     */
    public function testUnknownMunicipalityCodeIsHardOnlyWhenChanged(): void
    {
        $terms = $this->terms();
        $terms['effective_from'] = '2026-09-01';
        $terms['work_place'] = 'Neznámá obec';
        $terms['jmhz_workplace_municipality_code'] = '999999';
        $terms['jmhz_workplace_country_code'] = 'CZ';

        try {
            $this->validator()->terms($terms);
            self::fail('Neznámý nový kód obce musí neprojít.');
        } catch (PayrollFieldValidationException $e) {
            self::assertSame('jmhz_workplace_municipality_code', $e->field);
        }

        $stored = $terms;
        $terms['weekly_hours'] = '30';
        $warnings = null;
        $result = $this->validator()->terms($terms, stored: $stored, warnings: $warnings);
        self::assertSame('999999', $result['jmhz_workplace_municipality_code']);
        self::assertNull($result['jmhz_external_codebook_manifest_sha256']);
        self::assertSame(['jmhz_workplace_municipality_code'], array_column($warnings, 'field'));
    }

    public function testUnchangedCodebookFieldsWarnButChangedOnesFailWithField(): void
    {
        $terms = $this->terms();
        $terms['activity_code'] = 'ZZ';
        $terms['jmhz_temporary_assignment_status'] = 'yes';
        $terms['jmhz_assignment_user_kind'] = 'ico';
        $terms['jmhz_assignment_user_ico'] = '12345678';
        $terms['cz_isco_code'] = '12345';

        try {
            $this->validator()->terms(['activity_code' => 'ZZ'] + $this->terms());
            self::fail('Neznámý nový druh činnosti musí neprojít.');
        } catch (PayrollFieldValidationException $e) {
            self::assertSame('activity_code', $e->field);
        }

        $warnings = null;
        $result = $this->validator()->terms($terms, stored: $terms, warnings: $warnings);
        self::assertSame('ZZ', $result['activity_code']);
        self::assertSame('12345678', $result['jmhz_assignment_user_ico']);
        self::assertSame('12345', $result['cz_isco_code']);
        self::assertEqualsCanonicalizing(
            ['activity_code', 'jmhz_assignment_user_ico', 'cz_isco_code'],
            array_column($warnings, 'field'),
        );

        $changedIco = $terms;
        $changedIco['jmhz_assignment_user_ico'] = '87654321';
        try {
            $this->validator()->terms($changedIco, stored: $terms);
            self::fail('Změněné IČO uživatele musí projít kontrolním součtem.');
        } catch (PayrollFieldValidationException $e) {
            self::assertSame('jmhz_assignment_user_ico', $e->field);
        }
    }

    public function testForeignRegimeWithoutCountryIsSoftOnlyWhenUnchanged(): void
    {
        $terms = $this->terms();
        $terms['foreign_legislation_country_code'] = null;

        $warnings = null;
        $result = $this->validator()->terms($terms, stored: $terms, warnings: $warnings);
        self::assertSame('foreign', $result['tax_regime']);
        self::assertSame(['foreign_legislation_country_code'], array_column($warnings, 'field'));

        $this->expectException(PayrollFieldValidationException::class);
        $this->validator()->terms($terms, stored: ['tax_regime' => 'advance'] + $terms);
    }

    /** Podklad odměňování chybí u hodinového vztahu: chyba ukáže na konkrétní pole. */
    public function testHourlyBasisErrorsNameTheField(): void
    {
        $valid = $this->terms() + ['remuneration_type' => 'hourly', 'hourly_rate_minor' => 20000, 'remuneration_basis_kind' => 'agreement', 'remuneration_basis' => 'Dohoda'];
        foreach ([
            'remuneration_basis' => ['remuneration_basis' => null],
            'remuneration_basis_kind' => ['remuneration_basis_kind' => null],
            'hourly_rate_minor' => ['hourly_rate_minor' => 0],
            'monthly_gross_minor' => ['monthly_gross_minor' => 100],
        ] as $field => $changes) {
            try {
                $this->validator()->terms(array_replace($valid, $changes), stored: $valid, relationType: 'employment');
                self::fail("Hodinové odměňování bez {$field} bylo přijato.");
            } catch (PayrollFieldValidationException $e) {
                self::assertSame($field, $e->field);
                self::assertSame(['details' => ['field' => $field]], PayrollFieldValidationException::responseExtra($e));
            }
        }
    }

    /**
     * Plná adresa místa výkonu (JMHZ 2027, 10550 až 10554) ve tvaru XSD 1.5.0.3;
     * bez kódu obce v ČR se uvést nesmí. Státní zástupce (10587) je ano/ne/neuvedeno.
     */
    public function testWorkplaceAddressAndStateProsecutorFollowTheDataSentence(): void
    {
        $terms = $this->terms();
        $terms['work_place'] = 'Hlavní město Praha';
        $terms['jmhz_workplace_municipality_code'] = '554782';
        $terms['jmhz_workplace_country_code'] = 'CZ';
        $terms['jmhz_workplace_street'] = ' Na Příkopě ';
        $terms['jmhz_workplace_house_number'] = '858';
        $terms['jmhz_workplace_orientation_number'] = '20';
        $terms['jmhz_workplace_postal_code'] = '110 00';
        $terms['jmhz_state_prosecutor'] = 1;

        $result = $this->validator()->terms($terms);

        self::assertSame('Na Příkopě', $result['jmhz_workplace_street']);
        self::assertSame('858', $result['jmhz_workplace_house_number']);
        self::assertSame('11000', $result['jmhz_workplace_postal_code']);
        self::assertNull($result['jmhz_workplace_address_point_code']);
        self::assertTrue($result['jmhz_state_prosecutor']);
        self::assertNull($this->validator()->terms($this->terms())['jmhz_state_prosecutor']);

        // Místo bez čísla popisného i evidenčního: 10552 = 9999 (ČSSZ, Otázky
        // a odpovědi k NV2027, odpověď 23 z 23. 11. 2026).
        $withoutNumber = $terms;
        $withoutNumber['jmhz_workplace_house_number'] = '9999';
        self::assertSame('9999', $this->validator()->terms($withoutNumber)['jmhz_workplace_house_number']);

        foreach ([
            ['jmhz_workplace_postal_code', '1100'],
            ['jmhz_workplace_house_number', '0'],
        ] as [$key, $value]) {
            $invalid = $terms;
            $invalid[$key] = $value;
            try {
                $this->validator()->terms($invalid);
                self::fail("{$key} = {$value} neměl projít.");
            } catch (\InvalidArgumentException) {
            }
        }
        $withoutMunicipality = $this->terms();
        $withoutMunicipality['jmhz_workplace_postal_code'] = '11000';
        $this->expectException(\InvalidArgumentException::class);
        $this->validator()->terms($withoutMunicipality);
    }

    public function testFutureJmhzEvidenceCanBePlannedButPredatesOverlayCannot(): void
    {
        $future = $this->terms();
        $future['effective_from'] = '2026-09-01';
        $future['work_place'] = 'Hlavní město Praha';
        $future['jmhz_workplace_municipality_code'] = '554782';
        $future['jmhz_workplace_country_code'] = 'CZ';
        $futureResult = $this->validator()->terms($future);
        self::assertSame('554782', $futureResult['jmhz_workplace_municipality_code']);
        self::assertSame(
            JmhzExternalCodebookCatalog::DEFAULT_MANIFEST_SHA256,
            $futureResult['jmhz_external_codebook_manifest_sha256'],
        );

        // Vztah starší než JMHZ se ULOŽIT MUSÍ. Číselníky k JMHZ nemají stav
        // před rokem 2026, takže u nástupu v roce 2025 není co ověřit — je to
        // mezera v našich datech, ne v zákazníkových, a ten s ní nemůže udělat
        // nic. Dřív tady letěla výjimka a zaměstnance nešlo uložit vůbec.
        $past = $future;
        $past['effective_from'] = '2025-12-31';
        $pastResult = $this->validator()->terms($past);
        self::assertSame('554782', $pastResult['jmhz_workplace_municipality_code']);
        // Provenience zůstává prázdná: tvrdit ověření proti číselníku, který pro
        // tu dobu neexistuje, by byl doklad o něčem, co se nestalo.
        self::assertNull($pastResult['jmhz_external_codebook_manifest_sha256']);
        self::assertNull($pastResult['jmhz_external_codebook_overlay_key']);
    }

    public function testRejectsPartialWorkplaceAndUnknownApzCode(): void
    {
        $partial = $this->terms();
        $partial['work_place'] = 'Praha';
        $partial['jmhz_workplace_municipality_code'] = null;
        $partial['jmhz_workplace_country_code'] = 'CZ';

        try {
            $this->validator()->terms($partial);
            self::fail('Neúplné pracoviště musí být odmítnuto.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Pracoviště JMHZ', $e->getMessage());
        }

        $apz = $this->terms();
        $apz['jmhz_apz_contribution_status'] = 'yes';
        $apz['jmhz_apz_instrument_code'] = '9';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('nástroje APZ');
        $this->validator()->terms($apz);
    }

    public function testRequiresExplicitTriStateAndClearsNoApzCode(): void
    {
        $missing = $this->terms();
        unset($missing['jmhz_functional_benefits_status']);
        try {
            $this->validator()->terms($missing);
            self::fail('Chybějící tri-state nesmí být vyložen jako ne.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('jmhz_functional_benefits_status', $e->getMessage());
        }

        $no = $this->terms();
        $no['jmhz_apz_contribution_status'] = 'no';
        $no['jmhz_apz_instrument_code'] = '1';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Bez příspěvku APZ');
        $this->validator()->terms($no);
    }

    public function testCzIscoAcceptsFourAndFiveDigitCodes(): void
    {
        foreach (['2512', '43111', null] as $code) {
            $terms = $this->terms();
            $terms['cz_isco_code'] = $code;
            self::assertSame($code, $this->validator()->terms($terms)['cz_isco_code']);
        }
    }

    public function testCzIscoRejectsNonNumericAndWrongLength(): void
    {
        foreach (['ISCO-4311', '431', '431101'] as $code) {
            $terms = $this->terms();
            $terms['cz_isco_code'] = $code;
            try {
                $this->validator()->terms($terms);
                self::fail("Kód {$code} měl být odmítnut.");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('CZ-ISCO', $e->getMessage());
                self::assertStringContainsString('25120', $e->getMessage());
            }
        }
    }

    /**
     * Tvar sám o sobě nestačí: 43110 vypadá jako kód CZ-ISCO, ale v klasifikaci
     * není. Dřív prošel až do podání JMHZ a vrátil se jako odmítnutí ČSSZ.
     */
    public function testCzIscoRejectsWellFormedCodeMissingFromClassification(): void
    {
        $terms = $this->terms();
        $terms['cz_isco_code'] = '43110';

        try {
            $this->validator()->terms($terms);
            self::fail('Kód mimo klasifikaci měl být odmítnut.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('43110', $e->getMessage(), 'Hláška musí kód jmenovat.');
            self::assertStringContainsString('našeptávače', $e->getMessage(), 'Hláška musí poradit.');
        }
    }

    /**
     * Kód, který platil ve starším vydání CZ-ISCO, zůstane jako uložená
     * historická hodnota. Nově zadat ho nejde: ČSSZ ho v přihlášce A1 ani
     * v dohlášení nepřijme.
     */
    public function testCzIscoKeepsStoredRetiredCodeButRejectsNewlyEnteredOne(): void
    {
        $codebook = new CzIscoCodebook();
        self::assertSame(CzIscoCodebook::STATUS_RETIRED, $codebook->status('32114'));

        $terms = $this->terms();
        $terms['cz_isco_code'] = '32114';

        self::assertSame('32114', $this->validator()->terms($terms, '32114')['cz_isco_code']);
        try {
            $this->validator()->terms($terms);
            self::fail('Nově zadaný vyřazený kód měl být odmítnut.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('vyřazený', $e->getMessage());
            self::assertStringContainsString('našeptávače', $e->getMessage());
        }
    }

    /**
     * Zpětná kompatibilita: v databázi jsou hodnoty z doby, kdy pole bylo volný
     * text. Uložení vztahu kvůli úplně jiné změně nesmí padnout na cizí kód —
     * ale jakmile se kód změní, musí trefit číselník.
     */
    public function testCzIscoGrandfathersOnlyTheAlreadyStoredValue(): void
    {
        $terms = $this->terms();
        $terms['cz_isco_code'] = '99999';

        self::assertSame(
            '99999',
            $this->validator()->terms($terms, '99999')['cz_isco_code'],
            'Beze změny pole musí uložení projít.',
        );

        $changed = $this->terms();
        $changed['cz_isco_code'] = '99998';
        try {
            $this->validator()->terms($changed, '99999');
            self::fail('Změna kódu na jiný nesmyslný kód měla být odmítnuta.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('99998', $e->getMessage());
        }
    }

    /** @return array<string,mixed> */
    private function terms(): array
    {
        return [
            'office_id' => 1,
            'effective_from' => '2026-01-01',
            'contract_signed_on' => '2025-12-20',
            'planned_start_on' => '2026-01-01',
            'actual_start_on' => null,
            'fixed_term_end_on' => '2026-12-31',
            'weekly_hours' => '20',
            'workload_basis_points' => 5000,
            'work_place' => 'Praha',
            'regular_workplace' => 'Praha',
            'jmhz_workplace_municipality_code' => null,
            'jmhz_workplace_country_code' => null,
            'jmhz_apz_contribution_status' => 'unverified',
            'jmhz_apz_instrument_code' => null,
            'jmhz_functional_benefits_status' => 'unverified',
            'jmhz_temporary_assignment_status' => 'unverified',
            'cz_isco_code' => '43111',
            'activity_code' => '1',
            'jmhz_relationship_detail_code' => '1',
            'social_insurance_participation' => 'foreign',
            'health_insurance_participation' => 'foreign',
            'tax_regime' => 'foreign',
            'foreign_legislation_country_code' => 'cz',
            'a1_certificate_until' => '2026-12-31',
            'risky_work' => false,
            'tax_declaration_signed' => true,
            'is_primary' => true,
            'change_reason' => 'Počáteční podmínky',
        ];
    }

    /**
     * Sazbová kategorie § 5a odst. 1 je zdroj pravdy a `risky_work` se z ní
     * odvozuje. Dva zapisovatelné údaje o téže věci by se rozešly — a rozešly
     * by se tiše, protože jeden z nich čte mzdový výpočet a druhý JMHZ.
     */
    public function testRateCategoryDrivesTheLegacyRiskyWorkFlag(): void
    {
        $input = $this->terms();
        $input['social_employer_rate_category'] = 'risk_employment';
        $input['social_employer_rate_category_evidence'] = 'kategorizace-praci/2026/17';
        unset($input['risky_work']);

        $validated = $this->validator()->terms($input);

        self::assertSame('risk_employment', $validated['social_employer_rate_category']);
        self::assertTrue($validated['risky_work']);
        self::assertSame(
            'kategorizace-praci/2026/17',
            $validated['social_employer_rate_category_evidence'],
        );
    }

    /**
     * Starší obrazovka kategorii neposílá, jen boolean. Ten se přeloží na
     * písm. c) — jinak by uložení nesouvisející změny shodilo zařazení
     * rizikové práce na běžnou sazbu.
     */
    public function testLegacyRiskyWorkFlagAloneStillMeansRiskEmployment(): void
    {
        $input = $this->terms();
        $input['risky_work'] = true;

        $validated = $this->validator()->terms($input);

        self::assertSame('risk_employment', $validated['social_employer_rate_category']);
        self::assertTrue($validated['risky_work']);
    }

    public function testContradictoryRiskyWorkFlagAndRateCategoryIsRejected(): void
    {
        $input = $this->terms();
        $input['risky_work'] = true;
        $input['social_employer_rate_category'] = 'ordinary';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('si odporují');
        $this->validator()->terms($input);
    }

    /** U běžné sazby žádný podklad neexistuje, takže se ani neukládá. */
    public function testOrdinaryCategoryNeverKeepsAnEvidenceReference(): void
    {
        $input = $this->terms();
        $input['social_employer_rate_category'] = 'ordinary';
        $input['social_employer_rate_category_evidence'] = 'nesmysl';

        $validated = $this->validator()->terms($input);

        self::assertNull($validated['social_employer_rate_category_evidence']);
    }

    /**
     * Záchranář a HZS podniku (písm. b) se v JMHZ 10274 rozlišují kódem 6 a 7.
     * U jiné kategorie kód nemá co dělat a zahodí se.
     */
    public function testRiskCategorizationCodeBelongsOnlyToRescueCategory(): void
    {
        $input = $this->terms();
        unset($input['risky_work']);
        $input['social_employer_rate_category'] = 'rescue_and_company_fire_service';
        $input['jmhz_risk_categorization_code'] = '6';
        self::assertSame('6', $this->validator()->terms($input)['jmhz_risk_categorization_code']);

        $input['jmhz_risk_categorization_code'] = '';
        self::assertNull($this->validator()->terms($input)['jmhz_risk_categorization_code']);

        $input['social_employer_rate_category'] = 'risk_employment';
        $input['jmhz_risk_categorization_code'] = '7';
        self::assertNull($this->validator()->terms($input)['jmhz_risk_categorization_code']);

        $input['social_employer_rate_category'] = 'rescue_and_company_fire_service';
        $input['jmhz_risk_categorization_code'] = '1';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Kategorizace rizika');
        $this->validator()->terms($input);
    }

    /**
     * Uživatel dočasného přidělení (JMHZ 10252 / 10492–10494) se ukládá jen
     * u přidělení „ano"; IČO musí projít kontrolním součtem.
     */
    public function testTemporaryAssignmentUserIsValidatedAndClearedWithoutAssignment(): void
    {
        $input = $this->terms();
        $input['jmhz_temporary_assignment_status'] = 'yes';
        $input['jmhz_assignment_user_kind'] = 'ico';
        $input['jmhz_assignment_user_ico'] = '0000 0027';
        $validated = $this->validator()->terms($input);
        self::assertSame('ico', $validated['jmhz_assignment_user_kind']);
        self::assertSame('00000027', $validated['jmhz_assignment_user_ico']);
        self::assertNull($validated['jmhz_assignment_user_name']);

        $foreign = $this->terms();
        $foreign['jmhz_temporary_assignment_status'] = 'yes';
        $foreign['jmhz_assignment_user_kind'] = 'foreign';
        $foreign['jmhz_assignment_user_country_code'] = 'de';
        $foreign['jmhz_assignment_user_foreign_id'] = '12345678';
        $foreign['jmhz_assignment_user_name'] = 'Synthetische Nutzer GmbH';
        $validated = $this->validator()->terms($foreign);
        self::assertSame('DE', $validated['jmhz_assignment_user_country_code']);
        self::assertNull($validated['jmhz_assignment_user_ico']);

        $input['jmhz_temporary_assignment_status'] = 'no';
        $cleared = $this->validator()->terms($input);
        self::assertNull($cleared['jmhz_assignment_user_kind']);
        self::assertNull($cleared['jmhz_assignment_user_ico']);

        $input['jmhz_temporary_assignment_status'] = 'yes';
        $input['jmhz_assignment_user_ico'] = '00000028';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('kontrolní součet');
        $this->validator()->terms($input);
    }

    public function testUnknownRateCategoryIsRejected(): void
    {
        $input = $this->terms();
        $input['social_employer_rate_category'] = 'unverified';
        unset($input['risky_work']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Sazbová kategorie zaměstnavatele');
        $this->validator()->terms($input);
    }

    public function testRelationshipDetailFollowsPinnedRegzecMatrix(): void
    {
        $valid = $this->terms();
        $validated = $this->validator()->terms($valid);
        self::assertSame('1', $validated['activity_code']);
        self::assertSame('1', $validated['jmhz_relationship_detail_code']);

        $direct = $valid;
        $direct['activity_code'] = 'A';
        $direct['jmhz_relationship_detail_code'] = null;
        self::assertNull($this->validator()->terms($direct)['jmhz_relationship_detail_code']);

        $invalidDirect = $direct;
        $invalidDirect['jmhz_relationship_detail_code'] = '1';
        try {
            $this->validator()->terms($invalidDirect);
            self::fail('Přímý druh činnosti nesmí mít bližší určení.');
        } catch (\InvalidArgumentException $exception) {
            // Hláška musí říct, že se pole MAŽE — ne poslat uživatele
            // někam ho vyplnit. Obojí v jedné větě si protiřečí.
            self::assertStringContainsString('nevyplňuje', $exception->getMessage());
            self::assertStringContainsString('Vymažte', $exception->getMessage());
            self::assertStringNotContainsString('doplňte', $exception->getMessage());
        }

        $activityTen = $valid;
        $activityTen['activity_code'] = '10';
        $activityTen['jmhz_relationship_detail_code'] = null;
        self::assertNull($this->validator()->terms($activityTen)['jmhz_relationship_detail_code']);

        $unknown = $valid;
        $unknown['jmhz_relationship_detail_code'] = '9';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Bližší určení pracovněprávního vztahu');
        $this->validator()->terms($unknown);
    }

    /**
     * Prohlášení plátce podle § 6 odst. 4 písm. b) ZDP se ukládá jen tehdy,
     * když ho klient poslal. Podmínky se zapisují celé, takže obrazovka, která
     * o poli neví (rychlá editace, založení vztahu ze seznamu), by ho jinak
     * shodila na „neurčeno" — a příští mzdový běh by kvůli uložení docela jiné
     * změny skončil ručním posouzením.
     */
    public function testPayerStatementIsCarriedOverWhenTheClientDoesNotSendIt(): void
    {
        $terms = $this->terms();
        self::assertArrayNotHasKey('other_withholding_eligibility', $terms);

        self::assertSame(
            'eligible',
            $this->validator()->terms($terms, null, 'eligible')['other_withholding_eligibility'],
        );
        self::assertSame(
            'unverified',
            $this->validator()->terms($terms)['other_withholding_eligibility'],
        );

        $explicit = $terms;
        $explicit['other_withholding_eligibility'] = 'ineligible';
        self::assertSame(
            'ineligible',
            $this->validator()->terms($explicit, null, 'eligible')['other_withholding_eligibility'],
        );
    }

    public function testUnsupportedPayerStatementIsRejected(): void
    {
        $terms = $this->terms();
        $terms['other_withholding_eligibility'] = 'automatic';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('srážkovou daň');
        $this->validator()->terms($terms);
    }

    private function validator(): PayrollEmploymentValidator
    {
        return new PayrollEmploymentValidator(
            new PayrollEmploymentJmhzEvidenceCatalog(
                new JmhzSpecPackageCatalog(),
                new JmhzExternalCodebookCatalog(new JmhzSpecPackageCatalog()),
            ),
            new CzIscoCodebook(),
        );
    }
}
