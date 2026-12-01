<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class AdminSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $email = env('ADMIN_EMAIL', 'admin@surisync.gov');
        $password = env('ADMIN_PASSWORD');

        if (! $password) {
            if (app()->isProduction()) {
                throw new \RuntimeException('ADMIN_PASSWORD must be set when running AdminSeeder in production.');
            }
            $password = 'password';
        }

        $user = User::firstOrNew(['email' => $email]);
        if (! $user->exists) {
            $user->first_name = 'Admin';
            $user->last_name = 'User';
            $user->password = $password;
        }
        $user->role = Role::ADMIN->value;
        $user->save();
    }
}
