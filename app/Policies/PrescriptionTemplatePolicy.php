<?php

namespace App\Policies;

use App\Models\PrescriptionTemplate;
use App\Models\User;

class PrescriptionTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(['medic', 'admin']);
    }

    public function view(User $user, PrescriptionTemplate $template): bool
    {
        return (int) $user->id === (int) $template->user_id || $user->hasRole('admin');
    }

    public function create(User $user): bool
    {
        return $user->hasRole(['medic', 'admin']);
    }

    public function update(User $user, PrescriptionTemplate $template): bool
    {
        return (int) $user->id === (int) $template->user_id || $user->hasRole('admin');
    }

    public function delete(User $user, PrescriptionTemplate $template): bool
    {
        return (int) $user->id === (int) $template->user_id || $user->hasRole('admin');
    }
}
