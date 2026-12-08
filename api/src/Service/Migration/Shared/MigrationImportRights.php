<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Shared;

use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Oprávnění, která převod z cizího programu potřebuje ve firmě, do které zapisuje.
 * Jediný seznam pro průvodce jedné firmy (POHODA, Premier, ABRA, Money S3), dávku
 * více firem při spuštění i její worker před zápisem do každé firmy.
 */
final class MigrationImportRights
{
    /** Spustit převod (route převodů). */
    public const IMPORT = 'utilities.import';

    /** Práva, která ostrý převod navíc potřebuje: zapisuje účetní deník a přepíná režim účetnictví a automatiku. */
    public const LIVE = ['accounting.journal.write', 'settings.company.write'];

    /** Ostrý převod s uzavřením historických roků. */
    public const CLOSE_HISTORY = 'accounting.periods.close';

    /** Zkouška nanečisto čte účetnictví cílové firmy a její protokol ho ukazuje. */
    public const DRY_RUN_READ = 'accounting';

    /**
     * Práva ostrého převodu navíc k {@see self::IMPORT} (úroveň zápisu).
     *
     * @return list<string>
     */
    public static function live(bool $closeHistory = false): array
    {
        return $closeHistory ? [...self::LIVE, self::CLOSE_HISTORY] : self::LIVE;
    }

    /**
     * Všechna práva převodu v cílové firmě s požadovanou úrovní.
     *
     * @return array<string,AccessLevel>
     */
    public static function inTarget(bool $dryRun, bool $closeHistory): array
    {
        if ($dryRun) {
            return [self::IMPORT => AccessLevel::WRITE, self::DRY_RUN_READ => AccessLevel::READ];
        }
        $out = [self::IMPORT => AccessLevel::WRITE];
        foreach (self::live($closeHistory) as $permission) {
            $out[$permission] = AccessLevel::WRITE;
        }
        return $out;
    }

    /**
     * Práva z `$required`, která požadavek (přepnutý do cílové firmy) nemá.
     *
     * @param array<string,AccessLevel> $required
     * @return list<string>
     */
    public static function missing(Request $request, array $required): array
    {
        $out = [];
        foreach ($required as $permission => $level) {
            if (!RequestAuthorization::allows($request, $permission, $level)) {
                $out[] = $permission;
            }
        }
        return $out;
    }
}
