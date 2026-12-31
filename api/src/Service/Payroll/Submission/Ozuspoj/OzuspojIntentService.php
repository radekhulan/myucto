<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Ozuspoj;

use MyInvoice\Repository\Payroll\PayrollDiscountIntentRepository;
use MyInvoice\Service\Payroll\Employment\PayrollOpenAgreements;
use MyInvoice\Service\Payroll\SocialInsurance\SocialPartTimeDiscountAgeCondition;
use MyInvoice\Service\Payroll\SocialInsurance\SocialPartTimeDiscountReason;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionCalendar;
use MyInvoice\Service\Payroll\Submission\Sickness\CsszWorkplaceCatalog;
use Psr\Clock\ClockInterface;

/**
 * Evidence záměrů uplatňovat slevu na pojistném — životní cyklus bez transportu.
 *
 * Tři rozhodnutí, na kterých vrstva stojí:
 *
 * 1. **Záměr zakládá nárok teprve PŘIJETÍM.** Stav `accepted` smí nastavit jen
 *    zápis výsledku od ČSSZ s dnem doručení; do té doby se sleva neuplatní.
 *    § 7a odst. 5 mluví o okamžiku doručení, ne o tom, že jsme něco připravili.
 * 2. **Souběh u téhož zaměstnavatele hlídáme, souběh u JINÉHO zaměstnavatele
 *    ne.** § 7a odst. 2 věta druhá zakazuje slevu z více zaměstnání u téhož
 *    zaměstnavatele, a to zjistit umíme. Kdo oznámil první napříč
 *    zaměstnavateli (§ 7a odst. 5 věta třetí), ví podle § 23f odst. 1 a 2
 *    jedině ČSSZ — odhadovat to by znamenalo tvrdit nárok, který nemusí být.
 * 3. **Důvod slevy se do oznámení nedává, ale eviduje se.** § 23e odst. 1 pouští
 *    do OZUSPOJ jen údaje podle § 23f odst. 3 písm. a) a b); důvod podle
 *    § 23d odst. 1 písm. b) přesto musí zaměstnavatel mít ve své evidenci,
 *    takže se ukládá do záměru.
 */
final readonly class OzuspojIntentService
{
    public function __construct(
        private PayrollDiscountIntentRepository $intents,
        private OzuspojDeadlinePolicy $deadlines,
        private OzuspojClaimDeadlinePolicy $claimDeadlines,
        private ClockInterface $clock,
    ) {}

    /**
     * @return list<array<string,mixed>>
     */
    public function list(
        int $supplierId,
        string $environment,
        ?int $employmentId = null,
    ): array {
        $rows = $this->intents->listForSupplier(
            $supplierId,
            $environment,
            $employmentId,
        );
        $registrations = $this->intents->registrationSubmittedOn(
            $supplierId,
            $environment,
            array_map(static fn (array $row): int => (int) $row['employment_id'], $rows),
        );

        return array_map(
            fn (array $row): array => $this->describe(
                $row,
                $registrations[(int) $row['employment_id']] ?? null,
            ),
            $rows,
        );
    }

    /**
     * Den podání přihlášky zaměstnance, od kterého smí ČSSZ záměr nejdříve
     * evidovat (§ 7a odst. 5 věta druhá); `null`, když o přihlášce nevíme.
     */
    public function registrationSubmittedOn(
        int $supplierId,
        string $environment,
        int $employmentId,
    ): ?string {
        return $this->intents->registrationSubmittedOn(
            $supplierId,
            $environment,
            [$employmentId],
        )[$employmentId] ?? null;
    }

    /** @return array<string,mixed> */
    public function create(
        int $supplierId,
        string $environment,
        int $employmentId,
        string $intentFrom,
        ?string $employeeInformedOn,
        int $createdBy,
    ): array {
        $context = $this->requireContext($supplierId, $employmentId, $intentFrom);
        $reason = SocialPartTimeDiscountReason::tryFrom(
            is_string($context['social_part_time_discount_reason'] ?? null)
                ? $context['social_part_time_discount_reason']
                : '',
        );
        if ($reason === null) {
            throw new OzuspojException(
                'ozuspoj_discount_reason_missing',
                'Pracovní vztah nemá k tomuhle dni vyplněný důvod slevy podle § 7a odst. 1. Doplňte ho v kartě vztahu a záměr založte znovu.',
            );
        }
        $this->assertAgeConditionNotViolated($reason, $context, $intentFrom);
        $employmentStart = $this->employmentStart($context);
        if ($intentFrom < $employmentStart) {
            throw new OzuspojException(
                'ozuspoj_intent_before_employment',
                'Záměr nelze oznámit ke dni před vznikem pracovního vztahu.',
            );
        }
        $endDate = $context['end_date'] ?? null;
        if (is_string($endDate) && $endDate !== '' && $intentFrom > $endDate) {
            throw new OzuspojException(
                'ozuspoj_intent_after_employment',
                'Záměr nelze oznámit ke dni po skončení pracovního vztahu.',
            );
        }
        $employeeId = (int) $context['employee_id'];
        $overlapping = $this->intents->overlappingForEmployee(
            $supplierId,
            $environment,
            $employeeId,
            $intentFrom,
            null,
        );
        if ($overlapping !== []) {
            throw new OzuspojException(
                'ozuspoj_intent_overlaps',
                'Za tuhle osobu už je na překrývající se období evidovaný záměr. Slevu lze podle § 7a odst. 2 uplatnit jen z jednoho zaměstnání u téhož zaměstnavatele; ukončete nejdřív ten stávající.',
            );
        }
        $osszCode = $this->osszCode($context);
        $registeredOn = $this->registrationSubmittedOn(
            $supplierId,
            $environment,
            $employmentId,
        );
        $window = $this->deadlines->forIntentStart($intentFrom, $registeredOn);
        if ($employeeInformedOn !== null) {
            $this->assertDate($employeeInformedOn);
        }
        $id = $this->intents->insert(
            $supplierId,
            $environment,
            $employeeId,
            $employmentId,
            $reason->value,
            $intentFrom,
            $osszCode,
            $employeeInformedOn,
            $createdBy,
        );
        $stored = $this->intents->find($supplierId, $environment, $id);
        if ($stored === null) {
            throw new OzuspojException(
                'ozuspoj_intent_not_stored',
                'Záměr se nepodařilo uložit.',
            );
        }

        return $this->describe($stored, $registeredOn) + ['window' => [
            'earliest_notification_on' => $window->earliestNotificationOn,
            'due_on' => $window->dueOn,
        ]];
    }

    /**
     * Převzetí záměru, který ČSSZ přijala od předchozího mzdového programu
     * (datová věta OZUSPOJ23 typ 1 a den doručení z protokolu).
     *
     * Jde stejnou cestou jako {@see self::create()}: důvod slevy z podmínek
     * vztahu, trvání vztahu, souběh u téhož zaměstnavatele, a stejnými
     * mezemi doručení jako zápis přijetí (§ 7a odst. 5). Liší se jen tím, že
     * nevzniká podání z MyÚčta: záměr je rovnou přijatý a nese příznak
     * převzatého podání, takže se k němu neeviduje povinnost oznámení.
     * Opakované převzetí téhož souboru vrátí už založený záměr.
     *
     * @return array<string,mixed> popis záměru + `import_status` created|unchanged
     */
    public function importPredecessorStart(
        int $supplierId,
        string $environment,
        int $employmentId,
        string $intentFrom,
        int $osszCode,
        string $acceptedOn,
        string $predecessorSource,
        string $predecessorReference,
        int $createdBy,
    ): array {
        $this->assertDate($acceptedOn);
        $existing = $this->intents->findByScope($supplierId, $environment, $employmentId, $intentFrom);
        if ($existing !== null) {
            if (($existing['predecessor_source'] ?? null) === $predecessorSource
                && (string) $existing['accepted_on'] === $acceptedOn
            ) {
                return $this->describe(
                    $existing,
                    $this->registrationSubmittedOn($supplierId, $environment, $employmentId),
                ) + ['import_status' => 'unchanged'];
            }
            throw new OzuspojException(
                'ozuspoj_import_intent_exists',
                'K tomuto pracovnímu vztahu je od ' . PayrollOpenAgreements::czechDate($intentFrom) . ' už evidovaný jiný záměr. '
                    . 'Převzetí by ho přepsalo; ověřte, který z nich ČSSZ skutečně přijala.',
            );
        }
        $context = $this->requireContext($supplierId, $employmentId, $intentFrom);
        $reason = SocialPartTimeDiscountReason::tryFrom(
            is_string($context['social_part_time_discount_reason'] ?? null)
                ? $context['social_part_time_discount_reason']
                : '',
        );
        if ($reason === null) {
            throw new OzuspojException(
                'ozuspoj_discount_reason_missing',
                'Pracovní vztah nemá ke dni ' . PayrollOpenAgreements::czechDate($intentFrom) . ' vyplněný důvod slevy podle § 7a odst. 1. Doplňte ho v kartě vztahu a záměr převezměte znovu.',
            );
        }
        $employmentStart = $this->employmentStart($context);
        $endDate = $context['end_date'] ?? null;
        if ($intentFrom < $employmentStart
            || (is_string($endDate) && $endDate !== '' && $intentFrom > $endDate)
        ) {
            throw new OzuspojException(
                'ozuspoj_intent_outside_employment',
                'Den, od kterého záměr platí, leží mimo trvání pracovního vztahu.',
            );
        }
        $employeeId = (int) $context['employee_id'];
        if ($this->intents->overlappingForEmployee(
            $supplierId,
            $environment,
            $employeeId,
            $intentFrom,
            null,
        ) !== []) {
            throw new OzuspojException(
                'ozuspoj_intent_overlaps',
                'Za tuhle osobu už je na překrývající se období evidovaný záměr. Slevu lze podle § 7a odst. 2 uplatnit jen z jednoho zaměstnání u téhož zaměstnavatele.',
            );
        }
        if ($osszCode < 100 || $osszCode > 999) {
            throw new OzuspojException(
                'ozuspoj_ossz_code_missing',
                'Převzaté oznámení nemá platný kód OSSZ.',
            );
        }
        if ($acceptedOn > $this->today()) {
            throw new OzuspojException(
                'ozuspoj_accepted_on_in_future',
                'Den doručení oznámení nemůže být v budoucnosti.',
            );
        }
        $registeredOn = $this->registrationSubmittedOn($supplierId, $environment, $employmentId);
        $this->assertAcceptedOnNotTooEarly($intentFrom, $acceptedOn, $registeredOn);
        $id = $this->intents->insertPredecessorAccepted(
            $supplierId,
            $environment,
            $employeeId,
            $employmentId,
            $reason->value,
            $intentFrom,
            $osszCode,
            $acceptedOn,
            $predecessorSource,
            $predecessorReference,
            $createdBy,
        );

        return $this->describe(
            $this->requireIntent($supplierId, $environment, $id),
            $registeredOn,
        ) + ['import_status' => 'created'];
    }

    /**
     * Převzetí oznámení o skončení uplatňování slevy (OZUSPOJ23 typ 2), které
     * ČSSZ přijala od předchozího programu: přijatý záměr vztahu platný ke dni
     * skončení se uzavře k tomuto dni s dnem doručení z protokolu.
     *
     * @return array<string,mixed>
     */
    public function importPredecessorEnd(
        int $supplierId,
        string $environment,
        int $employmentId,
        string $intentTo,
        string $acceptedOn,
    ): array {
        $this->assertDate($intentTo);
        $this->assertDate($acceptedOn);
        $candidates = $this->intents->acceptedCovering($supplierId, $environment, $employmentId, $intentTo);
        if (count($candidates) !== 1) {
            throw new OzuspojException(
                'ozuspoj_import_end_without_intent',
                $candidates === []
                    ? 'K pracovnímu vztahu není ke dni ' . PayrollOpenAgreements::czechDate($intentTo) . ' žádný přijatý záměr, který by oznámení o skončení uzavřelo. Převezměte nejdřív oznámení o zahájení.'
                    : 'K pracovnímu vztahu je ke dni ' . PayrollOpenAgreements::czechDate($intentTo) . ' víc přijatých záměrů; oznámení o skončení nejde jednoznačně přiřadit.',
            );
        }
        $row = $candidates[0];
        if ($intentTo < (string) $row['intent_from']) {
            throw new OzuspojException(
                'ozuspoj_intent_period_invalid',
                'Den skončení záměru nesmí předcházet dni jeho zahájení.',
            );
        }
        if (!$this->intents->update(
            $supplierId,
            $environment,
            (int) $row['id'],
            (int) $row['row_version'],
            ['intent_to' => $intentTo, 'status' => 'ended', 'ended_accepted_on' => $acceptedOn],
        )) {
            throw new OzuspojException(
                'ozuspoj_intent_conflict',
                'Záměr mezitím někdo změnil. Načtěte ho znovu a akci zopakujte.',
            );
        }

        return $this->describe(
            $this->requireIntent($supplierId, $environment, (int) $row['id']),
            $this->registrationSubmittedOn($supplierId, $environment, $employmentId),
        ) + ['import_status' => 'ended'];
    }

    /**
     * Zápis výsledku od ČSSZ. `acceptedOn` je den DORUČENÍ oznámení — bere se
     * z protokolu, ne z hodin serveru, protože právě on rozhoduje o nároku
     * i o pořadí mezi zaměstnavateli.
     *
     * @return array<string,mixed>
     */
    public function recordReceipt(
        int $supplierId,
        string $environment,
        int $intentId,
        string $outcome,
        ?string $acceptedOn,
        ?string $reason,
    ): array {
        $row = $this->requireIntent($supplierId, $environment, $intentId);
        $status = OzuspojIntentStatus::from((string) $row['status']);
        $rowVersion = (int) $row['row_version'];
        $registeredOn = $this->registrationSubmittedOn(
            $supplierId,
            $environment,
            (int) $row['employment_id'],
        );
        $changes = match ($outcome) {
            'accepted' => $this->acceptanceChanges($row, $status, $acceptedOn, $registeredOn),
            'rejected' => $this->rejectionChanges($status, $reason),
            'ended' => $this->endChanges($row, $status, $acceptedOn),
            'cancelled' => $this->cancellationChanges($status),
            default => throw new OzuspojException(
                'ozuspoj_receipt_outcome_unknown',
                'Neznámý výsledek zpracování oznámení záměru.',
            ),
        };
        if (!$this->intents->update(
            $supplierId,
            $environment,
            $intentId,
            $rowVersion,
            $changes,
        )) {
            throw new OzuspojException(
                'ozuspoj_intent_conflict',
                'Záměr mezitím někdo změnil. Načtěte ho znovu a akci zopakujte.',
            );
        }

        return $this->describe(
            $this->requireIntent($supplierId, $environment, $intentId),
            $registeredOn,
        );
    }

    /**
     * Zapíše den, ke kterému zaměstnavatel uplatňování slevy končí. Vlastní
     * oznámení se pak připraví jako podání typu 2; teprve jeho přijetí záměr
     * uzavře. Lhůta je podle § 23e odst. 2 osm dnů po skončení měsíce, ve
     * kterém byla sleva uplatněna naposledy.
     *
     * @return array<string,mixed>
     */
    public function requestEnd(
        int $supplierId,
        string $environment,
        int $intentId,
        string $intentTo,
    ): array {
        $row = $this->requireIntent($supplierId, $environment, $intentId);
        $status = OzuspojIntentStatus::from((string) $row['status']);
        if ($status !== OzuspojIntentStatus::Accepted) {
            throw new OzuspojException(
                'ozuspoj_intent_not_accepted',
                'Ukončit lze jen záměr, který ČSSZ přijala.',
            );
        }
        $this->assertDate($intentTo);
        if ($intentTo < (string) $row['intent_from']) {
            throw new OzuspojException(
                'ozuspoj_intent_period_invalid',
                'Den skončení záměru nesmí předcházet dni jeho zahájení.',
            );
        }
        if (!$this->intents->update(
            $supplierId,
            $environment,
            $intentId,
            (int) $row['row_version'],
            ['intent_to' => $intentTo],
        )) {
            throw new OzuspojException(
                'ozuspoj_intent_conflict',
                'Záměr mezitím někdo změnil. Načtěte ho znovu a akci zopakujte.',
            );
        }

        return $this->describe(
            $this->requireIntent($supplierId, $environment, $intentId),
            $this->registrationSubmittedOn($supplierId, $environment, (int) $row['employment_id']),
        );
    }

    /**
     * Zapíše den, kdy zaměstnavatel zaměstnance písemně poučil o uplatňování
     * slevy (§ 23d odst. 2). Poučení se dá doplnit i dodatečně, aby upozornění
     * na jeho absenci v mzdovém běhu šlo vůbec odstranit.
     *
     * @return array<string,mixed>
     */
    public function recordEmployeeInformed(
        int $supplierId,
        string $environment,
        int $intentId,
        string $informedOn,
    ): array {
        $row = $this->requireIntent($supplierId, $environment, $intentId);
        $this->assertDate($informedOn);
        if ($informedOn > $this->today()) {
            throw new OzuspojException(
                'ozuspoj_informed_on_in_future',
                'Den poučení zaměstnance nemůže být v budoucnosti.',
            );
        }
        if (!$this->intents->update(
            $supplierId,
            $environment,
            $intentId,
            (int) $row['row_version'],
            ['employee_informed_on' => $informedOn],
        )) {
            throw new OzuspojException(
                'ozuspoj_intent_conflict',
                'Záměr mezitím někdo změnil. Načtěte ho znovu a akci zopakujte.',
            );
        }

        return $this->describe(
            $this->requireIntent($supplierId, $environment, $intentId),
            $this->registrationSubmittedOn($supplierId, $environment, (int) $row['employment_id']),
        );
    }

    /** @return array<string,mixed> */
    public function requireIntent(
        int $supplierId,
        string $environment,
        int $intentId,
    ): array {
        $row = $this->intents->find($supplierId, $environment, $intentId);
        if ($row === null) {
            throw new \OutOfBoundsException('Záměr uplatňovat slevu nebyl nalezen.');
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public function requireContext(
        int $supplierId,
        int $employmentId,
        string $onDate,
    ): array {
        $this->assertDate($onDate);
        $context = $this->intents->findEmploymentContext(
            $supplierId,
            $employmentId,
            $onDate,
        );
        if ($context === null) {
            throw new \OutOfBoundsException('Pracovní vztah nebyl nalezen.');
        }
        if ((string) $context['relation_type'] !== 'employment') {
            throw new OzuspojException(
                'ozuspoj_relation_type_unsupported',
                'Sleva podle § 7a náleží jen za zaměstnance v pracovním nebo služebním poměru; za tenhle vztah ji oznámit nelze.',
            );
        }

        return $context;
    }

    /**
     * Věková hranice důvodu (§ 7a odst. 1 písm. a, d, g) proti datu narození.
     * Zamítá se jen prokazatelný rozpor - chybějící datum narození záměr
     * nezastaví, ale mzdový běh pak slevu neuplatní, dokud se nedoplní.
     *
     * @param array<string,mixed> $context
     */
    private function assertAgeConditionNotViolated(
        SocialPartTimeDiscountReason $reason,
        array $context,
        string $intentFrom,
    ): void {
        $birthDate = $context['employee_birth_date'] ?? null;
        $verdict = SocialPartTimeDiscountAgeCondition::assess(
            $reason,
            is_string($birthDate) && $birthDate !== '' ? $birthDate : null,
            $intentFrom,
            $intentFrom,
        );
        if ($verdict === SocialPartTimeDiscountAgeCondition::NOT_MET) {
            throw new OzuspojException(
                'ozuspoj_discount_reason_age_not_met',
                'Podle data narození zaměstnanec k tomuto dni nesplňuje věkovou podmínku zvoleného důvodu slevy (§ 7a odst. 1 písm. ' . $reason->paragraph7aLetter() . '). Opravte důvod slevy v kartě vztahu nebo den, od kterého se sleva uplatní.',
            );
        }
    }

    /** @param array<string,mixed> $context */
    public function osszCode(array $context): int
    {
        $raw = $context['employer_ossz_code'] ?? null;
        $digits = preg_replace('/\D/', '', is_string($raw) ? $raw : '') ?? '';
        $code = $digits === '' ? 0 : (int) $digits;
        if ($code < 100 || $code > 999) {
            throw new OzuspojException(
                'ozuspoj_ossz_code_missing',
                'Zaměstnavatel nemá vyplněný kód místně příslušné OSSZ. Doplňte ho v Nastavení mezd → Zaměstnavatel a oznámení podejte znovu.',
            );
        }
        if (!CsszWorkplaceCatalog::acceptsSubmission($code)) {
            throw new OzuspojException(
                'ozuspoj_ossz_code_not_in_codebook',
                'Kód OSSZ ' . $code . ' není v číselníku okresů ČSSZ pro e-podání (kód 101, ústředí, se pro e-podání nepoužívá). Opravte ho v Nastavení mezd → Zaměstnavatel na kód místně příslušné OSSZ.',
            );
        }

        return $code;
    }

    /** @param array<string,mixed> $context */
    public function employmentStart(array $context): string
    {
        foreach (['actual_start_date', 'start_date'] as $key) {
            $value = $context[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        throw new OzuspojException(
            'ozuspoj_employment_start_missing',
            'Pracovní vztah nemá datum nástupu; bez něj nelze určit, od kdy lze záměr oznámit.',
        );
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function acceptanceChanges(
        array $row,
        OzuspojIntentStatus $status,
        ?string $acceptedOn,
        ?string $registeredOn,
    ): array {
        if ($status !== OzuspojIntentStatus::Submitted) {
            throw new OzuspojException(
                'ozuspoj_intent_not_submitted',
                'Přijetí lze zapsat jen k záměru, který byl podán.',
            );
        }
        if ($acceptedOn === null) {
            throw new OzuspojException(
                'ozuspoj_accepted_on_required',
                'Zapsat přijetí lze jen se dnem doručení oznámení ČSSZ; na něm podle § 7a odst. 5 stojí nárok.',
            );
        }
        $this->assertDate($acceptedOn);
        if ($acceptedOn > $this->today()) {
            throw new OzuspojException(
                'ozuspoj_accepted_on_in_future',
                'Den doručení oznámení nemůže být v budoucnosti.',
            );
        }
        $this->assertAcceptedOnNotTooEarly(
            (string) $row['intent_from'],
            $acceptedOn,
            $registeredOn,
        );

        return ['status' => 'accepted', 'accepted_on' => $acceptedOn];
    }

    /**
     * § 7a odst. 5 věta druhá: záměr lze oznámit nejdříve měsíc přede dnem,
     * od kterého se sleva uplatní, a ne dříve než dnem podání přihlášky
     * zaměstnance. Doručení před přihláškou ČSSZ sice potvrdí, ale slevu může
     * později doměřit jako dluh na pojistném (§ 7c odst. 3).
     */
    private function assertAcceptedOnNotTooEarly(
        string $intentFrom,
        string $acceptedOn,
        ?string $registeredOn,
    ): void {
        $earliest = $this->deadlines->forIntentStart($intentFrom, $registeredOn)
            ->earliestNotificationOn;
        if ($acceptedOn >= $earliest) {
            return;
        }
        throw new OzuspojException(
            'ozuspoj_accepted_on_too_early',
            $registeredOn !== null && $acceptedOn < $registeredOn
                ? "Záměr byl doručen dřív ({$acceptedOn}), než byla podána přihláška zaměstnance ({$registeredOn}). Podle § 7a odst. 5 věty druhé ho nelze oznámit dříve než dnem podání oznámení o nástupu, takže na takové doručení slevu uplatnit nelze."
                : 'Podle § 7a odst. 5 lze záměr oznámit nejdříve měsíc přede dnem, od kterého se sleva uplatní. Dřívější doručení ČSSZ nezaeviduje.',
        );
    }

    /** @return array<string,mixed> */
    private function rejectionChanges(
        OzuspojIntentStatus $status,
        ?string $reason,
    ): array {
        if ($status !== OzuspojIntentStatus::Submitted) {
            throw new OzuspojException(
                'ozuspoj_intent_not_submitted',
                'Odmítnutí lze zapsat jen k záměru, který byl podán.',
            );
        }
        $text = $reason === null ? '' : trim($reason);
        if ($text === '') {
            throw new OzuspojException(
                'ozuspoj_rejection_reason_required',
                'U odmítnutého záměru musí zůstat důvod z protokolu ČSSZ; bez něj nikdo nepozná, jestli byl první jiný zaměstnavatel.',
            );
        }

        return [
            'status' => 'rejected',
            'rejection_reason' => mb_substr($text, 0, 190),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function endChanges(
        array $row,
        OzuspojIntentStatus $status,
        ?string $acceptedOn,
    ): array {
        if ($status !== OzuspojIntentStatus::Accepted) {
            throw new OzuspojException(
                'ozuspoj_intent_not_accepted',
                'Skončení lze zapsat jen k přijatému záměru.',
            );
        }
        $intentTo = $row['intent_to'] ?? null;
        if (!is_string($intentTo) || $intentTo === '') {
            throw new OzuspojException(
                'ozuspoj_intent_to_required',
                'Nejdřív zadejte den, ke kterému uplatňování slevy končí.',
            );
        }
        if ($acceptedOn === null) {
            throw new OzuspojException(
                'ozuspoj_accepted_on_required',
                'Zapsat skončení lze jen se dnem doručení oznámení ČSSZ.',
            );
        }
        $this->assertDate($acceptedOn);

        return [
            'status' => 'ended',
            'ended_accepted_on' => $acceptedOn,
        ];
    }

    /** @return array<string,mixed> */
    private function cancellationChanges(OzuspojIntentStatus $status): array
    {
        if ($status === OzuspojIntentStatus::Ended
            || $status === OzuspojIntentStatus::Cancelled
        ) {
            throw new OzuspojException(
                'ozuspoj_intent_already_closed',
                'Záměr je už uzavřený.',
            );
        }

        return [
            'status' => 'cancelled',
            'accepted_on' => null,
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function describe(array $row, ?string $registeredOn): array
    {
        $status = OzuspojIntentStatus::from((string) $row['status']);
        $intentFrom = (string) $row['intent_from'];
        // Přehled nesmí spadnout na záměru, jehož přihláška přišla až po
        // lhůtě oznámení; okno se pak ukáže bez ní a obrazovka to označí.
        $registrationLate = false;
        try {
            $window = $this->deadlines->forIntentStart($intentFrom, $registeredOn);
        } catch (OzuspojException $exception) {
            if ($exception->validationCode !== 'ozuspoj_registration_after_notification_due') {
                throw $exception;
            }
            $registrationLate = true;
            $window = $this->deadlines->forIntentStart($intentFrom);
        }
        $periodStart = substr($intentFrom, 0, 7) . '-01';

        return [
            'id' => (int) $row['id'],
            'employment_id' => (int) $row['employment_id'],
            'employee_id' => (int) $row['employee_id'],
            'employee_name' => (string) ($row['full_name'] ?? ''),
            'discount_reason' => (string) $row['discount_reason'],
            'intent_from' => $intentFrom,
            'intent_to' => $row['intent_to'],
            'status' => $status->value,
            'accepted_on' => $row['accepted_on'],
            'ended_accepted_on' => $row['ended_accepted_on'],
            'rejection_reason' => $row['rejection_reason'],
            'employee_informed_on' => $row['employee_informed_on'],
            'ossz_code' => (int) $row['ossz_code'],
            'row_version' => (int) $row['row_version'],
            'evidences_discount' => $status->isEvidenced()
                && $row['accepted_on'] !== null,
            'earliest_notification_on' => $window->earliestNotificationOn,
            'notification_due_on' => $window->dueOn,
            'transitional_q1_2026' =>
                $this->claimDeadlines->isTransitionalQ12026($periodStart),
            // Bez známé přihlášky nejde ověřit dolní mez § 7a odst. 5 věty
            // druhé; obrazovka na to upozorní, místo aby mlčela.
            'registration_submitted_on' => $registeredOn,
            'registration_after_notification_due' => $registrationLate,
            'predecessor_source' => $row['predecessor_source'] ?? null,
        ];
    }

    private function assertDate(string $value): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date instanceof \DateTimeImmutable
            || $date->format('Y-m-d') !== $value
        ) {
            throw new OzuspojException(
                'ozuspoj_date_invalid',
                'Datum musí být ve tvaru RRRR-MM-DD.',
            );
        }
    }

    private function today(): string
    {
        return PayrollSubmissionCalendar::today($this->clock->now());
    }
}
