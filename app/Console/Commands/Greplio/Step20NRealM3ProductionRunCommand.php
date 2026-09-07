<?php

namespace App\Console\Commands\Greplio;

use App\Constants\GreplioAiTask;
use App\Constants\LocationStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GoogleContentManagerPreparationService;
use App\Services\Greplio\GooglePostCopyContextBuilder;
use App\Services\Greplio\GooglePostCopyValidator;
use App\Services\Greplio\GreplioCanonicalM3PostImageService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Step 20N — canonical M.3 real multi-location Google Post production run.
 *
 * Thin operator command that invokes the SAME canonical Greplio services as
 * normal automated post preparation (authorization, copy context, real text
 * provider, copy validation, canonical draft persistence, canonical
 * scheduling) and then the canonical Step 20M.3 theme-first image path
 * (GreplioCanonicalM3PostImageService). Nothing is published; every post
 * stays Draft/Pending Approval. A rerun is idempotent via the persisted
 * STEP20N marker.
 */
class Step20NRealM3ProductionRunCommand extends Command
{
    public const MARKER = 'STEP20N_REAL_M3_PRODUCTION_20260907';

    public const STEP = 'step20n_real_m3_production_run';

    protected $signature = 'greplio:step20n-real-m3-production-run
                            {email=tomtoe6600@gmail.com : Exact user email}
                            {--dry-run : Plan without AI calls or writes}
                            {--skip-images : Persist drafts only (no canonical M.3 image run)}';

    protected $description = 'Step 20N canonical M.3 real multi-location Google Post production run (internal, never publishes)';

    private int $textCalls = 0;

    private int $themeCalls = 0;

    private int $imageCalls = 0;

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly GreplioAiRouter $router,
        private readonly GooglePostCopyContextBuilder $contextBuilder,
        private readonly GooglePostCopyValidator $validator,
        private readonly GreplioCanonicalM3PostImageService $canonicalImageService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();
        if ($user === null) {
            $this->error('USER_NOT_FOUND '.$this->argument('email'));

            return self::FAILURE;
        }

        $tenants = $user->tenants;
        $this->line('USER_FOUND: YES');
        $this->line('USER_ID: '.$user->id);
        $this->line('USER_EMAIL: '.$user->email);
        foreach ($tenants as $tenant) {
            /** @var Tenant $tenant */
            $this->line('TENANT: id='.$tenant->id.' uuid='.$tenant->uuid);
        }

        $locations = $this->authorizedActiveLocations($user);
        $this->line('ACTIVE_AUTHORIZED_LOCATIONS: '.$locations->count());
        foreach ($locations as $location) {
            $this->line('  - '.$location->id.' | '.$location->name.' | tenant '.$location->tenant_id.' | '.$this->locationSummary($location));
        }

        if ((bool) $this->option('dry-run')) {
            return $this->dryRun($locations);
        }

        $this->archiveHistoricalExperiments($locations);

        return $this->runPipeline($user, $locations);
    }

    /**
     * @return Collection<int, Location>
     */
    private function authorizedActiveLocations(User $user): Collection
    {
        $locations = collect();
        foreach ($user->tenants as $tenant) {
            /** @var Tenant $tenant */
            if (! $this->locationAccess->canViewAllLocations($user, $tenant)) {
                continue;
            }
            $locations = $locations->merge(
                Location::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('status', LocationStatus::ACTIVE)
                    ->orderBy('id')
                    ->get(),
            );
        }

        return $locations->unique('id')->values();
    }

    private function locationSummary(Location $location): string
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('location_id', $location->id)
            ->latest('id')
            ->first();

        return 'category='.($snapshot?->primary_category ?? 'n/a').' tz='.($location->timezone ?: 'n/a');
    }

    /**
     * @param  Collection<int, Location>  $locations
     */
    private function dryRun(Collection $locations): int
    {
        foreach ($locations as $index => $location) {
            /** @var Location $location */
            $existing = $this->markerPostFor($location);
            if ($existing !== null) {
                $this->line('== '.$location->id.' '.$location->name.' already_prepared post '.$existing->id);

                continue;
            }
            $candidates = $this->freshCandidatesFor($location);
            $this->line('== '.$location->id.' '.$location->name.' would_prepare');
            foreach ($candidates as $candidate) {
                $this->line('   candidate '.$candidate->id.' | '.Str::limit((string) $candidate->title, 90));
            }
            $this->line('   scheduled '.$this->nextScheduledFor($location, $index)->toDateTimeString());
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Location>  $locations
     */
    private function archiveHistoricalExperiments(Collection $locations): int
    {
        $archived = 0;
        foreach ($locations as $location) {
            /** @var Location $location */
            $rows = LocationSeoSuggestion::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->whereIn('publish_status', [
                    BundleGooglePostPublisher::STATUS_DRAFT,
                    BundleGooglePostPublisher::STATUS_READY,
                    BundleGooglePostPublisher::STATUS_SCHEDULED,
                    BundleGooglePostPublisher::STATUS_SUBMITTED,
                    BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE,
                ])
                ->where(function ($query): void {
                    $query->where('metadata->pilot->marker', 'like', 'STEP20%')
                        ->orWhereBetween('id', [4207, 4211]);
                })
                ->where('metadata->pilot->marker', '!=', self::MARKER)
                ->get();

            foreach ($rows as $row) {
                $metadata = is_array($row->metadata) ? $row->metadata : [];
                $metadata[self::STEP.'.archived'] = [
                    'archived_at' => now()->toDateTimeString(),
                    'previous_publish_status' => $row->publish_status,
                    'reason' => 'historical_experiment_cleanup',
                ];
                $row->forceFill([
                    'publish_status' => BundleGooglePostPublisher::STATUS_ARCHIVED,
                    'metadata' => $metadata,
                ])->save();
                $archived++;
            }
        }
        $this->info('HISTORICAL_EXPERIMENTAL_POSTS_ARCHIVED: '.$archived);

        return $archived;
    }

    /**
     * @param  Collection<int, Location>  $locations
     */
    private function runPipeline(User $user, Collection $locations): int
    {
        $created = [];
        $existingCount = 0;

        foreach ($locations as $index => $location) {
            /** @var Location $location */
            $this->line('== LOCATION '.$location->id.' '.$location->name);
            $existing = $this->markerPostFor($location);
            if ($existing !== null) {
                $this->line('  already_prepared post '.$existing->id);
                $existingCount++;

                continue;
            }

            $post = $this->preparePost($user, $location, $index);
            if ($post === null) {
                $this->line('  no_valid_post_after_max_text_attempts');

                continue;
            }
            $created[] = (int) $post->id;
            $this->line('  created post '.$post->id.' | text_provider='.$post->ai_provider.' | model='.$post->ai_model.' | lang='.$post->language_code.' | scheduled='.($post->scheduled_for !== null ? Carbon::parse((string) $post->scheduled_for)->toDateTimeString() : 'null'));
        }

        $this->info('NEW_POSTS_CREATED: '.count($created).' (existing marker posts: '.$existingCount.')');
        $this->info('REAL_TEXT_AI_CALLS: '.$this->textCalls);

        $imageResults = [];
        if ($created !== [] && ! (bool) $this->option('skip-images')) {
            $this->line('IMAGE_RUN: starting canonical Step20M.3 theme-first image pipeline for posts '.implode(',', $created));
            foreach ($created as $postId) {
                $post = LocationSeoSuggestion::query()->with('location')->find($postId);
                if ($post === null) {
                    continue;
                }
                /** @var Location|null $postLocation */
                $postLocation = $post->location;
                $tenant = Tenant::query()->find($post->tenant_id);
                $result = $this->canonicalImageService->prepare($post, $tenant);
                $this->themeCalls += (int) ($result['theme_calls'] ?? 0);
                $this->imageCalls += (int) ($result['attempts'] ?? 0);
                $imageResults[] = $result;
                $this->line('  image post '.$result['post_id'].' | '.($postLocation?->name ?? '').' | status='.$result['status'].' | theme='.($result['primary_post_theme'] ?? 'n/a').' | attempts='.$result['attempts'].' | '.(string) ($result['reason'] ?? ''));
            }
            $this->info('REAL_THEME_TEXT_CALLS: '.$this->themeCalls);
            $this->info('REAL_GPT_IMAGE_2_CALLS: '.$this->imageCalls);
        }

        $markerCount = LocationSeoSuggestion::query()
            ->where('tenant_id', $locations->first()?->tenant_id ?? 2)
            ->where('metadata->pilot->marker', self::MARKER)
            ->count();
        $this->info('IDEMPOTENCE: marker '.self::MARKER.' rows='.$markerCount);

        return self::SUCCESS;
    }

    private function markerPostFor(Location $location): ?LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('metadata->pilot->marker', self::MARKER)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array<int, LocationSeoSuggestion>
     */
    private function freshCandidatesFor(Location $location): array
    {
        $consumed = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_DRAFT,
                BundleGooglePostPublisher::STATUS_READY,
                BundleGooglePostPublisher::STATUS_SCHEDULED,
                BundleGooglePostPublisher::STATUS_SUBMITTED,
                BundleGooglePostPublisher::STATUS_PUBLISHED,
            ])
            ->whereNotNull('post_source_record_id')
            ->pluck('post_source_record_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $pilotSourceIds = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('metadata->pilot->marker', 'like', 'STEP20%')
            ->get()
            ->map(fn (LocationSeoSuggestion $post): ?int => data_get($post->metadata, 'pilot.candidate_id'))
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $recentTitles = $this->recentTitleFingerprints($location);
        $found = [];
        $candidates = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('suggestion_type', ['google_post', 'review_driven_content', 'event_post_draft', 'seasonal_content'])
            ->where('status', 'suggested')
            ->whereNull('publish_status')
            ->orderByDesc('id')
            ->get()
            ->sortByDesc(fn (LocationSeoSuggestion $candidate): int => $this->candidatePreference((string) $candidate->title))
            ->values();

        foreach ($candidates as $candidate) {
            if (count($found) >= 2) {
                break;
            }
            if (in_array((int) $candidate->id, $consumed, true)
                || in_array((int) $candidate->id, $pilotSourceIds, true)
                || in_array((int) $candidate->id, array_map(fn (LocationSeoSuggestion $c): int => (int) $c->id, $found), true)
                || $this->isNearDuplicateTitle((string) $candidate->title, $recentTitles)) {
                continue;
            }
            $found[] = $candidate;
        }

        return $found;
    }

    /**
     * Prefer genuinely useful non-conditional topics (service/experience/
     * feedback/visit/profile/local) over date-conditional menu features when
     * selecting the fresh candidate. Deterministic; not per-location
     * hard-coding.
     */
    private function candidatePreference(string $title): int
    {
        $lower = mb_strtolower($title);
        $conditional = ['conditional', 'coffee day', 'world food day', 'menu', 'food-focused', 'drink', 'condiționată', 'condiționat', 'cafelei', 'alimentației', 'preparate'];
        foreach ($conditional as $needle) {
            if (str_contains($lower, $needle)) {
                return 0;
            }
        }
        $intro = ['primul', 'prima', 'first', 'relans', 'lans', 'restart', 'inactive', 'cadence', 'prezență', 'prezenta', 'welcome', 'bun venit', 'revenire'];
        foreach ($intro as $needle) {
            if (str_contains($lower, $needle)) {
                return 1;
            }
        }
        $useful = ['service', 'feedback', 'experience', 'visit', 'planning', 'atmosphere', 'profile', 'local', 'mesaj', 'postare', 'actualizare', 'informații', 'informaţii'];
        foreach ($useful as $needle) {
            if (str_contains($lower, $needle)) {
                return 3;
            }
        }

        return 2;
    }

    /**
     * @param  array<int, string>  $fingerprints
     */
    private function isNearDuplicateTitle(string $title, array $fingerprints): bool
    {
        $tokens = $this->tokens($title);
        if ($tokens === []) {
            return false;
        }
        foreach ($fingerprints as $fingerprint) {
            $other = json_decode((string) $fingerprint, true);
            if (! is_array($other)) {
                continue;
            }
            $intersection = count(array_intersect($tokens, $other));
            $union = count(array_unique(array_merge($tokens, $other)));
            if ($union > 0 && ($intersection / $union) >= 0.58) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function recentTitleFingerprints(Location $location): array
    {
        $titles = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('title')
            ->where(function ($query): void {
                $query->whereNotNull('publish_status')
                    ->orWhere('metadata->pilot->marker', 'like', 'STEP20%');
            })
            ->orderByDesc('id')
            ->limit(120)
            ->pluck('title')
            ->map(fn (mixed $title): string => (string) $title);

        return $titles->map(fn (string $title): string => json_encode($this->tokens($title)))->values()->all();
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $text): array
    {
        $words = preg_split('/[\s\p{P}]+/u', mb_strtolower($text)) ?: [];

        return array_values(array_filter(array_map('trim', $words), fn (string $word): bool => $word !== '' && mb_strlen($word) > 2));
    }

    private function nextScheduledFor(Location $location, int $index): Carbon
    {
        $taken = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_DRAFT,
                BundleGooglePostPublisher::STATUS_SCHEDULED,
                BundleGooglePostPublisher::STATUS_SUBMITTED,
            ])
            ->whereNotNull('scheduled_for')
            ->pluck('scheduled_for')
            ->map(fn (mixed $date): string => Carbon::parse((string) $date)->format('Y-m-d'))
            ->all();

        $date = Carbon::now()->startOfDay()->addDays(2 + $index);
        $guard = 0;
        while (in_array($date->format('Y-m-d'), $taken, true) && $guard < 14) {
            $date->addDay();
            $guard++;
        }

        return $date->addHours(9);
    }

    private function preparePost(User $user, Location $location, int $index): ?LocationSeoSuggestion
    {
        $candidates = $this->freshCandidatesFor($location);
        $attempts = min(2, count($candidates));
        $lastValidationErrors = [];

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $candidate = $candidates[$attempt];
            $context = $this->contextBuilder->build($candidate);
            $language = $this->languageFor($location, $candidate, $context);
            if ($this->groundingIsTooThin($context, $candidate)) {
                $lastValidationErrors = ['insufficient_grounding'];

                continue;
            }

            $result = $this->runText($location, $candidate, $language, $context);
            if ($result === null) {
                $lastValidationErrors = ['text_ai_failed'];

                continue;
            }
            $text = $this->extractText($result);
            $capabilities = is_array($context['approved_capabilities'] ?? null) ? $context['approved_capabilities'] : [];
            $validation = $this->validator->sanitizeAndValidate($text, $language, $capabilities, $this->contextBuilder);
            if (! $validation['ok']) {
                $lastValidationErrors = $validation['errors'];
                Log::warning('greplio.step20n.validation_failed', [
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'candidate_id' => (int) $candidate->id,
                    'errors' => $validation['errors'],
                ]);

                continue;
            }

            return $this->persistDraft($user, $location, $candidate, $validation['text'], $language, $context, $result, $this->nextScheduledFor($location, $index), $attempt + 1);
        }

        $this->line('  text_failed errors='.implode(',', $lastValidationErrors ?: ['none']));

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function runText(Location $location, LocationSeoSuggestion $candidate, string $language, array $context): ?GreplioAiResult
    {
        $this->textCalls++;

        try {
            return $this->router->run(
                GreplioAiTask::GOOGLE_POST_COPY,
                [
                    'system' => $this->systemPrompt($language),
                    'messages' => [[
                        'role' => 'user',
                        'content' => json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ]],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'google_post_copy',
                    'schema' => $this->responseSchema(),
                    'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.google_post_copy.max_output_tokens', 2000),
                ],
            );
        } catch (\Throwable $exception) {
            $this->line('  text_ai_failed '.$exception->getMessage());
            Log::warning('greplio.step20n.text_failed', [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'candidate_id' => (int) $candidate->id,
                'error' => Str::limit($exception->getMessage(), 300),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function languageFor(Location $location, LocationSeoSuggestion $candidate, array $context): string
    {
        if (filled($candidate->language_code)) {
            return (string) $candidate->language_code;
        }
        $contextLanguage = data_get($context, 'post.language');

        return is_string($contextLanguage) && filled($contextLanguage)
            ? $contextLanguage
            : $this->contextBuilder->languageFor($location);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function groundingIsTooThin(array $context, LocationSeoSuggestion $candidate): bool
    {
        $pieces = [
            $candidate->title,
            $candidate->summary,
            $candidate->suggested_post_text,
            $candidate->reason,
            is_array($candidate->evidence) ? json_encode($candidate->evidence) : null,
            data_get($context, 'location.name'),
            data_get($context, 'business_type'),
            data_get($context, 'business_profile.description'),
            data_get($context, 'approved_business_facts.notes'),
            data_get($context, 'customer_idea.content'),
            data_get($context, 'greplio_suggestion.recommendation'),
        ];
        $grounding = trim(implode(' ', array_values(array_filter(
            $pieces,
            fn (mixed $value): bool => is_string($value) && filled($value),
        ))));

        return mb_strlen($grounding) < 20;
    }

    private function systemPrompt(string $language): string
    {
        return <<<PROMPT
You write one short, specific Google Business Profile post for a local
business. Return ONLY a JSON object matching the schema (single field
"post_text").

Rules:
- Ground EVERY statement strictly in the supplied context: the selected
  content candidate, customer idea, approved business facts, review themes
  (aggregated only), official profile data, business type, and brand voice.
- Do NOT invent services, offers, prices, discounts, opening hours, events,
  staff, credentials, availability, guarantees, amenities, locations, or
  claims.
- Do NOT quote or paraphrase individual reviews as testimonials. Review
  evidence may only be used as general, anonymized context.
- If a fact is uncertain or absent, omit it.
- Do NOT use transactional action phrases ("Reserve your table", "Book now",
  "Order today", "Buy tickets", "Sign up", "Shop now") unless
  approved_capabilities explicitly lists that capability.
- Do NOT suggest a call to action or include any URL.
- Keep the post under 1500 characters, natural, specific, and customer-safe.
- Write in the language code "{$language}" (e.g. ro = Romanian, en = English)
  using the location's business language when supplied.
- Google posts are never auto-published; a human always reviews.
PROMPT;
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['post_text'],
            'properties' => [
                'post_text' => ['type' => 'string'],
            ],
        ];
    }

    private function extractText(GreplioAiResult $result): string
    {
        $structured = $result->structured;
        if (is_array($structured) && isset($structured['post_text']) && is_string($structured['post_text'])) {
            return $structured['post_text'];
        }
        $decoded = json_decode($result->content, true);
        if (is_array($decoded) && isset($decoded['post_text']) && is_string($decoded['post_text'])) {
            return $decoded['post_text'];
        }

        return trim($result->content);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function persistDraft(
        User $user,
        Location $location,
        LocationSeoSuggestion $candidate,
        string $text,
        string $language,
        array $context,
        GreplioAiResult $result,
        Carbon $scheduledFor,
        int $textAttempts,
    ): LocationSeoSuggestion {
        $inputHash = hash('sha256', json_encode($context));

        return LocationSeoSuggestion::create([
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'title' => (string) $candidate->title,
            'summary' => (string) ($candidate->summary ?: $candidate->title),
            'suggested_post_text' => $text,
            'post_source' => 'profile_opportunity',
            'post_source_record_id' => (int) $candidate->id,
            'post_type' => (string) ($candidate->post_type ?: 'update'),
            'language_code' => $language,
            'publish_status' => BundleGooglePostPublisher::STATUS_DRAFT,
            'scheduled_for' => $scheduledFor,
            'generated_at' => now(),
            'ai_provider' => $result->provider,
            'ai_model' => $result->model,
            'prompt_version' => GoogleContentManagerPreparationService::PROMPT_VERSION,
            'input_hash' => $inputHash,
            'metadata' => [
                'pilot' => [
                    'marker' => self::MARKER,
                    'step' => self::STEP,
                    'created_by_user_id' => (int) $user->id,
                    'created_by_email' => $user->email,
                    'created_at' => now()->toDateTimeString(),
                    'candidate_id' => (int) $candidate->id,
                    'text_attempts' => $textAttempts,
                ],
                'manager' => [
                    'prepared_by' => GoogleContentManagerPreparationService::PREPARED_BY,
                    'manager_step' => GoogleContentManagerPreparationService::MANAGER_STEP,
                    'prompt_version' => GoogleContentManagerPreparationService::PROMPT_VERSION,
                    'pilot_marker' => self::MARKER,
                    'decision_reason' => self::STEP,
                    'candidate_type' => $candidate->suggestion_type,
                    'candidate_id' => (int) $candidate->id,
                    'language' => $language,
                    'prepared_at' => now()->toDateTimeString(),
                    'protocol' => $result->protocol,
                    'task' => GreplioAiTask::GOOGLE_POST_COPY,
                    'input_tokens' => $result->inputTokens,
                    'output_tokens' => $result->outputTokens,
                    'reasoning_tokens' => $result->reasoningTokens,
                    'latency_ms' => (int) round($result->latencyMs ?? 0),
                    'request_id' => $result->requestId,
                ],
                'source_snapshot' => [
                    'candidate_title' => (string) $candidate->title,
                    'candidate_reason' => $candidate->reason,
                    'candidate_evidence' => $candidate->evidence,
                    'approved_business_facts' => data_get($context, 'approved_business_facts'),
                    'brand_voice' => data_get($context, 'brand_voice'),
                ],
            ],
        ]);
    }
}
