<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Industries Shared Across Both Networks
    |--------------------------------------------------------------------------
    |
    | Products of these industry types are listed once and shown on the
    | Psychology AND the Neuroscience pages, with one set of sections and
    | categories (those of the canonical network below). The Pro intake form
    | no longer asks for a network for them.
    |
    | To split an industry again, remove it from this list and deploy. Nothing
    | is deleted while it is shared: the other network's sections stay in the
    | database, and every product keeps its own network_type (shared products
    | are stored with the canonical network).
    |
    */
    'shared_across_networks' => ['psychotropics'],

    'shared_canonical_network' => 'psychology',
];
