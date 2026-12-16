<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim($filters['search'] ?? '');

        return view('admin.users.index', [
            'users' => User::query()
                ->with('roles')
                ->when($search !== '', function (Builder $query) use ($search): void {
                    $query->where(function (Builder $query) use ($search): void {
                        $query->where('name', 'like', '%'.$search.'%')
                            ->orWhere('email', 'like', '%'.$search.'%');
                    });
                })
                ->orderBy('name')
                ->paginate(15)
                ->withQueryString(),
            'roles' => Role::query()->whereIn('name', ['administrator', 'cashier'])->orderBy('label')->get(),
            'search' => $search,
            'activeUserCount' => User::query()->where('is_active', true)->count(),
            'administratorCount' => $this->activeAdministratorQuery()->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:254', 'lowercase', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['required', 'integer', 'distinct', 'exists:roles,id'],
        ]);

        DB::transaction(function () use ($request, $validated): void {
            Role::query()->where('name', 'administrator')->lockForUpdate()->firstOrFail();
            $this->ensureAssignableRoles($validated['role_ids']);

            $user = User::query()->create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
                'is_active' => true,
            ]);
            $user->roles()->sync($validated['role_ids']);

            $this->logChange($request, $user, 'admin.user_created');
        });

        return redirect()->route('admin.users.index')->with('status', 'User account created.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:254', 'lowercase', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'confirmed', Password::min(12)->letters()->numbers()],
            'is_active' => ['required', 'boolean'],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['required', 'integer', 'distinct', 'exists:roles,id'],
        ]);

        DB::transaction(function () use ($request, $user, $validated): void {
            $administratorRole = Role::query()
                ->where('name', 'administrator')
                ->lockForUpdate()
                ->firstOrFail();
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            $wasActiveAdministrator = $lockedUser->is_active
                && $lockedUser->roles()->whereKey($administratorRole->id)->exists();
            $willBeActiveAdministrator = (bool) $validated['is_active']
                && in_array($administratorRole->id, array_map('intval', $validated['role_ids']), true);

            if ($lockedUser->is($request->user()) && ! $willBeActiveAdministrator) {
                abort(403, 'You cannot deactivate your own administrator account or remove its administrator role.');
            }

            $this->ensureAssignableRoles($validated['role_ids'], $lockedUser);

            if ($wasActiveAdministrator && ! $willBeActiveAdministrator && $this->activeAdministratorQuery()->count() <= 1) {
                abort(403, 'The last active administrator account cannot be deactivated or demoted.');
            }

            $lockedUser->fill([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'is_active' => (bool) $validated['is_active'],
            ]);

            if (($validated['password'] ?? '') !== '') {
                $lockedUser->password = $validated['password'];
            }

            $lockedUser->save();
            $lockedUser->roles()->sync($validated['role_ids']);

            if (! $lockedUser->is_active && config('session.driver') === 'database') {
                DB::connection(config('session.connection'))
                    ->table(config('session.table'))
                    ->where('user_id', $lockedUser->id)
                    ->delete();
            }

            $this->logChange($request, $lockedUser, 'admin.user_updated');
        });

        return redirect()->route('admin.users.index')->with('status', 'User account updated.');
    }

    private function activeAdministratorQuery(): Builder
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn (Builder $query) => $query->where('name', 'administrator'));
    }

    /**
     * @param  list<int|string>  $roleIds
     */
    private function ensureAssignableRoles(array $roleIds, ?User $account = null): void
    {
        if (Role::query()->whereKey($roleIds)->where('name', 'technician')->exists()) {
            throw ValidationException::withMessages([
                'role_ids' => 'Technicians are employee positions and cannot be assigned as login roles.',
            ]);
        }
        $legacyRoles = $account?->roles()->pluck('roles.id')->all() ?? [];
        if (Role::query()->whereKey($roleIds)->whereNotIn('name', ['administrator', 'cashier'])
            ->whereNotIn('id', $legacyRoles)->exists()) {
            throw ValidationException::withMessages(['role_ids' => 'New role assignments must be Admin or Cashier.']);
        }
    }

    private function logChange(Request $request, User $subject, string $action): void
    {
        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => User::class,
            'subject_id' => $subject->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
