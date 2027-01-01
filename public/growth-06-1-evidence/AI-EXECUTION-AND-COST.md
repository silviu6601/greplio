# GROWTH-06.1 real AI execution and cost

Environment: DEV with the existing approved AI Brain task `content/gbp_post_draft`
Provider/model: `deepseek` / `deepseek-flash`
Prompt version: the unchanged active version at execution
Tested application revision: `ae540476`; real gallery runtime: `f2619477`.

The development owner approved DeepSeek testing costs. The QA gallery used explicitly
fictional business facts. It ran through the same queued worker and AI Brain boundary as a
customer request; this is real provider execution, not a mocked Google or AI response.

| Measure | Actual result |
|---|---:|
| Recorded provider responses | 46 |
| Final gallery drafts | 8 |
| Final gallery estimated cost | $0.000991 |
| Correction-inclusive estimated cost | $0.005299 |
| Failed provider responses in this gallery | 1 (schema-invalid output; no content created) |

The difference between final and total cost is deliberate: it includes drafts superseded
after concurrency, repetition, contact-channel, professional-claim and independent factual
review findings. Those responses remain in AI History and `gallery.json`.

Every final content record contains its provider request ID, prompt version, sanitized
business evidence, input/output tokens, duration and estimated cost. `gallery.json`
contains all 46 execution records and all retained superseded content. The independent
execution reviewer confirmed one-to-one correspondence between the eight final content
records and current AI executions.

Cost is the existing pricing layer's usage estimate, not a provider invoice. No Google
publication, profile mutation or image-generation request occurred.
