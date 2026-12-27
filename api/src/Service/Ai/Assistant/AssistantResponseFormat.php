<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai\Assistant;

final class AssistantResponseFormat
{
    private int $reductions = 0;

    public function __construct(
        public array $schema,
        private readonly string $question,
        public readonly string $provider,
    ) {}

    public function reduce(): bool
    {
        $fields = $this->schema['properties'];
        if ($this->reductions >= 2 || count($fields) <= 1) return false;

        $keep = ['answer'];
        if ($this->reductions === 0) {
            $keep[] = 'manual_sources';
            $preferred = match (true) {
                preg_match('/závaz|pohledáv|půjč|úvěr|splát|nájem|kauc|jistin/iu', $this->question) === 1 => 'other_items',
                preg_match('/den[ií]k|ru[cč]n[ií]\s+z[aá]pis/iu', $this->question) === 1 => 'journal_entries',
                isset($fields['internal_documents']) => 'internal_documents',
                default => 'journal_entries',
            };
            if (isset($fields[$preferred])) {
                $keep[] = $preferred;
                $keep[] = 'warnings';
            }
        }
        $smaller = array_intersect_key($fields, array_flip($keep));
        if (count($smaller) === count($fields)) {
            $smaller = array_intersect_key($fields, ['answer' => true, 'manual_sources' => true]);
            if (count($smaller) === count($fields)) unset($smaller['manual_sources']);
        }
        $this->schema['properties'] = $smaller;
        $this->schema['required'] = array_keys($smaller);
        $this->reductions++;
        return true;
    }

    public function reduced(): bool
    {
        return $this->reductions > 0;
    }

    public function system(string $system): string
    {
        if (!$this->reduced()) return $system;
        return $system . "\nPoužij pouze tato pole odpovědi: " . implode(', ', $this->schema['required'])
            . ". Pokud pro požadovaný návrh chybí pole, popiš postup slovy v answer. Nevydávej ho za vložitelný ani provedený. Důležitá upozornění zahrň přímo do answer.";
    }
}
