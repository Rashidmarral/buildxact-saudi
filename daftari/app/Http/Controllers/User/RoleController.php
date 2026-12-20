<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\ApprovalChainStep;
use App\Models\ApprovalProgress;
use App\Models\AuditLog;
use App\Models\Role;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class RoleController extends Controller
{
    public function index()
    {
        $roles = Role::withCount('users')->orderByDesc('is_system')->orderBy('name')->get();

        return view('user.roles.index', compact('roles'));
    }

    public function create()
    {
        if (! Auth::user()->company->hasFeature('roles_permissions')) {
            return redirect()->route('app.roles.index')
                ->withErrors(['plan_limit' => __('Custom roles aren\'t included in your current plan. Upgrade your plan to create custom roles.')]);
        }

        return view('user.roles.form', ['role' => new Role, 'catalog' => Permissions::catalog(), 'editorPermissions' => Auth::user()->effectivePermissions()]);
    }

    public function store(Request $request)
    {
        if (! Auth::user()->company->hasFeature('roles_permissions')) {
            return redirect()->route('app.roles.index')
                ->withErrors(['plan_limit' => __('Custom roles aren\'t included in your current plan. Upgrade your plan to create custom roles.')]);
        }

        $data = $this->validated($request, null);
        $data['slug'] = Str::slug($data['name']).'-'.Str::lower(Str::random(6));
        $data['company_id'] = Auth::user()->company_id;
        $data['is_system'] = false;

        $role = Role::create($data);

        // Security audit finding D-4: role/permission changes went
        // completely unlogged — a compromised owner account (or a
        // disgruntled one on its way out) could grant itself or another
        // account broad permissions with no trace on the company's own
        // Activity page.
        AuditLog::record('role.create', $role, __('Created role :name with permissions: :permissions', [
            'name' => $role->name, 'permissions' => implode(', ', $role->permissions) ?: __('none'),
        ]).($role->read_only ? ' ('.__('view only').')' : ''), new: $this->auditSnapshot($role));

        return redirect()->route('app.roles.index')->with('status', __('Custom role created.'));
    }

    public function show(Role $role)
    {
        return view('user.roles.show', ['role' => $role, 'catalog' => Permissions::catalog()]);
    }

    public function edit(Role $role)
    {
        if ($role->is_system) {
            return redirect()->route('app.roles.show', $role);
        }

        return view('user.roles.form', ['role' => $role, 'catalog' => Permissions::catalog(), 'editorPermissions' => Auth::user()->effectivePermissions()]);
    }

    public function update(Request $request, Role $role)
    {
        if ($role->is_system) {
            abort(403);
        }

        $old = $this->auditSnapshot($role);

        $role->update($this->validated($request, $role));

        AuditLog::record('role.update', $role, __('Updated role :name — permissions now: :permissions', [
            'name' => $role->name, 'permissions' => implode(', ', $role->permissions) ?: __('none'),
        ]).($role->read_only ? ' ('.__('view only').')' : ''), old: $old, new: $this->auditSnapshot($role));

        return redirect()->route('app.roles.index')->with('status', __('Role updated.'));
    }

    public function destroy(Role $role)
    {
        if ($role->is_system) {
            abort(403);
        }

        // approval_chain_steps.role_id cascade-deletes with the role, which
        // would silently remove that tier from the chain for every future
        // document — and approval_progresses.role_id nulls on delete, which
        // would permanently strand any document mid-approval on this role's
        // step (canActOn()/userHoldsStepRole() require role_id !== null, so
        // once it's null only the owner can ever act on it). Block the
        // delete instead so an admin reassigns the step or waits for the
        // pending approval to resolve first.
        if (ApprovalChainStep::where('role_id', $role->id)->exists()) {
            return back()->withErrors(['role' => __('This role is used as a step in a configured approval chain and cannot be deleted. Remove or reassign that step in Approval Settings first.')]);
        }

        if (ApprovalProgress::where('role_id', $role->id)->where('status', 'pending')->exists()) {
            return back()->withErrors(['role' => __('A document is currently pending approval by this role and cannot be deleted until that approval is resolved.')]);
        }

        $old = $role->only(['name', 'permissions']);
        $role->delete();

        AuditLog::record('role.delete', null, __('Deleted role :name', ['name' => $old['name']]), old: $old, companyId: $role->company_id);

        return redirect()->route('app.roles.index')->with('status', __('Role deleted.'));
    }

    private function validated(Request $request, ?Role $role): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string'],
            'read_only' => ['nullable', 'boolean'],
        ]);
        $data['read_only'] = (bool) ($data['read_only'] ?? false);

        // Holding 'members_roles' lets a user reach this whole
        // controller, but that must never let them grant a role a
        // permission they don't themselves hold — otherwise a role
        // scoped to members_roles alone could grant itself (or any
        // other role) every permission in the catalog, including ones
        // like 'settings' or 'accounting' nobody meant to delegate.
        // A permission the role already had before this edit is still
        // allowed through even if the editor lacks it themselves — the
        // form view renders those as disabled-but-checked so an editor
        // without 'settings', say, can still rename this role without
        // silently stripping a permission an owner granted earlier.
        // Owners/super admins are unrestricted either way, matching
        // User::effectivePermissions()'s own short-circuit.
        $allowed = array_unique(array_merge(Auth::user()->effectivePermissions(), $role?->permissions ?? []));

        $data['permissions'] = array_values(array_filter(
            $data['permissions'] ?? [],
            fn ($key) => Permissions::isValid($key) && in_array($key, $allowed, true)
        ));

        return $data;
    }

    /** Audit snapshot; read_only is recorded only for view-only roles so ordinary roles keep their usual shape. */
    private function auditSnapshot(Role $role): array
    {
        $snapshot = $role->only(['name', 'permissions']);
        if ($role->read_only) {
            $snapshot['read_only'] = true;
        }

        return $snapshot;
    }
}
