<?php

namespace App\Filament\Actions;

use App\Jobs\SendCourseAnnouncementJob;
use App\Models\Course;
use App\Models\CourseAnnouncement;
use App\Models\User;
use App\Support\CourseAudience;
use App\Support\ParticipantProfile as PP;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Notifications\Notification;

/**
 * "Notify people" on a course: email (and optionally an in-app notice) to
 * people picked by name, or to everyone matching filters, with a live count.
 * Used as a table row action (Courses list) and a page header action.
 */
class NotifyCourseAudience
{
    public static function tableAction(): \Filament\Tables\Actions\Action
    {
        return self::configure(\Filament\Tables\Actions\Action::make('notifyPeople'));
    }

    public static function pageAction(): \Filament\Actions\Action
    {
        return self::configure(\Filament\Actions\Action::make('notifyPeople'));
    }

    private static function configure($action)
    {
        return $action
            ->label('Notify people')
            ->icon('heroicon-o-megaphone')
            ->color('success')
            ->modalHeading(fn (Course $record) => 'Tell people about "' . $record->title . '"')
            ->modalDescription('Send an email about this course. Pick people by name, or use filters. The count updates as you choose.')
            ->modalSubmitActionLabel('Send')
            ->modalWidth('3xl')
            ->form(fn (Course $record) => self::schema($record))
            ->action(function (Course $record, array $data) {
                $audience = collect($data)->except(['subject', 'message', 'in_app'])->all();
                $count = CourseAudience::query($audience, $record)->count();
                if ($count === 0) {
                    Notification::make()->title('Nobody matches these choices')->warning()->send();

                    return;
                }
                $announcement = CourseAnnouncement::create([
                    'course_id' => $record->id,
                    'sent_by' => auth()->id(),
                    'subject' => $data['subject'],
                    'message' => $data['message'] ?: null,
                    'audience' => $audience,
                    'in_app' => (bool) ($data['in_app'] ?? false),
                    'recipients' => $count,
                ]);
                SendCourseAnnouncementJob::dispatch($announcement->id);
                Notification::make()
                    ->title('Sending to ' . number_format($count) . ' ' . str('person')->plural($count))
                    ->body('Emails go out in the background over the next few minutes.')
                    ->success()->send();
            });
    }

    private static function distinct(string $column): array
    {
        return User::query()->whereNotNull($column)->where($column, '!=', '')
            ->distinct()->orderBy($column)->pluck($column, $column)->all();
    }

    public static function schema(Course $course): array
    {
        $count = function (Get $get) use ($course) {
            $audience = [
                'mode' => $get('mode'), 'user_ids' => $get('user_ids'), 'roles' => $get('roles'),
                'registered' => $get('registered'), 'registered_from' => $get('registered_from'), 'registered_until' => $get('registered_until'),
                'states' => $get('states'), 'lgas' => $get('lgas'), 'genders' => $get('genders'),
                'enrolment' => $get('enrolment'), 'exclude_enrolled_in_course' => $get('exclude_enrolled_in_course'),
                'profile' => $get('profile'), 'value_chain_tracks' => $get('value_chain_tracks'),
                'main_work' => $get('main_work'), 'education_levels' => $get('education_levels'), 'active_only' => $get('active_only'),
            ];
            $n = CourseAudience::query($audience, $course)->count();

            return new \Illuminate\Support\HtmlString('<span style="font-size:1.25rem;font-weight:700">' . number_format($n) . '</span> ' . str('person')->plural($n) . ' will get this email'
                . ($course->is_staff_only ? ' <em>(staff-only course: staff only)</em>' : ''));
        };

        return [
            Forms\Components\Radio::make('mode')
                ->label('Who should get it?')
                ->options(['filters' => 'Everyone matching filters', 'people' => 'Specific people (by name or email)'])
                ->default('filters')->inline()->live(),

            Forms\Components\Select::make('user_ids')
                ->label('People')
                ->multiple()->searchable()->live()
                ->getSearchResultsUsing(fn (string $search) => User::query()
                    ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                    ->orderBy('name')->limit(50)->get()
                    ->mapWithKeys(fn (User $u) => [$u->id => "{$u->name} ({$u->email}) · {$u->role}"])->all())
                ->getOptionLabelsUsing(fn (array $values) => User::whereKey($values)->get()
                    ->mapWithKeys(fn (User $u) => [$u->id => "{$u->name} ({$u->email})"])->all())
                ->visible(fn (Get $get) => $get('mode') === 'people')
                ->required(fn (Get $get) => $get('mode') === 'people'),

            Forms\Components\Section::make('Filters')
                ->description('Leave a filter empty to include everyone for it.')
                ->visible(fn (Get $get) => $get('mode') !== 'people')
                ->columns(2)
                ->schema([
                    Forms\Components\Select::make('roles')->label('Role')->multiple()->live()
                        ->options(['student' => 'Learner (student)', 'tutor' => 'Tutor', 'facilitator' => 'Facilitator', 'admin' => 'Admin', 'organisation' => 'Organisation', 'partner' => 'Partner', 'tagdev' => 'TagDev'])
                        ->default(['student']),
                    Forms\Components\Select::make('registered')->label('Registered')->options(CourseAudience::REGISTERED)->default('any')->live(),
                    Forms\Components\DatePicker::make('registered_from')->label('Registered from')->live()
                        ->visible(fn (Get $get) => $get('registered') === 'custom'),
                    Forms\Components\DatePicker::make('registered_until')->label('Registered until')->live()
                        ->visible(fn (Get $get) => $get('registered') === 'custom'),
                    Forms\Components\Select::make('states')->label('State')->multiple()->searchable()->live()->options(fn () => self::distinct('state')),
                    Forms\Components\Select::make('lgas')->label('LGA')->multiple()->searchable()->live()->options(fn () => self::distinct('lga')),
                    Forms\Components\Select::make('genders')->label('Gender')->multiple()->live()->options(['male' => 'Male', 'female' => 'Female', 'other' => 'Other']),
                    Forms\Components\Select::make('enrolment')->label('Courses')->options(CourseAudience::ENROLMENT)->default('any')->live(),
                    Forms\Components\Select::make('profile')->label('Profile form')->live()
                        ->options(['any' => 'Anyone', 'complete' => 'Complete', 'incomplete' => 'Incomplete'])->default('any'),
                    Forms\Components\Select::make('value_chain_tracks')->label('Value chain track')->multiple()->live()->options(PP::VALUE_CHAIN_TRACK),
                    Forms\Components\Select::make('main_work')->label('Employment status')->multiple()->live()->options(PP::MAIN_WORK),
                    Forms\Components\Select::make('education_levels')->label('Highest education')->multiple()->live()->options(PP::EDUCATION),
                    Forms\Components\Toggle::make('exclude_enrolled_in_course')->label('Skip people already in this course')->default(true)->live(),
                    Forms\Components\Toggle::make('active_only')->label('Active accounts only')->default(true)->live(),
                ]),

            Forms\Components\Placeholder::make('count')->label('Recipients')->content($count),

            Forms\Components\Section::make('Message')->schema([
                Forms\Components\TextInput::make('subject')->required()->maxLength(150)
                    ->default('New course on Agrisiti Academy: ' . $course->title),
                Forms\Components\Textarea::make('message')->label('Your message (optional)')->rows(4)->maxLength(2000)
                    ->helperText('Shown above the course in the email. The course title, description and a "View the course" button are added for you.'),
                Forms\Components\Toggle::make('in_app')->label('Also show it as a notification in the app')->default(true),
            ]),
        ];
    }
}
