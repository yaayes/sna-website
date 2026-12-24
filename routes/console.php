<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('payments:release')->daily();
Schedule::command('app:prune-aidant-adhesion-drafts')->daily();
Schedule::command('app:prune-stale-pending-form-records')->daily();
// Only renewals: the other forms let people pay again while a first payment awaits its capture.
Schedule::command('payments:capture-authorised --renewals')->hourly()->withoutOverlapping();
