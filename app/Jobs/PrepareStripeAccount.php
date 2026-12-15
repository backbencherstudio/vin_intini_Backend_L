<?php

namespace App\Jobs;

use App\Services\Billing\StripeAccountPreparer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs after an admin saves a new Stripe secret key: see StripeAccountPreparer.
 */
class PrepareStripeAccount implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    /** Saving several keys at once queues it once. */
    public int $uniqueFor = 120;

    public function handle(StripeAccountPreparer $preparer): void
    {
        $preparer->prepare();
    }
}
