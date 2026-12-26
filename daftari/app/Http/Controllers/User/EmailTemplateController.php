<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\EmailTemplate;
use App\Services\EmailTemplateService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmailTemplateController extends Controller
{
    public function index()
    {
        return view('user.email-templates.index', [
            'definitions' => EmailTemplateService::definitions(),
            'saved' => EmailTemplate::all()->keyBy('key'),
        ]);
    }

    public function update(Request $request, string $key)
    {
        abort_unless(in_array($key, EmailTemplateService::keys(), true), 404);

        $data = $request->validate([
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        $companyId = $request->user()->company_id;
        EmailTemplate::updateOrCreate(['company_id' => $companyId, 'key' => $key], $data);
        AuditLog::record('email_template.update', null, __('Edited the ":key" email template', ['key' => $key]));

        return redirect()->route('app.email-templates.index', ['#'.$key])->with('status', __('Email template saved.'));
    }

    public function reset(Request $request, string $key)
    {
        abort_unless(in_array($key, EmailTemplateService::keys(), true), 404);

        EmailTemplate::where('key', $key)->delete();

        return redirect()->route('app.email-templates.index', ['#'.$key])->with('status', __('Restored the built-in wording.'));
    }
}
