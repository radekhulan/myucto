<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use MyInvoice\Repository\PurchaseInvoiceSubmissionRepository;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Service\Import\DocumentAddresseeResolver;

/**
 * Rozdělování dokladů ze sdíleného disku do firem podle odběratele.
 *
 * Stejné pravidlo jako u e-mailové schránky ({@see \MyInvoice\Service\Bank\EmailNotice\EmailPdfInvoiceIngestor}):
 * cílem jsou firmy, do kterých smí uživatel, který rozdělování zapnul, zapisovat
 * příchozí doklady. Oprávnění se čtou při každém stažení, odebraný přístup tak
 * rozdělování do firmy hned zastaví. Firmu určí IČO/DIČ odběratele z ISDOC nebo
 * textu PDF bez AI; co nejde přiřadit jednoznačně, zůstane ve firmě disku.
 */
final class CloudInboxDistribution
{
    public function __construct(
        private readonly CrossSupplierAuthorization $crossSupplier,
        private readonly DocumentAddresseeResolver $addressees,
        private readonly PurchaseInvoiceSubmissionRepository $submissions,
    ) {}

    /**
     * Firmy, mezi které stažení rozděluje; firma disku je první. NULL = nerozděluje
     * (vypnuto, nebo uživatel už nemá přístup k jiné firmě).
     *
     * @return list<int>|null
     */
    public function scope(int $sourceSupplierId, ?int $userId): ?array
    {
        if ($userId === null || $userId < 1) {
            return null;
        }
        $others = array_values(array_filter(
            array_unique(array_map('intval', $this->crossSupplier->suppliersAllowingForUser($userId, ['documents.inbox']))),
            static fn (int $id): bool => $id > 0 && $id !== $sourceSupplierId,
        ));
        if ($others === []) {
            return null;
        }
        sort($others);
        return [$sourceSupplierId, ...$others];
    }

    /**
     * @param list<int> $scope
     * @return array{supplier_id:?int,matched_by:?string,buyer_ic:?string,buyer_dic:?string,ambiguous:bool}
     */
    public function addressee(string $bytes, string $extension, array $scope): array
    {
        try {
            return $this->addressees->resolve($bytes, $extension !== '' ? $extension : null, $scope);
        } catch (\Throwable) {
            return ['supplier_id' => null, 'matched_by' => null, 'buyer_ic' => null, 'buyer_dic' => null, 'ambiguous' => false];
        }
    }

    /**
     * Odběratel ze strojových dat zůstane u podání: nepřiřazený doklad pak fronta
     * nabídne k přesunu, aniž by se soubor četl znovu.
     *
     * @param array{buyer_ic:?string,buyer_dic:?string} $addressee
     */
    public function rememberBuyer(int $submissionId, int $supplierId, array $addressee): void
    {
        if ($addressee['buyer_ic'] !== null || $addressee['buyer_dic'] !== null) {
            $this->submissions->recordDetectedBuyer($submissionId, $supplierId, $addressee['buyer_ic'], $addressee['buyer_dic']);
        }
    }
}
