<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserPermission;
use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListUsersRequest;
use App\Http\Requests\Api\V1\StoreUserRequest;
use App\Http\Requests\Api\V1\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Lets an Admin manage users and their roles.
 *
 * Users are never deleted, only deactivated, so the documents and history they
 * created keep their name.
 */
class UserController extends Controller
{
    /**
     * Inject the service that holds the user rules.
     */
    public function __construct(private readonly UserManagementService $users) {}

    /**
     * List users by name, deactivated ones included.
     *
     * `per_page` sets the page size (1 to 100, default 15).
     */
    public function index(ListUsersRequest $request): JsonResponse
    {
        $paginator = User::query()
            ->with('roles')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($request->perPage());

        return ApiResponse::ok(
            UserResource::collection($paginator),
            [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ]
        );
    }

    /**
     * Create an active user with a first password and roles.
     */
    public function store(StoreUserRequest $request): JsonResponse
    {
        return ApiResponse::created(new UserResource($this->users->create($request->validated())));
    }

    /**
     * Show a single user with their roles.
     */
    public function show(User $user): JsonResponse
    {
        Gate::authorize(UserPermission::ManageUsers->value);

        return ApiResponse::ok(new UserResource($user->load('roles')));
    }

    /**
     * Edit a user, including their roles, password and active state.
     */
    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        return ApiResponse::ok(new UserResource($this->users->update($user, $request->validated())));
    }
}
