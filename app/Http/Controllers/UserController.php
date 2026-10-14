<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Role;
use App\Models\Conversation;
use App\Models\UsageEvent;
use App\Services\TokenBudget;
use Illuminate\Support\Str;
use Yajra\DataTables\DataTables;

class UserController extends Controller
{


    public function getUsers(Request $request)
    {
        $this->ensureAdmin($request);
        $users = User::with('roles')->orderBy('name')->get();

        if ($request->filled('draw')) {
            return DataTables::of($users)
                ->addColumn('created_at', function ($user) {
                    return optional($user->created_at)->format('Y-m-d H:i:s');
                })
                ->make(true);
        }

        return response()->json($users);
    }


    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $users = User::with('roles')->get();

        if ($request->wantsJson()) {
            return response()->json($users, 200);
        }

        return view('users.index', compact('users'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create(Request $request)
    {
        $roles = Role::all();

        if ($request->wantsJson()) {
            return response()->json($roles, 200);
        }

        return view('users.create', compact('roles'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $this->ensureAdmin($request);
        $request->validate([
            'name' => 'required',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|min:8',
            'phone_number' => 'nullable|string|max:32',
            'roles' => 'required|array|min:1',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => bcrypt($request->password),
            'phone_number' => $request->phone_number,
            'email_verification_token' => Str::random(10),
        ]);

        $user->roles()->sync($request->roles);

        if ($request->wantsJson()) {
            return response()->json(['message' => 'User created successfully.', 'user' => $user], 201);
        }

        return redirect()->route('users.index')->with('message', 'User created successfully.');
    }

    /**
     * Display the specified resource.
     *
     * @param  User  $user
     * @return
     */


    public function show(Request $request, ?User $user = null)
    {
        $user = $user ?? $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }
        if ((int) $user->id !== (int) $request->user()->id) {
            $this->ensureAdmin($request);
        }
        $user->load(['roles', 'toolGroups:id,name']);
        $prefs = cache()->get('notify_prefs_'.$user->id, []);

        if ($request->wantsJson() || $request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'email_verified_at' => $user->email_verified_at,
                'phone_number' => $user->phone_number,
                'phone_verified_at' => $user->phone_verified_at,
                'email_notifications' => $user->email_notifications ?? ($prefs['email_notifications'] ?? null),
                'sms_notifications' => $user->sms_notifications ?? ($prefs['sms_notifications'] ?? null),
                'roles' => $user->roles,
                'tool_groups' => $user->toolGroups->map(fn ($group) => [
                    'id' => $group->id,
                    'name' => $group->name,
                ])->values(),
                'usage' => array_merge(UsageEvent::statsForUser((int) $user->id), [
                    'by_type' => UsageEvent::statsForUserByConversationType((int) $user->id),
                ]),
                'conversation_tokens' => Conversation::tokenStatsForUser((int) $user->id),
                'budget' => TokenBudget::snapshot((int) $user->id),
                'ledger' => \App\Models\TokenLedger::rowsForUser((int) $user->id),
                'created_at' => $user->created_at,
                'updated_at' => $user->updated_at,
            ]);
        }

        return view('users.show', compact('user'));
    }
    public function showOld(Request $request, User $user = null)
    {

        if(!$user){
          $user = $request->user();
          $user->load('roles');
        }



        if ($request->wantsJson()) {


            return response()->json($user, 200);
        }

        return view('users.show', compact('user'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  User  $user
     * @return \Illuminate\Http\Response
     */
    public function edit(Request $request, User $user)
    {
        $roles = Role::all();

        if ($request->wantsJson()) {
            return response()->json(['user' => $user, 'roles' => $roles], 200);
        }

        return view('users.edit', compact('user', 'roles'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  User  $user
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, User $user)
    {
        $this->ensureAdmin($request);
        $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'phone_number' => 'nullable|string|max:32',
            'roles' => 'sometimes|array|min:1',
            'email_notifications' => 'sometimes',
            'sms_notifications' => 'sometimes',
        ]);

        if ($request->exists('name')) {
            $user->name = $request->name;
        }
        if ($request->exists('phone_number')) {
            $phone = preg_replace('/\D+/', '', (string) $request->phone_number);
            if ($phone !== preg_replace('/\D+/', '', (string) $user->phone_number)) {
                $user->phone_verified_at = null;
            }
            $user->phone_number = $phone !== '' ? $phone : $request->phone_number;
        }
        if ($request->exists('email_notifications') || $request->exists('sms_notifications')) {
            $normalizePref = function ($value) {
                if (is_bool($value)) {
                    return $value;
                }
                $raw = strtolower(trim((string) $value));
                if (in_array($raw, ['1', 'true', 'on', 'yes', 'enabled'], true)) {
                    return true;
                }
                if (in_array($raw, ['0', 'false', 'off', 'no', 'disabled'], true)) {
                    return false;
                }

                return filter_var($value, FILTER_VALIDATE_BOOLEAN);
            };
            $prefs = cache()->get('notify_prefs_'.$user->id, []);
            if ($request->exists('email_notifications')) {
                $emailOn = $normalizePref($request->input('email_notifications'));
                if (\Illuminate\Support\Facades\Schema::hasColumn($user->getTable(), 'email_notifications')) {
                    $user->email_notifications = $emailOn ? 'enabled' : 'disabled';
                } else {
                    $prefs['email_notifications'] = $emailOn ? 'enabled' : 'disabled';
                }
            }
            if ($request->exists('sms_notifications')) {
                $smsOn = $normalizePref($request->input('sms_notifications'));
                if (\Illuminate\Support\Facades\Schema::hasColumn($user->getTable(), 'sms_notifications')) {
                    $user->sms_notifications = $smsOn ? 'enabled' : 'disabled';
                } else {
                    $prefs['sms_notifications'] = $smsOn ? 'enabled' : 'disabled';
                }
            }
            if (! \Illuminate\Support\Facades\Schema::hasColumn($user->getTable(), 'email_notifications')) {
                cache()->put('notify_prefs_'.$user->id, $prefs, now()->addYears(5));
            }
        }
        $user->save();

        if ($request->exists('roles')) {
            $user->roles()->sync($request->roles);
        }

        $user->load(['roles', 'toolGroups:id,name']);
        $prefs = cache()->get('notify_prefs_'.$user->id, []);

        if ($request->wantsJson() || $request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => 'User updated successfully.',
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'email_verified_at' => $user->email_verified_at,
                    'phone_number' => $user->phone_number,
                    'phone_verified_at' => $user->phone_verified_at,
                    'email_notifications' => $user->email_notifications ?? ($prefs['email_notifications'] ?? null),
                    'sms_notifications' => $user->sms_notifications ?? ($prefs['sms_notifications'] ?? null),
                    'roles' => $user->roles,
                    'tool_groups' => $user->toolGroups->map(fn ($group) => [
                        'id' => $group->id,
                        'name' => $group->name,
                    ])->values(),
                    'created_at' => $user->created_at,
                    'updated_at' => $user->updated_at,
                ],
            ]);
        }

        return redirect()->route('users.index')->with('message', 'User updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  User  $user
     * @return \Illuminate\Http\Response
     */
    public function destroy(Request $request, User $user)
    {
        $this->ensureAdmin($request);
        if ((int) $user->id === (int) $request->user()->id) {
            return response()->json(['message' => 'You cannot delete your own account from here.'], 422);
        }
        $user->delete();

        if ($request->wantsJson()) {
            return response()->json(['message' => 'User deleted successfully.'], 200);
        }

        return redirect()->route('users.index')->with('message', 'User deleted successfully.');
    }

    public function updateRoles(Request $request, User $user)
    {
        $this->ensureAdmin($request);
        $request->validate([
            'roles' => 'required|array'
        ]);

        $user->roles()->sync($request->roles);

        return response()->json([
            'message' => 'Roles updated successfully',
            'roles' => $user->roles()->get()
        ]);
    }

    private function ensureAdmin(Request $request): void
    {
        if (! $request->user()?->isAdmin()) {
            abort(403, 'Admin required.');
        }
    }
}
