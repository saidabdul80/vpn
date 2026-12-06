<?php

namespace App\Console\Commands;

use App\Models\AdminUser;
use Database\Seeders\RolesSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreateAdmin extends Command
{
    protected $signature = 'ashlab:admin {email} {--name=Administrator} {--role=super_admin}';

    protected $description = 'Create an admin user (prints a generated password once; MFA is enrolled at first login)';

    public function handle(): int
    {
        if (! array_key_exists($this->option('role'), RolesSeeder::ROLES)) {
            $this->error('Unknown role. Use: '.implode(', ', array_keys(RolesSeeder::ROLES)));

            return self::FAILURE;
        }
        $this->callSilently('db:seed', ['--class' => RolesSeeder::class, '--force' => true]);
        $email = strtolower($this->argument('email'));
        if (AdminUser::where('email', $email)->exists()) {
            $this->error('Admin already exists.');

            return self::FAILURE;
        }
        $password = Str::password(24);
        $admin = AdminUser::create(['name' => $this->option('name'), 'email' => $email, 'password' => $password]);
        $admin->assignRole($this->option('role'));
        $this->info("Admin created: $email ({$this->option('role')})");
        $this->line("Password (shown once): $password");
        $this->line('At first login you must enrol an authenticator app (POST /api/admin/v1/mfa/setup).');

        return self::SUCCESS;
    }
}
