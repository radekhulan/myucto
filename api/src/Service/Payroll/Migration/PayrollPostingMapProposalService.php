<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Migration;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollEmployerSettingsRepository;
use PDO;

/**
 * Vstupní bod pro převod: z převzatého zaúčtování postaví a uloží návrh.
 *
 * Existuje kvůli volajícím. Bez něj by si každý převod musel sám sehnat osnovu
 * firmy a její dosavadní předkontace, a právě tam se dá udělat chyba, po které
 * návrh vypadá hotově a přitom srovnává proti prázdnu: osnova načtená i s
 * neaktivními účty označí za „v osnově" i účet, který se uložit nedá.
 *
 * ⚠ Nic to neúčtuje. {@see self::refresh()} uloží JEN návrh nastavení; do
 * `payroll_employer_settings` sahá potvrzení účetní ({@see PayrollPostingMapApplyService})
 * a převod jen s jednoznačnými kontacemi nad výchozím nastavením
 * ({@see self::refreshAndApplyUnambiguous()}).
 */
final class PayrollPostingMapProposalService
{
    public function __construct(
        private readonly Connection $db,
        private readonly PayrollPostingMapProposalStore $proposals,
        private readonly PayrollEmployerSettingsRepository $settings,
        private readonly PayrollPostingMapApplyService $apply,
    ) {}

    /**
     * @param ?int $year rok exportu, ze kterého návrh vznikl
     * @param ?string $reference název nebo otisk exportu
     * @param bool $preserveConfirmed potvrzený návrh tohoto zdroje se při opakování nepřepíše
     * @return array<string,mixed>|null uložený návrh, nebo `null`, když tabulka
     *         návrhů v instalaci ještě není (starší DB před migrací 1852)
     */
    public function refresh(
        int $supplierId,
        PayrollLegacyPostingSource $source,
        ?int $year = null,
        ?string $reference = null,
        bool $preserveConfirmed = false,
    ): ?array {
        $rows = $source->postingRows();
        if ($rows === [] || !$this->proposals->available()) {
            return null;
        }

        $current = $this->settings->get($supplierId);
        /** @var array<string,string> $accounts */
        $accounts = is_array($current['accounts'] ?? null) ? $current['accounts'] : [];

        $proposal = PayrollPostingMapProposalBuilder::build(
            $source->sourceKey(),
            $rows,
            $this->activeChartCodes($supplierId),
            $accounts,
        );

        return $this->proposals->store($supplierId, $source->sourceKey(), $proposal, $year, $reference, $preserveConfirmed);
    }

    /**
     * {@see self::refresh()} a k tomu uplatnění jednoznačných kontací nad
     * nedotčeným výchozím nastavením ({@see PayrollPostingMapApplyService::applyUnambiguousOverDefaults()}).
     * Společná cesta všech převodů, které z převzatého zaúčtování staví návrh.
     *
     * Po uplatnění se návrh postaví znovu, aby ukazoval nové nastavení. Nezbývá-li
     * v něm nic k rozhodnutí ({@see PayrollPostingMapProposalBuilder::openDecisions()}),
     * zaznamená se jako potvrzený: potvrzené jsou předkontace, které převzaté
     * zaúčtování jednoznačně dokládá. Rozpracovaný zůstává, dokud účetní musí
     * o něčem rozhodnout. Opakovaný převod nad stejným zdrojem už nic nemění:
     * uplatněné účty nejsou výchozí, takže je pravidlo znovu nevezme.
     *
     * @return array{proposal:array<string,mixed>,applied:list<array{key:string,from:string,to:string}>,open:list<string>,skipped:?string}|null
     */
    public function refreshAndApplyUnambiguous(
        int $supplierId,
        PayrollLegacyPostingSource $source,
        ?int $userId,
        ?int $year = null,
        ?string $reference = null,
        bool $preserveConfirmed = false,
    ): ?array {
        $stored = $this->refresh($supplierId, $source, $year, $reference, $preserveConfirmed);
        if ($stored === null) {
            return null;
        }
        if ($stored['status'] !== PayrollPostingMapProposalStore::STATUS_DRAFT) {
            /** @var array<string,mixed> $confirmed */
            $confirmed = $stored['proposal'];

            return [
                'proposal' => $stored,
                'applied' => [],
                'open' => PayrollPostingMapProposalBuilder::openDecisions($confirmed, $this->liveAccounts($supplierId)),
                'skipped' => null,
            ];
        }

        $result = $this->apply->applyUnambiguousOverDefaults($supplierId, $source->sourceKey());
        if ($result['applied'] !== []) {
            $stored = $this->refresh($supplierId, $source, $year, $reference, $preserveConfirmed) ?? $stored;
        }

        $live = $this->liveAccounts($supplierId);
        /** @var array<string,mixed> $built */
        $built = $stored['proposal'];
        $open = PayrollPostingMapProposalBuilder::openDecisions($built, $live);
        $corroborated = self::corroborated($built, $live);
        if ($open === [] && $result['skipped'] === null && $corroborated !== []) {
            $this->proposals->markConfirmed((int) $stored['id'], $corroborated, $userId);
            $stored = $this->proposals->find($supplierId, $source->sourceKey()) ?? $stored;
        }

        return ['proposal' => $stored, 'applied' => $result['applied'], 'open' => $open, 'skipped' => $result['skipped']];
    }

    /**
     * Věta do protokolu převodu: které kontace převod uplatnil (předkontace, z → na)
     * a kolik jich zůstává na potvrzení účetní.
     *
     * @param array{applied:list<array{key:string,from:string,to:string}>,open:list<string>,skipped:?string} $result
     */
    public static function outcomeText(array $result): string
    {
        $parts = [];
        if ($result['applied'] !== []) {
            $parts[] = 'Jednoznačné kontace, u kterých bylo v nastavení mezd pořád výchozí účet, převod uplatnil sám: '
                . implode(', ', array_map(
                    static fn (array $row): string => "{$row['key']} {$row['from']} → {$row['to']}",
                    $result['applied'],
                )) . '.';
        }
        if ($result['skipped'] !== null) {
            $parts[] = 'Jednoznačné kontace převod neuplatnil (' . rtrim($result['skipped'], '.') . '), potvrďte je v návrhu sami.';
        }
        $open = count($result['open']);
        if ($open > 0) {
            $parts[] = "Sporné nebo vámi změněné kontace ({$open}) zůstávají k potvrzení; nastavení se u nich nemění, dokud je nepotvrdíte.";
        } elseif ($result['applied'] === [] && $result['skipped'] === null) {
            $parts[] = 'Nastavení mezd s návrhem souhlasí, není co potvrzovat.';
        }

        return implode(' ', $parts);
    }

    /** @return array<string,string> */
    private function liveAccounts(int $supplierId): array
    {
        $current = $this->settings->get($supplierId);
        /** @var array<string,string> $accounts */
        $accounts = is_array($current['accounts'] ?? null) ? $current['accounts'] : [];

        return $accounts;
    }

    /**
     * Jednoznačné předkontace, které nastavení shodně s převzatým zaúčtováním má.
     *
     * @param array<string,mixed> $proposal
     * @param array<string,string> $live
     * @return array<string,string>
     */
    private static function corroborated(array $proposal, array $live): array
    {
        $out = [];
        foreach ((array) ($proposal['keys'] ?? []) as $entry) {
            if (is_array($entry) && ($entry['status'] ?? null) === PayrollPostingMapProposalBuilder::STATUS_UNAMBIGUOUS) {
                $key = (string) $entry['key'];
                $out[$key] = (string) ($live[$key] ?? '');
            }
        }

        return $out;
    }

    /**
     * Aktivní účty osnovy firmy.
     *
     * Neaktivní se ZÁMĚRNĚ nepočítají: `PayrollEmployerSettingsValidator` je
     * odmítne stejně jako neexistující, takže by je návrh nabídl jako hotovou
     * volbu, kterou nejde uložit.
     *
     * @return list<string>
     */
    private function activeChartCodes(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT account_code FROM chart_of_accounts WHERE supplier_id = ? AND is_active = 1',
        );
        $stmt->execute([$supplierId]);

        return array_values(array_map(
            static fn (mixed $code): string => (string) $code,
            $stmt->fetchAll(PDO::FETCH_COLUMN),
        ));
    }
}
