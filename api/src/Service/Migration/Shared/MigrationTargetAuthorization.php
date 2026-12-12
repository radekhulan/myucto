<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Shared;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\UserSupplierRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Security\PermissionCatalog;
use MyInvoice\Security\PermissionResolver;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Security\UserRoleProfile;
use MyInvoice\Service\Tenant\MyeetCompanyAccess;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Do kterých firem smí dávka převodu zapisovat. Členství ve firmě samo nestačí:
 * rozhoduje efektivní role uživatele v cílové firmě (i přepsaná pro tu firmu) přes
 * {@see CrossSupplierAuthorization} a práva převodu z {@see MigrationImportRights}.
 *
 * Při spuštění dávky se firmy jen vyberou; worker ověří každou firmu znovu těsně před
 * prvním zápisem ({@see self::verify()}), takže odebrání role nebo členství během dávky
 * zastaví zápis do dalších firem.
 */
final class MigrationTargetAuthorization
{
    /** Do existující firmy chybí přístup nebo práva převodu. */
    public const TARGET_FORBIDDEN = 'target_forbidden';
    /** Novou firmu uživatel založit nesmí. */
    public const CREATE_FORBIDDEN = 'create_forbidden';

    public function __construct(
        private readonly CrossSupplierAuthorization $crossSupplier,
        private readonly Connection $db,
        private readonly UserSupplierRepository $memberships,
        private readonly PermissionCatalog $catalog,
        private readonly Config $config,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * Firmy, do kterých smí převod podle aktuální role uživatele zapisovat.
     *
     * @return list<int>
     */
    public function allowedTargets(Request $request, bool $dryRun, bool $closeHistory): array
    {
        $required = MigrationImportRights::inTarget($dryRun, $closeHistory);
        $write = array_keys(array_filter($required, static fn (AccessLevel $l): bool => $l === AccessLevel::WRITE));
        $read = array_keys(array_filter($required, static fn (AccessLevel $l): bool => $l === AccessLevel::READ));
        $ids = $this->crossSupplier->suppliersAllowing($request, $write, AccessLevel::WRITE);
        if ($read === []) {
            return $ids;
        }
        return array_values(array_filter($ids, fn (int $id): bool => $this->crossSupplier->allowsIn($request, $id, $read, AccessLevel::READ)));
    }

    /**
     * Firmy, které uživatel vidí (členství, vazba na doménu či token), bez ohledu na práva.
     * Jen pro popis v UI („firma existuje, chybí vám práva"), ne pro rozhodnutí o zápisu.
     *
     * @return list<int>
     */
    public function visibleTargets(Request $request): array
    {
        return $this->crossSupplier->suppliersAllowing($request, [], AccessLevel::READ);
    }

    /**
     * Ověření workeru před prvním zápisem do firmy: aktivní uživatel, členství a efektivní
     * role čtené znovu z databáze. U nové firmy smí uživatel v kanceláři spouštět převody
     * a zakládat firmy.
     *
     * @return array{code:string,rights:list<string>}|null null = smí
     */
    public function verify(int $userId, int $officeId, ?int $targetId, bool $dryRun, bool $closeHistory): ?array
    {
        $fresh = $this->fresh();
        if ($targetId === null) {
            $office = $fresh->backgroundRequestFor($userId, $officeId);
            if ($office === null
                || !RequestAuthorization::canCreateSupplier($office)
                || !RequestAuthorization::allows($office, MigrationImportRights::IMPORT, AccessLevel::WRITE)) {
                return ['code' => self::CREATE_FORBIDDEN, 'rights' => []];
            }
            return null;
        }
        $required = MigrationImportRights::inTarget($dryRun, $closeHistory);
        $scoped = $fresh->backgroundRequestFor($userId, $targetId);
        if ($scoped === null || RequestAuthorization::isClientType($scoped) || MigrationImportRights::missing($scoped, $required) !== []) {
            return ['code' => self::TARGET_FORBIDDEN, 'rights' => array_keys($required)];
        }
        return null;
    }

    /**
     * Vlastní instance resolverů bez cache. Sdílené instance v kontejneru drží memo role
     * a členství po celý proces (a {@see \MyInvoice\Infrastructure\Cache\EntityCache} obsah
     * načtený jednou za proces); worker dávky ale běží déle než jeden požadavek a musí
     * vidět i změnu role provedenou jiným procesem po spuštění dávky.
     */
    private function fresh(): CrossSupplierAuthorization
    {
        $access = new SupplierAccessResolver($this->db, $this->memberships,
            myeet: new MyeetCompanyAccess($this->db, $this->config, $this->clock));
        return new CrossSupplierAuthorization(
            $this->db,
            $this->memberships,
            $access,
            new PermissionResolver($this->db, $access, $this->catalog),
            new UserRoleProfile($this->db),
        );
    }
}
