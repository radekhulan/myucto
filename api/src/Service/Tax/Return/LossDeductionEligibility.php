<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Smí poplatník odečíst daňovou ztrátu (§ 34 odst. 1 a 2 ZDP)?
 *
 * § 34 odst. 3 ZDP: odstavce 1 a 2 se nevztahují na obecně prospěšné společnosti (právní
 * forma 141), s výjimkou o.p.s., které jsou vysokou školou nebo poskytovatelem zdravotních
 * služeb s oprávněním podle zákona o zdravotních službách. Taková o.p.s. ztrátu neodečítá
 * a ani nepřenáší do dalších let. Výjimku z účetnictví poznat nelze, proto ji poplatník
 * uvádí v přiznání (vstup `loss_exception_34_3`).
 *
 * Jediné místo pravidla pro výpočet DPPO, evidenci ztrát i formulář přiznání.
 */
final class LossDeductionEligibility
{
    public const PUBLIC_BENEFIT_COMPANY = '141';
    public const EXCEPTIONS = ['university', 'health_care'];

    public static function legalForm(\PDO $pdo, int $supplierId): ?string
    {
        $stmt = $pdo->prepare('SELECT legal_form FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $value = $stmt->fetchColumn();
        return $value === false || $value === null || trim((string) $value) === '' ? null : trim((string) $value);
    }

    /** @param array<string,mixed> $inputs */
    public static function excluded(?string $legalForm, array $inputs): bool
    {
        return $legalForm === self::PUBLIC_BENEFIT_COMPANY
            && !in_array($inputs['loss_exception_34_3'] ?? null, self::EXCEPTIONS, true);
    }
}
