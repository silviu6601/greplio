<?php

namespace Tests\Unit;

use App\Services\AiBrain\AiProviderRouter;
use App\Services\Prospects\ReportLocalizer;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use Tests\TestCase;

class ReportLocalizerTest extends TestCase
{
    public function test_fixed_labels_use_the_dictionary_and_english_markets_are_untouched(): void
    {
        $localizer = app(ReportLocalizer::class);

        // Reports are English by default, so nothing is translated.
        $this->assertSame('Reviews', $localizer->translate('Reviews', 'RO'));
        $this->assertSame([], $localizer->translateMany(['The profile has a rating.'], 'RO'));

        // The retained Romanian dictionary still works when explicitly enabled.
        config(['services.prospect_intelligence.report_language' => 'ro']);
        $this->assertSame('Recenzii', $localizer->translate('Reviews', 'RO'));
        $this->assertSame('Reviews', $localizer->translate('Reviews', 'US'));
        $this->assertSame('Unknown sentence.', $localizer->translate('Unknown sentence.', 'RO'));
    }

    public function test_translations_must_preserve_numbers_and_are_validated(): void
    {
        $localizer = app(ReportLocalizer::class);

        $this->assertTrue($localizer->preservesFacts('The profile has 7 photos and a 4.8 rating.', 'Profilul are 7 fotografii și nota 4.8.'));
        $this->assertFalse($localizer->preservesFacts('The profile has 7 photos.', 'Profilul are 9 fotografii.'));
        $this->assertFalse($localizer->preservesFacts('Short sentence here.', ''));
    }

    public function test_only_english_sentences_are_sent_for_translation_and_results_are_cached(): void
    {
        Cache::flush();
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock->shouldNotReceive('run'));

        $localizer = app(ReportLocalizer::class);

        $this->assertFalse($localizer->looksEnglish('Descrierea actuală nu corespunde activității.'));
        $this->assertFalse($localizer->looksEnglish('NeoQRcode'));
        $this->assertTrue($localizer->looksEnglish('Photos are present on the listing.'));
        $this->assertSame([], $localizer->translateMany(['Descrierea actuală nu corespunde activității.', 'NeoQRcode'], 'RO'));
        $this->assertSame([], $localizer->translateMany(['Photos are present on the listing.'], 'US'));
    }
}
