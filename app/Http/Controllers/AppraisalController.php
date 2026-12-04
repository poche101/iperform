<?php

namespace App\Http\Controllers;

use App\Jobs\SendKingsChatMessage;
use App\Models\Appraisal;
use App\Models\AppraisalCycle;
use App\Models\AppraisalKra;
use App\Models\AppraisalTask;
use App\Models\AppraisalInnovation;
use App\Models\AppraisalCompetency;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class AppraisalController extends Controller
{
    private function activeCycle()
    {
        return AppraisalCycle::where('is_active', true)->firstOrFail();
    }

    /**
     * Queue a KingsChat message for a user. Sends after the page response, so a slow or
     * failing KingsChat call can never delay or break the request. Safe to call with null.
     */
    private function kcNotify(?int $userId, string $text): void
    {
        if ($userId) {
            SendKingsChatMessage::dispatchAfterResponse($userId, $text);
        }
    }

    /**
     * "NOVEMBER" -> "NOVEMBER appraisal", but "NOVEMBER APPRAISAL" stays as it is,
     * so messages never read "NOVEMBER APPRAISAL appraisal".
     */
    private function appraisalName(string $cycleName): string
    {
        $name = trim($cycleName);
        return preg_match('/appraisal$/i', $name) ? $name : $name . ' appraisal';
    }

    /**
     * Staff: view own appraisal for a cycle. A staff with several supervisors has ONE appraisal per
     * supervisor, so ?supervisor=ID switches between them (the main supervisor is the default).
     */
    public function staffShow(Request $request)
    {
        $user = Auth::user();
        $this->activeCycle(); // 404 if no cycle is active
        // Supervisors can pick an earlier month they have not submitted yet (?cycle=ID)
        $cycleOptions = AppraisalCycle::availableFor($user);
        $cycle = AppraisalCycle::resolveFor($user, $request->query('cycle'));

        $mySupervisors = $user->allSupervisors();
        if ($mySupervisors->isEmpty()) {
            return redirect()->route('staff.dashboard')
                ->with('error', 'You have no supervisor assigned yet. Contact HR.');
        }

        $current = $mySupervisors->firstWhere('id', (int) $request->query('supervisor')) ?? $mySupervisors->first();

        $appraisal = Appraisal::with(['kras','tasks','innovations','competencies'])
            ->where('staff_id', $user->id)
            ->where('cycle_id', $cycle->id)
            ->where('supervisor_id', $current->id)
            ->first();

        if (!$appraisal) {
            // Don't create an empty draft nobody can fill in once the deadline has passed
            if (!$cycle->isOpenFor($user)) {
                return redirect()->route('staff.dashboard')
                    ->with('error', "The deadline for {$cycle->name} has passed. Contact HR for an extension.");
            }

            $appraisal = Appraisal::forSupervisor($user->id, $cycle->id, $current->id);
        }

        $this->ensureCompetencies($appraisal);
        $appraisal->load(['kras','tasks','innovations','competencies']);

        // One tab per supervisor, with the state of that supervisor's appraisal
        $existing = Appraisal::where('staff_id', $user->id)->where('cycle_id', $cycle->id)->get()->keyBy('supervisor_id');
        $supervisorTabs = $mySupervisors->map(fn ($sup) => [
            'supervisor' => $sup,
            'status'     => $existing[$sup->id]->status ?? null,
            'active'     => $sup->id === $current->id,
        ]);

        return view('appraisal.show', [
            'appraisal'      => $appraisal,
            'cycle'          => $cycle,
            'cycleOptions'   => $cycleOptions,
            'supervisorTabs' => $supervisorTabs,
            'currentSupervisor' => $current,
            'readOnly'       => !$this->isEditableByStaff($appraisal),
        ]);
    }

    /** Staff: list all of my appraisals across every cycle, past and present */
    public function staffHistory(Request $request)
    {
        $query = Appraisal::with('cycle')
            ->where('staff_id', Auth::id());

        if ($search = $request->input('search')) {
            $query->whereHas('cycle', fn($c) => $c->where('name', 'like', "%{$search}%"));
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($from = $request->input('from')) {
            $query->whereHas('cycle', fn($c) => $c->whereDate('deadline', '>=', $from));
        }

        if ($to = $request->input('to')) {
            $query->whereHas('cycle', fn($c) => $c->whereDate('deadline', '<=', $to));
        }

        $appraisals = $query->orderByDesc('created_at')->paginate(10)->withQueryString();

        return view('appraisal.staff-history', compact('appraisals'));
    }

    /** Staff: view any of my own appraisals by id, regardless of cycle or status (read-only once locked) */
    public function staffShowAny(Appraisal $appraisal)
    {
        abort_unless($appraisal->staff_id === Auth::id(), 403);
        $appraisal->load(['kras','tasks','innovations','competencies','cycle']);
           $this->ensureCompetencies($appraisal);   // ADD THIS LINE
        return view('appraisal.show', [
            'appraisal' => $appraisal,
            'cycle' => $appraisal->cycle,
            'readOnly' => !$this->isEditableByStaff($appraisal),
        ]);
    }

    /** Staff: save draft */
    public function staffSave(Request $request, Appraisal $appraisal)
    {
        $this->authorizeStaff($appraisal);

        // KRAs
        $appraisal->kras()->delete();
        foreach ($request->input('kras', []) as $i => $row) {
            if (empty($row['kra'])) continue;
            AppraisalKra::create([
                'appraisal_id'         => $appraisal->id,
                'sn'                   => $i + 1,
                'kra'                  => $row['kra'],
                'target'               => $row['target'] ?? '',
                'achievement'          => $row['achievement'] ?? '',
                'completion_percentage'=> max(0, min(100, (int)($row['completion_percentage'] ?? 0))),
                'staff_score'          => $row['staff_score'] ?? null,
            ]);
        }

        // Tasks
        $appraisal->tasks()->delete();
        foreach ($request->input('tasks', []) as $i => $row) {
            if (empty($row['task'])) continue;
            AppraisalTask::create([
                'appraisal_id'         => $appraisal->id,
                'sn'                   => $i + 1,
                'task'                 => $row['task'],
                'performance'          => $row['performance'] ?? '',
                'completion_percentage'=> max(0, min(100, (int)($row['completion_percentage'] ?? 0))),
                'staff_score'          => $row['staff_score'] ?? null,
            ]);
        }

        // Innovations
        $appraisal->innovations()->delete();
        foreach ($request->input('innovations', []) as $i => $row) {
            if (empty($row['idea'])) continue;
            AppraisalInnovation::create([
                'appraisal_id'         => $appraisal->id,
                'sn'                   => $i + 1,
                'idea'                 => $row['idea'],
                'impact'               => $row['impact'] ?? '',
                'completion_percentage'=> max(0, min(100, (int)($row['completion_percentage'] ?? 0))),
                'staff_score'          => $row['staff_score'] ?? null,
            ]);
        }

        // Competencies
        foreach ($request->input('competencies', []) as $id => $score) {
            AppraisalCompetency::where('id', $id)->where('appraisal_id', $appraisal->id)->update(['staff_score'=>$score]);
        }

        // Sections 5 & 6
        $appraisal->update([
            'section5' => $request->input('section5', []),
            'section6' => $request->input('section6', []),
        ]);

        return back()->with('success', 'Draft saved successfully.');
    }

    /** Staff: submit to supervisor */
    public function staffSubmit(Request $request, Appraisal $appraisal)
    {
        $this->authorizeStaff($appraisal);

        // Only notify on the first submission, not when staff re-submit edits before grading starts
        $firstSubmission = $appraisal->status !== 'submitted';

        $appraisal->update(['status'=>'submitted','submitted_at'=>now()]);

        if ($firstSubmission) {
            $appraisal->loadMissing(['staff', 'cycle']);
            $staffName = $appraisal->staff->name ?? 'A staff member';
            $cycleName = $appraisal->cycle->name ?? 'the current cycle';

            // KingsChat: tell the supervisor there is an appraisal to review
            $this->kcNotify(
                $appraisal->supervisor_id,
                "iPerform: {$staffName} has submitted their {$this->appraisalName($cycleName)} for your review.\n"
                . route('supervisor.appraisal.show', $appraisal)
            );
        }

        return redirect()->route('staff.dashboard')->with('success', 'Appraisal submitted to your supervisor!');
    }

    /**
     * Supervisor (of this appraisal) or Staff Performance: send an appraisal back to the staff to fix.
     * Works after the staff submitted it, and after the supervisor submitted it to Staff Performance.
     */
    public function returnToStaff(Request $request, Appraisal $appraisal)
    {
        $user = Auth::user();
        abort_unless(
            $user->isStaffPerformance() || ($user->isSupervisor() && $appraisal->supervisor_id === $user->id),
            403
        );

        $request->validate([
            'return_reason' => 'required|string|min:5|max:1000',
        ], [
            'return_reason.required' => 'Please say what the staff member needs to fix.',
            'return_reason.min'      => 'Please give a little more detail about what needs fixing.',
        ]);

        if ($appraisal->status === 'approved') {
            return back()->with('error', 'This appraisal is already approved and cannot be sent back.');
        }
        if ($appraisal->status === 'drafting') {
            return back()->with('error', 'This appraisal is already with the staff member and can be edited.');
        }

        $appraisal->update([
            'status'               => 'drafting',
            'submitted_at'         => null,
            'forwarded_at'         => null,
            'supervisor_confirmed' => false,
            'returned_at'          => now(),
            'returned_by'          => $user->id,
            'return_reason'        => $request->return_reason,
        ]);

        $appraisal->loadMissing(['staff', 'cycle']);
        $cycleName = $appraisal->cycle->name ?? 'the current cycle';
        $this->kcNotify(
            $appraisal->staff_id,
            "iPerform: {$user->name} has sent your {$this->appraisalName($cycleName)} back for correction.\nReason: {$request->return_reason}\n"
            . route('staff.appraisal', ['cycle' => $appraisal->cycle_id])
        );

        return redirect()
            ->route($user->isStaffPerformance() ? 'hr.dashboard' : 'supervisor.dashboard')
            ->with('success', "{$appraisal->staff->name}'s appraisal was sent back for correction.");
    }

    /** Supervisor: show appraisal for grading (any cycle, any time: the deadline only locks staff) */
    public function supervisorShow(Appraisal $appraisal)
    {
        $this->authorizeSupervisor($appraisal);
        $appraisal->load(['kras','tasks','innovations','competencies','staff','cycle']);
        return view('appraisal.supervisor', compact('appraisal'));
    }

    /** Supervisor: list all appraisals I supervise, across every cycle, past and present */
    public function supervisorHistory(Request $request)
    {
        $query = Appraisal::with(['staff','cycle'])
            ->where('supervisor_id', Auth::id());

        if ($search = $request->input('search')) {
            $query->whereHas('staff', fn($s) => $s->where('name', 'like', "%{$search}%"));
        }

        if ($department = $request->input('department')) {
            $query->whereHas('staff', fn($s) => $s->where('department', $department));
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($from = $request->input('from')) {
            $query->whereHas('cycle', fn($c) => $c->whereDate('deadline', '>=', $from));
        }

        if ($to = $request->input('to')) {
            $query->whereHas('cycle', fn($c) => $c->whereDate('deadline', '<=', $to));
        }

        $appraisals = $query->orderByDesc('created_at')->paginate(10)->withQueryString();

        $departments = User::supervisedBy(Auth::id())
            ->whereNotNull('department')
            ->distinct()
            ->orderBy('department')
            ->pluck('department');

        return view('appraisal.supervisor-history', compact('appraisals', 'departments'));
    }

    /** Supervisor: save grades */
    public function supervisorSave(Request $request, Appraisal $appraisal)
    {
        $this->authorizeSupervisor($appraisal);

        // First time the supervisor touches this appraisal, lock the staff out of further edits
        if (is_null($appraisal->grading_started_at)) {
            $appraisal->update(['grading_started_at' => now()]);
        }

        // Update supervisor scores on KRAs
        foreach ($request->input('kra_scores', []) as $id => $score) {
            AppraisalKra::where('id', $id)->where('appraisal_id', $appraisal->id)->update(['supervisor_score'=>$score]);
        }
        foreach ($request->input('task_scores', []) as $id => $score) {
            AppraisalTask::where('id', $id)->where('appraisal_id', $appraisal->id)->update(['supervisor_score'=>$score]);
        }
        foreach ($request->input('innovation_scores', []) as $id => $score) {
            AppraisalInnovation::where('id', $id)->where('appraisal_id', $appraisal->id)->update(['supervisor_score'=>$score]);
        }
        foreach ($request->input('competency_scores', []) as $id => $score) {
            AppraisalCompetency::where('id', $id)->where('appraisal_id', $appraisal->id)->update(['supervisor_score'=>$score]);
        }

        $appraisal->update([
            'section6' => $request->input('section6', $appraisal->section6),
            'section7_items' => $request->input('section7', $appraisal->section7_items),
            'overall_contribution' => $request->input('overall_contribution'),
            'key_strengths' => $request->input('key_strengths'),
            'areas_for_improvement' => $request->input('areas_for_improvement'),
            'salary_percent' => $request->input('salary_percent'),
            'supervisor_comments' => $request->input('supervisor_comments'),
        ]);

        // Section 7 extras: misconduct row, summary scores, total and its comment
        $extras = [];
        if ($request->has('section7_misconduct')) {
            $extras['section7_misconduct'] = [
                'score'   => (float) $request->input('section7_misconduct.score', 0),
                'comment' => (string) $request->input('section7_misconduct.comment', ''),
            ];
        }
        foreach (['overall_contribution_score', 'key_strengths_score', 'areas_for_improvement_score', 'total_score'] as $field) {
            if ($request->has($field)) {
                $extras[$field] = $request->input($field) === '' ? null : $request->input($field);
            }
        }
        if ($request->has('total_score_comment')) {
            $extras['total_score_comment'] = $request->input('total_score_comment');
        }
        $this->updateIfColumns($appraisal, $extras);

        return back()->with('success', 'Grades saved.');
    }

    /** Supervisor: forward to Staff Performance */
    public function supervisorForward(Request $request, Appraisal $appraisal)
    {
        $this->authorizeSupervisor($appraisal);

        // Only notify the first time it is forwarded, not on repeat clicks
        $firstForward = $appraisal->status !== 'with_staff_performance';

        $this->supervisorSave($request, $appraisal);
        $appraisal->update(['status'=>'with_staff_performance','supervisor_confirmed'=>true,'forwarded_at'=>now()]);

        if ($firstForward) {
            $appraisal->loadMissing(['staff', 'cycle']);
            $staffName = $appraisal->staff->name ?? 'A staff member';
            $cycleName = $appraisal->cycle->name ?? 'the current cycle';

            // KingsChat: tell the staff their supervisor has graded them
            $this->kcNotify(
                $appraisal->staff_id,
                "iPerform: Your supervisor has graded your {$this->appraisalName($cycleName)} and sent it to Staff Performance for final review.\n"
                . route('staff.appraisal.view', $appraisal)
            );

            // KingsChat: tell every Staff Performance user it is ready for their review
            foreach (User::where('role', 'staff_performance')->pluck('id') as $hrId) {
                $this->kcNotify(
                    $hrId,
                    "iPerform: {$staffName}'s {$this->appraisalName($cycleName)} has been graded by the supervisor and is ready for Staff Performance review.\n"
                    . route('hr.appraisal.show', $appraisal)
                );
            }
        }

        return redirect()->route('supervisor.dashboard')->with('success', 'Appraisal forwarded to Staff Performance!');
    }

    /** HR (Staff Performance): show appraisal (any cycle, any time) */
    public function hrShow(Appraisal $appraisal)
    {
        abort_unless(Auth::user()->isStaffPerformance(), 403);
        $appraisal->load(['kras','tasks','innovations','competencies','staff','supervisor','cycle']);
        return view('appraisal.hr', compact('appraisal'));
    }

    /** HR (Staff Performance): list all appraisals across every cycle, past and present */
    public function hrHistory(Request $request)
    {
        abort_unless(Auth::user()->isStaffPerformance(), 403);

        $query = Appraisal::with(['staff','supervisor','cycle']);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('staff', fn($s) => $s->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('supervisor', fn($s) => $s->where('name', 'like', "%{$search}%"));
            });
        }

        if ($department = $request->input('department')) {
            $query->whereHas('staff', fn($s) => $s->where('department', $department));
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($from = $request->input('from')) {
            $query->whereHas('cycle', fn($c) => $c->whereDate('deadline', '>=', $from));
        }

        if ($to = $request->input('to')) {
            $query->whereHas('cycle', fn($c) => $c->whereDate('deadline', '<=', $to));
        }

        $appraisals = $query->orderByDesc('created_at')->paginate(12)->withQueryString();

        $departments = User::whereNotNull('department')
            ->distinct()
            ->orderBy('department')
            ->pluck('department');

        return view('appraisal.hr-history', compact('appraisals', 'departments'));
    }

    /**
     * HR (Staff Performance): save the Section 7 scores/comments entered on the review form.
     * Policies are stored in section7_items keyed by slug (same shape the supervisor form uses);
     * misconduct and the total comment go in their own columns when those columns exist.
     */
    private function saveSection7(Request $request, Appraisal $appraisal): void
    {
        if (!$request->has('section7') && !$request->has('section7_misconduct') && !$request->has('total_score_comment') && !$request->has('queries_count')) {
            return;
        }

        $request->validate([
            'section7'                      => 'nullable|array',
            'section7.*.score'              => 'nullable|numeric|min:0|max:10',
            'section7.*.comment'            => 'nullable|string|max:1000',
            'section7_misconduct.score'     => 'nullable|numeric|min:0|max:10',
            'section7_misconduct.comment'   => 'nullable|string|max:1000',
            'total_score_comment'           => 'nullable|string|max:1000',
            'queries_count'                 => 'nullable|integer|min:0|max:50',
        ]);

        $keys  = ['attendance', 'chapel', 'punctuality', 'reports', 'participation'];
        // Keep only slug-keyed entries (drops the numeric default rows the model returns when nothing is saved yet)
        $saved = is_array($appraisal->section7_items) ? array_intersect_key($appraisal->section7_items, array_flip($keys)) : [];

        foreach ($keys as $key) {
            if (!$request->has("section7.$key")) {
                continue;
            }
            $score = $request->input("section7.$key.score");
            $saved[$key] = [
                'score'   => ($score === null || $score === '') ? null : (float) $score,
                'comment' => (string) $request->input("section7.$key.comment", ''),
            ];
        }

        $appraisal->section7_items = $saved;
        $appraisal->save();

        $extras = [];
        if ($request->has('section7_misconduct') || $request->has('queries_count')) {
            // Start from what is stored so the query count is never lost when only the score/comment is saved
            $misc = is_array($appraisal->section7_misconduct) ? $appraisal->section7_misconduct : [];
            if ($request->has('section7_misconduct')) {
                $score = $request->input('section7_misconduct.score');
                $misc['score']   = ($score === null || $score === '') ? 0 : (float) $score;
                $misc['comment'] = (string) $request->input('section7_misconduct.comment', '');
            }
            if ($request->has('queries_count')) {
                $misc['queries'] = max(0, (int) $request->input('queries_count', 0));
            }
            $extras['section7_misconduct'] = $misc + ['score' => 0, 'comment' => ''];
        }
        if ($request->has('total_score_comment')) {
            $extras['total_score_comment'] = $request->input('total_score_comment');
        }
        $this->updateIfColumns($appraisal, $extras);
    }

    /** Update only the columns that exist in the database, so a not-yet-run migration never breaks a save. */
    private function updateIfColumns(Appraisal $appraisal, array $data): void
    {
        $data = array_filter($data, fn ($v, $col) => Schema::hasColumn('appraisals', $col), ARRAY_FILTER_USE_BOTH);
        if ($data) {
            $appraisal->update($data);
        }
    }

    /** HR (Staff Performance): auto-calculate totals (saves any Section 7 scores sent with the request first) */
    public function hrAutoCalculate(Request $request, Appraisal $appraisal)
    {
        abort_unless(Auth::user()->isStaffPerformance(), 403);
        $this->saveSection7($request, $appraisal);
        $appraisal->load(['kras','tasks','innovations']);
        $appraisal->autoCalculate();
        return response()->json([
            's1' => $appraisal->staff_performance_s1_weighted,
            's2' => $appraisal->staff_performance_s2_weighted,
            's3' => $appraisal->staff_performance_s3_weighted,
            's4' => $appraisal->staff_performance_s4_weighted,
            'overall' => $appraisal->staff_performance_overall,
            'grade' => $appraisal->staff_performance_grade,
            'queries' => $appraisal->queryCount(),
            'deduction' => $appraisal->queryDeduction(),
        ]);
    }

    /** HR (Staff Performance): save and approve */
    public function hrApprove(Request $request, Appraisal $appraisal)
    {
        abort_unless(Auth::user()->isStaffPerformance(), 403);

        // Only notify the first time it is approved, not when HR re-saves an approved appraisal
        $firstApproval = $appraisal->status !== 'approved';

        $this->saveSection7($request, $appraisal);
        $appraisal->update([
            'staff_performance_s1_weighted' => $request->input('staff_performance_s1_weighted'),
            'staff_performance_s2_weighted' => $request->input('staff_performance_s2_weighted'),
            'staff_performance_s3_weighted' => $request->input('staff_performance_s3_weighted'),
            'staff_performance_s4_weighted' => $request->input('staff_performance_s4_weighted'),
            'staff_performance_overall'     => $request->input('staff_performance_overall'),
            'staff_performance_grade'       => $request->input('staff_performance_grade'),
            'staff_performance_comments'    => $request->input('staff_performance_comments'),
            'status' => 'approved',
            'approved_at' => now(),
        ]);

        if ($firstApproval) {
            $appraisal->loadMissing(['staff', 'cycle']);
            $staffName = $appraisal->staff->name ?? 'your staff member';
            $cycleName = $appraisal->cycle->name ?? 'the current cycle';

            // KingsChat: tell the staff their appraisal has been graded by Staff Performance
            $this->kcNotify(
                $appraisal->staff_id,
                "iPerform: Staff Performance has graded your {$this->appraisalName($cycleName)}.\n"
                . route('staff.appraisal.view', $appraisal)
            );

            // KingsChat: tell the supervisor too
            $this->kcNotify(
                $appraisal->supervisor_id,
                "iPerform: Staff Performance has graded {$staffName}'s {$this->appraisalName($cycleName)}.\n"
                . route('supervisor.appraisal.show', $appraisal)
            );
        }

        return redirect()->route('hr.dashboard')->with('success', 'Appraisal approved!');
    }

    /** AI: generate Staff Performance comment */
    public function aiComment(Request $request, Appraisal $appraisal)
    {
        abort_unless(Auth::user()->isStaffPerformance(), 403);
        $staff = $appraisal->staff;
        $prompt = "You are a staff performance manager at a church organisation. Write a concise, professional 2-3 sentence staff performance comment for {$staff->name} ({$staff->designation}, {$staff->department}) for the {$appraisal->cycle->name} appraisal. Overall score: {$appraisal->staff_performance_overall}/100 (Grade: {$appraisal->staff_performance_grade}). Key strengths: {$appraisal->key_strengths}. Areas for improvement: {$appraisal->areas_for_improvement}. Write in third person, professional and encouraging tone.";

        $response = Http::withHeaders(['x-api-key' => config('services.anthropic.key'), 'anthropic-version' => '2023-06-01', 'Content-Type' => 'application/json'])
            ->post('https://api.anthropic.com/v1/messages', [
                'model' => 'claude-sonnet-4-6',
                'max_tokens' => 500,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]);

        return response()->json(['comment' => $response->json('content.0.text', '')]);
    }

    /** PDF export */
    public function exportPdf(Appraisal $appraisal)
    {
        $user = Auth::user();
        abort_unless(
            $user->isStaffPerformance() || $appraisal->supervisor_id === $user->id || $appraisal->staff_id === $user->id,
            403
        );
        $appraisal->load(['kras','tasks','innovations','competencies','staff','supervisor','cycle']);
        $pdf = app('dompdf.wrapper');
        $pdf->loadView('appraisal.pdf', compact('appraisal'));
        $pdf->setPaper('a4', 'portrait');
        $filename = 'iPerform_' . str_replace(' ', '_', $appraisal->staff->name) . '_' . str_replace(' ', '_', $appraisal->cycle->name) . '.pdf';
        return $pdf->download($filename);
    }

    /**
     * Can the staff member still edit this appraisal?
     * Requires BOTH:
     *  - status: 'drafting', or 'submitted' before the supervisor has started grading
     *  - the cycle's deadline (end of that day) has not passed (supervisors are exempt from this)
     */
    private function isEditableByStaff(Appraisal $appraisal): bool
    {
        $statusOk = $appraisal->status === 'drafting'
            || ($appraisal->status === 'submitted' && is_null($appraisal->grading_started_at));

        return $statusOk && $appraisal->cycle && $appraisal->cycle->isOpenFor(Auth::user());
    }

    private function authorizeStaff(Appraisal $appraisal)
    {
        // Only gates staff writes (save/submit). Viewing a past or locked appraisal
        // is always allowed via staffShowAny() regardless of cycle, status or deadline.
        abort_unless($appraisal->staff_id === Auth::id() && $this->isEditableByStaff($appraisal), 403);
    }

    private function authorizeSupervisor(Appraisal $appraisal)
    {
        abort_unless(Auth::user()->isSupervisor() && $appraisal->supervisor_id === Auth::id(), 403);
    }

    /** Staff: self-score core competencies (Section 4) only — safe, never touches KRAs/Tasks/Innovations */
public function staffSaveCompetencies(Request $request, Appraisal $appraisal)
{
    $this->authorizeStaff($appraisal);

    $request->validate([
        'competencies'   => 'required|array',
        'competencies.*' => 'nullable|integer|min:0|max:10',
    ]);

    foreach ($request->input('competencies', []) as $id => $score) {
        AppraisalCompetency::where('id', $id)
            ->where('appraisal_id', $appraisal->id)
            ->update(['staff_score' => $score]);
    }

    return back()->with('success', 'Competency scores saved.');
}

/** Seed the 5 standard competencies if they're missing (covers appraisals created before this feature existed) */
private function ensureCompetencies(Appraisal $appraisal): void
{
    if ($appraisal->competencies()->exists()) {
        return;
    }

    $comps = ['Communication Skills','Teamwork and Collaboration','Problem Solving Ability','Initiative and Proactiveness','Professional Conduct and Work Ethics'];
    foreach ($comps as $i => $c) {
        AppraisalCompetency::create([
            'appraisal_id' => $appraisal->id,
            'sn'           => $i + 1,
            'competency'   => $c,
        ]);
    }
    $appraisal->load('competencies');
}
}
