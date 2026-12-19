<?php

namespace App\Console\Commands;

use App\Actions\SyncAdhesionMembership;
use App\Models\AidantAdhesionForm;
use App\Models\Member;
use App\Models\Membership;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillMemberships extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:backfill-memberships
                            {--dry-run : Compute the members and memberships, print the totals, then roll everything back}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create members and yearly memberships from existing completed adhesion forms';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $sync = new SyncAdhesionMembership;

        DB::beginTransaction();

        try {
            AidantAdhesionForm::query()
                ->where('status', AidantAdhesionForm::STATUS_COMPLETED)
                ->orderBy('id')
                ->chunkById(200, function ($forms) use ($sync): void {
                    foreach ($forms as $form) {
                        $sync($form);
                    }
                });

            $this->printSummary($dryRun);
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        if ($dryRun) {
            DB::rollBack();
            $this->warn('[DRY RUN] Nothing was saved.');
        } else {
            DB::commit();
            $this->info('Members and memberships saved.');
        }

        return self::SUCCESS;
    }

    private function printSummary(bool $dryRun): void
    {
        $completedForms = AidantAdhesionForm::query()->where('status', AidantAdhesionForm::STATUS_COMPLETED)->count();
        $linkedForms = AidantAdhesionForm::query()->whereNotNull('member_id')->count();
        $membersWithSeveralForms = Member::query()->has('adhesionForms', '>', 1)->count();
        $sharedEmails = Member::query()
            ->select('email')
            ->groupBy('email')
            ->havingRaw('count(*) > 1')
            ->get()
            ->count();

        $this->info(($dryRun ? '[DRY RUN] ' : '').'Backfill summary');

        $this->table(['Metric', 'Count'], [
            ['Completed adhesion forms', $completedForms],
            ['Forms linked to a member', $linkedForms],
            ['Members', Member::query()->count()],
            ['Members with several forms', $membersWithSeveralForms],
            ['Emails shared by several members', $sharedEmails],
        ]);

        $this->table(
            ['Year', 'Memberships', 'Paid', 'Amount paid (EUR)'],
            Membership::query()
                ->selectRaw('year, count(*) as memberships, count(payment_id) as paid, sum(amount_paid_cents) as amount_paid_cents')
                ->groupBy('year')
                ->orderBy('year')
                ->get()
                ->map(fn (Membership $membership) => [
                    $membership->year,
                    $membership->memberships,
                    $membership->paid,
                    number_format($membership->amount_paid_cents / 100, 2, ',', ' '),
                ])
                ->all(),
        );
    }
}
