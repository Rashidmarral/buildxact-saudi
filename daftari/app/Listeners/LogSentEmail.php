<?php

namespace App\Listeners;

use App\Models\Company;
use App\Models\EmailLog;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\Mime\Email;

/**
 * Records every outgoing email against the company it belongs to, so staff
 * can answer "did the client get that invoice?". The company is taken from
 * the mailable's own view data (company / invoice / bill / ...) and falls
 * back to the signed-in user's company; platform emails with neither are
 * not logged. Logging must never break sending, so any failure is swallowed.
 */
class LogSentEmail
{
    public function handle(MessageSent $event): void
    {
        try {
            $companyId = $this->companyId($event->data ?? []);
            if (! $companyId) {
                return;
            }

            $message = $event->message;
            $subject = $message instanceof Email ? $message->getSubject() : null;
            $attachments = $message instanceof Email ? count($message->getAttachments()) : 0;

            foreach ($message instanceof Email ? $message->getTo() : [] as $to) {
                EmailLog::withoutGlobalScopes()->create([
                    'company_id' => $companyId,
                    'to_address' => mb_substr($to->getAddress(), 0, 255),
                    'subject' => $subject !== null ? mb_substr($subject, 0, 500) : null,
                    'has_attachment' => $attachments > 0,
                    'sent_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function companyId(array $data): ?int
    {
        foreach ($data as $value) {
            if ($value instanceof Company) {
                return $value->id;
            }
        }
        foreach ($data as $value) {
            if (is_object($value) && isset($value->company_id) && $value->company_id) {
                return (int) $value->company_id;
            }
        }

        return Auth::user()?->company_id ? (int) Auth::user()->company_id : null;
    }
}
