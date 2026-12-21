<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockAccountingMethod;
use MyInvoice\Service\Stock\StockAccountingTaxSettings;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Vat\FiledVatPeriodLookup;
use PDO;

final class StockTaxGuard
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly AccountingSupplierSettingsRepository $settings,
        private readonly PostingService $posting,
        private readonly FiledVatPeriodLookup $filedVat,
        private readonly TaxSubmissionRepository $submissions,
    ) {}

    public function transaction(int $supplierId, callable $work): mixed
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT stock_tax_change');
        }
        try {
            $this->periods->fiscalCalendarSnapshot($supplierId, true);
            $lock = $pdo->prepare('SELECT id FROM supplier WHERE id = ? FOR UPDATE');
            $lock->execute([$supplierId]);
            $lock->fetchColumn();
            $this->assertFeature($supplierId);
            $result = $work();
            if ($own) $pdo->commit();
            else $pdo->exec('RELEASE SAVEPOINT stock_tax_change');
            return $result;
        } catch (\Throwable $error) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $error) && $pdo->inTransaction()) {
                if ($own) $pdo->rollBack();
                else {
                    $pdo->exec('ROLLBACK TO SAVEPOINT stock_tax_change');
                    $pdo->exec('RELEASE SAVEPOINT stock_tax_change');
                }
            }
            throw $error;
        }
    }

    public function assertFeature(int $supplierId, ?string $date = null): void
    {
        $pdo = $this->db->pdo();
        $enabled = $date === null ? StockAccountingTaxSettings::hasAccess($pdo, $supplierId)
            : StockAccountingTaxSettings::enabledForDate($pdo, $supplierId, $date);
        if (!$enabled) {
            throw new StockException('stock_tax_unavailable', 'Daňové posouzení zásob musí být povolené v nastavení firmy.', 403);
        }
    }

    public function period(int $supplierId, string $date, bool $write = true): array
    {
        $pdo = $this->db->pdo();
        if (!StockAccountingMethod::isA($pdo, $supplierId, $date, $write)) {
            throw new StockException('stock_tax_method_required', 'K tomuto datu musí firma používat způsob A podle vyhlášky 500/2002 Sb.', 409);
        }
        $period = $write ? $this->periods->findForDateForUpdate($supplierId, $date) : $this->periods->findForDate($supplierId, $date);
        if ($period === null || ($write && ($period['status'] !== 'open' || $period['approved_at'] !== null
            || ($this->settings->getLockedUntil($supplierId, true) ?? '') >= $date
            || $this->posting->incomeTaxFiledForYear($supplierId, (int) $period['fiscal_year'])))) {
            throw new StockException('stock_tax_period_locked', 'Datum musí spadat do otevřeného nezamčeného období bez podaného přiznání k dani z příjmů.', 409);
        }
        return $period;
    }

    public function isVatFiled(int $supplierId, string $date, bool $currentRead = false): bool
    {
        return $this->filedVat->describe($supplierId, $date, includeOss: false, currentRead: $currentRead) !== null;
    }

    public function hasFiledVatReturn(int $supplierId, string $date, bool $currentRead = false): bool
    {
        $year = (int) substr($date, 0, 4);
        $month = (int) substr($date, 5, 2);
        $variants = ['B','O','D','E'];
        return $this->submissions->findLatestForPeriod($supplierId, 'dphdp3', $year, $month, null, $variants, $currentRead) !== null
            || $this->submissions->findLatestForPeriod($supplierId, 'dphdp3', $year, null, (int) ceil($month / 3), $variants, $currentRead) !== null;
    }

    public function assertVatOpen(int $supplierId, string $date): void
    {
        if ($this->isVatFiled($supplierId, $date, true)) {
            throw new StockException('stock_tax_vat_period_filed', 'Za toto období už bylo podáno přiznání k DPH nebo kontrolní hlášení. Korekci řešte ve spolupráci s účetní v dodatečném podání.', 409);
        }
    }

    public static function date(mixed $value): string
    {
        if (!is_string($value) || $value < '1900-01-01' || !IsoDate::isValid($value)) self::invalid();
        return $value;
    }

    public static function id(mixed $value): int
    {
        if (!is_int($value) || $value < 1) self::invalid();
        return $value;
    }

    public static function text(mixed $value, int $max = 255): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $max) self::invalid();
        return trim($value);
    }

    public static function decimal(mixed $value, int $precision): string
    {
        if (!is_string($value) || preg_match('/^\d{1,11}(?:\.\d{1,' . $precision . '})?$/D', $value) !== 1) self::invalid();
        return $value;
    }

    public static function invalid(): never
    {
        throw new StockException('stock_tax_invalid', 'Zkontrolujte zadané částky, data a povinné doklady.');
    }

    public static function compensationInUse(Connection $db, int $supplierId, int $entryId): bool
    {
        foreach (['stock_tax_assessments' => 'active_compensation_id', 'stock_tax_recoveries' => 'active_journal_entry_id', 'stock_tax_vat_reviews' => 'journal_entry_id', 'stock_tax_norm_reclassifications' => 'journal_entry_id'] as $table => $column) {
            if (!$db->hasTable($table)) continue;
            $stmt = $db->pdo()->prepare("SELECT id FROM $table WHERE supplier_id=? AND $column=? LOCK IN SHARE MODE");
            $stmt->execute([$supplierId, $entryId]);
            if ($stmt->fetchColumn() !== false) return true;
        }
        return false;
    }

    public static function assertStockSourceMutable(PDO $pdo, int $supplierId, int $documentId): void
    {
        $q = $pdo->prepare('SELECT id FROM stock_tax_assessments WHERE supplier_id = ? AND active_document_id = ? LOCK IN SHARE MODE');
        $q->execute([$supplierId, $documentId]);
        if ($q->fetchColumn() !== false) {
            throw new StockException('stock_tax_assessment_active', 'Před opravou pohybu zrušte jeho schválené daňové posouzení.', 409);
        }
    }
}
