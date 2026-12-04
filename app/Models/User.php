<?php
// app/Models/User.php
namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use NotificationChannels\WebPush\HasPushSubscriptions;

class User extends Authenticatable
{
    use Notifiable;
    use HasPushSubscriptions;

    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'role',
        'department',
        'designation',
        'title',
        'supervisor_id',
        'is_staff',
        'kc_user_id',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'is_staff' => 'boolean',
    ];

    public function isHR() { return $this->role === 'staff_performance'; }

    /** Extra supervisors (besides the main users.supervisor_id one) this staff member can send tasks to. */
    public function additionalSupervisors()
    {
        return $this->belongsToMany(User::class, 'staff_supervisors', 'staff_id', 'supervisor_id')->withTimestamps();
    }

    /** Main supervisor first, then the additional ones, without duplicates. */
    public function allSupervisors()
    {
        return collect([$this->supervisor])
            ->merge($this->additionalSupervisors)
            ->filter()
            ->unique('id')
            ->values();
    }

    /** True when $supervisorId is this staff member's main or an additional supervisor. */
    public function hasSupervisor(int $supervisorId): bool
    {
        return (int) $this->supervisor_id === $supervisorId
            || $this->additionalSupervisors()->where('users.id', $supervisorId)->exists();
    }

    /** Staff this supervisor looks after: as main supervisor or as an additional one. */
    public function scopeSupervisedBy($query, int $supervisorId)
    {
        return $query->where(function ($q) use ($supervisorId) {
            $q->where('users.supervisor_id', $supervisorId)
              ->orWhereIn('users.id', \Illuminate\Support\Facades\DB::table('staff_supervisors')
                  ->where('supervisor_id', $supervisorId)->select('staff_id'));
        });
    }
    public function supervisor() { return $this->belongsTo(User::class, 'supervisor_id'); }
    public function subordinates() { return $this->hasMany(User::class, 'supervisor_id'); }
    public function appraisals() { return $this->hasMany(Appraisal::class, 'staff_id'); }
    public function isStaffPerformance() { return $this->role === 'staff_performance'; }
    public function isSupervisor() { return $this->role === 'supervisor'; }
    public function isStaff() { return $this->role === 'staff'; }

    /**
     * A supervisor who also has their own tasks and appraisal.
     * Controlled by the is_staff flag (set by HR), not inferred from supervisor_id.
     */
    public function isAlsoStaff(): bool
    {
        return $this->isSupervisor() && (bool) $this->is_staff;
    }

    public function currentAppraisal()
    {
        $cycle = AppraisalCycle::where('is_active', true)->first();
        if (!$cycle) return null;
        return $this->appraisals()->where('cycle_id', $cycle->id)->first();
    }
}
