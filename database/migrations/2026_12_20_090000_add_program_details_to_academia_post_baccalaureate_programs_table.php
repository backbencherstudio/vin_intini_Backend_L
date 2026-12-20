<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the program is, for example "MS in Biomedical Sciences". The website shows it
     * under the institution name.
     */
    public function up(): void
    {
        Schema::table('academia_post_baccalaureate_programs', function (Blueprint $table): void {
            $table->string('program_details')->nullable()->after('program_name');
        });
    }

    public function down(): void
    {
        Schema::table('academia_post_baccalaureate_programs', function (Blueprint $table): void {
            $table->dropColumn('program_details');
        });
    }
};
