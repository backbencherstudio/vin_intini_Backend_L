<?php

declare(strict_types=1);

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        // `/` redirects to the welcome page (routes/web.php).
        $this->get('/')->assertRedirect('/welcome');

        $this->get('/welcome')->assertOk();
    }
}
