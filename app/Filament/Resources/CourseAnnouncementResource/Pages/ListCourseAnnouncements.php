<?php

namespace App\Filament\Resources\CourseAnnouncementResource\Pages;

use App\Filament\Resources\CourseAnnouncementResource;
use Filament\Resources\Pages\ListRecords;

class ListCourseAnnouncements extends ListRecords
{
    protected static string $resource = CourseAnnouncementResource::class;

    protected ?string $subheading = 'Every "Notify people" sent from a course. Emails go out in the background.';
}
