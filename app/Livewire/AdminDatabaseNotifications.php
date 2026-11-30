<?php

namespace App\Livewire;

use Filament\Notifications\Livewire\DatabaseNotifications;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/** The admin bell, reading admin_notifications instead of the learners' notifications table. */
class AdminDatabaseNotifications extends DatabaseNotifications
{
    public function getNotificationsQuery(): Builder | Relation
    {
        /** @phpstan-ignore-next-line */
        return $this->getUser()->adminNotifications()->where('data->format', 'filament');
    }
}
