<?php

namespace App\Http\Controllers\User\Concerns;

use App\Mail\DocumentMail;
use App\Models\AuditLog;
use App\Services\CompanyMailService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;

trait EmailsClientDocuments
{
    /**
     * Sends $document's PDF to its client, through the company's own mail settings, and
     * records when and where it went. The caller has already checked the status.
     *
     * @param  array<string, string>  $rows
     */
    private function emailToClient(Model $document, string $typeLabel, string $number, string $pdf, array $rows, string $auditAction)
    {
        $client = $document->client;
        if (! $client) {
            return back()->withErrors(['email' => __('This client record no longer exists.')]);
        }
        if (! $client->email) {
            return back()->withErrors(['email' => __('This client has no email address on file. Add one on the client record first.')]);
        }

        app(CompanyMailService::class)->applyFor($document->company);
        Mail::to($client->email)->send(new DocumentMail($document->company, $typeLabel, $number, $client->name, $rows, $pdf));

        $document->forceFill(['emailed_at' => now(), 'emailed_to' => $client->email])->save();
        AuditLog::record($auditAction, $document, __('Emailed :type :number to :email', ['type' => $typeLabel, 'number' => $number, 'email' => $client->email]));

        return back()->with('status', __(':type emailed to :email.', ['type' => $typeLabel, 'email' => $client->email]));
    }
}
