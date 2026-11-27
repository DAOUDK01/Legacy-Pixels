<?php

namespace App\Console\Commands;

use App\Domain\Admin\Retention;
use App\Models\Organization;
use App\Support\Ctx;
use Illuminate\Console\Command;

/**
 * Daily retention job (specification sections 11, 19, 29). BLOCKED until the owner has approved a
 * RETENTION policy. Checks holds, purges what the approved periods make eligible, tombstones metadata
 * and records one retention run per category.
 */
class RetentionRunCommand extends Command
{
    protected $signature = 'retention:run {--dry-run : Report what would be purged without deleting or recording anything}';

    protected $description = 'Apply the approved retention policy: purge expired screenshots, raw activity events, exports and idempotency keys (holds are honoured)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $exit = self::SUCCESS;

        foreach (Organization::query()->orderBy('created_at')->get() as $org) {
            $result = Ctx::forOrganization($org, static fn () => Retention::run($dryRun));

            if ($result['status'] === 'BLOCKED') {
                $this->warn("[{$org->name}] BLOCKED: ".Retention::BLOCKED_REASON);
                $exit = self::FAILURE;

                continue;
            }
            $this->info("[{$org->name}] retention policy v{$result['policyVersion']}".($dryRun ? ' (dry run — nothing deleted)' : ''));
            $this->table(['Category', 'Eligible', 'Deleted', 'Held', 'Failed'], array_map(
                static fn (array $c) => [$c['category'], $c['eligible'], $c['deleted'], $c['held'], $c['failed']],
                $result['categories'],
            ));
            if ($result['status'] === 'FAILED') {
                $this->error("[{$org->name}] some deletions failed and will be retried by the next run.");
                $exit = self::FAILURE;
            }
        }

        return $exit;
    }
}
