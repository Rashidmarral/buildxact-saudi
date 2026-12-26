<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\ApprovalDelegation;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ApprovalDelegationController extends Controller
{
    /** Only someone who approves in their own right can hand that over; a delegate cannot pass it on. */
    private function mayDelegate(): bool
    {
        return Auth::user()->holdsPermission('approvals');
    }

    public function index()
    {
        abort_unless($this->mayDelegate(), 403);

        $user = Auth::user();
        $delegations = ApprovalDelegation::with('delegator', 'delegate')
            ->when(! $user->isOwner(), fn ($q) => $q->where(fn ($w) => $w->where('delegator_id', $user->id)->orWhere('delegate_id', $user->id)))
            ->where('ends_on', '>=', today()->subDays(30))
            ->orderByDesc('starts_on')->get();

        $team = User::where('company_id', $user->company_id)->where('status', 'active')->orderBy('name')->get();

        return view('user.approval-delegations.index', [
            'delegations' => $delegations,
            'team' => $team,
            'approvers' => $user->isOwner() ? $team->filter(fn (User $u) => $u->holdsPermission('approvals')) : collect([$user]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->mayDelegate(), 403);

        $user = Auth::user();
        $companyId = $user->company_id;

        $data = $request->validate([
            'delegator_id' => ['nullable', Rule::exists('users', 'id')->where('company_id', $companyId)],
            'delegate_id' => ['required', Rule::exists('users', 'id')->where('company_id', $companyId)->where('status', 'active')],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        // Non-owners can only delegate their own approvals.
        $delegatorId = $user->isOwner() && ! empty($data['delegator_id']) ? (int) $data['delegator_id'] : $user->id;
        $delegator = User::findOrFail($delegatorId);

        if (! $delegator->holdsPermission('approvals')) {
            return back()->withErrors(['delegator_id' => __('That person does not hold approval rights, so there is nothing to delegate.')])->withInput();
        }

        if ((int) $data['delegate_id'] === $delegatorId) {
            return back()->withErrors(['delegate_id' => __('Choose someone other than yourself.')])->withInput();
        }

        if (\Illuminate\Support\Carbon::parse($data['starts_on'])->diffInDays($data['ends_on']) > 180) {
            return back()->withErrors(['ends_on' => __('A delegation can run for at most 180 days.')])->withInput();
        }

        $delegation = ApprovalDelegation::create([
            'delegator_id' => $delegatorId, 'delegate_id' => (int) $data['delegate_id'], 'created_by' => $user->id,
            'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'], 'note' => $data['note'] ?? null,
        ]);

        $delegate = User::find($delegation->delegate_id);
        AuditLog::record('approval.delegate', $delegation, __(':from lets :to approve in their place from :start to :end', ['from' => $delegator->name, 'to' => $delegate->name, 'start' => $data['starts_on'], 'end' => $data['ends_on']]));

        return redirect()->route('app.approval-delegations.index')->with('status', __('Delegation saved. :name can approve in your place from :start until :end.', ['name' => $delegate->name, 'start' => $data['starts_on'], 'end' => $data['ends_on']]));
    }

    public function destroy(ApprovalDelegation $approvalDelegation): RedirectResponse
    {
        abort_unless($this->mayDelegate(), 403);

        $user = Auth::user();
        abort_unless($user->isOwner() || $approvalDelegation->delegator_id === $user->id, 403);

        AuditLog::record('approval.delegate_end', $approvalDelegation, __('Ended an approval delegation'));
        $approvalDelegation->delete();

        return back()->with('status', __('Delegation ended.'));
    }
}
