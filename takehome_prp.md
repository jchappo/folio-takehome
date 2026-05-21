# Folio Take-Home Implementation Plan

## Context

Folio is a small PHP 8.3 and SQLite document-sharing app. It has no framework,
no Composer dependencies, and no migration system. The current Docker flow runs
`php seed.php`, which deletes `db.sqlite`, loads `schema.sql`, seeds baseline
data, then starts PHP's built-in server.

The README explicitly requires schema changes to go through migration files,
not direct edits to `schema.sql`. It also requires the fresh-clone
`docker compose up` flow to keep working.

## Product Decisions

### Share Scheduling

Publish timing belongs to the share, not the document.

Reasoning:

- One document can be shared with multiple recipients on different schedules.
- Scheduling is part of recipient access, not document authorship.
- This avoids awkward behavior where scheduling one recipient blocks every
  recipient from the same document.

Implementation decision:

- Add `shares.publish_at TEXT NULL`.
- `NULL` means the share is available immediately.
- Staff enters publish time in America/Chicago local time.
- Store publish time in UTC as `YYYY-MM-DD HH:MM:SS`.
- Render publish time back in America/Chicago.
- Compare against UTC current time when enforcing access.

### Human-Readable Document IDs

Readable IDs should complement share tokens, not replace them.

Reasoning:

- Short readable IDs are useful for humans but weak as authorization secrets.
- Opaque share tokens should remain the access-control mechanism.
- Combining both gives staff and recipients a recognizable URL while retaining
  unguessable access.
- IDs derived from document titles can leak sensitive metadata through browser
  history, server logs, email scanners, analytics, and referrers. Public IDs
  should not be generated from titles unless staff explicitly choose that value
  and understand it will be visible in URLs.

Implementation decision:

- Add `documents.public_id TEXT`.
- Add a unique index on `documents.public_id`.
- Generate public IDs as neutral, non-title-derived codes such as `FOLIO-7QX4`
  or `FOLIO-9KD2`. Use a safe allowlist of uppercase letters and digits that
  avoids visually confusing characters where practical.
- Public IDs are UX context only. They are not an authorization factor. The
  token is the sole bearer secret.
- Prefer URL shape:

```text
/view.php?id=FOLIO-7QX4&token=<opaque-token>
```

- `token` remains required.
- If both `id` and `token` are present, they must refer to the same document.
- Existing `view.php?token=...` links can remain valid for backward
  compatibility while unredeemed, but this means `id` cannot be treated as a
  required second factor.
- Keep token generation at least 128 bits from `random_bytes`.
- Do not store or emit share tokens in audit logs.

### Share By Name

Use case-insensitive substring search by title.

Reasoning:

- Staff need to find a document without scanning the whole list.
- Substring search is simple, predictable, and enough for a small internal app.
- Fuzzy search adds ranking ambiguity and implementation complexity without a
  clear product requirement.
- SQLite can support this without new dependencies.

Implementation decision:

- Add a search input to the admin document list.
- Search query filters documents with
  `LOWER(title) LIKE '%' || LOWER(?) || '%' ESCAPE '\'`.
- Escape SQL `LIKE` wildcard characters in user input so search behaves as
  literal substring search. Parameter binding still protects against SQL
  injection; wildcard escaping protects expected search semantics.
- Preserve the existing table and "Create share" workflow.
- If time allows, also support a searchable document picker in `share.php` when
  no `doc` parameter is provided.

### Unavailable Share Response

Use HTTP `403 Forbidden` for a valid share link that is not available yet.

Reasoning:

- The link is valid, so `404 Not Found` is inaccurate.
- The recipient has a valid token, but access is not allowed until the publish
  time.
- A normal rendered page gives a better recipient experience than a bare error.
- `403` does confirm that the token is valid. That is acceptable here because
  the token is already a high-entropy bearer secret, but the page should not
  expose document title, body, recipient email, public ID, or other sensitive
  metadata before the share is available.

Implementation decision:

- Return `403`.
- Render a "not yet available" message.
- Show the availability time in America/Chicago.
- Do not render the document title, body, recipient email, or public ID before
  publish time.
- If stricter anti-enumeration behavior is desired later, use the same generic
  response for missing, mismatched, and not-yet-available links.

### One-Time Link Semantics

The README describes share links as one-time links, but the current app does not
track whether a share has been viewed. Implement strict one-time consumption as
part of the share access model.

Implementation decision:

- Add `shares.redeemed_at TEXT NULL`.
- On first successful available view, set `redeemed_at` to UTC current time.
- Reject subsequent views with a generic unavailable/expired message.
- Do not mark a share redeemed when it is viewed before `publish_at`.

## Migration Plan

Add a minimal repo-native migration system.

Proposed files:

```text
migrations/
  001_add_share_publish_at.sql
  002_add_document_public_id.sql
  003_add_share_redeemed_at.sql
scripts/
  migrate.php
```

### Migration Runner

Create `scripts/migrate.php` with these responsibilities:

1. Connect through the existing `db()` helper.
2. Ensure a `schema_migrations` table exists:

```sql
CREATE TABLE IF NOT EXISTS schema_migrations (
    version TEXT PRIMARY KEY,
    applied_at TEXT NOT NULL DEFAULT (datetime('now'))
);
```

3. Read `migrations/*.sql` in lexical order.
4. For each unapplied migration:
   - Start a transaction.
   - Execute the migration SQL.
   - Insert the migration filename/version into `schema_migrations`.
   - Commit.
5. Roll back and exit non-zero on failure.

### Seed Flow

Update `seed.php`:

1. Delete existing `db.sqlite` as it does today.
2. Load baseline `schema.sql` as it does today.
3. Run `scripts/migrate.php` or call a shared migration function.
4. Seed staff, documents, and shares using the migrated schema.

This keeps `docker compose up` working from a fresh clone while satisfying the
README's migration requirement.

### Migration 001: Share Publish Time

```sql
ALTER TABLE shares ADD COLUMN publish_at TEXT;
```

No backfill required. Existing shares are immediately available because
`publish_at IS NULL`.

### Migration 002: Document Public ID

SQLite cannot safely add a `NOT NULL UNIQUE` column with generated data in a
single simple `ALTER TABLE`, so keep this pragmatic:

```sql
ALTER TABLE documents ADD COLUMN public_id TEXT;
CREATE UNIQUE INDEX idx_documents_public_id ON documents(public_id);
```

Backfill should happen in PHP after migration, because generating neutral
readable codes and handling collisions is application logic. In a production
system this would be a dedicated data migration step. For this repo, a helper
can fill missing `public_id` values when seeding and before rendering/admin
operations.

### Migration 003: One-Time Share Redemption

```sql
ALTER TABLE shares ADD COLUMN redeemed_at TEXT;
```

No backfill required. Existing shares are unredeemed because `redeemed_at IS
NULL`.

## Code Plan

### Shared Helpers

Add helpers to `lib/bootstrap.php` or a small new `lib/documents.php` file.

Suggested helpers:

```php
function chicago_timezone(): DateTimeZone;
function utc_timezone(): DateTimeZone;
function parse_chicago_datetime_to_utc(?string $value): ?string;
function format_utc_for_chicago(?string $value): ?string;
function utc_now(): string;
function share_is_available(?string $publishAtUtc): bool;
function share_is_redeemed(?string $redeemedAtUtc): bool;
function generate_public_id(PDO $db): string;
function ensure_document_public_ids(): void;
function escape_like(string $value): string;
```

Keep helpers small and testable.

Important timezone behavior:

- `datetime-local` form values look like `2026-05-21T09:30`.
- Parse those values using `new DateTimeZone('America/Chicago')`.
- Store with UTC timezone and `Y-m-d H:i:s`.
- Render with America/Chicago and a human-friendly format such as
  `May 21, 2026 9:30 AM CDT`.
- Reject nonexistent or ambiguous local times around daylight-saving transitions
  rather than silently normalizing to a different instant.

### Admin Document Creation

Update `public/admin.php`:

1. Generate a neutral, non-title-derived `public_id` when creating a document.
2. Insert `public_id` with title, body, and creator.
3. Audit log document creation with `title` and `public_id`.
4. Show readable ID in the document table instead of, or alongside, integer ID.
5. Add document title search:
   - Read `q` from `$_GET`.
   - Use parameterized SQL.
   - Escape `%`, `_`, and the chosen escape character before using `LIKE`.
   - Preserve existing default ordering.
6. Show a useful empty state when no documents match the query.

### Share Creation

Update `public/share.php`:

1. Continue loading the document by internal integer ID for staff actions.
2. Add optional `publish_at` field to the share form.
3. Parse entered America/Chicago time to UTC.
4. Insert `shares.publish_at` and `shares.redeemed_at` with document ID, token,
   and recipient email. New shares start with `redeemed_at = NULL`.
5. Audit log share creation with:
   - `document_id`
   - `document_public_id`
   - `recipient_email`
   - `publish_at`
   - Do not include the share token.
6. Show the generated share link using both readable ID and token:

```text
http://localhost:8000/view.php?id=<public_id>&token=<token>
```

7. Show "available immediately" or the scheduled America/Chicago time in the
   success banner.

Validation:

- Recipient email is required.
- Publish time is optional.
- Invalid datetime input returns a form error.
- Nonexistent or ambiguous America/Chicago local times return a form error.
- Past publish times should be rejected as likely staff mistakes. Staff can
  leave the field blank for immediate availability.

### Recipient View

Update `public/view.php`:

1. Accept `token` and optional `id`.
2. Look up the share by token and join documents.
3. If `id` is present and does not match `documents.public_id`, return `404`.
4. If no share matches, return `404`.
5. If `publish_at` is in the future:
   - Return `403`.
   - Render "This document is not available yet."
   - Render scheduled time in America/Chicago.
   - Do not render title, body, recipient email, or public ID.
6. If `redeemed_at` is already set:
   - Return `404` or a generic expired-link response.
   - Do not reveal whether the token was once valid.
7. If available and unredeemed:
   - Atomically set `redeemed_at` to UTC current time with a conditional update
     such as `UPDATE shares SET redeemed_at = ? WHERE id = ? AND redeemed_at IS
     NULL`.
   - Render the document only if the conditional update affects one row.
   - If the conditional update affects zero rows, treat the link as already
     redeemed and do not render the document.

Backward compatibility:

- Keep existing `view.php?token=...` working for unredeemed shares.
- New generated links should include both `id` and `token`.
- Document that backward compatibility means token-only links remain fully
  authorized; readable IDs are not a security factor.

## Test Plan

The existing tests are plain PHP and DB-oriented. Extend `tests/test.php` with
focused assertions rather than adding a new test framework.

### Migration Tests

1. Seeding succeeds after migrations run.
2. `shares` has a `publish_at` column.
3. `documents` has a `public_id` column.
4. `shares` has a `redeemed_at` column.
5. `schema_migrations` contains applied migration versions.

### Scheduled Share Tests

1. A share with `publish_at = NULL` resolves as available.
2. A share with future UTC `publish_at` is considered unavailable.
3. A share with past UTC `publish_at` is considered available.
4. Parsing `datetime-local` America/Chicago input stores the expected UTC time.
5. Formatting stored UTC renders America/Chicago time.
6. Share creation audit details include `publish_at`.
7. Ambiguous or nonexistent America/Chicago local times are rejected.
8. Past staff-entered publish times are rejected.
9. Viewing a future scheduled share does not set `redeemed_at`.
10. Viewing an available unredeemed share sets `redeemed_at`.
11. Viewing an already redeemed share does not render the document.
12. Redemption uses a conditional update so an already redeemed row cannot be
    redeemed twice.

### Human-Readable ID Tests

1. Creating a document assigns a non-empty public ID.
2. Public ID is neutral, readable, and does not contain title words.
3. Multiple documents, including duplicate-title documents, receive unique
   public IDs.
4. Valid `token + public_id` resolves to the document.
5. Valid token with wrong public ID does not resolve.
6. Existing token-only URL remains valid while the share is unredeemed.
7. Public ID contains only allowlisted URL-safe characters.

### Share Search Tests

1. Searching a partial title returns the matching document.
2. Search is case-insensitive.
3. Non-matching search does not return unrelated documents.
4. Searches containing `%` and `_` are treated literally.

### Audit Tests

1. Document creation logs `create/document` with title and public ID.
2. Share creation logs `create/share` with recipient email, document ID, and
   publish time.
3. Share creation audit details do not include the share token.

## Automated Browser Verification Plan

Run the app:

```sh
docker compose up
```

Add Playwright coverage for the browser-visible workflows. These tests can live
under `tests/browser/folio.spec.ts` or another small Playwright test directory if
Node tooling is added. The tests should run against `http://localhost:8000`
after `docker compose up` has started the PHP server.

Playwright assertions:

1. Navigate to `/admin.php` and assert the admin page title, new-document form,
   and documents table are visible.
2. Assert the seeded document row displays a readable public ID matching the
   allowed format, such as `/^FOLIO-[A-Z0-9]+$/`.
3. Fill the new-document form, submit it, and assert the created document
   appears in the table with a generated public ID.
4. Exercise title search with lowercase, uppercase, and partial queries; assert
   the created document remains visible and unrelated documents are hidden.
5. Create an immediate share, extract the generated link from the success
   banner, open it in a new page, and assert the document body renders.
6. Create a future scheduled share, extract the generated link, open it, and
   assert the response status is `403`.
7. Assert the future scheduled share page renders the not-yet-available message.
8. Assert the future scheduled share page does not contain the document body.
9. Assert generated share links include both `id=<public_id>` and `token=...`.
10. Convert an unredeemed generated link to token-only form, open it, and assert
    it works before redemption.
11. Assert future scheduled share pages do not contain the document title,
    document body, recipient email, or public ID before publish time.
12. Trigger share creation, then inspect audit rows through a small test-only
    helper endpoint or a PHP test command invoked from Playwright setup; assert
    audit details do not include the generated share token.
13. Open an available share once and assert the document renders; open the same
    link again and assert the expired/generic unavailable response renders
    instead of the document.
14. Open a future scheduled share, assert it is unavailable, then move its
    `publish_at` into the past through a test fixture/helper and assert the same
    share can still be opened once. This proves pre-publish access did not set
    `redeemed_at`.

Run tests:

```sh
docker compose exec app php tests/test.php
npx playwright test
```

## Risks And Tradeoffs

### SQLite Migration Limitations

SQLite supports simple `ALTER TABLE ADD COLUMN`, but complex constraints and
backfills are clumsy. Keeping `public_id` nullable in DDL and enforcing it in
application code is acceptable for this small repo. In a larger system, I would
use explicit data migrations and stronger database constraints after backfill.

### Public ID Metadata And Guessability

Readable IDs should not authorize access. The token remains the secret. This
avoids making readable IDs long and awkward just to carry enough entropy.
Readable IDs should also avoid title-derived text because URLs are commonly
captured in logs and user agents. Use neutral generated codes and keep sensitive
document names out of the URL.

### Timezone Ambiguity

America/Chicago has daylight saving transitions. PHP's `DateTimeImmutable`
handles normal conversions, but ambiguous fall-back times and nonexistent
spring-forward times can still be tricky. Treat this like production: validate
round trips and reject ambiguous or nonexistent local times with a form error
instead of silently normalizing them.

### Share Token Exposure

Share tokens are bearer secrets. Generated links must display them to staff once
so they can send the link, but tokens should not be copied into audit logs or
unnecessary server-side records beyond the `shares.token` column.

### Redemption Race Conditions

One-time links need atomic redemption. A read-then-update flow can let two
near-simultaneous requests both render the document. Use a conditional update
against `redeemed_at IS NULL` and render only after that update succeeds.

### Search Scope

Substring search is intentionally modest. It is easy to explain and verify.
SQLite FTS5 would be a good future option once documents become numerous or
staff need better ranking.

## Suggested Commit Sequence

1. Add migration runner and migration files.
2. Add shared timezone and public ID helpers.
3. Add scheduled share creation and recipient gating.
4. Add one-time share redemption.
5. Add readable document IDs to creation, display, and generated links.
6. Add admin title search.
7. Expand tests for migrations, scheduling, readable IDs, search, redemption,
   and audit log.

## Open Follow-Up Decisions

1. Should staff be able to edit a share's publish time after creating it?
2. Should missing, mismatched, and not-yet-available share links all use the
   same generic response for stricter anti-enumeration behavior?
3. Should the admin table display both internal integer ID and readable public
   ID, or hide the integer ID from the main workflow?
4. Should search eventually move from admin filtering to a dedicated share
   picker flow?
