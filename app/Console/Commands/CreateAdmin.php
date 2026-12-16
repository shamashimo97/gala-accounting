<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

class CreateAdmin extends Command
{
    protected $signature = 'gala:create-admin {--name=} {--email=} {--link : Do not ask for a password; print a one-time link where the admin sets their own}';

    protected $description = 'Create a super admin (used once to bootstrap an invite-only install)';

    public function handle(): int
    {
        $name = $this->option('name') ?: text('Full name', required: true);
        $email = Str::lower($this->option('email') ?: text('Email', required: true));
        // --link is for servers where nothing can be typed in (Forge's command runner): the account gets a
        // random password nobody knows, and the person sets their own through the reset link.
        $link = (bool) $this->option('link');
        $password = $link ? Str::password(40) : password('Password (min 12 chars, mixed case, a number)', required: true);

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

        if ($link) {
            $this->info("Super admin {$email} created. Open this link within 60 minutes to set the password:");
            $this->line(route('password.reset', ['token' => PasswordBroker::broker()->createToken($user), 'email' => $email]));

            return self::SUCCESS;
        }

        $this->info("Super admin {$email} created.".(config('gala.require_two_factor') ? ' They must set up two-factor authentication at first login.' : ''));

        return self::SUCCESS;
    }
}
