<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Http\Request;

/** Who has an iqama, passport, permit, card or contract that has lapsed or is about to. */
class EmployeeDocumentController extends Controller
{
    public const WINDOWS = [30, 60, 90, 180];

    public function index(Request $request)
    {
        $days = in_array((int) $request->query('days'), self::WINDOWS, true) ? (int) $request->query('days') : 90;

        $rows = [];
        foreach (Employee::where('status', 'active')->orderBy('full_name')->get() as $employee) {
            foreach ($employee->documentsExpiringWithin($days) as $label => $date) {
                $rows[] = ['employee' => $employee, 'document' => $label, 'date' => $date, 'days_left' => (int) now()->startOfDay()->diffInDays($date, false)];
            }
        }
        usort($rows, fn ($a, $b) => $a['date'] <=> $b['date']);

        return view('user.employee-documents.index', ['rows' => $rows, 'days' => $days, 'windows' => self::WINDOWS]);
    }
}
