<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CompanyGroup;
use App\Services\Reports\ConsolidationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ConsolidationController extends Controller
{
    public function index(Request $request, ConsolidationService $service)
    {
        $company = Auth::user()->company;
        $group = $company->company_group_id ? CompanyGroup::with('members')->find($company->company_group_id) : null;
        $isGroupOwner = $group && $group->owner_company_id === $company->id;
        $report = null;
        $from = Carbon::parse($request->query('from', now()->startOfYear()->toDateString()));
        $to = Carbon::parse($request->query('to', now()->toDateString()));

        if ($isGroupOwner) {
            $report = $service->consolidate(
                $group->members, $company, $from, $to,
                max(0.0, (float) $request->query('ic_sales', 0)),
                max(0.0, (float) $request->query('ic_balances', 0)),
            );
        }

        return view('user.consolidation.index', compact('company', 'group', 'isGroupOwner', 'report', 'from', 'to'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->requireOwner();
        $company = Auth::user()->company;
        abort_if($company->company_group_id, 422, __('Leave your current group first.'));

        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);

        DB::transaction(function () use ($company, $data) {
            $group = CompanyGroup::create(['name' => $data['name'], 'join_code' => strtoupper(Str::random(10)), 'owner_company_id' => $company->id]);
            $company->update(['company_group_id' => $group->id]);
        });

        AuditLog::record('company_group.create', null, __('Created company group ":name"', ['name' => $data['name']]));

        return back()->with('status', __('Group created. Share its code with the companies that should join.'));
    }

    public function join(Request $request): RedirectResponse
    {
        $this->requireOwner();
        $company = Auth::user()->company;
        abort_if($company->company_group_id, 422, __('Leave your current group first.'));

        $data = $request->validate(['join_code' => ['required', 'string', 'max:16']]);
        $group = CompanyGroup::where('join_code', strtoupper(trim($data['join_code'])))->first();

        if (! $group) {
            return back()->withErrors(['join_code' => __('No group has that code.')]);
        }

        $company->update(['company_group_id' => $group->id]);
        AuditLog::record('company_group.join', null, __('Joined company group ":name" — its owner company can now see this company\'s summary totals.', ['name' => $group->name]));

        return back()->with('status', __('You joined :name.', ['name' => $group->name]));
    }

    /** A member leaves; the group's owner company dissolves the whole group instead. */
    public function leave(): RedirectResponse
    {
        $this->requireOwner();
        $company = Auth::user()->company;
        $group = CompanyGroup::find($company->company_group_id);
        abort_unless($group, 404);

        DB::transaction(function () use ($company, $group) {
            if ($group->owner_company_id === $company->id) {
                $group->members()->update(['company_group_id' => null]);
                $group->delete();
            } else {
                $company->update(['company_group_id' => null]);
            }
        });

        AuditLog::record('company_group.leave', null, __('Left company group ":name"', ['name' => $group->name]));

        return back()->with('status', __('You are no longer in the group.'));
    }

    private function requireOwner(): void
    {
        abort_unless(Auth::user()->isOwner(), 403, __('Only the company owner can manage group membership.'));
    }
}
