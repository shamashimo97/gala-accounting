<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

class CreateAdmin extends Command
{
    protected $signature = 'gala:create-admin {--name=} {--email=}';

    protected $description = 'Create a super admin (used once to bootstrap an invite-only install)';

    public function handle(): int
    {
        $name = $this->option('name') ?: text('Full name', required: true);
        $email = Str::lower($this->option('email') ?: text('Email', required: true));
        $password = password('Password (min 12 chars, mixed case, a number)', required: true);

        $validator = Validator::make(compact('name', 'email', 'password'), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', Password::defaults()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = new User(['name' => $name, 'email' => $email, 'password' => $password, 'role' => Role::SuperAdmin]);
        $user->email_verified_at = now();
        $user->save();

        $this->info("Super admin {$email} created. They must set up two-factor authentication at first login.");

        return self::SUCCESS;
    }
}
