<?php

namespace App\Services\Greplio\Agency;

use App\Constants\AgencyAuditEventType;
use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\GreplioCapability;
use App\Constants\ManagementTemplateType;
use App\Models\AgencyAccount;
use App\Models\GreplioAutonomyPolicy;
use App\Models\Location;
use App\Models\ManagementTemplate;
use App\Models\ManagementTemplateApplication;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Autonomy\GreplioAutonomyPolicyService;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Step 16A — versioned management templates with APPLY SNAPSHOT semantics.
 *
 * Templates set defaults; explicit tenant/location overrides remain
 * authoritative. Applying never overwrites customized settings repeatedly,
 * never copies provider credentials, and never copies location-specific IDs.
 * External autonomy (auto-publish / auto-send) requires explicit confirmation.
 */
class ManagementTemplateService
{
    private const FORBIDDEN_SETTING_KEYS = [
        'smtp_password',
        'webhook_url',
        'token',
        'secret',
        'api_key',
        'client_secret',
        'access_token',
        'refresh_token',
        'password',
    ];

    private const EXTERNAL_AUTONOMY_ACTIONS = [
        GreplioActionType::GOOGLE_POST_PUBLICATION,
        GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
        GreplioActionType::REVIEW_REPLY_PUBLICATION,
        GreplioActionType::GBP_PROFILE_MUTATION,
    ];

    public function __construct(
        private AgencyAccessService $access,
        private AgencyRelationshipService $relationships,
        private GreplioAutonomyPolicyService $autonomy,
    ) {}

    public function createTemplate(
        AgencyAccount $agency,
        User $actor,
        string $name,
        string $templateType,
        array $settings,
        ?int $tenantId = null,
    ): ManagementTemplate {
        if (! in_array($templateType, ManagementTemplateType::ALL, true)) {
            throw new InvalidArgumentException(__('Invalid template type.'));
        }
        $this->assertNoProviderCredentials($settings);
        $this->assertNoLocationIdentities($settings);
        $settings = $this->normalizeSettings($templateType, $settings);
        $this->assertNoProviderCredentials($settings);

        return ManagementTemplate::query()->create([
            'uuid' => Str::uuid()->toString(),
            'scope' => $tenantId !== null ? 'tenant' : 'agency',
            'agency_id' => $agency->id,
            'tenant_id' => $tenantId,
            'name' => $name,
            'template_type' => $templateType,
            'version' => 1,
            'settings' => $settings,
            'is_active' => true,
            'created_by_user_id' => $actor->id,
        ]);
    }

    /**
     * @param  array<int, int>  $targetTenantIds
     * @return array<int, array<string, mixed>>
     */
    public function preview(
        ManagementTemplate $template,
        AgencyAccount $agency,
        User $actor,
        array $targetTenantIds,
    ): array {
        $authorized = $this->authorizedTenantIds($agency, $actor);
        $rows = [];
        foreach ($targetTenantIds as $tenantId) {
            if (! in_array($tenantId, $authorized, true)) {
                $rows[] = ['tenant_id' => $tenantId, 'client' => null, 'valid' => false, 'blocked' => true, 'reason' => 'not_authorized'];

                continue;
            }

            $tenant = Tenant::query()->find($tenantId);
            if ($tenant === null) {
                $rows[] = ['tenant_id' => $tenantId, 'client' => null, 'valid' => false, 'blocked' => true, 'reason' => 'unknown_tenant'];

                continue;
            }

            $current = $this->currentSettings($template, $agency, $tenant);
            $changes = $this->changedKeys($template->template_type, $current, $template->settings);
            $external = $this->requiresExternalAutonomyConfirmation($template);
            $rows[] = [
                'tenant_id' => $tenantId,
                'client' => (string) $tenant->name,
                'valid' => true,
                'unchanged' => count($changes) === 0,
                'changes' => $changes,
                'not_changed' => array_values(array_diff(array_keys($template->settings), $changes)),
                'requires_confirmation' => $external,
                'blocked' => false,
                'reason' => $external ? 'external_autonomy_confirmation_required' : null,
            ];
        }

        return $rows;
    }

    /**
     * Apply a template as a snapshot to authorized tenants.
     *
     * @param  array<int, int>  $targetTenantIds
     * @return array<int, array<string, mixed>>
     */
    public function applySnapshot(
        ManagementTemplate $template,
        AgencyAccount $agency,
        User $actor,
        array $targetTenantIds,
        bool $confirmExternalAutonomy = false,
    ): array {
        if ($this->requiresExternalAutonomyConfirmation($template) && ! $confirmExternalAutonomy) {
            throw new InvalidArgumentException(__('External autonomy template application requires explicit confirmation.'));
        }

        $authorized = $this->authorizedTenantIds($agency, $actor);
        $results = [];
        foreach ($targetTenantIds as $tenantId) {
            if (! in_array($tenantId, $authorized, true)) {
                $results[] = ['tenant_id' => $tenantId, 'applied' => false, 'blocked' => true];

                continue;
            }

            $tenant = Tenant::query()->find($tenantId);
            if ($tenant === null) {
                $results[] = ['tenant_id' => $tenantId, 'applied' => false, 'blocked' => true];

                continue;
            }

            if ($this->requiresExternalAutonomyConfirmation($template)
                && ! app(GreplioEntitlementService::class)
                    ->canUse($tenant, GreplioCapability::AUTONOMY)) {
                $results[] = [
                    'tenant_id' => $tenantId,
                    'applied' => false,
                    'blocked' => true,
                    'reason' => 'autonomy_upgrade_required',
                ];

                continue;
            }

            DB::transaction(function () use ($template, $agency, $actor, $tenant, $confirmExternalAutonomy): void {
                $snapshot = $this->applyToTenant($template, $agency, $actor, $tenant, $confirmExternalAutonomy);
                ManagementTemplateApplication::query()->create([
                    'template_id' => $template->id,
                    'agency_id' => $agency->id,
                    'tenant_id' => $tenant->id,
                    'scope_key' => 'tenant',
                    'status' => 'applied',
                    'settings_snapshot' => $snapshot,
                    'external_autonomy_confirmed' => $confirmExternalAutonomy,
                    'created_by_user_id' => $actor->id,
                ]);
                $this->relationships->recordAudit($agency, $actor, AgencyAuditEventType::TEMPLATE_APPLIED, 'tenant', $tenant->id, [
                    'template_id' => $template->id,
                    'template_name' => $template->name,
                    'template_type' => $template->template_type,
                    'version' => $template->version,
                ]);
            });

            $results[] = ['tenant_id' => $tenantId, 'applied' => true, 'blocked' => false];
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function normalizeSettings(string $templateType, array $settings): array
    {
        return match ($templateType) {
            ManagementTemplateType::AUTONOMY => $this->normalizeAutonomySettings($settings),
            ManagementTemplateType::REVIEW_GROWTH => [
                'sending' => array_intersect_key($settings['sending'] ?? [], array_flip([
                    'email_enabled',
                    'sms_enabled',
                    'from_name',
                    'from_email',
                    'reply_to_email',
                ])),
            ],
            ManagementTemplateType::OPERATIONS => [
                'operations_default_owner_user_id' => $settings['operations_default_owner_user_id'] ?? null,
            ],
            ManagementTemplateType::REPORTING => [
                'report_profile' => $settings['report_profile'] ?? 'executive',
                'approval_mode' => $settings['approval_mode'] ?? 'auto_generate',
                'report_recipients' => array_values(array_filter($settings['report_recipients'] ?? [])),
            ],
            ManagementTemplateType::BRANDING => [
                'report_header' => $settings['report_header'] ?? null,
                'report_footer' => $settings['report_footer'] ?? null,
                'contact_email' => $settings['contact_email'] ?? null,
                'accent_color' => $settings['accent_color'] ?? null,
                'logo_path' => $settings['logo_path'] ?? null,
            ],
            default => throw new InvalidArgumentException(__('Invalid template type.')),
        };
    }

    public function requiresExternalAutonomyConfirmation(ManagementTemplate $template): bool
    {
        if ($template->template_type !== ManagementTemplateType::AUTONOMY) {
            return false;
        }

        foreach ($template->settings['policies'] ?? [] as $policy) {
            if (in_array($policy['action_type'] ?? null, self::EXTERNAL_AUTONOMY_ACTIONS, true)
                && ($policy['mode'] ?? null) === GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, int>
     */
    private function authorizedTenantIds(AgencyAccount $agency, User $actor): array
    {
        return $this->access->authorizedTenantIds($actor, $agency)->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function currentSettings(ManagementTemplate $template, AgencyAccount $agency, Tenant $tenant): array
    {
        return match ($template->template_type) {
            ManagementTemplateType::AUTONOMY => [
                'policies' => GreplioAutonomyPolicy::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereNull('location_id')
                    ->get(['action_type', 'mode', 'enabled', 'limits'])
                    ->map(fn (GreplioAutonomyPolicy $policy): array => [
                        'action_type' => $policy->action_type,
                        'mode' => $policy->mode,
                        'enabled' => (bool) $policy->enabled,
                        'limits' => $policy->limits,
                    ])
                    ->all(),
            ],
            ManagementTemplateType::REVIEW_GROWTH => [
                'sending' => ReviewRequestSendingSetting::query()
                    ->where('tenant_id', $tenant->id)
                    ->first()
                    ?->only(['email_enabled', 'sms_enabled', 'from_name', 'from_email', 'reply_to_email']) ?? [],
            ],
            ManagementTemplateType::OPERATIONS => [
                'operations_default_owner_user_id' => $tenant->operations_default_owner_user_id,
            ],
            ManagementTemplateType::REPORTING => $this->access->relationshipFor($agency, $tenant)?->metadata ?? [],
            ManagementTemplateType::BRANDING => [
                'report_header' => $agency->report_header,
                'report_footer' => $agency->report_footer,
                'contact_email' => $agency->contact_email,
                'accent_color' => $agency->accent_color,
                'logo_path' => $agency->logo_path,
            ],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $templateSettings
     * @return array<int, string>
     */
    private function changedKeys(string $templateType, array $current, array $templateSettings): array
    {
        if ($templateType === ManagementTemplateType::AUTONOMY) {
            $currentPolicies = collect($current['policies'] ?? [])->keyBy('action_type');
            $changed = [];
            foreach ($templateSettings['policies'] ?? [] as $policy) {
                $existing = $currentPolicies->get($policy['action_type']);
                if ($existing === null
                    || $existing['mode'] !== $policy['mode']
                    || (bool) $existing['enabled'] !== (bool) ($policy['enabled'] ?? true)) {
                    $changed[] = 'autonomy:'.($policy['action_type'] ?? 'unknown');
                }
            }

            return $changed;
        }

        return array_keys(array_diff_assoc($templateSettings, $current));
    }

    /**
     * @return array<string, mixed>
     */
    private function applyToTenant(
        ManagementTemplate $template,
        AgencyAccount $agency,
        User $actor,
        Tenant $tenant,
        bool $confirmExternalAutonomy,
    ): array {
        $snapshot = $template->settings ?? [];
        switch ($template->template_type) {
            case ManagementTemplateType::AUTONOMY:
                foreach ($snapshot['policies'] ?? [] as $policy) {
                    $this->autonomy->setPolicy($tenant, $actor, $policy);
                }
                break;

            case ManagementTemplateType::REVIEW_GROWTH:
                $sending = $snapshot['sending'] ?? [];
                $settings = ReviewRequestSendingSetting::query()->firstOrNew(['tenant_id' => $tenant->id]);
                foreach ($sending as $key => $value) {
                    $settings->{$key} = $value;
                }
                $settings->save();
                break;

            case ManagementTemplateType::OPERATIONS:
                $ownerId = $snapshot['operations_default_owner_user_id'] ?? null;
                if ($ownerId !== null && ! $tenant->users()->where('users.id', $ownerId)->exists()) {
                    throw new InvalidArgumentException(__('The operations owner must be a member of the client tenant.'));
                }
                $tenant->update(['operations_default_owner_user_id' => $ownerId]);
                break;

            case ManagementTemplateType::REPORTING:
                $relationship = $this->access->relationshipFor($agency, $tenant);
                if ($relationship !== null) {
                    $relationship->update([
                        'metadata' => array_merge($relationship->metadata ?? [], [
                            'report_profile' => $snapshot['report_profile'] ?? 'executive',
                            'approval_mode' => $snapshot['approval_mode'] ?? 'auto_generate',
                            'report_recipients' => $snapshot['report_recipients'] ?? [],
                        ]),
                    ]);
                }
                break;

            case ManagementTemplateType::BRANDING:
                $agency->update(array_intersect_key($snapshot, array_flip([
                    'report_header',
                    'report_footer',
                    'contact_email',
                    'accent_color',
                    'logo_path',
                ])));
                $this->relationships->recordAudit($agency, $actor, AgencyAuditEventType::BRANDING_CHANGED, 'agency', $agency->id, [
                    'fields' => array_keys(array_filter($snapshot, fn ($value) => $value !== null)),
                ]);
                break;
        }

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function assertNoProviderCredentials(array $settings): void
    {
        $flat = str(json_encode($settings))->lower()->toString();
        foreach (self::FORBIDDEN_SETTING_KEYS as $key) {
            if (str_contains($flat, $key)) {
                throw new InvalidArgumentException(__('Template settings may not include provider credentials.'));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function assertNoLocationIdentities(array $settings): void
    {
        $flat = json_encode($settings);
        if (str_contains((string) $flat, 'location_id')
            || str_contains((string) $flat, 'place_id')
            || str_contains((string) $flat, 'external_location')) {
            throw new InvalidArgumentException(__('Template settings may not include location-specific identities.'));
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function normalizeAutonomySettings(array $settings): array
    {
        $policies = [];
        $validModes = array_keys(GreplioAutonomyMode::options());
        foreach ($settings['policies'] ?? [] as $policy) {
            $actionType = (string) ($policy['action_type'] ?? '');
            if ($actionType === '' || ! in_array((string) ($policy['mode'] ?? ''), $validModes, true)) {
                throw new InvalidArgumentException(__('Invalid autonomy policy in template.'));
            }
            $policies[] = [
                'action_type' => $actionType,
                'mode' => (string) $policy['mode'],
                'enabled' => (bool) ($policy['enabled'] ?? true),
                'limits' => $policy['limits'] ?? [],
            ];
        }

        return ['policies' => $policies];
    }
}
