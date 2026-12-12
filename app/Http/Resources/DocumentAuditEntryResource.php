<?php

namespace App\Http\Resources;

use App\Models\DocumentAuditEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One audit entry as returned by a document's history endpoint.
 *
 * @mixin DocumentAuditEntry
 */
class DocumentAuditEntryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{id: int, from_status: ?string, to_status: string, user: array{id: int, name: string}|null, created_at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'from_status' => $this->from_status,
            'to_status' => $this->to_status,
            'user' => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->name,
            ],
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
