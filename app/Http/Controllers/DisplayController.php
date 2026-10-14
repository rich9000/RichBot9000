<?php

namespace App\Http\Controllers;

use App\Models\Display;
use App\Services\DisplayService;
use App\Services\Tools\CatalogAccess;
use Illuminate\Http\Request;

class DisplayController extends Controller
{
    public function __construct(private DisplayService $displays)
    {
    }

    public function index(Request $request)
    {
        $this->displays->ensureTools();
        $user = $request->user();
        if (CatalogAccess::isCatalogAdmin($user)) {
            try {
                app(\App\Services\EasyModeService::class)->payload($user, 'displays');
            } catch (\Throwable $e) {
                // Assistant setup is best-effort; listing still works.
            }
        }

        return response()->json($this->displays->listForUser($user)->values());
    }

    public function show(Request $request, Display $display)
    {
        $this->authorizeOwner($request, $display);

        return response()->json($this->displays->present($display, true));
    }

    public function named(Request $request, string $name)
    {
        $display = $this->displays->findForUser($request->user(), $name);
        if (! $display) {
            abort(404, 'Display not found');
        }

        return response()->json($this->displays->present($display, true));
    }

    public function shared(Request $request, Display $display)
    {
        $found = $this->displays->findShared($display->id, (string) $request->query('sig', ''));
        if (! $found) {
            abort(404);
        }

        return response()->json($this->displays->present($found, true));
    }

    public function kiosk(Display $display, string $sig)
    {
        $found = $this->displays->findShared($display->id, $sig);
        if (! $found) {
            abort(404);
        }

        return response()->view('richbot.kiosk', [
            'display' => $found,
            'payload' => $this->displays->present($found, true),
            'sig' => $sig,
        ]);
    }

    public function legacy($id)
    {
        $sig = (string) request()->query('sig', '');
        if ($sig !== '') {
            $display = $this->displays->findShared($id, $sig);
            if (! $display) {
                abort(404);
            }
            if ($this->wantsPayload()) {
                return response()->json($this->displays->present($display, true));
            }

            return redirect()->route('display.kiosk', ['display' => $display->id, 'sig' => $sig]);
        }

        $user = request()->user();
        if ($user) {
            $display = $this->displays->findForUser($user, $id);
            if (! $display) {
                abort(404);
            }
            if ($this->wantsPayload()) {
                return response()->json($this->displays->present($display, true));
            }

            return redirect('/app/displays/'.$display->id);
        }

        abort(404);
    }

    private function authorizeOwner(Request $request, Display $display): void
    {
        if ((int) $display->user_id !== (int) $request->user()?->id && ! CatalogAccess::isCatalogAdmin($request->user())) {
            abort(404);
        }
    }

    private function wantsPayload(): bool
    {
        return request()->wantsJson()
            || request()->ajax()
            || request()->header('Content-Type') === 'application/json'
            || request()->header('Accept') === 'application/json';
    }
}
