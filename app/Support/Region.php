<?php

namespace App\Support;

use App\Models;
use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Which regional site a course, person or request belongs to.
 *
 *  - Public site: a signed-in person's own region decides what they see. Guests
 *    (and staff who cover every region) get the site they are on, sent by the
 *    website in the address (/api/uk/...) or the X-Region header. Neither = main site.
 *  - Staff panels and the partner dashboard: scope() limits every query on the
 *    models listed in VIA, so lists, pickers, statistics and exports all follow
 *    the same rule. Admins with region "all" are superadmins: they see everything
 *    and can switch the panel to one region.
 */
class Region
{
    public const NG = 'ng';
    public const UK = 'uk';
    public const ALL = 'all';

    /** Regions that have their own site. */
    public const SITES = [self::NG => 'Nigeria & worldwide', self::UK => 'United Kingdom'];

    public const OPTIONS = self::SITES + [self::ALL => 'All regions'];

    public const HEADER = 'X-Region';
    public const SESSION_KEY = 'admin_region';
    private const REQUEST_KEY = 'region_scope';

    /** Staff roles whose panel is limited by region (tutors only ever see their own courses). */
    private const SCOPED_ROLES = ['admin', 'tagdev', 'facilitator'];

    /** Models with their own region column. */
    private const OWN = [User::class, Course::class, Models\Organisation::class, Models\SupportMessage::class, Models\ChatbotSession::class];

    /** Other models take their region from this relationship. */
    private const VIA = [
        Models\Enrollment::class => 'user',
        Models\Certificate::class => 'user',
        Models\StudentProgress::class => 'user',
        Models\TestAttempt::class => 'user',
        Models\TopicTestAttempt::class => 'user',
        Models\AssignmentSubmission::class => 'user',
        Models\CourseDiySubmission::class => 'user',
        Models\CourseVrCompletion::class => 'user',
        Models\CourseVrSimAttempt::class => 'user',
        Models\CourseOutcomeSurvey::class => 'user',
        Models\CourseReview::class => 'user',
        Models\LearnerInterventionAlert::class => 'user',
        Models\LearnerCv::class => 'user',
        Models\StaffOnboardingQuizAttempt::class => 'user',
        Models\StaffOnboardingVideoView::class => 'user',
        Models\ChatbotIntakeAnswer::class => 'session',
        Models\PartnerReport::class => 'partner',
        Models\WeeklyReport::class => 'tutor',
        Models\Message::class => 'sender',
        Models\ApprenticeshipSlot::class => 'organisation',
        Models\Apprenticeship::class => 'slot',
        Models\JobMatch::class => 'slot',
        Models\CourseComment::class => 'course',
        Models\LessonComment::class => 'course',
        Models\CourseAnnouncement::class => 'course',
        Models\EnrollmentCode::class => 'course',
        ...self::COURSE_CONTENT,
    ];

    /** Course content: a regional admin can't change it on a course shared by all regions. */
    private const COURSE_CONTENT = [
        Models\Module::class => 'course',
        Models\Topic::class => 'module',
        Models\ModuleTest::class => 'module',
        Models\TopicTest::class => 'topic',
        Models\Assignment::class => 'course',
        Models\CourseResource::class => 'course',
        Models\CourseDiyContent::class => 'course',
        Models\CourseVrContent::class => 'course',
    ];

    /** Counters the system keeps on a course; anyone's activity may change them. */
    private const COURSE_COUNTERS = ['enrollment_count', 'rating', 'rating_count', 'materials_count', 'lessons_count', 'updated_at'];

    /** The one region this server serves, when each has its own; null = all of them. */
    public static function only(): ?string
    {
        $region = config('regions.only');

        return isset(self::SITES[$region]) ? $region : null;
    }

    // ── Public site ─────────────────────────────────────────────

    public static function fromRequest(): string
    {
        if ($only = self::only()) {
            return $only;
        }
        $region = strtolower((string) request()->header(self::HEADER));

        return isset(self::SITES[$region]) ? $region : self::NG;
    }

    /** The region whose content this person (or guest) sees. */
    public static function for(?User $user): string
    {
        return ! self::only() && $user && isset(self::SITES[$user->region]) ? $user->region : self::fromRequest();
    }

    /** Region values visible from a site: its own, plus anything shared. */
    public static function reach(string $region): array
    {
        return [$region, self::ALL];
    }

    public static function registrationOpen(string $region): bool
    {
        return (bool) config("regions.{$region}.registration_open", false);
    }

    /** A setting from config/regions.php, for a region or a person's region. */
    public static function setting(string $key, User|string|null $for = null): mixed
    {
        $region = $for instanceof User ? $for->region : $for;

        return config('regions.' . (isset(self::SITES[$region]) ? $region : self::NG) . ".{$key}");
    }

    /** Website address for a page, on the right regional site. */
    public static function url(string $path, ?User $user = null): string
    {
        $base = rtrim((string) config('services.frontend.url', 'https://academy.agrisiti.com'), '/');

        return $base . ($user?->region === self::UK ? '/uk' : '') . '/' . ltrim($path, '/');
    }

    /** Address of a staff panel page. Opened from an email, it also picks the region's panel. */
    public static function panelUrl(string $path): string
    {
        return url($path) . (self::only() ? '?region=' . self::only() : '');
    }

    // ── Staff panels ────────────────────────────────────────────

    /** The signed-in panel user, without loading them (safe to call inside a User query). */
    private static function panelUser(): ?User
    {
        $guard = auth()->guard('web');
        $user = $guard->hasUser() ? $guard->user() : null;

        return $user instanceof User && in_array(self::saved($user, 'role'), self::SCOPED_ROLES, true) ? $user : null;
    }

    /** The stored value: someone editing their own account can't lift their limit mid-save. */
    private static function saved(User $user, string $key): ?string
    {
        return $user->getOriginal($key) ?? $user->getAttribute($key);
    }

    /** The one region this staff member is limited to; null for superadmins and everyone else. */
    public static function lockedTo(): ?string
    {
        $user = self::panelUser();

        $region = $user ? self::saved($user, 'region') : null;

        return $region !== self::ALL ? $region : null;
    }

    public static function isSuperAdmin(): bool
    {
        $user = self::panelUser();

        return $user !== null && self::saved($user, 'role') === 'admin' && self::saved($user, 'region') === self::ALL;
    }

    /** The region current queries are limited to; null = no limit. */
    public static function scope(): ?string
    {
        if ($forced = request()->attributes->get(self::REQUEST_KEY)) {
            return $forced;
        }
        if ($locked = self::lockedTo()) {
            return $locked;
        }
        if (! self::isSuperAdmin()) {
            return null;
        }
        $chosen = session()->get(self::SESSION_KEY);

        return isset(self::SITES[$chosen]) ? $chosen : null;
    }

    /** The region the figures and labels on a staff page are about; null = all of them together. */
    public static function shown(): ?string
    {
        return self::scope() ?? self::only();
    }

    /** Limit the rest of this request to one region (partner dashboard). */
    public static function limitRequestTo(?string $region): void
    {
        request()->attributes->set(self::REQUEST_KEY, isset(self::SITES[$region]) ? $region : null);
    }

    /** Apply a region to a query on a model with its own region column. */
    public static function apply(Builder $query, string $region): Builder
    {
        $column = $query->qualifyColumn('region');
        if (! $query->getModel() instanceof User) {
            return $query->whereIn($column, self::reach($region));
        }

        // People: superadmins stay out of regional lists, but you always see yourself.
        return $query->where(fn ($q) => $q
            ->where($column, $region)
            ->orWhere(fn ($w) => $w->where($column, self::ALL)->where($query->qualifyColumn('role'), '!=', 'admin'))
            ->when(self::panelUser(), fn ($w, $me) => $w->orWhere($query->qualifyColumn('id'), $me->id)));
    }

    // ── Wiring (AppServiceProvider) ─────────────────────────────

    public static function register(): void
    {
        foreach (self::OWN as $model) {
            $model::addGlobalScope('region', function (Builder $query) {
                if ($region = self::scope()) {
                    self::apply($query, $region);
                }
            });
            $model::creating(fn (Model $record) => self::fillRegion($record));
            $model::updating(fn (Model $record) => self::guardUpdate($record));
            $model::deleting(fn (Model $record) => self::guardShared($record));
        }

        foreach (self::VIA as $model => $relation) {
            $model::addGlobalScope('region', function (Builder $query) use ($relation) {
                if (! $region = self::scope()) {
                    return;
                }
                $query->where(function ($q) use ($relation, $region) {
                    $q->whereHas($relation);
                    // Records with nobody attached are the main site's.
                    if ($region === self::NG) {
                        $q->orWhereNull($q->getModel()->{$relation}()->getQualifiedForeignKeyName());
                    }
                });
            });
        }

        foreach (array_keys(self::COURSE_CONTENT) as $model) {
            $guard = function (Model $record) {
                if (self::lockedTo() && self::courseOf($record)?->region === self::ALL) {
                    self::denyShared();
                }
            };
            $model::saving($guard);
            $model::deleting($guard);
        }
    }

    private static function fillRegion(Model $record): void
    {
        if ($only = self::only()) {
            $record->region = $record->region === self::ALL ? self::ALL : $only;
        } elseif ($locked = self::lockedTo()) {
            $record->region = $locked;
        } elseif (blank($record->region)) {
            // Not chosen: a course follows its tutor, an organisation its account
            $owner = $record instanceof Course ? $record->tutor_id : $record->user_id;
            $region = $owner ? User::withoutGlobalScopes()->whereKey($owner)->value('region') : null;
            $record->region = isset(self::SITES[$region]) ? $region : self::NG;
        }
    }

    private static function guardUpdate(Model $record): void
    {
        if (! $locked = self::lockedTo()) {
            return;
        }
        if ($record instanceof Course && ! array_diff(array_keys($record->getDirty()), self::COURSE_COUNTERS)) {
            return;
        }
        self::guardShared($record);
        $record->region = $locked;
    }

    private static function guardShared(Model $record): void
    {
        if (self::lockedTo() && $record->getOriginal('region') === self::ALL) {
            self::denyShared();
        }
    }

    private static function denyShared(): never
    {
        abort(403, 'This is shared by all regions. Only a superadmin can change it.');
    }

    /** Whether the signed-in admin may change this course or person. */
    public static function canManage(Model $record): bool
    {
        return ! self::lockedTo() || $record->region !== self::ALL;
    }

    private static function courseOf(Model $record): ?Course
    {
        for ($i = 0; $i < 4 && $record && ! $record instanceof Course; $i++) {
            $relation = self::COURSE_CONTENT[$record::class] ?? null;
            $record = $relation ? $record->{$relation} : null;
        }

        return $record instanceof Course ? $record : null;
    }
}
