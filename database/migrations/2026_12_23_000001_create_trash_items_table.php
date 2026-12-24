<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trash_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            // The folder inside .trash. Everything deleted in one go from one folder shares it.
            $table->string('batch', 60);
            // Where it was, without a slash in front.
            $table->text('path');
            $table->string('name');
            $table->boolean('directory');
            // Empty while a folder is still being counted.
            $table->unsignedBigInteger('size')->nullable();
            // True when counting stopped early: the folder is at least this big.
            $table->boolean('more')->default(false);
            // Set while the node is still deleting it for good.
            $table->timestamp('removing_at')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            $table->timestamp('binned_at');
            $table->index(['server_id', 'binned_at']);
            $table->index(['server_id', 'batch']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trash_items');
    }
};
