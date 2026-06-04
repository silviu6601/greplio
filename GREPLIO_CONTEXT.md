# Greplio Context

Greplio is a multi-location reputation operations SaaS built on SaaSykit Tenancy.

## Core product
Greplio helps multi-location businesses and agencies monitor Google reviews, detect reputation risks, generate reply drafts, approve replies, manage QR review request assets, assign staff tasks, monitor Google Business Profile health, and produce HQ reports.

## Current architecture
- SaaSykit Tenancy base.
- Tenant isolation is mandatory.
- Do not modify billing, auth, subscription, or tenancy core unless explicitly requested.
- All Greplio data must be tenant-scoped.
- Prefer small, focused, tested changes.

## Implemented Greplio modules
- Locations foundation.
- Google Places location onboarding foundation.
- DataForSEO Google Reviews provider and queued review sync.
- DataForSEO Business Profile sync foundation.
- Review sync pipeline.
- Risk classification.
- Reply drafts.
- Reply approval workflow.
- Brand voice settings.
- AI reply generator boundary with local default and disabled OpenAI skeleton.
- QR review request assets with safe wording and PDF output.
- Staff reputation tasks.
- Industry onboarding packs.
- Location scorecards.
- Dashboard review metrics.
- HQ Reports with daily, weekly, monthly, custom range, all/single/selected location scope.
- Daily monitoring scheduler and greplio:monitor-daily command.
- Monitoring settings per location.
- Greplio alerts.
- Alert notification preferences and delivery records.
- In-app notification center.

## Important services
- ReviewSyncService
- DataForSeoReviewProvider
- DataForSeoReviewSyncJob
- BusinessProfileSyncService
- DataForSeoBusinessProfileSyncJob
- ReviewRiskClassifier
- ReviewReplyDraftService
- ReviewReplyGeneratorResolver
- LocationScorecardService
- ReputationReportService
- ReputationTaskService
- GreplioDailyMonitoringService
- GreplioAlertService
- AlertNotificationPreferenceService
- AlertNotificationDispatcherService
- InAppNotificationService
- LocationOnboardingService
- IndustryOnboardingPackService

## Testing rules
For each task:
- Add or update focused tests.
- Run the impacted tests.
- Run: vendor/bin/pint --dirty --format agent
- Do not call real DataForSEO, Google, OpenAI, email, SMS, WhatsApp, Telegram, Slack, push, or webhook APIs in tests.

## Local commands
- php artisan migrate
- php artisan db:seed --class=GreplioDemoSeeder
- php artisan optimize:clear
- php artisan test --compact tests/Feature/<RelevantTest>.php
- vendor/bin/pint --dirty --format agent

## Demo login
Email: demo@greplio.test
Password: password
