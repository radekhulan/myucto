<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Service\Tax\Return\PartnershipTaxShare;

/**
 * Výpočet kroku uzávěrky „Převod podílu na výsledku hospodaření společníkům" (čistý,
 * bez databáze).
 *
 * Veřejná obchodní společnost převádí společníkům celý výsledek hospodaření po zdanění,
 * zisk i ztrátu (§ 112 odst. 1 ZOK, ČÚS 002 bod 2.2.4): účet 71x pak nemá zůstatek.
 * Komanditní společnost převádí komplementářům jejich podíl na zisku i ztrátě (§ 126
 * odst. 1 ZOK, ČÚS 002 bod 2.2.5). Podíl komplementářů se počítá z výsledku před
 * zdaněním: daň z příjmů platí společnost jen ze své části (§ 20 odst. 4 ZDP, ř. 201
 * přiznání), a její část se teprve po zdanění dělí mezi komanditisty (§ 126 odst. 3 ZOK).
 * Procento je stejné jako v přiznání ({@see PartnershipTaxShare::partnersShare()}).
 *
 * Mezi společníky (komplementáře) se částka dělí poměrem ze společenské smlouvy, jinak
 * rovným dílem (§ 112 odst. 1, u k.s. přes § 126 odst. 2 ZOK).
 */
final class PartnerProfitShare
{
    public const NAME_MAX = 120;
    public const MAX_PARTNERS = 50;

    /**
     * Celková částka převodu (kladná = zisk převáděný společníkům, záporná = ztráta,
     * kterou společníci uhradí).
     *
     * @param array<string,mixed> $taxInputs vstupy přiznání k DPPO (podíl komplementářů)
     * @return array{amount: float, share: float, share_explicit: bool, basis: 'after_tax'|'before_tax', basis_amount: float}
     */
    public static function transferTotal(string $form, float $profitBeforeTax, float $profitAfterTax, array $taxInputs): array
    {
        $share = PartnershipTaxShare::partnersShare($form, $taxInputs);
        if ($form === PartnershipTaxShare::VOS) {
            return ['amount' => round($profitAfterTax, 2), 'share' => 1.0, 'share_explicit' => true, 'basis' => 'after_tax', 'basis_amount' => round($profitAfterTax, 2)];
        }
        return [
            'amount' => self::cents(round($profitBeforeTax * $share['share'], 2)),
            'share' => $share['share'],
            'share_explicit' => $share['explicit'],
            'basis' => 'before_tax',
            'basis_amount' => round($profitBeforeTax, 2),
        ];
    }

    /**
     * Ověří a sjednotí seznam společníků z požadavku.
     *
     * @return list<array{name: string, share_pct: ?float}>
     */
    public static function normalizePartners(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ClosingException('validation_failed', 'Seznam společníků musí být pole.', 422);
        }
        if (count($raw) > self::MAX_PARTNERS) {
            throw new ClosingException('validation_failed', 'Společníků může být nejvýše ' . self::MAX_PARTNERS . '.', 422);
        }
        $out = [];
        $names = [];
        foreach ($raw as $i => $row) {
            if (!is_array($row)) {
                throw new ClosingException('validation_failed', 'Společník č. ' . ($i + 1) . ' musí být objekt.', 422);
            }
            $name = trim(preg_replace('/\s+/u', ' ', (string) ($row['name'] ?? '')) ?? '');
            if ($name === '') {
                throw new ClosingException('partner_share_name_required', 'Vyplňte jméno společníka č. ' . ($i + 1) . '.', 422);
            }
            if (mb_strlen($name) > self::NAME_MAX) {
                throw new ClosingException('validation_failed', 'Jméno společníka může mít nejvýše ' . self::NAME_MAX . ' znaků.', 422);
            }
            $key = mb_strtolower($name);
            if (isset($names[$key])) {
                throw new ClosingException('partner_share_duplicate', 'Společník ' . $name . ' je v seznamu dvakrát.', 422);
            }
            $names[$key] = true;
            $pct = $row['share_pct'] ?? null;
            if ($pct === '' || $pct === null) {
                $pct = null;
            } elseif (!is_numeric($pct) || (float) $pct <= 0.0 || (float) $pct > 100.0) {
                throw new ClosingException('partner_share_invalid_pct', 'Podíl společníka ' . $name . ' zadejte v procentech nad 0 a nejvýše 100.', 422);
            } else {
                $pct = round((float) $pct, 4);
            }
            $out[] = ['name' => $name, 'share_pct' => $pct];
        }
        $given = array_filter($out, static fn (array $p): bool => $p['share_pct'] !== null);
        if ($given !== [] && count($given) !== count($out)) {
            throw new ClosingException('partner_share_pct_incomplete', 'Podíl zadejte všem společníkům, nebo nikomu (pak se dělí rovným dílem).', 422);
        }
        if ($given !== [] && abs(array_sum(array_column($out, 'share_pct')) - 100.0) > 0.0001) {
            throw new ClosingException('partner_share_pct_sum', 'Podíly společníků musí dát dohromady 100 %.', 422);
        }
        return $out;
    }

    /**
     * Rozpis částky na společníky v haléřích tak, aby součet seděl přesně (zbytek po
     * zaokrouhlení dostanou společníci s největší odříznutou částí).
     *
     * @param list<array{name: string, share_pct: ?float}> $partners
     * @return array{equal_split: bool, rows: list<array{name: string, share_pct: float, amount: float}>}
     */
    public static function split(float $total, array $partners): array
    {
        if ($partners === []) {
            return ['equal_split' => false, 'rows' => []];
        }
        $equal = $partners[0]['share_pct'] === null;
        $count = count($partners);
        $weights = array_map(static fn (array $p): float => $equal ? 1.0 / $count : (float) $p['share_pct'] / 100.0, $partners);
        $totalCents = (int) round(abs($total) * 100);
        $sign = $total < 0 ? -1 : 1;
        $cents = [];
        $fractions = [];
        foreach ($weights as $i => $w) {
            $exact = $totalCents * $w;
            $cents[$i] = (int) floor($exact + 1e-9);
            $fractions[$i] = $exact - $cents[$i];
        }
        $rest = $totalCents - array_sum($cents);
        arsort($fractions);
        foreach (array_keys($fractions) as $i) {
            if ($rest <= 0) {
                break;
            }
            $cents[$i]++;
            $rest--;
        }
        $rows = [];
        foreach ($partners as $i => $p) {
            $rows[] = [
                'name' => $p['name'],
                'share_pct' => round($weights[$i] * 100, 4),
                'amount' => self::cents($sign * $cents[$i] / 100),
            ];
        }
        return ['equal_split' => $equal, 'rows' => $rows];
    }

    private static function cents(float $amount): float
    {
        $v = round($amount, 2);
        return $v == 0.0 ? 0.0 : $v;
    }
}
