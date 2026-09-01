<?php

namespace App\Filament\Agency\Pages;

use App\Constants\ManagementTemplateType;
use App\Models\ManagementTemplate;
use App\Models\Tenant;
use App\Services\Greplio\Agency\AgencyAccessService;
use App\Services\Greplio\Agency\ManagementTemplateService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 16A — versioned management templates with apply-snapshot semantics.
 */
class AgencyTemplates extends Page implements HasActions
{
    use InteractsWithActions;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Agency Management';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.agency.pages.agency-templates';

    public string $templateName = '';

    public string $templateType = ManagementTemplateType::AUTONOMY;

    public string $templateSettingsJson = '{}';

    /** @var array<int, int> */
    public array $applyTargets = [];

    public bool $confirmExternalAutonomy = false;

    /** @var array<string, mixed>|null */
    public ?array $previewRows = null;

    public static function getNavigationLabel(): string
    {
        return __('Templates');
    }

    public function getTitle(): string
    {
        return __('Management Templates');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Reusable defaults for autonomy, review growth, operations, reporting, and branding. Apply is a snapshot; client overrides stay authoritative. No provider credentials are ever copied.');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;

        return $agency !== null && app(AgencyAccessService::class)->canManage($user, $agency);
    }

    /**
     * @return array<string, mixed>
     */
    public function templates(): array
    {
        $user = auth()->user();
        $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
        if ($agency === null) {
            return ['templates' => [], 'clients' => []];
        }

        $templates = ManagementTemplate::query()
            ->where('agency_id', $agency->id)
            ->orderByDesc('id')
            ->get();
        $clients = Tenant::query()
            ->whereIn('id', app(AgencyAccessService::class)->authorizedTenantIds($user, $agency))
            ->orderBy('name')
            ->get(['id', 'name', 'uuid']);

        return [
            'templates' => $templates->map(fn (ManagementTemplate $row): array => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'type' => $row->template_type,
                'version' => (int) $row->version,
                'active' => (bool) $row->is_active,
                'settings' => $row->settings ?? [],
            ])->all(),
            'clients' => $clients->map(fn (Tenant $tenant): array => [
                'id' => (int) $tenant->id,
                'name' => (string) $tenant->name,
            ])->all(),
        ];
    }

    public function createTemplateAction(): Action
    {
        return Action::make('createTemplate')
            ->label(__('Create template'))
            ->action(function (): void {
                $user = auth()->user();
                $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
                if ($agency === null || $user === null || trim($this->templateName) === '') {
                    Notification::make()->title(__('A template name is required.'))->danger()->send();

                    return;
                }

                try {
                    $settings = json_decode($this->templateSettingsJson, true, 512, JSON_THROW_ON_ERROR);
                    app(ManagementTemplateService::class)->createTemplate(
                        $agency,
                        $user,
                        trim($this->templateName),
                        $this->templateType,
                        is_array($settings) ? $settings : [],
                    );
                    $this->reset(['templateName', 'templateType', 'templateSettingsJson']);
                    Notification::make()->title(__('Template created.'))->success()->send();
                } catch (\Throwable $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                }
            });
    }

    public function previewApplyAction(): Action
    {
        return Action::make('previewApply')
            ->label(__('Preview application'))
            ->action(function (array $arguments): void {
                $user = auth()->user();
                $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
                $template = ManagementTemplate::query()->find((int) ($arguments['template_id'] ?? 0));
                if ($agency === null || $user === null || $template === null) {
                    return;
                }

                $this->previewRows = app(ManagementTemplateService::class)->preview(
                    $template,
                    $agency,
                    $user,
                    $this->applyTargets,
                );
            });
    }

    public function applyTemplateAction(): Action
    {
        return Action::make('applyTemplate')
            ->label(__('Apply template'))
            ->color('primary')
            ->action(function (array $arguments): void {
                $user = auth()->user();
                $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
                $template = ManagementTemplate::query()->find((int) ($arguments['template_id'] ?? 0));
                if ($agency === null || $user === null || $template === null) {
                    return;
                }

                try {
                    $results = app(ManagementTemplateService::class)->applySnapshot(
                        $template,
                        $agency,
                        $user,
                        $this->applyTargets,
                        $this->confirmExternalAutonomy,
                    );
                    $applied = count(array_filter($results, fn (array $row): bool => $row['applied']));
                    $blocked = count(array_filter($results, fn (array $row): bool => $row['blocked']));
                    $this->reset(['applyTargets', 'confirmExternalAutonomy', 'previewRows']);
                    Notification::make()
                        ->title(__('Template applied to :applied client(s).', ['applied' => $applied]))
                        ->body($blocked > 0 ? __(':blocked target(s) were blocked by authorization.', ['blocked' => $blocked]) : null)
                        ->success()
                        ->send();
                } catch (\Throwable $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                }
            });
    }
}
