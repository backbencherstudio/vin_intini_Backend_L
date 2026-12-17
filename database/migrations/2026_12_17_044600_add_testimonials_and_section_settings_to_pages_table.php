<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Testimonies for the About Us / splash page, and per-section visibility
     * switches (for example {"team": false} hides Meet the Team on the website).
     */
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table): void {
            $table->json('testimonials')->nullable()->after('leading_institutions');
            $table->json('section_settings')->nullable()->after('testimonials');
        });
    }

    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table): void {
            $table->dropColumn(['testimonials', 'section_settings']);
        });
    }
};
