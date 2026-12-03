# Testing

## Automated: `php tests/run.php` (PHP 8.3, Linux)
```
-- accounts
PASS duplicate mobile refused
PASS bad mobile refused
PASS short password refused
PASS correct login works
PASS login locks after 5 failures
-- codes
PASS codes are unique
PASS plain codes are not stored
PASS inactive batch refused
PASS valid code earns points
PASS reused code refused
PASS used and unknown codes give the same message
PASS locks after 5 wrong codes, even for a good one
PASS daily limit enforced
PASS blocked batch refused
PASS held account cannot redeem
-- rewards
PASS not enough points refused
PASS claim deducts points and stock
PASS cannot spend points twice
PASS rejection refunds points and stock
PASS cannot refund twice
-- HTTP
PASS owner action needs sign in
PASS wrong owner password refused
PASS owner signs in
PASS owner downloads codes as CSV
PASS request without CSRF token refused
PASS dashboard renders
PASS same code at once: exactly one succeeds
PASS points awarded only once
PASS parallel guessing: at most 5 passwords checked (got 5)

29 passed, 0 failed
```
## Manual checks (headless Chromium)
| Check | Result |
|---|---|
| Owner: product, batch download, activate, reward, fulfil claim | Pass |
| Customer at 390 px: register, redeem, claim | Pass |
| No console errors, no sideways page scroll on phone | Pass |
| Dates in local time after the fix | Not yet checked |
| XAMPP / Apache / Windows | Not tested |
| Real phones, deployment | Not tested |
