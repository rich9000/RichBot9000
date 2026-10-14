<?php
namespace App\Http\Controllers;

use App\Models\SqlRequest;
use Illuminate\Http\Request;

class SqlRequestController extends Controller
{
    public function index()
    {
        abort_unless(\App\Services\Tools\CatalogAccess::isCatalogAdmin(auth()->user()), 403);

        $requests = SqlRequest::where('status', 'pending')->get();
        return response()->json($requests);
    }

    public function approve($id)
    {
        abort_unless(\App\Services\Tools\CatalogAccess::isCatalogAdmin(auth()->user()), 403);

        $request = SqlRequest::findOrFail($id);
        $request->update(['status' => 'approved']);

        return response()->json(['success' => true, 'message' => 'SQL request approved.']);
    }

    public function reject($id)
    {
        abort_unless(\App\Services\Tools\CatalogAccess::isCatalogAdmin(auth()->user()), 403);

        $request = SqlRequest::findOrFail($id);
        $request->update(['status' => 'rejected']);

        return response()->json(['success' => true, 'message' => 'SQL request rejected.']);
    }
}
