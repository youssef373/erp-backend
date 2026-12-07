# BE-3 Document Audit Trail Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Record every lifecycle document's creation and status change (who, when, from, to) in an append-only table written in the same transaction, readable through the API in order.

**Architecture:** `HasLifecycle` writes a `DocumentAuditEntry` inside the transaction of `transitionTo()` and of a new document's first save. An `AuditActor` service decides the recorded user. The table is protected by the model refusing writes and by database triggers. A generic invokable controller serves history by morph alias. A test-side scanner fails CI on code that bypasses model events on guarded models.

**Tech Stack:** Laravel 13, PHP 8.4, PHPUnit, Sanctum 4, SQLite (tests) and MySQL 8.4 (Docker and production).

**Spec:** `docs/superpowers/specs/2026-11-21-document-audit-trail-design.md`

## Global Constraints

- Run every PHP command inside Docker: `docker compose exec backend <command>` (local PHP is 8.2; `vendor/` lives in the container volume). Start it first if stopped: `docker compose up -d backend`.
- Create files with `php artisan make:* --no-interaction` where a generator exists.
- PHPDoc on every class and method, explicit parameter and return types, curly braces always. Match the style of `app/Concerns/HasLifecycle.php`.
- Run `vendor/bin/pint --dirty --format agent` after PHP changes.
- **No commits during the build.** The user reviews the finished work first, then asks for one commit per file in dependency order, with no Co-Authored-By line. There are no commit steps in the tasks below.
- Trigger error text, exactly: `document_audit_entries is append-only`.
- Morph aliases: `user` => `App\Models\User`; tests use `test_document` => `Tests\Support\Lifecycle\TestDocument`.
- Stored statuses are the enum's backed value (`pending_approval`, not `PendingApproval`).

## Review Focus

1. Nested `AuditActor::actingAs()` scopes: the inner user is recorded inside, and the outer user again after the inner closure returns (Task 2).
2. A document created inside an outer transaction that later rolls back leaves no orphan creation entry (Task 3).
3. A stale in-memory copy transitions from the stored state: entry `from_status` is the stored value, not the stale one (Task 3).
4. History shows system entries with `user: null` next to user entries, without a crash on the missing user (Task 4).
5. Multi-word states are stored as backed values (`pending_approval`) in both columns (Task 3).

---

### Task 1: Audit table, triggers, model, morph map and test wiring

**Files:**
- Create: `database/migrations/<timestamp>_create_document_audit_entries_table.php` (`php artisan make:migration create_document_audit_entries_table`)
- Create: `app/Models/DocumentAuditEntry.php` (`php artisan make:model DocumentAuditEntry`)
- Modify: `app/Providers/AppServiceProvider.php` (`boot()`)
- Modify: `tests/Support/Lifecycle/CreatesLifecycleTables.php` (`setUpCreatesLifecycleTables()`)
- Modify: `docker-compose.yml` (`mysql` service)
- Test: `tests/Feature/Audit/AuditEntryImmutabilityTest.php`, `tests/Feature/Audit/MySqlAuditTriggerTest.php`

**Interfaces:**
- Produces: table `document_audit_entries` (columns per spec: `id`, `auditable_type`, `auditable_id`, nullable `user_id` FK `restrictOnDelete`, nullable `from_status`, `to_status`, `created_at`; index `(auditable_type, auditable_id, id)`).
- Produces: `App\Models\DocumentAuditEntry` with `const UPDATED_AT = null`, `$guarded = ['id']` (only lifecycle code creates entries), casts `created_at` to `datetime`, `user(): BelongsTo`, `auditable(): MorphTo`. Uses `RefusesQuietWrites`. Overrides `save(array $options = []): bool` to throw `LogicException` when `$this->exists`, and `delete(): never` to always throw `LogicException`. Message: `Document audit entries are append-only.`
- Produces: `Relation::enforceMorphMap(['user' => User::class])` in `AppServiceProvider::boot()`.
- Produces: `CreatesLifecycleTables` setup now runs `Artisan::call('migrate')` before creating the fixture tables, and registers `Relation::morphMap(['test_document' => TestDocument::class])`.

- [ ] **Step 1: Write the failing tests** in `AuditEntryImmutabilityTest` (uses `CreatesLifecycleTables`; create an entry with `DocumentAuditEntry::create(['auditable_type' => 'test_document', 'auditable_id' => $doc->id, 'to_status' => 'draft'])`, or the first entry of `makeDocument()` once Task 3 lands; for now create directly):
  - `test_entry_cannot_be_updated_through_the_model`: `$entry->update(['to_status' => 'sent'])` throws `LogicException`; `fresh()->to_status` is still `'draft'`.
  - `test_entry_cannot_be_deleted_through_the_model`: `$entry->delete()` throws `LogicException`; the row count is unchanged.
  - `test_quiet_writes_are_refused_on_entries`: `saveQuietly`, `updateQuietly`, `deleteQuietly` each throw `LogicException`.
  - `test_database_refuses_raw_update`: `DB::table('document_audit_entries')->update(['to_status' => 'sent'])` throws `QueryException` whose message contains `document_audit_entries is append-only`.
  - `test_database_refuses_raw_delete`: same for `->delete()`.
  - `test_user_with_history_cannot_be_hard_deleted`: an entry with `user_id` set; `$user->delete()` throws `QueryException`.
- [ ] **Step 2: Run and see them fail**: `docker compose exec backend php artisan test --compact tests/Feature/Audit/AuditEntryImmutabilityTest.php`. Expected: FAIL (table or class missing).
- [ ] **Step 3: Write the migration.** `up()` creates the table, then triggers by `DB::getDriverName()`:
  - `sqlite`: `CREATE TRIGGER document_audit_entries_no_update BEFORE UPDATE ON document_audit_entries BEGIN SELECT RAISE(ABORT, 'document_audit_entries is append-only'); END` and the same with `_no_delete` / `BEFORE DELETE`.
  - `mysql`/`mariadb`: `CREATE TRIGGER document_audit_entries_no_update BEFORE UPDATE ON document_audit_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'document_audit_entries is append-only'`, and the same for delete.
  - Any other driver: throw `RuntimeException` (fail loudly, never skip). Do not catch trigger errors.
  - `down()`: drop both triggers if they exist, then the table.
- [ ] **Step 4: Write the model, morph map and test wiring** as in Interfaces.
- [ ] **Step 5: Run the new tests and the whole lifecycle suite**: `docker compose exec backend php artisan test --compact tests/Feature/Audit tests/Feature/Lifecycle`. Expected: all PASS. The two `*_known_gap` tests in `EntryPointGuardTest` still pass; they document bypasses the scanner of Task 5 addresses.
- [ ] **Step 6: Enable triggers on Docker MySQL.** In `docker-compose.yml` add `command: --log-bin-trust-function-creators=1` to the `mysql` service. Run `docker compose up -d mysql`, then check with `docker compose exec mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SHOW VARIABLES LIKE \"log_bin_trust_function_creators\""'`. Expected: `ON`.
- [ ] **Step 7: Write `MySqlAuditTriggerTest`.** It uses `RefreshDatabase` (not the fixture trait) and calls `markTestSkipped('Needs MySQL.')` in `setUp()` unless `DB::getDriverName() === 'mysql'`. Tests: `test_mysql_refuses_raw_update` and `test_mysql_refuses_raw_delete`, with the same assertions as on SQLite.
- [ ] **Step 8: Run it on SQLite (skipped) and on MySQL.** Create the test database once: `docker compose exec mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS erp_laravel_test; GRANT ALL ON erp_laravel_test.* TO erp;"'`. Run `docker compose exec -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_DATABASE=erp_laravel_test backend php artisan test --compact tests/Feature/Audit/MySqlAuditTriggerTest.php`. Expected: 2 PASS. On plain `php artisan test`: 2 skipped.

### Task 2: AuditActor service

**Files:**
- Create: `app/Services/AuditActor.php` (`php artisan make:class Services/AuditActor`)
- Modify: `app/Providers/AppServiceProvider.php` (`register()`: `$this->app->scoped(AuditActor::class)`)
- Test: `tests/Feature/Audit/AuditActorTest.php`

**Interfaces:**
- Produces: `final class App\Services\AuditActor` with:
  - `actingAs(?User $user, Closure $callback): mixed`: runs the callback with `$user` as the actor and returns its result. Restores the previous actor (including "no scope") in `finally`. Nests.
  - `current(): ?User`: the scoped actor when inside a scope (null there means a system action), otherwise `Auth::user()`.
- Scoped binding: reset per request and per queued job.

- [ ] **Step 1: Write failing tests:**
  - `test_current_is_the_logged_in_user_outside_a_scope`: after `$this->actingAs($user)`, `current()->is($user)`.
  - `test_current_is_null_with_nobody_logged_in`.
  - `test_scope_wins_over_logged_in_user`: logged in as A, `actingAs(B, fn () => current())` returns B.
  - `test_null_scope_records_system_even_when_logged_in`: logged in as A, `actingAs(null, ...)` sees null.
  - `test_scope_is_restored_after_exception`: the callback throws `RuntimeException`; afterwards `current()` is A again.
  - `test_nested_scopes_restore_the_outer_actor` (Review Focus 1): outer B, inner C; inside the inner closure C, after it B, after both A.
  - `test_acting_as_returns_the_callback_result`.
- [ ] **Step 2: Run and see them fail**: `docker compose exec backend php artisan test --compact tests/Feature/Audit/AuditActorTest.php`.
- [ ] **Step 3: Implement.** Hold `private bool $scoped = false` and `private ?User $user = null`; save and restore both in `actingAs`.
- [ ] **Step 4: Run and see them pass.**

### Task 3: Write entries on creation and on every transition

**Files:**
- Modify: `app/Concerns/HasLifecycle.php`
- Test: `tests/Feature/Audit/AuditTrailRecordingTest.php` (uses `CreatesLifecycleTables`)

**Interfaces:**
- Consumes: `DocumentAuditEntry` (Task 1), `AuditActor::current()` (Task 2).
- Produces on `HasLifecycle`:
  - `auditEntries(): MorphMany`, related `DocumentAuditEntry`, `morphMany(DocumentAuditEntry::class, 'auditable')->orderBy('id')`.
  - `save(array $options = []): bool` override: when `! $this->exists`, wraps `parent::save($options)` in `DB::transaction`; otherwise calls `parent::save($options)` directly.
  - A `static::created` listener in `bootHasLifecycle()` writing the creation entry (`from_status` null, `to_status` the initial state's value).
  - `transitionTo()` writes the entry after `$this->save()` and inside the existing inner `try`, with `from_status` = the stored status read under the lock and `to_status` = `$to->value`. Its signature is unchanged; the actor comes from `app(AuditActor::class)->current()`.
  - A private `recordAuditEntry(?DocumentStatus $from, DocumentStatus $to): void`.
- Update the trait's PHPDoc to mention the audit entries.

- [ ] **Step 1: Write failing tests:**
  - `test_creation_records_entry_with_null_from`: `makeDocument()` gives one entry: `from_status` null, `to_status` `'draft'`, `auditable_type` `'test_document'`, `auditable_id` = doc id, `created_at` not null.
  - `test_transition_records_from_and_to`: Draft→Sent gives entries `[null→draft, draft→sent]` in id order.
  - `test_multi_word_states_are_stored_as_backed_values` (Review Focus 5): Draft→PendingApproval stores `'pending_approval'`; then PendingApproval→Confirmed stores from `'pending_approval'`.
  - `test_logged_in_user_is_recorded`: `$this->actingAs($user)`, transition; `user_id` = user id on both entries.
  - `test_no_user_records_system_action`: `user_id` null.
  - `test_audit_actor_scope_is_recorded_for_creation_and_transition`: inside `app(AuditActor::class)->actingAs($user, ...)`, create and transition; both entries carry the user.
  - `test_refused_transition_writes_no_entry`: Draft→Confirmed throws `InvalidTransition`; still one entry.
  - `test_pending_changes_writes_no_entry`: set `supplier` without saving, transition throws; one entry.
  - `test_failing_entry_rolls_back_the_transition`: register `DocumentAuditEntry::creating(fn () => throw new RuntimeException('boom'))` after `makeDocument()`; transition to Sent throws `RuntimeException`; `fresh()->status` is Draft, the in-memory status is Draft, and there is one entry.
  - `test_failing_entry_rolls_back_the_creation`: same listener before `TestDocument::create(...)`; throws; `TestDocument::count()` is 0.
  - `test_creation_inside_rolled_back_outer_transaction_leaves_no_entry` (Review Focus 2): `DB::transaction` that creates and then throws; 0 documents, 0 entries.
  - `test_stale_copy_transitions_from_the_stored_state` (Review Focus 3): `$a = makeDocument(); $b = TestDocument::find($a->id);` transition `$a` to Sent, then `$b` to Confirmed; the last entry is `sent→confirmed`, with ids increasing.
  - `test_document_lines_write_no_entries`: creating a `TestDocumentLine` adds no entry.
- [ ] **Step 2: Run and see them fail**: `docker compose exec backend php artisan test --compact tests/Feature/Audit/AuditTrailRecordingTest.php`.
- [ ] **Step 3: Implement** as in Interfaces. Capture `$from = $this->lifecycleStatus()` right after `setRawAttributes($storedAttributes, true)`.
- [ ] **Step 4: Run Audit and Lifecycle suites**: `docker compose exec backend php artisan test --compact tests/Feature/Audit tests/Feature/Lifecycle`. Expected: all PASS.

### Task 4: History endpoint and entry resource

**Files:**
- Create: `app/Http/Resources/DocumentAuditEntryResource.php` (`php artisan make:resource DocumentAuditEntryResource`)
- Create: `app/Http/Controllers/ShowDocumentHistory.php` (`php artisan make:controller ShowDocumentHistory --invokable`)
- Test: `tests/Feature/Audit/DocumentHistoryEndpointTest.php` (uses `CreatesLifecycleTables`)

**Interfaces:**
- Consumes: `HasLifecycle::auditEntries()` (Task 3).
- Produces: `DocumentAuditEntryResource::toArray(Request $request): array` returning `id`, `from_status`, `to_status`, `user` (`['id' => ..., 'name' => ...]`, or null when `user_id` is null), and `created_at` as `toIso8601String()`. PHPDoc: `@return array{id: int, from_status: ?string, to_status: string, user: array{id: int, name: string}|null, created_at: string}`.
- Produces: `__invoke(Request $request): AnonymousResourceCollection`. It reads the morph alias from route default `documentType` (`$request->route('documentType')`) and the key from route parameter `document` (`$request->route('document')`). It resolves the class with `Relation::getMorphedModel()` and finds the document with `newQueryWithoutScopes()->findOrFail()` (404). It throws `LogicException` if the class is unknown or does not use `HasLifecycle` (a route misconfiguration). It returns `DocumentAuditEntryResource::collection($document->auditEntries()->with('user')->get())`.
- Route pattern for future documents (PHPDoc on the class): `Route::get('/purchase-orders/{document}/history', ShowDocumentHistory::class)->defaults('documentType', 'purchase_order')->middleware('auth:sanctum');`

- [ ] **Step 1: Write failing tests.** In `setUp`, register `Route::get('/api/__test/documents/{document}/history', ShowDocumentHistory::class)->defaults('documentType', 'test_document')->middleware('auth:sanctum')`. Log in with `Sanctum::actingAs($user)`.
  - `test_history_is_returned_oldest_first`: Draft→Sent→Confirmed; `data.*.to_status` is `['draft', 'sent', 'confirmed']` and `data.*.from_status` is `[null, 'draft', 'sent']`.
  - `test_entry_shape`: `assertJsonStructure(['data' => [['id', 'from_status', 'to_status', 'user', 'created_at']]])`; `data.0.user` is `['id' => $user->id, 'name' => $user->name]`; `created_at` parses as ISO 8601.
  - `test_system_entries_show_null_user` (Review Focus 4): create with nobody logged in, then log in and transition; `data.0.user` is null and `data.1.user.id` is the user's.
  - `test_requires_authentication`: no login gives 401.
  - `test_missing_document_returns_404`.
  - `test_only_this_documents_entries_are_listed`: two documents; each history holds only its own entries.
- [ ] **Step 2: Run and see them fail**: `docker compose exec backend php artisan test --compact tests/Feature/Audit/DocumentHistoryEndpointTest.php`.
- [ ] **Step 3: Implement** the resource and the controller.
- [ ] **Step 4: Run and see them pass.**

### Task 5: Guard-bypass architecture test

**Files:**
- Create: `tests/Support/Architecture/GuardBypassScanner.php`
- Test: `tests/Feature/Architecture/GuardBypassTest.php`

**Interfaces:**
- Produces: `final class Tests\Support\Architecture\GuardBypassScanner` with:
  - `__construct(private array $guardedModels)` where `@param array<string, string> $guardedModels` maps short class name to table (for example `['PurchaseOrder' => 'purchase_orders']`).
  - `static discover(string $appPath): self`: finds classes under `app/` whose source uses `HasLifecycle` or `LocksWithParentDocument`, and maps each to `(new $class)->getTable()`.
  - `scanSource(string $path, string $source): list<string>`: violations as `"<path>: <rule>"`. Comments are stripped first with `token_get_all`. Rules:
    1. `withoutEvents(` anywhere.
    2. `DB::table('<guarded table>')` with `->update(`, `->insert`, `->delete(` or `->upsert(` in the same statement.
    3. `DB::update|insert|delete|statement|unprepared(` whose string argument names a guarded table.
    4. A static call on a guarded model whose statement contains `->update(`, `->delete(`, `->forceDelete(`, `->increment(` or `->decrement(` and none of `find(`, `findOrFail(`, `first(`, `firstOrFail(`, `sole(` (those return a model, so its events fire), or that calls `::insert`, `::insertOrIgnore` or `::upsert`.
  - `scanDirectory(string $path): list<string>`: runs `scanSource` over every `.php` file.
  - Relation writes such as `$po->lines()->update()` are not detectable this way. Say so in the class PHPDoc.

- [ ] **Step 1: Write failing tests** with a scanner built on `['PurchaseOrder' => 'purchase_orders', 'PurchaseOrderLine' => 'purchase_order_lines']` and inline source strings:
  - `test_flags_without_events`.
  - `test_flags_raw_table_update_on_guarded_table` (`DB::table('purchase_orders')->where('id', 1)->update([...])`).
  - `test_allows_raw_table_update_on_other_table` (`DB::table('stock_levels')->update(...)` gives no violations).
  - `test_flags_raw_statement_naming_guarded_table` (`DB::statement('UPDATE purchase_orders SET status = ...')`).
  - `test_flags_builder_update_on_guarded_model` (`PurchaseOrder::where('id', 1)->update([...])`) and the same for a line model.
  - `test_flags_static_insert_and_upsert`.
  - `test_allows_instance_update_after_find` (`PurchaseOrder::findOrFail(1)->update([...])` gives none).
  - `test_ignores_patterns_inside_comments`.
  - `test_app_directory_has_no_bypasses`: `GuardBypassScanner::discover(app_path())->scanDirectory(app_path())`, minus an `ALLOWED` constant (`array<string, string>` path => reason, empty now), equals `[]`.
- [ ] **Step 2: Run and see them fail**: `docker compose exec backend php artisan test --compact tests/Feature/Architecture/GuardBypassTest.php`.
- [ ] **Step 3: Implement** as in Interfaces.
- [ ] **Step 4: Run and see them pass.**

### Task 6: Full verification

- [ ] **Step 1:** `docker compose exec backend vendor/bin/pint --dirty --format agent`. Expected: no remaining issues.
- [ ] **Step 2:** `docker compose exec backend php artisan test --compact`. Expected: all pass; the MySQL trigger tests are skipped.
- [ ] **Step 3:** Repeat the MySQL run from Task 1 Step 8. Expected: PASS.
- [ ] **Step 4:** `docker compose exec backend php artisan migrate` on the dev database, then `docker compose exec backend php artisan migrate:rollback --step=1` and `migrate` again. Expected: the triggers are created, dropped and recreated without error.
- [ ] **Step 5:** `docker compose exec backend composer audit`. Expected: no advisories (the third CI check).
- [ ] **Step 6:** Hand over for the user's review: list the changed files. Commits, push, PR and the Notion move to "In review" wait for the user's go-ahead.
