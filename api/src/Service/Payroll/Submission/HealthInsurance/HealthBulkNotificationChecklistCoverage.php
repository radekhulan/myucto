<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\HealthInsurance;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Položky checklistu „Oznámení pojišťovně o nástupu / skončení", které splnilo
 * odeslané hromadné oznámení.
 *
 * Doklad položky ({@see \MyInvoice\Repository\Payroll\PayrollChecklistEvidenceSql})
 * je individuální povinnost oznámení ve stavu odesláno nebo splněno. Ta ale
 * vlastní podání nemá nikdy: událost se podává hromadným oznámením za měsíc
 * a pojišťovnu. Položka tak po odeslání HOZ zůstávala na kartě nesplněná,
 * zatímco Termíny i Měsíční přehled už o povinnosti mlčely. Pokrytí určuje
 * jediné pravidlo {@see HealthInsuranceSubmissionService::bulkNotifiedInPeriods()}
 * (věty odeslaného XML); v SQL ho vyjádřit nejde, protože artefakt je
 * šifrovaný, proto se položky dorovnávají tady, za dotazem.
 *
 * Měsíce se berou z podaných oznámení, ne z evidence jednotlivých povinností:
 * tu nikdo zakládat nemusí a bez ní by odeslané oznámení položku nesplnilo.
 * Bez čekající položky ani bez podaného oznámení se XML nečte.
 *
 * Jako doklad checklistu platí jen ostré prostředí, stejně jako u SQL dokladu.
 */
final readonly class HealthBulkNotificationChecklistCoverage
{
    /** @var array<string,string> klíč položky → druh povinnosti v `source_event_reference` */
    public const ITEM_DUTY_KINDS = [
        'health_insurance_registration' => 'employment_start',
        'health_insurance_deregistration' => 'employment_end',
    ];

    /**
     * Služba hromadných oznámení se získává až při prvním použití. Třída visí
     * na repozitáři vztahů, který se sestavuje skoro v každém požadavku; přímá
     * závislost by s ním pokaždé sestavila celou platformu podání (a s ní
     * hodiny podání dřív, než je kdo stihne nahradit).
     *
     * @param \Closure():HealthInsuranceSubmissionService $notifications
     */
    public function __construct(
        private Connection $db,
        private \Closure $notifications,
    ) {}

    /**
     * @param iterable<array{item_id:int,employment_id:int,item_key:string}> $items nevyřízené položky
     * @return array<int,true> klíčem je id pokryté položky
     */
    public function coveredItems(int $supplierId, iterable $items): array
    {
        $wanted = [];
        foreach ($items as $item) {
            $kind = self::ITEM_DUTY_KINDS[(string) $item['item_key']] ?? null;
            if ($kind !== null) {
                $wanted[(int) $item['employment_id']][$kind][] = (int) $item['item_id'];
            }
        }
        if ($wanted === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($wanted), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT DISTINCT DATE_FORMAT(obligation.period_start, \'%Y-%m\')
               FROM payroll_obligations obligation
              WHERE obligation.supplier_id = ?
                AND obligation.environment = \'production\'
                AND obligation.agenda_code = ?
                AND obligation.source_event_type = ?
                AND obligation.status <> \'cancelled\'
                AND obligation.period_start >= (
                      SELECT DATE_FORMAT(MIN(employment.start_date), \'%Y-%m-01\')
                        FROM payroll_employments employment
                       WHERE employment.supplier_id = ?
                         AND employment.id IN (' . $placeholders . ')
                    )',
        );
        $statement->execute([
            $supplierId,
            HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
            HealthInsuranceSubmissionService::SOURCE_EVENT_BULK_NOTIFICATION,
            $supplierId,
            ...array_keys($wanted),
        ]);
        $periods = array_map(strval(...), $statement->fetchAll(PDO::FETCH_COLUMN));
        if ($periods === []) {
            return [];
        }
        $notified = ($this->notifications)()->bulkNotifiedInPeriods($supplierId, 'production', $periods);

        $covered = [];
        foreach (array_keys($notified) as $reference) {
            // payroll_health_notification:{vztah}:{druh}:{den}[:outgoing]
            $parts = explode(':', (string) $reference);
            $employmentId = (int) ($parts[1] ?? 0);
            $kind = (string) ($parts[2] ?? '');
            foreach ($wanted[$employmentId][$kind] ?? [] as $itemId) {
                $covered[$itemId] = true;
            }
        }

        return $covered;
    }
}
