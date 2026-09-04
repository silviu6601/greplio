# STEP 20D — STATE-OF-THE-ART RESEARCH RECORD

Recorded 2026-09-04 for Greplio Step 20D (Truth-Constrained Visual Synthesis
V1). Concise architectural lessons only; academic code was not copied.

## 1. OpenAI GPT-Image-2 prompting / image APIs

Source: OpenAI image-generation prompting guidance and platform docs
(developers.openai.com / platform.openai.com).

Verified facts used by Greplio:

- Endpoint `POST /v1/images/generations`; model `gpt-image-2`; `size`
  `1024x1024`; `quality` high; `output_format` png; response `data[0].b64_json`.
- Prompting guidance: structured positive descriptions control output more
  than long negative lists; short clear prohibitions beat exhaustive ones;
  composition/lighting/camera phrasing belongs in the positive scene;
  professional editorial language raises marketing quality.
- 4xx responses are user-correctable and must not be auto-retried as if
  transient; 5xx/connection errors may retry on the transport layer.

Greplio application: the existing `GooglePostImageGenerator` is the single
transport; Step 20D only changes what is compiled upstream (semantic kernel
-> truth envelope -> concept -> canonical prompt) and how pixels are judged
downstream.

## 2. Google Business Profile image / photo guidance

Sources: Google Business Profile photo and content help pages.

- Formats JPG/PNG; ~10KB-5MB; recommended ~720x720; minimum 250x250 (Greplio
  already validates at upload/attach time).
- Excessive filters, AI-heavy alterations, and significant fake alterations
  are discouraged; imagery should not misrepresent the business.
- Post images must be relevant to the post and must not be misleading.

Greplio application: AI-generated marketing scenes stay fictional,
business-generic and non-documentary. Google reality safety is an explicit
gate dimension, not an afterthought.

## 3. Google Business Profile post policy

Sources: Google Business Profile content policy pages.

- Posts must be accurate, not misleading, and relevant to the business.
- Restricted/regulated categories (health, alcohol, financial etc.) need
  extra care; avoid product-focused alcohol advertising and unverifiable
  health claims.

Greplio application: category-level policy notes are deterministic
(e.g., hospitality/social framing for bars, no alcohol-product focus), and
the pixel gate rejects any misleading documentary implication.

## 4. WACV 2026 — “From Prompt to Production: Automating Brand-Safe
Marketing Imagery with Text-to-Image Models” (Atighehchian et al.)

Key ideas:

- Automate within a brand/marketing guideline envelope with human oversight;
  creative variation is desirable but must stay inside the envelope.
- Object fidelity and human preference metrics matter more than raw
  prompt-copy similarity.

Greplio application: automation stops at “ready for human review”; the truth
envelope is the guideline boundary; concepts are generated in varied textual
forms; humans review every attachable candidate in the gallery.

## 5. WACV 2026 — “BrandFusion: Aligning Image Generation with Brand Styles”
(Gupta et al.)

Key ideas:

- Decouple brand STYLE from generated CONTENT; avoid per-brand fine-tuning.
- Represent style as interpretable textual/visual descriptors that can be
  transferred without reproducing brand identity or assets.

Greplio application: `GreplioBusinessVisualDnaService` extracts style-only
descriptors from approved visual settings; content geometry, signage and
identity never enter the DNA (whitelisted style vocabulary only).

## 6. SigLIP 2 image/text semantic retrieval

Source: arXiv:2502.14786 (SigLIP 2: Multilingual Vision-Language Encoders...).

- Multilingual/bilingual image-text retrieval, including EN and RO coverage,
  at ViT-B (~86M) to ~1B scale; zero-shot retrieval/classification.
- Running it locally needs a Python ML runtime + model weights in the app
  host (torch/transformers or onnxruntime) and GPU/CPU headroom.

Greplio decision (V1): a local SigLIP2 deployment is NOT operationally
reasonable in this PHP/Docker server today — no torch/onnxruntime/transformers
are installed, model weights are absent, and installing a multi-GB ML runtime
into the production-style container would destabilize it. The
`VisualSemanticSimilarityScorer` contract and
`LocalSigLIP2VisualSemanticScorer` availability probe are implemented; the
probe returns unavailable and NEVER fabricates a score. The pixel VLM judge
remains the primary semantic scorer in V1 (documented in every persisted
result via `semantic_score_source=vlm_judge_v1`).

## 7. Golden Set / human calibration

Sources: Step 20C recorded human visual review (2026-09-02) — the first
GPT-Image-2 dental pilot was human-REJECTED (fake operatories, hardware
models), the human-first dental set was delivered as the accepted direction.

Greplio application: the Golden Set only stores human-reviewed outcomes;
automated pixel PASS was never treated as ground truth. Calibration reports
agreement, false accepts and false rejects, with sample-size limitations.

