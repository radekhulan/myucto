<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationPageHasher;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;

/**
 * Řádky potvrzené revize ve tvaru strážce volby daru ({@see NonprofitGiftElectionGuard::rowsOf()}) pro nabídku
 * přijetí. Ověřené čtení stránek výsledku (kanonický otisk každé stránky) stojí stovky ms na revizi a nabídka ho
 * jinak opakuje u každé stránky a každé revize historie.
 *
 * Klíč nese firmu, id revize, id a kořenový otisk manifestu výsledku z vazby revize (graph receipt v DB), verzi
 * schématu stránek a otisk kódu převodu řádků: jiná nebo přepsaná revize má jiný klíč a starou hodnotu nepřečte.
 * Odvolaná revize se nečte vůbec (nabídka bere revize z potvrzené historie v DB). Položka je neměnná, proto bez TTL;
 * velikost hlídá strop položky a počtu položek na firmu.
 *
 * Jen pro nabídku: potvrzení a odvolání čtou historii dál přímo z databáze s ověřením každé stránky. Mezipaměť
 * v úložišti by tam nahradila ověření proti DB důvěrou v soubor, a to u kontroly, která rozhoduje o zápisu.
 * Nabídka je jen výběr; co z ní uživatel zvolí, potvrzení znovu ověří.
 */
final class J6HistoryProjectionCache
{
    /** Strop jedné položky (serializované řádky). Větší projekce se neukládá a čte se vždy z DB. */
    public const int MAX_ENTRY_BYTES = 8_388_608;
    /** Strop položek na firmu; při překročení se mažou nejstarší. */
    public const int MAX_ENTRIES = 64;

    private ?string $codeHash = null;

    public function __construct(private readonly ?string $directory = null) {}

    /**
     * @param array{manifest_id:int, root_hash:string} $identity manifest výsledku z vazby revize
     * @param callable():iterable<array<string,mixed>> $produce ověřené čtení z DB
     * @return list<array<string,mixed>>
     */
    public function rows(int $supplierId, int $revisionId, array $identity, callable $produce): array
    {
        $file = $this->file($supplierId, $revisionId, $identity);
        $cached = $this->read($file);
        if ($cached !== null) return $cached;
        $rows = [];
        foreach ($produce() as $row) $rows[] = $row;
        $this->write($file, $rows);
        return $rows;
    }

    /** Adresář položek firmy (úklid firmy, testy). */
    public function supplierDirectory(int $supplierId): string
    {
        return ($this->directory ?? RuntimePaths::storage('cache' . DIRECTORY_SEPARATOR . 'j6-history')) . DIRECTORY_SEPARATOR . 'sup-' . $supplierId;
    }

    private function file(int $supplierId, int $revisionId, array $identity): string
    {
        if ($supplierId <= 0 || $revisionId <= 0 || ($identity['manifest_id'] ?? 0) <= 0
            || preg_match('/^[a-f0-9]{64}$/D', (string) ($identity['root_hash'] ?? '')) !== 1) {
            throw new \InvalidArgumentException('J6 history projection identity is invalid.');
        }
        // Otisk kódu převodu řádků (strážce a projekce): nové vydání s jiným převodem starou položku nečte.
        if ($this->codeHash === null) {
            $dependencies = self::codeIdentity();
            $code = '';
            foreach ($dependencies['classes'] as $class) $code .= (string) @file_get_contents((string) (new \ReflectionClass($class))->getFileName());
            $this->codeHash = hash('sha256', $code . NonprofitTaxRules::canonicalJson($dependencies['constants']));
        }
        $key = hash('sha256', NonprofitTaxRules::canonicalJson(['supplier_id' => $supplierId, 'revision_id' => $revisionId,
            'manifest_id' => (int) $identity['manifest_id'], 'root_hash' => $identity['root_hash'],
            'schema' => J6CalculationPageHasher::SCHEMA, 'code' => $this->codeHash]));
        return $this->supplierDirectory($supplierId) . DIRECTORY_SEPARATOR . 'rev-' . $revisionId . '-' . $key . '.json';
    }

    /**
     * Na čem závisí převod řádků historie ({@see NonprofitGiftElectionGuard::rowsOf()}, electionRow a čtení stránek
     * výsledku J6FundingProjection): soubory tříd a hodnoty cizích konstant, které převod čte. Převod čte uložené
     * řádky výsledku a pravidla výpočtu (NonprofitTaxRules) znovu nevolá; uložené rozhodnutí čte bez prázdných polí
     * (NonprofitTaxDecisionFields::normalize), proto je její třída součástí otisku. Úplnost hlídá
     * J6HistoryProjectionCacheTest (cizí třídy volané v kódu převodu).
     *
     * @return array{classes: list<class-string>, constants: array<string,mixed>}
     */
    public static function codeIdentity(): array
    {
        return ['classes' => [NonprofitGiftElectionGuard::class, J6FundingProjection::class, NonprofitTaxDecisionFields::class],
            'constants' => [NonprofitTaxSnapshotBatchReader::class . '::FUND_RELEASE_ACCOUNT' => NonprofitTaxSnapshotBatchReader::FUND_RELEASE_ACCOUNT]];
    }

    /** @return ?list<array<string,mixed>> */
    private function read(string $file): ?array
    {
        $bytes = @file_get_contents($file);
        if (!is_string($bytes) || $bytes === '') return null;
        try {
            $rows = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($rows) && array_is_list($rows) ? $rows : null;
    }

    private function write(string $file, array $rows): void
    {
        try {
            $json = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException) {
            return;
        }
        if (strlen($json) > self::MAX_ENTRY_BYTES) return;
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) return;
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($temporary, $json, LOCK_EX) !== strlen($json) || !@rename($temporary, $file)) {
            @unlink($temporary);
            return;
        }
        $entries = glob($directory . DIRECTORY_SEPARATOR . 'rev-*.json') ?: [];
        if (count($entries) <= self::MAX_ENTRIES) return;
        usort($entries, static fn (string $a, string $b): int => (@filemtime($a) ?: 0) <=> (@filemtime($b) ?: 0));
        foreach (array_slice($entries, 0, count($entries) - self::MAX_ENTRIES) as $old) @unlink($old);
    }
}
