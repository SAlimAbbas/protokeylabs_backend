<?php

use App\Models\AdminUser;
use App\Models\CustomOrderRequest;
use App\Models\User;
use App\Services\CurrencyRateService;
use App\Services\OrderService;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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

Artisan::command('app:verify-existing-users {--before= : ISO datetime cutoff (required)} {--emails-file= : Path to file containing reviewed emails (one per line)} {--force-password-reset : Invalidate passwords so accounts must reset before password sign-in}', function () {
    $beforeOpt = (string) $this->option('before');
    $emailsFile = $this->option('emails-file');
    $forceReset = (bool) $this->option('force-password-reset');

    if ($beforeOpt === '') {
        $this->error('Refusing to run without --before=<datetime> cutoff.');
        return self::FAILURE;
    }

    if (empty($emailsFile) && !$forceReset) {
        $this->error('Refusing unconditional verification: provide either --emails-file=<path> or --force-password-reset.');
        return self::FAILURE;
    }

    try {
        $cutoff = Carbon::parse($beforeOpt);
    } catch (\Throwable $e) {
        $this->error("Invalid --before datetime: {$beforeOpt}");
        return self::FAILURE;
    }

    $query = User::whereNull('email_verified_at')
        ->where('created_at', '<=', $cutoff);

    if (!empty($emailsFile)) {
        if (!is_file((string) $emailsFile)) {
            $this->error("Emails file not found: {$emailsFile}");
            return self::FAILURE;
        }
        $allowedEmails = array_values(array_unique(array_filter(array_map(
            static fn (string $line): string => strtolower(trim($line)),
            file((string) $emailsFile, FILE_IGNORE_NEW_LINES) ?: []
        ))));
        if ($allowedEmails === []) {
            $this->warn('Emails file is empty; 0 accounts updated.');
            return self::SUCCESS;
        }
        $query->whereIn('email', $allowedEmails);
    }

    $count = 0;
    $query->chunkById(100, function ($users) use (&$count, $forceReset) {
        foreach ($users as $user) {
            $user->email_verified_at = now();
            if ($forceReset) {
                $user->password = Hash::make(Str::random(40));
                $user->remember_token = null;
                $user->auth_version = ((int) $user->auth_version) + 1;
                $user->tokens()->delete();
            }
            $user->save();
            $count++;
        }
    });

    $modeNote = $forceReset ? ' (with forced password reset)' : ' (reviewed email allowlist)';
    $this->info("Marked {$count} account(s) created on/before {$cutoff->toIso8601String()} as verified{$modeNote}.");
    return self::SUCCESS;
})->purpose('Safely verify legacy unverified customer accounts created before a cutoff date');

Artisan::command('app:migrate-custom-order-attachments', function () {
    $migratedRows = 0;
    $movedFiles = 0;

    CustomOrderRequest::whereNotNull('reference_images')->chunkById(100, function ($orders) use (&$migratedRows, &$movedFiles) {
        foreach ($orders as $order) {
            $images = is_array($order->reference_images) ? $order->reference_images : [];
            if ($images === []) {
                continue;
            }

            $changed = false;
            $updatedImages = [];

            foreach ($images as $entry) {
                if (!is_string($entry) || trim($entry) === '') {
                    continue;
                }

                $path = trim($entry);
                $urlPath = parse_url($path, PHP_URL_PATH);
                if (is_string($urlPath) && str_contains($urlPath, '/storage/custom-orders/')) {
                    $path = substr($urlPath, strpos($urlPath, '/storage/') + strlen('/storage/'));
                } else {
                    $path = ltrim($path, '/');
                    if (str_starts_with($path, 'storage/')) {
                        $path = substr($path, strlen('storage/'));
                    }
                }

                if (!str_starts_with($path, 'custom-orders/') || str_contains($path, '..')) {
                    $updatedImages[] = $entry;
                    continue;
                }

                if ($path !== $entry) {
                    $changed = true;
                }

                if (Storage::disk('public')->exists($path)) {
                    $sourceBytes = Storage::disk('public')->get($path);
                    $sourceSha = hash('sha256', (string) $sourceBytes);

                    if (!Storage::disk('local')->exists($path)) {
                        $written = Storage::disk('local')->put($path, $sourceBytes);
                        if ($written === false) {
                            $this->error("Failed writing private copy for {$path}; skipping delete and row update.");
                            continue 2;
                        }
                    }

                    $verified = Storage::disk('local')->exists($path)
                        && hash('sha256', (string) Storage::disk('local')->get($path)) === $sourceSha;

                    if (!$verified) {
                        $this->error("Private copy verification failed for {$path}; keeping public file intact.");
                        continue 2;
                    }

                    Storage::disk('public')->delete($path);
                    $movedFiles++;
                    $changed = true;
                }

                $updatedImages[] = $path;
            }

            if ($changed) {
                $order->reference_images = array_values($updatedImages);
                $order->save();
                $migratedRows++;
            }
        }
    });

    $this->info("Migrated {$migratedRows} custom order row(s) and moved {$movedFiles} attachment file(s) from public storage to private local storage.");
    return self::SUCCESS;
})->purpose('Move legacy public custom-order reference images onto private local disk and normalize DB paths');

Schedule::command('orders:expire-unpaid')->everyFiveMinutes();
Schedule::command('queue:work --stop-when-empty --tries=3 --timeout=60')->everyMinute()->withoutOverlapping();

Artisan::command('rates:refresh', function (CurrencyRateService $currencyRateService) {
    $res = $currencyRateService->refreshRates();
    if (!empty($res['updated'])) {
        $this->info("Refreshed {$res['count']} currency rate(s).");
        return self::SUCCESS;
    }
    $this->warn('Rate refresh did not update: ' . ($res['message'] ?? 'unknown reason'));
    return self::SUCCESS;
})->purpose('Refresh USD exchange rates from ExchangeRate API and cache results');

Schedule::command('rates:refresh')->everySixHours();
