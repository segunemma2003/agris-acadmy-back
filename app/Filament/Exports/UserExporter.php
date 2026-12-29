<?php

namespace App\Filament\Exports;

use App\Models\StudentProgress;
use App\Models\User;
use App\Support\ParticipantProfile as PP;
use App\Support\Region;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything saved about a user: account, participant form (Parts 1–4, with
 * readable answers instead of codes), consent, engagement and courses. In the
 * export dialog admins tick the columns they want.
 */
class UserExporter extends Exporter
{
    protected static ?string $model = User::class;

    /** Readable answer for an option code (or a list of codes). */
    private static function label(array $options, $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        $values = is_array($value) ? $value : [$value];

        return implode('; ', array_map(fn ($v) => $options[$v] ?? (string) $v, $values));
    }

    /** A column whose code is shown as its answer text. */
    private static function coded(string $field, string $label, array $options): ExportColumn
    {
        return ExportColumn::make($field)->label($label)
            ->state(fn (User $record) => self::label($options, $record->getAttribute($field)));
    }

    public static function modifyQuery(Builder $query): Builder
    {
        // The export runs on the queue, away from the admin's session: fix the region now
        if ($region = Region::scope()) {
            Region::apply($query, $region);
        }

        return $query->with(['facilitator:id,name', 'enrollments.course:id,title'])
            ->withCount([
                'enrollments',
                'enrollments as completed_enrollments_count' => fn ($q) => $q->where('status', 'completed'),
                'certificates',
            ]);
    }

    public static function getColumns(): array
    {
        $yesNo = fn ($state) => $state === null ? null : ($state ? "Yes" : "No");

        return [
            // ── Account
            ExportColumn::make('id')->label('User ID'),
            ExportColumn::make('name')->label('Full name'),
            ExportColumn::make('first_name')->label('First name'),
            ExportColumn::make('surname')->label('Surname'),
            ExportColumn::make('email')->label('Email'),
            ExportColumn::make('phone')->label('Phone'),
            ExportColumn::make('role')->label('Role'),
            ExportColumn::make('region')->label('Region')->formatStateUsing(fn ($state) => Region::OPTIONS[$state] ?? $state),
            ExportColumn::make('is_staff')->label('Staff')->formatStateUsing($yesNo),
            ExportColumn::make('is_active')->label('Active')->formatStateUsing($yesNo),
            ExportColumn::make('locale')->label('Language'),
            ExportColumn::make('created_at')->label('Registered at'),
            ExportColumn::make('last_login_at')->label('Last login'),

            // ── Consent (NDPA 2023)
            ExportColumn::make('consent_given_at')->label('Consent given at'),
            ExportColumn::make('consent_version')->label('Consent notice version'),
            self::coded('consent_method', 'Consent method', PP::CONSENT_METHOD),
            ExportColumn::make('consent_form')->label('Signed consent form uploaded')
                ->state(fn (User $record) => filled($record->consent_form_path) ? 'Yes' : 'No'),

            // ── Part 1: about you
            ExportColumn::make('gender')->label('Gender'),
            ExportColumn::make('date_of_birth')->label('Date of birth')
                ->state(fn (User $record) => $record->date_of_birth?->format('Y-m-d')),
            ExportColumn::make('age')->label('Age')
                ->state(fn (User $record) => $record->date_of_birth?->age ?? $record->age),
            self::coded('nationality', 'Nationality', PP::NATIONALITY),
            ExportColumn::make('state')->label('State'),
            ExportColumn::make('lga')->label('LGA'),
            ExportColumn::make('location')->label('Location / town'),
            self::coded('locality_type', 'Locality', PP::LOCALITY),
            self::coded('has_disability', 'Disability or long-term difficulty', PP::YES_NO_PREFER),
            self::coded('disability_types', 'Type of difficulty / disability / neurodivergence', PP::DISABILITY_TYPES + PP::DISABILITY_TYPES_LEGACY),
            ExportColumn::make('disability_description')->label('Self-description'),
            self::coded('needs_accommodation', 'Needs adjustments', PP::YES_NO),
            ExportColumn::make('accommodation_notes')->label('Adjustments needed'),
            self::coded('accommodation_needs', 'Adjustments (earlier form)', PP::ACCOMMODATIONS),
            self::coded('displacement_status', 'Displacement (IDP) status', PP::DISPLACEMENT),
            self::coded('women_category', 'Women category', PP::WOMEN_CATEGORY),
            self::coded('education_level', 'Highest education', PP::EDUCATION),

            // ── Part 2–3: work and WEO baseline
            self::coded('learner_category', 'Learner category', PP::LEARNER_CATEGORY),
            self::coded('main_work', 'Current employment status', PP::MAIN_WORK + PP::MAIN_WORK_LEGACY),
            ExportColumn::make('job_title')->label('Job title'),
            self::coded('employment_type', 'Employment type', PP::EMPLOYMENT_TYPE),
            ExportColumn::make('work_started')->label('Work started')
                ->state(fn (User $record) => $record->work_started_year
                    ? trim(($record->work_started_month ? str_pad((string) $record->work_started_month, 2, '0', STR_PAD_LEFT) . '/' : '') . $record->work_started_year)
                    : null),
            ExportColumn::make('work_organisation')->label('Organisation worked with'),
            self::coded('work_sector', 'Sector', PP::SECTOR),
            self::coded('main_commodity', 'Main commodity', PP::COMMODITY),
            self::coded('income_band', 'Monthly personal income (past 3 months)', PP::INCOME + PP::INCOME_LEGACY),
            self::coded('value_chain', 'Part of the value chain', PP::VALUE_CHAIN),
            self::coded('value_chain_track', 'Value chain track', PP::VALUE_CHAIN_TRACK),
            ExportColumn::make('value_chain_track_other')->label('Value chain track (other)'),
            self::coded('training_objective', 'Post-training objective', PP::TRAINING_OBJECTIVE),
            ExportColumn::make('occupation')->label('Occupation (sign-up)'),
            ExportColumn::make('referral')->label('How they heard about us'),

            // ── Profile completeness
            ExportColumn::make('profile_complete')->label('Profile form complete')
                ->state(fn (User $record) => PP::missingForCv($record) ? 'No' : 'Yes'),
            ExportColumn::make('profile_missing')->label('Profile answers missing')
                ->state(fn (User $record) => implode('; ', PP::missingForCv($record)) ?: null),

            // ── Learning and engagement
            ExportColumn::make('facilitator.name')->label('Facilitator'),
            ExportColumn::make('enrollments_count')->label('Courses enrolled'),
            ExportColumn::make('completed_enrollments_count')->label('Courses completed'),
            ExportColumn::make('courses')->label('Courses')
                ->state(fn (User $record) => $record->enrollments
                    ->map(fn ($e) => ($e->course?->title ?? 'Course #' . $e->course_id) . ' (' . $e->status . ', ' . (int) $e->progress_percentage . '%)')
                    ->implode('; ') ?: null),
            ExportColumn::make('certificates_count')->label('Certificates'),
            ExportColumn::make('total_hours_on_platform')->label('Hours on platform')
                ->state(fn (User $record) => round(StudentProgress::where('user_id', $record->id)->sum('watch_time_seconds') / 3600, 2)),
            ExportColumn::make('last_active_date')->label('Last active date'),
            ExportColumn::make('current_streak')->label('Current streak (days)'),
            ExportColumn::make('longest_streak')->label('Longest streak (days)'),
            ExportColumn::make('sms_opted_out_at')->label('SMS opted out at'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your user export has completed and ' . number_format($export->successful_rows) . ' ' . str('row')->plural($export->successful_rows) . ' exported. Download it here or under User Management → Downloads.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' ' . str('row')->plural($failedRowsCount) . ' failed to export.';
        }

        return $body;
    }
}
