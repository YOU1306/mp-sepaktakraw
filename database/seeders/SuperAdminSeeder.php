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
        $email = (string) config('bootstrap.super_admin.email');
        $password = (string) config('bootstrap.super_admin.password');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('SUPER_ADMIN_EMAIL must be a valid non-empty email address.');
        }

        if (strlen($password) < 12
            || ! preg_match('/[a-z]/', $password)
            || ! preg_match('/[A-Z]/', $password)
            || ! preg_match('/\d/', $password)
            || ! preg_match('/[^A-Za-z0-9]/', $password)) {
            throw new RuntimeException(
                'SUPER_ADMIN_PASSWORD must be at least 12 characters and contain upper-case, lower-case, number, and symbol characters.',
            );
        }

        $user = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'user_id' => (string) config('bootstrap.super_admin.user_id'),
                'name' => (string) config('bootstrap.super_admin.name'),
                'password' => Hash::make($password),
                'email_verified_at' => now(),
                'status' => User::STATUS_ACTIVE,
                'must_change_password' => true,
            ],
        );

        $user->syncRoles(['super-admin']);
    }
}
