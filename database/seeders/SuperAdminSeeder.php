<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('superadmin.email');
        $password = config('superadmin.password');

        if (!is_string($email) || $email === '' ||
            !is_string($password) || strlen($password) < 12) {
            throw new RuntimeException(
                'Set SUPERADMIN_EMAIL and a SUPERADMIN_PASSWORD of at least 12 characters in .env.'
            );
        }

        $user = User::firstOrNew(['email' => $email]);

        if (!$user->exists) {
            $user->password = Hash::make($password);
        }

        $user->first_name = config('superadmin.first_name', 'System');
        $user->last_name = config('superadmin.last_name', 'Administrator');
        $user->role = 'superadmin';
        $user->status = 'active';
        $user->save();
    }
}