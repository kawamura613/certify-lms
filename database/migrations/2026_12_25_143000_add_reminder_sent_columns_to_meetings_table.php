<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->timestamp('eve_reminder_sent_at')->nullable()->after('completed_at');
            $table->timestamp('one_hour_reminder_sent_at')->nullable()->after('eve_reminder_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->dropColumn(['eve_reminder_sent_at', 'one_hour_reminder_sent_at']);
        });
    }
};
