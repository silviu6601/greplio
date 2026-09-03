<?php

namespace App\Console\Commands\Greplio;

use App\Constants\GreplioAiTask;
use App\Constants\LocationStatus;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GoogleContentManagerImagePreparationService;
use App\Services\Greplio\GoogleContentManagerPreparationService;
use App\Services\Greplio\GooglePostCopyContextBuilder;
use App\Services\Greplio\GooglePostCopyValidator;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Step 20C real multi-location post pilot.
 *
 * Bounded pilot for one real DEV customer account: resolves the user by
 * email, enumerates authorized ACTIVE locations, and prepares ONE internal
 * draft (copy + image) per location through the canonical Content Manager
 * pipeline (GreplioAiRouter + GooglePostCopyValidator +
 * GoogleContentManagerImagePreparationService). Nothing is published.
 *
 * Idempotence: every draft is tagged with a bounded pilot marker in its
 * metadata; re-running never creates a second identical set.
 */
class Step20CRealMultiLocationPilotCommand extends Command
{
    public const PILOT_MARKER = 'STEP20C_REAL_MULTILOCATION_PILOT_20260903';

    public const PILOT_STEP = 'step20c_real_multilocation_pilot';

    private string $marker = self::PILOT_MARKER;

    /**
     * Deterministic pilot candidates per location, chosen after auditing the
     * existing drafts/published posts so the pilot topic is not a
     * near-duplicate. Fallback generic selection is used for any location
     * not listed here.
     *
     * @var array<int, int>
     */
    private const PILOT_CANDIDATES = [
        9 => 3762, // Rooftop Bars NYC — review themes + visit expectations (distinct from Sunday brunch ready draft)
        10 => 3765, // Berăria Veche — service/atmosphere review themes (distinct from welcome/return ready draft)
        11 => 3283, // La Umbreluțe — profile presentation (distinct from experience/feedback draft)
        12 => 3773, // RoofTop at Exchange Place — hospitality + feedback (distinct from atmosphere restart draft)
        30 => 3508, // Dental Clinic Demo Postify — early-September oral-care local update (distinct from August post)
    ];

    protected $signature = 'greplio:step20c-real-multilocation-pilot
                            {email=tomtoe6600@gmail.com : Exact user email}
                            {--dry-run : List locations/candidates without AI calls or writes}
                            {--pilot-marker= : Override the idempotence marker for a fresh pilot run}';

    protected $description = 'Step 20C real multi-location Google Post draft pilot (internal only, never publishes)';

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly GreplioAiRouter $router,
        private readonly GooglePostCopyContextBuilder $contextBuilder,
        private readonly GooglePostCopyValidator $validator,
        private readonly GoogleContentManagerImagePreparationService $imagePreparation,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->marker = (string) ($this->option('pilot-marker') ?: self::PILOT_MARKER);

        $user = User::query()->where('email', $this->argument('email'))->first();
        if ($user === null) {
            $this->error('USER_NOT_FOUND '.$this->argument('email'));

            return self::FAILURE;
        }

        $locations = $this->authorizedActiveLocations($user);
        $this->line('USER_FOUND: YES');
        $this->line('USER_ID: '.$user->id);
        $this->line('USER_EMAIL: '.$user->email);
        $this->line('AUTHORIZED_ACTIVE_LOCATIONS: '.$locations->count());
        foreach ($locations as $location) {
            $this->line('  - '.$location->id.' | '.$location->name.' | tenant '.$location->tenant_id);
        }

        if ($this->option('dry-run')) {
            return $this->dryRun($user, $locations);
        }

        return $this->runPilot($user, $locations);
    }

    /**
     * @return Collection<int, Location>
     */
    private function authorizedActiveLocations(User $user): Collection
    {
        $locations = collect();

        /** @var Tenant $tenant */
        foreach ($user->tenants as $tenant) {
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

    /**
     * @param  Collection<int, Location>  $locations
     */
    private function dryRun(User $user, Collection $locations): int
    {
        foreach ($locations as $location) {
            $this->line('== LOCATION '.$location->id.' '.$location->name);
            $existing = $this->pilotDraftFor($location);
            if ($existing !== null) {
                $this->line('  status: already_prepared (post '.$existing->id.')');

                continue;
            }

            $candidate = $this->chooseCandidate($location);
            if ($candidate === null) {
                $this->line('  status: no_safe_candidate');

                continue;
            }

            $language = $this->contextBuilder->languageFor($location);
            $this->line('  status: would_prepare');
            $this->line('  candidate: '.$candidate->id.' | '.$candidate->suggestion_type.' | '.Str::limit((string) $candidate->title, 90));
            $this->line('  language: '.$language);
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Location>  $locations
     */
    private function runPilot(User $user, Collection $locations): int
    {
        $created = 0;
        $skipped = 0;

        foreach ($locations as $index => $location) {
            $this->line('== LOCATION '.$location->id.' '.$location->name);
            $existing = $this->pilotDraftFor($location);
            if ($existing !== null) {
                $this->line('  already_prepared post '.$existing->id);
                $skipped++;

                continue;
            }

            $candidate = $this->chooseCandidate($location);
            if ($candidate === null) {
                $this->line('  no_safe_candidate');
                $skipped++;

                continue;
            }

            $scheduledFor = now()->startOfDay()->addDays(6 + ($index * 2))->addHours(9);
            $post = $this->prepareCopyDraft($user, $location, $candidate, $scheduledFor);
            if ($post === null) {
                $skipped++;

                continue;
            }

            $image = $this->prepareImage($post);
            $created++;
            $this->line('  created post '.$post->id.' image_status='.($image['status'] ?? 'n/a'));
        }

        $this->info('POSTS_CREATED: '.$created);
        $this->info('POSTS_SKIPPED: '.$skipped);

        return self::SUCCESS;
    }

    private function pilotDraftFor(Location $location): ?LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('metadata->pilot->marker', $this->marker)
            ->orderByDesc('id')
            ->first();
    }

    private function chooseCandidate(Location $location): ?LocationSeoSuggestion
    {
        $consumedIds = LocationSeoSuggestion::query()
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
            ->pluck('post_source_record_id');

        $overrideId = self::PILOT_CANDIDATES[$location->id] ?? null;
        if ($overrideId !== null) {
            $override = LocationSeoSuggestion::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->whereIn('suggestion_type', ['google_post', 'review_driven_content'])
                ->where('status', 'suggested')
                ->whereNull('publish_status')
                ->whereKey($overrideId)
                ->first();

            if ($override !== null) {
                return $override;
            }
        }

        $language = $this->contextBuilder->languageFor($location);
        $candidates = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('suggestion_type', ['google_post', 'review_driven_content'])
            ->where('status', 'suggested')
            ->whereNull('publish_status')
            ->whereNotIn('id', $consumedIds)
            ->orderByDesc('id')
            ->limit(80)
            ->get()
            ->filter(fn (LocationSeoSuggestion $candidate): bool => mb_strlen(trim((string) ($candidate->summary ?: $candidate->suggested_post_text ?: ''))) >= 60);

        $scored = $candidates
            ->map(fn (LocationSeoSuggestion $candidate): array => [
                'candidate' => $candidate,
                'language_match' => $this->textLooksLikeLanguage((string) ($candidate->summary ?: $candidate->suggested_post_text), $language),
            ])
            ->sortByDesc('language_match')
            ->values();

        return $scored->first()['candidate'] ?? null;
    }

    private function textLooksLikeLanguage(string $text, string $language): int
    {
        if ($language === 'ro') {
            $roMarkers = ['ă', 'â', 'î', 'ș', 'ț', 'pentru', 'postare', 'vizita', 'actualizare', 'recenzii', 'clinic', 'început', 'utilizatorii'];

            return collect($roMarkers)->filter(fn (string $marker): bool => str_contains(mb_strtolower($text), $marker))->count();
        }

        $enForeignMarkers = ['ă', 'â', 'î', 'ș', 'ț', 'pentru', 'postare', 'vizita', 'actualizare', 'recenzii'];

        return collect($enForeignMarkers)->filter(fn (string $marker): bool => str_contains(mb_strtolower($text), $marker))->count() === 0 ? 1 : 0;
    }

    private function prepareCopyDraft(
        User $user,
        Location $location,
        LocationSeoSuggestion $candidate,
        Carbon $scheduledFor,
    ): ?LocationSeoSuggestion {
        $context = $this->contextBuilder->build($candidate);
        $language = $this->languageFor($location, $candidate, $context);
        $capabilities = is_array($context['approved_capabilities'] ?? null) ? $context['approved_capabilities'] : [];

        if ($this->groundingIsTooThin($context, $candidate)) {
            $this->line('  blocked insufficient_grounding');

            return null;
        }

        try {
            $result = $this->router->run(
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
            Log::warning('greplio.step20c_pilot.text_failed', [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'error' => Str::limit($exception->getMessage(), 300),
            ]);

            return null;
        }

        $text = $this->extractText($result);
        $validation = $this->validator->sanitizeAndValidate($text, $language, $capabilities, $this->contextBuilder);
        if (! $validation['ok']) {
            $this->line('  text_validation_failed '.implode(',', $validation['errors']));
            Log::warning('greplio.step20c_pilot.validation_failed', [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'errors' => $validation['errors'],
            ]);

            return null;
        }

        try {
            $post = $this->persistDraft($user, $location, $candidate, $validation['text'], $language, $context, $result, $scheduledFor);
        } catch (\Throwable $exception) {
            $this->line('  persistence_failed '.$exception->getMessage());

            return null;
        }

        $this->line('  text_model='.$result->model.' provider='.$result->provider.' text_length='.mb_strlen($validation['text']));

        return $post;
    }

    /**
     * @return array<string, mixed>
     */
    private function prepareImage(LocationSeoSuggestion $post): array
    {
        $result = $this->imagePreparation->prepareImageForPost($post);

        return [
            'status' => $result['status'] ?? 'unknown',
            'reason' => $result['reason'] ?? null,
            'post_id' => (int) $post->id,
        ];
    }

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
                    'marker' => $this->marker,
                    'step' => self::PILOT_STEP,
                    'created_by_user_id' => (int) $user->id,
                    'created_by_email' => $user->email,
                    'created_at' => now()->toDateTimeString(),
                    'candidate_id' => (int) $candidate->id,
                ],
                'manager' => [
                    'prepared_by' => GoogleContentManagerPreparationService::PREPARED_BY,
                    'manager_step' => GoogleContentManagerPreparationService::MANAGER_STEP,
                    'prompt_version' => GoogleContentManagerPreparationService::PROMPT_VERSION,
                    'pilot_marker' => $this->marker,
                    'decision_reason' => 'step20c_real_multilocation_pilot',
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
