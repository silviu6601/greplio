<?php

namespace App\Services\Greplio\BundleSocial;

interface BundleSocialClientInterface
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createTeam(array $payload): array;

    /**
     * @return array<string, mixed>
     */
    public function getTeam(string $teamId): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTeams(): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPortalLink(array $payload): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    public function copySocialAccounts(array $payload): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function setChannel(array $payload): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function unsetChannel(array $payload): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function disconnect(array $payload): array;

    public function verifyWebhookSignature(string $rawPayload, string $signature): bool;
}
