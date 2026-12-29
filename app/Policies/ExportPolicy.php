<?php

namespace App\Policies;

use App\Models\User;
use App\Support\Region;
use Filament\Actions\Exports\Models\Export;

/** Superadmins see and download every export, regional admins those run in their region; others only their own. */
class ExportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'admin';
    }

    public function view(User $user, Export $export): bool
    {
        return $export->user_id === $user->id || $this->covers($user, $export);
    }

    public function delete(User $user, Export $export): bool
    {
        return $this->covers($user, $export);
    }

    private function covers(User $user, Export $export): bool
    {
        return $user->role === 'admin' && ($user->region === Region::ALL
            || User::withoutGlobalScopes()->whereKey($export->user_id)->value('region') === $user->region);
    }
}
