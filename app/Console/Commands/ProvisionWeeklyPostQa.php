<?php

namespace App\Console\Commands;

use App\Constants\TenancyPermissionConstants;
use App\Models\BusinessAiState;
use App\Models\BusinessFact;
use App\Models\BusinessTwinVersion;
use App\Models\GoogleCategoryLabel;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use App\Services\Prospects\GrowthOpportunityEngine;
use App\Services\TenantCreationService;
use App\Services\TenantPermissionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Development-only fictional businesses for the content quality gallery.
 * No Google account, subscription, provider request or publication is created.
 */
class ProvisionWeeklyPostQa extends Command
{
    public const TENANT = 'GROWTH-06.1 Fictional Content QA';

    protected $signature = 'greplio:provision-weekly-post-qa
        {--owner-email=growth-061-qa@example.test}
        {--password-file=}';

    protected $description = 'Provision four explicitly fictional isolated DEV businesses for weekly post QA';

    public function handle(
        SimulatedExecutionGuard $guard,
        LocationAccessService $access,
        TenantCreationService $tenants,
        TenantPermissionService $permissions,
    ): int {
        if (! $guard->isDevelopmentDeployment()) {
            $this->error('Refused outside a development deployment.');

            return self::FAILURE;
        }
        if (Cache::has('growth-06-1:qa-provisioned')) {
            $this->line('Fictional weekly content QA is already provisioned.');

            return self::SUCCESS;
        }

        $user = User::query()->where('email', $this->option('owner-email'))->first();
        if (! $user instanceof User) {
            $password = Str::password(28, symbols: false);
            $user = User::query()->forceCreate([
                'name' => 'GROWTH-06.1 QA owner',
                'public_name' => 'QA owner',
                'email' => $this->option('owner-email'),
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
            if ($file = $this->option('password-file')) {
                file_put_contents($file, $this->option('owner-email')."\n".$password."\n");
                chmod($file, 0600);
            }
        }

        $tenant = Tenant::query()->where('name', self::TENANT)->first();
        if (! $tenant instanceof Tenant) {
            $tenant = $tenants->createTenant($user, self::TENANT);
        } elseif (! $tenant->users()->whereKey($user->getKey())->exists()) {
            $tenant->users()->attach($user);
            $permissions->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::TENANT_CREATOR_ROLE);
        }

        $fixtures = json_decode((string) file_get_contents(database_path('qa/growth-06-1-content-businesses.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($fixtures as $fixture) {
            $location = Location::query()->firstOrNew([
                'tenant_id' => $tenant->getKey(),
                'name' => $fixture['name'],
            ]);
            $location->forceFill([
                'bundle_team_id' => 'qa-content-'.$fixture['slug'],
                'google_account_id' => 'qa-'.$fixture['slug'],
                'google_location_id' => 'qa-content/'.$fixture['slug'],
                'google_connection_status' => 'connected',
                'google_connected_at' => now(),
                'search_language' => $fixture['language'],
            ])->save();
            $access->assign($user, $location);

            $normalized = [
                'business_name' => $fixture['name'],
                'primary_category' => [
                    'name' => $fixture['category_id'],
                    'displayName' => $fixture['category_label'],
                ],
                'address' => [
                    'regionCode' => $fixture['country'],
                    'locality' => $fixture['locality'],
                    'languageCode' => $fixture['language'],
                ],
                'service_items' => [],
            ];
            $hash = hash('sha256', 'growth-06-1:'.$fixture['slug']);
            ProfileSnapshot::query()->updateOrCreate([
                'location_id' => $location->getKey(),
                'provider' => 'bundle_social',
                'content_hash' => $hash,
            ], [
                'uuid' => ProfileSnapshot::query()
                    ->where('location_id', $location->getKey())
                    ->where('provider', 'bundle_social')
                    ->where('content_hash', $hash)
                    ->value('uuid') ?: (string) Str::uuid(),
                'tenant_id' => $tenant->getKey(),
                'status' => 'completed',
                'identity_match_status' => 'verified',
                'normalized' => $normalized,
                'capability_matrix' => ['service_list' => 'available'],
                'provider_metadata' => ['qa_fixture' => true, 'fictional' => true, 'source' => 'database/qa/growth-06-1-content-businesses.json'],
                'captured_at' => now(),
                'expires_at' => now()->addYear(),
                'cost_usd' => 0,
                'cost_basis' => 'no_charge',
            ]);
            GoogleCategoryLabel::query()->updateOrCreate([
                'canonical_id' => $fixture['category_id'],
                'region' => $fixture['country'],
                'language' => $fixture['language'],
            ], [
                'localized_label' => $fixture['category_label'],
                'original_label' => $fixture['category_label'],
                'source' => 'qa_fixture',
                'payload' => ['qa_fixture' => true, 'fictional' => true],
                'observed_at' => now(),
            ]);
            BusinessTwinVersion::query()->updateOrCreate([
                'location_id' => $location->getKey(),
                'version' => 1,
            ], [
                'tenant_id' => $tenant->getKey(),
                'identity' => [
                    'place_id' => 'qa-'.$fixture['slug'],
                    'match_status' => 'matched',
                    'match_method' => 'qa_fixture',
                ],
                'public_profile' => [
                    'name' => $fixture['name'],
                    'location' => [
                        'address_info' => [
                            'country_code' => $fixture['country'],
                            'city' => $fixture['locality'],
                        ],
                    ],
                    'qa_fixture' => true,
                    'fictional' => true,
                ],
                'profile_observed_at' => now(),
            ]);
            BusinessAiState::query()->updateOrCreate(
                ['location_id' => $location->getKey()],
                ['tenant_id' => $tenant->getKey(), 'status' => 'active'],
            );
            BusinessFact::query()->create([
                'tenant_id' => $tenant->getKey(),
                'location_id' => $location->getKey(),
                'key' => 'qa_intelligence',
                'version' => (int) BusinessFact::query()->where('location_id', $location->getKey())->where('key', 'qa_intelligence')->max('version') + 1,
                'category' => 'intelligence',
                'value' => ['fictional' => true, 'scenario' => $fixture['slug']],
                'source_type' => BusinessFact::AI_HYPOTHESIS,
                'observed_at' => now(),
                'verification_status' => 'unverified',
            ]);

            $this->decision($location, 'confirmed', (string) $fixture['confirmed_services'][0]);
            $this->decision($location, 'confirmed', (string) $fixture['confirmed_services'][1]);
            foreach ((array) ($fixture['declined_services'] ?? []) as $declined) {
                $this->decision($location, 'declined', (string) $declined);
            }
            foreach ($fixture['research'] as $index => $research) {
                $this->opportunity($location, $fixture, $research, $index);
            }

            $this->line("{$fixture['slug']} => location {$location->getKey()} (fictional)");
        }

        $this->line("tenant {$tenant->uuid}");
        Cache::forever('growth-06-1:qa-provisioned', true);

        return self::SUCCESS;
    }

    private function decision(Location $location, string $decision, string $service): void
    {
        $yes = $decision === 'confirmed';
        GrowthOpportunityDecision::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'qa-content:'.$location->getKey(),
            'subject_type' => 'service',
            'subject_key' => $service,
        ], [
            'decision' => $yes ? GrowthOpportunityDecision::YES : GrowthOpportunityDecision::NO,
            'decided_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $fixture @param array<string, mixed> $research */
    private function opportunity(Location $location, array $fixture, array $research, int $index): void
    {
        GrowthOpportunity::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'qa-content:'.$location->getKey(),
            'opportunity_key' => 'qa-weekly:'.$fixture['slug'].':'.$index,
        ], [
            'uuid' => (string) Str::uuid(),
            'snapshot_id' => 'qa-fixture',
            'rules_version' => 1,
            'generated_at' => now(),
            'evidence_fingerprint' => hash('sha256', $fixture['slug'].':'.$research['service']),
            'type' => GrowthOpportunityEngine::TYPE_COMPETITOR_GAP,
            'opportunity_category' => 'market',
            'offering' => $research['service'],
            'keyword_cluster' => [
                'keyword' => $research['keyword'],
                'average_search_volume' => $research['volume'],
            ],
            'title' => 'Local customers are looking for '.$research['service'],
            'summary' => 'Explicitly fictional QA research evidence.',
            'why_it_matters' => 'Customers use this search when considering the confirmed service.',
            'evidence' => [
                'qa_fixture' => true,
                'fictional' => true,
                'service_available' => true,
                'ranking' => ['observed_points' => 9, 'top_three' => 1],
                'competitor' => ['gap_observed' => true],
            ],
            'score' => 80 - $index,
            'score_breakdown' => [
                'factors' => [],
                'weights' => [],
                'weighted_total' => 0,
                'applicable_weight' => 0.5,
                'missing_factors' => [],
                'raw_score' => 80 - $index,
            ],
            'evidence_coverage' => 1,
            'confidence' => 100,
            'priority' => 'medium',
            'lifecycle_state' => 'detected',
            'detected_at' => now(),
        ]);
    }
}
