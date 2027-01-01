<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserPermission;
use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StorePermissionRequest;
use App\Http\Requests\Api\V1\UpdatePermissionRequest;
use App\Http\Resources\PermissionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;

/**
 * CRUD for permissions, so roles and access control can be administered
 * dynamically from the dashboard instead of being hardcoded in enums.
 *
 * Permissions listed in UserPermission are built in: the code checks them by
 * name, so they cannot be renamed or deleted.
 */
class PermissionController extends Controller
{
    /**
     * List all permissions.
     */
    public function index(): JsonResponse
    {
        $this->authorizeManageAccess();

        $permissions = Permission::query()->orderBy('name')->get();

        return ApiResponse::ok(PermissionResource::collection($permissions));
    }

    /**
     * Create a new permission.
     */
    public function store(StorePermissionRequest $request): JsonResponse
    {
        $permission = Permission::create($request->validatedData());

        return ApiResponse::created(new PermissionResource($permission));
    }

    /**
     * Show a single permission.
     */
    public function show(Permission $permission): JsonResponse
    {
        $this->authorizeManageAccess();

        return ApiResponse::ok(new PermissionResource($permission));
    }

    /**
     * Update an existing permission.
     */
    public function update(UpdatePermissionRequest $request, Permission $permission): JsonResponse
    {
        if ($this->isBuiltIn($permission) && $request->validated('name', $permission->name) !== $permission->name) {
            return $this->builtInError();
        }

        $permission->update($request->validated());

        return ApiResponse::ok(new PermissionResource($permission));
    }

    /**
     * Delete a permission.
     */
    public function destroy(Permission $permission): JsonResponse
    {
        Gate::authorize('manage-roles');

        if ($this->isBuiltIn($permission)) {
            return $this->builtInError();
        }

        $permission->delete();

        return ApiResponse::ok(null);
    }

    /**
     * Authorize the current user to read permissions. Changing them needs
     * `manage-roles`.
     */
    private function authorizeManageAccess(): void
    {
        if (! (Gate::allows('manage-roles') || Gate::allows('manage-users'))) {
            abort(403);
        }
    }

    /**
     * Whether the code checks this permission by name.
     */
    private function isBuiltIn(Permission $permission): bool
    {
        return UserPermission::tryFrom($permission->name) !== null;
    }

    /**
     * The response for an attempt to rename or delete a built-in permission.
     */
    private function builtInError(): JsonResponse
    {
        return ApiResponse::error(
            'permission.built_in',
            'Built-in permissions cannot be renamed or deleted.',
            null,
            409,
        );
    }
}
