<?php

declare(strict_types=1);
namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Service\Tax\Return\TaxReturnException;

/**
 * Uložené vstupy přiznání 504, které zneplatnila pozdější změna jinde (základ daně, posouzení J6, právní profil,
 * evidence ztrát). Koncept se bez nich spočítá předběžně, aby šel načíst a vstup opravit; hodnota zůstává uložená.
 *
 * Výchozí výpočet je přísný: finalizace, XML, zálohy, uzávěrka i podání kolektor nepředávají a na neplatném vstupu
 * dál skončí chybou. Tolerantní výpočet si volající vyžádá výslovně přes {@see run()}.
 */
final class NonprofitDppoInputProblems
{
    public const REDUCTION = 'reduction';
    public const DONATIONS = 'donations';
    public const LOSS = 'loss_carryforward';
    public const ADJUSTMENT = 'adjustment';
    public const DOCUMENTED_LINE = 'documented_line';
    /** Ruční úpravy základu z přiznání 500, které zůstaly uložené po převodu roku na 504. */
    public const MANUAL_ITEMS = 'manual_items';

    /** Evidence ztrát, ze které nejde sestavit příloha E; opravuje se v evidenci a uložený odečet se počítá dál. */
    public const LOSS_REGISTER = 'loss_register';
    /** Zdaňovací období, pro které přílohu E sestavit nejde; uložené údaje jsou v pořádku. */
    public const LOSS_PERIOD = 'loss_period';

    /** @var array<string,array<string,mixed>> */
    private array $items = [];
    /** @var array<string,TaxReturnException> */
    private array $errors = [];
    /** @var array<string,mixed>|null */
    private ?array $gathered = null;

    /** @param array<string,mixed> $inputs vstupy použité ve výpočtu; neplatné se z nich vynechávají */
    private function __construct(private readonly array $saved, private array $inputs) {}

    /**
     * Spočítá přiznání a vstupy, na kterých výpočet skončil, vynechá. Chyba, kterou vstupy nezpůsobily, projde dál.
     *
     * `$compute` načte podklady přes {@see gathered()} a kalkulátoru předá {@see inputs()} přečtené až po načtení.
     *
     * @template T of array
     * @param array<string,mixed> $inputs
     * @param callable(self):T $compute
     * @return array{0:T,1:list<array<string,mixed>>,2:self} výsledek, neplatné vstupy a kolektor
     */
    public static function run(array $inputs, callable $compute): array
    {
        $problems = new self($inputs, $inputs);
        while (true) {
            try {
                $result = $compute($problems);
                return [$result, $problems->describe($result), $problems];
            } catch (TaxReturnException $e) {
                // Ztráta se vynechá nejvýš jednou a snížení nejvýš jednou před ní a jednou po ní, smyčka tedy skončí.
                if (!$problems->dropCausing($e)) throw $e;
            }
        }
    }

    /** @return array<string,mixed> */
    public function inputs(): array
    {
        return $this->inputs;
    }

    /**
     * Podklady se načtou jednou, všechny průchody tak počítají nad stejným stavem účetnictví a posouzení. Další průchod
     * mění jen částku snížení nebo odečet ztráty, na kterých podklady kromě otisku voleb nezávisí.
     *
     * @param callable():array<string,mixed> $gather
     * @return array<string,mixed>
     */
    public function gathered(callable $gather): array
    {
        return $this->gathered = $this->gathered === null ? $gather()
            : NonprofitDppoComputation::withElections($this->gathered, (array) ($this->inputs['nonprofit'] ?? []));
    }

    /**
     * Volby, které neodpovídají potvrzenému posouzení nebo právnímu profilu, zjistí dřív než výpočet.
     *
     * @param array<string,mixed> $assessment
     * @param callable(list<mixed>):mixed $adjustments sestaví úpravy, nebo skončí TaxReturnException
     * @return array<string,mixed> použitelné vstupy
     */
    public function usable(array $assessment, array $legalProfile, callable $adjustments): array
    {
        if (NonprofitDppoComputation::hasManualItems($this->inputs)) {
            $this->drop(self::MANUAL_ITEMS, '', NonprofitDppoComputation::manualItemsUnsupported());
        }
        $elections = $this->inputs['nonprofit'] ?? [];
        if (!is_array($elections)) return $this->inputs;

        $documented = $elections['documented_lines'] ?? [];
        if (is_array($documented)) {
            foreach ((new NonprofitDppoClassificationBridge())->invalidDocumentedLines($assessment['result']['rows'] ?? [], $documented) as $id => $e) {
                $this->drop(self::DOCUMENTED_LINE, (string) $id, $e);
            }
        }
        $items = $elections['adjustments'] ?? [];
        if (is_array($items) && $items !== []) $this->dropAdjustments($items, $adjustments);
        $profile = NonprofitDppoLegalRules::profile($legalProfile);
        if (($elections['reduction_kc'] ?? 0) > 0 && $profile['reduction_band'] === 'ineligible') {
            $this->drop(self::REDUCTION, '', NonprofitDppoComputation::reductionIneligible());
        }
        if (in_array($profile['kind'], ['narrow_vpp', 'broad_vpp'], true) && $this->hasDonations()) {
            $this->drop(self::DONATIONS, '', NonprofitDppoComputation::donationIneligible());
        }
        return $this->inputs;
    }

    /**
     * Úpravy se ověřují společně, protože nesmějí opakovat týž náklad. Neplatná se hledá půlením začátku seznamu, aby
     * počet ověření nerostl s druhou mocninou počtu úprav.
     *
     * @param list<mixed> $items
     */
    private function dropAdjustments(array $items, callable $adjustments): void
    {
        $failure = static function (array $list) use ($adjustments): ?TaxReturnException {
            try {
                $adjustments($list);
                return null;
            } catch (TaxReturnException $e) {
                return $e;
            }
        };
        $valid = [];
        $from = 0;
        while (($error = $failure([...$valid, ...array_slice($items, $from)])) !== null) {
            $low = 1;
            $high = count($items) - $from;
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                $e = $failure([...$valid, ...array_slice($items, $from, $middle)]);
                if ($e === null) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                    $error = $e;
                }
            }
            $valid = [...$valid, ...array_slice($items, $from, $low - 1)];
            $from += $low;
            $this->drop(self::ADJUSTMENT, (string) ($from - 1), $error);
        }
    }

    /**
     * Příloha E nejde sestavit kvůli evidenci (například ručně zaevidovaná ztráta bez dokladu období) nebo období
     * přiznání. Koncept se spočítá bez přílohy a s uloženým odečtem, aby kvůli cizí vadě nevyšla vyšší daň. Odečet,
     * který evidence nepokryje, je naopak neplatný sám a vynechá ho {@see run()}.
     */
    public function lossAppendixFailed(TaxReturnException $e): bool
    {
        if (!str_starts_with($e->errorCode, 'loss_') || $e->errorCode === 'loss_allocation_insufficient') return false;
        $this->drop($e->errorCode === 'loss_allocation_period_unsupported' ? self::LOSS_PERIOD : self::LOSS_REGISTER, '', $e);
        return true;
    }

    /**
     * Neplatné vstupy, které v dřívějším stavu nebyly nebo mají jinou hodnotu, tedy je přináší nové uložení.
     * Dokud nejde sestavit příloha E, nejde ani zvýšit odečet ztráty: neměla by ho čím doložit. Snížit ho jde.
     */
    public function firstNewAgainst(self $before): ?TaxReturnException
    {
        // Nově zvolená výjimka § 34 odst. 3 uplatní i dříve uložený odečet, proto je totéž co jeho zvýšení.
        $loss = (float) ($this->saved['loss_carryforward'] ?? 0);
        $lossRaised = $loss > (float) ($before->saved['loss_carryforward'] ?? 0)
            || ($loss > 0 && !empty($this->saved['loss_exception_34_3']) && empty($before->saved['loss_exception_34_3']));
        foreach ($this->items as $key => $item) {
            $known = $before->items[$key] ?? null;
            if ($lossRaised && in_array($item['kind'], [self::LOSS_REGISTER, self::LOSS_PERIOD], true)) return $this->errors[$key];
            if ($known === null || NonprofitTaxRules::hash(['v' => $known['compared']]) !== NonprofitTaxRules::hash(['v' => $item['compared']])) {
                return $this->errors[$key];
            }
        }
        return null;
    }

    public function firstError(): ?TaxReturnException
    {
        return $this->errors === [] ? null : reset($this->errors);
    }

    public function any(): bool
    {
        return $this->items !== [];
    }

    private function dropCausing(TaxReturnException $e): bool
    {
        if ($e->errorCode === 'nonprofit_dppo_reduction_exceeded' && ($this->inputs['nonprofit']['reduction_kc'] ?? 0) > 0) {
            $this->drop(self::REDUCTION, '', $e);
            return true;
        }
        if ($e->errorCode === 'loss_allocation_insufficient' && (float) ($this->inputs['loss_carryforward'] ?? 0) > 0) {
            $this->drop(self::LOSS, '', $e);
            // Limit se měřil ze základu po odečtu ztráty, která neplatí. Bez ní snížení může být v pořádku.
            if (($this->items[self::REDUCTION . ':']['code'] ?? null) === 'nonprofit_dppo_reduction_exceeded') {
                unset($this->items[self::REDUCTION . ':'], $this->errors[self::REDUCTION . ':']);
                $this->inputs['nonprofit']['reduction_kc'] = $this->saved['nonprofit']['reduction_kc'];
            }
            return true;
        }
        return false;
    }

    private function hasDonations(): bool
    {
        return (float) ($this->inputs['donations'] ?? 0) > 0 || ($this->inputs['donation_items'] ?? []) !== [];
    }

    private function drop(string $kind, string $id, TaxReturnException $e): void
    {
        $saved = (array) ($this->saved['nonprofit'] ?? []);
        [$value, $amount] = match ($kind) {
            self::REDUCTION => [$saved['reduction_kc'], (float) $saved['reduction_kc']],
            self::DONATIONS => [[$this->saved['donations'] ?? 0, $this->saved['donation_items'] ?? []], $this->donationsTotal()],
            self::LOSS => [$this->saved['loss_carryforward'], (float) $this->saved['loss_carryforward']],
            self::ADJUSTMENT => [$saved['adjustments'][(int) $id], self::adjustmentAmount($saved['adjustments'][(int) $id])],
            self::DOCUMENTED_LINE => [$saved['documented_lines'][$id], null],
            self::LOSS_REGISTER, self::LOSS_PERIOD => [null, null],
            self::MANUAL_ITEMS => [[$this->saved['manual_increase_items'] ?? [], $this->saved['manual_decrease_items'] ?? []], null],
        };
        // Úprava se pozná podle obsahu, ne podle pořadí: po odstranění jiné úpravy se pořadí posune.
        $key = $kind . ':' . ($kind === self::ADJUSTMENT ? NonprofitTaxRules::hash(['v' => $value]) . ':' . $this->sameBefore($value) : $id);
        $this->errors[$key] = $e;
        $this->items[$key] = ['kind' => $kind, 'id' => $id, 'code' => $e->errorCode, 'message' => $e->getMessage(), 'value' => $value, 'amount' => $amount,
            // Doložení patří k částce: změněné by se jinak uložilo bez ověření.
            'compared' => $kind === self::REDUCTION ? [$value, $saved['reduction_evidence'] ?? null] : $value];

        if ($kind === self::REDUCTION) {
            $this->inputs['nonprofit']['reduction_kc'] = 0;
        } elseif ($kind === self::DONATIONS) {
            $this->inputs['donations'] = 0;
            $this->inputs['donation_items'] = [];
        } elseif ($kind === self::LOSS) {
            $this->inputs['loss_carryforward'] = 0;
        } elseif ($kind === self::LOSS_REGISTER || $kind === self::LOSS_PERIOD) {
            return;
        } elseif ($kind === self::MANUAL_ITEMS) {
            $this->inputs['manual_increase_items'] = [];
            $this->inputs['manual_decrease_items'] = [];
        } elseif ($kind === self::DOCUMENTED_LINE) {
            unset($this->inputs['nonprofit']['documented_lines'][$id]);
        } else {
            $dropped = array_column(array_filter($this->items, static fn (array $item): bool => $item['kind'] === self::ADJUSTMENT), 'id');
            $this->inputs['nonprofit']['adjustments'] = self::without($saved['adjustments'], $dropped);
        }
    }

    /**
     * Popis pro rozhraní. `removal` je částečné tělo vstupů, které odstraní právě tuto hodnotu; použije ho jen
     * výslovná akce uživatele.
     *
     * @return list<array<string,mixed>>
     */
    private function describe(array $result): array
    {
        $saved = (array) ($this->saved['nonprofit'] ?? []);
        $out = [];
        foreach ($this->items as $item) {
            $limit = $item['kind'] === self::REDUCTION && $item['code'] === 'nonprofit_dppo_reduction_exceeded'
                ? ($result['result']['nonprofit']['reduction_limit_kc'] ?? $result['nonprofit']['reduction_limit_kc'] ?? null) : null;
            $removal = match ($item['kind']) {
                self::REDUCTION => ['nonprofit' => ['reduction_kc' => 0]],
                self::DONATIONS => ['donations' => 0, 'donation_items' => []],
                self::LOSS => ['loss_carryforward' => 0],
                self::LOSS_REGISTER, self::LOSS_PERIOD => null,
                self::MANUAL_ITEMS => ['manual_increase_items' => [], 'manual_decrease_items' => []],
                self::ADJUSTMENT => ['nonprofit' => ['adjustments' => self::without($saved['adjustments'], [$item['id']])]],
                self::DOCUMENTED_LINE => ['nonprofit' => ['documented_lines' => (object) array_diff_key($saved['documented_lines'], [$item['id'] => true])]],
            };
            $out[] = ['kind' => $item['kind'], 'id' => $item['id'], 'code' => $item['code'],
                'message' => ErrorCatalog::lookup($item['message'], Locale::current()),
                'amount' => $item['amount'], 'limit' => $limit, 'value' => $item['value'], 'removal' => $removal];
        }
        return $out;
    }

    private function donationsTotal(): float
    {
        $items = (array) ($this->saved['donation_items'] ?? []);
        return $items === [] ? (float) ($this->saved['donations'] ?? 0) : array_sum(array_map(static fn (array $i): float => (float) ($i['amount'] ?? 0), $items));
    }

    private static function adjustmentAmount(mixed $item): ?float
    {
        $cents = is_array($item) ? ($item['amount_cents'] ?? $item['tax_deductible_cents'] ?? null) : null;
        return is_int($cents) ? $cents / 100 : null;
    }

    /** Pořadí mezi už vynechanými úpravami stejného obsahu. */
    private function sameBefore(mixed $value): int
    {
        return count(array_filter($this->items, static fn (array $item): bool => $item['kind'] === self::ADJUSTMENT && $item['value'] === $value));
    }

    /** @param list<mixed> $items @param list<string> $ids @return list<mixed> */
    private static function without(array $items, array $ids): array
    {
        return array_values(array_filter($items, static fn (int $index): bool => !in_array((string) $index, $ids, true), ARRAY_FILTER_USE_KEY));
    }
}
