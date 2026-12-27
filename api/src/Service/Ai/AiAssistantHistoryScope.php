<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai;

use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\DocumentViewerContext;

final readonly class AiAssistantHistoryScope
{
    public function __construct(
        private DocumentRepository $documents,
        private DocumentViewerContext $viewer,
        private bool $canReadDocuments,
        public string $stamp,
        private bool $canRetainData,
        private ?array $tools,
        private array $unavailable = [],
    ) {}

    /** @param list<int> $documentIds @return array<int,string> */
    public function activeDocuments(int $supplierId, array $documentIds, bool $lock = false): array
    {
        if (!$this->canReadDocuments) return [];
        $versions = [];
        foreach (array_chunk($documentIds, 500) as $ids) {
            $versions += $this->documents->activeVersionsForSupplier($supplierId, $ids, $this->viewer, $lock);
        }
        return $versions;
    }

    public function permits(array $response, array $documentIds, array $visible): bool
    {
        foreach ($documentIds as $id) {
            if (!isset($visible[$id])) {
                return false;
            }
        }
        $dataTools = self::dataTools($response);
        if (!self::isDataBacked($response)) {
            return true;
        }
        if (!$this->canRetainData || ($response['_access'] ?? null) !== $this->stamp) {
            return false;
        }
        return array_intersect($dataTools, $this->unavailable) === []
            && ($this->tools === null || array_diff($dataTools, $this->tools) === []);
    }

    public static function isDataBacked(array $response): bool
    {
        return !empty($response['verified']) || self::dataTools($response) !== [];
    }

    private static function dataTools(array $response): array
    {
        $tools = [];
        foreach ($response['tool_calls'] ?? [] as $call) {
            if (($call['kind'] ?? '') === 'data' && ($call['status'] ?? '') === 'ok') {
                $tool = (string) ($call['tool'] ?? '');
                $tools[] = $tool === 'income_tax_preview_read_only' ? 'income_tax_analysis' : $tool;
            }
        }
        return $tools;
    }
}
