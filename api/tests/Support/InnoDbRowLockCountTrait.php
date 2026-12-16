<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

trait InnoDbRowLockCountTrait
{
    private function rowsLocked(): int
    {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $marker = bin2hex(random_bytes(12));
            $row = $this->pdo->query(
                "SELECT trx_rows_locked, trx_query, '{$marker}' AS probe
                   FROM information_schema.INNODB_TRX
                  WHERE trx_mysql_thread_id = CONNECTION_ID()",
            )->fetch(\PDO::FETCH_ASSOC);
            if ($row !== false && str_contains((string) $row['trx_query'], $marker)) {
                return (int) $row['trx_rows_locked'];
            }
            usleep(random_int(120_000, 240_000));
        } while (hrtime(true) < $deadline);

        self::fail('INNODB_TRX nevrátil aktuální počet zámků testovací transakce.');
    }
}
