<?php

namespace App\Http\Controllers;

use App\Models\CliRequest;
use Illuminate\Http\Request;

class CliRequestController extends Controller
{
    public function index()
    {
        abort_unless(\App\Services\Tools\CatalogAccess::isCatalogAdmin(auth()->user()), 403);

        $requests = CliRequest::where('status', 'pending')->get();
        return response()->json($requests);
    }

    public function approve($id)
    {
        abort_unless(\App\Services\Tools\CatalogAccess::isCatalogAdmin(auth()->user()), 403);

        $request = CliRequest::findOrFail($id);
        $request->update(['status' => 'approved']);

        return response()->json(['success' => true, 'message' => 'CLI request approved.']);
    }

    public function reject($id)
    {
        abort_unless(\App\Services\Tools\CatalogAccess::isCatalogAdmin(auth()->user()), 403);

        $request = CliRequest::findOrFail($id);
        $request->update(['status' => 'rejected']);

        return response()->json(['success' => true, 'message' => 'CLI request rejected.']);
    }
}
