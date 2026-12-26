<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TextSnippet;
use Illuminate\Http\Request;

class TextSnippetController extends Controller
{
    private const MAX_PER_COMPANY = 50;

    public function index()
    {
        return view('user.text-snippets.index', ['snippets' => TextSnippet::orderBy('title')->get()]);
    }

    public function store(Request $request)
    {
        if (TextSnippet::count() >= self::MAX_PER_COMPANY) {
            return back()->withErrors(['title' => __('You can save up to :max snippets. Delete one first.', ['max' => self::MAX_PER_COMPANY])]);
        }

        $snippet = TextSnippet::create($this->validated($request) + ['company_id' => $request->user()->company_id]);
        AuditLog::record('text_snippet.create', $snippet, __('Saved text snippet ":title"', ['title' => $snippet->title]));

        return back()->with('status', __('Snippet saved.'));
    }

    public function update(Request $request, TextSnippet $textSnippet)
    {
        $textSnippet->update($this->validated($request));

        return back()->with('status', __('Snippet updated.'));
    }

    public function destroy(TextSnippet $textSnippet)
    {
        AuditLog::record('text_snippet.delete', $textSnippet, __('Deleted text snippet ":title"', ['title' => $textSnippet->title]));
        $textSnippet->delete();

        return back()->with('status', __('Snippet deleted.'));
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'body' => ['required', 'string', 'max:2000'],
        ]);
    }
}
