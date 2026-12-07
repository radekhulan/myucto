<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Payment;

use MyInvoice\Service\Payroll\Run\PayrollRunSnapshotFixableException;

/**
 * Platební identifikátory zaměstnavatele u ČSSZ: kód pracoviště OSSZ
 * z nastavení zaměstnavatele a variabilní symbol mzdové účtárny.
 *
 * Bez nich nevznikne závazek sociálního pojištění. Kontrolovaly se dřív až
 * v materializaci závazku, tedy po zamknutí, výpočtu, schválení i zaúčtování
 * běhu, a chybějící kód skončil vývojářskou větou
 * „social_security_office_code není neprázdný text." bez odkazu na místo
 * opravy (formulář přitom kód označuje jako nepovinný). Totéž pravidlo teď
 * čte kontrola před během i příprava plateb, takže se účetní dozví předem
 * a z obou míst se dostane k poli, které má doplnit.
 */
final class PayrollSocialSecurityOfficeIdentifiers
{
    public const OFFICE_CODE_MISSING = 'social_security_office_code_missing';
    public const VARIABLE_SYMBOL_MISSING = 'social_security_variable_symbol_missing';

    public const OFFICE_CODE_PATH = '/payroll/settings?tab=employer#payroll-employer-registration';
    public const VARIABLE_SYMBOL_PATH = '/payroll/settings?tab=employer#payroll-employer-offices';

    /**
     * Co brání vytvoření závazku sociálního pojištění, nebo `null`.
     *
     * @return array{code:string,message:string,remediation_path:string}|null
     */
    public static function issue(mixed $officeCode, mixed $variableSymbol, string $officeName): ?array
    {
        if (!is_string($officeCode) || trim($officeCode) === '') {
            return [
                'code' => self::OFFICE_CODE_MISSING,
                'message' => 'V nastavení zaměstnavatele chybí kód správy sociálního zabezpečení '
                    . '(pracoviště OSSZ, například 110). Bez něj nejde připravit platbu sociálního '
                    . 'pojištění. Doplňte ho v Mzdy → Nastavení zaměstnavatele → Zaměstnavatel.',
                'remediation_path' => self::OFFICE_CODE_PATH,
            ];
        }
        if (!is_string($variableSymbol) || preg_match('/^[0-9]{1,10}$/D', trim($variableSymbol)) !== 1) {
            return [
                'code' => self::VARIABLE_SYMBOL_MISSING,
                'message' => sprintf(
                    'Mzdová účtárna %s nemá platný variabilní symbol zaměstnavatele u ČSSZ '
                    . '(nejvýše 10 číslic). Bez něj nejde připravit platbu sociálního pojištění. '
                    . 'Doplňte ho v Mzdy → Nastavení zaměstnavatele → Mzdové účtárny.',
                    $officeName !== '' ? '„' . $officeName . '"' : '',
                ),
                'remediation_path' => self::VARIABLE_SYMBOL_PATH,
            ];
        }

        return null;
    }

    public static function assertPayable(mixed $officeCode, mixed $variableSymbol, string $officeName): void
    {
        $issue = self::issue($officeCode, $variableSymbol, $officeName);
        if ($issue !== null) {
            throw new PayrollRunSnapshotFixableException(
                $issue['code'],
                $issue['message'] . ' Po uložení přípravu plateb spusťte znovu.',
                $issue['remediation_path'],
            );
        }
    }
}
