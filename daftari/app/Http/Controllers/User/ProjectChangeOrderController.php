<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Project;
use App\Models\ProjectChangeOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ProjectChangeOrderController extends Controller
{
    public function store(Request $request, Project $project)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'amount' => ['required', 'numeric'],
            'cost_impact' => ['nullable', 'numeric'],
            'days_impact' => ['nullable', 'integer'],
        ]);

        $company = Auth::user()->company;

        $changeOrder = $project->changeOrders()->create($data + [
            'change_order_number' => $company->nextChangeOrderNumber(),
            'status' => 'draft',
            'created_by' => Auth::id(),
        ]);

        AuditLog::record('project_change_order.create', $changeOrder, __('Added change order :number to project :project', ['number' => $changeOrder->change_order_number, 'project' => $project->name]));

        return back()->with('status', __('Change order added.'));
    }

    public function approve(Project $project, ProjectChangeOrder $changeOrder)
    {
        abort_unless($changeOrder->project_id === $project->id, 404);
        abort_unless($changeOrder->status === 'draft', 404);

        $changeOrder->update(['status' => 'approved', 'reviewed_by' => Auth::id(), 'reviewed_at' => now()]);

        AuditLog::record('project_change_order.approve', $changeOrder, __('Approved change order :number', ['number' => $changeOrder->change_order_number]));

        return back()->with('status', __('Change order approved.'));
    }

    public function reject(Project $project, ProjectChangeOrder $changeOrder)
    {
        abort_unless($changeOrder->project_id === $project->id, 404);
        abort_unless($changeOrder->status === 'draft', 404);

        $changeOrder->update(['status' => 'rejected', 'reviewed_by' => Auth::id(), 'reviewed_at' => now()]);

        AuditLog::record('project_change_order.reject', $changeOrder, __('Rejected change order :number', ['number' => $changeOrder->change_order_number]));

        return back()->with('status', __('Change order rejected.'));
    }

    public function destroy(Project $project, ProjectChangeOrder $changeOrder)
    {
        abort_unless($changeOrder->project_id === $project->id, 404);
        abort_unless($changeOrder->status === 'draft', 404);

        $number = $changeOrder->change_order_number;
        $changeOrder->delete();

        AuditLog::record('project_change_order.delete', null, __('Deleted change order :number', ['number' => $number]));

        return back()->with('status', __('Change order removed.'));
    }
}
