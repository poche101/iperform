<?php

namespace App\Http\Controllers;

use App\Models\Appraisal;
use App\Models\AppraisalCycle;
use Illuminate\Support\Facades\Auth;

class StaffController extends Controller
{
    public function dashboard()
    {
        $user  = Auth::user();
        $cycle = AppraisalCycle::where('is_active', true)->first();
        // A staff with several supervisors has one appraisal per supervisor; the dashboard shows
        // the most advanced one and the full list is passed along as $appraisals.
        $appraisals = $cycle
            ? Appraisal::with('supervisor')->where('staff_id', $user->id)->where('cycle_id', $cycle->id)->get()
            : collect();

        $order = ['approved' => 4, 'with_staff_performance' => 3, 'submitted' => 2, 'drafting' => 1];
        $appraisal = $appraisals->sortByDesc(fn ($a) => $order[$a->status] ?? 0)->first();

        return view('staff.dashboard', compact('user', 'cycle', 'appraisal', 'appraisals'));
    }
}
