<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreRoleRequest;
use App\Http\Requests\Api\V1\SyncRolePermissionsRequest;
use App\Http\Requests\Api\V1\UpdateRoleRequest;
use App\Http\Resources\RoleResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * CRUD for roles and their permissions, so access control can be administered
 * dynamically from the dashboard instead of being hardcoded in enums.
 *
 * Roles listed in UserRole are built in: their permissions can change, but they
 * cannot be renamed or deleted.
 */
class RoleController extends Controller
{
    /**
     * List all roles.
     */
    public function index(): JsonResponse
    {
        $this->authorizeManageRoles();

        $roles = Role::query()->with('permissions')->orderBy('name')->get();

        return ApiResponse::ok(RoleResource::collection($roles));
    }

    /**
     * Create a new role.
     */
    public function store(StoreRoleRequest $request): JsonResponse
    {
        $role = Role::create($request->validatedData());

        return ApiResponse::created(new RoleResource($role->load('permissions')));
    }

    /**
     * Show a single role with its permissions.
     */
    public function show(Role $role): JsonResponse
    {
        $this->authorizeManageRoles();

        return ApiResponse::ok(new RoleResource($role->load('permissions')));
    }

    /**
     * Update an existing role.
     */
    public function update(UpdateRoleRequest $request, Role $role): JsonResponse
    {
        if ($this->isBuiltIn($role) && $request->validated('name', $role->name) !== $role->name) {
            return $this->builtInError();
        }

        $role->update($request->validated());

        return ApiResponse::ok(new RoleResource($role->load('permissions')));
    }

    /**
     * Delete a role. A role that users still hold is kept, since deleting it
     * could leave them without any role.
     */
    public function destroy(Role $role, PermissionRegistrar $registrar): JsonResponse
    {
        $this->authorizeManageRoles();

        if ($this->isBuiltIn($role)) {
            return $this->builtInError();
        }

        // Giving a user the role needs this row too, so it waits until the
        // delete is done, and the delete waits for it. Locking has to be the
        // first query, or MySQL would not see a user added during the wait.
        $isDeleted = DB::transaction(function () use ($role): bool {
            $role = Role::query()->lockForUpdate()->findOrFail($role->getKey());

            if ($role->users()->exists()) {
                return false;
            }

            $role->delete();

            return true;
        });

        if (! $isDeleted) {
            return ApiResponse::error(
                'role.in_use',
                'This role is assigned to users. Remove it from them first.',
                null,
                409,
            );
        }

        $registrar->forgetCachedPermissions();

        return ApiResponse::ok(null);
    }

    /**
     * Authorize the current user to manage roles.
     */
    private function authorizeManageRoles(): void
    {
        if (! Gate::allows('manage-roles')) {
            abort(403);
        }
    }

    /**
     * Whether this is one of the roles the application ships with.
     */
    private function isBuiltIn(Role $role): bool
    {
        return UserRole::tryFrom($role->name) !== null;
    }

    /**
     * The response for an attempt to rename or delete a built-in role.
     */
    private function builtInError(): JsonResponse
    {
        return ApiResponse::error(
            'role.built_in',
            'Built-in roles cannot be renamed or deleted.',
            null,
            409,
        );
    }

    /**
     * Sync a role's permissions. Replaces all existing permissions with the
     * provided list.
     *
     * The package clears its cache before its transaction commits, so a request
     * arriving in between can cache the old grants again. Clearing the cache
     * once more after the commit removes them.
     */
    public function syncPermissions(
        SyncRolePermissionsRequest $request,
        Role $role,
        PermissionRegistrar $registrar,
    ): JsonResponse {
        $role->syncPermissions($request->validated('permissions'));
        $registrar->forgetCachedPermissions();

        return ApiResponse::ok(new RoleResource($role->load('permissions')));
    }
}
