<?php

namespace Tests;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function actingAs(Authenticatable $user, $guard = null)
    {
        if ($user instanceof User
            && $user->roles()->count() === 0
            && Role::where('name', 'admin')->doesntExist()) {
            $medicRole = Role::findOrCreate('medic', 'web');
            $user->assignRole($medicRole);
        }

        return parent::actingAs($user, $guard);
    }
}
