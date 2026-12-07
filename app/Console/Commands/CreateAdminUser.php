<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class CreateAdminUser extends Command
{
    protected $signature = 'make:admin {--name= : Name of admin user} {--email= : Email address} {--password= : Password}';
    protected $description = 'Create or promote an administrator user for the Stock Scanner';

    public function handle(): int
    {
        $name = $this->option('name') ?: $this->ask('Admin Name', 'Administrator');
        $email = $this->option('email') ?: $this->ask('Admin Email', 'admin@stockscanner.local');
        $password = $this->option('password') ?: $this->secret('Admin Password');

        if (empty($password)) {
            $this->error('Password cannot be empty.');
            return self::FAILURE;
        }

        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'is_admin' => true,
            ]
        );

        $this->info("Admin user [{$user->email}] successfully created/updated.");
        return self::SUCCESS;
    }
}
