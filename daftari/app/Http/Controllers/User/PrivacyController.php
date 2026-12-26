<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Privacy\CompanyDataExporter;
use App\Services\Privacy\PersonalDataService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/** Data export and data-subject requests (PDPL). Owner only: this is the whole company's data. */
class PrivacyController extends Controller
{
    private function guard(): void
    {
        abort_unless(Auth::user()->isOwner(), 403);
    }

    private function resolve(string $type, int $id)
    {
        abort_unless(isset(PersonalDataService::TYPES[$type]), 404);

        return PersonalDataService::TYPES[$type]::findOrFail($id); // company-scoped
    }

    public function index(Request $request, PersonalDataService $people)
    {
        $this->guard();

        $type = $request->query('type', 'client');
        abort_unless(isset(PersonalDataService::TYPES[$type]), 404);
        $q = trim((string) $request->query('q', ''));
        $results = $q !== '' ? $people->find($type, $q) : collect();

        return view('user.settings.privacy', ['type' => $type, 'q' => $q, 'results' => $results, 'people' => $people]);
    }

    public function exportCompany(CompanyDataExporter $exporter)
    {
        $this->guard();
        $company = Auth::user()->company;

        $result = $exporter->export($company);
        AuditLog::record('privacy.export_company', $company, __('Exported all company data (:tables tables, :rows rows)', ['tables' => $result['tables'], 'rows' => $result['rows']]));

        return response()->download($result['path'], 'company-data-'.now()->format('Ymd-His').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    public function exportPerson(string $type, int $id, PersonalDataService $people)
    {
        $this->guard();
        $person = $this->resolve($type, $id);

        AuditLog::record('privacy.export_person', $person, __('Exported personal data of :type #:id', ['type' => $type, 'id' => $id]));

        return response()->streamDownload(
            fn () => print json_encode($people->export($type, $person), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            "{$type}-{$id}-personal-data.json",
            ['Content-Type' => 'application/json']
        );
    }

    public function erase(Request $request, string $type, int $id, PersonalDataService $people)
    {
        $this->guard();
        $person = $this->resolve($type, $id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);

        try {
            $people->erase($type, $person, $data['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('Personal details anonymised. Issued invoices, bills and payroll records are kept, as the law requires.'));
    }
}
