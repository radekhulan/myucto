<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentConfirmationService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftQueryService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentPreviewService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use Psr\Container\ContainerInterface;

/**
 * Potvrzení J6 stránkovanou cestou pro testy, které posuzují období s přijetím na fond nebo čerpáním
 * modulu fondů (původní posouzení s řádky v JSON je odmítá). Rozhodnutí vrací `$decide` pro každý
 * zdrojový řádek konceptu; nahrazuje se poslední potvrzené posouzení období (původní i stránkované).
 */
trait PagedJ6AssessmentTrait
{
    /**
     * @param array<string,mixed> $profile hlavička postavení (`kind`, `evidence`, u ruční metody `entity_kind`)
     * @param array<string,array<string,mixed>> $activities druh činnosti => doložení
     * @param callable(array<string,mixed>):array<string,mixed> $decide rozhodnutí pro zdrojový řádek
     * @param list<array{source_id:string,cost_id:string,amount_cents:int,evidence:string}> $funding
     * @param list<array{anchor:string,members:list<string>,evidence:string}> $costPools
     * @param list<array{anchor:string,members:list<string>,evidence:string}> $sourcePools fondy zdrojů, i z dřívějších let
     */
    private function confirmPagedJ6(ContainerInterface $container, int $supplier, int $period, int $actor, array $profile, ?array $method,
        array $activities, callable $decide, string $key, array $funding = [], array $costPools = [], array $sourcePools = []): int
    {
        $drafts = $container->get(J6AssessmentDraftService::class);
        $draft = $drafts->openCurrent($supplier, $period, $profile, $method, $actor);
        // Rozpracovaný koncept z dřívějšího potvrzení nese starý podklad; obnoví se na aktuální deník.
        $draft = $drafts->resetCurrent($supplier, $period, $draft['id'], $draft['revision_no'], $profile, $method, $actor);
        $context = new J6DraftContext($supplier, $period, $draft['id'], $draft['revision_no'], $actor, $draft['source_input_hash']);
        $decisions = [];
        $after = -1;
        do {
            $page = $container->get(J6AssessmentDraftQueryService::class)->sourcePage($context, $after);
            foreach ($page['rows'] as $row) $decisions[] = ['source_id' => $row['id'], 'payload' => $decide($row)];
            $after = $page['next_cursor'];
        } while (is_int($after));
        $draft = $drafts->patchDecisions($supplier, $period, $draft['id'], $draft['revision_no'], $decisions, [], $actor);
        $patch = [];
        foreach ($activities as $kind => $payload) $patch[] = ['activity_kind_id' => (string) $kind, 'payload' => $payload];
        $draft = $drafts->patchActivities($supplier, $period, $draft['id'], $draft['revision_no'], $patch, [], $actor);
        foreach ($sourcePools as $pool) {
            $draft = $drafts->patchFundingPools($supplier, $period, $draft['id'], $draft['revision_no'], [[
                'pool_kind' => 'revenue', 'anchor' => $pool['anchor'], 'payload' => ['evidence' => $pool['evidence']],
            ]], [], $actor);
            $draft = $drafts->patchFundingMembers($supplier, $period, $draft['id'], $draft['revision_no'], 'revenue', $pool['anchor'], $pool['members'], [], $actor);
        }
        if ($funding !== []) {
            $draft = $drafts->patchFundingLinks($supplier, $period, $draft['id'], $draft['revision_no'], array_map(static fn (array $link): array => [
                'source_id' => $link['source_id'], 'cost_id' => $link['cost_id'],
                'payload' => ['amount_cents' => $link['amount_cents'], 'evidence' => $link['evidence']],
            ], $funding), [], $actor);
        }
        foreach ($costPools as $pool) {
            $draft = $drafts->patchFundingPools($supplier, $period, $draft['id'], $draft['revision_no'], [[
                'pool_kind' => 'expense', 'anchor' => $pool['anchor'], 'payload' => ['evidence' => $pool['evidence']],
            ]], [], $actor);
            $draft = $drafts->patchFundingMembers($supplier, $period, $draft['id'], $draft['revision_no'], 'expense', $pool['anchor'], $pool['members'], [], $actor);
        }
        $head = $container->get(\MyInvoice\Infrastructure\Database\Connection::class)->pdo()
            ->prepare("SELECT MAX(id) FROM nonprofit_tax_assessments WHERE supplier_id=? AND period_id=? AND status='confirmed'");
        $head->execute([$supplier, $period]);
        $previous = $head->fetchColumn();
        $context = new J6DraftContext($supplier, $period, $draft['id'], $draft['revision_no'], $actor, $draft['source_input_hash']);
        $preview = $container->get(J6AssessmentPreviewService::class)->prepare($context);
        return $container->get(J6AssessmentConfirmationService::class)->confirm($context, 'paged-j6-' . $key . '-' . $draft['id'],
            'Synthetic paged J6 review', $previous === null || $previous === false ? null : (int) $previous, $preview->header->previewHash())->assessmentId;
    }
}
