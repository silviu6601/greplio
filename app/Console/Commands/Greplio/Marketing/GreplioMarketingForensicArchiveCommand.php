<?php

namespace App\Console\Commands\Greplio\Marketing;

use App\Constants\GreplioAiTask;
use App\Constants\MarketingPlatform;
use App\Models\MarketingContentPillar;
use App\Models\MarketingForbiddenClaim;
use App\Models\MarketingProductFact;
use App\Models\MarketingSetting;
use App\Services\Greplio\Marketing\MarketingAntiRepetitionService;
use App\Services\Greplio\Marketing\MarketingAutomationPlanner;
use App\Services\Greplio\Marketing\MarketingClaimValidator;
use App\Services\Greplio\Marketing\MarketingCostGuard;
use App\Services\Greplio\Marketing\MarketingSocialContentGenerator;
use App\Services\Greplio\ReviewBundleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Read-only forensic artifact for Greplio corporate marketing.
 *
 * Makes zero AI calls and zero bundle.social calls: everything is copied from
 * the repository or read from the database.
 */
class GreplioMarketingForensicArchiveCommand extends Command
{
    protected $signature = 'greplio:marketing:forensic-archive';

    protected $description = 'Build the Greplio marketing forensic ZIP (read-only, 0 provider calls)';

    public function handle(): int
    {
        $id = 'greplio-marketing-forensic-'.now()->format('Ymd-His');
        $root = storage_path('app/private/greplio/marketing-forensics/'.$id);

        File::deleteDirectory($root);

        foreach ([
            'architecture', 'data-model', 'admin-ui', 'approved-facts', 'claim-validation',
            'ai-router', 'social-generation', 'image-generation', 'bundle-social', 'webhook',
            'blog', 'automation', 'anti-repetition', 'analytics', 'cost-guards',
            'screenshots', 'tests', 'docs', 'evidence',
        ] as $directory) {
            File::makeDirectory($root.'/'.$directory, 0755, true);
        }

        $this->copyFiles($root.'/architecture', [
            'docs/marketing.md',
        ]);

        $this->copyFiles($root.'/data-model', [
            'database/migrations/2026_09_30_120000_create_greplio_marketing_tables.php',
            'database/seeders/MarketingDefaultsSeeder.php',
        ]);
        $this->copyFiles($root.'/data-model/models', $this->globFiles('app/Models/Marketing*.php'));
        $this->copyFiles($root.'/data-model/enums', $this->globFiles('app/Constants/Marketing*.php'));

        $this->copyFiles($root.'/admin-ui', $this->globFiles('app/Filament/Admin/Pages/Marketing/*.php'));
        $this->copyFiles($root.'/admin-ui', $this->globFiles('app/Filament/Admin/Resources/Marketing*/**/*.php'));
        $this->copyFiles($root.'/admin-ui/views', $this->globFiles('resources/views/filament/admin/pages/marketing/*.blade.php'));

        $this->copyFiles($root.'/claim-validation', [
            'app/Services/Greplio/Marketing/MarketingClaimValidator.php',
        ]);
        $this->copyFiles($root.'/ai-router', [
            'app/Constants/GreplioAiTask.php',
            'app/Services/Greplio/Ai/GreplioAiRouter.php',
            'app/Services/Greplio/Marketing/MarketingAiGateway.php',
            'app/Services/Greplio/Marketing/MarketingReferenceData.php',
        ]);
        $this->copyFiles($root.'/social-generation', [
            'app/Services/Greplio/Marketing/MarketingSocialContentGenerator.php',
            'app/Services/Greplio/Marketing/MarketingPlatformVariantBuilder.php',
        ]);
        $this->copyFiles($root.'/image-generation', [
            'app/Services/Greplio/Marketing/MarketingImageGenerator.php',
        ]);
        $this->copyFiles($root.'/bundle-social', [
            'app/Services/Greplio/Marketing/MarketingBundleSocialService.php',
            'app/Services/Greplio/BundleSocial/BundleSocialPostClient.php',
        ]);
        $this->copyFiles($root.'/webhook', [
            'app/Http/Controllers/Greplio/MarketingBundleSocialWebhookController.php',
            'app/Jobs/Greplio/ProcessMarketingWebhookJob.php',
            'app/Services/Greplio/Marketing/MarketingWebhookSignature.php',
        ]);
        $this->copyFiles($root.'/blog', [
            'app/Services/Greplio/Marketing/MarketingBlogContentGenerator.php',
        ]);
        $this->copyFiles($root.'/automation', [
            'app/Services/Greplio/Marketing/MarketingAutomationPlanner.php',
            'app/Jobs/Greplio/GenerateMarketingSocialPostJob.php',
            'app/Jobs/Greplio/GenerateMarketingBlogPostJob.php',
            'app/Jobs/Greplio/PublishMarketingPostJob.php',
        ]);
        $this->copyFiles($root.'/anti-repetition', [
            'app/Services/Greplio/Marketing/MarketingAntiRepetitionService.php',
        ]);
        $this->copyFiles($root.'/analytics', [
            'app/Jobs/Greplio/SyncMarketingAnalyticsJob.php',
        ]);
        $this->copyFiles($root.'/cost-guards', [
            'app/Services/Greplio/Marketing/MarketingCostGuard.php',
        ]);
        $this->copyFiles($root.'/tests', $this->globFiles('tests/Feature/Marketing*.php'));
        $this->copyFiles($root.'/tests', ['tests/browser-qa/marketing-admin-audit.mjs']);
        $this->copyFiles($root.'/docs', ['docs/marketing.md', 'review.txt']);

        $this->copyScreenshots($root.'/screenshots');
        $this->writeEvidence($root);
        $this->writeSourceState($root);

        $zipPath = $root.'/'.$id.'.zip';
        $this->zip($root, $zipPath, $id);

        $scan = $this->secretScan($root);
        File::put($root.'/evidence/secret-scan.json', json_encode($scan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Rebuild the ZIP so the freshly written evidence is included.
        File::delete($zipPath);
        $this->zip($root, $zipPath, $id);

        $this->line('ARTIFACT_PATH='.$zipPath);
        $this->line('ARTIFACT_URL='.url('/admin/marketing/forensic-archive'));
        $this->line('SHA256='.hash_file('sha256', $zipPath));
        $this->line('SECRET_SCAN='.($scan['passed'] ? 'PASS' : 'FAIL'));
        $this->line('FILES='.$this->countFiles($root));

        return $scan['passed'] ? self::SUCCESS : self::FAILURE;
    }

    private function writeEvidence(string $root): void
    {
        $settings = MarketingSetting::current();

        File::put($root.'/evidence/bundle-social-contract.md', $this->bundleSocialContract());

        File::put($root.'/approved-facts/approved-facts.json', json_encode(
            MarketingProductFact::query()->orderBy('id')->get(['key', 'fact', 'source', 'enabled'])->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        File::put($root.'/claim-validation/forbidden-claims.json', json_encode(
            MarketingForbiddenClaim::query()->orderBy('id')->get(['key', 'claim', 'reason', 'enabled'])->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        File::put($root.'/architecture/content-pillars.json', json_encode(
            MarketingContentPillar::query()->orderBy('sort')->get(['key', 'name', 'description', 'weight', 'enabled'])->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        File::put($root.'/ai-router/marketing-tasks.json', json_encode([
            'tasks' => GreplioAiTask::marketing(),
            'budgets' => collect(GreplioAiTask::marketing())
                ->mapWithKeys(fn (string $task): array => [$task => config("services.greplio.ai_manager.tasks.{$task}", [])])
                ->all(),
            'text_provider_config' => [
                'provider' => config('services.greplio.marketing.text.provider') ?: config('services.greplio.ai_manager.provider'),
                'model_configured' => filled(config('services.greplio.marketing.text.model')),
                'fallback_configured' => filled(config('services.greplio.marketing.text.fallback_provider')),
            ],
            'social_response_schema' => app(MarketingSocialContentGenerator::class)->responseSchema(['LINKEDIN', 'FACEBOOK']),
            'claim_validation_schema' => MarketingClaimValidator::responseSchema(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        File::put($root.'/social-generation/platform-capabilities.json', json_encode(
            collect(MarketingPlatform::cases())->map(fn (MarketingPlatform $platform): array => [
                'platform' => $platform->value,
                'bundle_social_type' => $platform->bundlePlatform(),
                'requires_media' => $platform->requiresMedia(),
                'text_limit' => $platform->textLimit(),
                'supports_first_comment' => $platform->supportsFirstComment(),
                'hashtag_guidance' => $platform->hashtagGuidance(),
            ])->all(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        $planner = app(MarketingAutomationPlanner::class);

        File::put($root.'/automation/automation-state.json', json_encode([
            'social_automation_enabled' => (bool) $settings->social_automation_enabled,
            'blog_automation_enabled' => (bool) $settings->blog_automation_enabled,
            'automation_paused' => (bool) $settings->automation_paused,
            'social_frequency_days' => (int) $settings->social_frequency_days,
            'blog_frequency_days' => (int) $settings->blog_frequency_days,
            'approval_mode' => $settings->social_approval_mode,
            'blog_approval_mode' => $settings->blog_approval_mode,
            'timezone' => $settings->resolvedTimezone(),
            'next_social_due_utc' => $planner->socialDueAt($settings)->toIso8601ZuluString('millisecond'),
            'next_blog_due_utc' => $planner->blogDueAt($settings)->toIso8601ZuluString('millisecond'),
            'external_write_gate_open' => (bool) config('services.greplio.external_writes.enabled', false),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        File::put($root.'/cost-guards/usage.json', json_encode(
            app(MarketingCostGuard::class)->usage(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        File::put($root.'/anti-repetition/similarity-proof.json', json_encode([
            'threshold' => (float) config('services.greplio.marketing.duplicate_similarity_threshold', 0.7),
            'identical_topic_detected' => app(MarketingAntiRepetitionService::class)
                ->isDuplicate('Why review reply drafts still need human judgment', ['Why review reply drafts still need human judgment']),
            'distinct_topic_allowed' => ! app(MarketingAntiRepetitionService::class)
                ->isDuplicate('How multi-location teams spot customer problems earlier', ['Why review reply drafts still need human judgment']),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        File::put($root.'/evidence/customer-data-isolation.md', $this->customerDataIsolation());
    }

    private function writeSourceState(string $root): void
    {
        File::put($root.'/evidence/source-state.json', json_encode([
            'head' => trim((string) shell_exec('git rev-parse HEAD')),
            'branch' => trim((string) shell_exec('git rev-parse --abbrev-ref HEAD')),
            'generated_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function bundleSocialContract(): string
    {
        return <<<'MD'
        # bundle.social contract used by Greplio corporate marketing

        Source: current bundle.social documentation (info.bundle.social, retrieved for this task).

        - Base URL: `https://api.bundle.social`, prefix `/api/v1`
        - Auth: header `x-api-key` (401 missing, 403 invalid key)
        - Create post: `POST /api/v1/post/` with `teamId`, `title`, `status` (`DRAFT`|`SCHEDULED`),
          `postDate` (UTC ISO-8601), `socialAccountTypes[]`, per-platform `data{}`, `referenceKey` (max 128, stable)
        - Drafts send `status: DRAFT` with an empty `postDate`
        - Media: `POST /api/v1/upload` (multipart, `teamId` + `file`) -> `{ id: "upload_..." }`,
          referenced from `data.<PLATFORM>.uploadIds[]`
        - First comments: `POST /api/v1/comment/` with `internalPostId` (never inside the post payload)
        - Lookup: `GET /api/v1/post/{id}`, recovery lookup `GET /api/v1/post/reference-key/{referenceKey}`
        - Update / delete / retry: `PATCH /api/v1/post/{id}`, `DELETE /api/v1/post/{id}`, `POST /api/v1/post/{id}/retry`
        - Analytics: `GET /api/v1/analytics/post?postId=...&platformType=...`
        - Health: `GET /api/v1/`
        - Connect flow: `POST /api/v1/social-account/create-portal-link` with `teamId`, `redirectUrl`,
          `socialAccountTypes[]` -> `{ "url": "https://bundle.social/connect?token=..." }`
        - Webhooks (organization level): `post.published` (status `POSTED`|`ERROR`), `comment.published`,
          `social-account.created|updated|deleted`, `team.*`; header `x-signature` = HMAC-SHA256 of the
          raw body; delivery retries 3x with exponential backoff and auto-disables after 7 failing days.
        - Remote lifecycle: `DRAFT -> SCHEDULED -> PROCESSING -> POSTED | RETRYING | ERROR | REVIEW`

        Greplio owns intent (what/where/when/approval) and audit; bundle.social owns OAuth, tokens and
        remote execution. Greplio never stores provider access tokens.
        MD;
    }

    private function customerDataIsolation(): string
    {
        return <<<'MD'
        # Customer data isolation proof

        1. Every marketing table is global: the migration
           `2026_09_30_120000_create_greplio_marketing_tables.php` contains no `tenant_id`,
           no `location_id` and no customer foreign keys. The only external key is
           `source_blog_post_id -> blog_posts`, which points at Greplio's own public blog.
        2. Generation inputs are assembled exclusively by `MarketingReferenceData`, which reads
           approved product facts, content pillars, forbidden claims, `marketing_settings` and
           recent Greplio marketing rows. It never reads reviews, customer issues, tenant reports,
           locations or customer metrics.
        3. `MarketingSocialContentGenerator`, `MarketingBlogContentGenerator` and
           `MarketingClaimValidator` receive only that packet.
        4. Tests create their own controlled fixtures (`MarketingTestCase`) and never seed a
           customer tenant into a generation prompt.
        MD;
    }

    /**
     * @param  array<int, string>  $relativePaths
     */
    private function copyFiles(string $destination, array $relativePaths): void
    {
        if ($relativePaths === []) {
            return;
        }

        File::ensureDirectoryExists($destination);

        foreach ($relativePaths as $relative) {
            $source = base_path($relative);

            if (! File::isFile($source)) {
                continue;
            }

            File::copy($source, rtrim($destination, '/').'/'.basename($relative));
        }
    }

    /**
     * @return array<int, string>
     */
    private function globFiles(string $pattern): array
    {
        return collect(File::glob(base_path($pattern), GLOB_BRACE) ?: [])
            ->map(static fn (string $absolute): string => ltrim(str_replace(base_path(), '', $absolute), '/'))
            ->values()
            ->all();
    }

    private function copyScreenshots(string $destination): void
    {
        $files = File::glob(base_path('.browser-qa/screenshots/marketing-*.png')) ?: [];

        if ($files === []) {
            return;
        }

        File::ensureDirectoryExists($destination);

        foreach ($files as $file) {
            File::copy($file, rtrim($destination, '/').'/'.basename($file));
        }

        $reports = File::glob(base_path('.browser-qa/reports/marketing-admin-audit-*.json')) ?: [];
        sort($reports);

        if ($reports !== []) {
            File::copy(end($reports), rtrim($destination, '/').'/browser-audit-report.json');
        }
    }

    /**
     * @return array{passed: bool, findings: array<int, array<string, string>>, scanned_files: int}
     */
    private function secretScan(string $root): array
    {
        $service = app(ReviewBundleService::class);
        $method = new \ReflectionMethod($service, 'scanContentForSecrets');
        $findings = [];
        $scanned = 0;

        foreach (File::allFiles($root) as $file) {
            if ($file->getExtension() === 'zip') {
                continue;
            }

            $scanned++;
            $result = $method->invoke($service, (string) File::get($file->getPathname()));

            if (! ($result['passed'] ?? true)) {
                foreach ($result['findings'] as $finding) {
                    $findings[] = ['file' => $file->getRelativePathname(), 'type' => $finding['type'] ?? 'unknown'];
                }
            }
        }

        return ['passed' => $findings === [], 'findings' => $findings, 'scanned_files' => $scanned];
    }

    private function zip(string $root, string $zipPath, string $id): void
    {
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach (File::allFiles($root) as $file) {
            if ($file->getExtension() === 'zip') {
                continue;
            }

            $zip->addFile($file->getPathname(), $id.'/'.$file->getRelativePathname());
        }

        $zip->close();
    }

    private function countFiles(string $root): int
    {
        return collect(File::allFiles($root))->filter(static fn ($file): bool => $file->getExtension() !== 'zip')->count();
    }
}
