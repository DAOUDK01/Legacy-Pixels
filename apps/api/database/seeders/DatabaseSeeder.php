<?php

namespace Database\Seeders;

use App\Support\Rbac;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Always sync the role/permission catalogue. The demo organization is only seeded outside
     * production; a real deployment starts with `php artisan portal:bootstrap-owner`.
     */
    public function run(): void
    {
        Rbac::sync();

        if (! app()->environment('production')) {
            $this->call(DemoSeeder::class);
        }
    }
}
