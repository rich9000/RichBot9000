<?php

namespace App\Http\Controllers;

use App\Models\PhoneTree;
use App\Models\PhoneTreeMenu;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PhoneTreeController extends Controller
{
    public function index()
    {
        $phoneTrees = PhoneTree::with([
            'numbers',
            'menus.options',
            'menus.options.target',
            'menus.options.welcomeAudio',
            'menus.options.finishMenu',
            'menus.options.assistant',
            'websockets',
            'scripts',
        ])->orderByDesc('id')->get();

        return response()->json([
            'success' => true,
            'data' => $phoneTrees
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'welcome_message' => 'nullable|string',
            'timeout_message' => 'nullable|string',
            'invalid_input_message' => 'nullable|string',
            'max_retries' => 'nullable|integer|min:1',
            'timeout_seconds' => 'nullable|integer|min:1',
            'is_active' => 'boolean',
            'root_menu_id' => 'nullable|exists:phone_tree_menus,id'
        ]);

        $validated['welcome_message'] = $validated['welcome_message'] ?: 'Hello. Please make a selection.';
        $validated['timeout_message'] = $validated['timeout_message'] ?: 'I did not get that. Please try again.';
        $validated['invalid_input_message'] = $validated['invalid_input_message'] ?: 'That is not a valid option.';
        $validated['max_retries'] = $validated['max_retries'] ?? 3;
        $validated['timeout_seconds'] = $validated['timeout_seconds'] ?? 5;
        $validated['created_by'] = auth()->id();
        $validated['updated_by'] = auth()->id();

        $phoneTree = DB::transaction(function () use ($validated) {
            $tree = PhoneTree::create($validated);
            $menu = PhoneTreeMenu::create([
                'phone_tree_id' => $tree->id,
                'name' => 'Main menu',
                'prompt_message' => $tree->welcome_message,
                'welcome_message' => $tree->welcome_message,
                'timeout_message' => $tree->timeout_message,
                'invalid_input_message' => $tree->invalid_input_message,
                'max_retries' => $tree->max_retries,
                'timeout_seconds' => $tree->timeout_seconds,
                'order' => 0,
                'is_active' => true,
            ]);
            $tree->update(['root_menu_id' => $menu->id]);
            return $tree;
        });

        return response()->json([
            'success' => true,
            'data' => $phoneTree->fresh(['rootMenu', 'menus.options', 'numbers'])
        ], 201);
    }

    public function show(PhoneTree $phoneTree)
    {
        return response()->json([
            'success' => true,
            'data' =>             $phoneTree->load([
                'numbers',
                'menus.options.target',
                'menus.options.welcomeAudio',
                'menus.options.finishMenu',
                'menus.options.assistant',
                'menus.websocket',
                'menus.websocketFailMenu',
                'websockets',
                'calls' => function ($q) {
                    $q->orderByDesc('id')->limit(20);
                },
                'scripts'
            ])
        ]);
    }

    public function update(Request $request, PhoneTree $phoneTree)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'welcome_message' => 'nullable|string',
            'timeout_message' => 'nullable|string',
            'invalid_input_message' => 'nullable|string',
            'max_retries' => 'nullable|integer|min:1',
            'timeout_seconds' => 'nullable|integer|min:1',
            'is_active' => 'boolean',
            'root_menu_id' => 'nullable|exists:phone_tree_menus,id'
        ]);

        $validated['updated_by'] = auth()->id();

        $phoneTree->update($validated);

        return response()->json([
            'success' => true,
            'data' => $phoneTree->load('rootMenu')
        ]);
    }

    public function destroy(PhoneTree $phoneTree)
    {
        $phoneTree->delete();

        return response()->json([
            'success' => true,
            'message' => 'Phone tree deleted successfully'
        ]);
    }
} 