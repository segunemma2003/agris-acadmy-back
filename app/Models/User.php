<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasApiTokens;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'region',
        'is_staff',
        'locale',
        'notification_preferences',
        'phone',
        'gender',
        'location',
        'state',
        'lga',
        'occupation',
        'age',
        'date_of_birth',
        'referral',
        'bio',
        'avatar',
        'is_active',
        'dashboard_permissions',
        'last_login_at',
        'facilitator_id',
        'is_in_facilitator_queue',
        'covered_states',
        'covered_lgas',
        'current_streak',
        'longest_streak',
        'last_active_date',
        'sms_opted_out_at',
        'sms_nudge_sent_at',
        'sms_nudge_count',
        // Participant registration form (App\Support\ParticipantProfile)
        'consent_given_at', 'consent_version', 'consent_method', 'consent_form_path', 'consent_form_uploaded_at',
        'first_name', 'surname', 'nationality', 'has_disability', 'disability_types', 'disability_description', 'accommodation_needs', 'needs_accommodation', 'accommodation_notes', 'displacement_status',
        'women_category', 'education_level', 'locality_type', 'learner_category', 'main_work', 'job_title',
        'employment_type', 'work_started_month', 'work_started_year', 'work_organisation', 'work_sector',
        'main_commodity', 'income_band', 'value_chain', 'value_chain_track', 'value_chain_track_other', 'training_objective',
    ];

    /** Regional site this person belongs to (App\Support\Region); "all" for an admin = superadmin. */
    protected $attributes = ['region' => 'ng'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'disability_types' => 'array',
            'accommodation_needs' => 'array',
            'consent_given_at' => 'datetime',
            'consent_form_uploaded_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_staff' => 'boolean',
            'last_login_at' => 'datetime',
            'date_of_birth' => 'date:Y-m-d',
            'is_in_facilitator_queue' => 'boolean',
            'covered_states' => 'array',
            'covered_lgas' => 'array',
            'dashboard_permissions' => 'array',
            'last_active_date' => 'date',
            'notification_preferences' => 'array',
            'sms_opted_out_at' => 'datetime',
            'sms_nudge_sent_at' => 'datetime',
        ];
    }

    // Relationships

    // The facilitator assigned to this learner
    public function facilitator()
    {
        return $this->belongsTo(User::class, 'facilitator_id');
    }

    // Learners assigned to this facilitator
    public function assignedLearners()
    {
        return $this->hasMany(User::class, 'facilitator_id');
    }

    // Primary tutor courses (backward compatibility)
    public function coursesAsTutor()
    {
        return $this->hasMany(Course::class, 'tutor_id');
    }

    // Multiple courses as tutor (many-to-many)
    public function coursesAsTutors(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'course_tutors', 'tutor_id', 'course_id')
            ->withPivot('is_primary', 'sort_order')
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    public function savedCourses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'saved_courses');
    }

    public function lessonComments(): HasMany
    {
        return $this->hasMany(LessonComment::class);
    }

    public function courseComments(): HasMany
    {
        return $this->hasMany(CourseComment::class);
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function progress()
    {
        return $this->hasMany(StudentProgress::class);
    }

    public function notes()
    {
        return $this->hasMany(StudentNote::class);
    }

    public function certificates()
    {
        return $this->hasMany(Certificate::class);
    }

    public function assignmentSubmissions()
    {
        return $this->hasMany(AssignmentSubmission::class);
    }

    public function testAttempts()
    {
        return $this->hasMany(TestAttempt::class);
    }

    public function sentMessages()
    {
        return $this->hasMany(Message::class, 'sender_id');
    }

    public function receivedMessages()
    {
        return $this->hasMany(Message::class, 'recipient_id');
    }

    public function enrollmentCodes()
    {
        return $this->hasMany(EnrollmentCode::class, 'tutor_id');
    }

    public function onboardingQuizAttempts()
    {
        return $this->hasMany(StaffOnboardingQuizAttempt::class);
    }

    public function onboardingVideoViews()
    {
        return $this->hasMany(StaffOnboardingVideoView::class);
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class);
    }

    /** Admin-panel notifications (export ready, …), kept apart from learner notifications. */
    public function adminNotifications(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(AdminNotification::class, 'notifiable')->latest();
    }

    /** Laravel's database channel writes here, not into the learners' `notifications` table. */
    public function routeNotificationForDatabase(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->adminNotifications();
    }

    // The organisation profile this user manages (role: organisation = internship host)
    /** Auto-generated CV (built when a course is completed). */
    public function cv(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(LearnerCv::class);
    }

    public function organisation(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Organisation::class);
    }

    public function isPartner(): bool
    {
        return $this->role === 'partner' && $this->is_active;
    }

    public function isOrganisation(): bool
    {
        return $this->role === 'organisation' && $this->is_active;
    }

    /**
     * Whether this funder partner can see the given partner-dashboard section.
     */
    public function canViewPartnerSection(string $section): bool
    {
        return in_array($section, $this->dashboard_permissions ?? [], true);
    }

    // Apprenticeship applications/placements this learner has expressed interest in
    public function apprenticeships(): HasMany
    {
        return $this->hasMany(Apprenticeship::class);
    }

    /** Programme reports published to this partner (funder) account. */
    public function partnerReports(): HasMany
    {
        return $this->hasMany(PartnerReport::class, 'partner_id');
    }

    // Helper methods
    public function isAdmin(): bool
    {
        return $this->role === 'admin' && $this->is_active;
    }

    /**
     * Check if user can access the admin panel
     */
    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return match ($panel->getId()) {
            'admin' => $this->role === 'admin',
            'tutor' => $this->role === 'tutor',
            'tagdev' => $this->role === 'tagdev',
            'facilitator' => $this->role === 'facilitator',
            default => false,
        };
    }

    /** Roles that are always staff, on top of users an admin marks "Is staff". */
    public const STAFF_ROLES = ['admin', 'tutor', 'facilitator'];

    /** Can see staff-only courses. */
    public function isStaff(): bool
    {
        return $this->is_active && ($this->is_staff || in_array($this->role, self::STAFF_ROLES, true));
    }

        public function isTutor(): bool
    {
        return $this->role === 'tutor';
    }

    public function isStudent(): bool
    {
        return $this->role === 'student';
    }

    /**
     * Record a learning event (topic completion, quiz submission, progress sync,
     * etc.) toward this learner's daily activity streak. A calendar day only
     * counts once no matter how many events land on it. Missing a full calendar
     * day resets the streak to 1 on the next activity, per the dashboard's
     * "streak resets to 0 if a full day is missed" rule (0 between visits,
     * back to 1 the moment activity resumes).
     */
    public function recordActivity(): void
    {
        $today = now()->toDateString();

        if ($this->last_active_date?->toDateString() === $today) {
            return;
        }

        $wasYesterday = $this->last_active_date?->toDateString() === now()->subDay()->toDateString();

        $this->current_streak = $wasYesterday ? $this->current_streak + 1 : 1;
        $this->longest_streak = max($this->longest_streak, $this->current_streak);
        $this->last_active_date = $today;
        // Re-engage: allow a fresh day-7 / day-14 nudge cycle after the learner returns.
        if ((int) ($this->sms_nudge_count ?? 0) > 0) {
            $this->sms_nudge_count = 0;
            $this->sms_nudge_sent_at = null;
        }
        $this->saveQuietly();
    }

    /**
     * Send the password reset notification.
     *
     * @param  string  $token
     * @return void
     */
    public function sendPasswordResetNotification($token)
    {
        $this->notify(new \App\Notifications\ResetPasswordNotification($token));
    }

    public function courseOutcomeSurveys(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CourseOutcomeSurvey::class);
    }
}
