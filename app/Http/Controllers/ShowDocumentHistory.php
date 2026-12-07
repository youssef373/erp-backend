<?php

namespace App\Http\Controllers;

use App\Concerns\HasLifecycle;
use App\Http\Resources\DocumentAuditEntryResource;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use LogicException;

/**
 * Returns the audit trail of any lifecycle document, oldest first.
 *
 * Each document type wires it to its own route. The route names the document's
 * morph alias in the `documentType` default and its key in `{document}`:
 *
 *     Route::get('/purchase-orders/{document}/history', ShowDocumentHistory::class)
 *         ->defaults('documentType', 'purchase_order')
 *         ->middleware('auth:sanctum');
 */
class ShowDocumentHistory extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @throws LogicException When the route names an unknown type or one without a lifecycle.
     */
    public function __invoke(Request $request): AnonymousResourceCollection
    {
        $type = $request->route('documentType');
        $class = is_string($type) ? Relation::getMorphedModel($type) : null;

        if ($class === null || ! in_array(HasLifecycle::class, class_uses_recursive($class), true)) {
            throw new LogicException('The history route must name the morph alias of a lifecycle document in its documentType default.');
        }

        $document = (new $class)->newQueryWithoutScopes()->findOrFail($request->route('document'));

        return DocumentAuditEntryResource::collection($document->auditEntries()->with('user')->get());
    }
}
