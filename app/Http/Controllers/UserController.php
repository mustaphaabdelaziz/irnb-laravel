<?php

namespace App\Http\Controllers;

use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\Storage\FileStorageService;
use App\Services\TwoFactor\TrustedDeviceService;
use App\Support\ListFilter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    /**
     * Role filter values besides role ids: the superadmin account(s) and
     * users with no role. Anything else is neither applied nor echoed.
     */
    private const ROLE_FILTER_EXTRAS = ['superadmin', 'none'];

    public function index(Request $request): Response
    {
        $query = User::query()->with(['memberJob', 'role:id,key,name']);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhere('firstname', 'like', "%{$search}%")
                    ->orWhere('lastname', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('membership_id', 'like', "%{$search}%");
            });
        }

        // Approval and activity are two filters (AND between them), each
        // taking several values (OR within). An old `status` link maps onto
        // whichever of the two its value belongs to.
        [$approval, $activity] = $this->statusFilters($request);

        if ($approval !== []) {
            $query->whereIn('approved', array_map(fn (string $v) => $v === 'approved', $approval));
        }

        if ($activity !== []) {
            $query->whereIn('is_active', array_map(fn (string $v) => $v === 'active', $activity));
        }

        $roleList = Role::orderByDesc('is_system')->orderBy('key')->get(['id', 'key', 'name']);
        $roles = ListFilter::get($request, 'role', [
            ...$roleList->map(fn (Role $role) => (string) $role->id)->all(),
            ...self::ROLE_FILTER_EXTRAS,
        ]);
        if ($roles !== []) {
            $query->where(function ($q) use ($roles) {
                $ids = array_values(array_filter($roles, 'ctype_digit'));
                if ($ids !== []) {
                    $q->orWhereIn('role_id', $ids);
                }
                if (in_array('none', $roles, true)) {
                    $q->orWhereNull('role_id');
                }
                if (in_array('superadmin', $roles, true)) {
                    $q->orWhereJsonContains('privileges', 'superadmin');
                }
            });
        }

        $users = $query->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'fullname' => $user->fullname,
                'email' => $user->email,
                'phones' => $user->phones,
                'picture_url' => $user->picture_url,
                'membership_id' => $user->membership_id,
                'privileges' => $user->privileges ?? [],
                'approved' => $user->approved,
                'is_active' => $user->is_active,
                'is_superadmin' => in_array('superadmin', $user->privileges ?? [], true),
                'role' => $user->role?->only(['key', 'name']),
                'created_at' => $user->created_at,
                'logged_in_at' => $user->logged_in_at,
            ]);

        return Inertia::render('Users/Index', [
            'users' => $users,
            'filters' => array_filter([
                ...$request->only(['search']),
                'approval' => $approval,
                'activity' => $activity,
                'role' => $roles,
            ], fn ($value) => $value !== []),
            // Closure so filter reloads (partial) skip the count query.
            'pendingCount' => fn () => User::where('is_user', true)->where('approved', false)->count(),
            'roles' => $roleList,
            // Password reset and superadmin actions are gated to a superadmin.
            'canManageAccess' => $request->user()->isSuperadmin(),
            'currentUserId' => $request->user()->id,
        ]);
    }

    /**
     * The approval (pending|approved) and activity (active|inactive) filters,
     * with an old single `status` value folded into the one it belongs to.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function statusFilters(Request $request): array
    {
        $legacy = ListFilter::values($request, 'status');
        $merge = fn (string $key, array $allowed) => array_values(array_unique(array_merge(
            ListFilter::get($request, $key, $allowed),
            array_values(array_intersect($legacy, $allowed)),
        )));

        return [$merge('approval', ['pending', 'approved']), $merge('activity', ['active', 'inactive'])];
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Users/Create', [
            'roles' => Role::orderByDesc('is_system')->orderBy('key')->get(['id', 'key', 'name']),
            'canManageAccess' => $request->user()->isSuperadmin(),
        ]);
    }

    /**
     * Accounts are only created here, by an administrator (no public sign-up).
     * The account is approved and active at once; only a superadmin may give
     * it a role, as on edit.
     */
    public function store(StoreUserRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        if (! $request->user()->isSuperadmin()) {
            unset($validated['role_id']);
        }

        // 'password' => 'hashed' on the model hashes it.
        User::create([
            ...$validated,
            'is_user' => true,
            'approved' => true,
            'is_active' => true,
            'privileges' => ['user'],
        ]);

        return redirect()->route('users.index')
            ->with('success', 'flash.user_created');
    }

    public function edit(Request $request, User $user): Response
    {
        return Inertia::render('Users/Edit', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'fullname' => $user->fullname,
                'username' => $user->username,
                'firstname' => $user->firstname,
                'lastname' => $user->lastname,
                'email' => $user->email,
                'phones' => $user->phones ?? [],
                'gender' => $user->gender,
                'picture_url' => $user->picture_url,
                'membership_id' => $user->membership_id,
                'privileges' => $user->privileges ?? [],
                'role_id' => $user->role_id,
                'permission_overrides' => $user->permission_overrides ?? ['grant' => [], 'revoke' => []],
                'approved' => $user->approved,
                'is_active' => $user->is_active,
                'is_user' => $user->is_user,
                'preferred_lng' => $user->preferred_lng,
                'is_superadmin' => in_array('superadmin', $user->privileges ?? [], true),
            ],
            'roles' => Role::orderByDesc('is_system')->orderBy('key')->get(['id', 'key', 'name', 'permissions']),
            'moduleGroups' => Role::MODULE_GROUPS,
            'actions' => Role::ACTIONS,
            'extraActions' => Role::EXTRA_ACTIONS,
            'canManageAccess' => $request->user()->isSuperadmin(),
        ]);
    }

    public function update(UpdateUserRequest $request, User $user, FileStorageService $files): RedirectResponse
    {
        $this->guardSuperadmin($request, $user);

        $validated = $request->validated();
        unset($validated['picture']);

        // Only a superadmin may (re)assign roles and per-user overrides.
        if (! $request->user()->isSuperadmin()) {
            unset($validated['role_id'], $validated['permission_overrides']);
        }

        if ($request->hasFile('picture')) {
            $files->delete($user->picture_filename);
            $stored = $files->storeImage($request->file('picture'), 'users', 512);
            $validated['picture_url'] = $stored['url'];
            $validated['picture_filename'] = $stored['filename'];
        }

        $user->update($validated);

        return redirect()->route('users.index')
            ->with('success', 'flash.user_updated');
    }

    public function approve(User $user): RedirectResponse
    {
        $user->update(['approved' => true, 'is_active' => true]);

        return back()->with('success', 'flash.member_approved');
    }

    /**
     * Set a user's password without knowing the old one. Restricted to a
     * superadmin: setting a password is equivalent to becoming that user, so
     * it must never be reachable through the ordinary users.edit permission.
     */
    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->isSuperadmin(), 403);

        $validated = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        // 'password' => 'hashed' on the model hashes it; null the remember
        // token so any "remember me" session for the target is invalidated.
        $user->forceFill([
            'password' => $validated['password'],
            'remember_token' => null,
        ])->save();

        return back()->with('success', 'flash.password_reset');
    }

    /** Clear a user's two-step sign-in (lost phone): next sign-in starts again from the email code or app setup. */
    public function resetTwoFactor(Request $request, User $user, TrustedDeviceService $devices): RedirectResponse
    {
        if ($user->isSuperadmin() && ! $request->user()->isSuperadmin()) {
            return back()->with('error', 'flash.two_factor_reset_forbidden');
        }

        $user->forceFill([
            'two_factor_method' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'remember_token' => null,
        ])->save();
        $devices->revokeOthers($user, null);

        return back()->with('success', 'flash.two_factor_reset');
    }

    /** Enable or disable a user's ability to sign in. */
    public function toggleActive(Request $request, User $user): RedirectResponse
    {
        if ($user->id === $request->user()->id) {
            return back()->with('error', 'flash.cannot_disable_self');
        }

        // A superadmin may only be disabled by another superadmin.
        $this->guardSuperadmin($request, $user);

        $user->update(['is_active' => ! $user->is_active]);

        return back()->with('success', $user->is_active ? 'flash.user_enabled' : 'flash.user_disabled');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($user->id === $request->user()->id) {
            return back()->with('error', 'flash.cannot_delete_self');
        }

        if (in_array('superadmin', $user->privileges ?? [], true)) {
            // Only a superadmin can delete a superadmin, and never the last one
            // — that would leave the club with no one holding full access.
            if (! $request->user()->isSuperadmin()) {
                return back()->with('error', 'flash.superadmin_undeletable');
            }

            $remaining = User::whereJsonContains('privileges', 'superadmin')->count();
            if ($remaining <= 1) {
                return back()->with('error', 'flash.last_superadmin');
            }
        }

        $user->delete();

        return redirect()->route('users.index')
            ->with('success', 'flash.user_deleted');
    }

    private function guardSuperadmin(Request $request, User $user): void
    {
        $editingSuperadmin = in_array('superadmin', $user->privileges ?? [], true);
        $actorIsSuperadmin = in_array('superadmin', $request->user()->privileges ?? [], true);

        if ($editingSuperadmin && ! $actorIsSuperadmin && $user->id !== $request->user()->id) {
            abort(403, 'Only a super administrator can modify another super administrator.');
        }
    }
}
