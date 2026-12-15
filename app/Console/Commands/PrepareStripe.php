<?php

namespace App\Console\Commands;

use App\Services\Billing\StripeAccountPreparer;
use Illuminate\Console\Command;

/**
 * The same set-up that runs by itself when an admin saves a new Stripe secret key, on demand:
 * plans get a product and price in the current Stripe account, and the webhook is created.
 */
class PrepareStripe extends Command
{
    protected $signature = 'stripe:prepare {--quiet-admins : Do not send the result to the admins\' notifications}';

    protected $description = 'Set up the plans and the webhook in the Stripe account whose keys are saved in Settings';

    public function handle(StripeAccountPreparer $preparer): int
    {
        $result = $preparer->prepare(! $this->option('quiet-admins'));

        foreach ($result['plans'] as $line) {
            $this->line("  Plan  {$line}");
        }

        $this->line("  Webhook  {$result['webhook']}");

        foreach ($result['problems'] as $problem) {
            $this->error($problem);
        }

        if (! $result['ready']) {
            return self::FAILURE;
        }

        $this->info('Stripe is ready.');

        return self::SUCCESS;
    }
}
