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
    Schema::create('chat_questions', function (Blueprint $table) {
        $table->id();
        $table->string('shop');
        $table->text('question');
        $table->json('history')->nullable();
        $table->text('answer')->nullable();
        $table->string('status')->default('pending');
        $table->timestamps();
        $table->index('shop');
    });
}

public function down(): void
{
    Schema::dropIfExists('chat_questions');
}

};
