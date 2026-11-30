<?php

namespace App\Livewire;

use Filament\Livewire\DatabaseNotifications;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The admin bell. Filament's built-in bell reads $user->notifications(), which
 * in this app is the learners' own notifications table; this one reads
 * admin_notifications. Rendered in the top bar from AdminPanelProvider.
 */
class AdminDatabaseNotifications extends DatabaseNotifications
{
    public function getNotificationsQuery(): Builder | Relation
    {
        /** @phpstan-ignore-next-line */
        return $this->getUser()->adminNotifications()->where('data->format', 'filament');
    }
}
