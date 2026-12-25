<?php

namespace App\Console\Commands;

use App\Actions\ReleasePayment;
use App\Models\Payment;
use Illuminate\Console\Command;

class ReleasePayments extends Command
{
    /** Authorisations have expired by then, so there is nothing left to cancel. */
    private const MAX_AGE_DAYS = 30;

    protected $signature = 'payments:release';

    protected $description = 'Cancel again the authorised payments that could not be cancelled when they were given up';

    public function handle(ReleasePayment $releasePayment): int
    {
        $payments = Payment::query()
            ->awaitingRelease()
            ->where('created_at', '>=', now()->subDays(self::MAX_AGE_DAYS))
            ->get()
            ->each(fn (Payment $payment) => $releasePayment($payment));

        $remaining = $payments->where('status', 'pending')->count();

        $this->info(sprintf('%d payment(s) released, %d still to release.', $payments->count() - $remaining, $remaining));

        return self::SUCCESS;
    }
}
