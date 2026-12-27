<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai\Assistant;

use MyInvoice\Infrastructure\Config\RuntimePaths;

final class AssistantProgress
{
    private int $step = 0;
    private string $path;

    public function __construct(int $supplierId, int $userId, string $token)
    {
        $this->path = RuntimePaths::storage('cache/ai-assistant/progress/' . hash('sha256', "$supplierId:$userId:$token"));
    }

    public static function valid(mixed $token): bool
    {
        return is_string($token) && preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})$/D', $token) === 1;
    }

    public function update(string $stage): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return;
        if ($this->step === 0) {
            register_shutdown_function(fn () => @unlink($this->path));
        }
        @file_put_contents($this->path, json_encode(['stage' => $stage, 'step' => ++$this->step]), LOCK_EX);
    }

    public function read(): array
    {
        $state = json_decode((string) @file_get_contents($this->path), true);
        return is_array($state) ? $state : ['stage' => 'preparing', 'step' => 0];
    }
}
