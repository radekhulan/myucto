<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AccountRoleResolver;
use MyInvoice\Service\Accounting\AccountingFrameworkException;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Accounting\FrameworkOperationPolicy;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Tax\Return\TaxLossService;

/**
 * Odložená daň — ČÚS 003 a § 59 vyhlášky 500/2002 Sb. (účty 481 a 592).
 *
 * Systém o odložené dani neúčtoval vůbec: účty 481 a 592 byly jen řádky v šabloně osnovy
 * a výkazy je měly namapované, ale nic na ně nikdy nepřistálo — žádný výpočet přechodných
 * rozdílů, žádná kontace, žádný krok uzávěrky. Splatná daň 591/341 přitom hotová byla.
 *
 * ── Co se počítá ────────────────────────────────────────────────────────────────────
 * Přechodný rozdíl k rozvahovému dni, tedy rozdíl mezi ÚČETNÍ a DAŇOVOU hodnotou aktiv
 * a závazků, který se v budoucnu projeví v základu daně:
 *
 *   1. Dlouhodobý majetek — účetní zůstatková cena minus daňová (KUMULATIVNĚ za celé
 *      portfolio, ne roční rozdíl odpisů). Účetní ZC vyšší než daňová znamená, že daňové
 *      odpisy předběhly účetní: v budoucnu se odečte méně, základ daně bude vyšší →
 *      odložený daňový ZÁVAZEK.
 *   2. Daňová ztráta k převedení (§ 34 odst. 1 ZDP) — v budoucnu sníží základ daně
 *      → odložená daňová POHLEDÁVKA.
 *   3. Ruční tituly (opravné položky, rezervy nad rámec ZoR, …) — systém je z dat
 *      spolehlivě neodliší, proto se zadávají.
 *
 * Trvalé rozdíly (nedaňové náklady) do odložené daně NEPATŘÍ — nikdy se v základu daně
 * neprojeví, takže by je zahrnutí systematicky nadhodnotilo.
 *
 * ── Sazba ───────────────────────────────────────────────────────────────────────────
 * § 59 odst. 2: použije se sazba období, ve kterém se rozdíl uplatní, tedy sazba
 * NÁSLEDUJÍCÍHO roku, ne roku běžného. Není-li pro něj ještě ověřená sada konstant,
 * spadne se na sazbu běžného roku a služba to hlásí — tiché použití staré sazby by
 * u roku se změnou sazby dalo špatné číslo.
 *
 * ── Opatrnost u pohledávky (§ 59 odst. 4) ───────────────────────────────────────────
 * Odložená daňová POHLEDÁVKA se zaúčtuje jen tehdy, je-li pravděpodobné, že bude v budoucnu
 * dosaženo základu daně, o který ji lze uplatnit. Tuhle pravděpodobnost systém posoudit
 * nemůže, proto ji NIKDY neúčtuje sám: {@see compute()} ji vrátí s příznakem
 * `requires_prudence_check` a rozhodnutí zůstává na účetní. Závazek se naopak účtuje vždy.
 *
 * Read-only: nic neúčtuje, jen počítá podklad pro krok uzávěrky.
 */
final class DeferredTaxService
{
    public function __construct(
        private readonly Connection $db,
        private readonly TaxConstantsRepository $taxConstants,
    ) {}

    /**
     * Podklad odložené daně k rozvahovému dni.
     *
     * @param array<string,float> $manual ruční tituly: popis => přechodný rozdíl
     *        (kladný = budoucí zvýšení základu daně → závazek)
     *
     * @return array{
     *   fiscal_year:int, as_of:string, rate:float, rate_year:int, rate_is_fallback:bool,
     *   titles:list<array{key:string, label:string, difference:float, kind:string}>,
     *   net_difference:float, deferred_tax:float, kind:string,
     *   requires_prudence_check:bool, warnings:list<string>
     * }
     */
    public function compute(int $supplierId, int $fiscalYear, string $asOf, array $manual = []): array
    {
        try {
            FrameworkOperationPolicy::assertAllowed(AccountRoleResolver::fromConnection($this->db)->forDate($supplierId, $asOf), 'deferred_tax');
        } catch (AccountingFrameworkException $e) {
            throw new ClosingException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        $nextYear = FiscalPeriodKey::year((new AccountingPeriodRepository($this->db))->fiscalCalendar($supplierId)->next($fiscalYear));
        [$rate, $rateYear, $rateFallback] = $this->rateFor($fiscalYear, $nextYear);
        $warnings = [];
        if ($rateFallback) {
            $warnings[] = sprintf(
                'Pro rok %d nejsou ověřené daňové konstanty — použita sazba roku %d (%s %%). '
                    . 'Podle § 59 odst. 2 vyhlášky se má použít sazba období, ve kterém se rozdíl uplatní.',
                $nextYear,
                $rateYear,
                number_format($rate * 100, 2, ',', ' '),
            );
        }

        $titles = [];

        $assets = $this->assetDifference($supplierId, $fiscalYear);
        if (round($assets, 2) != 0.0) {
            $titles[] = [
                'key'        => 'assets',
                'label'      => 'Rozdíl účetní a daňové zůstatkové ceny dlouhodobého majetku',
                'difference' => round($assets, 2),
                'kind'       => $assets > 0 ? 'liability' : 'asset',
            ];
        }

        $loss = $this->taxLossCarryforward($supplierId, $fiscalYear);
        if (round($loss, 2) > 0.0) {
            // Ztráta budoucí základ SNÍŽÍ → záporný přechodný rozdíl → pohledávka.
            $titles[] = [
                'key'        => 'tax_loss',
                'label'      => 'Daňová ztráta k převedení (§ 34 odst. 1 ZDP)',
                'difference' => round(-$loss, 2),
                'kind'       => 'asset',
            ];
            if (!$this->returnSettled($supplierId, $fiscalYear)) {
                $warnings[] = sprintf(
                    'Přiznání za rok %s není uzamčené, proto částka ještě neobsahuje odečet ztráty v tomto roce ani ztrátu, '
                        . 'která v něm vznikla. Uzamkněte přiznání a výpočet načtěte znovu, nebo částku upravte.',
                    FiscalPeriodKey::label($fiscalYear),
                );
            }
        }

        foreach ($manual as $label => $difference) {
            $difference = round((float) $difference, 2);
            if ($difference == 0.0) {
                continue;
            }
            $titles[] = [
                'key'        => 'manual',
                'label'      => (string) $label,
                'difference' => $difference,
                'kind'       => $difference > 0 ? 'liability' : 'asset',
            ];
        }

        $net = round(array_sum(array_column($titles, 'difference')), 2);
        // § 59: odložená daňová pohledávka i závazek se vykazují jedinou částkou na 481,
        // takže rozhoduje ČISTÝ rozdíl, ne jednotlivé tituly.
        $deferred = round($net * $rate, 2);
        $kind = $deferred > 0.0 ? 'liability' : ($deferred < 0.0 ? 'asset' : 'none');

        if ($kind === 'asset') {
            $warnings[] = 'Vychází odložená daňová POHLEDÁVKA. Podle § 59 odst. 4 vyhlášky se '
                . 'účtuje jen tehdy, je-li pravděpodobné, že bude dosaženo základu daně, o který '
                . 'ji lze uplatnit — to systém posoudit nemůže, posuďte to před zaúčtováním.';
        }

        return [
            'fiscal_year'             => $fiscalYear,
            'as_of'                   => $asOf,
            'rate'                    => $rate,
            'rate_year'               => $rateYear,
            'rate_is_fallback'        => $rateFallback,
            'titles'                  => $titles,
            'net_difference'          => $net,
            'deferred_tax'            => $deferred,
            'kind'                    => $kind,
            'requires_prudence_check' => $kind === 'asset',
            'warnings'                => $warnings,
        ];
    }

    /**
     * Sazba pro odloženou daň — § 59 odst. 2: sazba období, ve kterém se rozdíl uplatní,
     * tedy roku, ve kterém začíná NÁSLEDUJÍCÍ období. Chybí-li pro něj konstanty, spadne se na běžný rok.
     *
     * @return array{0:float, 1:int, 2:bool} [sazba, rok sazby, použit fallback]
     */
    private function rateFor(int $fiscalYear, int $nextYear): array
    {
        try {
            $next = $this->taxConstants->forExactYear($nextYear);
            if ($next !== [] && isset($next['corporate_tax_rate'])) {
                return [(float) $next['corporate_tax_rate'], $nextYear, false];
            }
        } catch (\Throwable) {
            // Konstanty pro následující rok ještě nejsou — fallback níž.
        }

        return [(float) $this->taxConstants->forYear($fiscalYear)['corporate_tax_rate'], FiscalPeriodKey::year($fiscalYear), true];
    }

    /**
     * Kumulativní rozdíl účetní a daňové zůstatkové ceny majetku k rozvahovému dni.
     *
     * Bere se POSLEDNÍ evidovaný odpis každého druhu do daného roku včetně — majetek, který
     * se v běžném roce už neodepisuje (dokončený, pozastavený), by při filtru na jediný rok
     * z výpočtu vypadl a rozdíl by tiše zmizel, ačkoli přechodný rozdíl trvá dál.
     *
     * Kladný výsledek = účetní ZC > daňová ZC (daňové odpisy předběhly účetní) → závazek.
     */
    private function assetDifference(int $supplierId, int $fiscalYear): float
    {
        $ordinal = FiscalPeriodKey::sqlOrdinal('fiscal_year');
        $entryOrdinal = FiscalPeriodKey::sqlOrdinal('de.fiscal_year');
        $sql =
            "SELECT de.kind, SUM(de.residual_value_end) AS residual
               FROM depreciation_entries de
               JOIN (
                   SELECT asset_id, kind, MAX({$ordinal}) AS last_year
                     FROM depreciation_entries
                    WHERE supplier_id = ? AND {$ordinal} <= ?
                 GROUP BY asset_id, kind
               ) last
                 ON last.asset_id = de.asset_id
                AND last.kind = de.kind
                AND last.last_year = {$entryOrdinal}
              WHERE de.supplier_id = ?
           GROUP BY de.kind";

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId, FiscalPeriodKey::ordinal($fiscalYear), $supplierId]);

        $byKind = ['accounting' => 0.0, 'tax' => 0.0];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $byKind[(string) $r['kind']] = (float) $r['residual'];
        }

        return $byKind['accounting'] - $byKind['tax'];
    }

    /** Evidence ztrát už obsahuje výsledek roku: přiznání je uzamčené, nebo převzaté jako podané jinde. */
    private function returnSettled(int $supplierId, int $fiscalYear): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM income_tax_returns
              WHERE supplier_id = ? AND year = ? AND taxpayer_type = 'po'
                AND ((status = 'final' AND computed IS NOT NULL) OR JSON_VALUE(inputs, '$.filed_source.file_sha1') IS NOT NULL)
              LIMIT 1"
        );
        $stmt->execute([$supplierId, $fiscalYear]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Daňová ztráta právnické osoby, kterou půjde odečíst v obdobích po rozvahovém dni (§ 34 odst. 1 ZDP): bez částí
     * uplatněných do konce období (i zpětně) a bez ztrát, kterým tímto obdobím končí lhůta pro odečet.
     */
    private function taxLossCarryforward(int $supplierId, int $fiscalYear): float
    {
        if (!$this->db->hasTable('tax_losses')) {
            return 0.0;
        }

        return (new TaxLossService($this->db, $this->taxConstants))->carryforwardAfter($supplierId, 'po', $fiscalYear);
    }
}
