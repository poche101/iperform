<?php

namespace App\Http\Controllers;

use App\Models\Appraisal;
use App\Models\AppraisalKra;
use App\Models\AppraisalTask;
use App\Models\AppraisalInnovation;
use App\Models\AppraisalCycle;
use App\Models\TaskLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class TaskLogController extends Controller
{
    private const IDEAS_CATEGORY = 'Ideas, Innovation & Outstanding Contribution';

    private const LOG_TYPES = ['daily', 'weekly'];

    /**
     * Supervisor/HR pages: pick which cycle to look at.
     * Defaults to the active cycle, or the most recent one if none is active.
     * ?cycle=ID lets them open any past month, so switching the active cycle never hides old task logs.
     */
    private function resolveCycle(Request $request): array
    {
        $cycles   = AppraisalCycle::orderByDesc('start_date')->orderByDesc('id')->get();
        $selected = $request->filled('cycle') ? $cycles->firstWhere('id', (int) $request->input('cycle')) : null;
        $cycle    = $selected ?? $cycles->firstWhere('is_active', true) ?? $cycles->first();

        return [$cycle, $cycles];
    }

    /** Has this task's cycle passed its deadline for the current user? Supervisors are never locked by the deadline. */
    private function staffCycleClosed(TaskLog $taskLog): bool
    {
        $cycle = AppraisalCycle::find($taskLog->cycle_id);
        return $cycle && !$cycle->isOpenFor(Auth::user());
    }

    /** Reads ?type=daily|weekly from the request; anything else means "show all". */
    private function resolveLogType(Request $request): ?string
    {
        $type = $request->query('type');
        return in_array($type, self::LOG_TYPES, true) ? $type : null;
    }

    /**
     * Validation rules shared by store and update.
     * Daily  -> `date` is the day the work was done.
     * Weekly -> `week_start` (From) and `week_end` (To) define the period; `date` is not sent.
     */
    private function taskRules(): array
    {
        return [
            'log_type'              => ['required', Rule::in(self::LOG_TYPES)],
            'title'                 => 'required|string|max:255',
            'target'                => 'nullable|string',
            'date'                  => ['required_if:log_type,daily', 'nullable', 'date'],
            'week_start'            => ['required_if:log_type,weekly', 'nullable', 'date'],
            'week_end'              => ['required_if:log_type,weekly', 'nullable', 'date', 'after_or_equal:week_start'],
            'details'               => 'nullable|string',
            'challenge_identified'  => 'nullable|string',
            'challenge_impact'      => 'nullable|string',
            'category'              => ['required', Rule::in([
                'KRA',
                'Routine',
                self::IDEAS_CATEGORY,
            ])],
            'self_score'            => 'nullable|integer|min:0|max:10',
            'completion_percentage' => 'nullable|integer|min:0|max:100',
        ];
    }

    private function taskMessages(): array
    {
        return [
            'date.required_if'              => 'Please pick the date for this daily task.',
            'week_start.required_if'        => 'Please pick the "From" date for this weekly task.',
            'week_end.required_if'          => 'Please pick the "To" date for this weekly task.',
            'week_end.after_or_equal'       => 'The "To" date cannot be earlier than the "From" date.',
        ];
    }

    /**
     * Works out the period columns for a log entry.
     * Weekly: the staff member picks From and To. `date` is stored as the From date so
     * ordering and existing views keep working; week_start / week_end hold the full range.
     */
    private function periodData(Request $request): array
    {
        if ($request->log_type === 'weekly') {
            $start = Carbon::parse($request->week_start);
            $end   = Carbon::parse($request->week_end);

            return [
                'log_type'   => 'weekly',
                'date'       => $start->toDateString(),
                'week_start' => $start->toDateString(),
                'week_end'   => $end->toDateString(),
            ];
        }

        return [
            'log_type'   => 'daily',
            'date'       => Carbon::parse($request->date)->toDateString(),
            'week_start' => null,
            'week_end'   => null,
        ];
    }

    // -------------------------------------------------------
    // STAFF: view own task log page
    // ?type=daily|weekly filters the list; no type shows both.
    // -------------------------------------------------------
    public function staffIndex(Request $request)
    {
        $user  = Auth::user();
        // Supervisors can switch to an earlier month they have not submitted yet (?cycle=ID)
        $cycleOptions = AppraisalCycle::availableFor($user);
        $cycle = AppraisalCycle::resolveFor($user, $request->query('cycle'));
        $type  = $this->resolveLogType($request);

        $allTasks = $cycle
            ? TaskLog::where('staff_id', $user->id)
                ->where('cycle_id', $cycle->id)
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get()
            : collect();

        $typeCounts = [
            'all'    => $allTasks->count(),
            'daily'  => $allTasks->where('log_type', 'daily')->count(),
            'weekly' => $allTasks->where('log_type', 'weekly')->count(),
        ];

        $tasks = $type ? $allTasks->where('log_type', $type)->values() : $allTasks;

        $supervisors = $user->allSupervisors();

        // Titles (and their targets) this person has used before, per category, newest first,
        // so the Title box can suggest them instead of retyping the same KRA every time.
        $savedTitles = TaskLog::where('staff_id', $user->id)
            ->whereNotNull('title')->where('title', '!=', '')
            ->orderByDesc('id')
            ->get(['title', 'target', 'category'])
            ->groupBy(fn ($t) => $t->category === 'KRA' ? 'KRA' : ($t->category === self::IDEAS_CATEGORY ? self::IDEAS_CATEGORY : 'Routine'))
            ->map(fn ($rows) => $rows->unique(fn ($r) => mb_strtolower(trim($r->title)))->take(100)
                ->map(fn ($r) => ['title' => trim($r->title), 'target' => (string) $r->target])->values());

        return view('staff.tasks', compact('user', 'cycle', 'cycleOptions', 'tasks', 'type', 'typeCounts', 'supervisors', 'savedTitles'));
    }

    // -------------------------------------------------------
    // STAFF: log a new task (daily or weekly)
    // -------------------------------------------------------
    public function staffStore(Request $request)
    {
        $request->validate($this->taskRules(), $this->taskMessages());

        // Which supervisor receives this task? Staff with several supervisors must choose one.
        $mySupervisors = Auth::user()->allSupervisors();
        $request->validate([
            'supervisor_id' => [$mySupervisors->count() > 1 ? 'required' : 'nullable', Rule::in($mySupervisors->pluck('id')->all())],
        ], [
            'supervisor_id.required' => 'Please choose the supervisor this task is for.',
            'supervisor_id.in'       => 'That supervisor is not assigned to you.',
        ]);
        $chosenSupervisorId = $request->filled('supervisor_id')
            ? (int) $request->supervisor_id
            : ($mySupervisors->first()?->id);

        $cycle = AppraisalCycle::resolveFor(Auth::user(), $request->input('cycle_id'));
        abort_unless($cycle, 404, 'No active appraisal cycle.');

        if (!$cycle->isOpenFor(Auth::user())) {
            return back()->with('error', "The deadline for {$cycle->name} has passed, so task logging is closed. Contact HR for an extension.");
        }

        // Get current appraisal for this staff + cycle
        // One appraisal per supervisor: the task goes into the appraisal of the supervisor chosen
        abort_unless($chosenSupervisorId, 422, 'You have no supervisor assigned yet. Contact HR.');
        $appraisal = Appraisal::forSupervisor(Auth::id(), $cycle->id, $chosenSupervisorId);

        if (in_array($appraisal->status, ['with_staff_performance', 'approved'], true)) {
            return back()->withInput()->with('error', 'Your appraisal for this supervisor has already gone to Staff Performance, so no more tasks can be added to it.');
        }

        $taskLog = TaskLog::create($this->periodData($request) + [
            'staff_id'              => Auth::id(),
            'supervisor_id'         => $chosenSupervisorId,
            'cycle_id'              => $cycle->id,
            'appraisal_id'          => $appraisal->id,
            'title'                 => $request->title,
            'target'                => $request->target,
            'details'               => $request->details,
            'challenge_identified'  => $request->challenge_identified,
            'challenge_impact'      => $request->challenge_impact,
            'category'              => $request->category,
            'self_score'            => $request->self_score ?? 0,
            'completion_percentage' => $request->completion_percentage ?? 0,
            'status'                => 'awaiting',
        ]);

        // Automatically sync to the correct appraisal section
        $this->syncToAppraisal($taskLog, $appraisal);

        // Notify the supervisor the staff chose
        if ($supervisor = ($chosenSupervisorId ? User::find($chosenSupervisorId) : null)) {
            $supervisor->notify(new \App\Notifications\TaskSubmitted($taskLog));
        }

        $label = $taskLog->log_type === 'weekly' ? 'Weekly' : 'Daily';

        return back()->with('success', "{$label} task logged successfully and synced to your Appraisal!");
    }

    // -------------------------------------------------------
    // STAFF: edit an own task that hasn't been graded yet
    // -------------------------------------------------------
    public function staffUpdate(Request $request, TaskLog $taskLog)
    {
        abort_unless($taskLog->staff_id === Auth::id(), 403);
        // A graded task is locked, unless the appraisal was sent back to the staff for correction
        $sentBack = $taskLog->appraisal && $taskLog->appraisal->returned_at && $taskLog->appraisal->status === 'drafting';
        abort_if($taskLog->status === 'graded' && !$sentBack, 403, 'Cannot edit a task your supervisor has already graded.');

        if ($this->staffCycleClosed($taskLog)) {
            return back()->with('error', 'The deadline for this cycle has passed, so this task can no longer be changed.');
        }

        $request->validate($this->taskRules(), $this->taskMessages());

        $taskLog->update($this->periodData($request) + [
            'title'                 => $request->title,
            'target'                => $request->target,
            'details'               => $request->details,
            'challenge_identified'  => $request->challenge_identified,
            'challenge_impact'      => $request->challenge_impact,
            'category'              => $request->category,
            'self_score'            => $request->self_score ?? 0,
            'completion_percentage' => $request->completion_percentage ?? 0,
        ]);

        // Moving the task to another of the staff's supervisors moves it to that supervisor's appraisal
        $newSupervisorId = $taskLog->routedSupervisorId();
        if ($request->filled('supervisor_id') && Auth::user()->allSupervisors()->contains('id', (int) $request->supervisor_id)) {
            $newSupervisorId = (int) $request->supervisor_id;
        }

        // A task corrected after the appraisal was sent back needs to be graded again
        if ($taskLog->status === 'graded') {
            $taskLog->update(['status' => 'awaiting']);
        }

        // Keep the linked appraisal entry (KRA/Task/Innovation) in sync with the edit.
        // Older tasks may have no appraisal link yet: find or create it for this staff + cycle.
        $oldAppraisal = $taskLog->appraisal_id ? Appraisal::find($taskLog->appraisal_id) : null;
        $appraisal    = $oldAppraisal;

        if ($newSupervisorId && (!$oldAppraisal || (int) $oldAppraisal->supervisor_id !== $newSupervisorId)) {
            $target = Appraisal::forSupervisor($taskLog->staff_id, $taskLog->cycle_id, $newSupervisorId);

            if ($oldAppraisal && !in_array($oldAppraisal->status, ['drafting'], true)) {
                return back()->with('error', 'This task is already part of an appraisal that was submitted, so it cannot be moved to another supervisor.');
            }
            if (in_array($target->status, ['with_staff_performance', 'approved'], true)) {
                return back()->with('error', 'The appraisal for that supervisor has already gone to Staff Performance.');
            }

            // Take the task out of the old appraisal
            if ($oldAppraisal) {
                foreach ([AppraisalKra::class, AppraisalTask::class, AppraisalInnovation::class] as $rowModel) {
                    $rowModel::where('appraisal_id', $oldAppraisal->id)->where('task_log_id', $taskLog->id)->delete();
                }
            }
            $appraisal = $target;
        }

        if (!$appraisal) {
            return back()->with('error', 'You have no supervisor assigned yet. Contact HR.');
        }

        $taskLog->update(['supervisor_id' => $newSupervisorId, 'appraisal_id' => $appraisal->id]);
        $this->syncToAppraisal($taskLog, $appraisal);

        return back()->with('success', 'Task updated successfully.');
    }

    private function syncToAppraisal(TaskLog $taskLog, Appraisal $appraisal)
    {
        $model = match($taskLog->category) {
            'KRA'                                          => AppraisalKra::class,
            'Ideas, Innovation & Outstanding Contribution' => AppraisalInnovation::class,
            default                                        => AppraisalTask::class,   // Routine
        };

        // If the category was changed, the old row lives in a different table: remove it so the
        // appraisal never keeps a stale copy of the same task.
        foreach ([AppraisalKra::class, AppraisalTask::class, AppraisalInnovation::class] as $other) {
            if ($other !== $model) {
                $other::where('appraisal_id', $appraisal->id)->where('task_log_id', $taskLog->id)->delete();
            }
        }

        $existing = $model::where('appraisal_id', $appraisal->id)
                          ->where('task_log_id', $taskLog->id)
                          ->first();

        if ($existing) {
            $fields = [
                'completion_percentage' => $taskLog->completion_percentage,
                'staff_score'           => $taskLog->self_score,
            ];

            if ($model === AppraisalKra::class) {
                // appraisal_kras.target cannot be NULL, so an empty Target is stored as an empty string
                $fields += ['kra' => $taskLog->title, 'target' => $taskLog->target ?? '', 'achievement' => $taskLog->details];
            } elseif ($model === AppraisalInnovation::class) {
                $fields += ['idea' => $taskLog->title, 'impact' => $taskLog->details];
            } else {
                $fields += ['task' => $taskLog->title, 'performance' => $taskLog->details];
            }

            $existing->update($fields);
        } else {
            $sn = $model::where('appraisal_id', $appraisal->id)->max('sn') ?? 0;

            $data = [
                'appraisal_id'          => $appraisal->id,
                'task_log_id'           => $taskLog->id,
                'sn'                    => $sn + 1,
                'completion_percentage' => $taskLog->completion_percentage,
                'staff_score'           => $taskLog->self_score,
            ];

            if ($model === AppraisalKra::class) {
                $data['kra']         = $taskLog->title;
                $data['target']      = $taskLog->target ?? '';   // column is NOT NULL
                $data['achievement'] = $taskLog->details;
            } elseif ($model === AppraisalInnovation::class) {
                $data['idea']   = $taskLog->title;
                $data['impact'] = $taskLog->details;
            } else {
                $data['task']        = $taskLog->title;
                $data['performance'] = $taskLog->details;
            }

            $model::create($data);
        }
    }

    // -------------------------------------------------------
    // STAFF: delete own draft task
    // -------------------------------------------------------
    public function staffDestroy(TaskLog $taskLog)
    {
        abort_unless($taskLog->staff_id === Auth::id(), 403);
        abort_if($taskLog->status === 'graded', 403, 'Cannot delete a graded task.');

        if ($this->staffCycleClosed($taskLog)) {
            return back()->with('error', 'The deadline for this cycle has passed, so this task can no longer be deleted.');
        }

        // The appraisal rows only get their link nulled when a task is deleted, so remove them explicitly
        foreach ([AppraisalKra::class, AppraisalTask::class, AppraisalInnovation::class] as $rowModel) {
            $rowModel::where('task_log_id', $taskLog->id)->delete();
        }

        $taskLog->delete();
        return back()->with('success', 'Task deleted.');
    }

    // -------------------------------------------------------
    // SUPERVISOR: Tasks page = list of every staff member under this supervisor.
    // Clicking a staff member opens their appraisal for the selected cycle.
    // -------------------------------------------------------
    public function supervisorIndex(Request $request)
    {
        $user = Auth::user();
        [$cycle, $cycles] = $this->resolveCycle($request);

        $team     = User::supervisedBy($user->id)->orderBy('name')->get();
        $staffIds = $team->pluck('id');

        // Per-staff task counts for the selected cycle (total / awaiting / graded, plus daily / weekly)
        $statsByStaff = $cycle
            ? TaskLog::visibleTo($user)
                ->whereIn('staff_id', $staffIds)
                ->where('cycle_id', $cycle->id)
                ->selectRaw("staff_id,
                    count(*) as total,
                    sum(case when status = 'awaiting' then 1 else 0 end) as awaiting,
                    sum(case when status = 'graded' then 1 else 0 end) as graded,
                    sum(case when log_type = 'daily' then 1 else 0 end) as daily,
                    sum(case when log_type = 'weekly' then 1 else 0 end) as weekly")
                ->groupBy('staff_id')
                ->get()
                ->keyBy('staff_id')
            : collect();

        // Each staff member's appraisal for the selected cycle (if one exists yet)
        $appraisalsByStaff = $cycle
            ? Appraisal::whereIn('staff_id', $staffIds)
                ->where('cycle_id', $cycle->id)
                ->where('supervisor_id', $user->id)
                ->get()
                ->keyBy('staff_id')
            : collect();

        // Ungraded task counts per cycle, so the selector can flag months that still need grading
        $pendingByCycle = TaskLog::visibleTo($user)
            ->whereIn('staff_id', $staffIds)
            ->where('status', 'awaiting')
            ->selectRaw('cycle_id, count(*) as total')
            ->groupBy('cycle_id')
            ->pluck('total', 'cycle_id');

        return view('supervisor.tasks', compact(
            'user', 'cycle', 'cycles', 'team', 'statsByStaff', 'appraisalsByStaff', 'pendingByCycle'
        ));
    }

    // -------------------------------------------------------
    // SUPERVISOR: one staff member's log. Shows KRA / Routine / Ideas cards;
    // ?category=kra|routine|ideas lists the tasks under that category.
    // ?type=daily|weekly narrows everything to one kind of log.
    // -------------------------------------------------------
    public function supervisorStaff(Request $request, User $staff)
    {
        $user = Auth::user();
        abort_unless($user->isSupervisor(), 403);
        abort_unless($staff->hasSupervisor($user->id), 403);

        [$cycle, $cycles] = $this->resolveCycle($request);
        $type = $this->resolveLogType($request);

        $allTasks = $cycle
            ? TaskLog::visibleTo($user)
                ->where('staff_id', $staff->id)
                ->where('cycle_id', $cycle->id)
                ->get()
            : collect();

        $typeCounts = [
            'all'    => $allTasks->count(),
            'daily'  => $allTasks->where('log_type', 'daily')->count(),
            'weekly' => $allTasks->where('log_type', 'weekly')->count(),
        ];

        $tasks = $type ? $allTasks->where('log_type', $type)->values() : $allTasks;

        // Routine is the fallback bucket (same as syncToAppraisal), so an unexpected category never disappears
        $buckets = [
            'kra'     => $tasks->where('category', 'KRA')->values(),
            'routine' => $tasks->whereNotIn('category', ['KRA', self::IDEAS_CATEGORY])->values(),
            'ideas'   => $tasks->where('category', self::IDEAS_CATEGORY)->values(),
        ];

        $meta = [
            'kra'     => ['label' => 'KRA',                            'icon' => 'ti-target',  'hint' => 'Key result area tasks'],
            'routine' => ['label' => 'Routine',                        'icon' => 'ti-repeat',  'hint' => 'Day-to-day tasks'],
            'ideas'   => ['label' => 'Ideas & Outstanding Innovation', 'icon' => 'ti-bulb',    'hint' => 'Ideas, innovation and outstanding contribution'],
        ];

        $sections = [];
        foreach ($buckets as $key => $items) {
            $sections[$key] = $meta[$key] + [
                'total'    => $items->count(),
                'awaiting' => $items->where('status', 'awaiting')->count(),
                'graded'   => $items->where('status', 'graded')->count(),
            ];
        }

        $activeKey = $request->query('category');
        if (!array_key_exists((string) $activeKey, $sections)) {
            $activeKey = null;
        }

        // Awaiting first, then newest
        $activeTasks = $activeKey
            ? $buckets[$activeKey]->sortBy([['status', 'asc'], ['date', 'desc'], ['id', 'desc']])->values()
            : collect();

        $pendingByCycle = TaskLog::visibleTo($user)
            ->where('staff_id', $staff->id)
            ->where('status', 'awaiting')
            ->selectRaw('cycle_id, count(*) as total')
            ->groupBy('cycle_id')
            ->pluck('total', 'cycle_id');

        return view('supervisor.tasks_staff', compact(
            'user', 'staff', 'cycle', 'cycles', 'sections', 'activeKey', 'activeTasks',
            'pendingByCycle', 'type', 'typeCounts'
        ));
    }

    // -------------------------------------------------------
    // SUPERVISOR: submit feedback on a task (any cycle, any time)
    // -------------------------------------------------------
    public function supervisorGrade(Request $request, TaskLog $taskLog)
    {
        $user = Auth::user();
        abort_unless($user->isSupervisor(), 403);

        // Only the supervisor this task was sent to (or the main one, for unrouted tasks) may grade it
        abort_unless($taskLog->routedSupervisorId() === $user->id, 403);

        $request->validate([
            'supervisor_score'   => 'required|integer|min:0|max:10',
            'supervisor_comment' => 'nullable|string|max:1000',
        ]);

        // Grades can be corrected any time until the appraisal is forwarded to Staff Performance
        if (in_array($taskLog->appraisal?->status, ['with_staff_performance', 'approved'], true)) {
            return back()->with('error', 'This appraisal has already been forwarded to Staff Performance, so the feedback can no longer be changed.');
        }

        // Only tell the staff again when the score or comment actually changed
        $changed = $taskLog->status !== 'graded'
            || (int) $taskLog->supervisor_score !== (int) $request->supervisor_score
            || trim((string) $taskLog->supervisor_comment) !== trim((string) $request->supervisor_comment);

        // Update TaskLog
        $taskLog->update([
            'supervisor_score'   => $request->supervisor_score,
            'supervisor_comment' => $request->supervisor_comment,
            'reviewed_by'        => $user->id,
            'reviewed_at'        => now(),
            'status'             => 'graded',
        ]);

        // Sync score to Appraisal section
        $this->syncGradeToAppraisal($taskLog);

        // Push the staff member; a push failure must never block grading
        if ($changed) try {
            $taskLog->load(['reviewer', 'staff']);
            $taskLog->staff?->notify(new \App\Notifications\TaskGraded($taskLog));
        } catch (\Throwable $e) {
            report($e);
        }

        return back()->with('success', $changed ? 'Feedback saved and synced to Appraisal!' : 'No changes to save.');
    }

    /**
     * Sync supervisor score from TaskLog to the linked Appraisal entry
     */
    private function syncGradeToAppraisal(TaskLog $taskLog)
    {
        if (!$taskLog->appraisal_id) {
            return;
        }

        $model = match($taskLog->category) {
            'KRA'                                          => AppraisalKra::class,
            'Ideas, Innovation & Outstanding Contribution' => AppraisalInnovation::class,
            default                                        => AppraisalTask::class,
        };

        $entry = $model::where('appraisal_id', $taskLog->appraisal_id)
                       ->where('task_log_id', $taskLog->id)
                       ->first();

        if ($entry) {
            $entry->update([
                'supervisor_score' => $taskLog->supervisor_score,
            ]);
        }
    }

    // -------------------------------------------------------
    // HR: view task logs across all staff for any cycle (defaults to the active one)
    // -------------------------------------------------------
    public function hrIndex(Request $request)
    {
        abort_unless(Auth::user()->isHR(), 403);
        [$cycle, $cycles] = $this->resolveCycle($request);

        $tasks = $cycle
            ? TaskLog::where('cycle_id', $cycle->id)->get()->groupBy('staff_id')
            : collect();

        // Everyone who logs tasks, with their supervisor, so supervisors with zero logs still appear
        $allStaff = User::with('supervisor')
            ->where(function ($q) {
                $q->where('role', 'staff')
                  ->orWhere(fn ($q) => $q->where('role', 'supervisor')->where('is_staff', true));
            })
            ->orderBy('name')
            ->get();

        return view('staff_performance.tasks', compact('cycle', 'cycles', 'tasks', 'allStaff'));
    }

    // -------------------------------------------------------
    // HR: one supervisor's staff. Each staff card opens that person's full
    // appraisal (hr.appraisal.show) for the selected cycle.
    // The month bar lets HR jump to any previous cycle; $pendingByCycle
    // flags the months that still have logs awaiting review.
    // The bell in the header lists $submittedAppraisals (every submitted appraisal).
    // -------------------------------------------------------
    public function hrSupervisor(Request $request, string $supervisor)
    {
        abort_unless(Auth::user()->isHR(), 403);
        [$cycle, $cycles] = $this->resolveCycle($request);

        $supervisorUser = $supervisor === 'none' ? null : User::findOrFail((int) $supervisor);

        $team = User::query()
            ->when(
                $supervisorUser,
                fn ($q) => $q->supervisedBy($supervisorUser->id),
                fn ($q) => $q->whereNull('supervisor_id')->where(function ($q) {
                    $q->where('role', 'staff')
                      ->orWhere(fn ($q) => $q->where('role', 'supervisor')->where('is_staff', true));
                })
            )
            ->orderBy('name')
            ->get();

        $staffIds = $team->pluck('id');

        $tasks = $cycle
            ? TaskLog::with('reviewer')
                ->when($supervisorUser, fn ($q) => $q->visibleTo($supervisorUser))
                ->whereIn('staff_id', $staffIds)
                ->where('cycle_id', $cycle->id)
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get()
                ->groupBy('staff_id')
            : collect();

        // Each staff member's appraisal for the selected cycle (if one exists yet),
        // so the view can link straight to hr.appraisal.show.
        $appraisalsByStaff = $cycle
            ? Appraisal::with(['kras', 'tasks', 'innovations', 'competencies'])
                ->whereIn('staff_id', $staffIds)
                ->where('cycle_id', $cycle->id)
                ->when($supervisorUser, fn ($q) => $q->where('supervisor_id', $supervisorUser->id))
                ->get()
                ->keyBy('staff_id')
            : collect();

        // Ungraded task counts per cycle for this supervisor's staff,
        // so the month bar can flag previous months that still need marking.
        $pendingByCycle = TaskLog::whereIn('staff_id', $staffIds)
            ->where('status', 'awaiting')
            ->selectRaw('cycle_id, count(*) as total')
            ->groupBy('cycle_id')
            ->pluck('total', 'cycle_id');

        // Notification bell: the most recent appraisals that staff have submitted,
        // across all supervisors and cycles.
        $submittedAppraisals = Appraisal::with(['staff', 'cycle'])
            ->whereNotNull('submitted_at')
            ->orderByDesc('submitted_at')
            ->limit(30)
            ->get();

        return view('staff_performance.tasks_supervisor', compact(
            'cycle', 'cycles', 'supervisorUser', 'team', 'tasks', 'appraisalsByStaff', 'pendingByCycle',
            'submittedAppraisals'
        ));
    }
}
