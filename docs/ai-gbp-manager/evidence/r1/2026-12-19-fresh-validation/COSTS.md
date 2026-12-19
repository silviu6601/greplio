# Fresh validation costs

All figures are from the production database records created on 2026-12-19.
No historical records were reset.

## DataForSEO

| Item | Amount |
|---|---:|
| Four listing identity searches | `$0.021600` |
| Three exact business detail calls | `$0.016200` |
| Review and post activity | `$0.019800` |
| Maps searches | `$0.018000` |
| Keyword demand research | `$0.305880` |
| Geographic grid scans | `$0.686000` |
| Total DataForSEO provider-reported | `$1.065680` |

## AI

| Item | Amount |
|---|---:|
| Settled successful AI usage | `$0.074364` |
| Failed/worst-case AI reservations | `$1.443120` |
| Combined AI accounting commitment | `$1.517484` |

The failed AI reservations are the original attempts that hit the invalidated
OpenAI key before the managed prompts were corrected to DeepSeek Flash. They
are recorded separately and are not provider-confirmed billed usage.

## Combined

Successful provider + successful AI spend was approximately `$1.14`. Total
accounting commitment including failed worst-case AI was `$2.58`.
