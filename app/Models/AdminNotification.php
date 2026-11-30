<?php

namespace App\Models;

use Illuminate\Notifications\DatabaseNotification;

/** Admin-panel notifications (Laravel's database channel) — see admin_notifications migration. */
class AdminNotification extends DatabaseNotification
{
    protected $table = 'admin_notifications';
}
