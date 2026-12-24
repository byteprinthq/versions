<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('versions_changes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->string('kind', 10);
            $table->string('status', 10);
            $table->string('step', 10);
            $table->json('steps');
            $table->unsignedTinyInteger('percent');
            $table->unsignedInteger('tick');
            $table->json('from');
            $table->json('to');
            $table->json('data');
            $table->string('note', 40)->nullable();
            $table->boolean('kept');
            $table->boolean('cancel');
            $table->timestamps();
            $table->timestamp('finished_at')->nullable();
            $table->index(['server_id', 'status']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('versions_changes');
    }
};
