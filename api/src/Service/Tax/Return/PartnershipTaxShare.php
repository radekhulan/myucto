<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Základ daně osobních společností, který se daní u společníků (SSOT pro DPPO, krok
 * uzávěrky Daň z příjmů i předfinalizační nálezy).
 *
 * Veřejná obchodní společnost (právní forma 111): předmětem DPPO jsou u ní jen příjmy
 * zdaněné zvláštní sazbou (§ 18b odst. 1 ZDP), základ daně zjištěný podle § 23 odst. 2
 * písm. a) se celý rozděluje mezi společníky v poměru podílu na zisku (§ 7 odst. 4
 * a § 20 odst. 5 ZDP). Daň z jejího zisku tedy nevzniká a přiznání podávat nemusí
 * (§ 38mb písm. c) ZDP).
 *
 * Komanditní společnost (právní forma 113): základ daně se snižuje o část připadající
 * komplementářům (§ 20 odst. 4 ZDP, ř. 201 přiznání), stejně daňová ztráta (§ 34 odst. 2).
 * Zbytek se daní u společnosti. Podíl komplementářů na zisku určuje společenská smlouva;
 * když ho nestanoví, dělí se zisk mezi společnost a komplementáře na polovinu (§ 126
 * odst. 1 zákona o obchodních korporacích).
 *
 * Výsledek hospodaření na ř. 10 je před převodem podílů společníkům (účtová skupina 59
 * se do ř. 10 nepočítá), jak chtějí pokyny k ř. 10.
 */
final class PartnershipTaxShare
{
    public const VOS = 'vos';
    public const KS = 'ks';
    public const STATUTORY_GENERAL_PARTNER_SHARE = 0.5;

    private const LEGAL_FORMS = ['111' => self::VOS, '113' => self::KS];

    public static function forLegalForm(?string $legalForm): ?string
    {
        return self::LEGAL_FORMS[trim((string) $legalForm)] ?? null;
    }

    public static function forSupplier(\PDO $pdo, int $supplierId): ?string
    {
        $stmt = $pdo->prepare('SELECT legal_form FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $value = $stmt->fetchColumn();
        return self::forLegalForm($value === false || $value === null ? null : (string) $value);
    }

    /**
     * Podíl základu daně, který se daní u společníků: v.o.s. celý, k.s. podíl
     * komplementářů (vstup `general_partner_share_pct`, jinak zákonná polovina).
     *
     * @param array<string,mixed> $inputs
     * @return array{share: float, explicit: bool}
     */
    public static function partnersShare(string $form, array $inputs): array
    {
        if ($form === self::VOS) {
            return ['share' => 1.0, 'explicit' => true];
        }
        $raw = $inputs['general_partner_share_pct'] ?? null;
        if (is_numeric($raw) && (float) $raw >= 0.0 && (float) $raw <= 100.0) {
            return ['share' => round((float) $raw / 100.0, 6), 'explicit' => true];
        }
        return ['share' => self::STATUTORY_GENERAL_PARTNER_SHARE, 'explicit' => false];
    }

    /** Ř. 201: část základu daně nebo daňové ztráty (ř. 200) připadající společníkům. */
    public static function line201(string $form, float $base, array $inputs): float
    {
        if ($form === self::VOS) {
            return $base;
        }
        return TaxFormAmount::kc($base * self::partnersShare($form, $inputs)['share']);
    }
}
