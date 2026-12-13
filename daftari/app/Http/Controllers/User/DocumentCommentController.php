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

        $note = DocumentComment::create([
            'company_id' => Auth::user()->company_id,
            'commentable_type' => $data['type'],
            'commentable_id' => $document->getKey(),
            'user_id' => Auth::id(),
            'body' => trim($data['body']),
        ]);

        // Tell each teammate named with "@Full Name" (never the author).
        $number = $document->invoice_number ?? $document->quotation_number ?? $document->order_number ?? $document->credit_note_number ?? $document->bill_number ?? $document->po_number ?? '#'.$document->getKey();
        foreach (DocumentComment::mentionedIn($note->body, $data['type'], (int) Auth::user()->company_id) as $mentioned) {
            if ($mentioned->id === Auth::id()) {
                continue;
            }

            $mentioned->notify(new \App\Notifications\GenericNotification(
                __(':name mentioned you', ['name' => Auth::user()->name]),
                __('On :document: :note', ['document' => $number, 'note' => \Illuminate\Support\Str::limit($note->body, 120)]),
                DocumentComment::urlFor($data['type'], $document),
                'bell',
                'team',
            ));
        }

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
