<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class absensi_siswa extends Model
{
    protected $table = 'absensi_siswa';
    protected $guarded = [];

    public function siswa()
    {
        return $this->belongsTo(siswa::class, 'siswa_id');
    }

    public function jadwal()
    {
        return $this->belongsTo(jadwal_pelajaran::class, 'jadwal_pelajaran_id');
    }

    public function guru()
    {
        return $this->belongsTo(guru::class, 'guru_id');
    }

    public function kelas()
    {
        return $this->belongsTo(kelas::class, 'kelas_id');
    }

    /**
     * Menentukan tepat 1 status kehadiran siswa untuk 1 hari kalender.
     * Prioritas: verifikasi harian wali kelas (jadwal_pelajaran_id null),
     * lalu agregasi absensi mata pelajaran (sakit > izin > alpa > hadir).
     */
    public static function resolveStatusHarian(\Illuminate\Support\Collection $recordsOnDate): ?string
    {
        if ($recordsOnDate->isEmpty()) {
            return null;
        }

        $walasRec = $recordsOnDate
            ->whereNull('jadwal_pelajaran_id')
            ->sortByDesc('id')
            ->first();

        if ($walasRec && in_array($walasRec->status, ['h', 's', 'i', 'a'], true)) {
            return $walasRec->status;
        }

        $mapelRecs = $recordsOnDate->whereNotNull('jadwal_pelajaran_id');
        if ($mapelRecs->isEmpty()) {
            return null;
        }

        if ($mapelRecs->contains('status', 's')) {
            return 's';
        }
        if ($mapelRecs->contains('status', 'i')) {
            return 'i';
        }
        if ($mapelRecs->contains('status', 'a')) {
            return 'a';
        }

        return 'h';
    }

    /**
     * Menghitung rekap kehadiran harian (1 status per tanggal) dari koleksi absensi_siswa.
     */
    public static function rekapHarianDariKoleksi(\Illuminate\Support\Collection $records, int $defaultPersentaseKosong = 100): array
    {
        $h = 0;
        $s = 0;
        $i = 0;
        $a = 0;

        $byDate = $records->groupBy(fn ($r) => substr((string) $r->tanggal, 0, 10));
        foreach ($byDate as $dayRecords) {
            $status = self::resolveStatusHarian($dayRecords);
            if ($status === 'h') {
                $h++;
            } elseif ($status === 's') {
                $s++;
            } elseif ($status === 'i') {
                $i++;
            } elseif ($status === 'a') {
                $a++;
            }
        }

        $total = $h + $s + $i + $a;
        $persentase = $total > 0 ? (int) round(($h / $total) * 100) : $defaultPersentaseKosong;

        return [
            'hadir' => $h,
            'sakit' => $s,
            'izin' => $i,
            'alpa' => $a,
            'h' => $h,
            's' => $s,
            'i' => $i,
            'a' => $a,
            'total' => $total,
            'persentase' => $persentase,
        ];
    }

    /**
     * Menghitung rekap kehadiran harian (1 status per tanggal) langsung untuk seorang siswa.
     */
    public static function rekapHarianSiswa(int $siswaId, int $defaultPersentaseKosong = 100): array
    {
        $records = self::where('siswa_id', $siswaId)->get();
        return self::rekapHarianDariKoleksi($records, $defaultPersentaseKosong);
    }
}

