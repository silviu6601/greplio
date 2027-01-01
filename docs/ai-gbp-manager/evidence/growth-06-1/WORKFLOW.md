# GROWTH-06.1 content workflow

```mermaid
flowchart TD
    A[Business Twin + confirmed offerings] --> B[Stored keyword, ranking, competitor and website evidence]
    B --> C[Existing Laravel scheduler]
    C --> D[Per-location queued job]
    D --> E{Atomic local-week claim and location lock}
    E -->|Completed or in progress| Z[No AI call]
    E -->|Claimed| F[Deterministic topic selector]
    F -->|No confirmed topic| G[No draft; existing owner workflow asks for facts]
    F -->|Selected topic and evidence| H[Existing AI Brain gbp_post_draft]
    H --> I[DeepSeek Flash under approved active prompt]
    I --> J[ContentPolicyGuard and factual checks]
    J -->|Unsupported or invalid| K[Failed state with sanitized reason; bounded retry]
    K --> F
    J -->|Valid private draft| L[BusinessContentItem awaiting review]
    L --> M[Existing OwnerAttention notification]
    M --> N[Posts & Calendar: Preview / Edit / Approve privately / Decline / Postpone]
    N --> O[Existing local calendar only; Google publication stays disabled]
```

The weekly generation row provides retry state and the unique location/week boundary. It
does not store or manage content; `BusinessContentItem` remains the single content record.
