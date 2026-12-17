# Security hardening — December 2026

## Password reset (`pages/reset_password.php`, no-auth page)

* `verify` now requires a non-empty token and e-mail. `findProviderByToken()` refuses empty values, because a
  used token is stored as `""`. On success it records the provider's record id and e-mail in the PHP session
  (`$_SESSION["htn_pw_reset"]`, valid 30 minutes).
* `update_password` takes the record id and e-mail **only** from that session entry. Posted `record_id` and
  `provider_email` values are ignored. Without a valid entry it shows "Your reset link has expired". The entry
  is cleared after a successful change.
* Hidden form fields are HTML-escaped.

## Dashboard AJAX (`endpoints/ajax_handler.php`, no-auth page)

* Every action except `check_provider_email` (used by the registration form) now requires a logged-in provider
  (`$_SESSION["logged_in_user"]`, set by `pages/login.php`). Otherwise it returns `401 {"errors":["Not logged in"]}`.
* The `Access-Control-Allow-Origin: *` header is removed. All callers are same-origin module pages.

## Verification (local, 2026-12-17)

Throwaway providers project with one fake provider:

| Case | Before | After |
|---|---|---|
| `verify` with an empty token | "Account found, reset password below" | refused |
| `update_password` with no prior verify | password changed, logged in as the provider | "reset link has expired", password unchanged |
| `ajax_handler` action without login | handler ran (saveData) | 401 |
| `check_provider_email` without login | works | works |
| Emailed token → verify → update_password (same browser) | works | works; tampered `record_id`/e-mail ignored; token consumed; replay refused |
| `ajax_handler` after login | works | works |

## Follow-ups (not in this change)

* A logged-in provider can still pass another provider's patient `record_id` to `ajax_handler` actions.
  Scope each action to the session provider's patients.
* Passwords are lower-cased before hashing (`strtolower`) on reset, and in the login code. Changing this
  needs a migration plan for existing hashes.
