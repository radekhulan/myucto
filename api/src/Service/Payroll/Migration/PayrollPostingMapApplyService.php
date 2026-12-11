<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Migration;

use MyInvoice\Repository\Payroll\PayrollEmployerSettingsConflictException;
use MyInvoice\Repository\Payroll\PayrollEmployerSettingsRepository;
use MyInvoice\Service\Payroll\PayrollEmployerSettingsValidator;

/**
 * Potvrzení návrhu předkontací účetní.
 *
 * Zapisuje se VÝHRADNĚ přes běžnou cestu nastavení zaměstnavatele
 * ({@see PayrollEmployerSettingsValidator} + {@see PayrollEmployerSettingsRepository::save()}),
 * tedy přes tentýž validátor, který hlídá existenci účtu v osnově, jeho typ i
 * kolizní prefixy. Vlastní UPDATE do `payroll_employer_settings` by tyhle
 * kontroly obešel a firma by se o chybné předkontaci dozvěděla až u zaúčtování
 * mzdy.
 *
 * Promítne se jen to, co účetní výslovně potvrdila. Doporučení, které nikdo
 * nepotvrdil, nastavení nemění - viz {@see PayrollPostingMapProposalBuilder::confirmedAccounts()}.
 * Jedinou výjimkou je jednoznačná kontace nad nedotčeným výchozím účtem, kterou
 * uplatní sám převod ({@see self::applyUnambiguousOverDefaults()}).
 */
final class PayrollPostingMapApplyService
{
    public function __construct(
        private readonly PayrollPostingMapProposalStore $proposals,
        private readonly PayrollEmployerSettingsRepository $settings,
        private readonly PayrollEmployerSettingsValidator $validator,
    ) {}

    /**
     * @param array<string,string> $confirmations předkontace => účet
     * @return array{settings:array<string,mixed>,proposal:array<string,mixed>}
     */
    public function apply(
        int $supplierId,
        ?int $userId,
        string $source,
        array $confirmations,
        int $expectedRowVersion,
    ): array {
        $proposal = $this->proposals->find($supplierId, $source);
        if ($proposal === null) {
            throw new \InvalidArgumentException(
                'Pro tenhle zdroj není uložený žádný návrh mzdových předkontací.',
            );
        }
        if ($confirmations === []) {
            throw new \InvalidArgumentException(
                'Nebyla potvrzena žádná předkontace, není co uložit.',
            );
        }

        $current = $this->settings->get($supplierId);
        if (!self::hasOffices($current)) {
            throw new \InvalidArgumentException(
                'Firma nemá založenou mzdovou účtárnu. Nastavte ji v Mzdy → Nastavení a potvrzení zopakujte.',
            );
        }

        $saved = $this->saveAccounts(
            $supplierId,
            $current,
            PayrollPostingMapProposalBuilder::confirmedAccounts(self::accounts($current), $confirmations),
            $expectedRowVersion,
        );

        $this->proposals->markConfirmed((int) $proposal['id'], $confirmations, $userId);
        $stored = $this->proposals->find($supplierId, $source);

        return ['settings' => $saved, 'proposal' => $stored ?? $proposal];
    }

    /**
     * Převod uplatní jednoznačné kontace nad nedotčeným výchozím nastavením.
     *
     * Pravidlo je {@see PayrollPostingMapProposalBuilder::unambiguousOverDefaults()}:
     * jen tam, kde firma má pořád výchozí účet a převzaté zaúčtování jednoznačně
     * ukazuje na jiný aktivní účet osnovy. Výchozí účet totiž nikdo nevybral, je
     * to jen šablona, a nechat ho stát by od prvního mzdového běhu účtovalo jinak
     * než původní program. Rozpor, účet mimo osnovu a předkontaci, kterou účetní
     * už změnila, převod nechává na jejím potvrzení.
     *
     * Ukládá se stejnou cestou jako potvrzení účetní, tedy přes validátor. Když ho
     * sada neprojde, neuplatní se nic a důvod se vrátí pro protokol převodu.
     * Potvrzený návrh se nepřepisuje, o něm už rozhodla účetní.
     *
     * @return array{applied:list<array{key:string,from:string,to:string}>,skipped:?string}
     */
    public function applyUnambiguousOverDefaults(int $supplierId, string $source): array
    {
        $proposal = $this->proposals->find($supplierId, $source);
        if ($proposal === null || $proposal['status'] !== PayrollPostingMapProposalStore::STATUS_DRAFT) {
            return ['applied' => [], 'skipped' => null];
        }

        $current = $this->settings->get($supplierId);
        $live = self::accounts($current);
        /** @var array<string,mixed> $built */
        $built = $proposal['proposal'];
        $auto = PayrollPostingMapProposalBuilder::unambiguousOverDefaults($built, $live);
        if ($auto === []) {
            return ['applied' => [], 'skipped' => null];
        }
        if (!self::hasOffices($current)) {
            return ['applied' => [], 'skipped' => 'Firma nemá založenou mzdovou účtárnu.'];
        }

        try {
            $this->saveAccounts(
                $supplierId,
                $current,
                PayrollPostingMapProposalBuilder::confirmedAccounts($live, $auto),
                (int) ($current['row_version'] ?? 0),
            );
        } catch (\InvalidArgumentException $e) {
            return ['applied' => [], 'skipped' => $e->getMessage()];
        } catch (PayrollEmployerSettingsConflictException) {
            return ['applied' => [], 'skipped' => 'Nastavení mezd se mezitím změnilo.'];
        }

        $applied = [];
        foreach ($auto as $key => $code) {
            $applied[] = ['key' => $key, 'from' => (string) ($live[$key] ?? ''), 'to' => $code];
        }

        return ['applied' => $applied, 'skipped' => null];
    }

    /**
     * @param array<string,mixed> $current
     * @param array<string,string> $accounts
     * @return array<string,mixed>
     */
    private function saveAccounts(int $supplierId, array $current, array $accounts, int $expectedRowVersion): array
    {
        /** @var list<array<string,mixed>> $offices */
        $offices = $current['offices'];
        $payload = [
            'default_office_code' => $current['default_office_code'],
            'employer_registration_number' => $current['employer_registration_number'] ?? null,
            'social_security_office_code' => $current['social_security_office_code'] ?? null,
            'default_health_insurer_code' => $current['default_health_insurer_code'] ?? null,
            'payroll_contact_name' => $current['payroll_contact_name'] ?? null,
            'payroll_contact_email' => $current['payroll_contact_email'] ?? null,
            'payroll_contact_phone' => $current['payroll_contact_phone'] ?? null,
            'accounts' => $accounts,
            'offices' => array_map(
                // Klíč `social_security_variable_symbol` se ZÁMĚRNĚ vynechává:
                // validátor jeho přítomnost bere jako pokus přepsat ostrý VS
                // ČSSZ, který se spravuje jen účinnou historií registrace.
                static fn (array $office): array => [
                    'code' => $office['code'],
                    'name' => $office['name'],
                    'test_social_security_variable_symbol' => $office['test_social_security_variable_symbol'] ?? null,
                    'is_active' => (bool) $office['is_active'],
                ],
                $offices,
            ),
        ];

        return $this->settings->save(
            $supplierId,
            $this->validator->validate($supplierId, $payload),
            $expectedRowVersion,
        );
    }

    /** @param array<string,mixed> $current */
    private static function hasOffices(array $current): bool
    {
        $offices = $current['offices'] ?? [];

        return is_array($offices) && $offices !== [];
    }

    /**
     * @param array<string,mixed> $current
     * @return array<string,string>
     */
    private static function accounts(array $current): array
    {
        /** @var array<string,string> $accounts */
        $accounts = is_array($current['accounts'] ?? null) ? $current['accounts'] : [];

        return $accounts;
    }
}
