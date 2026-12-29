<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CourseResource\Pages;
use App\Filament\Resources\CourseResource\RelationManagers;
use App\Models\Category;
use App\Models\Course;
use App\Models\User;
use App\Filament\Support\RegionFields;
use App\Support\Region;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class CourseResource extends Resource
{
    protected static ?string $model = Course::class;

    protected static ?string $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?string $navigationGroup = 'Course Management';

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return parent::canEdit($record) && Region::canManage($record);
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return parent::canDelete($record) && Region::canManage($record);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Basic Information')
                    ->schema([
                        RegionFields::select('The website this course appears on. "All regions" shows it on both.')
                            ->afterStateUpdated(function (callable $set) {
                                $set('tutor_id', null);
                                $set('tutors', []);
                            }),
                        Forms\Components\Select::make('category_id')
                            ->label('Category')
                            ->relationship('category', 'name')
                            ->required()
                            ->searchable()
                            ->preload(),
                        Forms\Components\Select::make('tutor_id')
                            ->label('Primary Tutor')
                            ->relationship('tutor', 'name', fn ($query, Forms\Get $get) => RegionFields::tutors($query, $get('region')))
                            ->required()
                            ->searchable()
                            ->preload()
                            ->helperText('Primary tutor for backward compatibility'),
                        Forms\Components\Select::make('tutors')
                            ->label('Additional Tutors')
                            ->relationship('tutors', 'name', fn ($query, Forms\Get $get) => RegionFields::tutors($query, $get('region')))
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->helperText('Select multiple tutors for this course'),
                        Forms\Components\TextInput::make('title')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (string $context, $state, callable $set) => $context === 'create' ? $set('slug', Str::slug($state)) : null),
                        Forms\Components\TextInput::make('slug')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        Forms\Components\Textarea::make('short_description')
                            ->rows(2)
                            ->maxLength(500)
                            ->columnSpanFull(),
                        Forms\Components\RichEditor::make('description')
                            ->required()
                            ->columnSpanFull(),
                    ])->columns(2),
                Forms\Components\Section::make('Course Details')
                    ->schema([
                        Forms\Components\Repeater::make('what_you_will_learn')
                            ->label('What You Will Learn')
                            ->schema([
                                Forms\Components\TextInput::make('item')
                                    ->required(),
                            ])
                            ->defaultItems(3)
                            ->columnSpanFull(),
                        Forms\Components\Repeater::make('what_you_will_get')
                            ->label('What You Will Get')
                            ->schema([
                                Forms\Components\TextInput::make('item')
                                    ->required(),
                            ])
                            ->defaultItems(3)
                            ->columnSpanFull(),
                        Forms\Components\FileUpload::make('image')

                            ->disk('public')
                            ->visibility('public')
                            ->directory('courses')
                            ->maxSize(2048) // 2MB
                            ->imageResizeMode('cover')
                            ->imageCropAspectRatio('16:9')
                            ->imageResizeTargetWidth('1920')
                            ->imageResizeTargetHeight('1080')
                            ->preserveFilenames()
                            ->imagePreviewHeight('250')
                            ->loadingIndicatorPosition('left')
                            ->panelAspectRatio('16:9')
                            ->helperText('Recommended: 1920×1080px (16:9). Max 2MB. Works for mobile, desktop, and web.')
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('preview_video_url')
                            ->label('Preview Video URL')
                            ->url()
                            ->maxLength(500)
                            ->helperText('URL to the course preview video')
                            ->columnSpanFull(),
                        Forms\Components\RichEditor::make('about')
                            ->label('About This Course')
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('requirements')
                            ->label('Requirements')
                            ->rows(3)
                            ->helperText('What students need before taking this course')
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('what_to_expect')
                            ->label('What to Expect')
                            ->rows(3)
                            ->helperText('What students can expect from this course')
                            ->columnSpanFull(),
                        Forms\Components\Toggle::make('certificate_included')
                            ->label('Certificate Included')
                            ->default(false)
                            ->live(),
                        Forms\Components\Select::make('certificate_template_id')
                            ->label('Certificate Template')
                            ->relationship('certificateTemplate', 'name')
                            ->searchable()
                            ->preload()
                            ->visible(fn (Forms\Get $get) => $get('certificate_included'))
                            ->helperText('Template used when generating certificates for participants of this course. Defaults to the default template if left empty.'),
                        Forms\Components\TagsInput::make('tags')
                            ->columnSpanFull(),
                        Forms\Components\Repeater::make('course_information')
                            ->label('Course Information')
                            ->schema([
                                Forms\Components\TextInput::make('key')
                                    ->label('Label')
                                    ->required(),
                                Forms\Components\Textarea::make('value')
                                    ->label('Value')
                                    ->required(),
                            ])
                            ->defaultItems(2)
                            ->columnSpanFull(),
                    ])->columns(2),
                Forms\Components\Section::make('Pricing & Settings')
                    ->schema([
                        Forms\Components\TextInput::make('price')
                            ->numeric()
                            ->prefix(fn (Forms\Get $get) => RegionFields::currency($get('region')))
                            ->default(0),
                        Forms\Components\Toggle::make('is_free')
                            ->default(false),
                        Forms\Components\TextInput::make('duration_minutes')
                            ->label('Duration (minutes)')
                            ->numeric()
                            ->default(0),
                        Forms\Components\Select::make('level')
                            ->options([
                                'beginner' => 'Beginner',
                                'intermediate' => 'Intermediate',
                                'advanced' => 'Advanced',
                            ])
                            ->default('beginner'),
                        Forms\Components\TextInput::make('language')
                            ->default('English')
                            ->maxLength(255),
                        Forms\Components\TextInput::make('materials_count')
                            ->label('Number of Materials')
                            ->numeric()
                            ->default(0),
                    ])->columns(3),
                Forms\Components\Section::make('Status')
                    ->schema([
                        Forms\Components\Toggle::make('is_published')
                            ->default(false),
                        Forms\Components\Toggle::make('is_featured')
                            ->default(false),
                        Forms\Components\Toggle::make('is_staff_only')
                            ->label('Staff only')
                            ->helperText('Hidden from the public. Only staff (users marked "Is staff", plus admins, tutors and facilitators) can see and enroll.')
                            ->default(false),
                    ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('image')
                    ->circular(),
                Tables\Columns\TextColumn::make('title')
                    ->searchable()
                    ->sortable(),
                RegionFields::column(),
                Tables\Columns\TextColumn::make('category.name')
                    ->sortable(),
                Tables\Columns\TextColumn::make('tutor.name')
                    ->label('Tutor')
                    ->sortable(),
                Tables\Columns\TextColumn::make('enrollment_count')
                    ->label('Enrollments')
                    ->sortable(),
                Tables\Columns\TextColumn::make('rating')
                    ->numeric(decimalPlaces: 1)
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_published')
                    ->boolean(),
                Tables\Columns\IconColumn::make('is_featured')
                    ->boolean(),
                Tables\Columns\IconColumn::make('is_staff_only')
                    ->label('Staff only')
                    ->boolean(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category_id')
                    ->label('Category')
                    ->relationship('category', 'name'),
                Tables\Filters\SelectFilter::make('tutor_id')
                    ->label('Tutor')
                    ->relationship('tutor', 'name'),
                Tables\Filters\TernaryFilter::make('is_published')
                    ->label('Published'),
                Tables\Filters\TernaryFilter::make('is_featured')
                    ->label('Featured'),
                Tables\Filters\TernaryFilter::make('is_staff_only')
                    ->label('Staff only'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->label('View & manage content'),
                \App\Filament\Actions\NotifyCourseAudience::tableAction(),
                Tables\Actions\Action::make('enrollments')
                    ->label('Enrollments')
                    ->icon('heroicon-o-user-group')
                    ->color('info')
                    ->url(fn (\App\Models\Course $record): string => static::getUrl('edit', ['record' => $record]) . '?activeRelationManager=3')
                    ->tooltip('View enrolled participants and generate certificates'),
                Tables\Actions\Action::make('transferOwnership')
                    ->visible(fn (Course $record) => Region::canManage($record))
                    ->label('Transfer ownership')
                    ->icon('heroicon-o-arrow-right-circle')
                    ->color('warning')
                    ->form([
                        Forms\Components\Select::make('tutor_id')
                            ->label('New primary tutor')
                            ->options(
                                fn (Course $record) => RegionFields::tutors(User::query(), $record->region)
                                    ->where('is_active', true)
                                    ->orderBy('name')
                                    ->pluck('name', 'id')
                            )
                            ->required()
                            ->searchable()
                            ->helperText('Platform admins can move this course to another tutor.'),
                        Forms\Components\Toggle::make('clear_co_tutors')
                            ->label('Remove all co-tutors')
                            ->default(false)
                            ->helperText('If off, the previous primary tutor becomes a co-tutor.'),
                    ])
                    ->requiresConfirmation()
                    ->modalHeading('Transfer course ownership')
                    ->modalDescription('The selected tutor will become the primary owner. They will see this course in their tutor panel; others will lose access unless they remain co-tutors.')
                    ->action(function (Course $record, array $data) {
                        $newTutorId = (int) $data['tutor_id'];
                        if ($newTutorId === (int) $record->tutor_id) {
                            \Filament\Notifications\Notification::make()
                                ->title('Already owned by this tutor')
                                ->warning()
                                ->send();

                            return;
                        }

                        $record->transferOwnershipTo(
                            $newTutorId,
                            (bool) ($data['clear_co_tutors'] ?? false)
                        );

                        \Filament\Notifications\Notification::make()
                            ->title('Ownership transferred')
                            ->body('Primary tutor updated successfully.')
                            ->success()
                            ->send();
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ModulesRelationManager::class,
            RelationManagers\ResourcesRelationManager::class,
            RelationManagers\ReviewsRelationManager::class,
            RelationManagers\EnrollmentsRelationManager::class,
            // Keep last: the "Enrollments" table action links to tab index 3.
            RelationManagers\AssignmentsRelationManager::class,
            \App\Filament\Shared\RelationManagers\VrContentRelationManager::class,
            \App\Filament\Shared\RelationManagers\DiyContentRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCourses::route('/'),
            'create' => Pages\CreateCourse::route('/create'),
            'view' => Pages\ViewCourse::route('/{record}'),
            'edit' => Pages\EditCourse::route('/{record}/edit'),
        ];
    }
}



