<?php

namespace Tests\Feature;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\ProfileOptimization\Score\Assessment\ServiceEntryCheck;
use App\Support\ReviewAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

class ReviewServiceCheckTest extends TestCase
{
    use RefreshDatabase;

    private function url(string $signature = ''): string
    {
        $expires = now()->addHour()->getTimestamp();

        return "/review-access/demo/{$expires}/".($signature ?: ReviewAccess::signature('demo', $expires)).'/service-check';
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::disk('local')->put('private/profile-score/context-demo.json', json_encode(['dental' => ['category' => 'Dentist', 'services' => ['Crowns']]]));
        Cache::flush();
    }

    public function test_only_a_valid_link_and_a_known_report_reach_the_check(): void
    {
        $this->mock(ServiceEntryCheck::class, fn (MockInterface $m) => $m->shouldReceive('classify')->once()
            ->with('Teeth cleaning', ['category' => 'Dentist', 'services' => ['Crowns']])->andReturn('service'));

        $this->postJson($this->url('abc123'), ['report' => 'dental', 'entry' => 'Teeth cleaning'])->assertForbidden();
        $this->postJson($this->url(), ['report' => 'other', 'entry' => 'Teeth cleaning'])->assertNotFound();
        $this->postJson($this->url(), ['report' => 'dental', 'entry' => str_repeat('a', 201)])->assertUnprocessable();
        $this->postJson($this->url(), ['report' => 'dental', 'entry' => 'Teeth cleaning'])->assertOk()->assertExactJson(['type' => 'service']);
    }

    public function test_page_loads_do_not_use_up_the_allowance_for_checks(): void
    {
        $this->mock(ServiceEntryCheck::class, fn (MockInterface $m) => $m->shouldReceive('classify')->andReturn('service'));
        $page = str_replace('service-check', 'index.html', $this->url());
        foreach (range(1, 31) as $load) {
            $this->get($page);
        }

        $this->postJson($this->url(), ['report' => 'dental', 'entry' => 'Teeth cleaning'])->assertOk();
    }

    public function test_links_prices_and_phone_numbers_are_rejected_without_asking_the_ai(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $m) => $m->shouldNotReceive('run'));
        $check = app(ServiceEntryCheck::class);

        foreach (['Buy one get one free', '50% off dental treatment', '$99 cleaning', 'BOGO drain cleaning'] as $entry) {
            $this->assertSame('promotion', $check->classify($entry, []), $entry);
        }
        foreach (['www.example.com', 'me@example.com', 'Call 212-555-0100', 'ab', str_repeat('very long ', 12)] as $entry) {
            $this->assertSame('invalid', $check->classify($entry, []), $entry);
        }
    }

    public function test_an_entry_that_cannot_be_judged_is_not_accepted_or_cached(): void
    {
        AiBrainFeature::query()->firstOrCreate(['key' => 'profile_optimisation'], ['name' => 'Profile optimisation', 'status' => 'foundation']);
        config()->set('services.ai_brain.enabled', true);
        $this->mock(AiProviderRouter::class, fn (MockInterface $m) => $m->shouldReceive('run')->twice()->andThrow(new \RuntimeException('unavailable')));
        $check = app(ServiceEntryCheck::class);

        $this->assertSame('unchecked', $check->classify('Estate sale management', ['category' => 'Handyman']));
        // Asked again the second time: a failure is not remembered.
        $this->assertSame('unchecked', $check->classify('Estate sale management', ['category' => 'Handyman']));
    }
}
