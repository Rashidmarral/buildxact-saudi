<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * What a view-only role may still send. Reading is every GET/HEAD request,
 * plus the few POSTs that only read or only touch the person's own account:
 * bulk downloads, notifications, saved filters, their own password and
 * sign-in security, comments, registry look-ups and the AI assistant.
 * Everything else that creates, changes or deletes is refused.
 */
class ViewOnlyAccess
{
    /** Route-name patterns (fnmatch) a view-only user may use with a write method. */
    private const ALLOWED = [
        'app.*.bulk-export', 'app.*.bulk-pdf',
        'app.notifications.*', 'app.notification-preferences.*', 'app.saved-views.*',
        'app.settings.password', 'app.settings.sessions.*', 'app.settings.two-factor.*',
        'app.document-comments.*', 'app.wathq.*', 'app.ai-chat.*',
    ];

    public static function permits(Request $request): bool
    {
        if ($request->isMethodSafe()) {
            return true;
        }

        $name = (string) $request->route()?->getName();

        foreach (self::ALLOWED as $pattern) {
            if (fnmatch($pattern, $name)) {
                return true;
            }
        }

        return false;
    }
}
