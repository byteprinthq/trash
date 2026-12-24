<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trash_items', function (Blueprint $table): void {
            // What the plan of the server said when the thing was deleted: the end it has, and the room of the trash in bytes (0: none).
            $table->timestamp('until')->nullable();
            $table->unsignedBigInteger('plan_room')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('trash_items', function (Blueprint $table): void {
            $table->dropColumn(['until', 'plan_room']);
        });
    }
};
