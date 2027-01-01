<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Permission\Models\Role;

/**
 * One role as returned by the roles and permissions endpoints.
 *
 * @mixin Role
 *
 * @property int $id
 * @property string $name
 * @property string $guard_name
 * @property list<array{name: string}> $permissions
 */
class RoleResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{id: int, name: string, guard_name: string, permissions: list<array{name: string}>, created_at: string, updated_at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'guard_name' => $this->guard_name,
            'permissions' => $this->whenLoaded('permissions', function (): array {
                return $this->permissions->map(fn ($p) => ['name' => $p->name])->all();
            }),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
