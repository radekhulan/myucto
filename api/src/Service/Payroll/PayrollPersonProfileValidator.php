<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationCodebooks;

use MyInvoice\Service\Payment\CzechBankAccountValidator;
use MyInvoice\Service\Payment\IbanValidator;
use MyInvoice\Service\Payroll\Net\PayrollPartnerSettlement;

/**
 * `first_name` a `last_name` jsou nullable, protože strukturované jméno přidala
 * až migrace 1272 a rozpadat `full_name` aplikace nesmí. Z formuláře přijde vždy
 * vyplněné; NULL nese verze, u které jméno zatím nikdo nerozdělil.
 *
 * ## `delete`
 *
 * Karta osoby uměla řádky jen PŘIDÁVAT a MĚNIT. Řádek, který uživatel založil
 * omylem — druhá verze jména s dnešním datem, adresa vyplněná u špatné osoby,
 * bankovní účet zadaný dvakrát — už nešel odstranit vůbec; formulář dovolil
 * smazat jen neuložený řádek. Přitom právě omylem přidaný účet rozbije součet
 * rozdělení výplaty a tím zablokuje uložení CELÉ karty. `delete: true` u řádku
 * s `id` je proto cesta zpět; co je uzavřené schválenou mzdou, hlídá zápisová
 * cesta ({@see \MyInvoice\Repository\Payroll\PayrollPersonProfileRepository}).
 *
 * Mazaný řádek se dál NEVALIDUJE — jeho obsah stejně zmizí a trvat na tom,
 * aby byl nejdřív správně vyplněný, je přesně ta past, kterou odstraňujeme.
 *
 * @phpstan-type IdentityInput array{
 *   id:?int,delete:bool,full_name:string,first_name:?string,last_name:?string,
 *   title_prefix_present:bool,title_prefix:?string,
 *   title_suffix_present:bool,title_suffix:?string,
 *   birth_surname_present:bool,birth_surname:?string,birth_surname_source_id:?int,
 *   birth_date_present:bool,birth_date:?string,
 *   birth_place_present:bool,birth_place:?string,
 *   birth_country_code_present:bool,birth_country_code:?string,
 *   citizenship_country_code_present:bool,citizenship_country_code:?string,
 *   sex_present:bool,sex:?string,
 *   effective_from:string,effective_to:?string
 * }
 * @phpstan-type AddressInput array{id:?int,delete:bool,address_type:string,address_present:bool,street_line:?string,city:?string,postal_code:?string,country_code:?string,effective_from:string,effective_to:?string}
 * @phpstan-type ContactInput array{id:?int,delete:bool,contact_type:string,value:?string,is_primary:bool,is_active:bool}
 * @phpstan-type IdentifierInput array{id:?int,delete:bool,identifier_type:string,value:?string}
 * @phpstan-type AccountInput array{id:?int,delete:bool,label:string,bank_account:?string,variable_symbol_template?:?string,specific_symbol_template?:?string,allocation_basis_points:int,effective_from:string,effective_to:?string,is_active:bool}
 * @phpstan-type ProfileInput array{
 *   profile_status:string,
 *   payout_method:string,
 *   partner_settlement_account_code:?string,
 *   cash_allocation_basis_points:int,
 *   payout_effective_on:string,
 *   secure_delivery_channel:string,
 *   identity_history:list<IdentityInput>,
 *   addresses:list<AddressInput>,
 *   contacts:list<ContactInput>,
 *   identifiers:list<IdentifierInput>,
 *   accounts:list<AccountInput>
 * }
 */
final class PayrollPersonProfileValidator
{
    private const PROFILE_STATUSES = ['legacy', 'setup', 'ready'];
    private const PAYOUT_METHODS = [
        'cash',
        'bank',
        'mixed',
        // Zápočet na účet společníka — čistá mzda se nevyplácí, ale přeúčtuje.
        // Není to platba, takže nevyžaduje ani platební účet, ani podíl hotovosti.
        PayrollPartnerSettlement::KIND,
    ];
    private const DELIVERY_CHANNELS = ['portal', 'paper'];
    private const ADDRESS_TYPES = ['residence', 'mailing'];
    private const CONTACT_TYPES = ['email', 'phone'];
    private const IDENTIFIER_TYPES = [
        'birth_number',
        'ecp',
        'vcp',
        'foreign_tax_identifier',
        'health_insurance_number',
    ];

    public function __construct(
        private readonly IbanValidator $ibanValidator,
        private readonly CzechBankAccountValidator $czechBankAccountValidator,
    ) {}

    /**
     * @param array<string,mixed> $input
     * @return ProfileInput
     */
    public function validate(array $input): array
    {
        try {
            return $this->validateInput($input);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException(self::humanize($e->getMessage()), 0, $e);
        }
    }

    private const COLLECTION_LABELS = [
        'identity_history' => 'Jméno a identita',
        'addresses' => 'Adresa',
        'contacts' => 'Kontakt',
        'identifiers' => 'Identifikátor',
        'accounts' => 'Bankovní účet',
        'payout_rules' => 'Pravidlo výplaty',
    ];

    private const FIELD_LABELS = [
        'street_line' => 'ulice a číslo',
        'city' => 'obec',
        'postal_code' => 'PSČ',
        'country_code' => 'stát',
        'effective_from' => 'platí od',
        'effective_to' => 'platí do',
        'value' => 'hodnota',
        'label' => 'název',
        'bank_account' => 'číslo účtu',
        'full_name' => 'jméno',
        'birth_date' => 'datum narození',
        'birth_place' => 'místo narození',
        'birth_country_code' => 'stát narození',
        'citizenship_country_code' => 'státní občanství',
        'sex' => 'pohlaví',
        'title_prefix' => 'titul před jménem',
        'title_suffix' => 'titul za jménem',
    ];

    /**
     * Hláška validace jde až k účetní — „addresses.0.street_line" jí nic neřekne.
     * Cestu k poli na začátku hlášky převede na „Adresa 1: ulice a číslo".
     */
    public static function humanize(string $message): string
    {
        return (string) preg_replace_callback(
            '/^([a-z_]+)\.(\d+)(?:\.([a-z_]+))?/',
            static function (array $m): string {
                $collection = self::COLLECTION_LABELS[$m[1]] ?? null;
                if ($collection === null) {
                    return $m[0];
                }
                $label = $collection . ' ' . ((int) $m[2] + 1);
                if (($m[3] ?? '') !== '') {
                    $label .= ': ' . (self::FIELD_LABELS[$m[3]] ?? $m[3]);
                }
                return $label;
            },
            $message,
        );
    }

    /**
     * @param array<string,mixed> $input
     * @return ProfileInput
     */
    private function validateInput(array $input): array
    {
        $identityHistory = $this->identityHistory($input['identity_history'] ?? []);
        $addresses = $this->addresses($input['addresses'] ?? []);
        $contacts = $this->contacts($input['contacts'] ?? []);
        $identifiers = $this->identifiers($input['identifiers'] ?? []);
        $accounts = $this->accounts($input['accounts'] ?? []);

        // Mazané řádky do překryvu nepatří — v uložené kartě po nich nic
        // nezůstane, takže by kontrola hlásila konflikt s něčím, co zaniká.
        $identityIntervals = [];
        foreach ($identityHistory as $row) {
            if ($row['delete']) {
                continue;
            }
            $identityIntervals[] = [
                'group' => 'identity',
                'effective_from' => $row['effective_from'],
                'effective_to' => $row['effective_to'],
            ];
        }
        $addressIntervals = [];
        foreach ($addresses as $row) {
            if ($row['delete']) {
                continue;
            }
            $addressIntervals[] = [
                'group' => $row['address_type'],
                'effective_from' => $row['effective_from'],
                'effective_to' => $row['effective_to'],
            ];
        }
        $this->assertNoIntervalOverlap($identityIntervals);
        $this->assertNoIntervalOverlap($addressIntervals);

        $payoutMethod = $this->enum(
            $input['payout_method'] ?? null,
            self::PAYOUT_METHODS,
            'payout_method',
        );

        return [
            'profile_status' => $this->enum(
                $input['profile_status'] ?? null,
                self::PROFILE_STATUSES,
                'profile_status',
            ),
            'payout_method' => $payoutMethod,
            'partner_settlement_account_code' => $this->partnerSettlementAccountCode(
                $input['partner_settlement_account_code'] ?? null,
                $payoutMethod,
            ),
            'cash_allocation_basis_points' => $this->integer(
                $input['cash_allocation_basis_points'] ?? null,
                'cash_allocation_basis_points',
                0,
                10000,
            ),
            'payout_effective_on' => $this->date(
                $input['payout_effective_on'] ?? null,
                'payout_effective_on',
            ),
            'secure_delivery_channel' => $this->enum(
                $input['secure_delivery_channel'] ?? null,
                self::DELIVERY_CHANNELS,
                'secure_delivery_channel',
            ),
            'identity_history' => $identityHistory,
            'addresses' => $addresses,
            'contacts' => $contacts,
            'identifiers' => $identifiers,
            'accounts' => $accounts,
        ];
    }

    /**
     * Účet zápočtu je povinný právě u payout_method = partner_settlement a u
     * ostatních způsobů výplaty nesmí být vyplněný — jinak by karta nesla mrtvý
     * účet, který by při přepnutí zpět na zápočet tiše ožil.
     */
    private function partnerSettlementAccountCode(
        mixed $value,
        string $payoutMethod,
    ): ?string {
        if ($payoutMethod !== PayrollPartnerSettlement::KIND) {
            if ($value !== null && $value !== '') {
                throw new \InvalidArgumentException(
                    'partner_settlement_account_code smí být vyplněný jen u zápočtu na účet společníka.'
                );
            }

            return null;
        }

        return PayrollPartnerSettlement::accountCode(
            $value,
            'partner_settlement_account_code',
        );
    }

    /** @return list<IdentityInput> */
    private function identityHistory(mixed $value): array
    {
        $rows = $this->list($value, 'identity_history');
        $result = [];
        foreach ($rows as $index => $row) {
            $path = "identity_history.{$index}";
            $id = $this->optionalId($row['id'] ?? null, "identity_history.{$index}.id");
            if ($this->deletion($row, $path, $id)) {
                $result[] = $this->deletedIdentity((int) $id);
                continue;
            }
            $birthSurnamePresent = array_key_exists('birth_surname', $row)
                && $row['birth_surname'] !== null;
            $birthSurname = $birthSurnamePresent
                ? $this->nullableText(
                    $row['birth_surname'],
                    "identity_history.{$index}.birth_surname",
                    191,
                )
                : null;
            $birthSurnameSourceId = $this->optionalId(
                $row['birth_surname_source_id'] ?? null,
                "identity_history.{$index}.birth_surname_source_id",
            );
            if ($birthSurnamePresent && $birthSurnameSourceId !== null) {
                throw new \InvalidArgumentException(
                    "identity_history.{$index} nesmí současně zadat rodné příjmení a jeho zdroj."
                );
            }
            if ($birthSurname !== null) {
                $this->rejectMaskPlaceholder(
                    $birthSurname,
                    "identity_history.{$index}.birth_surname",
                );
            }
            $birthDatePresent = array_key_exists('birth_date', $row);
            $birthDate = $birthDatePresent
                ? $this->nullableDate($row['birth_date'], "{$path}.birth_date")
                : null;
            if ($birthDate !== null && $birthDate > date('Y-m-d')) {
                throw new \InvalidArgumentException(
                    "{$path}.birth_date nesmí být v budoucnosti."
                );
            }
            $result[] = [
                'id' => $id,
                'delete' => false,
                'full_name' => $this->text(
                    $row['full_name'] ?? null,
                    "identity_history.{$index}.full_name",
                    191,
                ),
                // NULL smí projít, protože sloupce jsou nullable od migrace 1272
                // a starší verze identity strukturované jméno prostě nemají.
                // Zákon jméno vyžaduje v `full_name` (to povinné zůstává);
                // rozdělené jméno chce až PREZEC/hromadné oznámení, a to si
                // vynucuje vlastní kontrola nad AKTUÁLNÍ verzí. Tvrdá povinnost
                // tady odmítala uložit celou kartu kvůli historickému řádku,
                // který formulář ani neukazuje.
                'first_name' => $this->nullableText(
                    $row['first_name'] ?? null,
                    "identity_history.{$index}.first_name",
                    96,
                ),
                'last_name' => $this->nullableText(
                    $row['last_name'] ?? null,
                    "identity_history.{$index}.last_name",
                    96,
                ),
                'title_prefix_present' => array_key_exists('title_prefix', $row),
                'title_prefix' => array_key_exists('title_prefix', $row)
                    ? $this->nullableText($row['title_prefix'], "{$path}.title_prefix", 64)
                    : null,
                'title_suffix_present' => array_key_exists('title_suffix', $row),
                'title_suffix' => array_key_exists('title_suffix', $row)
                    ? $this->nullableText($row['title_suffix'], "{$path}.title_suffix", 64)
                    : null,
                'birth_surname_present' => $birthSurnamePresent,
                'birth_surname' => $birthSurname,
                'birth_surname_source_id' => $birthSurnameSourceId,
                'birth_date_present' => $birthDatePresent,
                'birth_date' => $birthDate,
                'birth_place_present' => array_key_exists('birth_place', $row),
                'birth_place' => array_key_exists('birth_place', $row)
                    ? $this->nullableText($row['birth_place'], "{$path}.birth_place", 128)
                    : null,
                'birth_country_code_present' => array_key_exists('birth_country_code', $row),
                'birth_country_code' => array_key_exists('birth_country_code', $row)
                    ? $this->nullableCountryCode($row['birth_country_code'], "{$path}.birth_country_code")
                    : null,
                'citizenship_country_code_present' => array_key_exists('citizenship_country_code', $row),
                'citizenship_country_code' => array_key_exists('citizenship_country_code', $row)
                    ? $this->nullableCountryCode(
                        $row['citizenship_country_code'],
                        "{$path}.citizenship_country_code",
                        citizenship: true,
                    )
                    : null,
                'sex_present' => array_key_exists('sex', $row),
                'sex' => array_key_exists('sex', $row)
                    ? $this->nullableEnum(
                        $row['sex'],
                        ['female', 'male', 'unspecified'],
                        "{$path}.sex",
                    )
                    : null,
                'effective_from' => $this->date(
                    $row['effective_from'] ?? null,
                    "identity_history.{$index}.effective_from",
                ),
                'effective_to' => $this->nullableDate(
                    $row['effective_to'] ?? null,
                    "identity_history.{$index}.effective_to",
                ),
            ];
            $this->assertInterval($result[array_key_last($result)], "identity_history.{$index}");
            $this->assertSubmittableNames($result[array_key_last($result)]);
            /*
             * Účinnost SMÍ být v budoucnu.
             *
             * Zákaz tu byl kvůli tomu, aby „aktuální" verze zůstala ta dnešní —
             * jenže to zařizuje čtecí cesta (`effectiveName()` a
             * `synchronizeCurrentLegacyIdentity()` berou verzi platnou DNES),
             * takže budoucí řádek nic nerozbije. Zákaz naopak odmítal uložit
             * skutečnost, kterou uživatel ví dopředu a zákon ji vyžaduje
             * ohlásit — svatbu k 1. dni příštího měsíce — a nutil ho vracet se
             * k tomu „až to nastane". Nedodržený slib je horší než budoucí
             * řádek.
             */
        }

        return $result;
    }

    /**
     * Jméno, příjmení a rodné příjmení verze, která platí dnes nebo začne
     * platit, jdou do měsíčního hlášení a registrací ČSSZ a jejich XSD je omezuje
     * na znaky {@see PayrollSubmissionPersonName}. Uzavřená historická verze se
     * nekontroluje: kvůli řádku, který formulář ani neukazuje, se karta uložit
     * nesmí odmítnout.
     *
     * @param IdentityInput $identity
     */
    private function assertSubmittableNames(array $identity): void
    {
        if ($identity['effective_to'] !== null && $identity['effective_to'] < date('Y-m-d')) {
            return;
        }
        PayrollSubmissionPersonName::assertPersonNames(
            $identity['first_name'],
            $identity['last_name'],
            $identity['birth_surname'],
        );
    }

    /**
     * Řádek označený ke smazání.
     *
     * `delete` bez `id` nedává smysl — neuložený řádek uživatel odstraní
     * z formuláře. Říká se to větou, ne mlčením: tichý `continue` by vypadal
     * jako smazání, které proběhlo.
     *
     * @param array<string,mixed> $row
     */
    private function deletion(array $row, string $path, ?int $id): bool
    {
        $delete = $row['delete'] ?? false;
        if (!is_bool($delete)) {
            throw new \InvalidArgumentException("{$path}.delete musí být boolean.");
        }
        if ($delete && $id === null) {
            throw new \InvalidArgumentException(
                "{$path}: smazat jde jen uložený záznam, nový stačí odebrat z formuláře."
            );
        }

        return $delete;
    }

    /** @return IdentityInput */
    private function deletedIdentity(int $id): array
    {
        return [
            'id' => $id,
            'delete' => true,
            'full_name' => '-',
            'first_name' => null,
            'last_name' => null,
            'title_prefix_present' => false,
            'title_prefix' => null,
            'title_suffix_present' => false,
            'title_suffix' => null,
            'birth_surname_present' => false,
            'birth_surname' => null,
            'birth_surname_source_id' => null,
            'birth_date_present' => false,
            'birth_date' => null,
            'birth_place_present' => false,
            'birth_place' => null,
            'birth_country_code_present' => false,
            'birth_country_code' => null,
            'citizenship_country_code_present' => false,
            'citizenship_country_code' => null,
            'sex_present' => false,
            'sex' => null,
            'effective_from' => '1970-01-01',
            'effective_to' => null,
        ];
    }

    /** @return list<AddressInput> */
    private function addresses(mixed $value): array
    {
        $rows = $this->list($value, 'addresses');
        $result = [];
        foreach ($rows as $index => $row) {
            $id = $this->optionalId($row['id'] ?? null, "addresses.{$index}.id");
            if ($this->deletion($row, "addresses.{$index}", $id)) {
                $result[] = [
                    'id' => $id,
                    'delete' => true,
                    'address_type' => 'residence',
                    'address_present' => false,
                    'street_line' => null,
                    'city' => null,
                    'postal_code' => null,
                    'country_code' => null,
                    'effective_from' => '1970-01-01',
                    'effective_to' => null,
                ];
                continue;
            }
            $addressKeys = ['street_line', 'city', 'postal_code', 'country_code'];
            $presentCount = count(array_filter(
                $addressKeys,
                static fn (string $key): bool => array_key_exists($key, $row),
            ));
            if ($presentCount !== 0 && $presentCount !== count($addressKeys)) {
                // Vyjmenovat, co chybí — jinak zbývá hádat, která ze čtyř
                // částí adresy se v požadavku neobjevila.
                $missing = array_values(array_filter(
                    $addressKeys,
                    static fn (string $key): bool => !array_key_exists($key, $row),
                ));
                throw new \InvalidArgumentException(sprintf(
                    'addresses.%d: při změně adresy musí být poslané všechny její části'
                    . ' (%s). Chybí: %s.',
                    $index,
                    implode(', ', $addressKeys),
                    implode(', ', $missing),
                ));
            }
            $addressPresent = $presentCount === count($addressKeys);
            if ($id === null && !$addressPresent) {
                throw new \InvalidArgumentException("Nová adresa vyžaduje všechny části adresy.");
            }
            $street = $addressPresent
                ? $this->text($row['street_line'], "addresses.{$index}.street_line", 255)
                : null;
            $city = $addressPresent
                ? $this->text($row['city'], "addresses.{$index}.city", 128)
                : null;
            $countryCode = $addressPresent
                ? $this->countryCode($row['country_code'], "addresses.{$index}.country_code")
                : null;
            // Zahraniční adresa nemusí PSČ mít (např. ukrajinská adresa převzatá bez PSČ);
            // česká ano. Podání ČSSZ, které PSČ vyžaduje, ho chybějící ohlásí samo.
            $postalCode = $addressPresent
                ? ($countryCode !== 'CZ' && is_string($row['postal_code']) && trim($row['postal_code']) === ''
                    ? ''
                    : $this->text($row['postal_code'], "addresses.{$index}.postal_code", 24))
                : null;
            foreach ([$street, $city, $postalCode] as $addressPart) {
                if ($addressPart !== null) {
                    $this->rejectMaskPlaceholder($addressPart, "addresses.{$index}");
                }
            }
            $result[] = [
                'id' => $id,
                'delete' => false,
                'address_type' => $this->enum(
                    $row['address_type'] ?? null,
                    self::ADDRESS_TYPES,
                    "addresses.{$index}.address_type",
                ),
                'address_present' => $addressPresent,
                'street_line' => $street,
                'city' => $city,
                'postal_code' => $postalCode,
                'country_code' => $countryCode,
                'effective_from' => $this->date(
                    $row['effective_from'] ?? null,
                    "addresses.{$index}.effective_from",
                ),
                'effective_to' => $this->nullableDate(
                    $row['effective_to'] ?? null,
                    "addresses.{$index}.effective_to",
                ),
            ];
            // Ohlášené stěhování k budoucímu datu je běžný a legitimní zápis;
            // zákaz budoucí účinnosti ho odmítal uložit. Viz identityHistory().
            $this->assertInterval($result[array_key_last($result)], "addresses.{$index}");
        }

        return $result;
    }

    /** @return list<ContactInput> */
    private function contacts(mixed $value): array
    {
        $rows = $this->list($value, 'contacts');
        $result = [];
        $primary = [];
        foreach ($rows as $index => $row) {
            $id = $this->optionalId($row['id'] ?? null, "contacts.{$index}.id");
            if ($this->deletion($row, "contacts.{$index}", $id)) {
                $result[] = [
                    'id' => $id,
                    'delete' => true,
                    'contact_type' => 'email',
                    'value' => null,
                    'is_primary' => false,
                    'is_active' => false,
                ];
                continue;
            }
            $type = $this->enum(
                $row['contact_type'] ?? null,
                self::CONTACT_TYPES,
                "contacts.{$index}.contact_type",
            );
            $contactValue = array_key_exists('value', $row)
                ? $this->nullableText($row['value'], "contacts.{$index}.value", 191)
                : null;
            if ($id === null && $contactValue === null) {
                throw new \InvalidArgumentException("Nový kontakt vyžaduje hodnotu.");
            }
            if ($contactValue !== null) {
                $this->rejectMaskPlaceholder($contactValue, "contacts.{$index}.value");
                if ($type === 'email' && filter_var($contactValue, FILTER_VALIDATE_EMAIL) === false) {
                    throw new \InvalidArgumentException("contacts.{$index}.value není platný e-mail.");
                }
                if ($type === 'phone' && preg_match('/^\+?[0-9][0-9 ()\/.-]{4,39}$/', $contactValue) !== 1) {
                    throw new \InvalidArgumentException("contacts.{$index}.value není platný telefon.");
                }
            }
            $isPrimary = $this->boolean($row['is_primary'] ?? false, "contacts.{$index}.is_primary");
            $isActive = $this->boolean($row['is_active'] ?? true, "contacts.{$index}.is_active");
            if ($isPrimary && $isActive) {
                if (isset($primary[$type])) {
                    throw new \InvalidArgumentException("Kontakty typu {$type} mají více aktivních primárních hodnot.");
                }
                $primary[$type] = true;
            }
            $result[] = [
                'id' => $id,
                'delete' => false,
                'contact_type' => $type,
                'value' => $contactValue,
                'is_primary' => $isPrimary,
                'is_active' => $isActive,
            ];
        }

        return $result;
    }

    /** @return list<IdentifierInput> */
    private function identifiers(mixed $value): array
    {
        $rows = $this->list($value, 'identifiers');
        $result = [];
        $types = [];
        foreach ($rows as $index => $row) {
            $type = $this->enum(
                $row['identifier_type'] ?? null,
                self::IDENTIFIER_TYPES,
                "identifiers.{$index}.identifier_type",
            );
            if (isset($types[$type])) {
                throw new \InvalidArgumentException("Identifikátor typu {$type} je v požadavku vícekrát.");
            }
            $types[$type] = true;
            $id = $this->optionalId($row['id'] ?? null, "identifiers.{$index}.id");
            if ($this->deletion($row, "identifiers.{$index}", $id)) {
                $result[] = ['id' => $id, 'delete' => true, 'identifier_type' => $type, 'value' => null];
                continue;
            }
            $plaintext = $this->nullableText(
                $row['value'] ?? null,
                "identifiers.{$index}.value",
                191,
            );
            if ($id === null && $plaintext === null) {
                throw new \InvalidArgumentException("Nový identifikátor {$type} vyžaduje hodnotu.");
            }
            if ($plaintext !== null) {
                $plaintext = $this->normalizeIdentifier($plaintext, $type);
            }
            $result[] = [
                'id' => $id,
                'delete' => false,
                'identifier_type' => $type,
                'value' => $plaintext,
            ];
        }

        return $result;
    }

    /** @return list<AccountInput> */
    private function accounts(mixed $value): array
    {
        $rows = $this->list($value, 'accounts');
        $result = [];
        foreach ($rows as $index => $row) {
            $id = $this->optionalId($row['id'] ?? null, "accounts.{$index}.id");
            if ($this->deletion($row, "accounts.{$index}", $id)) {
                $result[] = [
                    'id' => $id,
                    'delete' => true,
                    'label' => '-',
                    'bank_account' => null,
                    'allocation_basis_points' => 0,
                    'effective_from' => '1970-01-01',
                    'effective_to' => null,
                    'is_active' => false,
                ];
                continue;
            }
            $plaintext = $this->nullableText(
                $row['bank_account'] ?? null,
                "accounts.{$index}.bank_account",
                191,
            );
            if ($id === null && $plaintext === null) {
                throw new \InvalidArgumentException("Nový bankovní účet vyžaduje bank_account.");
            }
            if ($plaintext !== null) {
                $plaintext = $this->normalizeBankAccount($plaintext);
            }
            $result[] = [
                'id' => $id,
                'delete' => false,
                'label' => $this->text($row['label'] ?? null, "accounts.{$index}.label", 128),
                'bank_account' => $plaintext,
                ...(array_key_exists('variable_symbol_template', $row)
                    ? ['variable_symbol_template' => $this->nullableText($row['variable_symbol_template'], "accounts.{$index}.variable_symbol_template", 80)]
                    : []),
                ...(array_key_exists('specific_symbol_template', $row)
                    ? ['specific_symbol_template' => $this->nullableText($row['specific_symbol_template'], "accounts.{$index}.specific_symbol_template", 80)]
                    : []),
                'allocation_basis_points' => $this->integer(
                    $row['allocation_basis_points'] ?? 10000,
                    "accounts.{$index}.allocation_basis_points",
                    0,
                    10000,
                ),
                'effective_from' => $this->date(
                    $row['effective_from'] ?? null,
                    "accounts.{$index}.effective_from",
                ),
                'effective_to' => $this->nullableDate(
                    $row['effective_to'] ?? null,
                    "accounts.{$index}.effective_to",
                ),
                'is_active' => $this->boolean($row['is_active'] ?? true, "accounts.{$index}.is_active"),
            ];
            $this->assertInterval($result[array_key_last($result)], "accounts.{$index}");
        }

        return $result;
    }

    /** @param list<array{group:string,effective_from:string,effective_to:?string}> $rows */
    private function assertNoIntervalOverlap(array $rows): void
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['group']][] = $row;
        }
        foreach ($grouped as $groupName => $items) {
            usort(
                $items,
                static fn (array $left, array $right): int =>
                    strcmp($left['effective_from'], $right['effective_from']),
            );
            $previousTo = null;
            foreach ($items as $index => $item) {
                $from = $item['effective_from'];
                if ($index > 0 && ($previousTo === null || $from <= $previousTo)) {
                    throw new \InvalidArgumentException("Intervaly {$groupName} se překrývají.");
                }
                $previousTo = $item['effective_to'];
            }
        }
    }

    /** @param array{effective_from:string,effective_to:?string} $row */
    private function assertInterval(array $row, string $path): void
    {
        if ($row['effective_to'] !== null
            && $row['effective_to'] < $row['effective_from']
        ) {
            throw new \InvalidArgumentException("{$path}.effective_to nesmí být před effective_from.");
        }
    }

    /** @return list<array<string,mixed>> */
    private function list(mixed $value, string $path): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \InvalidArgumentException("{$path} musí být pole.");
        }
        $result = [];
        foreach ($value as $index => $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException("{$path}.{$index} musí být objekt.");
            }
            $normalized = [];
            foreach ($row as $key => $cell) {
                if (!is_string($key)) {
                    throw new \InvalidArgumentException("{$path}.{$index} musí být objekt.");
                }
                $normalized[$key] = $cell;
            }
            $result[] = $normalized;
        }

        return $result;
    }

    private function text(mixed $value, string $path, int $maxLength): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException("{$path} musí být řetězec.");
        }
        $normalized = trim($value);
        if ($normalized === '' || mb_strlen($normalized, 'UTF-8') > $maxLength) {
            throw new \InvalidArgumentException("{$path} je prázdné nebo příliš dlouhé.");
        }
        if (preg_match('/[\x00-\x1F\x7F]/u', $normalized) === 1) {
            throw new \InvalidArgumentException("{$path} obsahuje řídicí znak.");
        }

        return $normalized;
    }

    private function nullableText(mixed $value, string $path, int $maxLength): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->text($value, $path, $maxLength);
    }

    /** @param list<string> $allowed */
    private function enum(mixed $value, array $allowed, string $path): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            // Vypsat přípustné hodnoty. Bez nich hláška říká jen „je to
            // špatně" a nezbývá než hádat, co se sem má poslat — u chybějícího
            // pole dokonce obviňuje hodnotu, kterou nikdo neposlal.
            throw new \InvalidArgumentException(sprintf(
                '%s %s. Přípustné hodnoty: %s.',
                $path,
                $value === null || $value === '' ? 'je povinné' : 'má nepodporovanou hodnotu',
                implode(', ', $allowed),
            ));
        }

        return $value;
    }

    private function integer(mixed $value, string $path, int $minimum, int $maximum): int
    {
        $validated = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum, 'max_range' => $maximum],
        ]);
        if (!is_int($validated)) {
            throw new \InvalidArgumentException("{$path} musí být celé číslo {$minimum}–{$maximum}.");
        }

        return $validated;
    }

    private function optionalId(mixed $value, string $path): ?int
    {
        if ($value === null) {
            return null;
        }

        return $this->integer($value, $path, 1, PHP_INT_MAX);
    }

    private function boolean(mixed $value, string $path): bool
    {
        if (!is_bool($value)) {
            throw new \InvalidArgumentException("{$path} musí být boolean.");
        }

        return $value;
    }

    private function date(mixed $value, string $path): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException("{$path} musí být datum YYYY-MM-DD.");
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException("{$path} musí být platné datum YYYY-MM-DD.");
        }

        return $value;
    }

    private function nullableDate(mixed $value, string $path): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->date($value, $path);
    }

    private function countryCode(mixed $value, string $path, bool $citizenship = false): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z]{2}$/', $value) !== 1) {
            throw new \InvalidArgumentException("{$path} musí být dvoupísmenný kód země.");
        }
        $value = strtoupper($value);
        $valid = $citizenship
            ? PayrollRegistrationCodebooks::isCitizenship($value)
            : PayrollRegistrationCodebooks::isCountry($value);
        if (!$valid) {
            throw new \InvalidArgumentException("{$path}: kód státu „{$value}\" není v číselníku států. Vyberte stát z nabídky.");
        }

        return $value;
    }

    /** @param list<string> $allowed */
    private function nullableEnum(mixed $value, array $allowed, string $path): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->enum($value, $allowed, $path);
    }

    private function nullableCountryCode(mixed $value, string $path, bool $citizenship = false): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->countryCode($value, $path, $citizenship);
    }

    private function rejectMaskPlaceholder(string $value, string $path): void
    {
        if (str_contains($value, '•') || preg_match('/\*{3,}/u', $value) === 1) {
            throw new \InvalidArgumentException("{$path} nesmí obsahovat maskovanou hodnotu.");
        }
    }

    private function normalizeIdentifier(string $value, string $type): string
    {
        $this->rejectMaskPlaceholder($value, 'identifier.value');
        $compact = strtoupper((string) preg_replace('/\s+/', '', trim($value)));

        return match ($type) {
            'birth_number' => $this->normalizeBirthNumber($compact),
            'ecp' => $this->numericIdentifier($compact, 'EČP', 9, 10),
            'vcp' => PayrollVcp::normalize($compact),
            'foreign_tax_identifier' => $this->foreignTaxIdentifier($compact),
            // Číslo z průkazu pojištěnce nebo z oznámení zdravotní pojišťovny;
            // `cisloPojistenceTyp` v HOZ XSD připouští 9 nebo 10 číslic.
            'health_insurance_number' => $this->numericIdentifier(
                str_replace('/', '', $compact),
                'Číslo pojištěnce zdravotní pojišťovny',
                9,
                10,
            ),
            default => throw new \InvalidArgumentException('Typ identifikátoru není podporovaný.'),
        };
    }

    private function normalizeBirthNumber(string $value): string
    {
        return CzechBirthNumber::normalize($value);
    }

    private function numericIdentifier(
        string $value,
        string $label,
        int $minimumLength,
        int $maximumLength,
    ): string
    {
        if (preg_match(
            '/^\d{' . $minimumLength . ',' . $maximumLength . '}$/',
            $value,
        ) !== 1) {
            $length = $minimumLength === $maximumLength
                ? (string) $minimumLength
                : "{$minimumLength} až {$maximumLength}";
            throw new \InvalidArgumentException(
                "{$label} musí obsahovat {$length} číslic."
            );
        }

        return $value;
    }

    private function foreignTaxIdentifier(string $value): string
    {
        if (preg_match('/^[A-Z]{2}:[A-Z0-9][A-Z0-9.\/-]{2,29}$/', $value) !== 1) {
            throw new \InvalidArgumentException(
                'Zahraniční daňový identifikátor musí mít formát CC:HODNOTA.'
            );
        }

        return $value;
    }

    /**
     * Výplatní účet osoby: IBAN, nebo český účet předčíslí-číslo/kód banky.
     * Veřejné, aby import podkladů kontroloval účet stejným pravidlem jako karta.
     */
    public function normalizeBankAccount(string $raw): string
    {
        $this->rejectMaskPlaceholder($raw, 'bank_account');
        $value = strtoupper(trim($raw));
        $compact = (string) preg_replace('/\s+/', '', $value);
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $compact) === 1) {
            if (!$this->ibanValidator->isValid($compact)) {
                throw new \InvalidArgumentException('IBAN není platný.');
            }
            return $compact;
        }

        return $this->czechBankAccountValidator->normalize($compact);
    }
}
