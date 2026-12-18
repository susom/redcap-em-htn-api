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
* Older than this PR: when `register_provider` updates an existing record (`record_id` set), the duplicate-e-mail
  check is now also applied (`[record_id] <> edit_id`). **Correction:** this did not cover the profile page
  (`pages/provider.php` → `editProvider()`), which saved the e-mail with no check. That is fixed in the fifth commit,
  which keeps the stored e-mail there.

| Case | Commit 2 | Now |
|---|---|---|
| Login with e-mail `a'b@x.com` | redirected to dashboard; AJAX 200 | stays on login; AJAX 401 |
| `register_provider` on own record with another provider's e-mail | allowed | "Username/Email already in system" |
| Reset link → reopen → update → AJAX; fresh login; wrong password | — | works; works; refused |

## Fourth commit: Copilot follow-ups (delegate IDs, two-tab reset)

* **Delegate record IDs no longer come from the posted array keys.** `registerProvider()` and `editProvider()`
  computed each delegate's record ID as `reserveNewRecordId() + $idx + 1`, with `$idx` taken from `delegates[...]` in
  the request. An unauthenticated sign-up with `delegates[-4]` selected **existing provider record 1**: it overwrote
  that record's e-mail with the attacker's address, set `sponsor_id`, and set a fresh verification token, which was
  e-mailed to the attacker. Through the delegate "complete registration" flow, that leads to taking over the account.
  Now each delegate gets its own `reserveNewRecordId()` ID. The submitted e-mails are cleaned up first
  (`cleanDelegateEmails()`: valid, logic-safe, de-duplicated, at most 20), and the keys are discarded.
* **A stale reset tab can't change another account's password.** The reset form posts the `record_id` and e-mail it
  was rendered for. `update_password` now refuses when they don't match the current session grant, which belongs to
  the most recently opened link. The grant is kept, so the newer tab still works.
* `pages/login.php` and `pages/reset_password.php` only call `session_start()` when no session is active, like the
  other pages. `loadEM()` was already guarded in the third commit, so `check_provider_email` returns clean JSON.

| Case (project 383, fake providers 1 and 2) | Commit 3 | Now |
|---|---|---|
| Sign-up with `delegates[-4]` | **record 1's e-mail → attacker**, new token sent to attacker | new delegate record 4; records 1 and 2 unchanged |
| Sign-up with `delegates[-3]`, `[-1]` | (keys select other existing IDs) | new delegate record; existing records unchanged |
| Sign-up with `delegates[0]`, `[1]` | saved (IDs with gaps) | saved (consecutive new IDs) |
| Logged-in profile edit with `delegates[-2]` | same key-to-ID path | new delegate record; record 2 unchanged |
| Reset links for 1 and 2 opened in two tabs; tab 1 submits | **record 2's password changed** | refused ("older reset link"); record 1 unchanged |
| Then tab 2 submits | — | record 2's password changed (its own) |
| Normal reset, then log in with the new password | works | works |
| `check_provider_email` | valid JSON | valid JSON |

## Fifth commit: Copilot follow-ups (public e-mail check, profile e-mail) and privileged fields

* **The public e-mail check returned the password hash.** `check_provider_email`, the one `ajax_handler` action open
  without a login, sent back the whole provider row: `record_id`, `provider_pw` (hash), name, consent date and
  verification time. Now it returns only `{"exists": bool, "pending_verification": bool}`. The registration page no
  longer pre-fills `record_id` and the name for a consented-but-unverified provider. That pre-fill was the old
  takeover path, and commit 2 already refuses it. Instead it tells them to use their e-mailed verification link.
* **The profile page keeps the stored e-mail.** `editProvider()` saved the hidden `provider_email` field without any
  duplicate check, so a provider could copy another account's address. The stored e-mail is now kept. This also fixes
  an older bug: a password changed on the profile page was salted with an undefined variable (empty), so it never
  matched at login.
* **Privileged and system fields can't be set from the forms.** Both `registerProvider()` and `editProvider()` saved
  every posted field that exists in the providers project. An **unauthenticated sign-up** could post
  `super_delegate=1`, `sponsor_id=<any provider>`, `dag_admin` and `verification_ts`. It could then log in at once,
  with no e-mail verification (login only requires a non-empty `verification_ts`), and get the super-delegate view of
  all providers and patients. A logged-in provider could do the same to their own record. These fields are now
  dropped (`clientMayWriteProviderField()`): `record_id`, `verification_token`, `verification_ts`, `sponsor_id`,
  `super_delegate`, `dag_admin`, `provider_consent_date`, `provider_name_consent`, `*_complete` and the
  `redcap_*` system fields. Neither form posts any of them.
* `complete_registration` only marks an **existing, ownership-checked** record as verified. On a new sign-up it made
  the server set `verification_ts`, which skipped e-mail verification.

| Case (project 383, fake providers) | Commit 4 | Now |
|---|---|---|
| Public `check_provider_email` for a known address | **record incl. `provider_pw` hash** | `{"exists": true, "pending_verification": false}` |
| Profile edit with `provider_email` = record 2's | **record 1's e-mail becomes record 2's** | stored e-mail kept |
| Unauthenticated sign-up with `super_delegate=1, sponsor_id=1, dag_admin=1, verification_ts=…` | **saved; logs in without verifying; super-delegate data (all providers)** | fields dropped; login refused until e-mail verified; AJAX 401 |
| Profile edit with `super_delegate=1, dag_admin=1, sponsor_id=2` | **saved** | dropped |
| New sign-up with `complete_registration=1` | **logs in without verifying** | refused until e-mail verified |
| Profile edit: change name and password, then log in with the new password | **login failed** | works |
| Registration page e-mail feedback (browser, desktop and 390px) | — | "already has an account", "use the verification link", "available"; no `record_id` pre-filled; no JS errors |
| Round-4 cases (two tabs, negative delegate keys, delegates on sign-up and edit) | fixed | still fixed |

## Sixth commit: no unverified e-mail switch through `register_provider` (Copilot)

`register_provider` on an existing record accepted a new `provider_email`. With `complete_registration=1`, the
logged-in owner, or a delegate who had just verified *their* address through the e-mailed link, could switch the
account to an address nobody had verified, and that address could log in right away. An existing record now keeps
its stored e-mail in `registerProvider()`, as the profile page already does. The password is salted with that
stored address.

| Case (project 383, fake records) | Commit 5 | Now |
|---|---|---|
| Logged-in owner: `register_provider` on own record, new e-mail, `complete_registration=1` | **new address logs in** | e-mail unchanged; new address refused |
| Delegate opens their link, completes with a different e-mail | **switched address logs in; verified one refused** | e-mail unchanged; the verified address logs in |
| Rounds 4 and 5 (two tabs, delegate keys, public check, privileged fields, self-verify, profile password) | fixed | still fixed |

## Follow-ups (not in this change)

* Anyone can still self-register as a provider (by design today). A logged-in provider can pass another
  provider's patient `record_id` to `ajax_handler` actions; scope these to the session provider's patients.
* Passwords are lower-cased before hashing (`strtolower`) on reset, and in the login code. Changing this
  needs a migration plan for existing hashes.
* Two sign-ups at the same moment are safe for delegate IDs now (each ID is reserved), but the duplicate-e-mail check
  and the save are still not atomic (pre-existing).
* A delegate e-mail can equal an existing provider's e-mail (no duplicate check on delegate addresses). The delegate
  still has to verify through that mailbox, but it creates two records with one login identity.
* `check_provider_email` still tells an anonymous caller whether an address is registered (by design, for the sign-up
  form). Rate-limit it if enumeration matters.
