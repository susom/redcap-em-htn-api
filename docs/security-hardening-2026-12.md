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

## Registration, profile edit and filter logic (second commit)

* `pages/registration.php` `register_provider` with a `record_id` now requires that the record belong to the
  caller: the logged-in provider, or the delegate who just opened their verification link
  (`$_SESSION["htn_reg_record"]`). Before, any `record_id` could be overwritten (e-mail, password,
  `verification_ts`), which let anyone take over any account.
* `pages/provider.php` `edit_provider` always edits the session provider's own record.
* `HTNdashboard::logicSafeEmail()` refuses e-mails with quotes, backslashes, brackets or spaces.
  `FILTER_VALIDATE_EMAIL` allows quotes, and the e-mail is pasted into REDCap filter logic. It is applied in
  `findProviderByToken()`, `getProviderbyEmail()`, `loginProvider()` and `registerProvider()`. Tokens with quotes
  are refused too.

| Case | Before | After |
|---|---|---|
| `register_provider` with `record_id=1` and attacker e-mail/password | record 1 overwritten (e-mail and password) | refused; record unchanged |
| `verify` with e-mail `x'or'a'!='b@a.co` | "Account found, reset password below" | refused |
| New sign-up (no `record_id`) | works | works |
| Emailed token → reset → AJAX | works | works |

## Third commit: review follow-ups (Copilot + manual)

* **Login bypass introduced by commit 2, fixed.** `loginProvider()` returned a non-empty array for a refused e-mail,
  and `pages/login.php` treats any truthy value as success. It now returns `false`. The session checks
  (`ajax_handler.php`, `gl_checklogin.php`) also require `$_SESSION["logged_in_user"]["record_id"]`.
* `session_start()` calls are guarded with `session_status()`, so there are no "already active" notices.
* Reopening a valid reset link within 30 minutes (same e-mail) keeps the grant. The token itself is single-use.
* `htn_reg_record` is cleared after the delegate completes registration. Logout clears it and the reset grant.
* Older than this PR: on profile edit, the duplicate-e-mail check is now also applied
  (`[record_id] <> edit_id`), so a provider cannot take another provider's e-mail and be logged in as them.

| Case | Commit 2 | Now |
|---|---|---|
| Login with e-mail `a'b@x.com` | redirected to dashboard; AJAX 200 | stays on login; AJAX 401 |
| Edit own record to another provider's e-mail | allowed | "Username/Email already in system" |
| Reset link → reopen → update → AJAX; fresh login; wrong password | — | works; works; refused |

## Follow-ups (not in this change)

* Anyone can still self-register as a provider (by design today). A logged-in provider can pass another
  provider's patient `record_id` to `ajax_handler` actions; scope these to the session provider's patients.
* Passwords are lower-cased before hashing (`strtolower`) on reset, and in the login code. Changing this
  needs a migration plan for existing hashes.
