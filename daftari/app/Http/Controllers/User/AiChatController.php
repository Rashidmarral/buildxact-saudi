<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AiChatConversation;
use App\Services\Ai\AiChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * A strictly read-only AI chat assistant scoped to the asking user's
 * own company data. Conversations are per-user (not shared
 * company-wide), since they may contain sensitive phrasing — every
 * action below checks both company_id (defense-in-depth beyond the
 * global scope) and user_id === Auth::id().
 */
class AiChatController extends Controller
{
    public function index()
    {
        $conversations = AiChatConversation::where('user_id', Auth::id())->orderByDesc('last_message_at')->orderByDesc('id')->get();

        return view('user.ai-chat.index', compact('conversations'));
    }

    public function create(): RedirectResponse
    {
        $conversation = AiChatConversation::create([
            'company_id' => Auth::user()->company_id,
            'user_id' => Auth::id(),
        ]);

        return redirect()->route('app.ai-chat.show', $conversation);
    }

    public function show(AiChatConversation $aiChatConversation, AiChatService $chat)
    {
        $this->authorizeConversation($aiChatConversation);

        $messages = $aiChatConversation->messages()->orderBy('id')->get();

        return view('user.ai-chat.show', [
            'conversation' => $aiChatConversation,
            'messages' => $messages,
            'configured' => $chat->isConfigured(),
        ]);
    }

    public function sendMessage(Request $request, AiChatConversation $aiChatConversation, AiChatService $chat): JsonResponse
    {
        $this->authorizeConversation($aiChatConversation);

        $data = $request->validate(['message' => ['required', 'string', 'max:4000']]);

        if ($aiChatConversation->title === null) {
            $aiChatConversation->update(['title' => str($data['message'])->limit(60)]);
        }

        $result = $chat->sendMessage($aiChatConversation, $data['message']);

        return response()->json([
            'success' => $result['success'],
            'messages' => $aiChatConversation->messages()->orderBy('id')->get(['id', 'role', 'content']),
        ]);
    }

    public function destroy(AiChatConversation $aiChatConversation): RedirectResponse
    {
        $this->authorizeConversation($aiChatConversation);

        $aiChatConversation->delete();

        return redirect()->route('app.ai-chat.index')->with('status', __('Conversation deleted.'));
    }

    private function authorizeConversation(AiChatConversation $conversation): void
    {
        abort_if($conversation->company_id !== Auth::user()->company_id, 404);
        abort_if($conversation->user_id !== Auth::id(), 404);
    }
}
