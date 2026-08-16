<?php

namespace App\Services\Greplio\BundleSocial;

class ArrayBundleSocialClient implements BundleSocialClientInterface
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private array $teams = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $accounts = [];

    /**
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $channels = [];

    private int $teamSequence = 1;

    private int $accountSequence = 1;

    public function createTeam(array $payload): array
    {
        $teamId = 'team_'.str_pad((string) $this->teamSequence++, 4, '0', STR_PAD_LEFT);
        $team = [
            'id' => $teamId,
            'name' => $payload['name'] ?? $teamId,
            'organizationId' => 'org_test',
            'socialAccounts' => [],
        ];
        $this->teams[$teamId] = $team;

        return $team;
    }

    public function getTeam(string $teamId): array
    {
        if (! isset($this->teams[$teamId])) {
            throw new BundleSocialClientException('Team not found: '.$teamId);
        }

        return array_merge($this->teams[$teamId], [
            'socialAccounts' => array_values(array_filter(
                $this->accounts,
                fn (array $account): bool => $account['teamId'] === $teamId,
            )),
        ]);
    }

    public function listTeams(): array
    {
        return array_values($this->teams);
    }

    public function createPortalLink(array $payload): array
    {
        $teamId = (string) $payload['teamId'];
        $this->getTeam($teamId);

        return [
            'url' => 'https://bundle.social.test/connect?team='.$teamId,
        ];
    }

    public function copySocialAccounts(array $payload): array
    {
        $fromTeamId = (string) $payload['fromTeamId'];
        $toTeamId = (string) $payload['toTeamId'];
        $this->getTeam($fromTeamId);
        $this->getTeam($toTeamId);

        $copied = [];

        foreach ($this->accounts as $account) {
            if ($account['teamId'] !== $fromTeamId) {
                continue;
            }

            if (! in_array($account['type'], $payload['socialAccountTypes'], true)) {
                continue;
            }

            $copiedAccount = $this->upsertAccount(
                $account['type'],
                $toTeamId,
                $account['userId'],
                $account['externalId'],
                $account['channels'],
                $payload['resetChannel'] ?? false ? null : ($account['selectedChannelId'] ?? null),
            );
            $copied[] = $copiedAccount;
        }

        return $copied;
    }

    public function setChannel(array $payload): array
    {
        $teamId = (string) $payload['teamId'];
        $channelId = (string) $payload['channelId'];
        $account = $this->accountForTeamAndType($teamId, (string) $payload['type']);
        $availableIds = array_map(
            fn (array $channel): string => (string) $channel['id'],
            $account['channels'],
        );

        if (! in_array($channelId, $availableIds, true)) {
            throw new BundleSocialClientException('Channel is not available for this provider account.');
        }

        $account['selectedChannelId'] = $channelId;
        $this->accounts[$account['id']] = $account;

        return $account;
    }

    public function unsetChannel(array $payload): array
    {
        $account = $this->accountForTeamAndType((string) $payload['teamId'], (string) $payload['type']);
        $account['selectedChannelId'] = null;
        $this->accounts[$account['id']] = $account;

        return $account;
    }

    public function disconnect(array $payload): array
    {
        $account = $this->accountForTeamAndType((string) $payload['teamId'], (string) $payload['type']);
        unset($this->accounts[$account['id']]);

        return $account;
    }

    public function verifyWebhookSignature(string $rawPayload, string $signature): bool
    {
        return $signature === 'valid-signature';
    }

    public function addConnectedAccount(
        string $teamId,
        string $platform,
        string $userId,
        string $externalId,
        array $channels = [],
        ?string $selectedChannelId = null,
    ): array {
        $this->getTeam($teamId);

        return $this->upsertAccount($platform, $teamId, $userId, $externalId, $channels, $selectedChannelId);
    }

    private function upsertAccount(
        string $platform,
        string $teamId,
        string $userId,
        string $externalId,
        array $channels,
        ?string $selectedChannelId,
    ): array {
        $id = 'sa_'.str_pad((string) $this->accountSequence++, 4, '0', STR_PAD_LEFT);
        $this->accounts[$id] = [
            'id' => $id,
            'type' => $platform,
            'teamId' => $teamId,
            'userId' => $userId,
            'externalId' => $externalId,
            'channels' => $channels,
            'selectedChannelId' => $selectedChannelId,
        ];

        return $this->accounts[$id];
    }

    private function accountForTeamAndType(string $teamId, string $platform): array
    {
        foreach ($this->accounts as $account) {
            if ($account['teamId'] === $teamId && $account['type'] === $platform) {
                return $account;
            }
        }

        throw new BundleSocialClientException('No provider account exists for team and platform.');
    }
}
