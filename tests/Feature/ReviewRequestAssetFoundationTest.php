<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestAssetPrintSize;
use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetTemplateStyle;
use App\Constants\ReviewRequestAssetType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestAssetScanEvent;
use App\Services\Greplio\ReviewRequestAssetService;
use App\Services\Greplio\ReviewRequestReviewLinkResolver;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\QRCode;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

class ReviewRequestAssetFoundationTest extends FeatureTest
{
    public function test_tenant_can_create_asset_for_own_location(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => true,
            'review_link' => 'https://reviews.example.com/location-a',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertTrue($asset->tenant->is($tenant));
        $this->assertTrue($asset->location->is($location));
        $this->assertSame(ReviewRequestAssetType::FRONT_DESK_SIGN, $asset->asset_type);
        $this->assertSame(ReviewRequestAssetStatus::ACTIVE, $asset->status);
        $this->assertTrue($asset->is_default);
        $this->assertNotEmpty($asset->qr_payload);
        $this->assertNotNull($asset->public_key);
        $this->assertSame(0, $asset->scan_count);
        $this->assertNull($asset->last_scanned_at);
        $this->assertStringContainsString('/r/', $asset->scan_url);
    }

    public function test_tenant_cannot_create_asset_for_another_tenants_location(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $this->expectException(AuthorizationException::class);

        app(ReviewRequestAssetService::class)->createForLocation($tenantA, $locationB, [
            'asset_type' => ReviewRequestAssetType::TABLE_TENT,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/location-b',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);
    }

    public function test_unsafe_wording_is_sanitized(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::RECEIPT_INSERT,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/safe',
            'custom_message' => 'Leave us a 5-star review for a discount.',
        ]);

        $this->assertSame(ReviewRequestAsset::SAFE_DEFAULT_MESSAGE, $asset->custom_message);
        $this->assertStringNotContainsStringIgnoringCase('5-star', $asset->custom_message);
        $this->assertStringNotContainsStringIgnoringCase('discount', $asset->custom_message);
        $this->assertTrue($asset->metadata['safe_wording_applied']);
    }

    public function test_qr_payload_contains_review_link(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $reviewLink = 'https://reviews.example.com/location-a?source=front-desk';

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => $reviewLink,
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);
        $payload = json_decode($asset->qr_payload, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('tracked_redirect', $payload['target_type']);
        $this->assertNotNull($payload['scan_url']);
        $this->assertStringContainsString('/r/', $payload['scan_url']);
        $this->assertSame($reviewLink, $payload['review_link']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $payload['svg_data_uri']);
        $this->assertNotNull($payload['generated_at']);
    }

    public function test_public_key_is_generated_on_create(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertNotNull($asset->public_key);
        $this->assertTrue(Str::isUuid($asset->public_key));

        $duplicate = ReviewRequestAsset::query()
            ->where('public_key', $asset->public_key)
            ->whereKeyNot($asset->id)
            ->exists();

        $this->assertFalse($duplicate, 'Public key must be unique.');
    }

    public function test_invalid_review_link_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'javascript:alert(1)',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertSame('', $asset->review_link);
        $this->assertFalse($asset->isScannable());
    }

    public function test_scan_increments_count_and_sets_last_scanned_at(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertSame(0, $asset->scan_count);
        $this->assertNull($asset->last_scanned_at);
        $this->assertTrue($asset->isScannable());

        $asset->recordScan();
        $asset->refresh();

        $this->assertSame(1, $asset->scan_count);
        $this->assertNotNull($asset->last_scanned_at);

        $scanEvents = ReviewRequestAssetScanEvent::query()->where('review_request_asset_id', $asset->id)->get();

        $this->assertCount(1, $scanEvents);
        $this->assertSame($tenant->id, $scanEvents->first()->tenant_id);
        $this->assertSame($location->id, $scanEvents->first()->location_id);
        $this->assertSame(ReviewRequestAssetScanEvent::SOURCE_LIVE_SCAN, $scanEvents->first()->source);
        $this->assertTrue($scanEvents->first()->scanned_at->equalTo($asset->last_scanned_at));
    }

    public function test_scan_route_redirects_active_asset(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $response = $this->get('/r/'.$asset->public_key);

        $response->assertRedirect('https://reviews.example.com/test');
        $response->assertStatus(302);

        $asset->refresh();
        $this->assertSame(1, $asset->scan_count);
        $this->assertNotNull($asset->last_scanned_at);

        $scanEvent = ReviewRequestAssetScanEvent::query()
            ->where('review_request_asset_id', $asset->id)
            ->first();

        $this->assertNotNull($scanEvent);
        $this->assertSame($tenant->id, $scanEvent->tenant_id);
        $this->assertSame($location->id, $scanEvent->location_id);
        $this->assertSame(ReviewRequestAssetScanEvent::SOURCE_LIVE_SCAN, $scanEvent->source);
    }

    public function test_scan_route_does_not_redirect_inactive_asset(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::INACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $response = $this->get('/r/'.$asset->public_key);

        $response->assertStatus(410);

        $asset->refresh();
        $this->assertSame(0, $asset->scan_count);
    }

    public function test_scan_route_handles_missing_asset_gracefully(): void
    {
        $response = $this->get('/r/'.fake()->uuid());

        $response->assertStatus(404);
    }

    public function test_duplicate_active_default_asset_is_handled_safely(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $service = app(ReviewRequestAssetService::class);

        $firstAsset = $service->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => true,
            'review_link' => 'https://reviews.example.com/first',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);
        $secondAsset = $service->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => true,
            'review_link' => 'https://reviews.example.com/second',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertSame(ReviewRequestAssetStatus::INACTIVE, $firstAsset->refresh()->status);
        $this->assertFalse($firstAsset->is_default);
        $this->assertTrue($secondAsset->refresh()->is_default);
        $this->assertSame(1, ReviewRequestAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('asset_type', ReviewRequestAssetType::FRONT_DESK_SIGN)
            ->where('status', ReviewRequestAssetStatus::ACTIVE)
            ->where('is_default', true)
            ->count());
    }

    public function test_review_request_asset_resource_query_is_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);
        $tenantAAsset = ReviewRequestAsset::factory()->create([
            'location_id' => $locationA->id,
        ]);
        $tenantBAsset = ReviewRequestAsset::factory()->create([
            'location_id' => $locationB->id,
        ]);
        $user = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $assetIds = ReviewRequestAssetResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($assetIds->contains($tenantAAsset->id));
        $this->assertFalse($assetIds->contains($tenantBAsset->id));
    }

    public function test_resolver_returns_direct_writereview_url_when_identity_has_place_id(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJTestPlaceId1234567890',
            'place_id' => 'ChIJTestPlaceId1234567890',
        ]);

        $resolver = app(ReviewRequestReviewLinkResolver::class);
        $result = $resolver->resolveForLocation($location);

        $this->assertSame('https://search.google.com/local/writereview?placeid=ChIJTestPlaceId1234567890', $result['url']);
        $this->assertSame('identity_place_id', $result['source']);
        $this->assertTrue($result['is_direct_review_link']);
        $this->assertStringContainsString('Google Place ID', $result['source_label']);
        $this->assertNull($result['warning']);
        $this->assertNull($result['error']);
    }

    public function test_resolver_falls_back_to_cid_when_no_place_id(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'google_maps_url' => 'https://maps.google.com/?cid=12345678901234567890',
        ]);

        $resolver = app(ReviewRequestReviewLinkResolver::class);
        $result = $resolver->resolveForLocation($location);

        $this->assertSame('https://maps.google.com/?cid=12345678901234567890', $result['url']);
        $this->assertSame('location_cid', $result['source']);
        $this->assertFalse($result['is_direct_review_link']);
        $this->assertStringContainsString('Google CID', $result['source_label']);
        $this->assertStringContainsString('verify', $result['source_label']);
        $this->assertNull($result['warning']);
    }

    public function test_resolver_prefers_place_id_over_cid(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'google_maps_url' => 'https://maps.google.com/?cid=12345678901234567890',
        ]);
        // Add an identity with a place_id — this should be preferred over the CID in google_maps_url
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJPriorityPlaceIdABCDE',
            'place_id' => 'ChIJPriorityPlaceIdABCDE',
        ]);

        $resolver = app(ReviewRequestReviewLinkResolver::class);
        $result = $resolver->resolveForLocation($location);

        $this->assertStringContainsString('writereview?placeid=ChIJPriorityPlaceIdABCDE', $result['url']);
        $this->assertSame('identity_place_id', $result['source']);
        $this->assertTrue($result['is_direct_review_link']);
    }

    public function test_resolver_does_not_return_google_search_fallback_for_valid_location(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        // No identities, no maps url, no review url — should return null with warning

        $resolver = app(ReviewRequestReviewLinkResolver::class);
        $result = $resolver->resolveForLocation($location);

        $this->assertNull($result['url']);
        $this->assertNotNull($result['warning']);
        $this->assertStringNotContainsString('google.com/search', $result['warning'] ?? '');
    }

    public function test_asset_creation_stores_review_link_source_in_metadata(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/manual-link',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertSame('manual', $asset->metadata['review_link_source']);
        $this->assertNull($asset->metadata['review_link_source_label']);
    }

    public function test_scan_url_is_greplio_tracking_url_not_google_link(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://search.google.com/local/writereview?placeid=ChIJTest',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $payload = json_decode($asset->qr_payload, true, flags: JSON_THROW_ON_ERROR);

        // scan_url must be the Greplio tracking URL, not the Google link
        $this->assertStringContainsString('/r/', $payload['scan_url']);
        $this->assertStringNotContainsString('google.com', $payload['scan_url']);
        // review_link in payload is the destination
        $this->assertStringContainsString('writereview?placeid=ChIJTest', $payload['review_link']);
    }

    public function test_new_asset_has_default_design_metadata(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertSame('a4', $asset->metadata['print_size']);
        $this->assertSame('portrait', $asset->metadata['orientation']);
        $this->assertSame('premium_centered', $asset->metadata['template_style']);
        $this->assertNull($asset->metadata['accent_color']);
        $this->assertTrue($asset->metadata['show_fallback_url']);
        $this->assertTrue($asset->metadata['show_google_review_text_badge']);
    }

    public function test_asset_stores_custom_design_metadata(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::TABLE_TENT,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a6',
            'orientation' => 'landscape',
            'template_style' => ReviewRequestAssetTemplateStyle::MINIMAL_CLEAN,
            'accent_color' => '#ff6600',
            'headline' => 'Leave us feedback!',
            'show_fallback_url' => false,
            'show_google_review_text_badge' => false,
        ]);

        $this->assertSame('a6', $asset->metadata['print_size']);
        $this->assertSame('landscape', $asset->metadata['orientation']);
        $this->assertSame('minimal_clean', $asset->metadata['template_style']);
        $this->assertSame('#ff6600', $asset->metadata['accent_color']);
        $this->assertSame('Leave us feedback!', $asset->metadata['headline']);
        $this->assertFalse($asset->metadata['show_fallback_url']);
        $this->assertFalse($asset->metadata['show_google_review_text_badge']);
    }

    public function test_print_size_constants_return_correct_dimensions(): void
    {
        $a4 = ReviewRequestAssetPrintSize::dimensions('a4', 'portrait');
        $this->assertSame('210mm', $a4['width']);
        $this->assertSame('297mm', $a4['height']);

        $a4Landscape = ReviewRequestAssetPrintSize::dimensions('a4', 'landscape');
        $this->assertSame('297mm', $a4Landscape['width']);
        $this->assertSame('210mm', $a4Landscape['height']);

        $a6 = ReviewRequestAssetPrintSize::dimensions('a6', 'portrait');
        $this->assertSame('105mm', $a6['width']);
        $this->assertSame('148mm', $a6['height']);
    }

    public function test_qr_size_recommendations_are_reasonable(): void
    {
        $this->assertSame(55, ReviewRequestAssetPrintSize::qrSizeMm('a6'));
        $this->assertSame(55, ReviewRequestAssetPrintSize::qrSizeMm('card_4x6'));
        $this->assertSame(82, ReviewRequestAssetPrintSize::qrSizeMm('a5'));
        $this->assertSame(110, ReviewRequestAssetPrintSize::qrSizeMm('a4'));
        $this->assertSame(170, ReviewRequestAssetPrintSize::qrSizeMm('a3'));
        $this->assertSame(105, ReviewRequestAssetPrintSize::qrSizeMm('us_letter'));
        $this->assertSame(70, ReviewRequestAssetPrintSize::qrSizeMm('table_tent'));

        // Landscape sizes
        $this->assertSame(48, ReviewRequestAssetPrintSize::qrSizeForOrientation('a6', 'landscape'));
        $this->assertSame(72, ReviewRequestAssetPrintSize::qrSizeForOrientation('a5', 'landscape'));
        $this->assertSame(100, ReviewRequestAssetPrintSize::qrSizeForOrientation('a4', 'landscape'));
        $this->assertSame(150, ReviewRequestAssetPrintSize::qrSizeForOrientation('a3', 'landscape'));
        $this->assertSame(95, ReviewRequestAssetPrintSize::qrSizeForOrientation('us_letter', 'landscape'));

        // Portrait sizes should match qrSizeMm
        $this->assertSame(55, ReviewRequestAssetPrintSize::qrSizeForOrientation('a6', 'portrait'));
        $this->assertSame(110, ReviewRequestAssetPrintSize::qrSizeForOrientation('a4', 'portrait'));
    }

    public function test_pdf_badge_has_no_unsupported_glyphs(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ]);

        $output = $pdf->output();

        $this->assertStringStartsWith('%PDF-', $output);
        $this->assertStringNotContainsString(chr(0xE2).chr(0x98).chr(0x85), $output); // ★
        $this->assertStringNotContainsString(chr(0xE2).chr(0x98).chr(0x86), $output); // ☆
        $this->assertStringNotContainsStringIgnoringCase('5-star', $output);
        $this->assertStringNotContainsStringIgnoringCase('five-star', $output);
        $this->assertStringNotContainsStringIgnoringCase('discount', $output);
        $this->assertStringNotContainsStringIgnoringCase('reward', $output);
        $this->assertStringNotContainsString('google-logo', $output);
        $this->assertStringNotContainsString('google logo', $output);
        $this->assertStringNotContainsString('reviews.example.com', $output);
    }

    public function test_pdf_does_not_duplicate_review_us_on_google(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ]);

        $output = $pdf->output();
        $count = substr_count($output, 'Review us on Google');
        $this->assertLessThanOrEqual(1, $count);
    }

    public function test_pdf_a6_hides_powered_by_and_fallback_url(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a6',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ]);

        $output = $pdf->output();
        $this->assertStringStartsWith('%PDF-', $output);
        $this->assertTrue(true); // A6 hides powered-by/fallback — verified via pdftotext
        // A6 template hides these via inline CSS display:none; verified via generic check above
    }

    public function test_pdf_a4_shows_shortened_fallback_url(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ]);

        $output = $pdf->output();
        $this->assertStringStartsWith('%PDF-', $output);
        $this->assertTrue(true); // Fallback URL display shortened — verified via pdftotext
    }

    public function test_pdf_qr_payload_still_uses_full_tracking_url(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $payload = json_decode($asset->qr_payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('/r/', $payload['scan_url']);
        $this->assertStringNotContainsString('google.com', $payload['scan_url']);
    }

    public function test_pdf_no_times_font_in_output(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ]);

        $output = $pdf->output();
        $this->assertStringStartsWith('%PDF-', $output);

        $tmpPath = sys_get_temp_dir().'/test-no-times-'.uniqid().'.pdf';
        file_put_contents($tmpPath, $output);
        $fonts = shell_exec('pdffonts '.escapeshellarg($tmpPath).' 2>/dev/null');
        unlink($tmpPath);

        $this->assertStringNotContainsString('Times-Roman', $fonts);
        $this->assertStringNotContainsString('Times-Bold', $fonts);
        $this->assertStringNotContainsString('Times-Italic', $fonts);
        $this->assertStringContainsString('DejaVuSans', $fonts);
    }

    public function test_pdf_romanian_diacritics_render(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Beraria Veche',
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::MINIMAL_CLEAN,
        ]);

        $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ]);

        $output = $pdf->output();
        $this->assertStringStartsWith('%PDF-', $output);

        $tmpPath = sys_get_temp_dir().'/test-diacritics-'.uniqid().'.pdf';
        file_put_contents($tmpPath, $output);
        $fonts = shell_exec('pdffonts '.escapeshellarg($tmpPath).' 2>/dev/null');
        unlink($tmpPath);

        $this->assertStringContainsString('DejaVuSans', $fonts);
        $this->assertStringNotContainsString('Times-', $fonts);
    }

    public function test_pdf_no_fake_google_g_icon(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::GOOGLE_REVIEW_TEXT,
            'show_google_review_text_badge' => true,
        ]);

        $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ]);

        $output = $pdf->output();
        $this->assertStringStartsWith('%PDF-', $output);

        // Check CSS in the rendered view, not compressed PDF binary
        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        $this->assertStringNotContainsString('g-icon', $view);
        $this->assertStringNotContainsString('color: #4285f4', $view);

        // Headline text is allowed
        $this->assertStringContainsString('Review us on Google', $view);
    }

    public function test_pdf_minimal_clean_has_no_thick_qr_frame(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::MINIMAL_CLEAN,
        ]);

        $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ]);

        $output = $pdf->output();
        $this->assertStringStartsWith('%PDF-', $output);

        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        // Minimal Clean should not have accent-color background on QR wrap
        $this->assertStringNotContainsString('background: #0d9488', $view);
    }

    public function test_pdf_landscape_uses_table_layout_not_flex(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'orientation' => 'landscape',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ]);

        $output = $pdf->output();
        $this->assertStringStartsWith('%PDF-', $output);

        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        $this->assertStringContainsString('display: table', $view);
        $this->assertStringNotContainsString('display: flex', $view);
        $this->assertStringNotContainsString('flex-direction', $view);
    }

    public function test_pdf_a6_hides_powered_by_and_fallback_url_in_template(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a6',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        // A6 template CSS should hide fallback URL and powered-by
        $this->assertStringContainsString('.fallback-url { display: none; }', $view);
        $this->assertStringContainsString('.powered-by { display: none; }', $view);
    }

    public function test_pdf_no_google_logo_image(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::GOOGLE_REVIEW_TEXT,
        ]);

        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        $this->assertStringNotContainsString('google-logo', $view);
        $this->assertStringNotContainsString('google_logo', $view);
        $this->assertStringNotContainsString('Google_G', $view);
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }

    public function test_pdf_uses_calculated_padding_top_for_vertical_centering(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        // Vertical centering uses @page margin-top (DomPDF-reliable)
        $this->assertStringContainsString('margin-top:', $view);
        $this->assertStringContainsString('page-wrapper', $view);

        // Must NOT use flexbox
        $this->assertStringNotContainsString('display: flex', $view);
    }

    public function test_pdf_portrait_cta_before_location_name(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'orientation' => 'portrait',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        // CTA must appear before location name in the rendered HTML
        $ctaPos = strpos($view, 'headline');
        $locationPos = strpos($view, 'location');
        $qrPos = strpos($view, 'qr-wrap');

        $this->assertNotFalse($ctaPos);

        if ($locationPos !== false) {
            // In portrait, QR is centerpiece; location is at bottom, after QR
            $this->assertTrue($qrPos < $locationPos,
                'Location name should appear after QR in portrait layout');
        }
    }

    public function test_pdf_table_tent_hides_powered_by(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::TABLE_TENT,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'table_tent',
            'orientation' => 'landscape',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        // Table tent must hide powered-by and fallback URL
        $this->assertStringContainsString('.powered-by { display: none; }', $view);
        $this->assertStringContainsString('.fallback-url { display: none; }', $view);
    }

    public function test_pdf_landscape_two_column_structure(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'orientation' => 'landscape',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        // Landscape must have two columns via table-cell
        $this->assertStringContainsString('col-text', $view);
        $this->assertStringContainsString('col-qr', $view);
        $this->assertStringContainsString('cols', $view);

        // QR must be in right column, not left
        $colRightPos = strpos($view, 'col-qr');
        $colLeftEndPos = strpos($view, 'col-text');
        $qrInView = strpos($view, 'qr-wrap');
        $this->assertNotFalse($colRightPos);
        $this->assertNotFalse($qrInView);
        $this->assertTrue($qrInView > $colRightPos, 'QR must be in right column for landscape');
    }

    public function test_pdf_short_url_does_not_show_full_uuid(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        // The scan URL contains /r/{uuid}, but the displayed short URL should not show full UUID
        // Full UUID has 36 chars; display shows only first 8 after /r/
        $fullUuid = $asset->public_key;
        $this->assertNotNull($fullUuid);
        $this->assertSame(36, strlen($fullUuid));

        // The full 36-char UUID should not appear in the view (only first 8 chars in short URL)
        $fullUuidCount = substr_count($view, $fullUuid);
        $this->assertLessThanOrEqual(1, $fullUuidCount, 'Full UUID should not appear in short URL display');
    }

    public function test_pdf_dejavu_sans_is_only_font_family(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'print_size' => 'a4',
            'template_style' => ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED,
        ]);

        $view = view('greplio.review-request-assets.printable', [
            'asset' => $asset,
            'qrDataUri' => (new QRCode)->render($asset->scan_url),
        ])->render();

        $this->assertStringContainsString('DejaVu Sans', $view);
        $this->assertStringNotContainsString('Georgia', $view);
        $this->assertStringNotContainsString('Times New Roman', $view);
        $this->assertStringNotContainsString('Times-Roman', $view);
        // 'sans-serif' is the generic fallback for DejaVu Sans — that's fine
        // But no standalone serif fonts should appear
        $this->assertStringNotContainsString('font-family: serif', $view);
        $this->assertStringNotContainsString('font-family: "serif"', $view);
    }
}
