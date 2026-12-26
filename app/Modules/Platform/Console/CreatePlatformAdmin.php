<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Models\PlatformAdmin;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

class CreatePlatformAdmin extends Command
{
    protected $signature = 'platform:admin {--name=} {--email=}';

    protected $description = 'Create a platform super admin. The password is asked for, never passed as an option';

    public function handle(TenantContext $context): int
    {
        $data = [
            'name' => $this->option('name') ?: text('Name', required: true),
            'email' => mb_strtolower($this->option('email') ?: text('Email', required: true)),
            'password' => password('Password', required: true),
        ];
        $validator = Validator::make($data, [
            'name' => ['required', 'max:120'],
            'email' => ['required', 'email:rfc', 'unique:platform_admins'],
            'password' => [Password::defaults()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $context->runAsPlatform(fn () => PlatformAdmin::create($data));
        $this->info('Created. Sign in at '.route('platform.login'));

        return self::SUCCESS;
    }
}
