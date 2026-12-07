<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The people the MEAL Manager adds to a report template who neither fill nor
| review it (Rami's notes, 2026-12-04): they read it and its reports and hear
| about its changes; `can_comment` lets one also write in its comments.
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_template_watchers')) {
            Schema::create('report_template_watchers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('report_template_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->boolean('can_comment')->default(false);
                $table->timestamps();

                $table->unique(['report_template_id', 'user_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('report_template_watchers');
    }
};
