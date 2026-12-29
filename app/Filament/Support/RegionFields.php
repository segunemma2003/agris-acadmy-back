<?php

namespace App\Filament\Support;

use App\Support\Region;
use Filament\Forms;
use Filament\Tables;

/** Region field, column and picker rules shared by the admin forms. */
class RegionFields
{
    /** Superadmins choose the region; for regional admins it is set for them on save. */
    public static function select(string $help): Forms\Components\Select
    {
        return Forms\Components\Select::make('region')
            ->label('Region')
            ->options(Region::OPTIONS)
            ->default(fn () => Region::shown() ?? Region::NG)
            ->required()
            ->selectablePlaceholder(false)
            ->live()
            ->helperText($help)
            ->visible(fn () => ! Region::lockedTo() && ! Region::only());
    }

    public static function column(): Tables\Columns\TextColumn
    {
        return Tables\Columns\TextColumn::make('region')
            ->label('Region')
            ->badge()
            ->formatStateUsing(fn (?string $state) => Region::OPTIONS[$state] ?? $state)
            ->color(fn (?string $state) => match ($state) {
                Region::UK => 'info',
                Region::ALL => 'warning',
                default => 'gray',
            })
            ->sortable()
            ->toggleable()
            ->visible(fn () => ! Region::only());
    }

    /** Currency shown beside a course price: pounds for UK courses. */
    public static function currency(?string $region): string
    {
        return ($region ?? Region::only() ?? Region::lockedTo()) === Region::UK ? '£' : '$';
    }

    /** Tutors who can teach a course in this region. */
    public static function tutors($query, ?string $region)
    {
        $region ??= Region::lockedTo();

        return $query->where('role', 'tutor')
            ->when(isset(Region::SITES[$region]), fn ($q) => $q->whereIn('users.region', Region::reach($region)));
    }
}
