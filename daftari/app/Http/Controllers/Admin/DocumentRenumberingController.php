<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Services\Admin\DocumentRenumberingService;
use Illuminate\Http\Request;

/**
 * Super-admin "Renumber documents" — see DocumentRenumberingService's own
 * docblock for exactly what this covers and why Invoices/Credit Notes/
 * Debit Notes are never offered here. Reachable through the same
 * destructive-admin-action gate as "Data reset" and "Ledger cleanup"
 * (admin.permission:companies,manage + a fresh admin password
 * confirmation) for the execute step, plus its own typed-confirmation
 * step: the admin must retype the company's exact name before anything
 * is written, same as data-reset.
 */
class DocumentRenumberingController extends Controller
{
    public function show(Company $company, DocumentRenumberingService $service)
    {
        $previews = collect(array_keys($service::registry()))
            ->mapWithKeys(fn (string $key) => [$key => $service->preview($company, $key)]);

        return view('admin.companies.renumber-documents', [
            'company' => $company,
            'previews' => $previews,
        ]);
    }

    public function execute(Request $request, Company $company, DocumentRenumberingService $service)
    {
        $data = $request->validate([
            'categories' => ['required', 'array', 'min:1'],
            'categories.*' => ['string', 'in:'.implode(',', array_keys($service::registry()))],
            'confirm_name' => ['required', 'string'],
        ]);

        if ($data['confirm_name'] !== $company->name) {
            return back()->withErrors(['confirm_name' => __('Type the company name exactly as shown to confirm.')])->withInput();
        }

        $changed = $service->execute($company, $data['categories']);
        $totalChanged = array_sum($changed);
        $registry = $service::registry();

        AuditLog::record(
            'company.documents_renumbered',
            $company,
            __('Resequenced :count document number(s) by date across :categories categor(y/ies) for :name', [
                'count' => $totalChanged,
                'categories' => count(array_filter($changed)),
                'name' => $company->name,
            ]),
            old: null,
            new: $changed
        );

        return redirect()->route('admin.companies.show', $company)->with('status', __(
            'Renumbered :count document(s) across :categories categor(y/ies) for :name — dated oldest to newest within each.',
            ['count' => $totalChanged, 'categories' => count(array_filter($changed)), 'name' => $company->name]
        ));
    }
}
