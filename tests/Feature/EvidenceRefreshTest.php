<?php

namespace Tests\Feature;

use App\Services\Prospects\ReviewThemeService;
use Tests\TestCase;

class EvidenceRefreshTest extends TestCase
{
    public function test_review_themes_keep_only_cited_retrieved_reviews_and_verbatim_excerpts(): void
    {
        $reviews = [
            'r1' => ['rating' => 1, 'date' => '2026-05-01', 'text' => 'Servire foarte lentă, am așteptat o oră.'],
            'r2' => ['rating' => 2, 'date' => '2026-06-01', 'text' => 'Am așteptat mult.'],
        ];

        $result = app(ReviewThemeService::class)->verified([
            'themes' => [
                ['sentiment' => 'complaint', 'theme' => 'Slow service', 'review_ids' => ['r1', 'r2', 'r9', 'r1'], 'excerpt_id' => 'r2', 'excerpt' => 'Am așteptat mult.', 'excerpt_english' => 'I waited a long time.'],
                ['sentiment' => 'complaint', 'theme' => 'Dirty tables', 'review_ids' => ['r7'], 'excerpt_id' => 'r7', 'excerpt' => 'x', 'excerpt_english' => 'x'],
                ['sentiment' => 'positive', 'theme' => 'Low prices', 'review_ids' => ['r1'], 'excerpt_id' => 'r1', 'excerpt' => 'Prețuri mici', 'excerpt_english' => 'Low prices'],
            ],
            'recommendations' => [
                ['action' => 'Add a second person at peak hours.', 'theme' => 'Slow service'],
                ['action' => 'Clean tables.', 'theme' => 'Dirty tables'],
            ],
        ], $reviews);

        $this->assertSame(['Slow service', 'Low prices'], array_column($result['themes'], 'theme'));
        $this->assertSame(2, $result['themes'][0]['mentions']);
        $this->assertTrue($result['themes'][0]['recurring']);
        $this->assertSame(1.5, $result['themes'][0]['average_rating']);
        $this->assertNull($result['themes'][1]['excerpt']);
        $this->assertCount(1, $result['recommendations']);
    }
}
