<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Xml\SafeXmlLoader;

/**
 * Poslední známá daň a ztráta pro rozdílový blok dodatečného přiznání (§ 141 DŘ).
 *
 * Základem je poslední doloženě podané přiznání, které v řetězu řádné → opravné → dodatečné č. 1 → č. 2
 * předchází počítanému. Finalizace v aplikaci daň nestanoví. Zaúčtování daně v uzávěrce naopak potřebuje
 * poslední finální výpočet, to řeší {@see TaxReturnRepository::findLastKnownTax()}.
 */
final class LastKnownTaxBaseline
{
    /** Částky podaného přiznání. */
    public const FILED = 'filed';
    /** Žádné podání doložené není, částky jsou z posledního finálního přiznání. */
    public const FINAL = 'final';
    /** Podání doložené je, jeho částky nebo pořadí ale určit nejde. */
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
            // Dodatečné neznámého pořadí může být předchozí, totéž i pozdější.
            if ($row['variant'] === null || ($row['variant'] === 'dodatecne' && $row['variant_seq'] === null)) {
                return self::result(self::UNKNOWN);
            }
            if ($row['variant'] !== 'dodatecne' || $row['variant_seq'] < $seq) {
                $before[] = $row;
            }
        }
        if ($before === []) {
            if ($filed !== []) {
                return self::result(self::UNKNOWN);
            }
            $tax = $this->returns->findLastKnownTax($supplierId, $year, $type, false);
            return $tax === null ? self::result(self::NONE)
                : self::result(self::FINAL, $tax, $type === 'po' ? $this->returns->findLastKnownLoss($supplierId, $year) : null);
        }

        $amounts = $this->lastAmounts($supplierId, $year, $type, $before);
        if ($amounts === null) {
            return self::result(self::UNKNOWN);
        }
        $final = $this->returns->findLastFinalized($supplierId, $year, $type);
        $differs = $final !== null && ($final['variant'] !== 'dodatecne' || $final['variant_seq'] < $seq)
            && self::fromSnapshot((array) $final['computed'], $type) !== $amounts;

        return self::result(self::FILED, $amounts['tax'], $amounts['loss'], $differs);
    }

    /**
     * Částky posledního podání. Stejnou variantu lze podat víckrát (nové opravné nahrazuje předchozí), pak
     * rozhoduje čas podání. Chybí-li a částky se liší, pořadí se neodhaduje.
     *
     * @param non-empty-list<array{id:int,sha:string,variant:string,variant_seq:?int,submitted_at:?string}> $filed
     * @return array{tax:float,loss:?float}|null
     */
    private function lastAmounts(int $supplierId, int $year, string $type, array $filed): ?array
    {
        $position = static fn (array $row): array => [self::ORDER[$row['variant']], $row['variant'] === 'dodatecne' ? $row['variant_seq'] : 1];
        $last = max(array_map($position, $filed));
        $filed = array_values(array_filter($filed, static fn (array $row): bool => $position($row) === $last));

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

    /** @return array{tax:float,loss:?float}|null */
    private function amounts(int $supplierId, int $year, string $type, array $filed): ?array
    {
        $snapshot = $this->returns->snapshotForXml($supplierId, $year, $type, $filed['sha']);
        return ($snapshot === null ? null : self::fromSnapshot($snapshot, $type))
            ?? self::fromXml($this->filedXml($supplierId, $filed['id']), $type);
    }

    /** @return array{tax:float,loss:?float}|null */
    private static function fromSnapshot(array $snapshot, string $type): ?array
    {
        $tax = TaxReturnRepository::snapshotTax($snapshot, $type);
        $loss = $type === 'po' ? TaxReturnRepository::snapshotLoss($snapshot) : null;
        return $tax === null || ($type === 'po' && $loss === null) ? null : ['tax' => $tax, 'loss' => $loss];
    }

    /** @return array{tax:float,loss:?float}|null */
    private static function fromXml(string $xml, string $type): ?array
    {
        if ($type === 'po') {
            try {
                $lines = (new DppoEpoXmlParser())->parse($xml)['lines'];
            } catch (TaxReturnException) {
                return null;
            }
            if (!isset($lines[200]) && !isset($lines[220])) {
                return null;
            }
            $base = DppoXmlBuilder::line220($lines);
            // Při ztrátě se ř. 340 nevyplňuje, má-li být nulový.
            $tax = $lines[340] ?? ($base < 0 ? 0.0 : null);
            return $tax === null ? null : ['tax' => round((float) $tax, 2), 'loss' => round(max(0.0, -$base), 2)];
        }
        $header = SafeXmlLoader::tryLoad($xml)?->getElementsByTagName('VetaD')->item(0);
        $tax = $header instanceof \DOMElement ? trim($header->getAttribute('kc_dan_celk')) : '';
        return is_numeric($tax) ? ['tax' => round((float) $tax, 2), 'loss' => null] : null;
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
