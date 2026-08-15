# Greplio Dashboard Metric Dictionary

This document describes the current dashboard period matrix and summary table. Source of truth:

- `app/Services/Greplio/LocationPerformanceTableService.php`
- `app/Filament/Dashboard/Widgets/LocationPerformanceTableWidget.php`
- `resources/views/filament/dashboard/widgets/location-performance-table-widget.blade.php`
- `tests/Feature/DashboardLocationPerformanceTableTest.php`

Companion links:

- [Greplio Complete Project Documentation](./greplio-complete-project-documentation.md)
- [Greplio Feature Map](./greplio-feature-map.md)
- [Greplio Technical Architecture](./greplio-technical-architecture.md)
- [Greplio Plain-English User Guide](./greplio-plain-english-user-guide.md)

## Period windows

All windows end at `CarbonImmutable::now()`.

| Key | Label | Start formula | Tooltip |
|---|---|---|---|
| `1d` | 1 day | `now()->subDay()` | Last rolling 24 hours through now. |
| `7d` | 7 days | `now()->subDays(7)` | Last rolling 7 days through now. |
| `3m` | 3 months | `now()->subMonths(3)` | Last rolling 3 months through now. |
| `6m` | 6 months | `now()->subMonths(6)` | Last rolling 6 months through now. |
| `12m` | 12 months | `now()->subYear()` | Last rolling 12 months through now. |

Queries use:

- `>= period start`
- `< now`

## Scoping

Every location metric query is scoped by:

- tenant ID;
- the current user's accessible location IDs.

Accessible IDs come from `LocationScopedDashboardResource::locationIds()` and `LocationAccessService`.

## Formatting and colors

| Tone | CSS classes | Used for |
|---|---|---|
| Positive | `text-emerald-600 dark:text-emerald-400 font-medium` | Growth, QR, invites, 4/5-star reviews |
| Risk | `text-red-600 dark:text-red-400 font-medium` | Negative change, 1-star, reportable/reported reviews, open risks |
| Warning | `text-orange-600 dark:text-orange-400 font-medium` | 2-star, drafts, tasks, low-star, unanswered |
| Opportunity | `text-blue-600 dark:text-blue-400 font-medium` | Notifications, SEO/event |
| Muted | `text-gray-400 dark:text-gray-500` | Unavailable or non-numeric |
| Neutral | `text-gray-700 dark:text-gray-300` | Zero or neutral |

`-` means unavailable. `0` means a real zero count.

## Reputation rows

### Starting rating

| Field | Value |
|---|---|
| Plain-English meaning | The latest known Google rating before the period started. |
| Source model/table | `BusinessProfileSnapshot` / `business_profile_snapshots` |
| Query/formula | Latest snapshot for the location ordered by `synced_at desc`, then `id desc`, where `synced_at < period_start` |
| Timestamp used | `synced_at` |
| Period behavior | Baseline is strictly before the period start; the window itself is not used to select the baseline. |
| Rollup behavior | Weighted by latest snapshot review counts only when calculating current rollup rating. Rating change pairs only locations that have a baseline. |
| Color behavior | Muted if null, otherwise neutral. |
| Tooltip/help text | "Google rating from the latest snapshot before this period started." |
| Edge cases | Missing baseline renders `-`. |
| Tests | `DashboardLocationPerformanceTableTest` rating/baseline/rendering tests |

### Rating change

| Field | Value |
|---|---|
| Plain-English meaning | How much Google rating changed since the start of the period. |
| Source model/table | `BusinessProfileSnapshot` |
| Query/formula | `round(current_latest_rating - baseline_rating, 2)` |
| Timestamp used | Latest `synced_at` and baseline `synced_at` |
| Period behavior | Current is latest profile snapshot; baseline is latest snapshot before period start. |
| Rollup behavior | Weighted rating comparison where baselines exist. |
| Color behavior | Positive green, negative red, zero neutral, null muted. |
| Tooltip/help text | "Current rating minus the rating at the start of this period." |
| Edge cases | Missing current or baseline rating renders `-`. |
| Tests | Rating change formula and rendering tests |

### Rating change %

| Field | Value |
|---|---|
| Plain-English meaning | Rating change as a percentage of the starting rating. |
| Source model/table | `BusinessProfileSnapshot` |
| Query/formula | `round((rating_change / baseline_rating) * 100, 1)` |
| Timestamp used | Baseline and latest snapshot `synced_at` |
| Period behavior | Same baseline as rating change. |
| Rollup behavior | Computed from rollup rating change and rollup baseline rating. |
| Color behavior | Positive green, negative red, zero neutral, null muted. |
| Tooltip/help text | "Percentage change in Google rating relative to the rating at the start of this period." |
| Edge cases | Null or zero baseline renders `-`. |
| Tests | Percent baseline edge cases in `DashboardLocationPerformanceTableTest` |

### New reviews

| Field | Value |
|---|---|
| Plain-English meaning | Synced reviews created during the rolling period. |
| Source model/table | `Review` / `reviews` |
| Query/formula | Count `Review` rows for tenant and location where `created_at >= start` and `< now` |
| Timestamp used | `created_at` |
| Period behavior | Direct rolling count. |
| Rollup behavior | Sum of visible location counts. |
| Color behavior | Positive green, zero neutral, negative red. |
| Tooltip/help text | "New synced reviews created during this rolling period." |
| Edge cases | Zero renders `0`, not `-`. |
| Tests | Review rolling boundary and rollup tests |

### Review growth %

| Field | Value |
|---|---|
| Plain-English meaning | New reviews as a percentage of the baseline total Google review count. |
| Source model/table | `Review` plus `BusinessProfileSnapshot` |
| Query/formula | `round((reviews_gained / baseline_review_count) * 100, 1)` |
| Timestamp used | Review `created_at`; snapshot `synced_at` |
| Period behavior | Baseline review count is latest snapshot before period start. |
| Rollup behavior | Numerator uses reviews gained for locations with a baseline; denominator sums those locations' baseline review counts. |
| Color behavior | Positive green, negative red, zero neutral, null muted. |
| Tooltip/help text | "Percentage growth in total Google reviews relative to the review count at the start of this period." |
| Edge cases | Missing or zero baseline renders `-`. |
| Tests | Growth percent baseline and rollup tests |

## Greplio activity rows

### New risk alerts

| Field | Value |
|---|---|
| Meaning | Risk alerts detected/opened during the period. |
| Source | `ReviewRiskAlert` / `review_risk_alerts` |
| Formula | Count rows where `detected_at` is not null and inside the window. |
| Timestamp | `detected_at` |
| Rollup | Sum of visible locations. |
| Color | Red when greater than zero, otherwise neutral. |
| Tooltip | "Risk alerts opened during this rolling period." |
| Edge cases | Zero renders `0`. |
| Tests | `DashboardLocationPerformanceTableTest` risk alert boundary tests |

### New reply drafts

| Field | Value |
|---|---|
| Meaning | AI-assisted or otherwise created reply drafts during the period. |
| Source | `ReviewReplyDraft` / `review_reply_drafts` |
| Formula | Count rows by `created_at` inside the window. |
| Timestamp | `created_at` |
| Rollup | Sum of visible locations. |
| Color | Orange when greater than zero. |
| Tooltip | "AI-assisted reply drafts created during this rolling period." |
| Edge cases | Zero renders `0`. |
| Tests | Dashboard reply draft boundary tests |

### New reportable reviews

| Field | Value |
|---|---|
| Meaning | Reviews identified as potentially reportable during the period. |
| Source | `ReviewReportabilityAnalysis` / `review_reportability_analyses` |
| Formula | Count rows by `created_at` where status is `likely_reportable`, `possibly_reportable`, or `needs_human_review`. |
| Timestamp | `created_at` |
| Rollup | Sum of visible locations. |
| Color | Red when greater than zero. |
| Tooltip | "Reviews identified as potentially reportable during this rolling period." |
| Edge cases | Non-reportable analyses are excluded. |
| Tests | Dashboard reportable boundary tests and `ReviewReportabilityServiceTest` |

### New staff tasks

| Field | Value |
|---|---|
| Meaning | Reputation tasks created during the period. |
| Source | `ReputationTask` / `reputation_tasks` |
| Formula | Count rows by `created_at` inside the window. |
| Timestamp | `created_at` |
| Rollup | Sum of visible locations. |
| Color | Orange when greater than zero. |
| Tooltip | "Staff tasks created during this rolling period." |
| Edge cases | Zero renders `0`. |
| Tests | Dashboard task boundary tests, `ReputationTaskFoundationTest` |

### Notifications sent

| Field | Value |
|---|---|
| Meaning | Alert notification deliveries marked sent during the period. |
| Source | `AlertNotificationDelivery` joined to `GreplioAlert` / `greplio_alerts` |
| Formula | Count deliveries with status `sent`, `sent_at` not null and inside the window, grouped by the related alert location. |
| Timestamp | `sent_at` |
| Rollup | Sum of visible locations. |
| Color | Blue when greater than zero. |
| Tooltip | "Greplio notifications delivered during this rolling period." |
| Edge cases | Non-sent or null-sent deliveries are excluded. |
| Tests | Dashboard notification boundary tests, notification delivery tests |

### New QR assets

| Field | Value |
|---|---|
| Meaning | Review QR assets created during the period. |
| Source | `ReviewRequestAsset` / `review_request_assets` |
| Formula | Count rows by `created_at` inside the window. |
| Timestamp | `created_at` |
| Rollup | Sum of visible locations. |
| Color | Green when greater than zero. |
| Tooltip | "Review QR assets created during this rolling period." |
| Edge cases | Zero renders `0`. |
| Tests | Dashboard QR asset boundary tests, `ReviewRequestAssetFoundationTest` |

### Review invitations sent

| Field | Value |
|---|---|
| Meaning | Review request campaign recipients sent during the period. |
| Source | `ReviewRequestCampaignRecipient` / `review_request_campaign_recipients` |
| Formula | Count rows where `sent_at` is not null and inside the window. |
| Timestamp | `sent_at` |
| Rollup | Sum of visible locations. |
| Color | Green when greater than zero. |
| Tooltip | "Review invitations sent during this rolling period." |
| Edge cases | Unsent recipients are excluded. |
| Tests | Dashboard invitation boundary tests, review request metrics tests |

### New SEO suggestions

| Field | Value |
|---|---|
| Meaning | Local SEO suggestions created during the period. |
| Source | `LocationSeoSuggestion` / `location_seo_suggestions` |
| Formula | Count rows by `created_at` inside the window. |
| Timestamp | `created_at` |
| Rollup | Sum of visible locations. |
| Color | Blue when greater than zero. |
| Tooltip | "Local SEO suggestions created during this rolling period." |
| Edge cases | Zero renders `0`. |
| Tests | Dashboard SEO suggestion boundary tests, `LocationSeoSuggestionServiceTest` |

### New event post ideas

| Field | Value |
|---|---|
| Meaning | Local event post ideas generated during the period. |
| Source | `LocationSeoEventPostIdea` / `location_seo_event_post_ideas` |
| Formula | Count rows where `generated_at` is not null and inside the window. |
| Timestamp | `generated_at` |
| Rollup | Sum of visible locations. |
| Color | Blue when greater than zero. |
| Tooltip | "Local event post ideas created during this rolling period." |
| Edge cases | Missing generation time is excluded. |
| Tests | Dashboard event post idea boundary tests |

### Posts posted

| Field | Value |
|---|---|
| Meaning | Published Google posts during the period. |
| Source | `LocationBusinessPost` / `location_business_posts` |
| Formula | Count rows where `post_date` is not null and inside the window. |
| Timestamp | `post_date` |
| Rollup | Sum of visible locations. |
| Color | Green when greater than zero; muted when null. |
| Tooltip | "Published Google posts during this rolling period." |
| Edge cases | The period matrix can calculate real post rows, but the summary `Posts` column is intentionally null and renders `-` because published-post tracking is not yet exposed there. |
| Tests | Dashboard post boundary and summary rendering tests |

### QR scans

| Field | Value |
|---|---|
| Meaning | QR scan events or known legacy single scans during the period. |
| Source | `ReviewRequestAssetScanEvent` plus `ReviewRequestAsset` fallback |
| Formula | Count exact `ReviewRequestAssetScanEvent.scanned_at` rows inside the window. Add legacy fallback for assets with no event rows, `scan_count = 1`, and `last_scanned_at` inside the window. |
| Timestamp | `scanned_at` for events; `last_scanned_at` for legacy fallback. |
| Rollup | Sum of visible locations. |
| Color | Green when greater than zero. |
| Tooltip | Current widget tooltip is legacy-focused: "Known latest QR scan per review asset during this rolling period. Per-scan event history is not tracked yet." This should be updated in a later UI cleanup to reflect the new event log. |
| Edge cases | Assets with `scan_count > 1` and no event rows do not fabricate historical distribution. Assets with an existing event do not also use the legacy fallback. |
| Tests | `DashboardLocationPerformanceTableTest` QR event/fallback tests, `ReviewRequestAssetScanEventTest` |

## Risk action row

### Reported 1-star reviews

| Field | Value |
|---|---|
| Meaning | One-star reviews manually reported during the period. |
| Source | `ReviewReportabilityAnalysis` / `review_reportability_analyses` |
| Formula | Count rows where `rating = 1`, `manually_reported_at` is not null, and inside the window. |
| Timestamp | `manually_reported_at` |
| Rollup | Sum of visible locations. |
| Color | Red when greater than zero. |
| Tooltip | "Manually reported one-star reviews during this rolling period." |
| Edge cases | Reports of other ratings are not included in this row. |
| Tests | Dashboard reported 1-star boundary tests, reportability tests |

## Review breakdown rows

All rows use `Review.rating` and `Review.created_at`.

| Row | Formula | Color | Tooltip |
|---|---|---|---|
| 1-star reviews | Count new synced reviews with rating 1 in the window | Red when greater than zero | "New one-star reviews during this rolling period." |
| 2-star reviews | Count new synced reviews with rating 2 in the window | Orange when greater than zero | "New two-star reviews during this rolling period." |
| 3-star reviews | Count new synced reviews with rating 3 in the window | Neutral | "New three-star reviews during this rolling period." |
| 4-star reviews | Count new synced reviews with rating 4 in the window | Green when greater than zero | "New four-star reviews during this rolling period." |
| 5-star reviews | Count new synced reviews with rating 5 in the window | Green when greater than zero | "New five-star reviews during this rolling period." |

Every location's star counts initialize to `[1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0]`. Rollup sums each rating bucket across visible locations.

## Summary table dictionary

| Column | Source | Formula | Timestamp | Edge cases |
|---|---|---|---|---|
| Location | `Location` | Location name/city or all-location rollup | Not applicable | Rollup is first |
| Rating | `BusinessProfileSnapshot` | Latest snapshot `rating` | `synced_at` desc | Missing data renders `-` |
| Reviews | `BusinessProfileSnapshot` | Latest snapshot `review_count` | `synced_at` desc | Official total, not synced row count |
| 7d reviews | `Review` | Count `created_at` in last 7 days | `created_at` | Renders signed count |
| 7d low-star | `Review` | Count rating 1 + rating 2 in last 7 days | `created_at` | Orange when greater than zero |
| Open risks | `ReviewRiskAlert` | Count status `open` | Current state | Red when greater than zero |
| Unanswered | `Review` | Count `is_answered = false` | Current state | Orange when greater than zero |
| Drafts | `ReviewReplyDraft` | Count status `pending_review` or `needs_approval` | Current state | Orange when greater than zero |
| SEO/Event | `LocationSeoSuggestion` + `LocationSeoEventOpportunity` | Count pending suggestions plus discovered/suggested non-past events | Current state | Blue when greater than zero |
| QR | `ReviewRequestAsset` | Current total `SUM(scan_count)` | Cumulative | Not a period count |
| Invites | Review request metrics | Current total `sent_count` | Cumulative | Not a period count |
| Posts | Summary card `posts_posted` | Always currently null | Not applicable | Renders `-` with unavailable tooltip |
| Open | Route link | Rollup links to Overview; location rows link to location detail | Not applicable | Route-generated, no hardcoded IDs |

## All locations rollup rules

- Count rows sum all accessible location counts.
- Star counts sum each rating bucket.
- Current rating is review-count weighted: `sum(rating * review_count) / sum(review_count)`.
- Rating change uses paired baselines where both current and previous snapshots exist.
- Review growth percent includes reviews gained for baseline-eligible locations and the sum of their baseline review counts.
- QR and invite summary totals are cumulative sums, not period rollups.

## Tests

Primary coverage:

- `tests/Feature/DashboardLocationPerformanceTableTest.php`
- `tests/Feature/ReviewRequestAssetScanEventTest.php`
- `tests/Feature/QrScanMetricsServiceTest.php`
- `tests/Feature/ReviewRequestMetricsServiceTest.php`
