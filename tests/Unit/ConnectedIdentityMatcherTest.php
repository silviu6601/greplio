<?php

namespace Tests\Unit;

use App\Services\Prospects\ConnectedIdentityMatcher;
use PHPUnit\Framework\TestCase;

class ConnectedIdentityMatcherTest extends TestCase
{
    public function test_name_and_city_alone_do_not_match_a_multi_location_business(): void
    {
        $matcher = new ConnectedIdentityMatcher;

        $this->assertFalse($matcher->matches(
            [
                'business_name' => 'Starbucks',
                'address' => '1 Main St, Chicago, IL',
                'postal_code' => '60601',
            ],
            [
                'title' => 'Starbucks',
                'address' => '1 Other St, Chicago, IL',
            ],
        ));
    }

    public function test_postal_code_match_is_sufficient(): void
    {
        $matcher = new ConnectedIdentityMatcher;

        $this->assertTrue($matcher->matches(
            [
                'business_name' => 'Starbucks',
                'address' => '1 Main St, Chicago, IL',
                'postal_code' => '60601',
            ],
            [
                'title' => 'Starbucks',
                'address' => '1 Main St, Chicago, IL 60601',
            ],
        ));
    }

    public function test_city_match_requires_phone_or_website_corroboration(): void
    {
        $matcher = new ConnectedIdentityMatcher;

        $this->assertTrue($matcher->matches(
            [
                'business_name' => 'Starbucks',
                'address' => '1 Main St, Chicago, IL',
                'phone' => '+1 312 555 0123',
            ],
            [
                'title' => 'Starbucks',
                'address' => '1 Main St, Chicago, IL',
                'phone' => '(312) 555-0123',
            ],
        ));

        $this->assertFalse($matcher->matches(
            [
                'business_name' => 'Starbucks',
                'address' => '1 Main St, Chicago, IL',
            ],
            [
                'title' => 'Starbucks',
                'address' => '1 Main St, Chicago, IL',
            ],
        ));
    }

    public function test_shared_contact_signals_do_not_match_a_different_branch_street(): void
    {
        $matcher = new ConnectedIdentityMatcher;

        $this->assertFalse($matcher->matches(
            [
                'business_name' => 'Starbucks',
                'address' => '1 Main St, Chicago, IL',
                'postal_code' => '60601',
                'phone' => '+1 312 555 0123',
                'website' => 'https://starbucks.example',
            ],
            [
                'title' => 'Starbucks',
                'address' => '500 Lake St, Chicago, IL 60601',
                'phone' => '(312) 555-0123',
                'url' => 'https://starbucks.example',
            ],
        ));
    }
}
