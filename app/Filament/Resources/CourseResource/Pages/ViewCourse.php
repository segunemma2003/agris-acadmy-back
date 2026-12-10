<?php

namespace App\Filament\Resources\CourseResource\Pages;

use App\Filament\Resources\CourseResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

/**
 * Course details, with tabs below to add and manage its modules, resources,
 * reviews, enrollments and assignments.
 */
class ViewCourse extends ViewRecord
{
    protected static string $resource = CourseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \App\Filament\Actions\NotifyCourseAudience::pageAction(),
            Actions\EditAction::make(),
        ];
    }
}
