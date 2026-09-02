<?php

namespace App\Services\Greplio\GoLive;

use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationStatus;
use App\Models\CustomerDataConnection;
use App\Models\ExternalLocationIdentity;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\PendingInvitationLocationAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\Billing\LocationEntitlementService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Step 12A — production-usable bulk location onboarding (CSV V1).
 *
 * Preview before commit; bounded (100 rows/run); duplicate-safe; owner
 * emails resolve to existing team members or invitations; external location
 * keys land in a CustomerDataConnection mapping (reused by Step 9A).
 */
class GreplioBulkLocationImportService
{
    public const MAX_ROWS = 100;

    private const HEADERS = [
        'name',
        'address',
        'google_place_id',
        'phone',
        'website',
        'timezone',
        'language',
        'external_location_key',
        'manager_email',
        'operations_owner_email',
    ];

    public function __construct(
        private readonly GreplioTrustRecordService $trust,
        private readonly LocationEntitlementService $locationEntitlements,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(Tenant $tenant, string $csvContent, ?User $actor = null): array
    {
        $rows = $this->parse($csvContent);
        $existingNames = Location::query()->where('tenant_id', $tenant->id)->pluck('name')->map(fn (mixed $name): string => mb_strtolower((string) $name))->all();
        $seenKeys = [];
        $usersByEmail = User::query()
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->get()
            ->keyBy(fn (User $user): string => mb_strtolower((string) $user->email));

        $entitlement = $this->locationEntitlements->summary($tenant);
        $planResolved = app(GreplioEntitlementService::class)->resolve($tenant)['plan_resolved'];
        $unlimited = ! $planResolved
            || $entitlement['is_unlimited_or_enterprise']
            || ($actor?->isAdmin() ?? false);
        $remaining = $unlimited
            ? null
            : max(0, (int) ($entitlement['max_locations'] ?? 0) - $entitlement['current_location_count']);

        $preview = [];
        $capacityUsed = 0;
        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;
            $result = $this->validateRow($tenant, $row, $existingNames, $seenKeys, $usersByEmail);
            if ($result['status'] === 'valid' && $remaining !== null) {
                if ($capacityUsed >= $remaining) {
                    $result = [
                        'status' => 'plan_capacity_exceeded',
                        'issues' => [__('This row exceeds your plan location capacity. Upgrade your plan or remove rows before importing.')],
                    ];
                } else {
                    $capacityUsed++;
                }
            }
            $preview[] = [
                'row' => $rowNumber,
                'name' => $row['name'] ?? '',
                'address' => $row['address'] ?? '',
                'google_place_id' => $row['google_place_id'] ?? '',
                'status' => $result['status'],
                'issues' => $result['issues'],
            ];
        }

        return [
            'total_rows' => count($preview),
            'valid' => collect($preview)->where('status', 'valid')->count(),
            'plan_capacity_exceeded' => collect($preview)->where('status', 'plan_capacity_exceeded')->count(),
            'duplicate' => collect($preview)->where('status', 'duplicate')->count(),
            'existing_location' => collect($preview)->where('status', 'existing_location')->count(),
            'missing_required_data' => collect($preview)->where('status', 'missing_required_data')->count(),
            'invalid_timezone' => collect($preview)->where('status', 'invalid_timezone')->count(),
            'invalid_google_id' => collect($preview)->where('status', 'invalid_google_id')->count(),
            'unknown_owner' => collect($preview)->where('status', 'unknown_owner')->count(),
            'unresolved' => collect($preview)->where('status', 'unresolved')->count(),
            'rows' => $preview,
            'capacity' => [
                'current' => $entitlement['current_location_count'],
                'max' => $entitlement['max_locations'],
                'unlimited' => $entitlement['is_unlimited_or_enterprise'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function import(Tenant $tenant, string $csvContent, ?User $actor = null): array
    {
        $preview = $this->preview($tenant, $csvContent, $actor);
        $summary = [
            'imported' => 0,
            'locations_created' => 0,
            'owners_assigned' => 0,
            'invitations_created' => 0,
            'external_keys' => [],
            'rows' => [],
        ];

        $mapping = [];
        $usersByEmail = User::query()
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->get()
            ->keyBy(fn (User $user): string => mb_strtolower((string) $user->email));

        foreach ($preview['rows'] as $previewRow) {
            if ($previewRow['status'] !== 'valid') {
                $summary['rows'][] = $previewRow;

                continue;
            }

            $data = collect($this->parse($csvContent))->values()->get($previewRow['row'] - 2);
            $baseSlug = Str::slug((string) $data['name']);
            $slug = $baseSlug;
            $suffix = 2;
            while (Location::query()->where('tenant_id', $tenant->id)->where('slug', $slug)->exists()) {
                $slug = $baseSlug.'-'.$suffix;
                $suffix++;
            }
            $location = Location::query()->create([
                'tenant_id' => $tenant->id,
                'uuid' => (string) Str::uuid(),
                'slug' => $slug,
                'name' => $data['name'],
                'address_line_1' => $data['address'],
                'formatted_address' => $data['address'],
                'phone' => $data['phone'] ?? null,
                'website_url' => $data['website'] ?? null,
                'timezone' => filled($data['timezone'] ?? null) ? $data['timezone'] : config('app.timezone'),
                'status' => LocationStatus::ACTIVE,
            ]);
            $summary['locations_created']++;

            if (filled($data['google_place_id'] ?? null)) {
                ExternalLocationIdentity::query()->create([
                    'tenant_id' => $tenant->id,
                    'location_id' => $location->id,
                    'provider_slug' => 'google',
                    'provider_location_id' => $data['google_place_id'],
                    'place_id' => $data['google_place_id'],
                    'last_verified_at' => now(),
                ]);
            }

            if (filled($data['external_location_key'] ?? null)) {
                $mapping[$data['external_location_key']] = (int) $location->id;
                $summary['external_keys'][] = $data['external_location_key'];
            }

            $this->assignOwner($tenant, $location, $data, $usersByEmail, $summary, $actor);

            $this->trust->record(
                $tenant,
                'internal_analysis',
                GreplioTrustEventType::LOCATION_ADDED,
                (int) $location->id,
                'go_live',
                'location',
                (int) $location->id,
                null,
                $actor,
                $actor !== null ? GreplioTrustActorType::USER : GreplioTrustActorType::GREPLIO,
                null,
                'Location added during bulk onboarding.',
            );

            $summary['imported']++;
            $summary['rows'][] = ['row' => $previewRow['row'], 'name' => $location->name, 'status' => 'imported'];
        }

        if ($mapping !== []) {
            $connection = CustomerDataConnection::query()->firstOrNew([
                'tenant_id' => $tenant->id,
                'name' => 'Bulk onboarding source',
            ]);
            $connection->source_type = 'custom';
            $connection->external_location_mapping = array_merge($connection->externalLocationMap(), $mapping);
            $connection->created_by_user_id = $connection->created_by_user_id ?? $actor?->id;
            if (! filled($connection->token_hash)) {
                $connection->token_hash = CustomerDataConnection::hashToken(CustomerDataConnection::generateToken());
                $connection->token_preview = '…bulk';
            }
            $connection->save();

            $this->trust->record(
                $tenant,
                'internal_analysis',
                GreplioTrustEventType::INTEGRATION_CONFIGURED,
                null,
                'go_live',
                'customer_data_connection',
                (int) $connection->id,
                null,
                $actor,
                $actor !== null ? GreplioTrustActorType::USER : GreplioTrustActorType::GREPLIO,
                null,
                'External location mapping configured during bulk onboarding.',
            );
        }

        return $summary;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parse(string $csvContent): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csvContent);
        rewind($handle);
        $rows = [];
        $header = null;
        while (($row = fgetcsv($handle)) !== false) {
            $row = array_map(fn (mixed $value): ?string => $value === null ? null : trim((string) $value), $row);
            if ($header === null) {
                $header = array_map(fn (string $h): string => strtolower(trim($h)), $row);

                continue;
            }
            if (implode('', array_map(fn (mixed $value): string => (string) $value, $row)) === '') {
                continue;
            }
            $rows[] = array_combine($header, array_pad($row, count($header), null));
        }
        fclose($handle);

        return array_slice($rows, 0, self::MAX_ROWS);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $existingNames
     * @param  array<string, mixed>  $seenKeys
     * @param  Collection<int, User>  $usersByEmail
     * @return array{status: string, issues: array<int, string>}
     */
    private function validateRow(Tenant $tenant, array $row, array $existingNames, array &$seenKeys, $usersByEmail): array
    {
        $issues = [];
        $name = (string) ($row['name'] ?? '');
        $address = (string) ($row['address'] ?? '');
        $placeId = (string) ($row['google_place_id'] ?? '');
        $timezone = (string) ($row['timezone'] ?? '');
        $externalKey = (string) ($row['external_location_key'] ?? '');

        if ($name === '' || $address === '') {
            return ['status' => 'missing_required_data', 'issues' => ['Name and address are required.']];
        }

        if ($timezone !== '' && ! in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            return ['status' => 'invalid_timezone', 'issues' => ['Unknown timezone: '.$timezone.'.']];
        }

        if ($placeId !== '' && ! preg_match('/^ChIJ[0-9A-Za-z_-]{10,}$/', $placeId)) {
            return ['status' => 'invalid_google_id', 'issues' => ['Google Place ID format is invalid.']];
        }

        if (mb_strtolower($name) !== '' && in_array(mb_strtolower($name), $existingNames, true)) {
            return ['status' => 'existing_location', 'issues' => ['A location with this name already exists.']];
        }

        $duplicateExisting = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('name', $name)
            ->exists();
        if ($duplicateExisting) {
            return ['status' => 'existing_location', 'issues' => ['A location with this name already exists.']];
        }

        if (filled($externalKey) && in_array($externalKey, $seenKeys, true)) {
            return ['status' => 'duplicate', 'issues' => ['External location key already used in this import.']];
        }
        if (filled($externalKey)) {
            $seenKeys[] = $externalKey;
        }

        $managerEmail = mb_strtolower((string) ($row['manager_email'] ?? ''));
        $opsEmail = mb_strtolower((string) ($row['operations_owner_email'] ?? ''));
        if ($managerEmail !== '' && ! $usersByEmail->has($managerEmail) && ! $this->invitationExists($tenant, $managerEmail)) {
            return ['status' => 'unknown_owner', 'issues' => ['Owner email is not a team member: '.$managerEmail.'.']];
        }
        if ($opsEmail !== '' && ! $usersByEmail->has($opsEmail) && ! $this->invitationExists($tenant, $opsEmail)) {
            return ['status' => 'unknown_owner', 'issues' => ['Operations owner email is not a team member: '.$opsEmail.'.']];
        }

        return ['status' => 'valid', 'issues' => []];
    }

    private function invitationExists(Tenant $tenant, string $email): bool
    {
        return Invitation::query()->where('tenant_id', $tenant->id)->where('email', $email)->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  Collection<int, User>  $usersByEmail
     * @param  array<string, mixed>  $summary
     */
    private function assignOwner(Tenant $tenant, Location $location, array $data, $usersByEmail, array &$summary, ?User $actor): void
    {
        $managerEmail = mb_strtolower((string) ($data['manager_email'] ?? ''));
        $opsEmail = mb_strtolower((string) ($data['operations_owner_email'] ?? ''));

        if ($managerEmail !== '' && $usersByEmail->has($managerEmail)) {
            $user = $usersByEmail->get($managerEmail);
            LocationUserAssignment::query()->firstOrCreate([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'user_id' => $user->id,
                'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
            ]);
            $summary['owners_assigned']++;
            $this->recordOwnerAssigned($tenant, $location, $user, $actor);

            return;
        }

        if ($managerEmail !== '') {
            $invitation = $this->createInvitation($tenant, $managerEmail, $actor);
            PendingInvitationLocationAssignment::query()->firstOrCreate([
                'tenant_id' => $tenant->id,
                'invitation_id' => $invitation->id,
                'location_id' => $location->id,
                'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
            ]);
            $summary['invitations_created']++;

            return;
        }

        if ($opsEmail !== '' && $usersByEmail->has($opsEmail) && $tenant->operations_default_owner_user_id === null) {
            $user = $usersByEmail->get($opsEmail);
            $tenant->update(['operations_default_owner_user_id' => $user->id]);
            $summary['owners_assigned']++;
            $this->recordOwnerAssigned($tenant, $location, $user, $actor);
        } elseif ($opsEmail !== '' && ! $usersByEmail->has($opsEmail)) {
            $this->createInvitation($tenant, $opsEmail, $actor);
            $summary['invitations_created']++;
        }
    }

    private function createInvitation(Tenant $tenant, string $email, ?User $actor): Invitation
    {
        $inviterId = $actor?->id ?? $tenant->users()->first()?->id;
        $existing = Invitation::query()->where('tenant_id', $tenant->id)->where('email', $email)->where('status', 'pending')->first();

        if ($existing !== null) {
            return $existing;
        }

        return Invitation::query()->create([
            'uuid' => (string) Str::uuid(),
            'email' => $email,
            'token' => (string) Str::random(64),
            'tenant_id' => $tenant->id,
            'expires_at' => now()->addDays(14),
            'user_id' => $inviterId,
            'status' => 'pending',
            'role' => 'tenant_admin',
        ]);
    }

    private function recordOwnerAssigned(Tenant $tenant, Location $location, User $user, ?User $actor): void
    {
        $this->trust->record(
            $tenant,
            'internal_operational_task_creation',
            GreplioTrustEventType::ASSIGNED,
            (int) $location->id,
            'go_live',
            'location',
            (int) $location->id,
            null,
            $actor,
            $actor !== null ? GreplioTrustActorType::USER : GreplioTrustActorType::GREPLIO,
            null,
            'Location owner assigned during bulk onboarding.',
            null,
            null,
            null,
            ['owner_user_id' => (int) $user->id],
        );
    }
}
