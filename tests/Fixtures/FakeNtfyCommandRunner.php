<?php

namespace Tests\Fixtures;

use App\Services\Greplio\Ntfy\NtfyCommandResult;
use App\Services\Greplio\Ntfy\NtfyCommandRunner;

class FakeNtfyCommandRunner implements NtfyCommandRunner
{
    /**
     * @var array<int, array{arguments: array<int, string>, password_provided: bool}>
     */
    public array $calls = [];

    public bool $failAll = false;

    /**
     * @var array<int, string>
     */
    public array $failCommandPrefixes = [];

    public function run(array $arguments, ?string $password = null): NtfyCommandResult
    {
        $this->calls[] = [
            'arguments' => array_values($arguments),
            'password_provided' => $password !== null && $password !== '',
        ];

        $command = implode(' ', $arguments);
        if ($this->failAll) {
            return new NtfyCommandResult(false, 1, '', 'fake failure');
        }

        foreach ($this->failCommandPrefixes as $prefix) {
            if (str_starts_with($command, $prefix)) {
                return new NtfyCommandResult(false, 1, '', 'fake failure');
            }
        }

        return new NtfyCommandResult(true, 0, 'ok', '');
    }

    public function commandCount(string $prefix): int
    {
        return collect($this->calls)
            ->filter(fn (array $call): bool => str_starts_with(implode(' ', $call['arguments']), $prefix))
            ->count();
    }
}
