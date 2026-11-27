<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Requirement 5: one row per confirmation email that was sent.
| The unique order_id is what stops a second email for the same order, whichever
| of the three workers receives the repeated message. sent_by records which worker sent it.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('sent_by', 50);
            $table->timestamp('sent_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_confirmations');
    }
};
