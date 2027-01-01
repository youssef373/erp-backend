# BE-8 Manage Users Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let an Admin create, edit, deactivate and reactivate users and set their roles through the API, while always keeping at least one active Admin.

**Architecture:** A `UserManagementService` holds the rules and does each check and save in one transaction, queueing updates on a lock of the Admin role row. A thin `UserController` with form requests and a `UserResource` exposes it. The existing role endpoints and seeder keep `manage-users` on the Admin role only.

**Tech Stack:** Laravel 13, PHP 8.4, spatie/laravel-permission, Sanctum 4, PHPUnit, SQLite (tests), MySQL 8.4 (Docker and production).

**Spec:** `docs/superpowers/specs/2027-01-01-manage-users-design.md`

## Global Constraints

- Run every PHP command inside Docker: `docker compose exec backend <command>`.
- Create files with `php artisan make:* --no-interaction` where a generator exists.
- PHPDoc on every class and method, explicit parameter and return types, curly braces always. Match `RoleController` and `StoreRoleRequest`.
- Run `vendor/bin/pint --dirty --format agent` after PHP changes.
- **No commits, pushes or PRs during the build.** The user reviews first, then asks for one commit per file in dependency order, with no AI signature lines. The tasks therefore have no commit steps.
- Use the `UserRole` and `UserPermission` enums in application code, not string literals.
- Passwords: at least 8 characters. Page size: 15 by default, 100 at most.
- Last-Admin refusal: HTTP 409, code `user.last_admin`, message `The last active Admin cannot be deactivated or lose the Admin role.`

## Review Focus

1. Saving a user without changing their email is accepted, not refused as a duplicate (Task 3).
2. Editing only the name leaves the password, roles, active state and API tokens alone (Task 2).
3. Another Admin who is deactivated does not count as a remaining Admin (Task 2).
4. Deleting a custom role that is someone's only role would leave them with none; it is refused (Task 1).
5. The password never appears in any user response (Task 3).

---

### Task 1: Lock the permissions and protect roles in use

**Files:**
- Modify: `app/Http/Requests/Api/V1/SyncRolePermissionsRequest.php` (`after()` and the class PHPDoc)
- Modify: `app/Http/Controllers/Api/V1/RoleController.php` (`destroy()`)
- Modify: `database/seeders/RolesAndPermissionsSeeder.php` (`run()` and its PHPDoc)
- Test: `tests/Feature/Auth/RolesAndPermissionsApiTest.php`, `tests/Feature/Auth/RolesAndPermissionsTest.php`

**Interfaces:**
- Produces: the guarantee that only the `admin` role holds `manage-users`. Later tasks check only the `manage-users` ability.

- [ ] **Step 1: Write the failing API tests** in `RolesAndPermissionsApiTest`

```php
public function test_admin_role_cannot_lose_manage_users(): void
{
    $role = Role::findByName('admin', 'web');
    $this->actingAsAdmin();

    $this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => ['manage-roles']])
        ->assertUnprocessable()
        ->assertJsonPath('error.errors.permissions.0', 'The admin role must keep the manage-users permission.');

    $this->assertTrue($role->fresh()->hasPermissionTo('manage-users'));
}

#[TestWith(['manager'])]
#[TestWith(['inventory-clerk'])]
public function test_manage_users_cannot_be_given_to_another_role(string $name): void
{
    $role = Role::findOrCreate($name, 'web');
    $this->actingAsAdmin();

    $this->putJson("/api/v1/roles/{$role->id}/permissions", ['permissions' => ['view-reports', 'manage-users']])
        ->assertUnprocessable()
        ->assertJsonPath('error.errors.permissions.0', 'Only the admin role can have the manage-users permission.');

    $this->assertFalse($role->fresh()->hasPermissionTo('manage-users'));
}

public function test_role_assigned_to_a_user_cannot_be_deleted(): void
{
    $role = Role::create(['name' => 'inventory-clerk', 'guard_name' => 'web']);
    $user = User::factory()->create()->assignRole($role);
    $this->actingAsAdmin();

    $this->deleteJson("/api/v1/roles/{$role->id}")
        ->assertConflict()
        ->assertJsonPath('error.code', 'role.in_use');

    $this->assertTrue($user->fresh()->hasRole('inventory-clerk'));
}
```

- [ ] **Step 2: Write the failing seeder test** in `RolesAndPermissionsTest`

```php
public function test_reseeding_restores_the_locked_permissions(): void
{
    Role::findByName('admin')->revokePermissionTo(['manage-users', 'manage-roles']);
    Role::findByName('manager')->givePermissionTo('manage-users');

    $this->seed(RolesAndPermissionsSeeder::class);

    $this->assertTrue($this->userWithRoles('admin')->can('manage-users'));
    $this->assertTrue($this->userWithRoles('admin')->can('manage-roles'));
    $this->assertFalse($this->userWithRoles('manager')->can('manage-users'));
    $this->assertTrue($this->userWithRoles('manager')->can('view-reports'));
}
```

- [ ] **Step 3: Run both files and see the new tests fail**

Run: `docker compose exec backend php artisan test --compact tests/Feature/Auth/RolesAndPermissionsApiTest.php tests/Feature/Auth/RolesAndPermissionsTest.php`
Expected: the five new cases FAIL, everything else passes.

- [ ] **Step 4: Implement the locks**

- `after()`: for `admin`, require `manage-roles` and `manage-users`, one error for each missing one. For any other role, refuse `manage-users`.
- `destroy()`: after the built-in check, return 409 `role.in_use` with the message `This role is assigned to users. Remove it from them first.` when `$role->users()->exists()`.
- Seeder: inside the existing transaction, after the role loop, give `admin` both permissions and revoke `manage-users` from every other role that has it, custom roles included.

- [ ] **Step 5: Run the same command again**

Expected: PASS. An existing test that syncs the admin role without `manage-users` may need it added to its payload; do not loosen its assertions.

---

### Task 2: User management service

**Files:**
- Create: `app/Services/UserManagementService.php`
- Create: `app/Exceptions/LastActiveAdmin.php`
- Modify: `app/Exceptions/ApiExceptionRenderer.php` (`register()`)
- Modify: `database/factories/UserFactory.php`
- Test: `tests/Feature/Users/UserManagementServiceTest.php`

**Interfaces:**
- Produces:
  - `UserManagementService::create(array $attributes): User`, with `array{name: string, email: string, password: string, roles: list<string>}`
  - `UserManagementService::update(User $user, array $changes): User`, with `array{name?: string, email?: string, password?: string, roles?: list<string>, is_active?: bool}`; throws `LastActiveAdmin`
  - `LastActiveAdmin extends DomainException`, built with `LastActiveAdmin::cannotBeRemoved(): self`
  - `UserFactory::inactive(): static`

- [ ] **Step 1: Write the failing tests.** Use `RefreshDatabase`, seed `RolesAndPermissionsSeeder` in `setUp()`, and add two helpers: `service(): UserManagementService` from the container, and `admin(): User`, an active user with the `admin` role.

```php
public function test_creates_an_active_user_with_roles_and_a_hashed_password(): void
{
    $user = $this->service()->create([
        'name' => 'Mona', 'email' => 'mona@example.com', 'password' => 'first-password',
        'roles' => ['sales-rep', 'warehouse-keeper'],
    ]);

    $this->assertTrue($user->fresh()->is_active);
    $this->assertEqualsCanonicalizing(['sales-rep', 'warehouse-keeper'], $user->fresh()->getRoleNames()->all());
    $this->assertTrue(Hash::check('first-password', $user->fresh()->password));
}

#[TestWith([['is_active' => false]])]
#[TestWith([['roles' => ['manager']]])]
public function test_last_active_admin_is_protected(array $changes): void
{
    $admin = $this->admin();
    User::factory()->inactive()->create()->assignRole('admin');

    try {
        $this->service()->update($admin, ['name' => 'Changed', ...$changes]);
        $this->fail('The last active Admin was removed.');
    } catch (LastActiveAdmin) {
        $this->assertTrue($admin->fresh()->is_active);
        $this->assertTrue($admin->fresh()->hasRole('admin'));
        $this->assertNotSame('Changed', $admin->fresh()->name);
    }
}

#[TestWith([['is_active' => false]])]
#[TestWith([['roles' => ['manager']]])]
public function test_admin_can_be_removed_while_another_is_active(array $changes): void
{
    $this->admin();
    $leaving = $this->admin();

    $this->service()->update($leaving, $changes);

    $this->assertSame(1, User::role('admin')->where('is_active', true)->count());
}

public function test_last_admin_can_still_be_edited_and_gain_roles(): void
{
    $admin = $this->admin();

    $this->service()->update($admin, ['name' => 'Renamed', 'roles' => ['admin', 'manager'], 'is_active' => true]);

    $this->assertSame('Renamed', $admin->fresh()->name);
    $this->assertTrue($admin->fresh()->hasRole('manager'));
}

#[TestWith([['is_active' => false]])]
#[TestWith([['password' => 'new-password']])]
public function test_deactivation_and_password_reset_cancel_tokens_and_remember_me(array $changes): void
{
    $user = User::factory()->create()->assignRole('sales-rep');
    $user->createToken('test');
    $rememberToken = $user->remember_token;

    $this->service()->update($user, $changes);

    $this->assertSame(0, $user->tokens()->count());
    $this->assertNotSame($rememberToken, $user->fresh()->remember_token);
}

public function test_editing_only_the_name_changes_nothing_else(): void
{
    $user = User::factory()->create()->assignRole('sales-rep');
    $user->createToken('test');
    $before = $user->fresh()->only(['email', 'password', 'remember_token', 'is_active']);

    $this->service()->update($user, ['name' => 'Renamed']);

    $this->assertSame($before, $user->fresh()->only(['email', 'password', 'remember_token', 'is_active']));
    $this->assertSame(['sales-rep'], $user->fresh()->getRoleNames()->all());
    $this->assertSame(1, $user->tokens()->count());
}

public function test_user_can_be_reactivated(): void
{
    $user = User::factory()->inactive()->create()->assignRole('sales-rep');

    $this->service()->update($user, ['is_active' => true]);

    $this->assertTrue($user->fresh()->is_active);
}
```

- [ ] **Step 2: Run them and see them fail**

Run: `docker compose exec backend php artisan test --compact tests/Feature/Users/UserManagementServiceTest.php`
Expected: FAIL, the service class does not exist.

- [ ] **Step 3: Implement the exception, its renderer and the factory state**

The renderer follows the `DocumentLocked` one and uses the status, code and message in Global Constraints.

- [ ] **Step 4: Implement the service**

`create()` saves the user and assigns the roles in one transaction. `update()` runs in one transaction, in this order, because MySQL would otherwise count from an old snapshot:

1. Lock the `admin` role row with `lockForUpdate()`. This must be the first query.
2. Read the user again with `lockForUpdate()`; do not trust the instance passed in.
3. If the user is an active Admin now and would not be one afterwards, count the other active Admins with a locking read. Throw `LastActiveAdmin` if there are none.
4. Save the changed fields, and sync roles only if `roles` was sent.
5. If a password was sent, or the user went from active to inactive, delete their API tokens and set a new random remember token.

Return the refreshed user with `roles` loaded.

- [ ] **Step 5: Run the same command again**

Expected: PASS.

---

### Task 3: User endpoints

**Files:**
- Create: `app/Http/Controllers/Api/V1/UserController.php`
- Create: `app/Http/Requests/Api/V1/ListUsersRequest.php`, `StoreUserRequest.php`, `UpdateUserRequest.php`
- Create: `app/Http/Resources/UserResource.php`
- Modify: `routes/api.php` (v1 group)
- Test: `tests/Feature/Api/V1/UsersTest.php`

**Interfaces:**
- Consumes: `UserManagementService::create()` and `update()`, `LastActiveAdmin` rendered as 409, `UserFactory::inactive()` (Task 2).
- Produces: routes `api.v1.users.index|store|show|update`; a user as `{id, name, email, is_active, roles}`, where `roles` is a sorted list of role names.

- [ ] **Step 1: Write the failing tests.** Same setup and `admin()` helper as Task 2. Sign in with `actingAs($user, 'sanctum')` unless stated.

| Test | Asserts |
|---|---|
| `test_only_an_admin_can_manage_users`, for each of `manager`, `purchasing-officer`, `sales-rep`, `warehouse-keeper` | 403 on list, create, show and update; the target user is unchanged |
| `test_guest_is_refused` | 401 on `GET /api/v1/users` |
| `test_lists_users_by_name_with_roles_and_state` | Names in order, including an inactive user with `is_active` false; `meta` has `current_page`, `last_page`, `per_page` 15 and `total` |
| `test_page_size_is_capped` | `per_page=101` gives 422 |
| `test_admin_creates_a_user_who_can_sign_in` | 201; `data` has exactly the keys `id, name, email, is_active, roles`; `POST /api/login` with the same email and password gives 200 |
| `test_invalid_user_is_rejected` (data provider) | 422 with an error on the named field: missing name; malformed email; email already used; 7-character password; missing `roles`; `roles` as `[]`; unknown role name |
| `test_update_rejects_invalid_values` (data provider) | 422 for: another user's email; 7-character password; `roles` as `[]`; `is_active` as `"maybe"` |
| `test_user_can_be_saved_with_the_same_email` | `PUT` with their current email and a new name gives 200 |
| `test_admin_deactivates_and_reactivates_a_user` | `PUT is_active` false, then true; each response and the database show the new state |
| `test_last_active_admin_gets_a_conflict` | An Admin deactivating themselves gives 409, `error.code` is `user.last_admin`, message as in Global Constraints |
| `test_users_cannot_be_deleted` | `DELETE /api/v1/users/{id}` gives 405 and the user still exists |
| `test_unknown_user_is_not_found` | `GET /api/v1/users/999999` gives 404 |

Two more need their own setup:

```php
public function test_password_reset_ends_an_open_browser_session(): void
{
    $user = User::factory()->create()->assignRole('sales-rep');
    $this->withHeader('Origin', 'http://localhost');
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    $this->getJson('/api/user')->assertOk();

    app(UserManagementService::class)->update($user, ['password' => 'new-password']);
    $this->app['auth']->forgetGuards();

    $this->getJson('/api/user')->assertUnauthorized();
}
```

This one passes before the endpoints exist, because Sanctum does the work. Prove it is real: remove the `update()` call, see it fail, then put it back.

```php
// In tests/Feature/Audit/AuditTrailRecordingTest.php, using its existing document helpers
public function test_deactivated_user_stays_on_the_history_they_created(): void
{
    $author = User::factory()->create();
    $this->actingAs($author);
    $this->makeDocument();

    app(UserManagementService::class)->update($author, ['is_active' => false]);

    $this->assertTrue(DocumentAuditEntry::query()->sole()->user->is($author));
}
```

That test class must also seed `RolesAndPermissionsSeeder` inside this test, since the service locks the Admin role row.

- [ ] **Step 2: Run them and see them fail**

Run: `docker compose exec backend php artisan test --compact tests/Feature/Api/V1/UsersTest.php tests/Feature/Audit/AuditTrailRecordingTest.php`
Expected: the endpoint tests FAIL with 404; the session and history tests pass.

- [ ] **Step 3: Implement the endpoints**

- Route: `Route::apiResource('users', UserController::class)->except('destroy')->names('users')`.
- Authorization: `manage-users` in each form request's `authorize()`, and `Gate::authorize()` in `show()`.
- `index()`: order by `name` then `id`, load `roles` up front, and build `meta` like `AuditEntryController`.
- Roles must exist on the `web` guard and be distinct. Update rules are the create rules with `sometimes`, plus `is_active` as a boolean, and the unique email rule ignores the user being edited.
- Create ignores a sent `is_active`; new users are active.

- [ ] **Step 4: Run the same command again**

Expected: PASS.

---

### Task 4: Prove the last-Admin rule under simultaneous requests

**Files:**
- Create: `tests/Feature/Users/MySqlLastActiveAdminTest.php`
- Modify: `.github/workflows/ci.yml` (the "Run MySQL-specific tests" command)

**Interfaces:**
- Consumes: `UserManagementService::update()`, `LastActiveAdmin` (Task 2).

- [ ] **Step 1: Write the test** `test_two_admins_deactivated_at_the_same_moment_leave_one_active`

Follow `MySqlDocumentNumberingTest`: skip unless the driver is `mysql`, and start real PHP processes with Symfony `Process`. Use `DatabaseMigrations`, since the workers must see committed rows.

- Repeat 5 rounds, each starting with exactly two active Admins.
- Start two workers, one deactivating each Admin. Both wait for the same start time, passed in about 2 seconds ahead, so they collide.
- A worker prints `done` or, on `LastActiveAdmin`, `refused`.
- Assert each round: both workers exit successfully, the outputs are one `done` and one `refused`, and exactly one active Admin remains.

- [ ] **Step 2: Run it on MySQL**

Run: `docker compose exec -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_DATABASE=erp_laravel_test backend php artisan test tests/Feature/Users/MySqlLastActiveAdminTest.php`
Expected: PASS.

- [ ] **Step 3: Prove the test catches the bug**

Temporarily remove every `lockForUpdate()` from the service and run it again. Expected: FAIL with no active Admin left. Restore the locks and see it PASS.

- [ ] **Step 4: Add the file to the CI command and run the whole suite**

Run: `docker compose exec backend vendor/bin/pint --dirty --format agent`, then `docker compose exec backend php artisan test --compact`
Expected: no style errors; all tests pass, with the MySQL-only tests skipped.
