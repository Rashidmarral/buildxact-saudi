<?php

namespace App\Support;

use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Who a document is emailed to. Staff may pick any of the client's own
 * addresses (the main one or a saved contact), add CC addresses and a short
 * personal note. With nothing submitted the document goes to the client's
 * main address exactly as before.
 */
class EmailRecipients
{
    public const MAX_CC = 5;

    /** @return array{to: array<int,string>, cc: array<int,string>, note: ?string} */
    public static function fromRequest(Request $request, Client $client): array
    {
        $request->validate([
            'recipients' => ['nullable', 'array', 'max:10'],
            'recipients.*' => ['email'],
            'cc' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $allowed = self::clientAddresses($client);
        $to = collect($request->input('recipients', []))
            ->map(fn ($email) => strtolower(trim((string) $email)))
            ->filter(fn ($email) => in_array($email, $allowed, true))
            ->unique()->values()->all();

        if ($request->has('recipients') && $to === []) {
            throw ValidationException::withMessages(['recipients' => __('Pick at least one of the client\'s addresses.')]);
        }

        $cc = collect(preg_split('/[\s,;]+/', (string) $request->input('cc', ''), -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($email) => strtolower(trim($email)))->unique()->values();

        foreach ($cc as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['cc' => __('":email" is not a valid email address.', ['email' => $email])]);
            }
        }
        if ($cc->count() > self::MAX_CC) {
            throw ValidationException::withMessages(['cc' => __('You can copy at most :n addresses.', ['n' => self::MAX_CC])]);
        }

        $note = trim((string) $request->input('note', ''));

        return [
            'to' => $to === [] ? array_filter([$client->email]) : $to,
            'cc' => $cc->reject(fn ($email) => in_array($email, $to, true))->values()->all(),
            'note' => $note === '' ? null : $note,
        ];
    }

    /** The client's main address plus every saved contact's, lower-cased. */
    public static function clientAddresses(Client $client): array
    {
        return collect([$client->email])
            ->merge($client->contacts->pluck('email'))
            ->filter()->map(fn ($email) => strtolower(trim($email)))->unique()->values()->all();
    }
}
