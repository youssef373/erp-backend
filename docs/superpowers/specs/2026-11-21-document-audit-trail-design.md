# BE-3 Audit trail for every document state change: design

Notion story: BE-3 "Audit trail for every document state change" (Backend & Database Board, Phase 0, PRD business rule 10).

## Intent

A Manager must be able to see who moved any document from which state to which, and when. The history has to be trustworthy: an entry cannot exist without the state change it describes (and the reverse), and nobody can rewrite it afterwards.

## Goals

- Every status change of a lifecycle document (any model using `HasLifecycle`) stores the user, the time, the previous state and the new state.
- The creation of a document (its move into the initial state) is also recorded, with a null previous state, so the history starts at birth.
- The audit entry is written in the same database transaction as the change. If either fails, both roll back.
- Audit entries cannot be updated or deleted, neither through the application nor through direct SQL.
- A document's history can be read through the API, oldest first.
- Accidental bypasses of the lifecycle guard in application code are caught in CI.

## Non-goals

- Auditing changes to other attributes (notes, prices, lines). This story covers state changes only.
- A per-document-table status trigger that rejects status changes made outside the engine (raw SQL from a SQL client). Deferred; can be added later as a safety net.
- Role-based access to the history (Manager only). Roles arrive in Phase 1; for now any authenticated user may read it.
- The final JSON error format for `InvalidTransition` / `DocumentLocked`; that belongs to the API conventions story.
- Real document routes (PO, SO, transfers). They wire the history endpoint when their models land.
- History of deleted Drafts. Drafts stay deletable; their entries remain in the table (the triggers forbid deleting them) but are not reachable through the API, because the history endpoint returns 404 for a missing document. Decided by the user: a deleted Draft never left Draft, so there is little to audit.

## Anti-goals

- A history that can silently miss a change made through normal application code.
- An entry with the wrong user (for example a stale user left on a reused connection or queue worker).
- A history that can be "fixed" afterwards by editing or deleting rows.

## Constraints

- Tests run on SQLite in memory (`phpunit.xml`), in CI and locally. Production and Docker run MySQL.
- SQLite cannot test row locking; concurrency is proven by validating against the stored row, not by real parallel requests.
- Tests, Pint and Composer run inside `docker compose exec backend` (local PHP is 8.2).
- PHPDoc on every class and method, explicit types, Pint formatting; follow the style of `app/Concerns/HasLifecycle.php`.
- MySQL 8.4 runs with binary logging on. Without SUPER, `CREATE TRIGGER` fails with error 1419 unless `log_bin_trust_function_creators=1` (verified against the Docker `erp` user on 2026-11-21).
- The existing lifecycle tests build their own fixture tables; the audit tests also need the real `document_audit_entries` migration (with its triggers) to run.

## Approaches considered

1. **Application-level write only** (entry written in `transitionTo()`). Knows the user, fully testable on SQLite, logic in one place. Weak spot: does nothing against direct SQL edits of the audit table.
2. **Database triggers only** (status trigger on each document table writes the entry, plus guards on the audit table). Catches every write including raw SQL, but the trigger cannot know the logged-in user without passing it through a session variable on every request, which is fragile with reused connections and queue workers. Every new document table needs its own trigger, and forgetting one fails silently.
3. **Hybrid (chosen).** The application writes the entry inside the transition transaction. Database triggers on the audit table block UPDATE and DELETE. An architecture test in CI catches application code that would bypass the lifecycle guard.

The user picked the hybrid: it keeps the correct user and testability of (1) and adds the tamper-proofing that only the database can give.

## Design

### Table `document_audit_entries`

| Column | Type | Notes |
|---|---|---|
| `id` | big increments | Also the tie-breaker for ordering. |
| `auditable_type` | string | A short alias from an enforced morph map (for example `purchase_order`), never a class name. See "Morph map". |
| `auditable_id` | unsigned big int | |
| `user_id` | nullable FK to `users` | Null means a system action (job, console, scheduler). `restrictOnDelete`: a user with history cannot be hard-deleted, because a cascading null-out would be an UPDATE that the trigger blocks. |
| `from_status` | nullable string | Null only for the creation entry. Stores the enum's backed value. |
| `to_status` | string | Enum backed value. |
| `created_at` | timestamp | No `updated_at`. |

Index on `(auditable_type, auditable_id, id)` for reading one document's history in order.

### Model `DocumentAuditEntry`

- `$timestamps` handled so only `created_at` is set (`UPDATED_AT = null`).
- Refuses `update`, `save` on an existing row, `delete`, and the quiet variants by throwing a `LogicException`, the same way `RefusesQuietWrites` does for documents.
- `belongsTo` user, `morphTo` auditable.
- Not mass-assignable from request input; only the lifecycle code creates entries.

### Writing entries

- `HasLifecycle::transitionTo()` creates the entry inside its existing transaction, right after `$this->save()` succeeds, with `from_status` = the stored status read under the row lock and `to_status` = the new status. Because the lock serialises concurrent transitions, entry ids follow the real order of changes.
- Creation: the creation of a lifecycle document and its creation entry must be atomic. `HasLifecycle` wraps the save of a new (not yet existing) model in a transaction and writes the entry in the `created` event inside it.
- Actor (Claude's call): a small scoped "acting as" context decides who is recorded, for both creation and transition entries. Code runs `actingAs($user, fn () => ...)` (on the engine or a dedicated class; builder's choice of home) and every entry written inside the closure records that user; `actingAs(null, ...)` records a system action. Outside any scope, the entry records `Auth::user()` (null when nobody is logged in). The scope is restored after the closure even when it throws, so a queue worker cannot carry a user from one job into the next. Jobs and commands acting for a user use the scope explicitly.

### Morph map (Claude's call)

The audit table is append-only, so the stored type string can never be corrected. `AppServiceProvider` calls `Relation::enforceMorphMap()` with short aliases. Today that is `user` => `User` (needed by Sanctum's `tokenable` relation); each document model adds its alias when it lands. Tests register an alias for `TestDocument`. Existing local `personal_access_tokens` rows that store the full class name are development data and may be cleared.

### Immutability

- Application: the model refuses update and delete (above).
- Database: a migration creates `BEFORE UPDATE` and `BEFORE DELETE` triggers on `document_audit_entries` that abort the statement:
  - MySQL: `SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'document_audit_entries is append-only'`.
  - SQLite: `SELECT RAISE(ABORT, 'document_audit_entries is append-only')`.
  - The migration picks the SQL by `DB::getDriverName()`; `down()` drops the triggers and the table.
  - Privileges (decided by the user): the Docker `mysql` service in `docker-compose.yml` starts with `--log-bin-trust-function-creators=1`. Production needs the same setting or a privileged user to run this migration; without it the migration fails loudly at deploy, never silently. The migration does not catch or skip the error.
- Tests: SQLite triggers are tested in CI. The MySQL triggers are covered by a test that is skipped unless the connection is MySQL, run locally through Docker until the planned MySQL CI job exists.

### Reading the history

- `HasLifecycle` gives every document an `auditEntries()` morph-many relation, ordered by `id`.
- `DocumentAuditEntryResource` returns: `id`, `from_status`, `to_status`, `user` (`id` and `name`, or null for system), `created_at` (ISO 8601).
- A reusable invokable controller `ShowDocumentHistory` returns the resource collection for a given document. Each document type wires it to its own route (for example `GET /api/purchase-orders/{purchaseOrder}/history`) behind `auth:sanctum`.
- Until a real document exists, the tests register a fixture route for `TestDocument`, the same way `EntryPointGuardTest` registers its `/__test/documents/{id}` route.

### Architecture test (guard bypass)

A PHPUnit test scans `app/` and fails on calls that skip model events on guarded models. Guarded models are the classes that use `HasLifecycle` (documents) or `LocksWithParentDocument` (document lines); their tables come from the models. Scope is Claude's call: raw writes to unrelated tables stay allowed.

- `withoutEvents(` anywhere in `app/`.
- Raw query writes to a guarded table: `DB::table('<guarded table>')` followed by `update`/`insert`/`delete`/`upsert`, and `DB::update(`, `DB::insert(`, `DB::delete(`, `DB::statement(`, `DB::unprepared(` whose SQL names a guarded table.
- Builder writes on a guarded model: `<GuardedModel>::...->update(`, `->delete(`, `::insert(`, `::upsert(`, `->increment(`, `->decrement(`.
- An explicit allowlist (file path plus reason) for justified exceptions. Migrations and seeders are outside `app/` and not scanned.

The scan is text-based and best effort: it catches the common accidental patterns, not deliberate obfuscation.

## Tests (written first)

- A transition records user, from, to, time; a creation records a null from.
- A rejected transition (invalid move, pending changes, locked) writes no entry.
- A failure after the status save (for example the entry insert failing) rolls back the status too.
- Logged-in user is recorded; no user records null; an "acting as" scope wins over `Auth::user()` for creation and transitions, and is restored after the closure, including when it throws.
- The stored `auditable_type` is the morph alias, not the class name.
- The second of two transitions validates against the stored state and its entry comes after the first.
- The model refuses update, delete and quiet writes; the SQLite trigger refuses raw `UPDATE` and `DELETE`; the MySQL trigger test is skipped on SQLite.
- The history endpoint returns entries oldest first, requires authentication, and returns 404 for a missing document.
- The architecture test passes on the current code and fails on a sample offending snippet.

## Left to the builder

- Exact class and file names beyond those given, and where the resource and controller live within existing folders.
- How the architecture test's patterns are expressed (regex or tokenizer), as long as the listed cases are caught.
- How the controller receives the document (route model binding per route).
