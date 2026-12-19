<?php

namespace App\Console\Commands;

use App\Actions\SyncAdhesionFormPaymentStatus;
use App\Models\AidantAdhesionForm;
use Illuminate\Console\Command;

class SyncAdhesionPaymentStatuses extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:sync-adhesion-payment-statuses
                            {--dry-run : List the status changes without applying them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Align submitted adhesion statuses with their payments (completed once paid, pending_payment while the fee is unpaid)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $sync = new SyncAdhesionFormPaymentStatus;

        /** @var list<array{int, string, string}> $changes */
        $changes = [];

        AidantAdhesionForm::query()
            ->whereIn('status', [AidantAdhesionForm::STATUS_COMPLETED, AidantAdhesionForm::STATUS_PENDING_PAYMENT])
            ->whereHas('submission.payments')
            ->with('submission.formable')
            ->chunkById(200, function ($forms) use ($sync, $dryRun, &$changes): void {
                foreach ($forms as $form) {
                    $previousStatus = $form->status;
                    $resolvedStatus = $sync($form->submission, $dryRun);

                    if ($resolvedStatus !== null && $resolvedStatus !== $previousStatus) {
                        $changes[] = [$form->id, $previousStatus, $resolvedStatus];
                    }
                }
            });

        if ($changes === []) {
            $this->info('All adhesion statuses already match their payments.');

            return self::SUCCESS;
        }

        $this->table(['Form ID', 'From', 'To'], $changes);

        $summary = collect($changes)
            ->countBy(fn (array $change) => "{$change[1]} → {$change[2]}")
            ->map(fn (int $count, string $transition) => "{$transition}: {$count}")
            ->implode(', ');

        $this->info(($dryRun ? '[DRY RUN] Would change ' : 'Changed ').count($changes)." adhesion status(es) ({$summary}).");

        return self::SUCCESS;
    }
}
