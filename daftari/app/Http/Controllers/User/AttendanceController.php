<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AttendanceEntry;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PayrollRun;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    public function index(Request $request)
    {
        $month = (int) $request->query('month', now()->month);
        $year = (int) $request->query('year', now()->year);
        $month = max(1, min(12, $month));

        $employees = Employee::where('status', 'active')->orderBy('full_name')->get();
        $entries = AttendanceEntry::where('period_month', $month)->where('period_year', $year)->get()->keyBy('employee_id');

        $locked = PayrollRun::where('period_month', $month)->where('period_year', $year)
            ->whereIn('status', ['approved', 'paid'])->exists();

        return view('user.attendance.index', [
            'employees' => $employees, 'entries' => $entries, 'month' => $month, 'year' => $year,
            'locked' => $locked, 'multiplier' => (float) (Auth::user()->company->overtime_multiplier ?? 1.5),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'rows' => ['required', 'array'],
            'rows.*.absence_days' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'rows.*.overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:400'],
            'rows.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        $locked = PayrollRun::where('period_month', $data['month'])->where('period_year', $data['year'])
            ->whereIn('status', ['approved', 'paid'])->exists();

        if ($locked) {
            return back()->withErrors(['rows' => __('Payroll for this month is already approved, so attendance can no longer be changed.')]);
        }

        $company = Auth::user()->company;
        $validIds = Employee::where('status', 'active')->pluck('id')->all();

        DB::transaction(function () use ($data, $company, $validIds) {
            foreach ($data['rows'] as $employeeId => $row) {
                if (! in_array((int) $employeeId, $validIds, true)) {
                    continue;
                }

                $absence = round((float) ($row['absence_days'] ?? 0), 2);
                $overtime = round((float) ($row['overtime_hours'] ?? 0), 2);
                $notes = $row['notes'] ?? null;

                $existing = AttendanceEntry::where('employee_id', $employeeId)
                    ->where('period_month', $data['month'])->where('period_year', $data['year'])->first();

                if ($absence <= 0 && $overtime <= 0 && ! $notes) {
                    $existing?->delete();

                    continue;
                }

                AttendanceEntry::updateOrCreate(
                    ['employee_id' => $employeeId, 'period_month' => $data['month'], 'period_year' => $data['year']],
                    ['company_id' => $company->id, 'absence_days' => $absence, 'overtime_hours' => $overtime, 'notes' => $notes]
                );
            }
        });

        AuditLog::record('attendance.save', null, __('Saved attendance for :month/:year', ['month' => $data['month'], 'year' => $data['year']]));

        return redirect()->route('app.attendance.index', ['month' => $data['month'], 'year' => $data['year']])
            ->with('status', __('Attendance saved. It will be used when you generate payroll for this month.'));
    }
}
