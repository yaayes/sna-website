<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('payments:release')->daily();
Schedule::command('app:prune-aidant-adhesion-drafts')->daily();
Schedule::command('app:prune-stale-pending-form-records')->daily();
// Only renewals for now: the other forms may still have old payments that were never settled.
Schedule::command('payments:capture-authorised --renewals')->hourly()->withoutOverlapping();
