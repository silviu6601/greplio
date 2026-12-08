# Greplio — Application Architecture

SaaSykit Tenancy fork on Laravel 13 / PHP 8.5.4, Filament 5, Livewire 4,
Tailwind 4, Horizon 5, MySQL 8.4, Redis. Two Filament panels: `admin` (`/admin`)
and `dashboard` (`/dashboard/{tenant:uuid}`). Public web routes in
`routes/web.php`; payment webhooks in `routes/api.php`; scheduler in
`routes/console.php`.

## High-level components

```mermaid
flowchart TB
  subgraph Public
    H[Home /] --> PA[Prospect access /free-business-analysis]
    PA --> GP[Google Places autocomplete]
    GP --> PD[PublicProspectDiscoveryService]
    PD --> PR[ProspectReportService]
    PR --> JQ[Horizon queue]
    JQ --> PR
    PR --> RPT[HTML report + PDF]
  end
  subgraph Connected
    FA[FreeAuditConnectionController] --> BS[bundle.social OAuth]
    BS --> CS[Channel selection]
    CS --> CAS[ConnectedFreeAuditService]
    CAS --> RPT
  end
  subgraph Providers
    PD --> DFS[DataForSEO]
    CAS --> DFS
    PR --> DFS
    PR --> AI[Admin AI Brain]
    AI --> OA[OpenAI]
    AI --> DS[DeepSeek]
    BS --> BUND[bundle.social API]
  end
  subgraph Paid manager foundation
    DB[Dashboard panel] --> LOC[Locations / access]
    LOC --> GBP[GoogleBusinessConnectionService]
    GBP --> BUND
    DB --> OPT[ProfileOptimizationService]
    DB --> PG[ProfileGuardService]
    DB --> BM[BusinessManager]
  end
  subgraph Admin
    ADM[Admin panel] --> AIB[Admin AI Brain]
    ADM --> PDESK[Prospect Desk]
  end
```

## Data flow (public Growth Audit)

```mermaid
sequenceDiagram
  participant U as Visitor
  participant LW as PublicProspectAnalysis (Livewire)
  participant PD as PublicProspectDiscoveryService
  participant DFS as DataForSEO
  participant PR as ProspectReportService
  participant AI as Admin AI Brain
  participant Q as Horizon Queue
  participant DB as MySQL
  U->>LW: type + select Google Places result
  LW->>PD: search(placeId, ...)
  PD->>DFS: business info / listings / maps
  DFS-->>PD: listing candidates
  PD-->>LW: ProspectSearch (completed)
  U->>LW: Generate my audit
  LW->>PR: queue(search, listingKey)
  PR->>Q: BuildProspectReportJob
  Q->>PR: build(report)
  PR->>DFS: business info, maps, keyword ideas
  PR->>AI: keyword discovery / prepared work / report synthesis
  AI-->>PR: output or fallback
  PR->>DB: persist report + progress
  PR-->>LW: completed report
  LW-->>U: share URL + PDF
```

## Directory map (Greplio-specific)

- `app/Livewire/PublicProspectAnalysis.php`, `ConnectedFreeAudit.php` — entry UIs.
- `app/Http/Controllers/` — prospect, connected audit, evidence download, business
  requests, Google callback, payment webhooks.
- `app/Services/Prospects/` — public/connected audit engine (discovery, report,
  search intelligence, prepared work, local visibility, geographic scan, budget,
  readiness score, outreach, settings).
- `app/Services/AiBrain/` — central intelligence (router, research, evaluation,
  lifecycle, budget, pricing, prompt registry, schemas).
- `app/Services/GoogleBusiness/` — bundle.social client + connection service.
- `app/Services/DataForSeo/` — DataForSEO client.
- `app/Services/ProfileOptimization/`, `ProfileAudit/`, `ProfileGuard/`,
  `BusinessManager/` — paid manager foundation.
- `app/Filament/Admin/`, `app/Filament/Dashboard/` — Filament panels.
- `app/Jobs/` — queue jobs (prospect report, connected audit, AI research,
  AI evaluation, business assessment, profile guard, profile optimization audit).
- `app/Console/Commands/` — scheduled dispatch/cleanup/export commands.

## Jobs and scheduling

`routes/console.php` schedules: sitemap, metrics-beat, local subscription
reminders/cleanup/seat sync, `ai-brain:dispatch-research` (hourly),
`business-manager:dispatch-assessments` (15m), `business-manager:send-request-
reminders` (6h), `profile-optimization:purge-expired` (hourly),
`profile-optimization:dispatch-audits` (15m), `prospect-intelligence:purge`
(hourly), `free-audit:cleanup` (hourly), `profile-guard:dispatch-scans` (15m),
`horizon:snapshot` (5m).

Queue jobs include `BuildProspectReportJob`, `BuildConnectedFreeAuditJob`,
`RunAiResearchJob`, `RunAiEvaluationJob`, `RunBusinessAssessmentJob`,
`RunProfileGuardJob`, `RunProfileOptimizationAudit`, `SendBusinessRequestEmail`.

## Database (108 tables, `greplio_clean`)

Core Greplio tables and live row counts:

| Domain | Tables | Rows |
| --- | --- | --- |
| Prospect reports | `prospect_reports` | 217 (196 public, 21 connected) |
| Prospect searches | `prospect_searches` | 231 |
| Provider calls | `prospect_provider_calls` | 1014 |
| Budget | `prospect_budget_reservations`, `prospect_usage_days` | 997 / 5 |
| Cost events | `provider_cost_events` | 994 |
| AI Brain | `ai_brain_features`, `ai_brain_prompts`, `ai_knowledge_versions`, `ai_research_runs`, `ai_executions`, `ai_evaluations`, `ai_improvement_proposals`, `ai_activation_events`, `ai_cost_reservations` | 17 / 59 / 17 / 157 / 552 / 1 / 13 / 69 / 416 |
| Paid manager | `locations`, `profile_snapshots`, `profile_audits`, `profile_guard_scans`, `business_*`, `subscriptions`, `plans`, `products` | 0 each |
| Tenancy | `tenants`, `users`, `location_user` | 2 / 4 / 0 |

## Duplication / complexity notes

- Public vs connected audits share `ProspectReport` and the report renderer, but
  use separate entry services (`PublicProspectDiscoveryService` /
  `ConnectedFreeAuditService`) and separate identity/provenance handling. This is
  a deliberate shared-engine design, not two independent SEO engines.
- Legacy subsystems are absent from the active tree but their `.env` keys remain.
- Duplicate SaaSykit constants (`OrderStatus`/`OrderStatusConstants`,
  `SubscriptionStatus`/`SubscriptionConstants`, `InvoiceStatus`) remain.
