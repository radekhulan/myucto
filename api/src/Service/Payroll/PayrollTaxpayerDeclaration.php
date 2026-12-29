<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use MyInvoice\Repository\Payroll\PayrollPersonNotFoundException;
use MyInvoice\Repository\Payroll\PayrollRegistrationIdentityRepository;
use MyInvoice\Repository\Payroll\PayrollTaxpayerDeclarationRepository;
use MyInvoice\Service\Payroll\IncomeTax\ChildCreditClaimWindow;
use MyInvoice\Service\Payroll\Security\PayrollRevealPurpose;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveField;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationIdentityService;
use MyInvoice\Service\Report\EpoSupplierBlockBuilder;
use RuntimeException;

final class PayrollTaxpayerDeclaration
{
    public function __construct(
        private readonly PayrollTaxpayerDeclarationRepository $repository,
        private readonly PayrollRegistrationIdentityRepository $transaction,
        private readonly PayrollRegistrationIdentityService $registration,
        private readonly PayrollSensitiveData $sensitive,
    ) {}

    /** @return list<array<string,mixed>> */
    public function prepare(int $supplierId, PayrollTaxpayerDeclarationRequest $request, bool $includeChildren): array
    {
        return $this->transaction->transaction(function () use ($supplierId, $request, $includeChildren): array {
            $rows = $this->repository->people($supplierId, $request->employeeIds, $request->from, $request->to);
            if (count($rows) !== count($request->employeeIds)) {
                throw new PayrollPersonNotFoundException();
            }
            $registration = $this->registrationData($supplierId, $rows, $request->pattern);
            $items = [];
            foreach ($request->employeeIds as $employeeId) {
                $row = $rows[$employeeId];
                $item = $this->person($supplierId, $request, $row, $registration[$employeeId] ?? []);
                if ($includeChildren) {
                    $this->addChildren($supplierId, $request, $item);
                }
                $items[] = $item;
            }

            return $items;
        });
    }

    /** @return array<int,array{czech_address?:array,foreign_address?:array,tax_id?:string,proof?:array,conflict?:true}> */
    private function registrationData(int $supplierId, array $rows, int $pattern): array
    {
        $dates = [];
        foreach ($rows as $id => $row) {
            if ($row['residence'] === 'non-resident' || ($pattern === 28 && $row['country_code'] !== 'CZ')) {
                $dates[$id] = $row['effective_on'];
            }
        }
        if ($dates === []) {
            return [];
        }
        $result = [];
        foreach ($this->repository->registrationProfiles($supplierId, $dates) as $row) {
            $id = (int) $row['employee_id'];
            try {
                $profile = $this->registration->decodeA1Profile($row, PayrollRevealPurpose::DOCUMENT_TAXPAYER_DECLARATION);
            } catch (RuntimeException | InvalidArgumentException) {
                throw new DomainException('Citlivé podklady pro prohlášení nelze bezpečně načíst.');
            }
            $address = $profile['czech_residence_address'] ?? null;
            if (is_array($address) && !isset($result[$id]['czech_address'])) {
                $result[$id]['czech_address'] = $address;
            }
            $tax = $profile['tax_residency'] ?? null;
            $country = $rows[$id]['tax_country'];
            if ($row['status'] === 'verified' && is_array($tax) && $country !== null && ($tax['country_code'] ?? null) === $country) {
                if (is_string($tax['identifier'] ?? null) && trim($tax['identifier']) !== '') {
                    $result[$id]['tax_id'] ??= trim($tax['identifier']);
                }
                $address = $tax['residence_address'] ?? null;
                if (is_array($address) && ($address['country_code'] ?? null) === $country) {
                    $result[$id]['foreign_address'] ??= $address;
                }
            }
            $proof = $profile['proof_identity'] ?? null;
            if (!is_array($proof) || trim((string) ($proof['number'] ?? '')) === '') {
                continue;
            }
            $proof = array_intersect_key($proof, array_flip(['number', 'type_code', 'country_code']));
            if (isset($result[$id]['proof']) && $result[$id]['proof'] != $proof) {
                $result[$id]['conflict'] = true;
            }
            $result[$id]['proof'] ??= $proof;
        }

        return $result;
    }

    /** @return array<string,mixed> */
    private function person(int $supplierId, PayrollTaxpayerDeclarationRequest $request, array $row, array $registration): array
    {
        $warnings = [];
        if ($row['first_start'] === null) {
            $warnings[] = 'employment_outside_period';
        }
        [$firstName, $lastName] = self::name(
            $row['first_name'],
            $row['last_name'],
            $row['full_name'] ?? (!$row['has_identity_history'] ? $row['legacy_name'] : ''),
        );
        if ($firstName === '' || $lastName === '') {
            $warnings[] = 'missing_name';
        }
        $birthNumber = $this->reveal($supplierId, $row['birth_id'], $row['birth_ciphertext'], $row['birth_hash']);
        $nonresident = $row['residence'] === 'non-resident';
        $citizenship = (string) $row['citizenship_country_code'];
        $birthDate = (string) ($row['birth_date'] ?? $row['legacy_birth_date']);
        if ($birthDate === '' && $birthNumber !== '') {
            $birthDate = CzechBirthNumber::birthDate($birthNumber);
        }
        $canPrintBirthDate = $request->pattern === 28 ? ($citizenship !== '' && $citizenship !== 'CZ') : $nonresident;
        if ($birthNumber === '' && (!$canPrintBirthDate || $birthDate === '')) {
            $warnings[] = 'missing_identifier';
        }
        if ($request->pattern === 27 && $nonresident && $birthDate === '') {
            $warnings[] = 'missing_birth_date';
        }

        $street = trim((string) $row['street_line']);
        $city = trim((string) $row['city']);
        $postalCode = trim((string) $row['postal_code']);
        $addressCountry = (string) $row['country_code'];
        $taxCountry = $nonresident ? (string) $row['tax_country'] : '';
        $foreignAddress = '';
        if ($nonresident && $addressCountry !== '' && $taxCountry === $addressCountry && $city !== '') {
            $foreignAddress = self::joinAddress($street, trim($postalCode . ' ' . $city), $addressCountry);
        } elseif ($nonresident && isset($registration['foreign_address'])) {
            $residenceAddress = $registration['foreign_address'];
            $foreignAddress = self::joinAddress(
                self::profileStreet($residenceAddress),
                trim((string) ($residenceAddress['postal_code'] ?? '') . ' ' . (string) ($residenceAddress['city'] ?? '')),
                $taxCountry,
            );
        }
        if ($request->pattern === 28 && $addressCountry !== 'CZ') {
            $czech = $registration['czech_address'] ?? [];
            $street = self::profileStreet($czech);
            $city = trim((string) ($czech['city'] ?? ''));
            $postalCode = trim((string) ($czech['postal_code'] ?? ''));
            $addressCountry = 'CZ';
        }
        if ($city === '') {
            $warnings[] = 'missing_address';
        }
        if ($postalCode === '') {
            $warnings[] = 'missing_postal_code';
        }
        $address = self::joinAddress($street, $city, $addressCountry === 'CZ' ? '' : $addressCountry);
        $employerName = trim((string) $row['employer_name']);
        if ($employerName === '') {
            $warnings[] = 'missing_employer_name';
            $employerName = trim((string) $row['employer_display_name']);
        }
        $employerCity = trim((string) $row['employer_city']);
        $employerPostal = trim((string) $row['employer_postal_code']);
        if ($employerCity === '' || $employerPostal === '') {
            $warnings[] = 'missing_employer_address';
        }
        $employerAddress = self::joinAddress(
            self::numberedStreet((string) $row['employer_street'], (string) $row['street_number_pop'], (string) $row['street_number_orient']),
            trim($employerPostal . ' ' . $employerCity),
            $row['employer_country'] === 'CZ' ? '' : (string) $row['employer_country'],
        );
        $taxId = $documentNumber = $documentType = $documentCountry = '';
        if ($nonresident) {
            [$taxId, $documentNumber, $documentType, $documentCountry] = $this->nonresidentData(
                $supplierId, $row, $registration, $taxCountry, $foreignAddress, $request->pattern, $warnings,
            );
        } elseif ($row['residence'] !== 'czech-resident') {
            $warnings[] = 'missing_tax_residence';
        }

        return [
            'employee_id' => (int) $row['id'],
            'effective_on' => $row['effective_on'],
            'first_name' => $firstName,
            'last_name' => $lastName,
            'previous_name' => (string) $row['birth_surname'],
            'birth_number' => $birthNumber,
            'birth_date' => $canPrintBirthDate ? $birthDate : '',
            'citizenship_country_code' => $citizenship,
            'address' => $address,
            'postal_code' => $postalCode,
            'employer_name' => $employerName,
            'employer_address' => $employerAddress,
            'nonresident' => $nonresident,
            'foreign_address' => $foreignAddress,
            'tax_country' => $taxCountry,
            'tax_id' => $taxId,
            'document_number' => $documentNumber,
            'document_type' => $documentType,
            'document_country' => $documentCountry,
            'warnings' => $warnings,
            'children' => [],
            'claims' => $request->claims,
        ];
    }

    /** @return array{string,string,string,string} */
    private function nonresidentData(
        int $supplierId,
        array $row,
        array $registration,
        string $taxCountry,
        string $foreignAddress,
        int $pattern,
        array &$warnings,
    ): array {
        $sealed = $this->reveal($supplierId, $row['tax_id'], $row['tax_ciphertext'], $row['tax_hash'], PayrollSensitiveField::FOREIGN_TAX_IDENTIFIER);
        $taxId = $sealed === '' ? ($registration['tax_id'] ?? '') : '';
        if ($taxCountry === '') {
            $warnings[] = 'missing_tax_country';
        }
        if ($sealed !== '') {
            [$storedCountry, $value] = explode(':', $sealed, 2) + ['', ''];
            if ($storedCountry === $taxCountry) {
                $taxId = $value;
            } else {
                $warnings[] = 'tax_id_country_mismatch';
            }
        }
        $proof = $registration['proof'] ?? [];
        if (isset($registration['conflict'])) {
            $proof = [];
            $warnings[] = 'conflicting_identity_documents';
        }
        $number = trim((string) ($proof['number'] ?? ''));
        $type = match ($proof['type_code'] ?? null) {
            'I' => 'Průkaz totožnosti',
            'P' => 'Pas',
            'O' => 'Ostatní',
            default => '',
        };
        $country = (string) ($proof['country_code'] ?? '');
        foreach ([
            'missing_tax_id' => $taxId,
            'missing_document_number' => $number,
            'missing_document_type' => $type,
            'missing_document_country' => $country,
        ] as $warning => $value) {
            if ($value === '') {
                $warnings[] = $warning;
            }
        }
        if ($pattern === 28 && $foreignAddress === '') {
            $warnings[] = 'missing_foreign_address';
        }

        return [$taxId, $number, $type, $country];
    }

    private function addChildren(int $supplierId, PayrollTaxpayerDeclarationRequest $request, array &$item): void
    {
        $selected = array_column($request->claims['children'], 'order', 'id');
        $matched = 0;
        foreach ($this->repository->children($supplierId, $item['employee_id'], $item['effective_on'], $request->to) as $child) {
            $id = (int) $child['id'];
            $chosen = array_key_exists($id, $selected);
            [$firstName, $lastName] = self::name($child['given_name'], $child['family_name'], $child['full_name']);
            $birthNumber = $birthDate = '';
            $ztp = $adult = false;
            if ($chosen) {
                $matched++;
                $birthNumber = $this->reveal($supplierId, $id, $child['birth_number_ciphertext'], $child['birth_number_hash']);
                $birthDate = (string) $child['birth_date'];
                $effectiveOn = max($item['effective_on'], $child['existence_from']);
                $firstMonth = substr($effectiveOn, 0, 7) . '-01';
                $grantedOn = $child['ztp_p_granted_on'];
                $ztp = (bool) $child['ztp_p'] && ($grantedOn === null || ChildCreditClaimWindow::ztpPEarliestFrom($grantedOn) <= $firstMonth);
                $age = (new DateTimeImmutable($birthDate))->diff(new DateTimeImmutable($effectiveOn))->y;
                $adult = $selected[$id] > 0 && $age >= 18 && $age < 26 && (bool) $child['student'];
                if ($firstName === '' || $lastName === '') {
                    $item['warnings'][] = 'missing_child_name';
                }
                if ($birthNumber === '' && ($request->pattern === 27 || $birthDate === '')) {
                    $item['warnings'][] = 'missing_child_identifier';
                }
            }
            $item['children'][] = [
                'id' => $id,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'birth_number' => $birthNumber,
                'birth_date' => $birthDate,
                'ztp_p' => $ztp,
                'adult_eligible' => $adult,
            ];
        }
        if ($matched !== count($selected)) {
            throw new InvalidArgumentException('Vybrané dítě není evidováno u zaměstnance pro zvolené období.');
        }
        $item['warnings'] = array_values(array_unique($item['warnings']));
    }

    private function reveal(
        int $supplierId,
        mixed $id,
        ?string $ciphertext,
        ?string $hash,
        PayrollSensitiveField $field = PayrollSensitiveField::PERSONAL_IDENTIFIER,
    ): string {
        if ($ciphertext === null) {
            return '';
        }
        try {
            $value = $this->sensitive->reveal($ciphertext, $field, $supplierId, (int) $id, PayrollRevealPurpose::DOCUMENT_TAXPAYER_DECLARATION);
            if ($hash !== null && hash_equals($hash, $this->sensitive->lookupHash($value, $field, $supplierId))) {
                return $value;
            }
        } catch (RuntimeException | InvalidArgumentException) {
            throw new DomainException('Citlivé podklady pro prohlášení nelze bezpečně načíst.');
        }
        throw new DomainException('Citlivé podklady pro prohlášení nelze bezpečně načíst.');
    }

    /** @return array{string,string} */
    private static function name(?string $first, ?string $last, ?string $full): array
    {
        if ($first !== null && trim($first) !== '' && $last !== null && trim($last) !== '') {
            return [trim($first), trim($last)];
        }
        $parts = preg_split('/\s+/u', trim((string) $full), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $surname = (string) array_pop($parts);

        return [trim((string) $first) ?: implode(' ', $parts), trim((string) $last) ?: $surname];
    }

    private static function joinAddress(string ...$parts): string
    {
        return implode(', ', array_filter(array_map('trim', $parts), static fn (string $part): bool => $part !== ''));
    }

    private static function profileStreet(array $address): string
    {
        return self::numberedStreet(
            (string) ($address['street'] ?? ''),
            (string) ($address['house_number'] ?? ''),
            (string) ($address['orientation_number'] ?? ''),
        );
    }

    private static function numberedStreet(string $raw, string $popisne, string $orientacni): string
    {
        $raw = trim($raw);
        $popisne = trim($popisne);
        $orientacni = trim($orientacni);
        if ($popisne === '' && $orientacni === '') {
            return $raw;
        }
        $number = EpoSupplierBlockBuilder::houseNumber($popisne, $orientacni);
        if ($raw === $number || $raw === $popisne) {
            return $number;
        }
        [$street, $rawPopisne, $rawOrientacni] = EpoSupplierBlockBuilder::parseStreet(['street' => $raw]);
        if ($rawOrientacni !== '' && ($popisne === '' || $orientacni === '')) {
            return $raw;
        }

        return trim($street . ' ' . EpoSupplierBlockBuilder::houseNumber($popisne !== '' ? $popisne : $rawPopisne, $orientacni));
    }
}
