<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Xml\SafeXmlLoader;

/**
 * Poslední známá daň a ztráta pro rozdílový blok dodatečného přiznání (§ 141 DŘ).
 * Daň DPFO je po slevách včetně § 16a, daňový bonus záporně (pokyny DPFDP7 k ř. 78).
 *
 * Základem je poslední doloženě podané přiznání, které v řetězu řádné → opravné → dodatečné č. 1 → č. 2
 * předchází počítanému. Finalizace v aplikaci daň nestanoví. Zaúčtování daně v uzávěrce naopak potřebuje
 * poslední finální výpočet, to řeší {@see TaxReturnRepository::findLastKnownTax()}.
 */
final class LastKnownTaxBaseline
{
    /** Částky podaného přiznání. */
    public const FILED = 'filed';
    /** Podání předchozího přiznání doložené není, částky jsou z posledního předchozího finálního. */
    public const FINAL = 'final';
    /** Podání doložené je, jeho částky nebo pořadí ale určit nejde. Totéž platí pro finální přiznání bez čitelných částek. */
    public const UNKNOWN = 'unknown';
    /** Není podané ani finální přiznání. */
    public const NONE = 'none';

    private const ORDER = ['radne' => 0, 'opravne' => 1, 'dodatecne' => 2];

    private readonly TaxReturnRepository $returns;

    public function __construct(private readonly Connection $db)
    {
        $this->returns = new TaxReturnRepository($db);
    }

    /**
     * @param int $seq pořadí počítaného dodatečného přiznání
     * @return array{source:self::FILED|self::FINAL|self::UNKNOWN|self::NONE,tax:?float,loss:?float,final_differs:bool}
     */
    public function forAdditional(int $supplierId, int $year, string $type, int $seq): array
    {
        $filed = (new IncomeTaxSubmissionGate($this->db))->filed($supplierId, $year, $type);
        $before = [];
        foreach ($filed as $row) {
            // Dodatečné neznámého pořadí může být předchozí, totéž i pozdější. U č. 1 dohad potřeba není, jiné
            // dodatečné je tatáž č. 1, nebo pozdější (stejně {@see IncomeTaxSubmissionGate}).
            if ($row['variant'] === null || ($row['variant'] === 'dodatecne' && $row['variant_seq'] === null && $seq > 1)) {
                return self::result(self::UNKNOWN);
            }
            if ($row['variant'] !== 'dodatecne' || ($row['variant_seq'] !== null && $row['variant_seq'] < $seq)) {
                $before[] = $row;
            }
        }
        $final = $this->returns->findLastFinalizedBefore($supplierId, $year, $type, $seq);
        $finalAmounts = $final === null ? null : self::fromSnapshot((array) $final['computed'], $type);
        if ($before === []) {
            return match (true) {
                $finalAmounts !== null => self::result(self::FINAL, $finalAmounts['tax'], $finalAmounts['loss']),
                $final !== null => self::result(self::UNKNOWN),
                default => self::result(self::NONE),
            };
        }

        $last = max(array_map(self::position(...), $before));
        $amounts = $this->lastAmounts($supplierId, $year, $type, array_values(array_filter($before, static fn (array $row): bool => self::position($row) === $last)));
        if ($amounts === null) {
            return self::result(self::UNKNOWN);
        }
        // Finální přiznání dřívější než podané už nahradilo podání, jeho částky nic neznamenají.
        $differs = $final !== null && self::position($final) >= $last && $finalAmounts !== $amounts;

        return self::result(self::FILED, $amounts['tax'], $amounts['loss'], $differs);
    }

    /**
     * Částky posledního podání téže varianty a pořadí. Stejnou variantu lze podat víckrát (nové opravné nahrazuje předchozí), pak
     * rozhoduje čas podání. Chybí-li a částky se liší, pořadí se neodhaduje.
     *
     * @param non-empty-list<array{id:int,sha:string,variant:string,variant_seq:?int,submitted_at:?string}> $filed
     * @return array{tax:float,loss:float}|null
     */
    private function lastAmounts(int $supplierId, int $year, string $type, array $filed): ?array
    {
        $times = array_column($filed, 'submitted_at');
        if (!in_array(null, $times, true)) {
            $filed = array_values(array_filter($filed, static fn (array $row): bool => $row['submitted_at'] === max($times)));
        }
        $found = null;
        foreach ($filed as $row) {
            $amounts = $this->amounts($supplierId, $year, $type, $row);
            if ($amounts === null || ($found !== null && $found !== $amounts)) {
                return null;
            }
            $found = $amounts;
        }
        return $found;
    }

    /** Místo v řetězu řádné → opravné → dodatečné č. 1 → č. 2. @return array{int,int} */
    private static function position(array $row): array
    {
        return [self::ORDER[$row['variant']], $row['variant'] === 'dodatecne' ? (int) $row['variant_seq'] : 1];
    }

    /** @return array{tax:float,loss:float}|null */
    private function amounts(int $supplierId, int $year, string $type, array $filed): ?array
    {
        $snapshot = $this->returns->snapshotForXml($supplierId, $year, $type, $filed['sha']);
        return ($snapshot === null ? null : self::fromSnapshot($snapshot, $type))
            ?? self::fromXml($this->filedXml($supplierId, $filed['id']), $type);
    }

    /** @return array{tax:float,loss:float}|null */
    private static function fromSnapshot(array $snapshot, string $type): ?array
    {
        $tax = TaxReturnRepository::snapshotTax($snapshot, $type);
        $loss = TaxReturnRepository::snapshotLoss($snapshot, $type);
        return $tax === null || $loss === null ? null : ['tax' => $tax, 'loss' => $loss];
    }

    /** @return array{tax:float,loss:float}|null */
    private static function fromXml(string $xml, string $type): ?array
    {
        if ($type === 'po') {
            try {
                $form = (new DppoEpoXmlParser())->parse($xml);
            } catch (TaxReturnException) {
                return null;
            }
            $lines = $form['lines'];
            $base = $form['extra']['kc_ii_220']['value'] ?? (isset($lines[200]) ? DppoXmlBuilder::line220($lines) : null);
            if ($base === null) {
                return null;
            }
            // Při ztrátě se nulový ř. 340 nevyplňuje. Se samostatným základem (ř. 331 až 335) by nula byla dohad.
            $tax = $lines[340] ?? ($base < 0 && array_intersect_key($lines, array_flip(range(331, 335))) === [] ? 0.0 : null);
            return $tax === null ? null : ['tax' => round((float) $tax, 2), 'loss' => round(max(0.0, -$base), 2)];
        }
        $dom = SafeXmlLoader::tryLoad($xml);
        $number = static function (string $element, string $attribute) use ($dom): ?float {
            $node = $dom?->getElementsByTagName($element)->item(0);
            $value = $node instanceof \DOMElement ? trim($node->getAttribute($attribute)) : '';
            return is_numeric($value) ? (float) $value : null;
        };
        // Ř. 77 = ř. 75 − ř. 76, záporný výsledek je bonus z ř. 77a. Nulový bonus se do XML nepíše.
        $total = $number('VetaD', 'kc_dan_celk');
        if ($total === null) {
            return null;
        }
        // Ř. 61 bez ztráty může chybět, pak rozhoduje znaménko ř. 41.
        $loss = $number('VetaD', 'kc_dztrata') ?? -($number('VetaO', 'kc_uhrn') ?? 0.0);
        return ['tax' => round($total - ($number('VetaD', 'kc_danbonus') ?? 0.0), 2), 'loss' => round(max(0.0, $loss), 2)];
    }

    private function filedXml(int $supplierId, int $submissionId): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT xml_content FROM tax_submissions WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $submissionId]);
        return (string) $stmt->fetchColumn();
    }

    /** @return array{source:string,tax:?float,loss:?float,final_differs:bool} */
    private static function result(string $source, ?float $tax = null, ?float $loss = null, bool $differs = false): array
    {
        return ['source' => $source, 'tax' => $tax, 'loss' => $loss, 'final_differs' => $differs];
    }
}
