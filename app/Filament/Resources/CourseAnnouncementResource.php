<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CourseAnnouncementResource\Pages;
use App\Models\CourseAnnouncement;
use App\Support\CourseAudience;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** History of "Notify people" sends: course, who sent it, audience, how many. */
class CourseAnnouncementResource extends Resource
{
    protected static ?string $model = CourseAnnouncement::class;

    protected static ?string $navigationIcon = 'heroicon-o-megaphone';

    protected static ?string $navigationGroup = 'Course Management';

    protected static ?string $navigationLabel = 'Course announcements';

    protected static ?int $navigationSort = 90;

    public static function canCreate(): bool
    {
        return false;
    }

    /** Plain-language summary of who it went to. */
    public static function describe(array $a): string
    {
        if (($a['mode'] ?? 'filters') === 'people') {
            return count((array) ($a['user_ids'] ?? [])) . ' people picked by name';
        }
        $parts = [];
        if ($v = array_filter((array) ($a['roles'] ?? []))) $parts[] = 'Role: ' . implode(', ', $v);
        $reg = (string) ($a['registered'] ?? 'any');
        if ($reg === 'custom') $parts[] = 'Registered ' . ($a['registered_from'] ?? '…') . ' to ' . ($a['registered_until'] ?? '…');
        elseif ($reg !== 'any') $parts[] = 'Registered: ' . (CourseAudience::REGISTERED[$reg] ?? $reg);
        foreach (['states' => 'State', 'lgas' => 'LGA', 'genders' => 'Gender', 'value_chain_tracks' => 'Value chain', 'main_work' => 'Employment', 'education_levels' => 'Education'] as $k => $label) {
            if ($v = array_filter((array) ($a[$k] ?? []))) $parts[] = "{$label}: " . implode(', ', $v);
        }
        if (($a['enrolment'] ?? 'any') !== 'any') $parts[] = CourseAudience::ENROLMENT[$a['enrolment']] ?? $a['enrolment'];
        if (($a['profile'] ?? 'any') !== 'any') $parts[] = 'Profile ' . $a['profile'];

        return $parts ? implode(' · ', $parts) : 'Everyone';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Sent')->dateTime('j M Y, H:i')->sortable(),
                Tables\Columns\TextColumn::make('course.title')->label('Course')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('subject')->wrap()->toggleable(),
                Tables\Columns\TextColumn::make('audience')->label('Sent to')
                    ->formatStateUsing(fn ($state, CourseAnnouncement $record) => self::describe($record->audience ?? []))->wrap(),
                Tables\Columns\TextColumn::make('recipients')->label('People')->numeric(),
                Tables\Columns\TextColumn::make('status')
                    ->getStateUsing(fn (CourseAnnouncement $record) => $record->finished_at ? 'Sent' : 'Sending')
                    ->badge()->color(fn (string $state) => $state === 'Sent' ? 'success' : 'warning'),
                Tables\Columns\IconColumn::make('in_app')->label('In app')->boolean(),
                Tables\Columns\TextColumn::make('sender.name')->label('By')->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('course')->relationship('course', 'title')->searchable(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListCourseAnnouncements::route('/')];
    }
}
