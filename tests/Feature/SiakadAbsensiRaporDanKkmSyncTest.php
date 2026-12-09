<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use App\Models\absensi_siswa;
use App\Models\admin;
use App\Models\guru;
use App\Models\jadwal_pelajaran;
use App\Models\jam_pelajaran;
use App\Models\jenis_sekolah;
use App\Models\kelas;
use App\Models\kkm_mapel_tingkat;
use App\Models\mata_pelajaran;
use App\Models\ruang_kelas;
use App\Models\siswa;
use App\Models\tahun_ajaran;
use App\Models\wallas;

class SiakadAbsensiRaporDanKkmSyncTest extends TestCase
{
    use DatabaseTransactions;

    protected array $adminSession;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = admin::first();
        $this->adminSession = [
            'role' => 'a',
            'id' => $admin ? $admin->id : 1,
            'id_akun' => $admin ? $admin->user_id : 1,
            'nama' => $admin ? $admin->nama : 'Admin',
            'hasLogin' => true,
            'hak_akses' => json_encode(['akademik', 'dashboard', 'keuangan']),
        ];
    }

    public function test_absensi_rapor_menghitung_tepat_satu_status_per_hari_dari_mapel_dan_walas()
    {
        $sekolah = jenis_sekolah::first();
        $tahunAjaran = tahun_ajaran::first();

        $walasGuruIds = wallas::pluck('guru_id')->filter()->toArray();
        $guru = guru::whereNotIn('id', $walasGuruIds)->first();
        if (!$guru) {
            $baseGuru = guru::firstOrFail();
            $guru = $baseGuru->replicate();
            $guru->nama = 'Guru Uji Rapor Absen';
            $guru->nig = 'NIG-' . uniqid();
            $guru->save();
        }
        $guru->guru_tetap = 1;
        $guru->save();

        $ruang = ruang_kelas::create(['nama_ruang' => 'SD Kelas 2 Uji Rapor']);
        $kelasJadwal = kelas::create(['nama_kelas' => 'SD Kelas 2 Uji Rapor']);

        wallas::create([
            'guru_id' => $guru->id,
            'kelas_id' => $ruang->id,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
        ]);

        $siswa = siswa::create([
            'nama' => 'Siswa Uji Absensi Harian',
            'nis' => 'UJI-ABS-' . uniqid(),
            'gender' => 'l',
            'aktif' => 1,
            'kelas_id' => $ruang->id,
            'sekolah_id' => $sekolah ? $sekolah->id : 1,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
        ]);

        $jam = jam_pelajaran::first() ?? jam_pelajaran::create([
            'jam_ke' => 1,
            'jam_mulai' => '07:30:00',
            'jam_selesai' => '08:15:00',
        ]);

        $mapel1 = mata_pelajaran::create([
            'nama_mapel' => 'Mapel Uji Absen 1',
            'sekolah_id' => $sekolah ? $sekolah->id : 1,
            'kkm' => 75,
        ]);
        $mapel2 = mata_pelajaran::create([
            'nama_mapel' => 'Mapel Uji Absen 2',
            'sekolah_id' => $sekolah ? $sekolah->id : 1,
            'kkm' => 75,
        ]);

        $jadwal1 = jadwal_pelajaran::create([
            'guru_id' => $guru->id,
            'kelas_id' => $kelasJadwal->id,
            'mapel_id' => $mapel1->id,
            'jam_pelajaran_id' => $jam->id,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
            'hari' => 'senin',
        ]);
        $jadwal2 = jadwal_pelajaran::create([
            'guru_id' => $guru->id,
            'kelas_id' => $kelasJadwal->id,
            'mapel_id' => $mapel2->id,
            'jam_pelajaran_id' => $jam->id,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
            'hari' => 'selasa',
        ]);

        // Hari 1 (2026-12-01): 2 sesi mata pelajaran sama-sama Sakit -> tetap dihitung 1 hari Sakit
        absensi_siswa::create([
            'tanggal' => '2026-12-01',
            'status' => 's',
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'guru_id' => $guru->id,
            'jadwal_pelajaran_id' => $jadwal1->id,
        ]);
        absensi_siswa::create([
            'tanggal' => '2026-12-01',
            'status' => 's',
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'guru_id' => $guru->id,
            'jadwal_pelajaran_id' => $jadwal2->id,
        ]);

        // Hari 2 (2026-12-02): Absen harian Wali Kelas Hadir
        absensi_siswa::create([
            'tanggal' => '2026-12-02',
            'status' => 'h',
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'guru_id' => $guru->id,
            'jadwal_pelajaran_id' => null,
        ]);

        // Hari 3 (2026-12-03): 1 mapel Hadir + 1 mapel Izin (tanpa record walas) -> prioritas harian Izin = 1 hari Izin
        absensi_siswa::create([
            'tanggal' => '2026-12-03',
            'status' => 'h',
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'guru_id' => $guru->id,
            'jadwal_pelajaran_id' => $jadwal1->id,
        ]);
        absensi_siswa::create([
            'tanggal' => '2026-12-03',
            'status' => 'i',
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'guru_id' => $guru->id,
            'jadwal_pelajaran_id' => $jadwal2->id,
        ]);

        $walasSession = [
            'role' => 'g',
            'id' => $guru->id,
            'id_akun' => $guru->user_id,
            'nama' => $guru->nama,
            'hasLogin' => true,
        ];
        $siswaSession = [
            'role' => 's',
            'id' => $siswa->id,
            'id_akun' => $siswa->user_id,
            'nama' => $siswa->nama,
            'hasLogin' => true,
        ];

        $respWalas = $this->withSession($walasSession)->get("/sk/detail-rapor-walas/{$siswa->id}");
        $respWalas->assertStatus(200);
        $rekapWalas = $respWalas->viewData('rekap_absensi');
        $this->assertEquals(1, $rekapWalas['hadir']);
        $this->assertEquals(1, $rekapWalas['sakit']);
        $this->assertEquals(1, $rekapWalas['izin']);
        $this->assertEquals(0, $rekapWalas['alpa']);

        $respSiswa = $this->withSession($siswaSession)->get('/sk/rapor-siswa');
        $respSiswa->assertStatus(200);
        $rekapSiswa = $respSiswa->viewData('rekap_absen');
        $this->assertEquals(1, $rekapSiswa['h']);
        $this->assertEquals(1, $rekapSiswa['s']);
        $this->assertEquals(1, $rekapSiswa['i']);
        $this->assertEquals(0, $rekapSiswa['a']);

        // Hari 1 (2026-12-01) diverifikasi Walas sebagai Hadir -> mengesampingkan 2 catatan Sakit mapel
        absensi_siswa::create([
            'tanggal' => '2026-12-01',
            'status' => 'h',
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'guru_id' => $guru->id,
            'jadwal_pelajaran_id' => null,
        ]);

        $respWalasOverride = $this->withSession($walasSession)->get("/sk/detail-rapor-walas/{$siswa->id}");
        $respWalasOverride->assertStatus(200);
        $rekapOverride = $respWalasOverride->viewData('rekap_absensi');
        $this->assertEquals(2, $rekapOverride['hadir']);
        $this->assertEquals(0, $rekapOverride['sakit']);
        $this->assertEquals(1, $rekapOverride['izin']);
        $this->assertEquals(0, $rekapOverride['alpa']);
    }

    public function test_sinkronisasi_kkm_per_tingkat_admin_langsung_tercermin_di_halaman_guru()
    {
        $guru = guru::firstOrFail();
        $guru->guru_tetap = 1;
        $guru->save();

        $sekolahSd = jenis_sekolah::whereRaw('LOWER(jenis) = ?', ['sd'])->first() ?? jenis_sekolah::firstOrFail();
        $tahunAjaran = tahun_ajaran::first();
        $jam = jam_pelajaran::first() ?? jam_pelajaran::create([
            'jam_ke' => 2,
            'jam_mulai' => '08:15:00',
            'jam_selesai' => '09:00:00',
        ]);

        $ruang = ruang_kelas::create(['nama_ruang' => 'SD Kelas 2 Uji KKM']);
        $kelasJadwal = kelas::create(['nama_kelas' => 'SD Kelas 2 Uji KKM']);

        $mapel = mata_pelajaran::create([
            'nama_mapel' => 'Matematika Uji KKM',
            'sekolah_id' => $sekolahSd->id,
            'kkm' => 75,
        ]);

        $jadwal = jadwal_pelajaran::create([
            'guru_id' => $guru->id,
            'kelas_id' => $kelasJadwal->id,
            'mapel_id' => $mapel->id,
            'jam_pelajaran_id' => $jam->id,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
            'hari' => 'rabu',
        ]);

        // Admin mengatur KKM khusus tingkat 2 = 88, tingkat lain = 75 (rata-rata di mata_pelajaran.kkm = 77)
        $resSimpan = $this->withSession($this->adminSession)->post('/sk/simpan-kkm-mapel', [
            'kkm_tingkat' => [
                $mapel->id => [
                    '1' => 75,
                    '2' => 88,
                    '3' => 75,
                    '4' => 75,
                    '5' => 75,
                    '6' => 75,
                ],
            ],
        ]);
        $resSimpan->assertRedirect();

        $this->assertEquals(77, (int) $mapel->fresh()->kkm);
        $this->assertDatabaseHas('kkm_mapel_tingkat', [
            'mapel_id' => $mapel->id,
            'tingkat' => '2',
            'kkm' => 88,
        ]);

        $guruSession = [
            'role' => 'g',
            'id' => $guru->id,
            'id_akun' => $guru->user_id,
            'nama' => $guru->nama,
            'hasLogin' => true,
        ];

        $resDetail = $this->withSession($guruSession)->get("/sk/input-nilai-detail/{$jadwal->id}");
        $resDetail->assertStatus(200);
        $this->assertEquals(88, $resDetail->viewData('kkm'));
        $resDetail->assertSee('Standar KKM: <strong>88</strong>', false);
        $resDetail->assertSee('Set KKM (88)', false);
        $resDetail->assertSee('const KKM = 88;', false);

        $resNilaiGuru = $this->withSession($guruSession)->get('/sk/nilai-guru');
        $resNilaiGuru->assertStatus(200);
        $resNilaiGuru->assertSee('KKM: 88', false);
    }

    public function test_sinkronisasi_kkm_via_update_mapel_dan_tab_umum_admin()
    {
        $guru = guru::firstOrFail();
        $guru->guru_tetap = 1;
        $guru->save();

        $sekolahSd = jenis_sekolah::whereRaw('LOWER(jenis) = ?', ['sd'])->first() ?? jenis_sekolah::firstOrFail();
        $tahunAjaran = tahun_ajaran::first();
        $jam = jam_pelajaran::first() ?? jam_pelajaran::create([
            'jam_ke' => 3,
            'jam_mulai' => '09:15:00',
            'jam_selesai' => '10:00:00',
        ]);

        $ruang = ruang_kelas::create(['nama_ruang' => 'SD Kelas 2 Uji Sync']);
        $kelasJadwal = kelas::create(['nama_kelas' => 'SD Kelas 2 Uji Sync']);

        $mapel = mata_pelajaran::create([
            'nama_mapel' => 'Fiqih Uji Sync',
            'sekolah_id' => $sekolahSd->id,
            'kkm' => 75,
        ]);
        kkm_mapel_tingkat::create([
            'mapel_id' => $mapel->id,
            'tingkat' => '2',
            'kkm' => 88,
        ]);

        $jadwal = jadwal_pelajaran::create([
            'guru_id' => $guru->id,
            'kelas_id' => $kelasJadwal->id,
            'mapel_id' => $mapel->id,
            'jam_pelajaran_id' => $jam->id,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
            'hari' => 'kamis',
        ]);

        // Admin mengubah KKM lewat Kelola Mapel (/sk/update-mapel/{id}) menjadi 82
        $resUpdate = $this->withSession($this->adminSession)->post("/sk/update-mapel/{$mapel->id}", [
            'nama_mapel' => 'Fiqih Uji Sync',
            'sekolah_id' => $sekolahSd->id,
            'kkm' => 82,
        ]);
        $resUpdate->assertRedirect();

        $this->assertDatabaseHas('kkm_mapel_tingkat', [
            'mapel_id' => $mapel->id,
            'tingkat' => '2',
            'kkm' => 82,
        ]);

        $guruSession = [
            'role' => 'g',
            'id' => $guru->id,
            'id_akun' => $guru->user_id,
            'nama' => $guru->nama,
            'hasLogin' => true,
        ];

        $resDetail = $this->withSession($guruSession)->get("/sk/input-nilai-detail/{$jadwal->id}");
        $resDetail->assertStatus(200);
        $this->assertEquals(82, $resDetail->viewData('kkm'));
        $resDetail->assertSee('Set KKM (82)', false);
        $resDetail->assertSee('const KKM = 82;', false);

        // Uji Mapel UMUM (sekolah_id = null) muncul di kelolaPenilaian & sinkron setelah disimpan
        $umumMapel = mata_pelajaran::create([
            'nama_mapel' => 'Mapel Umum Uji KKM',
            'sekolah_id' => null,
            'kkm' => 75,
        ]);
        $umumJadwal = jadwal_pelajaran::create([
            'guru_id' => $guru->id,
            'kelas_id' => $kelasJadwal->id,
            'mapel_id' => $umumMapel->id,
            'jam_pelajaran_id' => $jam->id,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
            'hari' => 'jumat',
        ]);

        $resAdminPenilaian = $this->withSession($this->adminSession)->get('/sk/bobot-penilaian');
        $resAdminPenilaian->assertStatus(200);
        $resAdminPenilaian->assertSee('tab-btn-umum', false);
        $resAdminPenilaian->assertSee("name=\"kkm[{$umumMapel->id}]\"", false);

        $resSimpanUmum = $this->withSession($this->adminSession)->post('/sk/simpan-kkm-mapel', [
            'kkm' => [
                $umumMapel->id => 84,
            ],
        ]);
        $resSimpanUmum->assertRedirect();

        $resUmumDetail = $this->withSession($guruSession)->get("/sk/input-nilai-detail/{$umumJadwal->id}");
        $resUmumDetail->assertStatus(200);
        $this->assertEquals(84, $resUmumDetail->viewData('kkm'));
        $resUmumDetail->assertSee('Set KKM (84)', false);
        $resUmumDetail->assertSee('const KKM = 84;', false);
    }

    public function test_extract_tingkat_dan_kkm_untuk_format_nama_kelas_tanpa_kata_kelas()
    {
        $this->assertEquals('1', mata_pelajaran::extractTingkat('SD 1A'));
        $this->assertEquals('1', mata_pelajaran::extractTingkat('SD 1B'));
        $this->assertEquals('7', mata_pelajaran::extractTingkat('SMP 7A'));
        $this->assertEquals('2', mata_pelajaran::extractTingkat('2B'));
        $this->assertEquals('2', mata_pelajaran::extractTingkat('SD Kelas 2B'));
        $this->assertEquals('7', mata_pelajaran::extractTingkat('VII A'));
        $this->assertEquals('A', mata_pelajaran::extractTingkat('TK A'));
        $this->assertEquals('B', mata_pelajaran::extractTingkat('TK-B'));
        $this->assertEquals('A', mata_pelajaran::extractTingkat('TK Kelas A KELAS B'));
        $this->assertNull(mata_pelajaran::extractTingkat('Kelas Uji Inval'));

        $guru = guru::firstOrFail();
        $guru->guru_tetap = 1;
        $guru->save();

        $sekolahSd = jenis_sekolah::whereRaw('LOWER(jenis) = ?', ['sd'])->first() ?? jenis_sekolah::firstOrFail();
        $tahunAjaran = tahun_ajaran::first();
        $jam = jam_pelajaran::first() ?? jam_pelajaran::create([
            'jam_ke' => 4,
            'jam_mulai' => '10:00:00',
            'jam_selesai' => '10:45:00',
        ]);

        $ruang1A = ruang_kelas::create(['nama_ruang' => 'SD 1A Uji']);
        $kelas1A = kelas::create(['nama_kelas' => 'SD 1A Uji']);

        $ruang1B = ruang_kelas::create(['nama_ruang' => 'SD 1B Uji']);
        $kelas1B = kelas::create(['nama_kelas' => 'SD 1B Uji']);

        $mapelBind = mata_pelajaran::create([
            'nama_mapel' => 'BAHASA INDONESIA Uji 1A',
            'sekolah_id' => $sekolahSd->id,
            'kkm' => 70,
        ]);

        foreach ([1 => 65, 2 => 67, 3 => 69, 4 => 71, 5 => 73, 6 => 75] as $tingkat => $kkmVal) {
            kkm_mapel_tingkat::create([
                'mapel_id' => $mapelBind->id,
                'tingkat' => (string) $tingkat,
                'kkm' => $kkmVal,
            ]);
        }

        $jadwal1A = jadwal_pelajaran::create([
            'guru_id' => $guru->id,
            'kelas_id' => $kelas1A->id,
            'mapel_id' => $mapelBind->id,
            'jam_pelajaran_id' => $jam->id,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
            'hari' => 'senin',
        ]);
        $jadwal1B = jadwal_pelajaran::create([
            'guru_id' => $guru->id,
            'kelas_id' => $kelas1B->id,
            'mapel_id' => $mapelBind->id,
            'jam_pelajaran_id' => $jam->id,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
            'hari' => 'selasa',
        ]);

        $guruSession = [
            'role' => 'g',
            'id' => $guru->id,
            'id_akun' => $guru->user_id,
            'nama' => $guru->nama,
            'hasLogin' => true,
        ];

        foreach ([$jadwal1A, $jadwal1B] as $jadwalItem) {
            $res = $this->withSession($guruSession)->get("/sk/input-nilai-detail/{$jadwalItem->id}");
            $res->assertStatus(200);
            $this->assertEquals(65, $res->viewData('kkm'));
            $res->assertSee('Standar KKM: <strong>65</strong>', false);
            $res->assertSee('Set KKM (65)', false);
            $res->assertSee('const KKM = 65;', false);
        }
    }
}
