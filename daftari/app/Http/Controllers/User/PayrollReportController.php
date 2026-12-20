<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Models\PayrollRun;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Payroll reports across runs: a register (by employee, department, cost
 * centre or month) and the GOSI contribution report. Only approved and paid
 * runs count — a draft is still being edited and a cancelled run was
 * reversed.
 */
class PayrollReportController extends Controller
{
    use ExportsCsv;

    private const COUNTED = ['approved', 'paid'];

    private const GROUPS = ['employee', 'department', 'cost_centre', 'month'];

    public function register(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m'], 'to' => ['nullable', 'date_format:Y-m', 'after_or_equal:from'],
            'group' => ['nullable', 'in:'.implode(',', self::GROUPS)],
        ]);
        [$from, $to] = $this->period($data);
        $group = $data['group'] ?? 'employee';
        $columns = ['basic', 'allowances', 'absence', 'overtime', 'bonus', 'gross', 'gosi', 'loans', 'other', 'net'];

        $rows = [];
        foreach ($this->items($from, $to, ['employee.costCenter:id,code,name,name_ar']) as $run => $items) {
            foreach ($items as $item) {
                $employee = $item->employee;
                [$key, $label] = match ($group) {
                    'department' => [mb_strtolower(trim((string) $employee?->department)), trim((string) $employee?->department) ?: __('(No department)')],
                    'cost_centre' => $employee?->costCenter
                        ? ['c'.$employee->cost_center_id, $employee->costCenter->code.' — '.(app()->getLocale() === 'ar' && $employee->costCenter->name_ar ? $employee->costCenter->name_ar : $employee->costCenter->name)]
                        : ['c0', __('(No cost centre)')],
                    'month' => [sprintf('%04d-%02d', $item->payrollRun->period_year, $item->payrollRun->period_month), sprintf('%04d-%02d', $item->payrollRun->period_year, $item->payrollRun->period_month)],
                    default => ['e'.$item->employee_id, $employee ? trim($employee->employee_number.' '.$employee->full_name) : __('(Removed employee)')],
                };

                $rows[$key] ??= ['label' => $label, 'people' => [], 'payslips' => 0] + array_fill_keys($columns, 0.0);
                $rows[$key]['people'][$item->employee_id] = true;
                $rows[$key]['payslips']++;
                $rows[$key]['basic'] += (float) $item->basic_salary;
                $rows[$key]['allowances'] += (float) $item->housing_allowance + (float) $item->transport_allowance + (float) $item->other_allowance;
                $rows[$key]['absence'] += (float) $item->absence_deduction;
                $rows[$key]['overtime'] += (float) $item->overtime_pay;
                $rows[$key]['bonus'] += (float) $item->bonus_amount;
                $rows[$key]['gross'] += (float) $item->gross_salary;
                $rows[$key]['gosi'] += (float) $item->gosi_employee_contribution;
                $rows[$key]['loans'] += (float) $item->loan_deduction;
                $rows[$key]['other'] += (float) $item->other_deductions;
                $rows[$key]['net'] += (float) $item->net_salary;
            }
        }

        $rows = collect($rows)->map(function ($r) use ($columns) {
            $r['people'] = count($r['people']);
            foreach ($columns as $c) {
                $r[$c] = round($r[$c], 2);
            }

            return $r;
        });
        $rows = $group === 'month' ? $rows->sortKeys()->values() : $rows->sortByDesc('gross')->values();
        $totals = [];
        foreach ($columns as $c) {
            $totals[$c] = round((float) $rows->sum($c), 2);
        }

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('payroll-register-'.$group.'.csv',
                [__('Group'), __('Employees'), __('Basic'), __('Allowances'), __('Absence deduction'), __('Overtime'), __('Bonus'), __('Gross'), __('GOSI (employee)'), __('Loan deductions'), __('Other deductions'), __('Net pay')],
                $rows->map(fn ($r) => array_merge([$r['label'], $r['people']], array_map(fn ($c) => number_format($r[$c], 2, '.', ''), $columns))));
        }

        return view('user.reports.payroll-register', [
            'rows' => $rows, 'totals' => $totals, 'group' => $group, 'groups' => [
                'employee' => __('Employee'), 'department' => __('Department'), 'cost_centre' => __('Cost centre'), 'month' => __('Month'),
            ], 'from' => $from, 'to' => $to,
        ]);
    }

    public function gosi(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m'], 'to' => ['nullable', 'date_format:Y-m', 'after_or_equal:from'],
        ]);
        [$from, $to] = $this->period($data);

        $months = [];
        foreach ($this->items($from, $to, ['employee:id,is_saudi']) as $items) {
            foreach ($items as $item) {
                $key = sprintf('%04d-%02d', $item->payrollRun->period_year, $item->payrollRun->period_month);
                $side = $item->employee?->is_saudi ? 'saudi' : 'other';
                $months[$key] ??= ['label' => $key, 'saudi' => ['people' => [], 'employee' => 0.0, 'employer' => 0.0], 'other' => ['people' => [], 'employee' => 0.0, 'employer' => 0.0]];
                $months[$key][$side]['people'][$item->employee_id] = true;
                $months[$key][$side]['employee'] += (float) $item->gosi_employee_contribution;
                $months[$key][$side]['employer'] += (float) $item->gosi_employer_contribution;
            }
        }

        $rows = collect($months)->sortKeys()->map(function ($m) {
            $row = ['label' => $m['label']];
            foreach (['saudi', 'other'] as $side) {
                $row[$side.'_people'] = count($m[$side]['people']);
                $row[$side.'_employee'] = round($m[$side]['employee'], 2);
                $row[$side.'_employer'] = round($m[$side]['employer'], 2);
            }
            $row['employee'] = round($row['saudi_employee'] + $row['other_employee'], 2);
            $row['employer'] = round($row['saudi_employer'] + $row['other_employer'], 2);
            $row['total'] = round($row['employee'] + $row['employer'], 2);

            return $row;
        })->values();

        $totals = [];
        foreach (['saudi_employee', 'saudi_employer', 'other_employee', 'other_employer', 'employee', 'employer', 'total'] as $c) {
            $totals[$c] = round((float) $rows->sum($c), 2);
        }

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('gosi-contributions.csv',
                [__('Month'), __('Saudi employees'), __('Saudi — employee share'), __('Saudi — employer share'), __('Non-Saudi employees'), __('Non-Saudi — employee share'), __('Non-Saudi — employer share'), __('Employee share'), __('Employer share'), __('Total due to GOSI')],
                $rows->map(fn ($r) => [
                    $r['label'], $r['saudi_people'], number_format($r['saudi_employee'], 2, '.', ''), number_format($r['saudi_employer'], 2, '.', ''),
                    $r['other_people'], number_format($r['other_employee'], 2, '.', ''), number_format($r['other_employer'], 2, '.', ''),
                    number_format($r['employee'], 2, '.', ''), number_format($r['employer'], 2, '.', ''), number_format($r['total'], 2, '.', ''),
                ]));
        }

        return view('user.reports.gosi-contributions', ['rows' => $rows, 'totals' => $totals, 'from' => $from, 'to' => $to]);
    }

    /** @return array{0: Carbon, 1: Carbon} first day of the first month, first day of the last month */
    private function period(array $data): array
    {
        $from = Carbon::createFromFormat('Y-m-d', ($data['from'] ?? now()->startOfYear()->format('Y-m')).'-01')->startOfDay();
        $to = Carbon::createFromFormat('Y-m-d', ($data['to'] ?? now()->format('Y-m')).'-01')->startOfDay();

        return [$from, $to];
    }

    /**
     * Payslips of counted runs inside the months, grouped by run.
     *
     * @return Collection<int, Collection>
     */
    private function items(Carbon $from, Carbon $to, array $with): Collection
    {
        $fromIndex = $from->year * 12 + $from->month;
        $toIndex = $to->year * 12 + $to->month;

        return PayrollRun::whereIn('status', self::COUNTED)
            ->whereBetween('period_year', [$from->year, $to->year])
            ->with(['items' => fn ($q) => $q->with($with)])
            ->get()
            ->filter(fn (PayrollRun $r) => ($i = $r->period_year * 12 + $r->period_month) >= $fromIndex && $i <= $toIndex)
            ->mapWithKeys(fn (PayrollRun $r) => [$r->id => $r->items->each(fn ($item) => $item->setRelation('payrollRun', $r))]);
    }
}
