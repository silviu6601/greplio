<?php

namespace Tests\Unit;

use App\Services\Prospects\ReviewPolicyGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReviewPolicyGuardTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function violations(): array
    {
        return [
            'la umbretute failure' => ['Pregătesc un text scurt și un mod simplu de a cere recenzii clienților mulțumiți; tu aprobi formularea.'],
            'english satisfied' => ['I will prepare a short message so you can ask satisfied customers for a review.'],
            'happy guests' => ['Invite your happy guests to leave a Google review.'],
            'only happy' => ['Send the review link only to customers who had a great experience.'],
            'five star' => ['Ask customers to leave a five-star review.'],
            'incentive' => ['Offer a free drink in exchange for a review.'],
            'gating' => ['Use review gating so unhappy customers are redirected privately.'],
            'positive reviews' => ['Request positive reviews from regulars.'],
        ];
    }

    #[DataProvider('violations')]
    public function test_flags_sentiment_selective_or_incentivised_requests(string $text): void
    {
        $this->assertTrue(ReviewPolicyGuard::violates($text), $text);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function compliant(): array
    {
        return [
            'neutral english' => ['I prepare a neutral review invitation you can send to every eligible customer, regardless of how their visit went.'],
            'neutral romanian' => ['Pregătesc o invitație neutră pe care o poți trimite tuturor clienților, indiferent de experiență.'],
            'review reply' => ['I prepared a polite reply to your three-star review.'],
            'rating fact' => ['Your 3.8 rating from 41 reviews is below nearby competitors.'],
            'premium wording' => ['A premium profile presents your business clearly.'],
        ];
    }

    #[DataProvider('compliant')]
    public function test_allows_neutral_requests_and_facts(string $text): void
    {
        $this->assertFalse(ReviewPolicyGuard::violates($text), $text);
    }
}
