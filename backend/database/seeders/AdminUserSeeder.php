<?php

namespace Database\Seeders;

use App\Models\AdminUser;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * First super admin, from ASHLAB_ADMIN_EMAIL (and optional ASHLAB_ADMIN_NAME / ASHLAB_ADMIN_PASSWORD).
 * Idempotent: does nothing if that admin exists. A generated password is printed once.
 * Two-factor authentication is enrolled at first sign-in on /admin.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolesSeeder::class);
        $email = strtolower(trim((string) env('ASHLAB_ADMIN_EMAIL', '')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->command?->warn('AdminUserSeeder: set ASHLAB_ADMIN_EMAIL to create the first admin. Skipped.');

            return;
        }
        if (AdminUser::where('email', $email)->exists()) {
            $this->command?->info("AdminUserSeeder: admin {$email} already exists. Skipped.");

            return;
        }
        $given = (string) env('ASHLAB_ADMIN_PASSWORD', '');
        if ($given !== '' && strlen($given) < 12) {
            $this->command?->error('AdminUserSeeder: ASHLAB_ADMIN_PASSWORD must be at least 12 characters. Skipped.');

            return;
        }
        $password = $given !== '' ? $given : Str::password(24);
        $admin = AdminUser::create(['name' => (string) env('ASHLAB_ADMIN_NAME', 'Administrator'), 'email' => $email, 'password' => $password]);
        $admin->assignRole('super_admin');
        $this->command?->info("AdminUserSeeder: created super admin {$email}.");
        if ($given === '') {
            $this->command?->line("Password (shown once): {$password}");
        }
        $this->command?->line('Sign in at /admin and enrol an authenticator app on first sign-in.');
    }
}
