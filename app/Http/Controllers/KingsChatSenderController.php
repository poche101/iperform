<?php

namespace App\Http\Controllers;

use App\Models\KingsChatToken;
use App\Models\User;
use App\Services\KingsChatMessenger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class KingsChatSenderController extends Controller
{
    public function show()
    {
        abort_unless(Auth::user()->isStaffPerformance(), 403);

        return view('staff_performance.kingschat', [
            'linked' => User::whereNotNull('kc_user_id')->where('kc_user_id', '!=', '')->count(),
            'people' => User::count(),
        ]);
    }

    /** Send one message to the signed-in HR user, to prove delivery. */
    public function test(Request $request, KingsChatMessenger $messenger)
    {
        abort_unless(Auth::user()->isStaffPerformance(), 403);

        $user = $request->user();
        $ok = $messenger->send(
            $user,
            'iPerform: KingsChat notifications are connected. You can ignore this message.'
        );

        return back()->with(
            $ok ? 'success' : 'error',
            $ok ? 'Test message sent to your KingsChat.' : ($messenger->lastError ?: 'The test message was not sent.')
        );
    }

    public function store(Request $request)
    {
        abort_unless(Auth::user()->isStaffPerformance(), 403);

        $data = $request->validate([
            'access_token'      => 'required|string',
            'refresh_token'     => 'nullable|string',
            'expires_in_millis' => 'nullable|integer',
        ]);

        KingsChatToken::query()->delete(); // only one sender account at a time

        KingsChatToken::create([
            'access_token'  => $data['access_token'],
            'refresh_token' => $data['refresh_token'] ?? null,
            'expires_at'    => now()->addMilliseconds($data['expires_in_millis'] ?? 3600000),
        ]);

        return response()->json(['ok' => true]);
    }
}
