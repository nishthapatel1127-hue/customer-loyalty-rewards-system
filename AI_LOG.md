# AI Log
Tool: Claude (Anthropic). Built in one AI session on 3 December 2026. A person wrote one prompt for this
project; the other entries are the AI's own steps. **Add your own prompts as you change it.**

## Interactions
1. **Prompt (person):** pasted the assignment: "give me this website using php language".
2. **Design (AI):** chose one-time box codes as proof of purchase, with batches the owner activates.
3. **Design (AI):** chose a points ledger and manual approval of claims.
4. **Check (AI):** wrote tests, including ten customers submitting one code at once.
5. **Check (AI):** suspected the login limit by reading the code and wrote a parallel-guessing test.
6. **Check (AI):** walked through both roles in a headless browser and reviewed screenshots.

## Where the AI was wrong
### 1. Login limit could be bypassed
- **Wrong:** failures were counted after the password check, outside any lock.
- **Noticed:** code review, confirmed by a test: 11 of 20 parallel guesses were checked (limit 5).
- All 28 earlier tests had passed.
- **Fix:** record the attempt under the write lock before checking; remove it on success.
  The test then showed 5. The owner login got the same change (no parallel test for it).

### 2. Dates shown in the wrong timezone
- **Wrong:** no timezone was set, so the dashboard showed UTC.
- **Noticed:** a screenshot showed 08:30 when local time was about 14:00.
- **Fix:** `APP_TIMEZONE`, default Asia/Kolkata. Not re-checked by screenshot.
