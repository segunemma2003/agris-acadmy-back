<?php

namespace App\Policies;

use App\Models\User;
use Filament\Actions\Exports\Models\Export;

/** Admins see and download every export; others only their own. */
class ExportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'admin';
    }

    public function view(User $user, Export $export): bool
    {
        return $user->role === 'admin' || $export->user_id === $user->id;
    }

    public function delete(User $user, Export $export): bool
    {
        return $user->role === 'admin';
    }
}
