<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use PDO;

/** Nastavení zdroje z dimenzí (#403): tvar vstupu a pravidla, která musí platit při uložení. */
final class FundingConditions
{
    /** Pole, která starší rozhraní neposílá; chybějící pole se při úpravě zdroje nemění. */
    public const FIELDS = ['conditions', 'action_account_prefixes', 'action_budget_cents', 'max_share_percent', 'budget_items'];
    private const MAX_VALUES = 50;
    private const MAX_ITEMS = 50;

    public function __construct(private readonly Connection $db, private readonly DimensionService $dimensions) {}

    /** @param array<string,mixed> $input @return array<string,mixed> jen poslaná pole */
    public static function normalize(array $input, int $maxCents): array
    {
        $out = [];
        if (array_key_exists('conditions', $input)) {
            $conditions = $input['conditions'];
            if (!is_array($conditions) || count($conditions) !== 2 || !isset($conditions['action'], $conditions['funded'])) self::invalid('Neplatné podmínky zdroje.');
            foreach (['action', 'funded'] as $role) {
                $items = $conditions[$role];
                if (!is_array($items) || !array_is_list($items) || count($items) > self::MAX_VALUES) self::invalid('Neplatné podmínky zdroje.');
                $values = [];
                foreach ($items as $item) {
                    if (!is_array($item) || !is_int($item['type_id'] ?? null) || !is_int($item['value_id'] ?? null) || $item['type_id'] <= 0 || $item['value_id'] <= 0 || count($item) !== 2) self::invalid('Neplatná hodnota dimenze v podmínkách zdroje.');
                    $values[$item['value_id']] = ['type_id' => $item['type_id'], 'value_id' => $item['value_id']];
                }
                usort($values, static fn(array $a, array $b): int => [$a['type_id'], $a['value_id']] <=> [$b['type_id'], $b['value_id']]);
                $out['conditions'][$role] = $values;
            }
        }
        if (array_key_exists('action_account_prefixes', $input)) $out['action_account_prefixes'] = self::prefixes($input['action_account_prefixes']);
        if (array_key_exists('action_budget_cents', $input)) {
            $budget = $input['action_budget_cents'];
            if ($budget !== null && (!is_int($budget) || $budget <= 0 || $budget > $maxCents)) self::invalid('Rozpočet akce musí být kladná částka v haléřích.');
            $out['action_budget_cents'] = $budget;
        }
        if (array_key_exists('max_share_percent', $input)) $out['max_share_percent'] = self::percent($input['max_share_percent'], 'Podíl dotace musí být větší než 0 a nejvýše 100 %, nejvýše na čtyři desetinná místa.');
        if (array_key_exists('budget_items', $input)) $out['budget_items'] = self::items($input['budget_items'], $maxCents);
        return $out;
    }

    /** @return list<array{title:string,account_prefixes:list<string>,limit_cents:?int,limit_percent:?string}> */
    private static function items(mixed $items, int $maxCents): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > self::MAX_ITEMS) self::invalid('Neplatný seznam položek rozpočtu.');
        return array_map(static function (mixed $item) use ($maxCents): array {
            if (!is_array($item) || array_diff(array_keys($item), ['title', 'account_prefixes', 'limit_cents', 'limit_percent']) !== []) self::invalid('Neplatný seznam položek rozpočtu.');
            $title = is_string($item['title'] ?? null) ? trim($item['title']) : '';
            if ($title === '' || mb_strlen($title) > 255) self::invalid('Název položky rozpočtu je povinný (nejvýše 255 znaků).');
            $prefixes = self::prefixes($item['account_prefixes'] ?? []);
            if ($prefixes === []) self::invalid('Položka rozpočtu musí mít aspoň jeden účet.');
            $cents = $item['limit_cents'] ?? null;
            if ($cents !== null && (!is_int($cents) || $cents <= 0 || $cents > $maxCents)) self::invalid('Limit položky rozpočtu musí být kladná částka v haléřích.');
            $percent = self::percent($item['limit_percent'] ?? null, 'Limit položky rozpočtu v procentech musí být větší než 0 a nejvýše 100 %, nejvýše na čtyři desetinná místa.');
            if ($cents === null && $percent === null) self::invalid('Položka rozpočtu musí mít limit částkou nebo v procentech z přiznané dotace.');
            return ['title' => $title, 'account_prefixes' => $prefixes, 'limit_cents' => $cents, 'limit_percent' => $percent];
        }, $items);
    }

    /**
     * Každý účet má nejvýš jednu položku a na každou položku dosáhne aspoň jeden způsobilý účet zdroje. Posuzují se začátky čísel
     * účtů, ne účtová osnova: účet, který v ní ještě není, může přibýt.
     *
     * @param list<array{title:string,account_prefixes:list<string>}> $items @param list<string> $eligible způsobilé účty zdroje, [] = všechny
     */
    private static function assertItems(array $items, array $eligible): void
    {
        $prefixes = array_merge(...array_column($items, 'account_prefixes'));
        $twice = array_keys(array_filter(array_count_values(array_map('strtoupper', $prefixes)), static fn(int $count): bool => $count > 1));
        if ($twice !== []) self::invalid('Stejný účet je ve více položkách rozpočtu: ' . $twice[0]);
        foreach ($items as $i => $item) {
            $reached = $eligible === [] || array_any($eligible, static fn(string $account): bool => FundingClaimMath::itemOf($account, $items) === $i
                || array_any($item['account_prefixes'], static fn(string $prefix): bool => FundingClaimMath::matchesPrefix($prefix, $account)));
            if (!$reached) self::invalid('Žádný způsobilý účet zdroje nepatří do položky rozpočtu: ' . $item['title']);
        }
    }

    /** @return list<string> */
    public static function prefixes(mixed $prefixes): array
    {
        if (!is_array($prefixes) || !array_is_list($prefixes) || count($prefixes) > 200) self::invalid('Neplatný seznam účtů.');
        foreach ($prefixes as $code) if (!is_string($code) || !preg_match('/^5[0-8][0-9]?(?:[.0-9A-Za-z]{0,7})$/D', $code)) self::invalid('Způsobilé účty musí být nákladové účty třídy 5.');
        $prefixes = array_values(array_unique($prefixes));
        sort($prefixes, SORT_STRING);
        return $prefixes;
    }

    private static function percent(mixed $value, string $message): ?string
    {
        if ($value === null) return null;
        if (is_float($value)) $value = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        $value = is_int($value) || is_string($value) ? (string) $value : '';
        if (!preg_match('/^[0-9]{1,3}(\.[0-9]{1,4})?$/D', $value) || bccomp($value, '0', 4) <= 0 || bccomp($value, '100', 4) > 0) self::invalid($message);
        return bcadd($value, '0', 4);
    }

    /**
     * Pravidla napříč poli. Hodnoty, které zdroj už má, se znovu neověřují: hodnota skupiny, ze které firma odešla, nesmí
     * bránit úpravě názvu; výpočet ji hlásí sám.
     *
     * @param array<string,mixed> $data úplná data zdroje @param ?array<string,mixed> $existing
     */
    public function assert(int $supplier, array $data, ?array $existing, bool $lock = true): void
    {
        self::assertItems($data['budget_items'], $data['account_prefixes']);
        ['action' => $action, 'funded' => $funded] = $data['conditions'];
        if ($action === []) {
            if ($funded !== []) self::invalid('Podmínka „hrazeno ze zdroje“ jen zužuje náklady akce. Nejdřív zadejte podmínku nákladů akce.');
            if ($data['action_budget_cents'] !== null || $data['max_share_percent'] !== null || $data['action_account_prefixes'] !== []) self::invalid('Podíl dotace, rozpočet a účty akce vyžadují podmínku nákladů akce.');
            return;
        }
        if ($data['activity_kind_ids'] !== []) self::invalid('Zdroj s podmínkami dimenzí druhy činnosti nepoužívá. Druh činnosti zadejte jako podmínku.');
        if ($data['action_budget_cents'] !== null && $data['max_share_percent'] !== null) self::invalid('Zadejte buď rozpočet akce, nebo podíl dotace, ne obojí.');
        if ($data['action_budget_cents'] !== null && $data['action_budget_cents'] < $data['budget_cents']) self::invalid('Rozpočet akce nesmí být nižší než přiznaná dotace.');
        if ($existing !== null && $existing['conditions'] === $data['conditions']) return;
        $all = [...$action, ...$funded];
        if (count(array_unique(array_column($all, 'type_id'))) > DimensionFilter::MAX_TYPES) self::invalid('Podmínky zdroje kombinují příliš mnoho typů dimenzí. Nejvýš typů: ' . DimensionFilter::MAX_TYPES);
        // Zamykací čtení: souběžné smazání hodnoty počká, místo aby uložení spadlo na cizím klíči.
        $ids = array_values(array_unique(array_column($all, 'value_id')));
        $q = $this->db->pdo()->prepare('SELECT id, type_id FROM dimension_values WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $q->execute($ids);
        $types = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($all as $condition) if ((int) ($types[$condition['value_id']] ?? 0) !== $condition['type_id']) self::invalid('Hodnota dimenze v podmínkách zdroje nebyla nalezena.');
        $filters = $this->dimensions->filtersFor($supplier, array_filter(['action' => array_column($action, 'value_id'), 'funded' => array_column($funded, 'value_id')]));
        if (in_array(null, $filters, true)) self::invalid('Hodnota dimenze v podmínkách zdroje nebyla nalezena.');
        if (!FundingDimensionClaims::withinAction($data['conditions'], $filters['action'])) self::invalid('Hodnota „hrazeno ze zdroje“ musí ležet ve větvi podmínky nákladů akce.');
    }

    /** Popis podmínek pro historii. @param array<string,mixed> $conditions @return array<string,string> */
    public function labels(int $supplier, array $conditions): array
    {
        $filters = $this->dimensions->filtersFor($supplier, array_filter(array_map(static fn(array $items): array => array_column($items, 'value_id'), $conditions)));
        return array_map(static fn(DimensionFilter $filter): string => implode('; ', array_map(static fn(DimensionFilter $one): string => (string) $one->label, $filter->criteria())), array_filter($filters));
    }

    private static function invalid(string $message): never
    {
        throw new FundingWorkException('funding_work_invalid', $message);
    }
}
