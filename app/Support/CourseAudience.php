<?php

namespace App\Support;

use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who a course announcement goes to. Two modes:
 *  - "people":  exactly the users picked by name.
 *  - "filters": everyone matching every filter that is set (roles, registered
 *               in the last N days or between dates, state, LGA, gender,
 *               enrolment, completion, profile, value chain, …).
 * Staff-only courses only ever go to staff. People without an email are skipped.
 */
class CourseAudience
{
    public const REGISTERED = [
        'any' => 'Any time',
        '7' => 'Last 7 days',
        '30' => 'Last 30 days',
        '90' => 'Last 90 days',
        '365' => 'Last 12 months',
        'custom' => 'Between dates…',
    ];

    public const ENROLMENT = [
        'any' => 'Anyone',
        'enrolled' => 'Enrolled in at least one course',
        'not_enrolled' => 'Not enrolled in any course',
        'completed' => 'Completed at least one course',
    ];

    public static function query(array $a, Course $course): Builder
    {
        $q = User::query()->whereNotNull('email')->where('email', '!=', '');

        if (($a['mode'] ?? 'filters') === 'people') {
            $q->whereKey(array_filter((array) ($a['user_ids'] ?? [])) ?: [0]);
        } else {
            self::filters($q, $a, $course);
        }

        // Only people who can see the course on their site
        if ($course->region !== Region::ALL) {
            $q->whereIn('region', Region::reach($course->region));
        }

        if ($course->is_staff_only) {
            $q->where('is_active', true)->where(fn ($w) => $w->where('is_staff', true)->orWhereIn('role', User::STAFF_ROLES));
        }

        return $q;
    }

    private static function filters(Builder $q, array $a, Course $course): void
    {
        $in = fn (string $col, $values) => ($values = array_values(array_filter((array) $values))) ? $q->whereIn($col, $values) : null;

        $in('role', $a['roles'] ?? []);
        $in('state', $a['states'] ?? []);
        $in('lga', $a['lgas'] ?? []);
        $in('gender', $a['genders'] ?? []);
        $in('value_chain_track', $a['value_chain_tracks'] ?? []);
        $in('main_work', $a['main_work'] ?? []);
        $in('education_level', $a['education_levels'] ?? []);

        if ($a['active_only'] ?? true) {
            $q->where('is_active', true);
        }

        $reg = (string) ($a['registered'] ?? 'any');
        if (ctype_digit($reg)) {
            $q->where('created_at', '>=', now()->subDays((int) $reg)->startOfDay());
        } elseif ($reg === 'custom') {
            if (! empty($a['registered_from'])) {
                $q->whereDate('created_at', '>=', $a['registered_from']);
            }
            if (! empty($a['registered_until'])) {
                $q->whereDate('created_at', '<=', $a['registered_until']);
            }
        }

        match ($a['enrolment'] ?? 'any') {
            'enrolled' => $q->whereHas('enrollments'),
            'not_enrolled' => $q->whereDoesntHave('enrollments'),
            'completed' => $q->whereHas('enrollments', fn ($e) => $e->where('status', 'completed')),
            default => null,
        };

        if ($a['exclude_enrolled_in_course'] ?? true) {
            $q->whereDoesntHave('enrollments', fn ($e) => $e->where('course_id', $course->id));
        }

        match ($a['profile'] ?? 'any') {
            'complete' => ParticipantProfile::scopeCvReady($q),
            'incomplete' => $q->whereNot(fn ($w) => ParticipantProfile::scopeCvReady($w)),
            default => null,
        };
    }
}
