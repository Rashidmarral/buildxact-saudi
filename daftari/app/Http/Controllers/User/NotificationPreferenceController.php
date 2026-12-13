<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Support\NotificationCategory;
use Illuminate\Http\Request;

class NotificationPreferenceController extends Controller
{
    public function edit(Request $request)
    {
        return view('user.notifications.preferences', [
            'categories' => NotificationCategory::all(),
            'user' => $request->user(),
        ]);
    }

    public function update(Request $request)
    {
        $request->validate([
            'prefs' => ['nullable', 'array'],
            'prefs.*' => ['array'],
        ]);

        $input = (array) $request->input('prefs', []);
        $prefs = [];
        foreach (NotificationCategory::keys() as $key) {
            // An unticked box is simply absent from the form, so read every
            // category/channel explicitly rather than only what was posted.
            $prefs[$key] = [
                'app' => ! empty($input[$key]['app']),
                'email' => ! empty($input[$key]['email']),
            ];
        }

        $request->user()->update(['notification_preferences' => $prefs]);

        return redirect()->route('app.notification-preferences.edit')->with('status', __('Notification preferences saved.'));
    }
}
