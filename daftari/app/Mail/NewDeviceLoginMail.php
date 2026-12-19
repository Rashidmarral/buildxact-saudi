<?php

namespace App\Mail;

use App\Mail\Concerns\AppliesTenantMailConfig;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class NewDeviceLoginMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, AppliesTenantMailConfig;

    public int $tries = 3;

    public function __construct(public readonly User $user, public readonly string $device, public readonly ?string $ip, public readonly CarbonInterface $at) {}

    public function envelope(): Envelope
    {
        $company = $this->user->company;
        $this->applyTenantMailConfig($company);

        return new Envelope(
            from: new Address(config('mail.from.address'), $company->name),
            subject: __('New sign-in to your account'),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.new-device-login', with: ['user' => $this->user, 'device' => $this->device, 'ip' => $this->ip, 'at' => $this->at, 'company' => $this->user->company]);
    }
}
