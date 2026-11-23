<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppraisalCycle extends Model
{
    protected $fillable = ['name','start_date','end_date','deadline','is_active'];
    protected $casts = ['start_date'=>'date','end_date'=>'date','deadline'=>'date','is_active'=>'boolean'];

    public static function active() { return static::where('is_active', true)->first(); }

    /** Staff can log and edit until the end of the deadline day. */
    public function isOpenForStaff(): bool
    {
        return now()->lte($this->deadline->copy()->endOfDay());
    }

    /**
     * Is this cycle open for the given user to submit / edit their own appraisal and tasks?
     * Supervisors are never locked out by the deadline; everyone else follows isOpenForStaff().
     */
    public function isOpenFor(?User $user): bool
    {
        if ($user && $user->isSupervisor()) {
            return true;
        }
        return $this->isOpenForStaff();
    }

    /**
     * Cycles a user may work on for their OWN appraisal and task log.
     * Everyone gets the active cycle. Supervisors also get earlier cycles whose appraisal
     * they have not submitted yet (no appraisal at all, or still drafting), newest first.
     */
    public static function availableFor(User $user)
    {
        $active = static::active();
        if (!$active) {
            return collect();
        }
        if (!$user->isSupervisor()) {
            return collect([$active]);
        }

        $submitted = Appraisal::where('staff_id', $user->id)->where('status', '!=', 'drafting')->pluck('cycle_id');

        return static::where('id', $active->id)
            ->orWhere(function ($q) use ($active, $submitted) {
                $q->where('start_date', '<', $active->start_date)->whereNotIn('id', $submitted);
            })
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get();
    }

    /** The cycle the user asked for if they are allowed to use it, otherwise the active cycle. */
    public static function resolveFor(User $user, $requestedId): ?self
    {
        $options = static::availableFor($user);
        if ($requestedId) {
            $match = $options->firstWhere('id', (int) $requestedId);
            if ($match) {
                return $match;
            }
        }
        return static::active();
    }

    public function appraisals()
    {
        return $this->hasMany(Appraisal::class, 'cycle_id');
    }
}
