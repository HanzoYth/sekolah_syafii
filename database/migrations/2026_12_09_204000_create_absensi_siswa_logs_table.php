<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('absensi_siswa_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('absensi_siswa_id')->nullable()->index();
            $table->unsignedBigInteger('siswa_id')->index();
            $table->unsignedBigInteger('kelas_id')->nullable()->index();
            $table->date('tanggal')->index();
            $table->string('status_lama', 10)->nullable();
            $table->string('status_baru', 10);
            $table->text('alasan');
            $table->string('diubah_oleh_role', 30);
            $table->unsignedBigInteger('diubah_oleh_id')->nullable();
            $table->string('diubah_oleh_nama', 120);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('absensi_siswa_logs');
    }
};
