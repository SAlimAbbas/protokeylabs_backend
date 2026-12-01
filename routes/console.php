<?php

use App\Models\AdminUser;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('orders:expire-unpaid', function (OrderService $orderService) {
    $count = $orderService->expireUnpaidOrders();
    $this->info("Expired {$count} unpaid order(s) and released reserved inventory.");
})->purpose('Cancel unpaid Razorpay orders older than 30 minutes and restore inventory');

Artisan::command('app:create-admin', function () {
    $name = $this->ask('Administrator name');
    $email = $this->ask('Administrator email');
    $password = $this->secret('Administrator password (min 12 chars)');
    $isSuper = $this->confirm('Grant super admin privileges?', true);

    $validator = Validator::make([
        'name' => $name,
        'email' => $email,
        'password' => $password,
    ], [
        'name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'email', 'unique:admin_users,email'],
        'password' => ['required', 'string', Password::min(12)->uncompromised()],
    ]);

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $error) {
            $this->error($error);
        }
        return self::FAILURE;
    }

    $admin = AdminUser::create([
        'name' => $name,
        'email' => $email,
        'password' => Hash::make($password),
        'is_super_admin' => $isSuper,
    ]);

    $this->info("Administrator [{$admin->email}] created successfully.");
    return self::SUCCESS;
})->purpose('Interactively create a production administrator user');

Artisan::command('app:verify-existing-users', function () {
    $updated = User::whereNull('email_verified_at')
        ->update(['email_verified_at' => now()]);

    $this->info("Marked {$updated} existing user account(s) as email-verified.");
    return self::SUCCESS;
})->purpose('One-off rollout helper: mark pre-existing customer accounts as email-verified');

Schedule::command('orders:expire-unpaid')->everyFiveMinutes();
