<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ImportsCsv;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class EmployeeImportController extends Controller
{
    use ImportsCsv;

    public function show()
    {
        return view('user.employees.import');
    }

    public function template()
    {
        $csv = "full_name,hire_date,basic_salary,nationality,is_saudi,national_id,mobile,email,job_title,department,housing_allowance,transport_allowance,other_allowance,iban,bank_name,gosi_subscription_number\n"
            .'"Ahmed Al-Salem",2024-03-01,6000,Saudi,yes,1012345678,0512345678,ahmed@example.com,Accountant,Finance,1500,500,0,SA0380000000608010167519,Al Rajhi Bank,123456789'."\n";

        return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="employees-template.csv"']);
    }

    public function import(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt']]);

        $company = Auth::user()->company;
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        $result = $this->runCsvImport(
            $request->file('file'),
            function (array $row) {
                $nationality = $row['nationality'] ?? '';
                $explicit = strtolower($row['is_saudi'] ?? '');
                $isSaudi = match (true) {
                    in_array($explicit, ['1', 'yes', 'y', 'true', 'saudi'], true) => true,
                    in_array($explicit, ['0', 'no', 'n', 'false', 'non-saudi'], true) => false,
                    $nationality !== '' => str_contains(strtolower($nationality), 'saudi') && ! str_contains(strtolower($nationality), 'non'),
                    default => true,
                };

                $data = Validator::make([
                    'full_name' => $row['full_name'] ?? null ?: null,
                    'hire_date' => $row['hire_date'] ?? null ?: null,
                    'basic_salary' => ($row['basic_salary'] ?? '') === '' ? null : $row['basic_salary'],
                    'nationality' => $nationality ?: null,
                    'national_id' => ($row['national_id'] ?? '') ?: null,
                    'mobile' => ($row['mobile'] ?? '') ?: null,
                    'email' => ($row['email'] ?? '') ?: null,
                    'job_title' => ($row['job_title'] ?? '') ?: null,
                    'department' => ($row['department'] ?? '') ?: null,
                    'housing_allowance' => ($row['housing_allowance'] ?? '') === '' ? 0 : $row['housing_allowance'],
                    'transport_allowance' => ($row['transport_allowance'] ?? '') === '' ? 0 : $row['transport_allowance'],
                    'other_allowance' => ($row['other_allowance'] ?? '') === '' ? 0 : $row['other_allowance'],
                    'iban' => ($row['iban'] ?? '') ?: null,
                    'bank_name' => ($row['bank_name'] ?? '') ?: null,
                    'gosi_subscription_number' => ($row['gosi_subscription_number'] ?? '') ?: null,
                ], [
                    'full_name' => ['required', 'string', 'max:255'],
                    'hire_date' => ['required', 'date'],
                    'basic_salary' => ['required', 'numeric', 'min:0'],
                    'nationality' => ['nullable', 'string', 'max:100'],
                    'national_id' => ['nullable', 'string', 'max:20'],
                    'mobile' => ['nullable', 'string', 'max:30'],
                    'email' => ['nullable', 'email', 'max:255'],
                    'job_title' => ['nullable', 'string', 'max:255'],
                    'department' => ['nullable', 'string', 'max:255'],
                    'housing_allowance' => ['numeric', 'min:0'],
                    'transport_allowance' => ['numeric', 'min:0'],
                    'other_allowance' => ['numeric', 'min:0'],
                    'iban' => ['nullable', 'string', 'max:34'],
                    'bank_name' => ['nullable', 'string', 'max:255'],
                    'gosi_subscription_number' => ['nullable', 'string', 'max:20'],
                ])->validate();

                return $data + ['is_saudi' => $isSaudi];
            },
            function (array $data) use ($company) {
                Employee::create($data + ['company_id' => $company->id, 'employee_number' => $company->nextEmployeeNumber(), 'employment_type' => 'full_time', 'status' => 'active']);
            },
        );

        AuditLog::record('employee.import', null, __(':count employee(s) imported via CSV', ['count' => $result['imported']]));

        return redirect()->route('app.employees.import')->with('import_result', $result + ['label' => __('employee(s)')]);
    }
}
