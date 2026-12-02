<?php

namespace App\Policies;

use App\Models\Examination;
use App\Models\User;

class ExaminationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(['medic', 'admin']);
    }

    public function view(User $user, Examination $examination): bool
    {
        return (int) $user->id === (int) $examination->user_id
            || (int) $user->id === (int) $examination->patient?->user_id
            || $user->hasRole('admin');
    }

    public function create(User $user): bool
    {
        return $user->hasRole(['medic', 'admin']);
    }

    public function update(User $user, Examination $examination): bool
    {
        return (int) $user->id === (int) $examination->user_id
            || (int) $user->id === (int) $examination->patient?->user_id
            || $user->hasRole('admin');
    }

    public function delete(User $user, Examination $examination): bool
    {
        return (int) $user->id === (int) $examination->user_id
            || (int) $user->id === (int) $examination->patient?->user_id
            || $user->hasRole('admin');
    }
}
