<?php

namespace App\Policies;

use App\Models\Specialty;
use App\Models\User;

class SpecialtyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(['medic', 'admin']);
    }

    public function view(User $user, Specialty $specialty): bool
    {
        return (int) $user->id === (int) $specialty->user_id || $user->hasRole('admin');
    }

    public function create(User $user): bool
    {
        return $user->hasRole(['medic', 'admin']);
    }

    public function update(User $user, Specialty $specialty): bool
    {
        return (int) $user->id === (int) $specialty->user_id || $user->hasRole('admin');
    }

    public function delete(User $user, Specialty $specialty): bool
    {
        return (int) $user->id === (int) $specialty->user_id || $user->hasRole('admin');
    }
}
