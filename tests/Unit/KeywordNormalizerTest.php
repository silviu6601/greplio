<?php

namespace Tests\Unit;

use App\Services\ContinuousIntelligence\KeywordNormalizer;
use Tests\TestCase;

class KeywordNormalizerTest extends TestCase
{
    public function test_canonical_lowercases_squishes_and_preserves_diacritics(): void
    {
        $normalizer = app(KeywordNormalizer::class);

        $this->assertSame('cabinet stomatologic iași', $normalizer->canonical('  Cabinet   Stomatologic  IAȘI '));
    }

    public function test_fold_makes_diacritic_and_ascii_spellings_equal_without_double_counting(): void
    {
        $normalizer = app(KeywordNormalizer::class);

        $this->assertSame('cafenea iasi', $normalizer->fold('Cafenea Iași'));
        $this->assertSame($normalizer->fold('cafenea iași'), $normalizer->fold('Cafenea Iași'));
        $this->assertSame('stomatologie', $normalizer->fold('stomatologíe'));
        $this->assertSame('masina', $normalizer->fold('mașină'));
        $this->assertSame('tara', $normalizer->fold('țară'));
    }

    public function test_romanian_variant_key_groups_diacritic_and_plain_spellings_and_drops_stopwords(): void
    {
        $normalizer = app(KeywordNormalizer::class);

        $this->assertSame(
            $normalizer->variantKey('cabinet stomatologic în Iași', 'ro', ['Iași']),
            $normalizer->variantKey('cabinet stomatologic Iasi', 'ro', ['Iași']),
        );
        $this->assertStringNotContainsString('in', $normalizer->variantKey('dentist în Iași', 'ro', ['Iași']));
    }

    public function test_english_variant_key_removes_near_me_and_light_plurals(): void
    {
        $normalizer = app(KeywordNormalizer::class);

        $this->assertSame(
            $normalizer->variantKey('drain cleaning', 'en', ['Chicago']),
            $normalizer->variantKey('drain cleaning near me', 'en', ['Chicago']),
        );
        $this->assertSame(
            $normalizer->variantKey('plumber Chicago', 'en', ['Chicago']),
            $normalizer->variantKey('plumbers Chicago', 'en', ['Chicago']),
        );
    }

    public function test_distinct_services_are_never_merged(): void
    {
        $normalizer = app(KeywordNormalizer::class);

        $this->assertNotSame(
            $normalizer->variantKey('water heater repair', 'en', ['Chicago']),
            $normalizer->variantKey('water heater installation', 'en', ['Chicago']),
        );
    }
}
