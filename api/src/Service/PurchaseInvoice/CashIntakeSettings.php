<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\CashRegisterRepository;
use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\ActivityLogger;

final class CashIntakeSettings
{
    private const DEFAULTS = [
        'mode' => 'invoice', 'cash_register_id' => null, 'settle_invoices' => false,
        'suggest_accounts' => true, 'suggest_dimensions' => true, 'auto_issue' => false,
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly CashRegisterRepository $registers,
        private readonly ActivityLogger $logger,
    ) {}

    public function get(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM purchase_cash_intake_settings WHERE supplier_id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $settings = self::DEFAULTS;
        if ($row) {
            foreach ($settings as $key => $default) {
                $settings[$key] = is_bool($default) ? (bool) $row[$key] : $row[$key];
            }
            $settings['cash_register_id'] = $row['cash_register_id'] === null ? null : (int) $row['cash_register_id'];
        }
        return $settings;
    }

    public function validateRegister(int $supplierId, mixed $registerId): void
    {
        $register = is_int($registerId) && $registerId > 0 ? $this->registers->find($supplierId, $registerId) : null;
        if (!$register || !$register['is_active'] || $register['currency_code'] !== 'CZK') {
            throw new CashException('intake_register', 'Vyberte aktivní korunovou pokladnu této firmy.');
        }
    }

    public function save(int $supplierId, int $userId, array $settings): array
    {
        if (array_diff_key($settings, self::DEFAULTS) || array_diff_key(self::DEFAULTS, $settings)
            || !in_array($settings['mode'], ['invoice', 'receipt', 'auto'], true)) {
            throw new CashException('intake_settings', 'Zkontrolujte nastavení zpracování dokladů.');
        }
        foreach (self::DEFAULTS as $key => $default) {
            if (is_bool($default) && !is_bool($settings[$key])) {
                throw new CashException('intake_settings', 'Neplatná hodnota přepínače.');
            }
        }
        if ($settings['auto_issue'] || $settings['cash_register_id'] !== null) {
            $this->validateRegister($supplierId, $settings['cash_register_id']);
        }
        if ($settings['auto_issue'] && $settings['mode'] !== 'auto') {
            throw new CashException('intake_settings', 'Pro automatické vystavení zvolte automatické rozlišení dokladů.');
        }
        $this->db->pdo()->prepare('INSERT INTO purchase_cash_intake_settings
            (supplier_id,mode,cash_register_id,settle_invoices,suggest_accounts,suggest_dimensions,auto_issue)
            VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE mode=VALUES(mode),cash_register_id=VALUES(cash_register_id),
            settle_invoices=VALUES(settle_invoices),suggest_accounts=VALUES(suggest_accounts),
            suggest_dimensions=VALUES(suggest_dimensions),auto_issue=VALUES(auto_issue)')
            ->execute([$supplierId, $settings['mode'], $settings['cash_register_id'], (int) $settings['settle_invoices'],
                (int) $settings['suggest_accounts'], (int) $settings['suggest_dimensions'], (int) $settings['auto_issue']]);
        $this->logger->log('cash.intake_settings', $userId, 'supplier', $supplierId, $settings, supplierId: $supplierId);
        return $settings;
    }
}
