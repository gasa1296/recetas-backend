<?php

namespace App\Policies;

use App\Models\Room;
use App\Models\User;

class RoomPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(['medic', 'admin']);
    }

    public function view(User $user, Room $room): bool
    {
        return (int) $user->id === (int) $room->user_id || $user->hasRole('admin');
    }

    public function create(User $user): bool
    {
        return $user->hasRole(['medic', 'admin']);
    }

    public function update(User $user, Room $room): bool
    {
        return (int) $user->id === (int) $room->user_id || $user->hasRole('admin');
    }

    public function delete(User $user, Room $room): bool
    {
        return (int) $user->id === (int) $room->user_id || $user->hasRole('admin');
    }
}
