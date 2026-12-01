<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends KingsChat direct messages through the KingsChat Developer API, as the project.
 *
 *   GET  https://connect.kingsch.at/developer/api/user/{username}/id
 *   POST https://connect.kingsch.at/developer/api/messages
 *   Header: api-key: <project API key>
 *   Body:   { "recipient_id": "<id>", "message": { "body": { "text": { "body": "..." } } } }
 *
 * The iPerform username is the KingsChat handle. The ID lookup works for any handle.
 * KingsChat still refuses the send with recipient_not_authorized until that person has
 * allowed the project, which happens when they sign in with KingsChat.
 * Never throws: a KingsChat problem must not break an appraisal action.
 */
class KingsChatMessenger
{
    private const API = 'https://connect.kingsch.at/developer/api';

    public ?string $lastError = null;

    public function send(User $user, string $text): bool
    {
        $recipientId = $this->storedId($user) ?? $this->lookupId($user);

        if (! $recipientId) {
            return false;
        }

        if ($this->sendToId($recipientId, $text, $user->id)) {
            return true;
        }

        if ($this->lastError !== 'That KingsChat user ID was not found.') {
            return false;
        }

        $freshId = $this->lookupId($user);

        if (! $freshId || $freshId === $recipientId) {
            return false;
        }

        return $this->sendToId($freshId, $text, $user->id);
    }

    /** Send to a raw KingsChat user ID (also handy for tinker tests). */
    public function sendToId(string $recipientId, string $text, ?int $userId = null): bool
    {
        $apiKey = config('services.kingschat.api_key');

        $this->lastError = null;

        if (! $apiKey) {
            $this->lastError = 'KingsChat is not configured.';
            Log::warning('KingsChat: KINGSCHAT_API_KEY is not set in .env');
            return false;
        }

        try {
            $res = Http::withHeaders(['api-key' => $apiKey])
                ->acceptJson()
                ->asJson()
                ->timeout(10)
                ->post(self::API . '/messages', [
                    'recipient_id' => $recipientId,
                    'message'      => ['body' => ['text' => ['body' => $text]]],
                ]);
        } catch (\Throwable $e) {
            $this->lastError = 'KingsChat could not be reached.';
            Log::warning('KingsChat send error: ' . $e->getMessage());
            return false;
        }

        if ($res->failed()) {
            $this->rememberFailure($res, $userId);
            return false;
        }

        return true;
    }

    /** A saved KingsChat profile id is 24 hex characters. Shorter values are placeholders. */
    private function storedId(User $user): ?string
    {
        $id = trim((string) $user->kc_user_id);

        return preg_match('/^[a-f0-9]{24}$/i', $id) ? $id : null;
    }

    /** GET /developer/api/user/{username}/id — the iPerform username is the KingsChat handle. */
    private function lookupId(User $user): ?string
    {
        $apiKey = config('services.kingschat.api_key');

        if (! $apiKey) {
            $this->lastError = 'KingsChat is not configured.';
            Log::warning('KingsChat: KINGSCHAT_API_KEY is not set in .env');

            return null;
        }

        $handle = strtolower(ltrim(trim((string) $user->username), '@'));

        if ($handle === '') {
            $this->lastError = $user->name . ' has no username to look up on KingsChat.';

            return null;
        }

        try {
            $res = Http::withHeaders(['api-key' => $apiKey])
                ->acceptJson()
                ->timeout(10)
                ->get(self::API . '/user/' . rawurlencode($handle) . '/id');
        } catch (\Throwable $e) {
            $this->lastError = 'KingsChat could not be reached.';
            Log::warning('KingsChat lookup error: ' . $e->getMessage());

            return null;
        }

        if ($res->failed()) {
            if ($res->json('error') === 'user_not_found') {
                $this->lastError = 'No KingsChat account uses the username ' . $handle . '.';
                Log::info('KingsChat user not found', ['user' => $user->id, 'handle' => $handle]);

                return null;
            }

            $this->rememberFailure($res, $user->id);

            return null;
        }

        $id = trim((string) $res->json('id'));

        if (! preg_match('/^[a-f0-9]{24}$/i', $id)) {
            $this->lastError = 'KingsChat did not return a user ID for ' . $handle . '.';

            return null;
        }

        if ($user->kc_user_id !== $id) {
            $user->forceFill(['kc_user_id' => $id])->save();
        }

        return $id;
    }

    private function rememberFailure($res, ?int $userId): void
    {
        $error = (string) ($res->json('error') ?: '');
        $this->lastError = match ($error) {
            'recipient_not_found' => 'That KingsChat user ID was not found.',
            'recipient_not_authorized' => 'That person has not allowed iPerform to message them. They need to sign in with KingsChat once. If they deleted that chat, they need to sign in again.',
            'invalid_api_key' => 'KingsChat rejected the API key on this server.',
            'cannot_send_to_self' => 'This account is the iPerform KingsChat project, so KingsChat will not message it from itself. Sign in as a staff or supervisor whose username is their own KingsChat handle, then send the test again.',
            default => 'KingsChat did not accept the message.',
        };
        Log::warning('KingsChat request failed', [
            'user'   => $userId,
            'status' => $res->status(),
            'error'  => $error,
            'body'   => $res->body(),
        ]);
    }
}
