<?php

namespace App\Services;

use App\Mail\NewDeviceLoginMail;
use App\Models\KnownDevice;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Support\UserAgentSummary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/**
 * Opt-in (companies.new_device_alert). A device is "browser on OS" — not the
 * IP, which changes constantly. A user's first recorded sign-in is just the
 * baseline; after that, a sign-in from an unrecognised device emails them
 * and drops a bell notification. Never allowed to break a login.
 */
class NewDeviceLoginAlert
{
    public function check(User $user, Request $request): void
    {
        try {
            if (! $user->company?->new_device_alert) {
                return;
            }

            $label = UserAgentSummary::describe($request->userAgent());
            $fingerprint = hash('sha256', $user->id.'|'.$label);
            $ip = $request->ip();

            $device = KnownDevice::where('user_id', $user->id)->where('fingerprint', $fingerprint)->first();

            if ($device) {
                $device->update(['last_seen_at' => now(), 'last_ip' => $ip]);

                return;
            }

            $isBaseline = ! KnownDevice::where('user_id', $user->id)->exists();

            KnownDevice::create([
                'user_id' => $user->id, 'fingerprint' => $fingerprint, 'label' => $label,
                'last_ip' => $ip, 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);

            if ($isBaseline || ! $user->email) {
                return;
            }

            app(CompanyMailService::class)->applyFor($user->company);
            Mail::to($user->email)->send(new NewDeviceLoginMail($user, $label, $ip, now()));
            $user->notify(new GenericNotification(
                title: __('New sign-in to your account'),
                body: __(':device from IP :ip. If this was not you, change your password now.', ['device' => $label, 'ip' => $ip ?? '—']),
                url: route('app.settings.two-factor', [], false),
                icon: 'shield',
                category: 'alerts',
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
