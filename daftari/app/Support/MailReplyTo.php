<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Mail\Mailables\Address;

/**
 * Customer- and supplier-facing mail is sent from the platform address (or the
 * company's own SMTP account, when it has one) with the company name as the
 * display name. Without a Reply-To, a customer pressing Reply writes to the
 * platform mailbox. This points replies at the company's own email instead.
 */
class MailReplyTo
{
    /** @return array<int, Address> Empty when the company has no valid email of its own. */
    public static function for(?Company $company): array
    {
        $email = trim((string) $company?->email);

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [];
        }

        // Sending from that very address already routes replies there.
        if (strcasecmp($email, (string) config('mail.from.address')) === 0) {
            return [];
        }

        return [new Address($email, $company->name)];
    }
}
