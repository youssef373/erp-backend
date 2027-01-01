# BE-8: Admin manages users and their roles

## Why

Admins need to add staff, give them roles and shut off access when they leave, without touching the database. The records those people created must stay intact. The frontend card FE-7 builds its screens on these endpoints.

## Goals

- An Admin can create, edit, deactivate and reactivate users, and assign or remove their roles.
- Nobody else can manage users, including a Manager.
- A deactivated user stays on the documents and history they created.
- There is always at least one active Admin.

## Not in this story

- Changing your own password, forgot-password and email invitations.
- Deleting users.
- A change history for users and roles. The audit trail stays about documents.
- Forcing a password change at first sign-in.

## Rules

**Who can manage users**
- `manage-users` belongs to the Admin role only. Giving it to another role is refused.
- The Admin role cannot lose `manage-users` or `manage-roles`.
- The roles seeder, which runs on every deploy, restores both on Admin and removes `manage-users` from any other role that already has it.

**Users**
- A user has a name, a unique email, a password (at least 8 characters), an active flag and at least one role.
- The Admin sets the first password, and can reset it when editing the user.
- New users are active.
- Users are never deleted.
- A role that is still assigned to a user cannot be deleted (409, code `role.in_use`), since that could leave them with no role. Added while planning.

**Last active Admin**
- A change that would deactivate the last active Admin, or remove their Admin role, is refused. This includes the Admin doing it to themselves.
- With another active Admin, an Admin may deactivate or demote themselves.
- Two such requests at the same moment cannot both succeed.

**Signing out**
- Deactivating a user or resetting their password cancels their API tokens and "remember me".
- A password reset also ends their open browser sessions. This includes an Admin resetting their own.
- A deactivated user is already refused on every request. Their old browser session is not destroyed, so if they are reactivated before it expires (2 hours idle) it works again.

## API

All under `/api/v1`, for signed-in, active users holding `manage-users`.

| Request | What it does |
|---|---|
| `GET /users` | List users with their roles and active state, by name, 15 per page (at most 100) |
| `POST /users` | Create a user: `name`, `email`, `password`, `roles` |
| `GET /users/{user}` | Show one user |
| `PUT /users/{user}` | Change any of `name`, `email`, `password`, `roles`, `is_active` |

- `roles` is a list of role names and replaces the user's current roles.
- Deactivating and reactivating are `PUT` with `is_active`.
- A user is returned as `id`, `name`, `email`, `is_active` and `roles`.
- Breaking the last-Admin rule returns 409 with code `user.last_admin`.
- Breaking a permission lock on the roles screen returns 422, like the existing `manage-roles` check.

## Approaches

1. **A user management service (chosen).** Thin endpoints; one class holds the rules and does the check and the save in one transaction, like `BusinessSettingsService`. Costs one extra class.
2. **Rules in request validation and the controller.** Less code, but the last-Admin check is separate from the save, so two simultaneous requests could both pass.
3. **Guards on the user model.** Would catch writes from anywhere, but role changes do not fire the user model's save events, leaving a gap.

## How it is built

- `UserManagementService` creates and updates users. It locks the Admin role row inside the transaction before counting active Admins, so competing changes queue up.
- A `UserController`, form requests and `UserResource`, following the roles endpoints and the `ApiResponse` envelope.
- `SyncRolePermissionsRequest` gains the two permission locks.
- Built test-first. SQLite ignores row locks, so the simultaneous-request case needs a check against MySQL.
