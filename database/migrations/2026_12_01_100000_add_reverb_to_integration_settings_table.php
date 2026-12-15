<?php

declare(strict_types=1);

use App\Models\IntegrationSetting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $defaults = [
            'broadcast_driver' => config('broadcasting.default') === 'reverb' ? 'reverb' : '',
            'reverb_app_id' => (string) (config('broadcasting.connections.reverb.app_id') ?: ''),
            'reverb_app_key' => (string) (config('broadcasting.connections.reverb.key') ?: ''),
            'reverb_app_secret' => (string) (config('broadcasting.connections.reverb.secret') ?: ''),
            'reverb_host' => (string) (config('broadcasting.connections.reverb.options.host') ?: ''),
            'reverb_port' => (string) (config('broadcasting.connections.reverb.options.port') ?: '443'),
            'reverb_scheme' => (string) (config('broadcasting.connections.reverb.options.scheme') ?: 'https'),
        ];

        foreach ($defaults as $key => $value) {
            IntegrationSetting::firstOrCreate(
                ['key' => $key],
                ['value' => $value, 'section' => 'Reverb']
            );
        }
    }

    public function down(): void
    {
        IntegrationSetting::where('section', 'Reverb')->delete();
    }
};
