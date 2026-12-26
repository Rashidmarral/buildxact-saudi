<?php

namespace App\Http\Middleware;

use App\Models\Supplier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Separate plain-session key, like the client portal: a staff login can never satisfy it and vice versa. */
class EnsureSupplierPortalSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->session()->get('portal_supplier_id');
        $supplier = $id ? Supplier::withoutGlobalScopes()->find($id) : null;

        // The company can switch the portal off (or be suspended) at any time — that ends existing sessions too.
        if (! $supplier || ! $supplier->company?->isOperational() || ! $supplier->company->supplier_portal_enabled) {
            $request->session()->forget('portal_supplier_id');

            return redirect()->route('supplier-portal.login');
        }

        $request->attributes->set('portalSupplier', $supplier);

        return $next($request);
    }
}
