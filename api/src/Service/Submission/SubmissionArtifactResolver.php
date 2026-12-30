<?php

declare(strict_types=1);

namespace MyInvoice\Service\Submission;

/**
 * Vydá bajty artefaktu, na který fronta jen ODKAZUJE.
 *
 * Fronta si obsah nekopíruje schválně: kopie by mohla žít vlastním životem
 * a odeslalo by se něco jiného, než co uživatel v aplikaci vidí. Otisk
 * (`artifact_sha256`) uložený při zařazení proti tomu slouží jako kontrola —
 * když se zdroj mezitím změnil, odeslání se zastaví.
 */
interface SubmissionArtifactResolver
{
    /**
     * @return array{
     *   filename:string,mime:string,bytes:string,
     *   companions?:list<array{filename:string,mime:string,bytes:string}>,
     *   authority?:array{
     *     kind:string,environment:string,agenda_code:string,status:string,
     *     channel:string,artifact_kind:string,direction:string
     *   }
     * }|null
     *         null = artefakt už neexistuje
     */
    public function resolve(int $supplierId, string $artifactKind, int $artifactId): ?array;

    /**
     * Tytéž bajty pro zápis toho, co už odešlo, a pro stažení z fronty: BEZ kontroly, zda se podklad
     * ještě smí odeslat. K odeslání používej výhradně {@see resolve()}.
     *
     * @return array{
     *   filename:string,mime:string,bytes:string,
     *   companions?:list<array{filename:string,mime:string,bytes:string}>
     * }|null null = artefakt už neexistuje
     */
    public function resolveForRecord(int $supplierId, string $artifactKind, int $artifactId): ?array;

    /**
     * Krátké zopakování kontroly těsně před síťovým voláním. Zámky končí s návratem, přes síť se nedrží.
     *
     * @param int|null $ownMessageId zpráva fronty, kterou volající sám zabral
     * @throws Channel\SubmissionChannelException podklad se od {@see resolve()} změnil a odejít nesmí
     */
    public function assertStillDispatchable(int $supplierId, string $artifactKind, int $artifactId, ?int $ownMessageId = null): void;
}
