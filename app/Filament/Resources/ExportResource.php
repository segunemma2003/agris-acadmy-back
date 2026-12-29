<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ExportResource\Pages;
use App\Support\Region;
use Filament\Actions\Exports\Models\Export;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;

/**
 * Every export ever run (users, MEL, …): who ran it, how many rows, whether
 * it has finished, and CSV / Excel downloads. Exports run in the background;
 * this is where to pick them up.
 */
class ExportResource extends Resource
{
    protected static ?string $model = Export::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-down-tray';

    protected static ?string $navigationGroup = 'User Management';

    protected static ?string $navigationLabel = 'Downloads';

    protected static ?string $modelLabel = 'export';

    protected static ?int $navigationSort = 99;

    /** Regional admins only see downloads run by people in their region. */
    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()
            ->when(Region::lockedTo(), fn ($q, $region) => $q->whereIn(
                'user_id', \App\Models\User::withoutGlobalScopes()->where('region', $region)->select('id')
            ));
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $running = static::getEloquentQuery()->whereNull('completed_at')->where('created_at', '>=', now()->subDay())->count();

        return $running ? (string) $running : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Exports still running';
    }

    public static function table(Table $table): Table
    {
        $done = fn (Export $record) => filled($record->completed_at);

        return $table
            ->defaultSort('created_at', 'desc')
            ->poll('10s')
            ->columns([
                Tables\Columns\TextColumn::make('id')->label('#')->sortable(),
                Tables\Columns\TextColumn::make('exporter')
                    ->label('What')
                    ->formatStateUsing(fn (string $state) => str(class_basename($state))->beforeLast('Exporter')->headline() . ' export'),
                Tables\Columns\TextColumn::make('user.name')->label('Run by')->placeholder('—'),
                Tables\Columns\TextColumn::make('status')
                    ->getStateUsing(fn (Export $record) => $record->completed_at
                        ? 'Ready'
                        : ($record->created_at->lt(now()->subHour()) ? 'Stuck' : 'Running'))
                    ->badge()
                    ->color(fn (string $state) => match ($state) { 'Ready' => 'success', 'Running' => 'warning', default => 'danger' }),
                Tables\Columns\TextColumn::make('rows')
                    ->label('Rows')
                    ->getStateUsing(fn (Export $record) => number_format($record->successful_rows) . ' / ' . number_format($record->total_rows)
                        . ($record->completed_at ? '' : ' (' . number_format($record->processed_rows) . ' processed)')),
                Tables\Columns\TextColumn::make('created_at')->label('Started')->dateTime('j M Y, H:i')->sortable(),
                Tables\Columns\TextColumn::make('completed_at')->label('Finished')->dateTime('j M Y, H:i')->placeholder('—')->sortable(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('completed_at')->label('Finished')->nullable(),
            ])
            ->actions([
                Tables\Actions\Action::make('csv')
                    ->label('CSV')
                    ->icon('heroicon-o-document-arrow-down')
                    ->visible($done)
                    ->url(fn (Export $record) => route('filament.exports.download', ['export' => $record, 'format' => 'csv']), shouldOpenInNewTab: true),
                Tables\Actions\Action::make('xlsx')
                    ->label('Excel')
                    ->icon('heroicon-o-table-cells')
                    ->visible($done)
                    ->url(fn (Export $record) => route('filament.exports.download', ['export' => $record, 'format' => 'xlsx']), shouldOpenInNewTab: true),
                Tables\Actions\DeleteAction::make()
                    ->after(fn (Export $record) => rescue(fn () => Storage::disk($record->file_disk)->deleteDirectory($record->getFileDirectory()), report: false)),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListExports::route('/'),
        ];
    }
}
