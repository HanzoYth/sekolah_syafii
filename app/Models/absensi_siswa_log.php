<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class absensi_siswa_log extends Model
{
    protected $table = 'absensi_siswa_logs';
    protected $guarded = [];

    public function siswa()
    {
        return $this->belongsTo(siswa::class, 'siswa_id');
    }

    public function ruangKelas()
    {
        return $this->belongsTo(ruang_kelas::class, 'kelas_id');
    }
}
