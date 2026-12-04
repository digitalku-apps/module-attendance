<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A check-in window a host opens for one subject of a source (e.g. siakad.pertemuan #12).
        Schema::create('dk_attendance_sessions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('source', 60);
            $table->string('subject_id', 64);
            $table->foreignId('user_id')->nullable()->comment('Host who opened the session');
            $table->string('code', 12)->nullable()->index()->comment('Fixed code; null when the code rotates');
            $table->string('secret', 64)->comment('Key for rotating codes');
            $table->unsignedSmallInteger('rotate_seconds')->default(0)->comment('0 = fixed code');
            $table->timestamp('opens_at');
            $table->timestamp('closes_at');
            $table->timestamp('closed_at')->nullable()->index();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('radius_m')->nullable()->comment('Geofence radius; null = no location check');
            $table->timestamps();
            $table->index(['source', 'subject_id']);
        });

        Schema::create('dk_attendance_checkins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id')->constrained('dk_attendance_sessions')->cascadeOnDelete();
            $table->foreignId('user_id');
            $table->timestamp('checked_in_at');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent_hash', 64)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->unique(['session_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dk_attendance_checkins');
        Schema::dropIfExists('dk_attendance_sessions');
    }
};
