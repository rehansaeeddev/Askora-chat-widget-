<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->string('shop');
            $table->string('session_token');
            $table->string('status')->default('ai');
            $table->string('agent_name')->nullable();
            $table->string('customer_email')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('human_replied_at')->nullable();
            $table->timestamp('apology_sent_at')->nullable();
            $table->timestamp('complaint_emailed_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('feedback')->nullable();
            $table->timestamps();
            $table->unique(['shop', 'session_token']);
            $table->index(['shop', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
