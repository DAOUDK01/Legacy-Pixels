<?php

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads the fictional demo organization into an EMPTY database and sets password hashes for its
 * accounts, for a demo deployment without an identity provider.
 *
 *   php artisan portal:seed-demo --passwords=storage/app/demo-accounts.json
 *
 * The JSON file maps lower-case e-mail => password HASH (bcrypt/argon), never a plain password, and
 * is deleted after use. Requires PORTAL_ALLOW_DEMO_SEED=true when APP_ENV=production.
 */
class SeedDemo extends Command
{
    protected $signature = 'portal:seed-demo {--passwords= : JSON file of email => password hash} {--keep-file : Do not delete the password file}';

    protected $description = 'Seed the demo organization and set demo account password hashes';

    public function handle(): int
    {
        if (app()->environment('production') && ! config('portal.allow_demo_seed')) {
            $this->error('Refusing to seed demo data: set PORTAL_ALLOW_DEMO_SEED=true for a demo deployment.');

            return self::FAILURE;
        }

        if (User::query()->withoutGlobalScopes()->exists()) {
            $this->warn('Users already exist; demo data is not reseeded.');
        } else {
            $this->call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
        }

        $file = $this->option('passwords');
        if (! $file) {
            return self::SUCCESS;
        }
        $path = str_starts_with($file, '/') || preg_match('/^[A-Za-z]:/', $file) ? $file : base_path($file);
        if (! is_file($path)) {
            $this->warn("Password file not found: $file");

            return self::SUCCESS;
        }
        $hashes = json_decode((string) file_get_contents($path), true);
        if (! is_array($hashes)) {
            $this->error('Password file is not valid JSON.');

            return self::FAILURE;
        }

        $updated = 0;
        DB::transaction(function () use ($hashes, &$updated) {
            foreach ($hashes as $email => $hash) {
                if (! is_string($hash) || ! preg_match('/^\$(2y|argon2id|argon2i)\$/', $hash)) {
                    $this->warn("Skipping $email: value is not a password hash.");

                    continue;
                }
                $updated += User::query()->withoutGlobalScopes()->where('email', strtolower((string) $email))
                    ->update(['password' => $hash, 'password_changed_at' => now(), 'failed_logins' => 0, 'locked_until' => null]);
            }
        });
        if (! $this->option('keep-file')) {
            @unlink($path);
        }
        $this->info("Set passwords for $updated account(s).");

        return self::SUCCESS;
    }
}
