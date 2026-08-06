<?php

namespace Tests\Unit;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Services\Greplio\LocationSeoSnapshotService;
use ReflectionClass;
use Tests\TestCase;

class LocationProfileFieldPresenceTest extends TestCase
{
    public function test_hours_are_present_when_work_time_work_hours_exists_in_raw_payload(): void
    {
        $profile = new BusinessProfileSnapshot([
            'work_hours' => null,
            'raw_payload' => [
                'work_time' => [
                    'work_hours' => [
                        'timetable' => [
                            'monday' => [['open' => ['hour' => 9, 'minute' => 0], 'close' => ['hour' => 17, 'minute' => 0]]],
                        ],
                    ],
                ],
            ],
        ]);

        $svc = app(LocationSeoSnapshotService::class);
        $ref = new ReflectionClass($svc);
        $method = $ref->getMethod('hoursArePresent');

        $this->assertTrue($method->invoke($svc, $profile));
    }

    public function test_hours_are_present_when_work_hours_column_is_filled(): void
    {
        $profile = new BusinessProfileSnapshot([
            'work_hours' => ['monday' => '9am-5pm'],
            'raw_payload' => [],
        ]);

        $svc = app(LocationSeoSnapshotService::class);
        $ref = new ReflectionClass($svc);
        $method = $ref->getMethod('hoursArePresent');

        $this->assertTrue($method->invoke($svc, $profile));
    }

    public function test_hours_are_not_present_when_all_sources_are_null(): void
    {
        $profile = new BusinessProfileSnapshot([
            'work_hours' => null,
            'raw_payload' => [],
        ]);

        $svc = app(LocationSeoSnapshotService::class);
        $ref = new ReflectionClass($svc);
        $method = $ref->getMethod('hoursArePresent');

        $this->assertFalse($method->invoke($svc, $profile));
    }

    public function test_hours_are_present_when_popular_times_exist(): void
    {
        $profile = new BusinessProfileSnapshot([
            'work_hours' => null,
            'raw_payload' => [
                'popular_times' => ['monday' => ['9am' => 50, '12pm' => 80]],
            ],
        ]);

        $svc = app(LocationSeoSnapshotService::class);
        $ref = new ReflectionClass($svc);
        $method = $ref->getMethod('hoursArePresent');

        $this->assertTrue($method->invoke($svc, $profile));
    }

    public function test_hours_are_not_present_with_null_profile(): void
    {
        $svc = app(LocationSeoSnapshotService::class);
        $ref = new ReflectionClass($svc);
        $method = $ref->getMethod('hoursArePresent');

        $this->assertFalse($method->invoke($svc, null));
    }

    public function test_profile_field_present_falls_back_to_raw_payload(): void
    {
        $profile = new BusinessProfileSnapshot([
            'phone' => null,
            'raw_payload' => [
                'phone' => '+15551234567',
            ],
        ]);

        $svc = app(LocationSeoSnapshotService::class);
        $ref = new ReflectionClass($svc);
        $method = $ref->getMethod('profileFieldPresent');

        $this->assertTrue($method->invoke($svc, $profile, 'phone', null, 'phone'));
    }

    public function test_profile_field_present_falls_back_to_location_model(): void
    {
        $location = new Location([
            'website_url' => 'https://example.com',
        ]);

        $svc = app(LocationSeoSnapshotService::class);
        $ref = new ReflectionClass($svc);
        $method = $ref->getMethod('profileFieldPresent');

        $this->assertTrue($method->invoke($svc, null, 'website', $location, 'website_url'));
    }

    public function test_profile_field_not_present_when_all_null(): void
    {
        $svc = app(LocationSeoSnapshotService::class);
        $ref = new ReflectionClass($svc);
        $method = $ref->getMethod('profileFieldPresent');

        $this->assertFalse($method->invoke($svc, null, 'phone', null, 'phone'));
    }

    public function test_queue_excludes_profile_suggestion_when_field_is_no_longer_missing(): void
    {
        $this->markTestSkipped('Requires full app context with tenant/location/snapshots. Covered by integration tests.');
    }
}
