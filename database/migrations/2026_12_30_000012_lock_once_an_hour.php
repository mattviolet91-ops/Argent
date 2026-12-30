<?php

use App\Services\Settings;
use Illuminate\Database\Migrations\Migration;

/** Face ID (ou le code) une fois par heure au plus : les anciens réglages (15 minutes, verrou en quittant) sont oubliés. */
return new class extends Migration
{
    public function up(): void
    {
        app(Settings::class)->forget(['argent.lock_minutes', 'argent.lock_on_leave']);
    }

    public function down(): void {}
};
