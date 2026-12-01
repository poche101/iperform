<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * "Continue with KingsChat" using the KingsChat Developer API.
 *
 * The login button uses the KingsChat web SDK in a popup. The popup returns an
 * access token to this page (same site), we verify it, then send the browser to
 * that person's appraisal home. The session cookie is set on our own request,
 * so the next page is actually signed in.
 *
 * KingsChat can also return the browser to the site root (the redirect URL on
 * the app). That return is a cross-site request, so the browser will not keep a
 * session cookie set on it. callback() only checks the token, then finish()
 * signs the person in on a request to this site and redirects home.
 *
 * Never creates accounts. The iPerform username must equal the person's KingsChat handle.
 */
class KingsChatAuthController extends Controller
{
    private const API = 'https://connect.kingsch.at/developer/api';

    private const FAIL_MESSAGE = 'KingsChat sign-in failed. Your iPerform username must be your KingsChat handle.';

    public function start()
    {
        $clientId = config('services.kingschat.client_id');
        $loginUrl = config('services.kingschat.login_url');

        if (! $clientId || ! $loginUrl) {
            return redirect()->route('login')
                ->withErrors(['username' => 'KingsChat sign-in is not set up yet.']);
        }

        // One-time state. Stored in the cache, not the session: KingsChat's return
        // comes from another site, so the browser will not send our session cookie with it.
        $state = Str::random(40);
        Cache::put('kc_state:' . $state, true, now()->addMinutes(10));

        $separator = str_contains($loginUrl, '?') ? '&' : '?';

        // The current KingsChat login page reads `clientId` (not the older `client_id`).
        // Sending the old name makes KingsChat look up the wrong application and show
        // "Internal error code 1" after the person submits their KingsChat password.
        return redirect()->away($loginUrl . $separator . http_build_query([
            'clientId'  => $clientId,
            'client_id' => $clientId,
            'origin'    => $state,
        ]));
    }

    /**
     * Same-site sign-in from the login page. The SDK already proved the token
     * with KingsChat; we check the profile and start the session here.
     */
    public function token(Request $request)
    {
        $request->validate(['access_token' => 'required|string']);

        $user = $this->userFromAccessToken((string) $request->input('access_token'));

        if (! $user) {
            return response()->json(['message' => self::FAIL_MESSAGE], 422);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return response()->json([
            'redirect' => route($this->homeRouteFor($user)),
        ]);
    }

    /**
     * KingsChat returns the browser to the site root, by GET or by form POST.
     * A plain visit to "/" is not a return, and goes to the login page.
     */
    public function callback(Request $request)
    {
        $accessToken = (string) ($request->input('access_token') ?: $request->input('accessToken') ?: '');
        $code = (string) $request->input('code', '');
        $state = (string) ($request->input('origin') ?: $request->input('state') ?: '');

        $isReturn = $request->isMethod('post')
            || $accessToken !== ''
            || $code !== ''
            || $state !== '';

        if (! $isReturn) {
            return redirect()->route('login');
        }

        $fail = fn () => redirect()->route('login')->withErrors([
            'username' => self::FAIL_MESSAGE,
        ]);

        // Reject a state we did not issue. A missing state is allowed: KingsChat
        // does not always echo `origin`, and rejecting it sent everyone back to login.
        if ($state !== '' && ! Cache::pull('kc_state:' . $state)) {
            Log::warning('KingsChat callback rejected: unknown origin state');

            return $fail();
        }

        if ($accessToken === '' && $code === '') {
            Log::warning('KingsChat callback had no code or access token', [
                'keys' => array_keys($request->except(['password'])),
            ]);

            return $fail();
        }

        try {
            if ($accessToken === '') {
                $tokens = Http::acceptJson()->asJson()->timeout(10)->post(self::API . '/oauth2/token', [
                    'grant_type' => 'code',
                    'client_id'  => config('services.kingschat.client_id'),
                    'code'       => $code,
                ]);

                if ($tokens->failed() || ! $tokens->json('access_token')) {
                    Log::warning('KingsChat code exchange failed', [
                        'status' => $tokens->status(),
                        'error'  => $tokens->json('error'),
                    ]);

                    return $fail();
                }

                $accessToken = (string) $tokens->json('access_token');
            }
        } catch (\Throwable $e) {
            Log::warning('KingsChat sign-in error: ' . $e->getMessage());

            return $fail();
        }

        $user = $this->userFromAccessToken($accessToken);

        if (! $user) {
            return $fail();
        }

        // A 302 here is lost: the service worker treats that cross-site return as a
        // manual redirect and never follows it, so the browser stays on KingsChat.
        // A normal page can navigate itself.
        $ticket = Str::random(40);
        Cache::put('kc_login:' . $ticket, $user->id, now()->addMinutes(5));

        return $this->handoff(route('login.kingschat.finish', ['ticket' => $ticket]));
    }

    /**
     * First request that belongs to this site. The session cookie set here is
     * kept, then the browser is sent to the appraisal home for the person's role.
     */
    public function finish(Request $request)
    {
        $ticket = (string) $request->query('ticket', '');
        $userId = $ticket !== '' ? Cache::pull('kc_login:' . $ticket) : null;
        $user = $userId ? User::find($userId) : null;

        if (! $user) {
            return redirect()->route('login')->withErrors([
                'username' => self::FAIL_MESSAGE,
            ]);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return $this->handoff(route($this->homeRouteFor($user)));
    }

    private function handoff(string $url)
    {
        return response()->view('auth.kingschat-handoff', ['url' => $url]);
    }

    private function userFromAccessToken(string $accessToken): ?User
    {
        try {
            $res = Http::withToken($accessToken)
                ->acceptJson()->timeout(10)
                ->get(self::API . '/user/profile');

            if ($res->failed()) {
                $res = Http::withToken($accessToken)
                    ->acceptJson()->timeout(10)
                    ->get('https://connect.kingsch.at/api/profile');
            }
        } catch (\Throwable $e) {
            Log::warning('KingsChat sign-in error: ' . $e->getMessage());

            return null;
        }

        if ($res->failed()) {
            Log::warning('KingsChat profile request failed', ['status' => $res->status()]);

            return null;
        }

        if (config('services.kingschat.debug')) {
            Log::info('KingsChat profile response', $res->json() ?? []);
        }

        return $this->matchProfile($res->json() ?? []);
    }

    private function matchProfile(array $payload): ?User
    {
        $profile = $payload['profile'] ?? $payload;

        $kcUserId = data_get($profile, 'id')
            ?? data_get($profile, 'user.user_id')
            ?? data_get($profile, 'user.id')
            ?? data_get($payload, 'id');
        $kcUserId = $kcUserId !== null && $kcUserId !== '' ? (string) $kcUserId : null;

        $handle = strtolower(ltrim((string) (
            data_get($profile, 'username')
            ?? data_get($profile, 'user.username')
            ?? data_get($payload, 'username')
            ?? ''
        ), '@'));

        if (! $kcUserId || $handle === '') {
            Log::warning('KingsChat profile missing id or username', [
                'keys' => array_keys($payload),
            ]);

            return null;
        }

        $user = User::where('kc_user_id', $kcUserId)->first();

        if (! $user) {
            $user = User::whereRaw('LOWER(username) = ?', [$handle])->first();

            if ($user && $user->kc_user_id !== null && $user->kc_user_id !== '' && $user->kc_user_id !== $kcUserId) {
                Log::warning('KingsChat account already linked to a different iPerform user', [
                    'user' => $user->id,
                ]);

                return null;
            }
        }

        if (! $user) {
            Log::warning('KingsChat handle has no iPerform account', ['handle' => $handle]);

            return null;
        }

        if ($user->kc_user_id !== $kcUserId) {
            $user->forceFill(['kc_user_id' => $kcUserId])->save();
        }

        return $user;
    }

    private function homeRouteFor(User $user): string
    {
        return match ($user->role) {
            'staff_performance' => 'hr.dashboard',
            'supervisor'        => 'supervisor.dashboard',
            default             => 'staff.dashboard',
        };
    }
}
