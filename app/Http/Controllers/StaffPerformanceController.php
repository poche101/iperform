<?php

namespace App\Http\Controllers;

use App\Models\Appraisal;
use App\Models\AppraisalCycle;
use App\Models\TaskLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class StaffPerformanceController extends Controller
{
    /**
     * Everyone who has their own tasks and appraisal:
     * regular staff, plus supervisors flagged as also doing staff work.
     */
    private function staffQuery()
    {
        return User::query()->where(function ($q) {
            $q->where('role', 'staff')
              ->orWhere(function ($q) {
                  $q->where('role', 'supervisor')->where('is_staff', true);
              });
        });
    }

    /**
     * Returns an error message if making $newId the supervisor of $user is invalid
     * (self-assignment, or a reporting loop), otherwise null.
     */
    private function supervisorChangeError(User $user, ?int $newId): ?string
    {
        if ($newId === null) {
            return null;
        }

        if ($newId === $user->id) {
            return 'A person cannot supervise themselves.';
        }

        // Walk up from the new supervisor; reaching $user means the chain would loop back
        $seen   = [];
        $cursor = User::find($newId);

        while ($cursor && !in_array($cursor->id, $seen, true)) {
            if ($cursor->id === $user->id) {
                return "That would create a loop: {$cursor->name} already reports up to {$user->name}.";
            }
            $seen[]  = $cursor->id;
            $cursor  = $cursor->supervisor_id ? User::find($cursor->supervisor_id) : null;
        }

        return null;
    }

    /**
     * When a person's MAIN supervisor changes, move this cycle's unfinished appraisal (and the tasks
     * in it) from the old main supervisor to the new one. Appraisals of other supervisors are left alone,
     * and nothing moves if an appraisal for the new supervisor already exists.
     */
    private function syncOpenAppraisalSupervisor(User $user, ?int $oldMainId): void
    {
        $newMainId = $user->supervisor_id;
        $cycle     = AppraisalCycle::where('is_active', true)->first();

        if (!$cycle || !$oldMainId || !$newMainId || $oldMainId === $newMainId) {
            return;
        }

        $exists = Appraisal::where('staff_id', $user->id)->where('cycle_id', $cycle->id)
            ->where('supervisor_id', $newMainId)->exists();
        if ($exists) {
            return;
        }

        $open = Appraisal::where('staff_id', $user->id)->where('cycle_id', $cycle->id)
            ->where('supervisor_id', $oldMainId)->whereIn('status', ['drafting', 'submitted'])->first();

        if ($open) {
            $open->update(['supervisor_id' => $newMainId]);
            TaskLog::where('appraisal_id', $open->id)->update(['supervisor_id' => $newMainId]);
        }
    }

    public function dashboard(Request $request)
    {
        $cycle = AppraisalCycle::where('is_active', true)->first();

        // Full, unfiltered staff set — used ONLY for the stats cards so they
        // always reflect org-wide numbers, not just the current search/page.
        $allStaffFull = $this->staffQuery()->get();

        $appraisals = $cycle
            ? Appraisal::where('cycle_id', $cycle->id)->get()
                // several appraisals per staff (one per supervisor): show the most advanced one
                ->sortBy(fn ($a) => ['drafting' => 1, 'submitted' => 2, 'with_staff_performance' => 3, 'approved' => 4][$a->status] ?? 0)
                ->keyBy('staff_id')
            : collect();

        $stats = [
            'total'                  => $allStaffFull->count(),
            'approved'               => $appraisals->where('status', 'approved')->count(),
            'with_staff_performance' => $appraisals->where('status', 'with_staff_performance')->count(),
            'submitted'              => $appraisals->where('status', 'submitted')->count(),
            'drafting'               => $allStaffFull->count()
                                        - $appraisals->where('status', 'approved')->count()
                                        - $appraisals->where('status', 'with_staff_performance')->count()
                                        - $appraisals->where('status', 'submitted')->count(),
            'avg_score'              => $appraisals->whereNotNull('staff_performance_overall')->avg('staff_performance_overall'),
        ];

        // Paginated, searchable staff set — this is what the table displays.
        $search = $request->input('search');

        $allStaff = $this->staffQuery()
            ->with('supervisor')
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('department', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return view('staff_performance.dashboard', compact('cycle', 'allStaff', 'appraisals', 'stats'));
    }

    public function users(Request $request)
    {
        $search  = $request->input('search');
        $perPage = 10;

        $query = fn () => User::with('supervisor')
            ->when($search, function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('username', 'like', "%{$search}%")
                      ->orWhere('department', 'like', "%{$search}%");
                });
            })
            ->orderBy('name');

        // "Load more" requests (fetched by JS) return just the next rows as JSON
        if ($section = $request->input('section')) {
            abort_unless(in_array($section, ['supervisors', 'staff'], true), 404);

            $page = $section === 'supervisors'
                ? $query()->where('role', 'supervisor')->paginate($perPage, ['*'], 'sup_page')
                : $query()->where('role', '!=', 'supervisor')->paginate($perPage, ['*'], 'staff_page');

            $page->withQueryString();

            return response()->json([
                'html'      => view('staff_performance._user_rows', ['rows' => $page])->render(),
                'next'      => $page->nextPageUrl(),
                'remaining' => max(0, $page->total() - $page->currentPage() * $page->perPage()),
            ]);
        }

        $supervisorUsers = $query()->where('role', 'supervisor')
            ->paginate($perPage, ['*'], 'sup_page')->withQueryString();

        $staffUsers = $query()->where('role', '!=', 'supervisor')
            ->paginate($perPage, ['*'], 'staff_page')->withQueryString();

        // Full list for the Supervisor dropdowns in the add/edit modals
        $supervisors = User::where('role', 'supervisor')->orderBy('name')->get();

        return view('staff_performance.users', compact('supervisorUsers', 'staffUsers', 'supervisors'));
    }

    public function storeUser(Request $request)
    {
        $request->validate([
            'name'          => 'required|string|max:255',
            'username'      => 'required|string|unique:users',
            'password'      => 'required|string|min:6',
            'role'          => 'required|in:staff,supervisor,staff_performance',
            'department'    => 'nullable|string',
            'designation'   => 'nullable|string',
            'supervisor_id' => 'nullable|exists:users,id',
            'is_staff'      => 'nullable|boolean',
        ]);

        User::create([
            'name'          => $request->name,
            'username'      => $request->username,
            'password'      => Hash::make($request->password),
            'role'          => $request->role,
            'department'    => $request->department,
            'designation'   => $request->designation,
            'supervisor_id' => $request->supervisor_id,
            // Only meaningful for supervisors: "also does staff work"
            'is_staff'      => $request->role === 'supervisor' && $request->boolean('is_staff'),
        ]);

        return back()->with('success', 'User created successfully.');
    }

    public function updateUser(Request $request, User $user)
    {
        $request->validate([
            'name'          => 'required|string|max:255',
            'username'      => 'required|string|unique:users,username,' . $user->id,
            'password'      => 'nullable|string|min:6',
            'role'          => 'required|in:staff,supervisor,staff_performance',
            'department'    => 'nullable|string',
            'designation'   => 'nullable|string',
            'supervisor_id' => 'nullable|exists:users,id',
            'is_staff'      => 'nullable|boolean',
            'kc_user_id'    => 'nullable|string|max:64',
        ]);

        $newSupervisorId = $request->filled('supervisor_id') ? (int) $request->supervisor_id : null;

        if ($error = $this->supervisorChangeError($user, $newSupervisorId)) {
            return back()->withErrors(['supervisor_id' => $error])->withInput();
        }

        $data = [
            'name'          => $request->name,
            'username'      => $request->username,
            'role'          => $request->role,
            'department'    => $request->department,
            'designation'   => $request->designation,
            'supervisor_id' => $newSupervisorId,
            // Moving someone away from the supervisor role clears the flag
            'is_staff'      => $request->role === 'supervisor' && $request->boolean('is_staff'),
            'kc_user_id'    => $request->filled('kc_user_id') ? trim($request->kc_user_id) : null,
        ];

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $oldMainId = $user->supervisor_id;
        $user->update($data);

        if ($user->wasChanged('supervisor_id')) {
            $this->syncOpenAppraisalSupervisor($user, $oldMainId);
        }

        return back()->with('success', 'User updated.');
    }

    public function deleteUser(User $user)
    {
        abort_if($user->id === Auth::id(), 403, 'Cannot delete yourself.');
        $user->delete();

        return back()->with('success', 'User deleted.');
    }

    public function assignments(Request $request)
    {
        // Full, unfiltered count — used for the "unassigned" banner so it
        // reflects the whole org, not just the current page/search.
        $unassignedCount = $this->staffQuery()->whereNull('supervisor_id')->count();

        $search = $request->input('search');

        // Staff, plus supervisors who also do staff work (is_staff)
        $allStaff = $this->staffQuery()
            ->with(['supervisor', 'additionalSupervisors'])
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('department', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        $supervisors = User::where('role', 'supervisor')->orderBy('name')->get();

        return view('staff_performance.assignments', compact('allStaff', 'supervisors', 'unassignedCount'));
    }

    public function updateAssignment(Request $request, User $user)
    {
        $request->validate([
            // Empty is allowed (clears the supervisor); otherwise it must be an existing supervisor
            'supervisor_id' => ['nullable', Rule::exists('users', 'id')->where('role', 'supervisor')],
        ]);

        $newSupervisorId = $request->filled('supervisor_id') ? (int) $request->supervisor_id : null;

        if ($error = $this->supervisorChangeError($user, $newSupervisorId)) {
            return back()->withErrors(['supervisor_id' => $error]);
        }

        $oldMainId = $user->supervisor_id;
        $user->update(['supervisor_id' => $newSupervisorId]);

        // Additional supervisors the staff can also send tasks to
        if ($request->boolean('extras_submitted')) {
            $request->validate([
                'extra_supervisors'   => 'nullable|array',
                'extra_supervisors.*' => [Rule::exists('users', 'id')->where('role', 'supervisor')],
            ]);
            $extras = collect($request->input('extra_supervisors', []))
                ->map(fn ($id) => (int) $id)
                ->reject(fn ($id) => $id === $user->id || $id === $newSupervisorId)
                ->unique()
                ->values()
                ->all();
            $user->additionalSupervisors()->sync($extras);
        }

        $this->syncOpenAppraisalSupervisor($user, $oldMainId);

        return back()->with('success', "{$user->name}'s supervisors updated.");
    }

    public function cycles()
    {
        $cycles = AppraisalCycle::withCount('appraisals')
            ->orderByDesc('created_at')
            ->get();

        return view('staff_performance.cycles', compact('cycles'));
    }

    public function storeCycle(Request $request)
    {
        $request->validate([
            'name'       => 'required',
            'start_date' => 'required|date',
            'end_date'   => 'required|date',
            'deadline'   => 'required|date',
        ]);

        if ($request->boolean('is_active')) {
            AppraisalCycle::where('is_active', true)->update(['is_active' => false]);
        }

        AppraisalCycle::create(
            $request->only('name', 'start_date', 'end_date', 'deadline')
            + ['is_active' => $request->boolean('is_active')]
        );

        return back()->with('success', 'Appraisal cycle created.');
    }

    /** HR: extend a cycle's deadline and make it the live cycle */
    public function extendCycle(Request $request, AppraisalCycle $cycle)
    {
        abort_unless(Auth::user()->isStaffPerformance(), 403);

        $current = $cycle->deadline->toDateString();

        $request->validate([
            'deadline' => ['required', 'date', 'after:' . $current, 'after_or_equal:today'],
        ], [
            'deadline.after'          => "The new deadline must be later than the current deadline ({$current}).",
            'deadline.after_or_equal' => 'The new deadline cannot be in the past.',
        ]);

        DB::transaction(function () use ($request, $cycle) {
            // Only one cycle can be active, so switch the others off
            AppraisalCycle::where('id', '!=', $cycle->id)
                ->where('is_active', true)
                ->update(['is_active' => false]);

            $cycle->update([
                'deadline'  => $request->deadline,
                'is_active' => true,
            ]);
        });

        return back()->with('success', "\"{$cycle->name}\" is now the active cycle, due " . $cycle->deadline->format('M j, Y') . '.');
    }

    /** HR: delete a cycle (and all appraisals and task logs under it) */
    public function destroyCycle(AppraisalCycle $cycle)
    {
        abort_unless(Auth::user()->isStaffPerformance(), 403);

        // The active cycle is required by AppraisalController::activeCycle() (firstOrFail),
        // so deleting it would break the staff appraisal page for everyone.
        if ($cycle->is_active) {
            return back()->with('error', 'You cannot delete the active cycle. Activate another cycle first.');
        }

        $name = $cycle->name;

        DB::transaction(function () use ($cycle) {
            $cycle->appraisals()->each(function (Appraisal $appraisal) {
                $appraisal->kras()->delete();
                $appraisal->tasks()->delete();
                $appraisal->innovations()->delete();
                $appraisal->competencies()->delete();
                $appraisal->delete();
            });

            TaskLog::where('cycle_id', $cycle->id)->delete();

            $cycle->delete();
        });

        return back()->with('success', "Cycle \"{$name}\" and its appraisals and task logs were deleted.");
    }
}
