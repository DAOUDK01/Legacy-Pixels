<?php

namespace App\Console\Commands;

use App\Domain\Admin\Retention;
use App\Models\Organization;
use App\Support\Ctx;
use Illuminate\Console\Command;

/** Temporary exports expire (specification section 16, proposed 24 hours): remove the expired export jobs. */
class ExportsPruneCommand extends Command
{
    protected $signature = 'exports:prune {--dry-run : Count expired exports without deleting them}';

    protected $description = 'Remove expired export jobs (exports under a retention hold are kept)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $deleted = 0;
        $held = 0;
        foreach (Organization::query()->orderBy('created_at')->get() as $org) {
            $result = Ctx::forOrganization($org, static fn () => Retention::pruneExpiredExports($dryRun));
            $deleted += $result['deleted'];
            $held += $result['held'];
        }
        $this->info(($dryRun ? 'Would prune ' : 'Pruned ')."$deleted expired export job(s); $held kept under hold.");

        return self::SUCCESS;
    }
}
