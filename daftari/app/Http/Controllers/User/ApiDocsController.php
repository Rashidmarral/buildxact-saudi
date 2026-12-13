<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Support\ApiDocs;

class ApiDocsController extends Controller
{
    public function __invoke()
    {
        return view('user.settings.api-docs', [
            'groups' => collect(ApiDocs::endpoints())->groupBy('group'),
            'baseUrl' => url('/api/v1'),
            'events' => ApiDocs::webhookEvents(),
        ]);
    }
}
