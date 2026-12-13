<?php

namespace App\Http\Controllers;

use App\Mail\SupplierPortalLoginMail;
use App\Models\PaymentVoucher;
use App\Models\Supplier;
use App\Models\SupplierPortalLogin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Read-only self-service portal for a company's suppliers: which of their
 * bills are posted, due and paid, and what has been paid to them. Strictly
 * opt-in per company (companies.supplier_portal_enabled). It exposes only
 * the supplier's own bills and payments — nothing about any other party.
 */
class SupplierPortalController extends Controller
{
    public function showLogin()
    {
        return view('supplier-portal.login');
    }

    public function sendLoginLink(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        // Same response whether or not the email matches (no account enumeration).
        $suppliers = Supplier::withoutGlobalScopes()
            ->whereRaw('LOWER(email) = ?', [Str::lower($data['email'])])
            ->whereHas('company', fn ($q) => $q->where('supplier_portal_enabled', true))
            ->get();

        foreach ($suppliers as $supplier) {
            $token = SupplierPortalLogin::issueFor($supplier);
            Mail::to($supplier->email)->send(new SupplierPortalLoginMail($supplier, route('supplier-portal.authenticate', $token)));
        }

        return back()->with('status', __('If that email matches a supplier account on file, a sign-in link is on its way.'));
    }

    public function authenticate(Request $request, string $token)
    {
        $supplier = SupplierPortalLogin::consume($token);

        if (! $supplier || ! $supplier->company?->supplier_portal_enabled) {
            return redirect()->route('supplier-portal.login')->withErrors(['email' => __('That sign-in link is invalid or has expired. Request a new one below.')]);
        }

        $request->session()->regenerate();
        $request->session()->put('portal_supplier_id', $supplier->id);

        return redirect()->route('supplier-portal.dashboard');
    }

    public function logout(Request $request)
    {
        $request->session()->forget('portal_supplier_id');
        $request->session()->regenerate();

        return redirect()->route('supplier-portal.login');
    }

    public function dashboard(Request $request)
    {
        $supplier = $request->attributes->get('portalSupplier');
        $bills = $this->bills($supplier)->get();

        return view('supplier-portal.dashboard', [
            'supplier' => $supplier,
            'outstanding' => $bills->sum(fn ($b) => max(0, $b->balanceDue())),
            'overdue' => $bills->filter(fn ($b) => $b->balanceDue() > 0.004 && $b->due_date && $b->due_date->isPast())->sum(fn ($b) => $b->balanceDue()),
            'openCount' => $bills->filter(fn ($b) => $b->balanceDue() > 0.004)->count(),
            'recentBills' => $bills->take(5),
        ]);
    }

    public function bills(Supplier|Request $subject)
    {
        $supplier = $subject instanceof Request ? $subject->attributes->get('portalSupplier') : $subject;

        return $supplier->bills()->where('status', 'posted')->orderByDesc('bill_date')->orderByDesc('id');
    }

    public function billList(Request $request)
    {
        $supplier = $request->attributes->get('portalSupplier');

        return view('supplier-portal.bills', ['supplier' => $supplier, 'bills' => $this->bills($supplier)->paginate(20)]);
    }

    public function payments(Request $request)
    {
        $supplier = $request->attributes->get('portalSupplier');
        $payments = PaymentVoucher::withoutGlobalScopes()
            ->where('company_id', $supplier->company_id)
            ->where('supplier_id', $supplier->id)
            ->where('status', 'issued')
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(20);

        return view('supplier-portal.payments', ['supplier' => $supplier, 'payments' => $payments]);
    }
}
