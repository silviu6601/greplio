# AI operations

Generated on 2026-12-30 from `AiTaskRegistry` and the DEV database. State: live = called by code, evaluation = admin evaluation only, not_called = a stored prompt no code runs.

AI-ROUTING-01 (30 December 2026): every text operation runs on `deepseek` / `deepseek-flash`; OpenAI is reserved for future Google post images (planned, inactive). By owner decision of 30 December 2026, operations that read private data run on DeepSeek too. Current mapping: `evidence/ai-routing-01/MAPPING.md`.

Every operation: provider and model from `AiTaskResolver`, wording from its stored prompt, protected rules from `AiTaskGuardrails`, request through `AiProviderRouter`, snapshot on `ai_executions`.

| Module | Operation | State | Code | Trigger | Context | Runs on | Version |
|---|---|---|---|---|---|---|---|
| business_manager | business_assessment_evaluation | evaluation | EvaluationService | Admin evaluation | Synthetic facts | deepseek / deepseek-flash | v1 |
| business_growth | business_growth_evaluation | evaluation | EvaluationService | Admin evaluation | Synthetic report | deepseek / deepseek-flash | v1 |
| review_replies | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| profile_optimisation | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| local_search | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| competitors | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| content | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| visuals | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| review_growth | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| reputation | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| policy_guard | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| reporting | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| onboarding | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| communication_engagement | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| ui_ux_accessibility | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| messaging | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| business_manager | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| prospect_intelligence | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| scoring_intelligence | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| business_growth | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| category_intelligence | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| service_intelligence | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| product_intelligence | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| action_planning | knowledge_synthesis | evaluation | EvaluationService | Admin evaluation | Approved findings | deepseek / deepseek-flash | v1 |
| prospect_intelligence | opportunity_evaluation | evaluation | EvaluationService | Admin evaluation | Synthetic report | deepseek / deepseek-flash | v1 |
| policy_guard | profile_guard_assessment | evaluation | EvaluationService | Admin evaluation only | Synthetic changes | deepseek / deepseek-flash | v1 |
| policy_guard | profile_guard_evaluation | evaluation | EvaluationService | Admin evaluation | Synthetic changes | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_optimization_evaluation | evaluation | EvaluationService | Admin evaluation | Synthetic profile | deepseek / deepseek-flash | v1 |
| review_replies | review_reply_evaluation | evaluation | EvaluationService | Admin evaluation | Synthetic reviews | deepseek / deepseek-flash | v1 |
| product_intelligence | task_judge | evaluation | AiTaskConfigurationService | Task test | Synthetic input and the candidate answer | deepseek / deepseek-flash | v1 |
| prospect_intelligence | audit_growth_plan | live | ManagementPlanService | Growth audit | Report opportunities | deepseek / deepseek-flash | v2 |
| business_manager | business_assessment | live | BusinessAssessmentService | Daily sync, onboarding, Refresh now | BusinessIntelligenceContext | deepseek / deepseek-flash | v2 |
| profile_optimisation | business_description_draft | live | ProfileDescriptionDrafter | Profile growth plan | Business facts | deepseek / deepseek-flash | v1 |
| business_growth | business_growth_intelligence | live | GrowthIntelligence | Growth report | Measured report signals | deepseek / deepseek-flash | v1 |
| prospect_intelligence | business_understanding | live | BusinessUnderstandingService | Growth audit | Public listing | deepseek / deepseek-flash | v6 |
| competitor_intelligence | competitor_interpretation | live | CompetitorIntelligenceService | Growth audit | Measured competitor evidence | deepseek / deepseek-flash | v6 |
| content | gbp_post_draft | live | ContentDrafter | Content manager | Business facts | deepseek / deepseek-flash | v1 |
| profile_optimisation | growth_keyword_discovery_v1 | live | KeywordDiscovery | Growth report | Public listing and website evidence | deepseek / deepseek-flash | v3 |
| local_search | keyword_classification | live | KeywordIntelligenceService | Growth audit | Business summary and searches | deepseek / deepseek-flash | v11 |
| local_search | keyword_discovery | live | SearchIntelligenceService | Growth audit | Public listing evidence | deepseek / deepseek-flash | v1 |
| prospect_intelligence | opportunity_prioritization | live | ProspectReportService | Growth audit | Report evidence | deepseek / deepseek-flash | v6 |
| prospect_intelligence | outreach_draft | live | ProspectOutreachService | Prospect desk | Prospect report | deepseek / deepseek-flash | v1 |
| profile_optimisation | prepared_work_generation | live | PreparedWorkService | Growth audit | Report evidence | deepseek / deepseek-flash | v5 |
| profile_optimisation | profile_assessment_actions_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_attributes_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_categories_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_contact_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_deliverables_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_description_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_growth_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_headline_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_hours_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v2 |
| profile_optimisation | profile_assessment_identity_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_industry_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_integrity_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_location_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_photos_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_posts_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v2 |
| profile_optimisation | profile_assessment_reviews_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_search_intent_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_service_entry_v2 | live | ServiceEntryCheck | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_service_opportunities_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_social_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_website_v2 | live | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_optimization_audit | live | ProfileAnalysisEngine, ConnectedFreeAuditService | Profile analysis, connected audit | Profile, public observation and facts | deepseek / deepseek-flash | v3 |
| visuals | profile_photo_assessment | live | ProfilePhotoAssessor | Growth report | Listing photos | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_score_assessment | live | ProfileScoreAiAssessor | Profile score evaluation command | Profile evidence | deepseek / deepseek-flash | No active version |
| local_ranking | ranking_interpretation | live | RankingInterpretationService | Growth audit | Measured positions | deepseek / deepseek-flash | v2 |
| prospect_intelligence | report_translation | live | ReportLocalizer | Report viewing in another language | Report sentences | deepseek / deepseek-flash | v1 |
| review_replies | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| profile_optimisation | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| local_search | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| competitors | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| content | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| visuals | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| review_growth | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| reputation | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| policy_guard | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| reporting | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| onboarding | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| communication_engagement | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| ui_ux_accessibility | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| messaging | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| business_manager | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| prospect_intelligence | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| scoring_intelligence | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| business_growth | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| category_intelligence | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| service_intelligence | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| product_intelligence | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| action_planning | research | live | ResearchService | Research schedule, Run research | Module objectives and sources | deepseek / deepseek-flash | v1 |
| review_replies | review_reply_generation | live | ReviewReplyService | Review sync, owner request | Business facts and one review | deepseek / deepseek-flash | v2 |
| reputation | review_theme_extraction | live | ReviewThemeService | Growth audit | Public review sample | deepseek / deepseek-flash | v1 |
| profile_optimisation | service_description_draft | live | ServiceDescriptionDrafter | Profile growth plan | Business facts | deepseek / deepseek-flash | v1 |
| content | website_article_draft | live | ContentDrafter | Content manager | Business facts | deepseek / deepseek-flash | v1 |
| action_planning | weekly_action_advice | live | ContextualAdvisor | Weekly manager | Business, opportunities and principles | deepseek / deepseek-flash | No active version |
| profile_optimisation | attribute_analysis | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| profile_optimisation | capability_research | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| business_manager | customer_request_wording | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| profile_optimisation | description_analysis | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| profile_optimisation | feature_discovery | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| business_manager | growth_planning | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| profile_optimisation | media_opportunity_analysis | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| prospect_intelligence | outreach_evaluation | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_actions | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_attributes | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_categories | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_contact | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_description | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_growth | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_headline | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_hours | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_identity | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_industry | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_integrity | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_location | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_photos | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_posts | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_reviews | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_search_intent | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_service_entry_v1 | not_called | ServiceEntryCheck | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_service_entry_v3 | not_called | ServiceEntryCheck | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_service_entry_v4 | not_called | ServiceEntryCheck | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | v1 |
| profile_optimisation | profile_assessment_service_opportunities | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_social | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_assessment_website | not_called | ProfileAssessmentAi | Growth report, connected audit | Profile evidence with ids | deepseek / deepseek-flash | No active version |
| profile_optimisation | profile_change_customer_wording | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| policy_guard | profile_guard_customer_summary | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| prospect_intelligence | report_synthesis | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| reputation | reputation_summary | not_called | — | None | — | deepseek / deepseek-flash | v1 |
| profile_optimisation | service_discovery | not_called | — | None | — | deepseek / deepseek-flash | v1 |

`review_reply_drafts`, `audit_action_plan` and `task_judge` get their stored prompt on first use.

Retries and validation stay in the listed service; budget reservations in `BudgetGuard`.
