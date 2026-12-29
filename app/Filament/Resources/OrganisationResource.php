<?php

namespace App\Filament\Resources;

use App\Filament\Resources\OrganisationResource\Pages;
use App\Models\Organisation;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class OrganisationResource extends Resource
{
    protected static ?string $model = Organisation::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationLabel = 'Organisations (Hosts)';

    protected static ?string $modelLabel = 'Organisation';

    protected static ?string $pluralModelLabel = 'Organisations';

    protected static ?string $navigationGroup = 'User Management';

    public static function canViewAny(): bool
    {
        return Auth::user()?->isAdmin() ?? false;
    }

    public static function canCreate(): bool
    {
        return Auth::user()?->isAdmin() ?? false;
    }

    public static function canEdit($record): bool
    {
        return Auth::user()?->isAdmin() ?? false;
    }

    public static function canDelete($record): bool
    {
        return Auth::user()?->isAdmin() ?? false;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Host contact account')
                    ->description('Creates the login this organisation uses to post internship slots. This is not a Partner (funder) account.')
                    ->schema([
                        Forms\Components\TextInput::make('contact_name')
                            ->label('Contact name')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('contact_email')
                            ->label('Contact email')
                            ->email()
                            ->required()
                            ->unique(table: 'users', column: 'email'),
                        Forms\Components\TextInput::make('contact_password')
                            ->label('Password')
                            ->password()
                            ->revealable()
                            ->required()
                            ->minLength(8),
                    ])
                    ->columns(2)
                    ->visibleOn('create'),
                Forms\Components\Section::make('Organisation')
                    ->description('Companies that host interns / post apprenticeship slots.')
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('description')
                            ->rows(3)
                            ->columnSpanFull(),
                        Forms\Components\Select::make('organisation_type')
                            ->label('Type')
                            ->options(Organisation::TYPES),
                        Forms\Components\TextInput::make('sector'),
                        \App\Filament\Support\RegionFields::select('The website this organisation belongs to.'),
                        Forms\Components\TextInput::make('country')
                            ->default(fn () => \App\Support\Region::scope() === \App\Support\Region::UK ? 'United Kingdom' : 'Nigeria')
                            ->required(),
                        Forms\Components\TextInput::make('state'),
                        Forms\Components\TextInput::make('lga'),
                        Forms\Components\TextInput::make('city')
                            ->helperText('For organisations outside Nigeria'),
                        Forms\Components\TextInput::make('website'),
                        Forms\Components\TextInput::make('phone'),
                        Forms\Components\Textarea::make('talent_needs')
                            ->label('Talent they need')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])->columns(2),
                Forms\Components\Section::make('Approval')
                    ->schema([
                        Forms\Components\Toggle::make('is_approved')
                            ->label('Approved to post internship slots')
                            ->live()
                            ->afterStateUpdated(fn ($state, callable $set) => $set('approved_at', $state ? now() : null)),
                        Forms\Components\DateTimePicker::make('approved_at')
                            ->disabled()
                            ->dehydrated(),
                    ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('user.name')
                    ->label('Contact')
                    ->searchable(),
                Tables\Columns\TextColumn::make('user.email')
                    ->label('Email')
                    ->searchable(),
                Tables\Columns\TextColumn::make('sector')
                    ->searchable(),
                Tables\Columns\TextColumn::make('organisation_type')
                    ->label('Type')
                    ->formatStateUsing(fn (?string $state) => Organisation::TYPES[$state] ?? $state)
                    ->toggleable(),
                \App\Filament\Support\RegionFields::column(),
                Tables\Columns\TextColumn::make('country')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('state')
                    ->searchable(),
                Tables\Columns\IconColumn::make('is_approved')
                    ->boolean(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Registered')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_approved'),
                Tables\Filters\SelectFilter::make('organisation_type')
                    ->label('Type')
                    ->options(Organisation::TYPES),
                Tables\Filters\Filter::make('outside_nigeria')
                    ->label('Outside Nigeria')
                    ->query(fn ($query) => $query->where('country', '!=', 'Nigeria')),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (Organisation $record) => !$record->is_approved)
                    ->requiresConfirmation()
                    ->action(function (Organisation $record) {
                        $record->update([
                            'is_approved' => true,
                            'approved_at' => now(),
                            'approved_by' => Auth::id(),
                        ]);

                        // Let the organisation know they can now post openings
                        if ($email = $record->user?->email) {
                            try {
                                $portal = rtrim((string) config('services.frontend.url'), '/') . '/org/slots';
                                \Illuminate\Support\Facades\Mail::raw(
                                    "Hello {$record->user->name},\n\n{$record->name} has been approved on Agrisiti Academy. "
                                    . "You can now post jobs and placements and review trained candidates:\n{$portal}\n\nThe Agrisiti team",
                                    fn ($m) => $m->to($email)->subject('Your organisation is approved on Agrisiti Academy')
                                );
                            } catch (\Throwable $e) {
                                \Illuminate\Support\Facades\Log::warning('Organisation approval email failed', ['id' => $record->id, 'error' => $e->getMessage()]);
                            }
                        }

                        Notification::make()
                            ->title("{$record->name} approved")
                            ->success()
                            ->send();
                    }),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrganisations::route('/'),
            'create' => Pages\CreateOrganisation::route('/create'),
            'edit' => Pages\EditOrganisation::route('/{record}/edit'),
        ];
    }
}
