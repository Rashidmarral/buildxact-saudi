<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * The create / go-to shortcuts offered in the header "+" menu and the
 * keyboard-shortcut help. A shortcut is only offered when the user can
 * actually reach its page: the route's own `permission:` middleware (set
 * directly or inherited from its group) is checked against their roles, so
 * we never advertise a key that would land on a 403.
 */
class QuickActions
{
    /** [key letter, label, route name] — pressed as "n" then the letter. */
    private const CREATE = [
        ['i', 'New invoice', 'app.invoices.create'],
        ['q', 'New quotation', 'app.quotations.create'],
        ['c', 'New client', 'app.clients.create'],
        ['b', 'New bill', 'app.bills.create'],
        ['e', 'New expense', 'app.expenses.create'],
        ['p', 'New item', 'app.items.create'],
        ['s', 'New supplier', 'app.suppliers.create'],
        ['r', 'New receipt voucher', 'app.receipt-vouchers.create'],
        ['v', 'New payment voucher', 'app.payment-vouchers.create'],
    ];

    /** Pressed as "g" then the letter. */
    private const GO = [
        ['d', 'Dashboard', 'app.dashboard'],
        ['i', 'Invoices', 'app.invoices.index'],
        ['q', 'Quotations', 'app.quotations.index'],
        ['c', 'Clients', 'app.clients.index'],
        ['b', 'Bills', 'app.bills.index'],
        ['e', 'Expenses', 'app.expenses.index'],
        ['p', 'Items', 'app.items.index'],
        ['s', 'Suppliers', 'app.suppliers.index'],
    ];

    /** @return array{create: array<int,array{key:string,label:string,url:string}>, go: array<int,array{key:string,label:string,url:string}>} */
    public static function forUser(?User $user): array
    {
        if (! $user) {
            return ['create' => [], 'go' => []];
        }

        $build = function (array $defs) use ($user) {
            $out = [];
            foreach ($defs as [$key, $label, $name]) {
                $route = Route::getRoutes()->getByName($name);
                if (! $route || ! self::allowed($user, $route)) {
                    continue;
                }
                $out[] = ['key' => $key, 'label' => __($label), 'url' => route($name)];
            }

            return $out;
        };

        return ['create' => $build(self::CREATE), 'go' => $build(self::GO)];
    }

    private static function allowed(User $user, $route): bool
    {
        foreach ($route->gatherMiddleware() as $mw) {
            if (is_string($mw) && str_starts_with($mw, 'permission:') && ! $user->hasPermission(substr($mw, 11))) {
                return false;
            }
        }

        return true;
    }
}
