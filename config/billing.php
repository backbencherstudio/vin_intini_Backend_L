<?php

return [
    // Days a member keeps access after a renewal payment fails, while the card is retried.
    'payment_grace_days' => (int) env('BILLING_PAYMENT_GRACE_DAYS', 3),

    // Dates in billing emails are shown in this zone (members are in the USA); stored times stay UTC.
    'display_timezone' => env('BILLING_DISPLAY_TIMEZONE', 'America/New_York'),
];
