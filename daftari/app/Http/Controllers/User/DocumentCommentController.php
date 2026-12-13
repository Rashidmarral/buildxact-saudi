<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\DocumentComment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DocumentCommentController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', array_keys(DocumentComment::TYPES))],
            'id' => ['required', 'integer'],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        [$class, $permission] = DocumentComment::TYPES[$data['type']];
        abort_unless(Auth::user()->hasPermission($permission), 403);
        $document = $class::findOrFail($data['id']); // company-scoped: another company's id is a 404

        DocumentComment::create([
            'company_id' => Auth::user()->company_id,
            'commentable_type' => $data['type'],
            'commentable_id' => $document->getKey(),
            'user_id' => Auth::id(),
            'body' => trim($data['body']),
        ]);

        return back()->with('status', __('Note added.'))->withFragment('internal-notes');
    }

    public function destroy(DocumentComment $comment)
    {
        $user = Auth::user();
        abort_unless($user->hasPermission(DocumentComment::TYPES[$comment->commentable_type][1] ?? 'settings'), 403);
        abort_unless($comment->user_id === $user->id || $user->isOwner(), 403);

        $comment->delete();

        return back()->with('status', __('Note deleted.'))->withFragment('internal-notes');
    }
}
