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

Implementation decision:

- Add `documents.public_id TEXT`.
- Add a unique index on `documents.public_id`.
- Generate public IDs from document titles, with a short random suffix when
  needed to avoid collisions.
- Prefer URL shape:

```text
/view.php?id=welcome-packet-7q4&token=<opaque-token>
```

- `token` remains required.
- If both `id` and `token` are present, they must refer to the same document.
- Existing `view.php?token=...` links can remain valid for backward
  compatibility.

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
- Search query filters documents with `LOWER(title) LIKE '%' || LOWER(?) || '%'`.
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

Implementation decision:

- Return `403`.
- Render a "not yet available" message.
- Show the availability time in America/Chicago.
- Do not render the document body before publish time.
- Avoid exposing unnecessary document details before access is allowed.

## Migration Plan

Add a minimal repo-native migration system.

Proposed files:

```text
migrations/
  001_add_share_publish_at.sql
  002_add_document_public_id.sql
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

Backfill should happen in PHP after migration, because generating slugs and
handling collisions is application logic. In a production system this would be
a dedicated data migration step. For this repo, a helper can fill missing
`public_id` values when seeding and before rendering/admin operations.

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
function slugify_title(string $title): string;
function generate_public_id(PDO $db, string $title): string;
function ensure_document_public_ids(): void;
```

Keep helpers small and testable.

Important timezone behavior:

- `datetime-local` form values look like `2026-05-21T09:30`.
- Parse those values using `new DateTimeZone('America/Chicago')`.
- Store with UTC timezone and `Y-m-d H:i:s`.
- Render with America/Chicago and a human-friendly format such as
  `May 21, 2026 9:30 AM CDT`.

### Admin Document Creation

Update `public/admin.php`:

1. Generate `public_id` when creating a document.
2. Insert `public_id` with title, body, and creator.
3. Audit log document creation with `title` and `public_id`.
4. Show readable ID in the document table instead of, or alongside, integer ID.
5. Add document title search:
   - Read `q` from `$_GET`.
   - Use parameterized SQL.
   - Preserve existing default ordering.
6. Show a useful empty state when no documents match the query.

### Share Creation

Update `public/share.php`:

1. Continue loading the document by internal integer ID for staff actions.
2. Add optional `publish_at` field to the share form.
3. Parse entered America/Chicago time to UTC.
4. Insert `shares.publish_at` with document ID, token, and recipient email.
5. Audit log share creation with:
   - `document_id`
   - `document_public_id`
   - `recipient_email`
   - `publish_at`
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
- A past publish time can be allowed and treated as immediately available.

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
   - Do not render body.
6. If available, render document as today.

Backward compatibility:

- Keep existing `view.php?token=...` working.
- New generated links should include both `id` and `token`.

## Test Plan

The existing tests are plain PHP and DB-oriented. Extend `tests/test.php` with
focused assertions rather than adding a new test framework.

### Migration Tests

1. Seeding succeeds after migrations run.
2. `shares` has a `publish_at` column.
3. `documents` has a `public_id` column.
4. `schema_migrations` contains applied migration versions.

### Scheduled Share Tests

1. A share with `publish_at = NULL` resolves as available.
2. A share with future UTC `publish_at` is considered unavailable.
3. A share with past UTC `publish_at` is considered available.
4. Parsing `datetime-local` America/Chicago input stores the expected UTC time.
5. Formatting stored UTC renders America/Chicago time.
6. Share creation audit details include `publish_at`.

### Human-Readable ID Tests

1. Creating a document assigns a non-empty public ID.
2. Public ID is slug-like and readable.
3. Duplicate titles produce unique public IDs.
4. Valid `token + public_id` resolves to the document.
5. Valid token with wrong public ID does not resolve.
6. Existing token-only URL remains valid.

### Share Search Tests

1. Searching a partial title returns the matching document.
2. Search is case-insensitive.
3. Non-matching search does not return unrelated documents.

### Audit Tests

1. Document creation logs `create/document` with title and public ID.
2. Share creation logs `create/share` with recipient email, document ID, and
   publish time.

## Manual Verification Plan

Run the app:

```sh
docker compose up
```

Then verify:

1. Admin page loads.
2. Seeded document has a readable ID.
3. Create a new document.
4. Search for it by lowercase, uppercase, and partial title.
5. Create an immediate share and open the generated link.
6. Create a future scheduled share and open the generated link.
7. Confirm future share returns a not-yet-available page.
8. Confirm no document body is shown before publish time.
9. Confirm generated links include both `id` and `token`.
10. Confirm old token-only links still work.

Run tests:

```sh
docker compose exec app php tests/test.php
```

## Risks And Tradeoffs

### SQLite Migration Limitations

SQLite supports simple `ALTER TABLE ADD COLUMN`, but complex constraints and
backfills are clumsy. Keeping `public_id` nullable in DDL and enforcing it in
application code is acceptable for this small repo. In a larger system, I would
use explicit data migrations and stronger database constraints after backfill.

### Public ID Guessability

Readable IDs should not authorize access. The token remains the secret. This
avoids making readable IDs long and awkward just to carry enough entropy.

### Timezone Ambiguity

America/Chicago has daylight saving transitions. PHP's `DateTimeImmutable`
handles normal conversions, but ambiguous fall-back times can still be tricky.
For this exercise, accepting PHP's default interpretation is reasonable. In a
larger production app, I would add explicit timezone display, clearer UI copy,
and tests around DST boundaries.

### Search Scope

Substring search is intentionally modest. It is easy to explain and verify.
SQLite FTS5 would be a good future option once documents become numerous or
staff need better ranking.

## Suggested Commit Sequence

1. Add migration runner and migration files.
2. Add shared timezone and public ID helpers.
3. Add scheduled share creation and recipient gating.
4. Add readable document IDs to creation, display, and generated links.
5. Add admin title search.
6. Expand tests for migrations, scheduling, readable IDs, search, and audit log.

## Open Follow-Up Decisions

1. Should staff be able to edit a share's publish time after creating it?
2. Should future scheduled shares expose the document title before availability,
   or only show a generic unavailable message?
3. Should past publish times be allowed as "available immediately" or rejected
   as likely staff mistakes?
4. Should the admin table display both internal integer ID and readable public
   ID, or hide the integer ID from the main workflow?
5. Should search eventually move from admin filtering to a dedicated share
   picker flow?
