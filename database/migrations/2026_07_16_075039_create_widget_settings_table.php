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
        Schema::create('widget_settings', function (Blueprint $table) {
           $table->id();
$table->string('shop')->unique();
$table->string('welcome_message')->default('Hi 👋 Welcome!');
$table->string('offline_message')->default("We're currently offline.");
$table->boolean('enabled')->default(true);
$table->string('position')->default('bottom-right');
$table->string('color')->default('#25D366');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('widget_settings');
    }
};
