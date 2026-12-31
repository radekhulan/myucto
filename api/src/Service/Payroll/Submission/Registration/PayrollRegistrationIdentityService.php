<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Registration;

use MyInvoice\Repository\Payroll\PayrollRegistrationIdentityRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionCalendar;
use MyInvoice\Service\Payroll\Security\PayrollRevealPurpose;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveData;
use MyInvoice\Service\Payroll\Security\PayrollSensitiveField;
use MyInvoice\Service\Payroll\SocialInsurance\PayrollExpectedParticipation;

final readonly class PayrollRegistrationIdentityService
{
    private const ENVIRONMENTS = ['production', 'test'];
    private const TASK_KINDS = [
        'person_identity',
        'employment_external_id',
    ];
    private const SOURCE_KINDS = [
        'trusted_receipt',
        'verified_manual_import',
    ];

    /**
     * Opakované věty. Účetní čte tutéž situaci na pěti obrazovkách, tak ať
     * dostane pokaždé týž text a nehádá, jestli jde o jinou chybu.
     */
    private const EMPLOYMENT_NOT_FOUND =
        'Pracovní vztah v téhle firmě neexistuje. Nejspíš došlo ke smazání '
        . 'nebo přesunu. Vraťte se na přehled osob a otevřete vztah znovu.';
    private const RECEIPT_UNTRUSTED =
        'Protokol o přijetí od ČSSZ, ze kterého se identifikátor přebírá, '
        . 'není mezi ověřenými protokoly téhle firmy. Zkontrolujte, že jste '
        . 've stejném prostředí (ostré, nebo testovací) a že je protokol '
        . 'načtený.';
    private const REOPEN_FORM =
        'Zavřete formulář a otevřete ho znovu.';
    private const EMPLOYMENT_FOREIGN =
        'Pracovní vztah patří jiné osobě nebo jiné firmě, než na kterou '
        . 'registrace míří. Vraťte se na přehled osob a otevřete vztah znovu.';
    private const DATE_OUTSIDE_EMPLOYMENT =
        'Rozhodné datum leží mimo dobu trvání pracovního vztahu. Zvolte den '
        . 'mezi nástupem a skončením vztahu, nebo opravte období na kartě '
        . 'pracovního vztahu.';
    private const UNRESOLVED_IDENTITY =
        'Osoba má u ČSSZ rozpracované ztotožnění. Nejdřív ztotožnění '
        . 'dokončete na kartě pracovního vztahu, teprve pak půjde podání '
        . 'odeslat. Jinak by údaje odešly na cizí osobu.';

    public function __construct(
        private PayrollRegistrationIdentityRepository $repository,
        private PayrollSensitiveData $sensitiveData,
        private PayrollRulesetProvider $rulesets,
        private ActivityLogger $activity,
    ) {}

    /**
     * Zdroje návrhu A1 doplněné o rozhodný příjem k rozhodnému dni: podle
     * něj návrh u DPČ pozná zaměstnání malého rozsahu (REGZEC `sme`).
     *
     * @return array<string,mixed>
     */
    private function a1DraftSources(
        int $supplierId,
        int $employeeId,
        int $employmentId,
        string $onDate,
    ): array {
        $sources = $this->repository->a1DraftSources(
            $supplierId,
            $employeeId,
            $employmentId,
            $onDate,
        );
        if (is_array($sources['terms'] ?? null)) {
            $sources['terms']['small_scale_threshold_minor'] =
                PayrollExpectedParticipation::smallScaleThreshold($this->rulesets, $onDate);
        }

        return $sources;
    }

    /*
     * POZNÁMKA K \RuntimeException V TÉHLE TŘÍDĚ: hlášky o nesedícím otisku
     * proti zašifrované hodnotě zůstávají technické záměrně. Akce registrace
     * ani JMHZ je nechytají (chytají jen OutOfBounds/Domain/InvalidArgument
     * a PayrollRegistrationIdentitySnapshotException), takže nekončí v těle
     * odpovědi, ale jako obecná chyba serveru v logu. Formulovat je pro
     * účetní by zamlžilo, že jde o poškozená data, ne o její vstup.
     */

    /**
     * Interní citlivý snapshot; nesmí být vrácen běžným listovacím endpointem.
     *
     * @return array{
     *   identity:array<string,mixed>,
     *   identifiers:array{
     *     birth_number:?string,ecp:?string,vcp:?string,
     *     foreign_tax_identifier:?string
     *   },
     *   identifier_sources:array<string,array{id:int,row_version:int}>
     * }
     */
    public function sensitiveIdentityAt(
        int $supplierId,
        int $employeeId,
        string $onDate,
    ): array {
        return $this->sensitiveIdentityAtInternal(
            $supplierId,
            $employeeId,
            $onDate,
            false,
        );
    }

    /**
     * Dřívější příjmení osoby ke dni `$onDate` do atributu `name/@ona`
     * (ID 10064). Pravidlo drží jediné místo, viz
     * {@see PayrollRegistrationIdentityRepository::previousSurnames()}, ze
     * kterého čte i plná věta A1.
     */
    public function previousSurnames(
        int $supplierId,
        int $employeeId,
        string $onDate,
    ): ?string {
        $this->positive($supplierId, 'Firma');
        $this->positive($employeeId, 'Osoba');
        $this->date($onDate, 'Rozhodné datum');
        $identity = $this->repository->identityAt($supplierId, $employeeId, $onDate);
        $current = trim((string) ($identity['last_name'] ?? ''));
        if ($current === '') {
            return null;
        }

        return $this->repository->previousSurnames(
            $supplierId,
            $employeeId,
            $onDate,
            $current,
        );
    }

    /**
     * Uložený profil plus NÁVRH složený z kmenových dat. Návrh je jen
     * předvyplnění formuláře — uložit ho může výhradně saveA1Profile, a to
     * zase jen do payroll_registration_a1_profiles.
     *
     * @return array{profile:array<string,mixed>|null,draft:array<string,mixed>}
     */
    public function a1ProfileView(
        int $supplierId,
        int $employmentId,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');

        return $this->repository->transaction(function () use (
            $supplierId,
            $employmentId,
        ): array {
            $employment = $this->repository->lockEmployment(
                $supplierId,
                $employmentId,
            );
            if ($employment === null) {
                throw new \OutOfBoundsException(self::EMPLOYMENT_NOT_FOUND);
            }
            $employeeId = $employment['employee_id'];
            $stored = $this->repository->latestA1Profile(
                $supplierId,
                $employeeId,
                $employmentId,
            );
            $profile = $stored === null ? null : $this->publicA1Profile(
                $stored,
                $this->decodeA1Profile($stored),
                false,
            );
            $effectiveOn = $employment['actual_start_date']
                ?? $employment['start_date'];
            if ($effectiveOn === null) {
                /*
                 * Zůstává výjimkou: bez dne nástupu není ke kterému dni
                 * formulář sestavit ani co komu ukázat. Nic se tu neukládá,
                 * takže se ničí práce neztrácí — jen se řekne, kam jít.
                 */
                throw new \InvalidArgumentException(self::fieldMessage(
                    'employment.actual_start_on',
                    'chybí. Registrace se uzamyká právě k tomuhle dni, '
                    . 'takže bez data nástupu se formulář nedá otevřít.',
                ));
            }
            $identity = null;
            $identityError = null;
            $foreignTaxIdentifier = null;
            try {
                $sensitive = $this->sensitiveIdentityAtInternal(
                    $supplierId,
                    $employeeId,
                    $effectiveOn,
                    false,
                );
                $identity = $sensitive['identity'];
                $foreignTaxIdentifier =
                    $sensitive['identifiers']['foreign_tax_identifier'];
            } catch (\DomainException $exception) {
                $identityError = $exception->getMessage();
            }
            $draft = (new PayrollRegistrationA1DraftBuilder())->build(
                $this->a1DraftSources(
                    $supplierId,
                    $employeeId,
                    $employmentId,
                    $effectiveOn,
                ),
                $identity,
                $identityError,
                $foreignTaxIdentifier,
                $effectiveOn,
                (int) ($stored['row_version'] ?? 0),
                $profile,
                /*
                 * Rozejití s kmenovými daty má smysl hlásit jedině u snímku,
                 * který už na ČSSZ ODEŠEL — jen tam je rozdíl skutečnost
                 * („takhle jsme to podali, dnes je to jinak"), se kterou se dá
                 * něco udělat (změnové podání A3). Rozpracovaný profil žádnou
                 * historii nepředstavuje a má prostě jet podle dnešních
                 * kmenových dat, takže se u něj nehlásí nic.
                 */
                $this->repository->hasSubmittedRegistration(
                    $supplierId,
                    $employmentId,
                ),
            );
            // Formulář podle toho ukazuje „práce probíhá převážně" (10258).
            $draft['protected_labor_market'] =
                $this->repository->protectedLaborMarket($supplierId);

            return [
                'profile' => $profile,
                'draft' => $draft,
                'warnings' => $this->registrationWarnings($supplierId, $employmentId),
            ];
        });
    }

    /**
     * Kmenová data osoby a vztahu promítnutá do tvaru profilu A1 k danému dni
     * (stejný návrh, jaký dostane formulář). Detekce změn A3 porovnává tuhle
     * projekci ke dni posledního podání a k dnešku — obě strany vznikají
     * TOUTÉŽ cestou, takže rozdíl ve tvaru (adresa jedním řádkem vs. ulice
     * a číslo zvlášť) se nikdy netváří jako změna údaje.
     *
     * `null`, když k tomu dni projekci sestavit nejde (vztah ještě nebo už
     * neexistuje, chybí identita) — detekce pak kmenová data nepřekrývá.
     *
     * @return array<string,mixed>|null
     */
    public function a1MasterProjectionAt(
        int $supplierId,
        int $employmentId,
        string $onDate,
    ): ?array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->date($onDate, 'Rozhodné datum');

        return $this->repository->transaction(function () use (
            $supplierId,
            $employmentId,
            $onDate,
        ): ?array {
            $employment = $this->repository->lockEmployment(
                $supplierId,
                $employmentId,
            );
            if ($employment === null) {
                return null;
            }
            $employeeId = $employment['employee_id'];
            try {
                $sensitive = $this->sensitiveIdentityAtInternal(
                    $supplierId,
                    $employeeId,
                    $onDate,
                    false,
                );
                $draft = (new PayrollRegistrationA1DraftBuilder())->build(
                    $this->a1DraftSources(
                        $supplierId,
                        $employeeId,
                        $employmentId,
                        $onDate,
                    ),
                    $sensitive['identity'],
                    null,
                    $sensitive['identifiers']['foreign_tax_identifier'],
                    $onDate,
                    0,
                    null,
                    false,
                );
            } catch (
                \DomainException
                | \InvalidArgumentException
                | PayrollRegistrationXmlException
            ) {
                return null;
            }
            $suggested = $draft['suggested'] ?? null;

            return is_array($suggested) ? $suggested : null;
        });
    }

    /**
     * Profil A1 tak, jak ho zmrazilo podání připravené v okamžiku
     * `$preparedAt` (výchozí stav detekce změn A3). Verze uložené po odeslání
     * podání se nepřepisují, takže je tahle verze pořád v evidenci.
     *
     * @return array<string,mixed>|null
     */
    public function a1ProfileAsSubmitted(
        int $supplierId,
        int $employmentId,
        string $preparedAt,
    ): ?array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        $stored = $this->repository->a1ProfileAsOf(
            $supplierId,
            $employmentId,
            $preparedAt,
        );

        return $stored === null ? null : $this->publicA1Profile(
            $stored,
            $this->decodeA1Profile($stored),
            false,
        );
    }

    /**
     * Profil A1 tak, jak s ním byl vztah přihlášen (první přihláška REGZEC
     * A1). Podle něj se pozná, co ČSSZ o vztahu ví „od počátku".
     *
     * @return array<string,mixed>|null
     */
    public function a1ProfileAsRegistered(
        int $supplierId,
        string $environment,
        int $employmentId,
    ): ?array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->environment($environment);
        $stored = $this->repository->a1ProfileAsRegistered(
            $supplierId,
            $environment,
            $employmentId,
        );

        return $stored === null ? null : $this->publicA1Profile(
            $stored,
            $this->decodeA1Profile($stored),
            false,
        );
    }

    /**
     * Poslední OVĚŘENÁ verze profilu.
     *
     * Detekce změn z ní zakládá povinnosti s běžící lhůtou, takže se nesmí
     * dívat na rozpracovanou verzi: nedopsaný koncept vypadá jako hromada
     * změn proti podanému stavu a účetní by dostala lhůty na změny, které
     * nikdo neudělal.
     *
     * @return array<string,mixed>|null
     */
    public function a1Profile(
        int $supplierId,
        int $employmentId,
    ): ?array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');

        return $this->repository->transaction(function () use (
            $supplierId,
            $employmentId,
        ): ?array {
            $employment = $this->repository->lockEmployment(
                $supplierId,
                $employmentId,
            );
            if ($employment === null) {
                throw new \OutOfBoundsException(self::EMPLOYMENT_NOT_FOUND);
            }
            $stored = $this->repository->latestA1Profile(
                $supplierId,
                $employment['employee_id'],
                $employmentId,
                false,
                true,
            );

            return $stored === null ? null : $this->publicA1Profile(
                $stored,
                $this->decodeA1Profile($stored),
                false,
            );
        });
    }

    /**
     * Uloží profil VŽDY, i neúplný.
     *
     * Formulář A1 má přes stovku polí a část se dopisuje jinde na kartě osoby.
     * Dokud jedno prázdné pole odmítalo celý zápis, účetní odcházela údaj
     * doplnit a hodinu práce nechala v prohlížeči. Úplnost se proto vynucuje
     * až tam, kde z profilu vzniká podání (`preview`/`prepare` staví přísný
     * snímek), a tady se jen řekne, co ještě chybí.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function saveA1Profile(
        int $supplierId,
        int $employmentId,
        array $input,
        ?int $createdBy,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        /*
         * Verzi ani den zmrazení účetní nikam nepíše — formulář je posílá
         * zpátky z toho, co si při otevření načetl. Když chybí nebo mají
         * cizí tvar, není to nevyplněný údaj, ale rozbitý stav okna: sebrat
         * to do `problems` by předstíralo uložení, které nemá kam zapsat.
         */
        $expectedVersion = $input['row_version'] ?? null;
        if (!is_int($expectedVersion) || $expectedVersion < 0) {
            throw new \InvalidArgumentException(
                'Formulář registrace poslal poškozený údaj o verzi profilu, '
                . 'takže se uložení nedá bezpečně provést. '
                . self::REOPEN_FORM . ' (row_version)',
            );
        }
        $effectiveOn = $input['effective_on'] ?? null;
        if (!is_string($effectiveOn)) {
            throw new \InvalidArgumentException(
                'Formulář registrace neposlal den, ke kterému se profil '
                . 'zmrazuje. ' . self::REOPEN_FORM . ' (effective_on)',
            );
        }
        $this->date($effectiveOn, 'Den, ke kterému se registrace uzamyká,');
        unset($input['row_version'], $input['created_at'], $input['reference_hash']);

        return $this->repository->transaction(function () use (
            $supplierId,
            $employmentId,
            $input,
            $effectiveOn,
            $expectedVersion,
            $createdBy,
        ): array {
            $employment = $this->repository->lockEmployment(
                $supplierId,
                $employmentId,
            );
            if ($employment === null) {
                throw new \OutOfBoundsException(self::EMPLOYMENT_NOT_FOUND);
            }
            $employeeId = $employment['employee_id'];
            $registrationOn = $employment['actual_start_date']
                ?? $employment['start_date'];
            if ($registrationOn !== $effectiveOn) {
                /*
                 * Nesbírá se do `problems`: profil se pečetí ke konkrétnímu
                 * dni a s rozjetým datem by se uložil ke dni, kde ho podání
                 * nenajde. Zapsat „skoro správně" je horší než nezapsat.
                 */
                throw new PayrollRegistrationIdentitySnapshotException(
                    'registration_regzec_a1_source_scope_mismatch',
                    'Datum nástupu se mezitím na kartě pracovního vztahu '
                    . 'změnilo, takže otevřený formulář míří na jiný den, než '
                    . 'ke kterému se registrace uzamyká. '
                    . self::REOPEN_FORM . ' Rozepsané změny se pak uloží '
                    . 'ke správnému dni.',
                );
            }
            $current = $this->repository->latestA1Profile(
                $supplierId,
                $employeeId,
                $employmentId,
                true,
            );
            $currentVersion = (int) ($current['row_version'] ?? 0);
            if ($expectedVersion !== $currentVersion) {
                /*
                 * Optimistický zámek zůstává výjimkou: sebrat souběžný zápis
                 * jen jako vadu by uložení potvrdilo a starší verze by beze
                 * stopy zmizela. Ztráta cizí práce se nesmí odbýt hláškou.
                 */
                throw new PayrollRegistrationIdentitySnapshotException(
                    'registration_regzec_a1_profile_conflict',
                    'Profil registrace mezitím uložil někdo jiný. '
                    . self::REOPEN_FORM . ' Rozepsané změny se tím ztratí, '
                    . 'ale nepřepíšou cizí práci.',
                );
            }
            /*
             * Chybějící evidence identity NESMÍ shodit uložení. Formulář má
             * přes stovku polí a identita se dopisuje jinde na kartě osoby;
             * dokud tahle výjimka létala ven, přišla účetní o všechno, co
             * mezitím napsala. Bez identity se přísný snímek sestavit nedá,
             * tak se profil uloží jako rozpracovaný a chybějící evidence se
             * vrátí mezi vadami.
             */
            $identity = null;
            $identityError = null;
            try {
                $identity = $this->sensitiveIdentityAtInternal(
                    $supplierId,
                    $employeeId,
                    $effectiveOn,
                    true,
                )['identity'];
            } catch (\DomainException $exception) {
                $identityError = $exception->getMessage();
            }
            $scope = [
                'supplier_id' => $supplierId,
                'employee_id' => $employeeId,
                'employment_id' => $employmentId,
                'effective_on' => $effectiveOn,
            ];
            $provisional = array_merge($input, ['source' => [
                'source_key' => 'payroll_registration_a1_profile',
                'source_id' => 1,
                'row_version' => $currentVersion + 1,
                'reference_hash' => str_repeat('0', 64),
                ...$scope,
            ]]);
            $builder = new PayrollRegistrationA1SnapshotBuilder();
            $protectedLaborMarket = $this->repository->protectedLaborMarket(
                $supplierId,
            );
            if ($identity === null) {
                $problems = [[
                    'field' => 'identity',
                    'code' => 'registration_regzec_a1_identity_missing',
                    'message' => (string) $identityError,
                ]];
                $profile = $this->a1DraftData($input);
                $status = 'draft';
            } else {
                $problems = [];
                try {
                    $profile = $this->a1ProfileData($builder->build(
                        $provisional,
                        $identity,
                        $scope,
                        $protectedLaborMarket,
                    ));
                    $status = 'verified';
                } catch (PayrollRegistrationIdentitySnapshotException $exception) {
                    $problems = $builder->problems(
                        $provisional,
                        $identity,
                        $scope,
                        $protectedLaborMarket,
                    );
                    if ($problems === []) {
                        $problems = [[
                            'field' => null,
                            'code' => $exception->validationCode,
                            'message' => $exception->getMessage(),
                        ]];
                    }
                    $profile = $this->a1DraftData($input);
                    $status = 'draft';
                }
            }
            $canonical = CanonicalJson::encode($profile);
            $referenceHash = $this->sensitiveData->keyedFingerprint(
                $canonical,
                'registration-a1-profile',
                $supplierId,
            );
            /*
             * Stejný obsah nestačí: chyběl-li údaj na kartě osoby, profil se
             * po jeho doplnění nezmění, ale rozpracovaný se musí povýšit na
             * úplný. Jinak by zůstal neúplný i přes prošlou Kontrolu.
             */
            $completesDraft = $current !== null
                && $current['status'] === 'draft'
                && $status === 'verified';
            if ($current !== null
                && !$completesDraft
                && hash_equals($current['reference_hash'], $referenceHash)
            ) {
                return $this->publicA1Profile(
                    $current,
                    $profile,
                    false,
                    $problems,
                );
            }
            $sealed = $this->sensitiveData->seal(
                $canonical,
                PayrollSensitiveField::REGISTRATION_A1_PROFILE,
                $supplierId,
                $employmentId,
            );
            /*
             * Dokud za vztah neodešlo podání, není profil evidence, ale
             * rozepsaná práce — a ta se PŘEPISUJE, nezakládá historii. Nová
             * verze při každém uložení účetní jen mátla: historie nebyla
             * nikde v UI dosažitelná a rozdíl proti vlastnímu staršímu
             * konceptu se hlásil jako rozejití s kmenovými daty.
             *
             * Nahrazení je smazání starého řádku a vložení nového (řádek se
             * nikdy nemění na místě, viz migrace 1716), takže šifrovaný obsah
             * a jeho otisk k sobě pořád patří. Jakmile podání odešlo, řádek
             * zůstává a nad ním přibude novější — odeslaný podklad se nemaže.
             *
             * `row_version` se zvyšuje dál: je to optimistický zámek proti
             * souběžné editaci téhož formuláře, ne číslo historické verze.
             */
            $replaced = $current !== null
                && !$this->repository->hasSubmittedRegistration(
                    $supplierId,
                    $employmentId,
                );
            if ($replaced) {
                $this->repository->deleteA1Profile(
                    $supplierId,
                    (int) $current['id'],
                );
            }
            $rowVersion = $currentVersion + 1;
            $id = $this->repository->insertA1Profile(
                $supplierId,
                $employeeId,
                $employmentId,
                $effectiveOn,
                $sealed->ciphertext,
                $sealed->lookupHash,
                $referenceHash,
                $rowVersion,
                $createdBy,
                $status,
            );
            $stored = [
                'id' => $id,
                'supplier_id' => $supplierId,
                'employee_id' => $employeeId,
                'employment_id' => $employmentId,
                'effective_on' => $effectiveOn,
                'status' => $status,
                'reference_hash' => $referenceHash,
                'row_version' => $rowVersion,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];

            return $this->publicA1Profile($stored, $profile, true, $problems);
        });
    }

    /**
     * Co by přísnému sestavení A1 vadilo. Nic neukládá a nic neodmítá — je to
     * podklad pro tlačítko „Kontrola", které vadná pole označí ve formuláři.
     *
     * @param array<string,mixed> $input
     * @return array{
     *   complete:bool,
     *   problems:list<array{field:?string,code:string,message:string}>
     * }
     */
    public function checkA1Profile(
        int $supplierId,
        int $employmentId,
        array $input,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');

        return $this->repository->transaction(function () use (
            $supplierId,
            $employmentId,
            $input,
        ): array {
            $employment = $this->repository->lockEmployment(
                $supplierId,
                $employmentId,
            );
            if ($employment === null) {
                throw new \OutOfBoundsException(self::EMPLOYMENT_NOT_FOUND);
            }
            $employeeId = $employment['employee_id'];
            $effectiveOn = $employment['actual_start_date']
                ?? $employment['start_date'];
            if ($effectiveOn === null) {
                /*
                 * Kontrola nesmí spadnout na první vadě: účetní mačká
                 * „Kontrolu" právě proto, aby uviděla VŠECHNO, co podání
                 * brání. Chybějící den nástupu je proto první položka
                 * seznamu, ne výjimka, která celé tlačítko shodí.
                 */
                return [
                    'complete' => false,
                    'problems' => [[
                        'field' => 'employment.actual_start_on',
                        'code' => 'registration_regzec_a1_start_date_missing',
                        'message' => self::fieldMessage(
                            'employment.actual_start_on',
                            'chybí. Registrace se uzamyká právě k tomuhle '
                            . 'dni, takže bez data nástupu kontrolu dokončit '
                            . 'nejde.',
                            false,
                        ),
                    ]],
                ];
            }
            unset(
                $input['row_version'],
                $input['created_at'],
                $input['reference_hash'],
            );
            /*
             * Kontrola musí padat na TÝCHŽ polích jako podání, takže se
             * pouští nad stejným provizorním zdrojem jako uložení. Chybějící
             * identita osoby není důvod mlčet — ohlásí se jako první vada.
             */
            try {
                $sensitive = $this->sensitiveIdentityAtInternal(
                    $supplierId,
                    $employeeId,
                    $effectiveOn,
                    true,
                );
                $identity = $sensitive['identity'];
            } catch (\DomainException $exception) {
                return [
                    'complete' => false,
                    'problems' => [[
                        'field' => 'identity',
                        'code' => 'registration_regzec_a1_identity_missing',
                        'message' => $exception->getMessage(),
                    ]],
                ];
            }
            $scope = [
                'supplier_id' => $supplierId,
                'employee_id' => $employeeId,
                'employment_id' => $employmentId,
                'effective_on' => $effectiveOn,
            ];
            $problems = (new PayrollRegistrationA1SnapshotBuilder())->problems(
                array_merge($input, ['source' => [
                    'source_key' => 'payroll_registration_a1_profile',
                    'source_id' => 1,
                    'row_version' => 1,
                    'reference_hash' => str_repeat('0', 64),
                    ...$scope,
                ]]),
                $identity,
                $scope,
                $this->repository->protectedLaborMarket($supplierId),
            );

            $warnings = $this->registrationWarnings($supplierId, $employmentId);
            $educationWarning = PayrollRegistrationEducationRule::warning(
                is_string($identity['citizenship_country_code'] ?? null)
                    ? $identity['citizenship_country_code']
                    : null,
                is_string($input['employment']['activity_code'] ?? null)
                    ? $input['employment']['activity_code']
                    : null,
                $input['facts']['highest_education_code'] ?? null,
            );
            if ($educationWarning !== null) {
                $warnings[] = $educationWarning;
            }
            $birthNumberWarning = PayrollRegistrationSlovakBirthNumberRule::warning(
                is_string($identity['citizenship_country_code'] ?? null)
                    ? $identity['citizenship_country_code']
                    : null,
                is_string($sensitive['identifiers']['birth_number'] ?? null)
                    ? $sensitive['identifiers']['birth_number']
                    : null,
                is_string($identity['birth_date'] ?? null) ? $identity['birth_date'] : null,
                is_string($sensitive['identifiers']['ecp'] ?? null)
                    ? $sensitive['identifiers']['ecp']
                    : null,
            );
            if ($birthNumberWarning !== null) {
                $warnings[] = $birthNumberWarning;
            }

            return [
                'complete' => $problems === [],
                'problems' => $problems,
                'warnings' => $warnings,
            ];
        });
    }

    /**
     * Vady naposledy uloženého profilu A1 tak, jak by je ukázalo tlačítko
     * „Kontrola" na kartě vztahu. `null`, když profil uložený není.
     * Podklad pro hromadný přehled přihlášek, který vady ukazuje u každého
     * vztahu bez otevírání formuláře.
     *
     * @return list<array{field:?string,code:string,message:string}>|null
     */
    public function storedA1ProfileProblems(
        int $supplierId,
        int $employeeId,
        int $employmentId,
    ): ?array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        $stored = $this->repository->latestA1Profile(
            $supplierId,
            $employeeId,
            $employmentId,
        );
        if ($stored === null) {
            return null;
        }

        return $this->checkA1Profile(
            $supplierId,
            $employmentId,
            $this->decodeA1Profile($stored),
        )['problems'];
    }

    /**
     * Interní citlivý zdroj pro neměnný submission snapshot.
     *
     * @return array{
     *   identity:array<string,mixed>,
     *   identifiers:array{
     *     birth_number:?string,ecp:?string,vcp:?string,
     *     foreign_tax_identifier:?string
     *   },
     *   identifier_sources:array<string,array{id:int,row_version:int}>,
     *   employment_external_identifier:?array{
     *     id:int,employee_id:int,employment_id:int,environment:string,
     *     identifier_type:string,value:string,valid_from:string,
     *     valid_to:?string,source_kind:string,source_receipt_id:?int,
     *     source_reference_hash:string,row_version:int
     *   },
     *   resolution:array{
     *     person_identity:string,employment_external_id:string
     *   }
     * }
     */
    public function sensitiveSnapshotSourceAt(
        int $supplierId,
        int $employeeId,
        int $employmentId,
        string $environment,
        string $onDate,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employeeId, 'Osoba');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->environment($environment);
        $this->date($onDate, 'Rozhodné datum');

        return $this->repository->transaction(function () use (
            $supplierId,
            $employeeId,
            $employmentId,
            $environment,
            $onDate,
        ): array {
            $this->lockSnapshotScope(
                $supplierId,
                $employeeId,
                $employmentId,
                $environment,
                $onDate,
            );
            return $this->snapshotSourceLocked(
                $supplierId,
                $employeeId,
                $employmentId,
                $environment,
                $onDate,
            )[0];
        });
    }

    /**
     * Zámek vztahu a kontrola rozsahu a otevřených úkolů identity před
     * čtením podkladů registrace.
     */
    private function lockSnapshotScope(
        int $supplierId,
        int $employeeId,
        int $employmentId,
        string $environment,
        string $onDate,
    ): void {
        $employment = $this->repository->lockEmployment(
            $supplierId,
            $employmentId,
        );
        if ($employment === null
            || $employment['employee_id'] !== $employeeId
        ) {
            throw new PayrollRegistrationIdentitySnapshotException(
                'registration_identity_employment_scope_mismatch',
                self::EMPLOYMENT_FOREIGN,
            );
        }
        if ($employment['start_date'] === null) {
            throw new PayrollRegistrationIdentitySnapshotException(
                'registration_identity_employment_scope_mismatch',
                self::fieldMessage(
                    'contract_start_on',
                    'chybí. Bez dne nástupu nejde určit, jaká podoba '
                    . 'údajů se má na ČSSZ poslat.',
                ),
            );
        }
        if ($onDate < $employment['start_date']
            || ($employment['end_date'] !== null
                && $onDate > $employment['end_date'])
        ) {
            throw new PayrollRegistrationIdentitySnapshotException(
                'registration_identity_employment_scope_mismatch',
                self::DATE_OUTSIDE_EMPLOYMENT,
            );
        }
        $tasks = $this->repository->activeResolutionTaskKinds(
            $supplierId,
            $employmentId,
            $environment,
            true,
        );
        if ($tasks !== []) {
            throw new PayrollRegistrationIdentitySnapshotException(
                'registration_identity_unresolved',
                self::UNRESOLVED_IDENTITY,
            );
        }
    }

    /**
     * Zbytek {@see self::sensitiveSnapshotSourceAt()} po zámku vztahu a kontrole
     * otevřených úkolů identity; vrací i uložené ID PPV pro sdílení se čtením
     * identifikátorů JMHZ.
     *
     * @return array{0:array<string,mixed>,1:array<string,mixed>|null}
     */
    private function snapshotSourceLocked(
        int $supplierId,
        int $employeeId,
        int $employmentId,
        string $environment,
        string $onDate,
    ): array {
        $person = $this->sensitiveIdentityAtInternal(
            $supplierId,
            $employeeId,
            $onDate,
            true,
        );
        $storedExternal = $this->repository->externalIdAt(
            $supplierId,
            $employmentId,
            $environment,
            'id_ppv',
            $onDate,
            true,
        );
        $external = null;
        if ($storedExternal !== null) {
            if ($storedExternal['employee_id'] !== $employeeId) {
                throw new PayrollRegistrationIdentitySnapshotException(
                    'registration_identity_id_ppv_scope_mismatch',
                    self::fieldNote(
                        'employment_external_identifier',
                        'míří u téhle firmy na jinou osobu, takže by '
                        . 'podání odešlo na cizího zaměstnance. Opravte '
                        . 'přiřazení na kartě pracovního vztahu.',
                    ),
                );
            }
            $plaintext = $this->sensitiveData->reveal(
                $storedExternal['value_ciphertext'],
                PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                $supplierId,
                $storedExternal['id'],
                PayrollRevealPurpose::SUBMISSION_CSSZ_REGISTRATION,
            );
            $hash = $this->sensitiveData->lookupHash(
                $plaintext,
                PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                $supplierId,
            );
            if (!hash_equals($storedExternal['value_hash'], $hash)) {
                throw new \RuntimeException(
                    'Otisk ID PPV neodpovídá ciphertextu.',
                );
            }
            $external = [
                'id' => $storedExternal['id'],
                'employee_id' => $storedExternal['employee_id'],
                'employment_id' => $storedExternal['employment_id'],
                'environment' => $storedExternal['environment'],
                'identifier_type' =>
                    $storedExternal['identifier_type'],
                'value' => $plaintext,
                'valid_from' => $storedExternal['valid_from'],
                'valid_to' => $storedExternal['valid_to'],
                'source_kind' => $storedExternal['source_kind'],
                'source_receipt_id' =>
                    $storedExternal['source_receipt_id'],
                'source_reference_hash' =>
                    $storedExternal['source_reference_hash'],
                'row_version' => $storedExternal['row_version'],
            ];
        }

        $result = [
            'identity' => $person['identity'],
            'identifiers' => $person['identifiers'],
            'identifier_sources' => $person['identifier_sources'],
            'employment_external_identifier' => $external,
            'resolution' => [
                'person_identity' => 'resolved',
                'employment_external_id' => $external === null
                    ? 'not_assigned'
                    : 'resolved',
            ],
        ];
        $a1Stored = $this->repository->latestA1Profile(
            $supplierId,
            $employeeId,
            $employmentId,
            true,
        );
        if ($a1Stored !== null
            && $a1Stored['effective_on'] === $onDate
        ) {
            $result['regzec_a1'] = array_merge(
                $this->decodeA1Profile($a1Stored),
                ['source' => $this->a1Source($a1Stored)],
            );
            $result['employer_protected_labor_market'] =
                $this->repository->protectedLaborMarket($supplierId);
        }

        return [$result, $storedExternal];
    }

    /**
     * @return array{
     *   environment:string,
     *   person_external_identifier:array{
     *     id:int,identifier_type:string,value:string,valid_from:string,
     *     valid_to:?string,source_kind:string,source_receipt_id:?int,
     *     source_reference_hash:string,row_version:int
     *   },
     *   employment_external_identifier:array{
     *     id:int,identifier_type:string,value:string,valid_from:string,
     *     valid_to:?string,source_kind:string,source_receipt_id:?int,
     *     source_reference_hash:string,row_version:int
     *   }
     * }
     */
    public function sensitiveJmhzIdentityAt(
        int $supplierId,
        int $employeeId,
        int $employmentId,
        string $environment,
        string $onDate,
        bool $requireTrustedReceipt = false,
        bool $manualIdentifiersConfirmed = false,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employeeId, 'Osoba');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->environment($environment);
        $this->date($onDate, 'Rozhodné datum');

        return $this->repository->transaction(function () use (
            $supplierId,
            $employeeId,
            $employmentId,
            $environment,
            $onDate,
            $requireTrustedReceipt,
            $manualIdentifiersConfirmed,
        ): array {
            $employment = $this->repository->lockEmployment(
                $supplierId,
                $employmentId,
            );
            if ($employment === null || $employment['employee_id'] !== $employeeId) {
                throw new PayrollRegistrationIdentitySnapshotException(
                    'jmhz_identity_employment_scope_mismatch',
                    self::EMPLOYMENT_FOREIGN,
                );
            }
            if ($employment['start_date'] === null) {
                throw new PayrollRegistrationIdentitySnapshotException(
                    'jmhz_identity_employment_scope_mismatch',
                    self::fieldMessage(
                        'contract_start_on',
                        'chybí. Bez dne nástupu nejde určit, jaká podoba '
                        . 'údajů se má na ČSSZ poslat.',
                    ),
                );
            }
            if ($onDate < $employment['start_date']
                || ($employment['end_date'] !== null && $onDate > $employment['end_date'])
            ) {
                throw new PayrollRegistrationIdentitySnapshotException(
                    'jmhz_identity_employment_scope_mismatch',
                    self::DATE_OUTSIDE_EMPLOYMENT,
                );
            }
            if ($this->repository->activeResolutionTaskKinds(
                $supplierId,
                $employmentId,
                $environment,
                true,
            ) !== []) {
                throw new PayrollRegistrationIdentitySnapshotException(
                    'jmhz_identity_unresolved',
                    self::UNRESOLVED_IDENTITY,
                );
            }
            return $this->jmhzIdentityLocked(
                $supplierId,
                $employeeId,
                $employmentId,
                $environment,
                $onDate,
                $requireTrustedReceipt,
                $manualIdentifiersConfirmed,
            );
        });
    }

    /**
     * Identita vztahu pro přípravu měsíčního hlášení: totéž co
     * {@see self::sensitiveSnapshotSourceAt()} a po něm
     * {@see self::sensitiveJmhzIdentityAt()}, jen s jedním zámkem vztahu,
     * jednou kontrolou úkolů identity a jedním čtením ID PPV. Chyby podkladů
     * registrace se vyhazují jako u prvního čtení; chyba identifikátorů JMHZ
     * se vrací v `identifier_error`, protože příprava ji posuzuje zvlášť.
     *
     * @return array{source:array<string,mixed>,jmhz:array<string,mixed>|null,identifier_error:\DomainException|null}
     */
    public function sensitivePreparationIdentityAt(
        int $supplierId,
        int $employeeId,
        int $employmentId,
        string $environment,
        string $onDate,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employeeId, 'Osoba');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->environment($environment);
        $this->date($onDate, 'Rozhodné datum');

        return $this->repository->transaction(function () use (
            $supplierId,
            $employeeId,
            $employmentId,
            $environment,
            $onDate,
        ): array {
            $this->lockSnapshotScope(
                $supplierId,
                $employeeId,
                $employmentId,
                $environment,
                $onDate,
            );
            [$source, $storedExternal] = $this->snapshotSourceLocked(
                $supplierId,
                $employeeId,
                $employmentId,
                $environment,
                $onDate,
            );
            try {
                $jmhz = $this->jmhzIdentityLocked(
                    $supplierId,
                    $employeeId,
                    $employmentId,
                    $environment,
                    $onDate,
                    false,
                    false,
                    true,
                    $storedExternal,
                );
            } catch (\DomainException $exception) {
                return ['source' => $source, 'jmhz' => null, 'identifier_error' => $exception];
            }

            return ['source' => $source, 'jmhz' => $jmhz, 'identifier_error' => null];
        });
    }

    /**
     * Zbytek {@see self::sensitiveJmhzIdentityAt()} po zámku vztahu a kontrole
     * otevřených úkolů identity.
     *
     * @param array<string,mixed>|null $storedEmploymentExternal uložené ID PPV,
     *        platí jen s `$knownEmploymentExternal`
     * @return array<string,mixed>
     */
    private function jmhzIdentityLocked(
        int $supplierId,
        int $employeeId,
        int $employmentId,
        string $environment,
        string $onDate,
        bool $requireTrustedReceipt,
        bool $manualIdentifiersConfirmed,
        bool $knownEmploymentExternal = false,
        ?array $storedEmploymentExternal = null,
    ): array {
        $person = $this->repository->personExternalIdAt(
            $supplierId,
            $employeeId,
            $environment,
            'ik_mpsv',
            $onDate,
            true,
        );
        if ($person === null) {
            throw new PayrollRegistrationIdentitySnapshotException(
                'jmhz_identity_oic_missing',
                self::fieldNote(
                    'person_external_identifier',
                    $this->missingIdentifierNote(
                        $supplierId,
                        $employmentId,
                        $environment,
                    ),
                ),
            );
        }
        $employmentExternal = $knownEmploymentExternal
            ? $storedEmploymentExternal
            : $this->repository->externalIdAt(
                $supplierId,
                $employmentId,
                $environment,
                'id_ppv',
                $onDate,
                true,
            );
        if ($employmentExternal === null) {
            throw new PayrollRegistrationIdentitySnapshotException(
                'jmhz_identity_id_ppv_missing',
                self::fieldNote(
                    'employment_external_identifier',
                    $this->missingIdentifierNote(
                        $supplierId,
                        $employmentId,
                        $environment,
                    ),
                ),
            );
        }
        $personIdentifier = $this->revealExternalIdentifier(
            $person,
            PayrollSensitiveField::PERSON_EXTERNAL_IDENTIFIER,
            $supplierId,
        );
        $employmentIdentifier = $this->revealExternalIdentifier(
            $employmentExternal,
            PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
            $supplierId,
        );
        self::oic($personIdentifier['value']);
        self::idPpv($employmentIdentifier['value']);
        $provenance = null;
        if ($requireTrustedReceipt) {
            $provenance = [
                'person' => $this->assertTrustedReceiptSource(
                    $personIdentifier,
                    $supplierId,
                    $environment,
                    $employeeId,
                    $employmentId,
                    'ik_mpsv',
                    'registration_a2_oic_provenance_invalid',
                    'person_external_identifier',
                    $manualIdentifiersConfirmed,
                ),
                'employment' => $this->assertTrustedReceiptSource(
                    $employmentIdentifier,
                    $supplierId,
                    $environment,
                    $employeeId,
                    $employmentId,
                    'id_ppv',
                    'registration_a2_id_ppv_provenance_invalid',
                    'employment_external_identifier',
                    $manualIdentifiersConfirmed,
                ),
            ];
        }

        return [
            'environment' => $environment,
            'person_external_identifier' => $personIdentifier,
            'employment_external_identifier' => $employmentIdentifier,
        ] + ($provenance === null ? [] : ['provenance' => $provenance]);
    }

    /**
     * Proč identifikátor chybí a co s tím. Obecná rada „číslo najdete
     * v protokolu" je slepá, když přihláška teprve čeká ve frontě nebo na
     * protokol ČSSZ: tehdy číslo nikde není a opsat ho nejde.
     */
    private function missingIdentifierNote(
        int $supplierId,
        int $employmentId,
        string $environment,
    ): string {
        $pending = $this->pendingRegistration(
            $supplierId,
            $employmentId,
            $environment,
        );
        if ($pending === null) {
            return 'k rozhodnému dni chybí, a hlášení JMHZ bez něj ČSSZ '
                . 'nepřijme. Číslo najdete v protokolu o přijetí '
                . 'registrace zaměstnance.';
        }
        if ($pending['state'] === 'queued') {
            return "k rozhodnému dni chybí: přihláška zaměstnance (podání č. {$pending['submission_id']}) "
                . 'je připravená, ale ještě neodešla. Odešlete ji v Mzdy → '
                . 'Podání → K odeslání; číslo přidělí ČSSZ v protokolu '
                . 'o přijetí a aplikace ho doplní sama.';
        }

        return 'k rozhodnému dni chybí: přihláška zaměstnance'
            . ($pending['submitted_on'] === null
                ? ''
                : ' odeslaná ' . (new \DateTimeImmutable($pending['submitted_on']))->format('j. n. Y'))
            . " (podání č. {$pending['submission_id']}) čeká na protokol ČSSZ. "
            . 'Výsledek si aplikace stahuje automaticky a číslo se po přijetí '
            . 'doplní samo. Ručně ho stáhnete na kartě pracovního vztahu '
            . 'v části „Registrace vztahu na ČSSZ" tlačítkem „Zjistit výsledek".';
    }

    /**
     * Přihláška vztahu, která je na cestě: `queued` = připravená ve frontě,
     * `awaiting_result` = odeslaná, čeká na protokol ČSSZ.
     *
     * @return array{submission_id:int,state:string,submitted_on:?string}|null
     */
    private function pendingRegistration(
        int $supplierId,
        int $employmentId,
        string $environment,
    ): ?array {
        $pending = $this->repository->registrationOnItsWay(
            $supplierId,
            $employmentId,
            $environment,
        );
        if ($pending === null) {
            return null;
        }
        $awaiting = in_array(
            $pending['status'],
            ['submitted', 'processing', 'waiting_for_identity'],
            true,
        );

        return [
            'submission_id' => $pending['submission_id'],
            'state' => $awaiting ? 'awaiting_result' : 'queued',
            // `submitted_at` je v UTC, den odeslání se čte českým kalendářem.
            'submitted_on' => $awaiting
                ? PayrollSubmissionCalendar::dayOfUtc($pending['submitted_at'])
                : null,
        ];
    }

    /**
     * @param array{
     *   id:int,identifier_type:string,value:string,valid_from:string,
     *   valid_to:?string,source_kind:string,source_receipt_id:?int,
     *   source_reference_hash:string,row_version:int
     * } $identifier
     */
    private function assertTrustedReceiptSource(
        array $identifier,
        int $supplierId,
        string $environment,
        int $employeeId,
        int $employmentId,
        string $identifierType,
        string $validationCode,
        string $fieldPath,
        bool $manualConfirmed = false,
    ): string {
        $receiptId = $identifier['source_receipt_id'];
        $fromReceipt = $identifier['source_kind'] === 'trusted_receipt'
            && $receiptId !== null
            && $this->repository->hasAcceptedRegistrationIdentifierReceipt(
                $supplierId,
                $environment,
                $receiptId,
                $employeeId,
                $employmentId,
                $identifierType,
                $identifier['value'],
                PayrollEmployeeRegistrationDeadlinePolicy::REGISTRATION_RULESET_ID,
            );
        // Zaměstnanec přihlášený přes ONZ: číslo zapsané ručně, ale ČSSZ ho
        // potvrdila přijetím dohlášení údajů (A3), které ho neslo.
        $fromChange = !$fromReceipt
            && $this->repository->hasAcceptedChangeConfirmingIdentifier(
                $supplierId,
                $environment,
                $employmentId,
                $identifierType,
                $identifier['id'],
                $identifier['row_version'],
            );
        if ($fromReceipt) {
            return 'trusted_receipt';
        }
        if ($fromChange) {
            return 'accepted_a3';
        }
        /*
         * Zaměstnanec převzatý z ONZ bez dohlášení A3 (rozhodnutí 26. 9. 2026):
         * § 39 odst. 6 zákona č. 323/2025 Sb. — OIČ a identifikátor zaměstnání
         * sdělila ČSSZ zaměstnavateli přes aplikaci portálu (Seznam
         * zaměstnanců) a zaměstnavatel je podle § 20 odst. 4 a § 21 odst. 4
         * uvádí na podáních. Pořadí A2 → A3 ČSSZ výslovně podporuje (aktualita
         * 28. 4. 2026). Číslo z validovaného exportu zaměstnanců ČSSZ tedy
         * stačí; ručně opsané jen s výslovným potvrzením účetní a jen když
         * stejné ID PPV v evidenci nenese jiný vztah (jinak by odhláška
         * ukončila cizí vztah téže osoby).
         */
        $origin = $identifier['source_kind'] === 'verified_manual_import'
            ? $this->repository->externalIdentifierOrigin(
                $supplierId,
                $identifierType,
                $identifier['id'],
            )
            : null;
        if ($origin === 'cssz_employee_export') {
            return 'cssz_employee_export';
        }
        // „Stejné ID PPV nenese jiný vztah" drží unikátní index
        // `uq_payroll_employment_external_id_value` (firma, prostředí, typ,
        // otisk hodnoty) napříč celou historií — zápis téhož čísla k druhému
        // vztahu databáze odmítne, takže tu druhá kontrola nemá co chytit.
        if ($manualConfirmed
            && $identifier['source_kind'] === 'verified_manual_import'
        ) {
            return 'manual_confirmed';
        }
        throw new PayrollRegistrationIdentitySnapshotException(
            $validationCode,
            self::fieldNote(
                $fieldPath,
                'pochází z ručního zápisu. Odhlášku REGZEC A2 aplikace pošle '
                . 's číslem z protokolu o přijetí registrace, z přijatého '
                . 'dohlášení údajů (A3) nebo z importu exportu zaměstnanců '
                . 'z ePortálu ČSSZ. U zaměstnance převzatého z ONZ bez '
                . 'dohlášení A3 porovnejte čísla se Seznamem zaměstnanců na '
                . 'ePortálu ČSSZ a ve formuláři odhlášky zaškrtněte, že jste '
                . 'je ověřili; dohlášení A3 pak zůstane samostatnou '
                . 'povinností.',
            ),
        );
    }

    /**
     * @return array{
     *   identity:array<string,mixed>,
     *   identifiers:array{
     *     birth_number:?string,ecp:?string,vcp:?string,
     *     foreign_tax_identifier:?string
     *   },
     *   identifier_sources:array<string,array{id:int,row_version:int}>
     * }
     */
    private function sensitiveIdentityAtInternal(
        int $supplierId,
        int $employeeId,
        string $onDate,
        bool $forUpdate,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employeeId, 'Osoba');
        $this->date($onDate, 'Rozhodné datum');
        $identity = $this->repository->identityAt(
            $supplierId,
            $employeeId,
            $onDate,
            $forUpdate,
        );
        /*
         * Obě věty se dál chytají a překládají na vadu v seznamu `problems`
         * (viz saveA1Profile a checkA1Profile), takže musí dávat smysl i samy
         * o sobě. Technická cesta se sem nepřidává: volající ji dá do pole
         * `field`, a v závorce by se zdvojila.
         */
        if ($identity === null) {
            throw new \DomainException(self::fieldMessage(
                'identity',
                'k rozhodnému dni chybí, takže registrace nemá odkud vzít '
                . 'jméno ani údaje o narození.',
                false,
            ));
        }
        if ($this->nullableText($identity['first_name'] ?? null) === null
            || $this->nullableText($identity['last_name'] ?? null) === null
        ) {
            throw new \DomainException(
                'Jméno a příjmení v evidenci identity chybí. ČSSZ potřebuje '
                . 'obě části zvlášť, celé jméno v jednom poli nestačí. Údaj '
                . 'doplňte na ' . PayrollRegistrationFieldVocabulary::WHERE_NAMES
                . '.',
            );
        }

        // Dřívější příjmení (ID 10064) se skládají z historie jména; klíč se
        // do identity přidává jen při nalezení, ať se snímky osob bez změny
        // příjmení nemění.
        $previousSurnames = $this->repository->previousSurnames(
            $supplierId,
            $employeeId,
            $onDate,
            (string) $identity['last_name'],
            $forUpdate,
        );
        if ($previousSurnames !== null) {
            $identity['previous_surnames'] = $previousSurnames;
        }

        $identifiers = [
            'birth_number' => null,
            'ecp' => null,
            'vcp' => null,
            'foreign_tax_identifier' => null,
        ];
        $identifierSources = [];
        foreach ($this->repository->identifiers(
            $supplierId,
            $employeeId,
            $forUpdate,
        ) as $stored) {
            $type = $stored['identifier_type'];
            // Číslo pojištěnce zdravotní pojišťovny patří jen do podání
            // pojišťovnám; ČSSZ ho nezná a registrace ho nepotřebuje.
            if ($type === 'health_insurance_number') {
                continue;
            }
            if (!array_key_exists($type, $identifiers)) {
                /*
                 * Porušená integrita dat, ne nevyplněný vstup: v evidenci je
                 * řádek, který sem nepatří. Sebrat to jako vadu by znamenalo
                 * pokračovat nad daty, kterým nerozumíme.
                 */
                throw new \UnexpectedValueException(
                    'V evidenci osoby je uložený typ identifikátoru, který '
                    . 'registrace na ČSSZ nezná. Jde o nesrovnalost v datech, '
                    . 'obraťte se prosím na podporu.',
                );
            }
            $field = $type === 'foreign_tax_identifier'
                ? PayrollSensitiveField::FOREIGN_TAX_IDENTIFIER
                : PayrollSensitiveField::PERSONAL_IDENTIFIER;
            $plaintext = $this->sensitiveData->reveal(
                $stored['value_ciphertext'],
                $field,
                $supplierId,
                $stored['id'],
                PayrollRevealPurpose::SUBMISSION_CSSZ_REGISTRATION,
            );
            $hash = $this->sensitiveData->lookupHash(
                $plaintext,
                $field,
                $supplierId,
            );
            if (!hash_equals($stored['value_hash'], $hash)) {
                throw new \RuntimeException(
                    'Otisk osobního identifikátoru neodpovídá ciphertextu.',
                );
            }
            $identifiers[$type] = $plaintext;
            $identifierSources[$type] = [
                'id' => $stored['id'],
                'row_version' => $stored['row_version'],
            ];
        }
        ksort($identifierSources, SORT_STRING);

        return [
            'identity' => $identity,
            'identifiers' => $identifiers,
            'identifier_sources' => $identifierSources,
        ];
    }

    /**
     * Bezpečný stav pro UI: identifikátory nikdy nevrací v otevřené podobě.
     *
     * @return array{
     *   employee_id:int,employment_id:int,environment:string,on_date:string,
     *   person_external_identifier:?array{
     *     id:int,value_masked:string,valid_from:string,valid_to:?string,
     *     source_kind:string,row_version:int
     *   },
     *   employment_external_identifier:?array{
     *     id:int,value_masked:string,valid_from:string,valid_to:?string,
     *     source_kind:string,row_version:int
     *   },
     *   pending_registration:?array{
     *     submission_id:int,state:string,submitted_on:?string
     *   }
     * }
     */
    public function jmhzIdentityStatusAt(
        int $supplierId,
        int $employmentId,
        string $environment,
        string $onDate,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->environment($environment);
        $this->date($onDate, 'Rozhodné datum');

        $employment = $this->repository->employment(
            $supplierId,
            $employmentId,
        );
        if ($employment === null) {
            throw new \OutOfBoundsException(self::EMPLOYMENT_NOT_FOUND);
        }
        if ($employment['start_date'] === null) {
            throw new \InvalidArgumentException(self::fieldMessage(
                'contract_start_on',
                'chybí. Bez dne nástupu nejde určit, do jakého období '
                . 'identifikátory od ČSSZ patří.',
            ));
        }
        if ($onDate < $employment['start_date']
            || ($employment['end_date'] !== null
                && $onDate > $employment['end_date'])
        ) {
            throw new \InvalidArgumentException(self::DATE_OUTSIDE_EMPLOYMENT);
        }

        $person = $this->repository->personExternalIdAt(
            $supplierId,
            $employment['employee_id'],
            $environment,
            'ik_mpsv',
            $onDate,
        );
        $employmentExternal = $this->repository->externalIdAt(
            $supplierId,
            $employmentId,
            $environment,
            'id_ppv',
            $onDate,
        );

        return [
            'employee_id' => $employment['employee_id'],
            'employment_id' => $employmentId,
            'environment' => $environment,
            'on_date' => $onDate,
            'person_external_identifier' => $person === null
                ? null
                : $this->maskedExternalIdentifier($person),
            'employment_external_identifier' => $employmentExternal === null
                ? null
                : $this->maskedExternalIdentifier($employmentExternal),
            // Chybí-li číslo proto, že přihláška teprve čeká ve frontě nebo
            // na protokol ČSSZ, karta to řekne místo holého „Chybí".
            'pending_registration' => $person !== null && $employmentExternal !== null
                ? null
                : $this->pendingRegistration($supplierId, $employmentId, $environment),
        ];
    }

    /**
     * Plná hodnota obou identifikátorů k rozhodnému dni.
     *
     * Oprávnění, povinný důvod a auditní stopu drží
     * {@see \MyInvoice\Service\Payroll\Security\PayrollJmhzIdentifierRevealService},
     * který je jediným volajícím — tahle metoda sama nic z toho nekontroluje.
     * Bydlí tady proto, aby odkrytí četlo TUTÉŽ evidenci a platilo pro něj
     * stejné zúžení na dobu trvání vztahu jako pro maskovaný stav výš; druhá
     * kopie těch pravidel by se rozešla při první změně.
     *
     * @return array{
     *   employee_id:int,
     *   person_external_identifier:?array{id:int,value:string},
     *   employment_external_identifier:?array{id:int,value:string}
     * }
     */
    public function jmhzIdentifierPlaintextAt(
        int $supplierId,
        int $employmentId,
        string $environment,
        string $onDate,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->environment($environment);
        $this->date($onDate, 'Rozhodné datum');

        $employment = $this->repository->employment(
            $supplierId,
            $employmentId,
        );
        if ($employment === null) {
            throw new \OutOfBoundsException(self::EMPLOYMENT_NOT_FOUND);
        }
        if ($employment['start_date'] === null) {
            throw new \InvalidArgumentException(self::fieldMessage(
                'contract_start_on',
                'chybí. Bez dne nástupu nejde určit, do jakého období '
                . 'identifikátory od ČSSZ patří.',
            ));
        }
        if ($onDate < $employment['start_date']
            || ($employment['end_date'] !== null
                && $onDate > $employment['end_date'])
        ) {
            throw new \InvalidArgumentException(self::DATE_OUTSIDE_EMPLOYMENT);
        }

        $person = $this->repository->personExternalIdAt(
            $supplierId,
            $employment['employee_id'],
            $environment,
            'ik_mpsv',
            $onDate,
        );
        $employmentExternal = $this->repository->externalIdAt(
            $supplierId,
            $employmentId,
            $environment,
            'id_ppv',
            $onDate,
        );

        return [
            'employee_id' => $employment['employee_id'],
            'person_external_identifier' => $person === null
                ? null
                : $this->plainExternalIdentifier($this->revealExternalIdentifier(
                    $person,
                    PayrollSensitiveField::PERSON_EXTERNAL_IDENTIFIER,
                    $supplierId,
                    PayrollRevealPurpose::PERSON_SENSITIVE_REVEAL,
                )),
            'employment_external_identifier' => $employmentExternal === null
                ? null
                : $this->plainExternalIdentifier($this->revealExternalIdentifier(
                    $employmentExternal,
                    PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                    $supplierId,
                    PayrollRevealPurpose::PERSON_SENSITIVE_REVEAL,
                )),
        ];
    }

    /**
     * Do odpovědi jde jen identita řádku a hodnota. Původ, platnost ani otisk
     * podkladu s odkrytím nesouvisí a maskovaný stav je už vydal.
     *
     * @param array{
     *   id:int,identifier_type:string,value:string,valid_from:string,
     *   valid_to:?string,source_kind:string,source_receipt_id:?int,
     *   source_reference_hash:string,row_version:int
     * } $identifier
     * @return array{id:int,value:string}
     */
    private function plainExternalIdentifier(array $identifier): array
    {
        return [
            'id' => $identifier['id'],
            'value' => $identifier['value'],
        ];
    }

    /**
     * Ruční doplnění z karty vztahu. Obě hodnoty se ukládají v jedné
     * transakci; již existující část dvojice lze vynechat.
     *
     * @return array{
     *   person_external_identifier:?array<string,mixed>,
     *   employment_external_identifier:?array<string,mixed>
     * }
     */
    public function assignManualJmhzIdentity(
        int $supplierId,
        int $employmentId,
        string $environment,
        ?string $personIdentifier,
        ?string $employmentIdentifier,
        string $validFrom,
        ?string $sourceReference,
        bool $evidenceConfirmed,
        ?int $createdBy,
        bool $replaceExisting = false,
        string $origin = 'manual',
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->environment($environment);
        $this->date($validFrom, 'Platnost identifikátorů');
        $this->optionalPositive($createdBy, 'Uživatel');
        $this->allowed(
            $origin,
            ['manual', 'cssz_employee_export', 'registration_import', 'jmhz_import'],
            'Původ identifikátorů od ČSSZ',
        );
        /*
         * Obojí zůstává výjimkou vědomě: tenhle formulář nic nerozepisuje,
         * je to jednorázový opis dvou čísel z protokolu ČSSZ. Uložit prázdný
         * nebo nepotvrzený opis by do evidence zaneslo číslo bez důkazu,
         * odkud se pak berou podání.
         */
        if (!$evidenceConfirmed) {
            throw new \InvalidArgumentException(
                'Potvrzení o ověření chybí. Zaškrtněte, že jste obě čísla '
                . 'porovnali s protokolem od ČSSZ; podle nich se pak podání '
                . 'páruje s konkrétní osobou.',
            );
        }
        $personIdentifier = $this->nullableText($personIdentifier);
        $employmentIdentifier = $this->nullableText($employmentIdentifier);
        if ($personIdentifier === null && $employmentIdentifier === null) {
            throw new \InvalidArgumentException(
                'Osobní identifikační číslo od ČSSZ (OIČ / IK MPSV) ani '
                . 'identifikátor pracovního vztahu (ID PPV) nejsou vyplněné. '
                . 'Vyplňte aspoň jedno z čísel, druhé jde doplnit později.',
            );
        }
        $personIdentifier = $personIdentifier === null
            ? null
            : self::oic($personIdentifier);
        $employmentIdentifier = $employmentIdentifier === null
            ? null
            : self::idPpv($employmentIdentifier);
        $reference = $this->evidenceReference(
            $this->nullableText($sourceReference)
                ?? "manual-jmhz-identity:employment:{$employmentId}",
        );

        return $this->repository->transaction(function () use (
            $supplierId,
            $employmentId,
            $environment,
            $personIdentifier,
            $employmentIdentifier,
            $validFrom,
            $reference,
            $createdBy,
            $replaceExisting,
            $origin,
        ): array {
            $employment = $this->repository->lockEmployment(
                $supplierId,
                $employmentId,
            );
            if ($employment === null) {
                throw new \OutOfBoundsException(self::EMPLOYMENT_NOT_FOUND);
            }
            /*
             * Export zaměstnanců z ePortálu ČSSZ POTVRZUJE už zapsané číslo:
             * má-li vztah stejnou hodnotu (třeba ručně opsanou), jen se jí
             * zapíše původ. Nový zápis by narazil na „stejná hodnota, jiný
             * podklad" a potvrzení by se ztratilo.
             */
            $confirmed = ['person' => null, 'employment' => null];
            if ($origin === 'cssz_employee_export' && !$replaceExisting) {
                if ($personIdentifier !== null) {
                    $active = $this->repository->activePersonExternalId(
                        $supplierId,
                        $employment['employee_id'],
                        $environment,
                        'ik_mpsv',
                    );
                    if ($active !== null
                        && $this->activePersonExternalIdMatches(
                            $supplierId,
                            $employment['employee_id'],
                            $environment,
                            $personIdentifier,
                        ) === true
                    ) {
                        $this->repository->setExternalIdentifierOrigin(
                            $supplierId,
                            'ik_mpsv',
                            $active['id'],
                            $origin,
                        );
                        $confirmed['person'] = $active;
                        $personIdentifier = null;
                    }
                }
                if ($employmentIdentifier !== null) {
                    $active = $this->repository->activeExternalId(
                        $supplierId,
                        $employmentId,
                        $environment,
                        'id_ppv',
                    );
                    if ($active !== null
                        && $this->activeEmploymentExternalIdMatches(
                            $supplierId,
                            $employmentId,
                            $environment,
                            $employmentIdentifier,
                        ) === true
                    ) {
                        $this->repository->setExternalIdentifierOrigin(
                            $supplierId,
                            'id_ppv',
                            $active['id'],
                            $origin,
                        );
                        $confirmed['employment'] = $active;
                        $employmentIdentifier = null;
                    }
                }
            }
            if ($employment['start_date'] === null) {
                throw new \InvalidArgumentException(self::fieldMessage(
                    'contract_start_on',
                    'chybí. Bez dne nástupu nejde určit, do jakého období '
                    . 'identifikátory od ČSSZ patří.',
                ));
            }
            if ($validFrom < $employment['start_date']
                || ($employment['end_date'] !== null
                    && $validFrom > $employment['end_date'])
            ) {
                throw new \InvalidArgumentException(
                    'Platnost identifikátorů leží mimo dobu trvání '
                    . 'pracovního vztahu. Zadejte den mezi nástupem '
                    . 'a skončením vztahu.',
                );
            }
            /*
             * OIČ je číslo osoby, ne vztahu. Dostane-li osoba dohodu za dřívější
             * měsíc, než od kdy je OIČ v evidenci, karta dřívějšího vztahu ho
             * k jeho datu nevidí a účetní ho opíše znovu — stejnou hodnotu.
             * Dřív to skončilo na „stejná hodnota, jiný den" bez cesty ven
             * (oprava se k vztahu bez čísla nenabízí). Stejné číslo se proto
             * jen přesune na dřívější den, ať je opsané ručně, nebo převzaté
             * z protokolu ČSSZ.
             *
             * § 20 odst. 1 a 2 zákona č. 323/2025 Sb.: „Fyzické osobě lze
             * přidělit pouze jedno osobní identifikační číslo." a „Osobní
             * identifikační číslo se přiděluje bez časového omezení a je
             * neměnné." Datový slovník JMHZ ho proto vede u osoby (ID 10051,
             * třída Základní identifikace), ne u vztahu (ID PPV, 10228).
             * Číslo z protokolu k pozdější dohodě tedy patří i k dřívější
             * dohodě téže osoby. Zákaz přepisu chrání HODNOTU: převzatému
             * číslu se posune jen začátek platnosti, hodnota, původ i odkaz
             * na protokol zůstanou a jiné číslo se odmítne.
             */
            $backdatePerson = false;
            $backdateReceiptPerson = null;
            $personCovered = false;
            if (!$replaceExisting && $personIdentifier !== null) {
                $active = $this->repository->activePersonExternalId(
                    $supplierId,
                    $employment['employee_id'],
                    $environment,
                    'ik_mpsv',
                );
                $matches = $active !== null
                    && $this->activePersonExternalIdMatches(
                        $supplierId,
                        $employment['employee_id'],
                        $environment,
                        $personIdentifier,
                    ) === true;
                if ($active !== null && !$matches
                    && $active['source_kind'] === 'trusted_receipt'
                ) {
                    throw new \DomainException(self::fieldNote(
                        'person_external_identifier',
                        'se liší od čísla, které téhle osobě přidělila ČSSZ '
                        . 'v protokolu o přijetí přihlášky. Osoba má jediné OIČ '
                        . 'a to se nemění, proto ho ruční zápis nepřepíše. '
                        . 'Porovnejte opis s protokolem od ČSSZ, nejspíš jde '
                        . 'o překlep nebo o číslo jiné osoby. Vede-li ČSSZ '
                        . 'u osoby opravdu jiné číslo, vyžádejte si od ní '
                        . 'opravu a doložte ji novým protokolem.',
                    ));
                }
                $earlier = $matches && $active['valid_from'] > $validFrom;
                $backdatePerson = $earlier
                    && $active['source_kind'] === 'verified_manual_import';
                if ($earlier && $active['source_kind'] === 'trusted_receipt') {
                    $backdateReceiptPerson = $active;
                }
                // Totéž OIČ opsané k POZDĚJŠÍ dohodě (brigádník s další DPP)
                // už osobu k jejímu dni pokrývá: nic se nepřepisuje, zapíše
                // se jen ID PPV nového vztahu. Dřív to končilo konfliktem
                // „stejná hodnota, jiný den".
                $personCovered = $matches && $active['valid_from'] <= $validFrom;
            }
            if ($backdatePerson) {
                $this->discardManualPersonIdentifier(
                    $supplierId,
                    $employment['employee_id'],
                    $environment,
                );
            }
            if ($replaceExisting) {
                if ($personIdentifier !== null) {
                    $this->discardManualPersonIdentifier(
                        $supplierId,
                        $employment['employee_id'],
                        $environment,
                    );
                }
                if ($employmentIdentifier !== null) {
                    $this->discardManualEmploymentIdentifier(
                        $supplierId,
                        $employmentId,
                        $environment,
                    );
                }
            }

            $person = null;
            if ($backdateReceiptPerson !== null) {
                $person = $this->backdateReceiptPersonIdentifier(
                    $supplierId,
                    $employmentId,
                    $backdateReceiptPerson,
                    $validFrom,
                    $createdBy,
                );
            } elseif ($personIdentifier !== null && !$personCovered) {
                $person = $this->assignPersonExternalId(
                    $supplierId,
                    $employment['employee_id'],
                    $environment,
                    $personIdentifier,
                    $validFrom,
                    'verified_manual_import',
                    $reference,
                    null,
                    $createdBy,
                );
            }
            $employmentExternal = $employmentIdentifier === null
                ? null
                : $this->assignEmploymentExternalId(
                    $supplierId,
                    $employmentId,
                    $environment,
                    $employmentIdentifier,
                    $validFrom,
                    'verified_manual_import',
                    $reference,
                    null,
                    $createdBy,
                );
            // Původ se zapisuje jen u NOVÉHO řádku — shoda s už vedenou
            // hodnotou nesmí přepsat, odkud číslo původně přišlo.
            if ($person !== null && $person['created']) {
                $this->repository->setExternalIdentifierOrigin(
                    $supplierId,
                    'ik_mpsv',
                    $person['id'],
                    $origin,
                );
            }
            if ($employmentExternal !== null && $employmentExternal['created']) {
                $this->repository->setExternalIdentifierOrigin(
                    $supplierId,
                    'id_ppv',
                    $employmentExternal['id'],
                    $origin,
                );
            }
            if ($person === null && $confirmed['person'] !== null) {
                $person = [
                    'id' => $confirmed['person']['id'],
                    'employee_id' => $confirmed['person']['employee_id'],
                    'environment' => $confirmed['person']['environment'],
                    'identifier_type' => $confirmed['person']['identifier_type'],
                    'value_masked' => $confirmed['person']['value_masked'],
                    'valid_from' => $confirmed['person']['valid_from'],
                    'row_version' => $confirmed['person']['row_version'],
                    'created' => false,
                ];
            }
            if ($employmentExternal === null && $confirmed['employment'] !== null) {
                $employmentExternal = [
                    'id' => $confirmed['employment']['id'],
                    'employment_id' => $confirmed['employment']['employment_id'],
                    'employee_id' => $confirmed['employment']['employee_id'],
                    'environment' => $confirmed['employment']['environment'],
                    'identifier_type' => $confirmed['employment']['identifier_type'],
                    'value_masked' => $confirmed['employment']['value_masked'],
                    'valid_from' => $confirmed['employment']['valid_from'],
                    'row_version' => $confirmed['employment']['row_version'],
                    'created' => false,
                ];
            }

            return [
                'person_external_identifier' => $person,
                'employment_external_identifier' => $employmentExternal,
            ];
        });
    }

    /**
     * Posune začátek platnosti OIČ převzatého z protokolu ČSSZ na den
     * dřívější dohody téže osoby a zapíše o tom auditní stopu.
     *
     * Do stopy jde, CO se posunulo a odkud kam, ne hodnota čísla — auditní
     * záznam nesmí být druhým místem, odkud se identifikátor dá přečíst.
     * Zmrazená podání nesou vlastní kopii čísla a tímhle se nemění; nová
     * příprava hlášení za dřívější měsíc už číslo k rozhodnému dni najde.
     *
     * @param array{
     *   id:int,employee_id:int,environment:string,identifier_type:string,
     *   value_masked:string,valid_from:string,source_kind:string,
     *   source_receipt_id:?int,row_version:int
     * } $active
     * @return array{
     *   id:int,employee_id:int,environment:string,identifier_type:string,
     *   value_masked:string,valid_from:string,row_version:int,created:bool
     * }
     */
    private function backdateReceiptPersonIdentifier(
        int $supplierId,
        int $employmentId,
        array $active,
        string $validFrom,
        ?int $actorId,
    ): array {
        $this->repository->backdatePersonExternalId(
            $supplierId,
            $active['id'],
            $active['row_version'],
            $validFrom,
            $actorId,
        );
        $this->activity->log(
            action: 'payroll.jmhz_identity.validity_backdated',
            userId: $actorId,
            entityType: 'payroll_employment',
            entityId: $employmentId,
            payload: [
                'identifier' => 'ik_mpsv',
                'external_id' => $active['id'],
                'employee_id' => $active['employee_id'],
                'environment' => $active['environment'],
                'source_kind' => $active['source_kind'],
                'source_receipt_id' => $active['source_receipt_id'],
                'valid_from_before' => $active['valid_from'],
                'valid_from_after' => $validFrom,
            ],
            supplierId: $supplierId,
        );

        return [
            'id' => $active['id'],
            'employee_id' => $active['employee_id'],
            'environment' => $active['environment'],
            'identifier_type' => $active['identifier_type'],
            'value_masked' => $active['value_masked'],
            'valid_from' => $validFrom,
            'row_version' => $active['row_version'] + 1,
            'created' => false,
        ];
    }

    /**
     * Zahodí ručně opsané OIČ / IK MPSV, aby šlo přepsat správnou hodnotou.
     *
     * Opis dvou čísel z protokolu ČSSZ je ruční práce a překlep v něm dřív
     * neměl cestu ven: nová hodnota narazila na „v evidenci je jiná hodnota"
     * a stávající řádek nešel ani upravit, ani zrušit. Protože je navíc
     * hodnota unikátní v celé firmě, blokoval překlep i zadání téhož čísla
     * u správné osoby.
     *
     * Zahodit jde jen ruční zápis a jen dokud na něm nevisí rozpracované
     * ztotožnění. Číslo převzaté z protokolu ČSSZ je doklad o tom, co úřad
     * přidělil, a nemaže se; odeslaná podání mají vlastní zmrazené kopie.
     */
    private function discardManualPersonIdentifier(
        int $supplierId,
        int $employeeId,
        string $environment,
    ): void {
        $existing = $this->repository->activePersonExternalId(
            $supplierId,
            $employeeId,
            $environment,
            'ik_mpsv',
        );
        if ($existing === null) {
            return;
        }
        if ($existing['source_kind'] !== 'verified_manual_import') {
            throw new \DomainException(self::fieldNote(
                'person_external_identifier',
                'převzal systém z protokolu ČSSZ, takže se nepřepisuje ručně. '
                . 'Nové číslo doložte novým protokolem od ČSSZ.',
            ));
        }
        $this->repository->discardManualPersonExternalId(
            $supplierId,
            $existing['id'],
        );
    }

    /** @see discardManualPersonIdentifier */
    private function discardManualEmploymentIdentifier(
        int $supplierId,
        int $employmentId,
        string $environment,
    ): void {
        $existing = $this->repository->activeExternalId(
            $supplierId,
            $employmentId,
            $environment,
            'id_ppv',
        );
        if ($existing === null) {
            return;
        }
        if ($existing['source_kind'] !== 'verified_manual_import') {
            throw new \DomainException(self::fieldNote(
                'employment_external_identifier',
                'převzal systém z protokolu ČSSZ, takže se nepřepisuje ručně. '
                . 'Nové číslo doložte novým protokolem od ČSSZ.',
            ));
        }
        /*
         * Na řádek může ukazovat úloha ztotožnění (FK RESTRICT), a tu z aplikace
         * zavřít nejde. Smazání by skončilo neošetřenou chybou databáze, takže
         * v tom případě řádek jen ukončíme dnem před novou platností — cesta
         * ven zůstane otevřená, jen se historie nezahazuje.
         */
        if ($this->repository->externalIdHasResolutionTask(
            $supplierId,
            $existing['id'],
        )) {
            $this->repository->closeExternalId(
                $supplierId,
                $existing['id'],
                $existing['row_version'],
                $existing['valid_from'],
                null,
            );

            return;
        }
        $this->repository->discardManualExternalId(
            $supplierId,
            $existing['id'],
        );
    }

    /**
     * @param array{
     *   title_prefix?:?string,title_suffix?:?string,birth_date?:?string,
     *   birth_place?:?string,birth_country_code?:?string,
     *   citizenship_country_code?:?string,sex?:?string
     * } $facts
     */
    public function saveIdentityFacts(
        int $supplierId,
        int $employeeId,
        int $identityId,
        int $expectedRowVersion,
        array $facts,
    ): int {
        $this->positive($supplierId, 'Firma');
        $this->positive($employeeId, 'Osoba');
        $this->positive($identityId, 'Evidence identity osoby');
        $this->positive($expectedRowVersion, 'Verze evidence identity');
        $normalized = [
            'title_prefix' => $this->optionalText(
                $facts,
                'title_prefix',
                64,
            ),
            'title_suffix' => $this->optionalText(
                $facts,
                'title_suffix',
                64,
            ),
            'birth_date' => $this->optionalDate($facts, 'birth_date'),
            'birth_place' => $this->optionalText(
                $facts,
                'birth_place',
                128,
            ),
            'birth_country_code' => $this->optionalCountry(
                $facts,
                'birth_country_code',
            ),
            'citizenship_country_code' => $this->optionalCountry(
                $facts,
                'citizenship_country_code',
            ),
            'sex' => $this->optionalEnum(
                $facts,
                'sex',
                ['female', 'male', 'unspecified'],
            ),
        ];

        return $this->repository->updateIdentityFacts(
            $supplierId,
            $employeeId,
            $identityId,
            $expectedRowVersion,
            $normalized,
        );
    }

    /**
     * @return array{
     *   id:int,employee_id:int,environment:string,identifier_type:string,
     *   value_masked:string,valid_from:string,row_version:int,created:bool
     * }
     */
    public function assignPersonExternalId(
        int $supplierId,
        int $employeeId,
        string $environment,
        string $value,
        string $validFrom,
        string $sourceKind,
        string $sourceReference,
        ?int $sourceReceiptId,
        ?int $createdBy,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employeeId, 'Osoba');
        $this->environment($environment);
        $this->date(
            $validFrom,
            'Platnost osobního identifikačního čísla od ČSSZ',
        );
        $this->allowed(
            $sourceKind,
            self::SOURCE_KINDS,
            'Zdroj osobního identifikačního čísla od ČSSZ',
        );
        $this->optionalPositive($sourceReceiptId, 'Protokol o přijetí');
        $this->optionalPositive($createdBy, 'Uživatel');
        if (($sourceKind === 'trusted_receipt') !== ($sourceReceiptId !== null)) {
            // Kontrakt volajícího, ne vstup účetní: buď je zdrojem protokol
            // a musí být uvedený, nebo je zápis ruční a protokol tam nepatří.
            throw new \InvalidArgumentException(
                'Zdroj osobního identifikačního čísla od ČSSZ neodpovídá '
                . 'doloženému původu: číslo převzaté z protokolu musí mít '
                . 'odkaz na protokol, ručně opsané ho mít nesmí.',
            );
        }
        $normalizedValue = self::oic($value);
        $sourceHash = $this->sensitiveData->keyedFingerprint(
            $this->evidenceReference($sourceReference),
            'person-external-id-source',
            $supplierId,
        );

        return $this->repository->transaction(function () use (
            $supplierId,
            $employeeId,
            $environment,
            $normalizedValue,
            $validFrom,
            $sourceKind,
            $sourceReceiptId,
            $sourceHash,
            $createdBy,
        ): array {
            if (!$this->repository->lockEmployee($supplierId, $employeeId)) {
                throw new \DomainException(
                    'Osoba v téhle firmě neexistuje. Nejspíš došlo ke smazání '
                    . 'nebo přesunu. Vraťte se na přehled osob a otevřete '
                    . 'kartu znovu.',
                );
            }
            if ($sourceReceiptId !== null
                && !$this->repository->hasTrustedReceipt(
                    $supplierId,
                    $environment,
                    $sourceReceiptId,
                )
            ) {
                throw new \DomainException(self::RECEIPT_UNTRUSTED);
            }
            $existing = $this->repository->activePersonExternalId(
                $supplierId,
                $employeeId,
                $environment,
                'ik_mpsv',
            );
            if ($existing !== null) {
                $plaintext = $this->sensitiveData->reveal(
                    $existing['value_ciphertext'],
                    PayrollSensitiveField::PERSON_EXTERNAL_IDENTIFIER,
                    $supplierId,
                    $existing['id'],
                    PayrollRevealPurpose::SUBMISSION_CSSZ_REGISTRATION,
                );
                $storedHash = $this->sensitiveData->lookupHash(
                    $plaintext,
                    PayrollSensitiveField::PERSON_EXTERNAL_IDENTIFIER,
                    $supplierId,
                );
                if (!hash_equals($existing['value_hash'], $storedHash)) {
                    throw new \RuntimeException('Otisk OIČ neodpovídá ciphertextu.');
                }
                $inputHash = $this->sensitiveData->lookupHash(
                    $normalizedValue,
                    PayrollSensitiveField::PERSON_EXTERNAL_IDENTIFIER,
                    $supplierId,
                );
                if (!hash_equals($existing['value_hash'], $inputHash)) {
                    throw new \DomainException(self::fieldNote(
                        'person_external_identifier',
                        'má u téhle osoby v evidenci jinou hodnotu. Dvě '
                        . 'různá čísla vedle sebe systém nepovede: nejdřív '
                        . 'ukončete platnost stávajícího záznamu, nebo '
                        . 'opravte zadanou hodnotu.',
                    ));
                }
                if ($existing['valid_from'] !== $validFrom
                    || $existing['source_kind'] !== $sourceKind
                    || $existing['source_receipt_id'] !== $sourceReceiptId
                    || !hash_equals($existing['source_reference_hash'], $sourceHash)
                ) {
                    throw new \DomainException(self::fieldNote(
                        'person_external_identifier',
                        'už v evidenci je se stejnou hodnotou, ale s jiným dnem '
                        . 'platnosti nebo jiným podkladem. Zadejte původní '
                        . 'den a podklad, nebo nejdřív ukončete platnost '
                        . 'stávajícího záznamu.',
                    ));
                }

                return [
                    'id' => $existing['id'],
                    'employee_id' => $existing['employee_id'],
                    'environment' => $existing['environment'],
                    'identifier_type' => $existing['identifier_type'],
                    'value_masked' => $existing['value_masked'],
                    'valid_from' => $existing['valid_from'],
                    'row_version' => $existing['row_version'],
                    'created' => false,
                ];
            }

            $this->assertPersonIdentifierFree(
                $supplierId,
                $environment,
                $employeeId,
                $normalizedValue,
            );
            $id = $this->repository->insertPersonExternalIdPlaceholder(
                $supplierId,
                $employeeId,
                $environment,
                'ik_mpsv',
                $validFrom,
                $sourceKind,
                $sourceReceiptId,
                $sourceHash,
                $createdBy,
            );
            $sealed = $this->sensitiveData->seal(
                $normalizedValue,
                PayrollSensitiveField::PERSON_EXTERNAL_IDENTIFIER,
                $supplierId,
                $id,
            );
            if (!$this->repository->sealPersonExternalId(
                $supplierId,
                $id,
                $sealed->ciphertext,
                $sealed->lookupHash,
                $sealed->masked,
            )) {
                // Totéž číslo mezitím zapsal souběžný požadavek.
                $this->assertPersonIdentifierFree(
                    $supplierId,
                    $environment,
                    $employeeId,
                    $normalizedValue,
                );
                throw new \DomainException(self::fieldNote(
                    'person_external_identifier',
                    'se mezitím zapsalo jinde. ' . self::REOPEN_FORM,
                ));
            }

            return [
                'id' => $id,
                'employee_id' => $employeeId,
                'environment' => $environment,
                'identifier_type' => 'ik_mpsv',
                'value_masked' => $sealed->masked,
                'valid_from' => $validFrom,
                'row_version' => 1,
                'created' => true,
            ];
        });
    }

    public function activePersonExternalIdMatches(
        int $supplierId,
        int $employeeId,
        string $environment,
        string $value,
    ): ?bool {
        $this->positive($supplierId, 'Firma');
        $this->positive($employeeId, 'Osoba');
        $this->environment($environment);
        $normalizedValue = self::oic($value);

        return $this->repository->transaction(function () use (
            $supplierId,
            $employeeId,
            $environment,
            $normalizedValue,
        ): ?bool {
            $existing = $this->repository->activePersonExternalId(
                $supplierId,
                $employeeId,
                $environment,
                'ik_mpsv',
            );
            if ($existing === null) {
                return null;
            }
            $plaintext = $this->sensitiveData->reveal(
                $existing['value_ciphertext'],
                PayrollSensitiveField::PERSON_EXTERNAL_IDENTIFIER,
                $supplierId,
                $existing['id'],
                PayrollRevealPurpose::SUBMISSION_CSSZ_REGISTRATION,
            );
            $storedHash = $this->sensitiveData->lookupHash(
                $plaintext,
                PayrollSensitiveField::PERSON_EXTERNAL_IDENTIFIER,
                $supplierId,
            );
            if (!hash_equals($existing['value_hash'], $storedHash)) {
                throw new \RuntimeException('Otisk OIČ neodpovídá ciphertextu.');
            }
            $inputHash = $this->sensitiveData->lookupHash(
                $normalizedValue,
                PayrollSensitiveField::PERSON_EXTERNAL_IDENTIFIER,
                $supplierId,
            );

            return hash_equals($existing['value_hash'], $inputHash);
        });
    }

    public function activeEmploymentExternalIdMatches(
        int $supplierId,
        int $employmentId,
        string $environment,
        string $value,
    ): ?bool {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->environment($environment);
        $normalizedValue = self::idPpv($value);

        return $this->repository->transaction(function () use (
            $supplierId,
            $employmentId,
            $environment,
            $normalizedValue,
        ): ?bool {
            $existing = $this->repository->activeExternalId(
                $supplierId,
                $employmentId,
                $environment,
                'id_ppv',
            );
            if ($existing === null) {
                return null;
            }
            $plaintext = $this->sensitiveData->reveal(
                $existing['value_ciphertext'],
                PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                $supplierId,
                $existing['id'],
                PayrollRevealPurpose::SUBMISSION_CSSZ_REGISTRATION,
            );
            $storedHash = $this->sensitiveData->lookupHash(
                $plaintext,
                PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                $supplierId,
            );
            if (!hash_equals($existing['value_hash'], $storedHash)) {
                throw new \RuntimeException(
                    'Otisk externího ID neodpovídá ciphertextu.',
                );
            }
            $inputHash = $this->sensitiveData->lookupHash(
                $normalizedValue,
                PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                $supplierId,
            );

            return hash_equals($existing['value_hash'], $inputHash);
        });
    }

    /**
     * @return array{
     *   id:int,employment_id:int,employee_id:int,environment:string,
     *   identifier_type:string,value_masked:string,valid_from:string,
     *   row_version:int,created:bool
     * }
     */
    public function assignEmploymentExternalId(
        int $supplierId,
        int $employmentId,
        string $environment,
        string $value,
        string $validFrom,
        string $sourceKind,
        string $sourceReference,
        ?int $sourceReceiptId,
        ?int $createdBy,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->environment($environment);
        $this->date(
            $validFrom,
            'Platnost identifikátoru pracovního vztahu od ČSSZ',
        );
        $this->allowed(
            $sourceKind,
            self::SOURCE_KINDS,
            'Zdroj identifikátoru pracovního vztahu od ČSSZ',
        );
        $this->optionalPositive($sourceReceiptId, 'Protokol o přijetí');
        $this->optionalPositive($createdBy, 'Uživatel');
        if (($sourceKind === 'trusted_receipt')
            !== ($sourceReceiptId !== null)
        ) {
            // Kontrakt volajícího, ne vstup účetní: viz assignPersonExternalId.
            throw new \InvalidArgumentException(
                'Zdroj identifikátoru pracovního vztahu od ČSSZ neodpovídá '
                . 'doloženému původu: číslo převzaté z protokolu musí mít '
                . 'odkaz na protokol, ručně opsané ho mít nesmí.',
            );
        }
        $value = self::idPpv($value);
        $sourceHash = $this->sensitiveData->keyedFingerprint(
            $this->evidenceReference($sourceReference),
            'employment-external-id-source',
            $supplierId,
        );

        return $this->repository->transaction(function () use (
            $supplierId,
            $employmentId,
            $environment,
            $value,
            $validFrom,
            $sourceKind,
            $sourceReceiptId,
            $sourceHash,
            $createdBy,
        ): array {
            $employment = $this->repository->lockEmployment(
                $supplierId,
                $employmentId,
            );
            if ($employment === null) {
                throw new \DomainException(self::EMPLOYMENT_NOT_FOUND);
            }
            if ($employment['start_date'] === null) {
                throw new \DomainException(self::fieldMessage(
                    'contract_start_on',
                    'chybí. Bez dne nástupu nejde určit, do jakého období '
                    . 'identifikátory od ČSSZ patří.',
                ));
            }
            if ($validFrom < $employment['start_date']
                || ($employment['end_date'] !== null
                    && $validFrom > $employment['end_date'])
            ) {
                throw new \DomainException(self::fieldNote(
                    'employment_external_identifier',
                    'má platnost mimo dobu trvání pracovního vztahu. Zadejte '
                    . 'den mezi nástupem a skončením vztahu.',
                ));
            }
            if ($sourceReceiptId !== null
                && !$this->repository->hasTrustedReceipt(
                    $supplierId,
                    $environment,
                    $sourceReceiptId,
                )
            ) {
                throw new \DomainException(self::RECEIPT_UNTRUSTED);
            }
            $existing = $this->repository->activeExternalId(
                $supplierId,
                $employmentId,
                $environment,
                'id_ppv',
            );
            if ($existing !== null) {
                $plaintext = $this->sensitiveData->reveal(
                    $existing['value_ciphertext'],
                    PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                    $supplierId,
                    $existing['id'],
                    PayrollRevealPurpose::SUBMISSION_CSSZ_REGISTRATION,
                );
                $storedHash = $this->sensitiveData->lookupHash(
                    $plaintext,
                    PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                    $supplierId,
                );
                if (!hash_equals($existing['value_hash'], $storedHash)) {
                    throw new \RuntimeException(
                        'Otisk externího ID neodpovídá ciphertextu.',
                    );
                }
                $inputHash = $this->sensitiveData->lookupHash(
                    $value,
                    PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                    $supplierId,
                );
                if (!hash_equals($existing['value_hash'], $inputHash)) {
                    throw new \DomainException(self::fieldNote(
                        'employment_external_identifier',
                        'má u tohohle vztahu v evidenci jinou hodnotu. '
                        . 'Dvě různá čísla vedle sebe systém nepovede: '
                        . 'nejdřív ukončete platnost stávajícího záznamu, '
                        . 'nebo opravte zadanou hodnotu.',
                    ));
                }
                if ($existing['valid_from'] !== $validFrom
                    || $existing['source_kind'] !== $sourceKind
                    || $existing['source_receipt_id'] !== $sourceReceiptId
                    || !hash_equals($existing['source_reference_hash'], $sourceHash)
                ) {
                    throw new \DomainException(self::fieldNote(
                        'employment_external_identifier',
                        'už v evidenci je se stejnou hodnotou, ale s jiným dnem '
                        . 'platnosti nebo jiným podkladem. Zadejte původní '
                        . 'den a podklad, nebo nejdřív ukončete platnost '
                        . 'stávajícího záznamu.',
                    ));
                }

                return [
                    'id' => $existing['id'],
                    'employment_id' => $existing['employment_id'],
                    'employee_id' => $existing['employee_id'],
                    'environment' => $existing['environment'],
                    'identifier_type' => $existing['identifier_type'],
                    'value_masked' => $existing['value_masked'],
                    'valid_from' => $existing['valid_from'],
                    'row_version' => $existing['row_version'],
                    'created' => false,
                ];
            }

            $this->assertEmploymentIdentifierFree(
                $supplierId,
                $environment,
                $employmentId,
                $value,
            );
            $id = $this->repository->insertExternalIdPlaceholder(
                $supplierId,
                $employment['employee_id'],
                $employmentId,
                $environment,
                'id_ppv',
                $validFrom,
                $sourceKind,
                $sourceReceiptId,
                $sourceHash,
                $createdBy,
            );
            $sealed = $this->sensitiveData->seal(
                $value,
                PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                $supplierId,
                $id,
            );
            if (!$this->repository->sealExternalId(
                $supplierId,
                $id,
                $sealed->ciphertext,
                $sealed->lookupHash,
                $sealed->masked,
            )) {
                // Totéž číslo mezitím zapsal souběžný požadavek.
                $this->assertEmploymentIdentifierFree(
                    $supplierId,
                    $environment,
                    $employmentId,
                    $value,
                );
                throw new \DomainException(self::fieldNote(
                    'employment_external_identifier',
                    'se mezitím zapsal jinde. ' . self::REOPEN_FORM,
                ));
            }

            return [
                'id' => $id,
                'employment_id' => $employmentId,
                'employee_id' => $employment['employee_id'],
                'environment' => $environment,
                'identifier_type' => 'id_ppv',
                'value_masked' => $sealed->masked,
                'valid_from' => $validFrom,
                'row_version' => 1,
                'created' => true,
            ];
        });
    }

    /**
     * ID PPV smí v jedné firmě a prostředí nést jediný záznam, a to napříč
     * celou historií (`uq_payroll_employment_external_id_value`). Dřív se
     * kolize poznala až na chybě databáze 1062 při zápisu hodnoty: akce
     * skončila chybou 500 a importy hlásily surový text SQL. Typicky jde
     * o osobu vedenou se dvěma vztahy (dvě dohody), z nichž jeden už číslo
     * nese.
     */
    private function assertEmploymentIdentifierFree(
        int $supplierId,
        string $environment,
        int $employmentId,
        string $value,
    ): void {
        $holder = $this->repository->employmentExternalIdHolder(
            $supplierId,
            $environment,
            'id_ppv',
            $this->sensitiveData->lookupHash(
                $value,
                PayrollSensitiveField::EMPLOYMENT_EXTERNAL_IDENTIFIER,
                $supplierId,
            ),
        );
        if ($holder === null) {
            return;
        }
        throw new PayrollExternalIdentifierConflict(
            self::fieldNote(
                'employment_external_identifier',
                $holder['employment_id'] === $employmentId
                    ? 'už tenhle vztah v evidenci má jako ukončený záznam, '
                        . 'takže ho znovu zapsat nejde. Zkontrolujte historii '
                        . 'identifikátorů na kartě vztahu.'
                    : 'už v evidenci patří jinému pracovnímu vztahu: '
                        . $holder['label'] . '. Jedno číslo od ČSSZ patří '
                        . 'jedinému vztahu. Jde-li o tentýž vztah vedený '
                        . 'dvakrát (například dvě dohody téže osoby), sloučte '
                        . 'je přes Další akce vztahu → Sloučit do jiného '
                        . 'vztahu. Jinak zkontrolujte opsané číslo.',
            ),
            'id_ppv',
            $holder['employee_id'],
            $holder['employment_id'],
        );
    }

    /** OIČ osoby, obdoba {@see assertEmploymentIdentifierFree()}. */
    private function assertPersonIdentifierFree(
        int $supplierId,
        string $environment,
        int $employeeId,
        string $value,
    ): void {
        $holder = $this->repository->personExternalIdHolder(
            $supplierId,
            $environment,
            'ik_mpsv',
            $this->sensitiveData->lookupHash(
                $value,
                PayrollSensitiveField::PERSON_EXTERNAL_IDENTIFIER,
                $supplierId,
            ),
        );
        if ($holder === null) {
            return;
        }
        throw new PayrollExternalIdentifierConflict(
            self::fieldNote(
                'person_external_identifier',
                $holder['employee_id'] === $employeeId
                    ? 'už tahle osoba v evidenci má jako ukončený záznam, '
                        . 'takže ho znovu zapsat nejde. Zkontrolujte historii '
                        . 'identifikátorů na kartě vztahu.'
                    : 'už v evidenci patří jiné osobě: ' . $holder['label']
                        . '. Osoba má jediné OIČ a dvě osoby ho sdílet '
                        . 'nemohou. Jde-li o tutéž osobu vedenou dvakrát, '
                        . 'ponechte jen jednu kartu osoby a vztahy převeďte '
                        . 'pod ni. Jinak zkontrolujte opsané číslo.',
            ),
            'ik_mpsv',
            $holder['employee_id'],
            null,
        );
    }

    /**
     * @return array{id:int,status:string,row_version:int,created:bool}
     */
    public function openResolutionTask(
        int $supplierId,
        int $employmentId,
        string $environment,
        string $taskKind,
        string $reasonCode,
        ?int $candidateCount,
        ?int $sourceReceiptId,
        ?int $assignedTo,
        ?int $createdBy,
    ): array {
        $this->positive($supplierId, 'Firma');
        $this->positive($employmentId, 'Pracovní vztah');
        $this->environment($environment);
        $this->allowed($taskKind, self::TASK_KINDS, 'Druh úkolu ke ztotožnění');
        $this->code($reasonCode, 'Důvod úkolu ke ztotožnění');
        if ($candidateCount !== null
            && ($candidateCount < 0 || $candidateCount > 1500)
        ) {
            // Číslo přichází z odpovědi ČSSZ, ne z ruky: mimo rozsah znamená
            // špatně přečtenou odpověď, ne nedopsaný formulář.
            throw new \InvalidArgumentException(
                'Počet osob, které ČSSZ nabídla jako možnou shodu, musí být '
                . 'číslo od 0 do 1500. Odpověď ČSSZ se nepodařilo přečíst, '
                . 'obraťte se prosím na podporu.',
            );
        }
        $this->optionalPositive($sourceReceiptId, 'Protokol o přijetí');
        $this->optionalPositive($assignedTo, 'Řešitel');
        $this->optionalPositive($createdBy, 'Uživatel');

        return $this->repository->transaction(function () use (
            $supplierId,
            $employmentId,
            $environment,
            $taskKind,
            $reasonCode,
            $candidateCount,
            $sourceReceiptId,
            $assignedTo,
            $createdBy,
        ): array {
            $employment = $this->repository->lockEmployment(
                $supplierId,
                $employmentId,
            );
            if ($employment === null) {
                throw new \DomainException(self::EMPLOYMENT_NOT_FOUND);
            }
            if ($sourceReceiptId !== null
                && !$this->repository->hasTrustedReceipt(
                    $supplierId,
                    $environment,
                    $sourceReceiptId,
                )
            ) {
                throw new \DomainException(self::RECEIPT_UNTRUSTED);
            }

            return $this->repository->openResolutionTask(
                $supplierId,
                $employment['employee_id'],
                $employmentId,
                $environment,
                $taskKind,
                $reasonCode,
                $candidateCount,
                $sourceReceiptId,
                $assignedTo,
                $createdBy,
            );
        });
    }

    public function resolveTask(
        int $supplierId,
        int $taskId,
        int $expectedRowVersion,
        string $environment,
        ?int $externalId,
        string $evidenceReference,
        int $resolvedBy,
    ): int {
        $this->positive($supplierId, 'Firma');
        $this->positive($taskId, 'Úkol ke ztotožnění osoby');
        $this->positive($expectedRowVersion, 'Verze úkolu ke ztotožnění');
        $this->environment($environment);
        $this->optionalPositive(
            $externalId,
            'Identifikátor pracovního vztahu od ČSSZ',
        );
        $this->positive($resolvedBy, 'Řešitel');
        $evidenceHash = $this->sensitiveData->keyedFingerprint(
            $this->evidenceReference($evidenceReference),
            'identity-resolution-evidence',
            $supplierId,
        );

        return $this->repository->transaction(function () use (
            $supplierId,
            $taskId,
            $expectedRowVersion,
            $environment,
            $externalId,
            $evidenceHash,
            $resolvedBy,
        ): int {
            $task = $this->repository->lockResolutionTask(
                $supplierId,
                $taskId,
                $environment,
            );
            if ($task === null) {
                throw new \DomainException(
                    'Úkol ke ztotožnění osoby se v téhle firmě nenašel. '
                    . 'Nejspíš je už vyřešený, nebo patří druhému prostředí '
                    . '(ostré, nebo testovací). Načtěte seznam úkolů znovu.',
                );
            }
            if ($task['row_version'] !== $expectedRowVersion) {
                /*
                 * Optimistický zámek: úkol mezitím uzavřel někdo jiný a tichý
                 * přepis by smazal cizí doložení. Zůstává výjimkou.
                 */
                throw new \DomainException(
                    'Úkol ke ztotožnění osoby mezitím změnil někdo jiný. '
                    . 'Načtěte úkol znovu, ať se cizí zápis nepřepíše.',
                );
            }
            if ($task['task_kind'] === 'employment_external_id') {
                if ($externalId === null) {
                    throw new \InvalidArgumentException(self::fieldNote(
                        'employment_external_identifier',
                        'chybí. Úkol na přiřazení pracovního vztahu jde '
                        . 'uzavřít, jen když je číslo od ČSSZ známé.',
                    ));
                }
                $resolved = $this->repository->externalIdById(
                    $supplierId,
                    $externalId,
                    $environment,
                );
                if ($resolved === null
                    || $resolved['employment_id']
                        !== $task['employment_id']
                    || $resolved['employee_id']
                        !== $task['employee_id']
                ) {
                    throw new \DomainException(self::fieldNote(
                        'employment_external_identifier',
                        'patří jinému pracovnímu vztahu nebo jiné osobě, než '
                        . 'jaké úkol řeší. Vyberte číslo evidované u téhle '
                        . 'osoby.',
                    ));
                }
            } elseif ($externalId !== null) {
                throw new \InvalidArgumentException(
                    'Úkol ke ztotožnění osoby se uzavírá osobním '
                    . 'identifikačním číslem (OIČ / IK MPSV), ne '
                    . 'identifikátorem pracovního vztahu (ID PPV). Pole '
                    . 's ID PPV nechte prázdné.',
                );
            }

            return $this->repository->resolveTask(
                $supplierId,
                $taskId,
                $expectedRowVersion,
                $externalId,
                $evidenceHash,
                $resolvedBy,
            );
        });
    }

    /**
     * @param array{
     *   id:int,employee_id:int,environment:string,identifier_type:string,
     *   value_ciphertext:string,value_hash:string,value_masked:string,
     *   valid_from:string,valid_to:?string,source_kind:string,
     *   source_receipt_id:?int,source_reference_hash:string,row_version:int
     * }|array{
     *   id:int,employee_id:int,employment_id:int,environment:string,
     *   identifier_type:string,value_ciphertext:string,value_hash:string,
     *   value_masked:string,valid_from:string,valid_to:?string,
     *   source_kind:string,source_receipt_id:?int,
     *   source_reference_hash:string,row_version:int
     * } $stored
     * @return array{
     *   id:int,identifier_type:string,value:string,valid_from:string,
     *   valid_to:?string,source_kind:string,source_receipt_id:?int,
     *   source_reference_hash:string,row_version:int
     * }
     */
    private function revealExternalIdentifier(
        array $stored,
        PayrollSensitiveField $field,
        int $supplierId,
        PayrollRevealPurpose $purpose =
            PayrollRevealPurpose::SUBMISSION_CSSZ_REGISTRATION,
    ): array {
        $plaintext = $this->sensitiveData->reveal(
            (string) $stored['value_ciphertext'],
            $field,
            $supplierId,
            (int) $stored['id'],
            $purpose,
        );
        $hash = $this->sensitiveData->lookupHash(
            $plaintext,
            $field,
            $supplierId,
        );
        if (!hash_equals((string) $stored['value_hash'], $hash)) {
            throw new \RuntimeException(
                'Otisk externího identifikátoru neodpovídá ciphertextu.',
            );
        }

        return [
            'id' => (int) $stored['id'],
            'identifier_type' => (string) $stored['identifier_type'],
            'value' => $plaintext,
            'valid_from' => (string) $stored['valid_from'],
            'valid_to' => $stored['valid_to'] === null
                ? null
                : (string) $stored['valid_to'],
            'source_kind' => (string) $stored['source_kind'],
            'source_receipt_id' => $stored['source_receipt_id'] === null
                ? null
                : (int) $stored['source_receipt_id'],
            'source_reference_hash' => (string) $stored['source_reference_hash'],
            'row_version' => (int) $stored['row_version'],
        ];
    }

    /**
     * @param array{
     *   id:int,value_masked:string,valid_from:string,valid_to:?string,
     *   source_kind:string,row_version:int
     * } $stored
     * @return array{
     *   id:int,value_masked:string,valid_from:string,valid_to:?string,
     *   source_kind:string,row_version:int
     * }
     */
    private function maskedExternalIdentifier(array $stored): array
    {
        return [
            'id' => (int) $stored['id'],
            'value_masked' => (string) $stored['value_masked'],
            'valid_from' => (string) $stored['valid_from'],
            'valid_to' => $stored['valid_to'] === null
                ? null
                : (string) $stored['valid_to'],
            'source_kind' => (string) $stored['source_kind'],
            'row_version' => (int) $stored['row_version'],
        ];
    }

    /**
     * Varování před podáním přihlášky, která podání NEBLOKUJÍ.
     *
     * Překryv se stejným druhem činnosti a ZMR ČSSZ odmítne (603/604), jenže
     * aplikace neví, jestli předchozí vztah už ČSSZ neodhlásila jinudy —
     * proto varování s návodem, ne zákaz.
     *
     * @return list<array{code:string,field:string,message:string,employment_id:int}>
     */
    public function registrationWarnings(int $supplierId, int $employmentId): array
    {
        $warnings = [];
        foreach ($this->repository->overlappingSameActivityEmployments(
            $supplierId,
            $employmentId,
        ) as $other) {
            $period = $other['end_on'] === null
                ? 'od ' . $other['start_on']
                : $other['start_on'] . ' až ' . $other['end_on'];
            $warnings[] = [
                'code' => 'registration_overlap_same_activity',
                'field' => 'employment.activity_code',
                'employment_id' => $other['employment_id'],
                'message' => 'Zaměstnanec má u firmy další pracovní vztah „'
                    . $other['code'] . '" (' . $period . ') se stejným druhem '
                    . 'činnosti „' . $other['activity_code'] . '" a stejným '
                    . 'příznakem zaměstnání malého rozsahu, který se s tímto '
                    . 'časově překrývá. ČSSZ takovou přihlášku odmítne '
                    . '(chyba 603 nebo 604). U navazujícího vztahu nejdřív '
                    . 'odhlaste předchozí (REGZEC A2), jinak u tohoto vztahu '
                    . 'zvolte jiný kód druhu činnosti (např. 2 místo 1) na '
                    . 'kartě pracovního vztahu → sjednané podmínky.',
            ];
        }

        return $warnings;
    }

    /**
     * @param array<string,mixed> $stored
     * @return array<string,mixed>
     */
    public function decodeA1Profile(
        array $stored,
        PayrollRevealPurpose $purpose = PayrollRevealPurpose::SUBMISSION_CSSZ_REGISTRATION,
    ): array
    {
        $canonical = $this->sensitiveData->reveal(
            (string) $stored['profile_ciphertext'],
            PayrollSensitiveField::REGISTRATION_A1_PROFILE,
            (int) $stored['supplier_id'],
            (int) $stored['employment_id'],
            $purpose,
        );
        $hash = $this->sensitiveData->lookupHash(
            $canonical,
            PayrollSensitiveField::REGISTRATION_A1_PROFILE,
            (int) $stored['supplier_id'],
        );
        if (!hash_equals((string) $stored['profile_hash'], $hash)) {
            throw new \RuntimeException(
                'Otisk autoritativního profilu REGZEC A1 neodpovídá ciphertextu.',
            );
        }
        try {
            $profile = json_decode(
                $canonical,
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (\JsonException $exception) {
            throw new \RuntimeException(
                'Údaje pro přihlášku REGZEC A1 nejsou platný JSON.',
                previous: $exception,
            );
        }
        if (!is_array($profile) || array_is_list($profile)) {
            throw new \RuntimeException(
                'Údaje pro přihlášku REGZEC A1 nemají platnou strukturu.',
            );
        }
        // Profil uložený 3. až 11. 11. 2026 pro nástup v roce 2027 mohl nést
        // kód 2219 z iSMS ČSÚ; je to tisková chyba za 2119 (EDV REGZEC27
        // 1.5.0.3). Převádí se při čtení, data se nemění.
        if (is_array($profile['employment'] ?? null)
            && is_string($profile['employment']['employment_status_code'] ?? null)
        ) {
            $profile['employment']['employment_status_code'] = PayrollRegistrationEmploymentStatusCodebook::normalize(
                $profile['employment']['employment_status_code'],
            );
        }

        return $profile;
    }

    /**
     * Kostra rozpracovaného profilu.
     *
     * Koncept se neověřuje, ale ani se neukládá cokoliv: zapíše se jen tenhle
     * výčet klíčů, aby se do zapečetěného blobu nedostal cizí obsah a aby měl
     * koncept stejný tvar jako ověřený snímek. Chybějící hodnota je `null`,
     * ne dohadovaná náhrada.
     *
     * @var array<string,string>
     */
    private const A1_DRAFT_ADDRESS = [
        'street' => 'text:255',
        'house_number' => 'text:12',
        'orientation_number' => 'text:12',
        'city' => 'text:255',
        'postal_code' => 'text:12',
        'country_code' => 'text:2',
        'ruian_point' => 'text:20',
    ];

    /** @var array<string,string|array<string,string>> */
    private const A1_DRAFT_SHAPE = [
        'permanent_address' => self::A1_DRAFT_ADDRESS,
        'czech_residence_address' => self::A1_DRAFT_ADDRESS,
        'contact_address' => self::A1_DRAFT_ADDRESS,
        'health_insurance_code' => 'text:3',
        'tax_residency' => [
            'country_code' => 'text:2',
            'identifier_type' => 'text:3',
            'identifier' => 'text:64',
        ],
        'employment' => [
            'activity_code' => 'text:3',
            'relationship_detail_code' => 'text:1',
            'actual_start_on' => 'text:10',
            'contract_start_on' => 'text:10',
            'small_scale' => 'bool',
            'employment_status_code' => 'text:4',
            'work_mode_code' => 'text:2',
            'continuous_operation' => 'bool',
            'prevailing_workplace_code' => 'text:2',
            'expected_workplaces' => 'text:500',
            'contract_workplace' => 'text:255',
            'workplace_city' => 'text:255',
            'workplace_municipality_code' => 'text:12',
            'profession_code' => 'text:12',
            'required_education_code' => 'text:4',
            'position_name' => 'text:255',
            'leadership' => 'bool',
        ],
        'pension' => [
            'type_code' => 'text:3',
            'received_from' => 'text:10',
            'early_retirement' => 'bool',
            'reduced_retirement_age' => 'bool',
        ],
        'facts' => [
            'highest_education_code' => 'text:4',
            'disability_card' => 'bool',
        ],
        'foreign_legislation' => [
            'applies' => 'bool',
            'country_code' => 'text:2',
        ],
        'proof_identity' => [
            'type_code' => 'text:3',
            'number' => 'text:64',
            'foreign_issuer' => 'text:255',
            'country_code' => 'text:2',
        ],
        'foreign_worker' => [
            'free_access' => 'bool',
            'free_access_reason_code' => 'text:4',
            'permit_type_code' => 'text:4',
            'issuing_labour_office_code' => 'text:8',
            'permit_identifier' => 'text:64',
            'permit_from' => 'text:10',
            'permit_to' => 'text:10',
        ],
    ];

    /**
     * Cizozemský nositel pojištění (`forin`). Do konceptu se zapisuje jen
     * vyplněný oddíl, aby koncepty bez něj zůstaly beze změny.
     *
     * @var array<string,string>
     */
    private const A1_DRAFT_FOREIGN_INSURANCE = [
        'current' => 'text:16',
        'name' => 'text:255',
        'street' => 'text:255',
        'house_number' => 'text:32',
        'orientation_number' => 'text:32',
        'postal_code' => 'text:32',
        'city' => 'text:255',
        'country_code' => 'text:2',
        'identifier' => 'text:64',
        'sector' => 'text:2',
    ];

    /** @var array<string,string> */
    private const A1_DRAFT_RESTRICTION = [
        'type_code' => 'text:3',
        'from' => 'text:10',
        'to' => 'text:10',
    ];

    /** @var array<string,string> */
    private const A1_DRAFT_ATTACHMENT = [
        'name' => 'text:255',
        'description' => 'text:255',
        'data_base64' => 'text:20000000',
    ];

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function a1DraftData(array $input): array
    {
        $draft = [];
        foreach (self::A1_DRAFT_SHAPE as $key => $shape) {
            $draft[$key] = $this->a1DraftValue($input[$key] ?? null, $shape);
        }
        // Trvalý pobyt je v ověřeném snímku vždy objekt; koncept drží stejnou
        // kostru, ať se rozpracovaný a ověřený profil čtou stejným kódem.
        $draft['permanent_address'] ??= $this->a1DraftValue(
            [],
            self::A1_DRAFT_ADDRESS,
        );
        if (is_array($draft['facts'])) {
            $draft['facts']['health_restrictions'] = $this->a1DraftList(
                is_array($input['facts'] ?? null)
                    ? ($input['facts']['health_restrictions'] ?? null)
                    : null,
                self::A1_DRAFT_RESTRICTION,
                20,
            );
        }
        $draft['tax_residency'] = is_array($draft['tax_residency'])
            ? $draft['tax_residency'] + ['residence_address' => $this->a1DraftValue(
                is_array($input['tax_residency'] ?? null)
                    ? ($input['tax_residency']['residence_address'] ?? null)
                    : null,
                self::A1_DRAFT_ADDRESS,
            )]
            : null;
        $draft['attachments'] = $this->a1DraftList(
            $input['attachments'] ?? null,
            self::A1_DRAFT_ATTACHMENT,
            9,
        );
        // Platnost pobytu (REGZEC27, ID 10568/10569) se do konceptu zapisuje
        // jen vyplněná, aby koncepty bez ní zůstaly beze změny.
        if (is_array($draft['foreign_worker'])) {
            $stay = $this->a1DraftValue(
                is_array($input['foreign_worker'] ?? null) ? $input['foreign_worker'] : null,
                ['stay_valid_from' => 'text:10', 'stay_valid_to' => 'text:10'],
            );
            if (is_array($stay)) {
                $draft['foreign_worker'] += array_filter(
                    $stay,
                    static fn (mixed $item): bool => $item !== null,
                );
            }
        }
        $foreignInsurance = $this->a1DraftValue(
            $input['foreign_insurance'] ?? null,
            self::A1_DRAFT_FOREIGN_INSURANCE,
        );
        if (is_array($foreignInsurance)
            && array_filter($foreignInsurance, static fn (mixed $item): bool => $item !== null) !== []
        ) {
            $draft['foreign_insurance'] = $foreignInsurance;
        }

        return $draft;
    }

    /**
     * @param string|array<string,string> $shape
     */
    private function a1DraftValue(mixed $value, string|array $shape): mixed
    {
        if (is_array($shape)) {
            if (!is_array($value) || array_is_list($value)) {
                return null;
            }
            $result = [];
            foreach ($shape as $key => $child) {
                $result[$key] = $this->a1DraftValue($value[$key] ?? null, $child);
            }

            return $result;
        }
        if ($shape === 'bool') {
            return is_bool($value) ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === ''
            ? null
            : mb_substr($trimmed, 0, (int) substr($shape, strlen('text:')));
    }

    /**
     * @param array<string,string> $shape
     * @return list<array<string,mixed>>
     */
    private function a1DraftList(mixed $value, array $shape, int $limit): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return [];
        }
        $result = [];
        foreach (array_slice($value, 0, $limit) as $item) {
            $row = $this->a1DraftValue($item, $shape);
            if (is_array($row)) {
                $result[] = $row;
            }
        }

        return $result;
    }

    /** @return array<string,mixed> */
    private function a1ProfileData(PayrollRegistrationA1Snapshot $snapshot): array
    {
        return [
            'permanent_address' => $snapshot->permanentAddress,
            'tax_residency' => $snapshot->taxResidency,
            'employment' => $snapshot->employment,
            'pension' => $snapshot->pension,
            'health_insurance_code' => $snapshot->healthInsuranceCode,
            'facts' => $snapshot->facts,
            'foreign_legislation' => $snapshot->foreignLegislation,
            'proof_identity' => $snapshot->proofIdentity,
            'foreign_worker' => $snapshot->foreignWorker,
            'czech_residence_address' => $snapshot->czechResidenceAddress,
            'contact_address' => $snapshot->contactAddress,
            'attachments' => $snapshot->attachments,
        ] + ($snapshot->foreignInsurance === null
            ? []
            : ['foreign_insurance' => $snapshot->foreignInsurance]);
    }

    /**
     * @param array<string,mixed> $stored
     * @return array<string,mixed>
     */
    private function a1Source(array $stored): array
    {
        return [
            'source_key' => 'payroll_registration_a1_profile',
            'source_id' => (int) $stored['id'],
            'row_version' => (int) $stored['row_version'],
            'reference_hash' => (string) $stored['reference_hash'],
            'supplier_id' => (int) $stored['supplier_id'],
            'employee_id' => (int) $stored['employee_id'],
            'employment_id' => (int) $stored['employment_id'],
            'effective_on' => (string) $stored['effective_on'],
        ];
    }

    /**
     * @param array<string,mixed> $stored
     * @param array<string,mixed> $profile
     * @param list<array{field:?string,code:string,message:string}> $problems
     * @return array<string,mixed>
     */
    private function publicA1Profile(
        array $stored,
        array $profile,
        bool $created,
        array $problems = [],
    ): array {
        return array_merge($profile, [
            'effective_on' => (string) $stored['effective_on'],
            'row_version' => (int) $stored['row_version'],
            'status' => (string) ($stored['status'] ?? 'verified'),
            'reference_hash' => (string) $stored['reference_hash'],
            'created_at' => (string) $stored['created_at'],
            'created' => $created,
            'problems' => $problems,
        ]);
    }

    /**
     * Věta o konkrétním údaji: lidský název, co je s ním konkrétně za potíž,
     * a kam se pro něj jde. Slovník je společný pro celý registrační řetězec,
     * viz {@see PayrollRegistrationFieldVocabulary}.
     *
     * Technická cesta patří na konec do závorky jen tam, kde ji nemá kam dát
     * struktura `problems`. Kde se plní pole `field`, se `$withReference`
     * vypíná, ať se název pole ve výsledku nezdvojí.
     */
    private static function fieldMessage(
        string $path,
        string $expectation,
        bool $withReference = true,
    ): string {
        return self::fieldNote(
            $path,
            $expectation . ' '
                . PayrollRegistrationFieldVocabulary::describe($path),
            $withReference,
        );
    }

    /**
     * Totéž bez věty „kam jít" — pro situace, kde `$expectation` už sama
     * říká, co dělat („ukončete platnost stávajícího záznamu", „načtěte
     * protokol"). Obecné „vyplňte to tady" by tam radu popřelo.
     */
    private static function fieldNote(
        string $path,
        string $expectation,
        bool $withReference = true,
    ): string {
        return PayrollRegistrationFieldVocabulary::label($path)
            . ' ' . $expectation
            . ($withReference
                ? PayrollRegistrationFieldVocabulary::reference($path)
                : '');
    }

    /**
     * Normalizované OIČ / IK MPSV: přesně 10 číslic se správnou kontrolní
     * číslicí ({@see oicChecksumValid()}). Veřejné, aby stejné pravidlo mohl
     * zavolat i náhled importu, který nic nezapisuje.
     *
     * @throws \InvalidArgumentException s větou pro účetní
     */
    public static function oic(string $value): string
    {
        $normalized = preg_replace('/\s+/u', '', trim($value));
        if (!is_string($normalized)
            || preg_match('/^[0-9]{10}$/D', $normalized) !== 1
        ) {
            throw new \InvalidArgumentException(self::fieldMessage(
                'person_external_identifier',
                'musí mít přesně 10 číslic, bez mezer, lomítek a písmen.',
            ));
        }
        if (!self::oicChecksumValid($normalized)) {
            throw new \InvalidArgumentException(self::fieldNote(
                'person_external_identifier',
                'má 10 číslic, ale poslední z nich nesedí na kontrolní '
                . 'výpočet. Porovnejte opis s protokolem od ČSSZ, nejspíš '
                . 'jsou přehozené dvě číslice.',
            ));
        }

        return $normalized;
    }

    /**
     * Kontrolní číslice OIČ / IK MPSV (modulo 11): zbytek prvních devíti
     * číslic po dělení 11. Zbytek 10 se do jedné číslice nevejde a stejně jako
     * u rodného čísla se zapisuje nulou — takové OIČ ČSSZ přiděluje i přijímá.
     */
    public static function oicChecksumValid(string $digits): bool
    {
        if (preg_match('/^[0-9]{10}$/D', $digits) !== 1) {
            return false;
        }

        return ((int) substr($digits, 0, 9)) % 11 % 10 === (int) $digits[9];
    }

    private static function idPpv(string $value): string
    {
        $normalized = preg_replace('/\s+/u', '', trim($value));
        if (!is_string($normalized)
            || preg_match('/^[0-9]{1,22}$/D', $normalized) !== 1
        ) {
            throw new \InvalidArgumentException(self::fieldMessage(
                'employment_external_identifier',
                'musí mít 1 až 22 číslic, bez mezer, lomítek a písmen.',
            ));
        }

        return $normalized;
    }

    /** @param array<string,mixed> $source */
    private function optionalText(
        array $source,
        string $key,
        int $maxLength,
    ): ?string {
        if (!array_key_exists($key, $source) || $source[$key] === null) {
            return null;
        }
        if (!is_string($source[$key])) {
            throw new \InvalidArgumentException(
                self::fieldMessage($key, 'musí být text.'),
            );
        }
        $value = trim($source[$key]);
        if ($value === '') {
            throw new \InvalidArgumentException(self::fieldMessage(
                $key,
                'obsahuje jen mezery. Buď hodnotu vyplňte, nebo pole nechte '
                . 'úplně prázdné.',
            ));
        }
        if (mb_strlen($value, 'UTF-8') > $maxLength) {
            throw new \InvalidArgumentException(self::fieldMessage(
                $key,
                "má víc než {$maxLength} znaků. Zkraťte zadanou hodnotu.",
            ));
        }
        if (preg_match('/[\x00-\x1F\x7F]/u', $value) === 1) {
            throw new \InvalidArgumentException(self::fieldMessage(
                $key,
                'obsahuje neviditelný řídicí znak. Přepište hodnotu ručně, '
                . 'nejspíš se vložila kopírováním z jiného programu.',
            ));
        }

        return $value;
    }

    /** @param array<string,mixed> $source */
    private function optionalDate(array $source, string $key): ?string
    {
        if (!array_key_exists($key, $source) || $source[$key] === null) {
            return null;
        }
        if (!is_string($source[$key])) {
            throw new \InvalidArgumentException(self::fieldMessage(
                $key,
                'musí být datum ve tvaru RRRR-MM-DD.',
            ));
        }
        $this->date(
            $source[$key],
            PayrollRegistrationFieldVocabulary::label($key),
        );

        return $source[$key];
    }

    /** @param array<string,mixed> $source */
    private function optionalCountry(array $source, string $key): ?string
    {
        $value = $this->optionalText($source, $key, 2);
        if ($value === null) {
            return null;
        }
        $value = strtoupper($value);
        if (preg_match('/^[A-Z]{2}$/D', $value) !== 1) {
            throw new \InvalidArgumentException(self::fieldMessage(
                $key,
                'musí být dvoupísmenný kód státu, například CZ nebo SK.',
            ));
        }
        $valid = $key === 'citizenship_country_code'
            ? PayrollRegistrationCodebooks::isCitizenship($value)
            : PayrollRegistrationCodebooks::isCountry($value);
        if (!$valid) {
            throw new \InvalidArgumentException(self::fieldMessage(
                $key,
                'není v číselníku států, teď je „' . $value . '". Vyberte stát z nabídky.',
            ));
        }

        return $value;
    }

    /**
     * @param array<string,mixed> $source
     * @param list<string> $allowed
     */
    private function optionalEnum(
        array $source,
        string $key,
        array $allowed,
    ): ?string {
        $value = $this->optionalText($source, $key, 32);
        if ($value !== null && !in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException(self::fieldMessage(
                $key,
                'má hodnotu, kterou systém nezná. Vyberte jednu '
                . 'z nabízených možností.',
            ));
        }

        return $value;
    }

    private function nullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            // Porušená integrita dat, ne nevyplněný vstup: v evidenci je
            // hodnota cizího typu, se kterou se dál počítat nedá.
            throw new \UnexpectedValueException(
                'V evidenci identity osoby je uložená hodnota, která není '
                . 'text. Jde o nesrovnalost v datech, obraťte se prosím '
                . 'na podporu.',
            );
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function evidenceReference(string $value): string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 500) {
            throw new \InvalidArgumentException(
                'Odkaz na podklad, ze kterého se čísla od ČSSZ přebírají, '
                . 'chybí nebo je delší než 500 znaků. Napište krátký popis '
                . 'podkladu, například číslo protokolu o přijetí.',
            );
        }
        if (preg_match('/[\x00-\x1F\x7F]/u', $value) === 1) {
            throw new \InvalidArgumentException(
                'Odkaz na podklad obsahuje neviditelný řídicí znak. Přepište '
                . 'text ručně, nejspíš se vložil kopírováním z jiného '
                . 'programu.',
            );
        }

        return $value;
    }

    private function date(string $value, string $label): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException(
                "{$label} není platné datum ve tvaru RRRR-MM-DD.",
            );
        }
    }

    private function environment(string $environment): void
    {
        $this->allowed($environment, self::ENVIRONMENTS, 'Prostředí');
    }

    /** @param list<string> $allowed */
    private function allowed(
        string $value,
        array $allowed,
        string $label,
    ): void {
        if (!in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException(
                "{$label}: tuhle hodnotu systém nezná. Vyberte jednu "
                . 'z nabízených možností.',
            );
        }
    }

    private function code(string $value, string $label): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $value) !== 1) {
            throw new \InvalidArgumentException(
                "{$label}: kód smí mít nejvýš 64 znaků a obsahovat jen malá "
                . 'písmena bez diakritiky, číslice, tečku, podtržítko '
                . 'a pomlčku.',
            );
        }
    }

    /**
     * ID sem přichází z adresy nebo z načteného formuláře, ne z ruky účetní.
     * Věta proto neříká „vyplňte", ale „otevřete znovu": vyplnit se to nedá.
     */
    private function positive(int $value, string $label): void
    {
        if ($value <= 0) {
            throw new \InvalidArgumentException(
                "{$label}: odkaz na záznam je poškozený. Vraťte se "
                . 'na přehled a otevřete záznam znovu.',
            );
        }
    }

    private function optionalPositive(?int $value, string $label): void
    {
        if ($value !== null) {
            $this->positive($value, $label);
        }
    }
}
