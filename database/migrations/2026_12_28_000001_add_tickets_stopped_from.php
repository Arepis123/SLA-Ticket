<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // First day new tickets are refused, for one system or a whole client. Null means no stop is set.
        foreach (['companies', 'projects'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->date('tickets_stopped_from')->nullable()->after('is_active');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['companies', 'projects'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('tickets_stopped_from');
            });
        }
    }
};
