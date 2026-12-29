<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Payment;

use MyInvoice\Service\Payroll\Run\PayrollRunSnapshotFixableException;

final class PayrollPaymentPreparationException extends \DomainException
{
    private const REVISION_HINT = ' Schválená mzda používá stav uložený při výpočtu, proto po opravě'
        . ' u běhu zvolte Vyžádat opravu, mzdy přepočítejte a schvalte.';

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?int $employeeId = null,
        public readonly ?string $remediationPath = null,
    ) {
        parent::__construct($message);
    }

    public static function issue(string $liabilityKind, \Throwable $exception): array
    {
        $fix = match (true) {
            $exception instanceof PayrollRunSnapshotFixableException => [
                $exception->findingCode,
                $exception->getMessage(),
                $exception->remediationPath,
                'open_settings',
            ],
            $exception instanceof self => self::remediation($exception),
            default => null,
        };
        if ($fix === null) {
            return [
                'liability_kind' => $liabilityKind,
                'reason' => 'support_required',
                'message' => 'Přípravu této platby zastavila kontrola uložených podkladů. '
                    . 'Obnovte přehled a zkuste přípravu znovu. Pokud se problém opakuje, '
                    . 'předejte správci aplikace druh platby, revizi a rozbalené technické podrobnosti. '
                    . 'Platební údaje ani schválenou mzdu kvůli této hlášce neměňte.',
                'remediation_path' => '/admin/support',
                'remediation_action' => 'contact_support',
                'technical_detail' => $exception->getMessage(),
            ];
        }
        [$reason, $message, $path, $action] = $fix;

        return [
            'liability_kind' => $liabilityKind,
            'reason' => $reason,
            'message' => $message,
            'remediation_path' => $path,
            'remediation_action' => $action,
            'technical_detail' => null,
        ];
    }

    /**
     * Příčina, kterou uživatel opraví sám: věta, místo opravy a popisek odkazu.
     * Bez cíle (`null`) jde o porušenou evidenci a řeší ji správce.
     *
     * @return array{0:string,1:string,2:string,3:string}|null
     */
    private static function remediation(self $exception): ?array
    {
        $detail = $exception->getMessage();
        $institutions = '/payroll/settings?tab=institutions';
        $person = $exception->employeeId !== null
            ? '/payroll/people?person=' . $exception->employeeId . '&panel=accounts'
            : $exception->remediationPath;
        $target = match ($exception->reason) {
            'institution_account_missing', 'institution_account_ambiguous', 'institution_code_invalid' =>
                [$detail, $institutions, 'open_institution_accounts'],
            'institution_account_unverified' => [
                $detail . ' V Účtech institucí zkontrolujte účet, platební symboly a jeho ověření'
                    . ' a přípravu plateb spusťte znovu.',
                $institutions,
                'open_institution_accounts',
            ],
            'accident_rate_missing' => [
                $detail . ' Po uložení přípravu plateb spusťte znovu.',
                $institutions . '#payroll-accident-insurance-rate',
                'open_accident_rate',
            ],
            'office_invalid' => [
                $detail . ' Údaje účtárny opravte v Nastavení mezd a přípravu plateb spusťte znovu.',
                '/payroll/settings?tab=employer#payroll-employer-offices',
                'open_settings',
            ],
            'payout_rule_missing' => [
                $detail,
                $person,
                $exception->employeeId !== null ? 'open_person_accounts' : 'open_people',
            ],
            'payout_rule_invalid' => [
                'Výplatní pravidla uložená ve schválené mzdě neurčují, kam poslat celou čistou mzdu. '
                    . $detail . ' Pravidla opravte na kartě zaměstnance.' . self::REVISION_HINT,
                $person,
                'open_person_accounts',
            ],
            'person_account_not_effective', 'person_account_unverified', 'person_account_verified_late' => [
                match ($exception->reason) {
                    'person_account_not_effective' =>
                        'Výplatní účet uložený ve schválené mzdě není platný k datu výplaty.',
                    'person_account_unverified' =>
                        'Výplatní účet uložený ve schválené mzdě nemá doložené ověření.',
                    default => 'Výplatní účet uložený ve schválené mzdě byl ověřen až po datu výplaty.',
                }
                    . ' Na kartě zaměstnance zkontrolujte výplatní účet a jeho ověření. '
                    . 'Tato revize používá uložený stav účtu; po opravě podkladů připravte '
                    . 'a schvalte opravnou revizi, původní revizi nepřepisujte.',
                $person,
                'open_person_accounts',
            ],
            'enforcement_case_incomplete' => [
                $detail . ' Opravte ho na kartě případu a přípravu plateb spusťte znovu.',
                $exception->remediationPath,
                'open_enforcement_case',
            ],
            'insolvency_instruction_invalid' => [
                $detail . ' V agendě Insolvence zkontrolujte rozhodnutí a účet správce.' . self::REVISION_HINT,
                '/payroll/insolvency',
                'open_insolvency',
            ],
            'quarter_incomplete' => [$detail, $exception->remediationPath, 'open_runs'],
            'accident_premium_outdated' => [$detail, '/payroll/runs', 'open_runs'],
            'revision_outdated' => [
                $detail . ' U běhu zvolte Vyžádat opravu, mzdy přepočítejte a schvalte.',
                '/payroll/runs',
                'open_runs',
            ],
            'revision_missing', 'revision_not_approved', 'revision_not_current', 'revision_not_ready' => [
                $detail . ' Otevřete mzdové běhy a připravte platby z aktuální schválené revize. '
                    . 'Pokud byla mezitím revize změněna, nejprve obnovte přehled plateb.',
                '/payroll/runs',
                'open_runs',
            ],
            default => null,
        };

        return $target === null || $target[1] === null
            ? null
            : [$exception->reason, ...$target];
    }
}
