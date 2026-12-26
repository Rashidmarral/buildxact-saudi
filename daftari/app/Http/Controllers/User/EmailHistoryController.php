<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use Illuminate\Http\Request;

class EmailHistoryController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $logs = EmailLog::query()
            ->when($q !== '', function ($query) use ($q) {
                $like = '%'.addcslashes($q, '%_\\').'%';
                $query->where(fn ($w) => $w->where('to_address', 'like', $like)->orWhere('subject', 'like', $like));
            })
            ->orderByDesc('sent_at')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        return view('user.settings.email-history', ['logs' => $logs, 'q' => $q]);
    }
}
