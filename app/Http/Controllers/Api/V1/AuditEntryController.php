<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListAuditEntriesRequest;
use App\Http\Resources\DocumentAuditEntryResource;
use App\Models\DocumentAuditEntry;
use Illuminate\Http\JsonResponse;

/**
 * Lists document audit entries with pagination and optional date filtering.
 *
 * Each entry shows who changed a document's status, from what state to what
 * state, and when. Entries are append-only and returned newest first, so page 1
 * always shows the latest activity.
 */
class AuditEntryController extends Controller
{
    /**
     * List audit entries, newest first.
     *
     * Optional `from` and `to` (Y-m-d) limit entries to that date range,
     * inclusive. `per_page` sets the page size (1 to 100, default 15).
     */
    public function index(ListAuditEntriesRequest $request): JsonResponse
    {
        $query = DocumentAuditEntry::query()
            ->with('user')
            ->orderByDesc('id');

        if ($from = $request->validated('from')) {
            $query->whereDate('created_at', '>=', $from);
        }

        if ($to = $request->validated('to')) {
            $query->whereDate('created_at', '<=', $to);
        }

        $paginator = $query->paginate($request->perPage());

        return ApiResponse::ok(
            DocumentAuditEntryResource::collection($paginator),
            [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ]
        );
    }
}
