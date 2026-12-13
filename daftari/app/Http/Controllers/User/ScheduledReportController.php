<?php

namespace App\Http\Controllers\User;

use App\Console\Commands\SendScheduledReports;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ScheduledReport;
use App\Services\CompanyMailService;
use App\Services\Reports\ScheduledReportBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class ScheduledReportController extends Controller
{
    public function index()
    {
        return view('user.scheduled-reports.index', ['schedules' => ScheduledReport::orderBy('id')->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'report' => ['required', 'in:'.implode(',', array_keys(ScheduledReport::REPORTS))],
            'frequency' => ['required', 'in:weekly,monthly'],
            'send_day' => ['required', 'integer', 'min:1', 'max:28'],
            'recipients' => ['required', 'string', 'max:500'],
        ]);

        if ($data['frequency'] === 'weekly' && $data['send_day'] > 7) {
            return back()->withErrors(['send_day' => __('Pick a weekday from Monday to Sunday.')])->withInput();
        }

        $emails = collect(preg_split('/[,\s;]+/', $data['recipients']))->map(fn ($e) => strtolower(trim($e)))->filter()->unique()->values();

        if ($emails->isEmpty() || $emails->count() > ScheduledReport::MAX_RECIPIENTS
            || Validator::make(['e' => $emails->all()], ['e.*' => ['email']])->fails()) {
            return back()->withErrors(['recipients' => __('Enter between 1 and :n valid email addresses, separated by commas.', ['n' => ScheduledReport::MAX_RECIPIENTS])])->withInput();
        }

        $schedule = ScheduledReport::create([
            'company_id' => Auth::user()->company_id, 'created_by' => Auth::id(), 'report' => $data['report'], 'frequency' => $data['frequency'],
            'send_day' => $data['send_day'], 'recipients' => $emails->implode(', '), 'is_active' => true,
        ]);

        AuditLog::record('scheduled_report.create', $schedule, __('Scheduled the :report report', ['report' => ScheduledReport::REPORTS[$data['report']]]));

        return back()->with('status', __('Report scheduled.'));
    }

    public function toggle(ScheduledReport $scheduledReport)
    {
        $scheduledReport->update(['is_active' => ! $scheduledReport->is_active]);

        return back()->with('status', $scheduledReport->is_active ? __('Schedule resumed.') : __('Schedule paused.'));
    }

    public function sendNow(ScheduledReport $scheduledReport, ScheduledReportBuilder $builder, CompanyMailService $mailService)
    {
        app(SendScheduledReports::class)->deliver($scheduledReport, Auth::user()->company, $builder, $mailService, now()->startOfDay());

        return back()->with('status', __('Report sent to :list.', ['list' => $scheduledReport->recipients]));
    }

    public function destroy(ScheduledReport $scheduledReport)
    {
        $scheduledReport->delete();

        return back()->with('status', __('Schedule deleted.'));
    }
}
