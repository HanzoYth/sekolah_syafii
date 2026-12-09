<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use App\Models\absensi_siswa;
use App\Models\absensi_siswa_log;
use App\Models\admin;
use App\Models\guru;
use App\Models\jenis_sekolah;
use App\Models\ruang_kelas;
use App\Models\siswa;
use App\Models\tahun_ajaran;
use App\Models\wallas;

class SiakadEditAbsensiDanLogTest extends TestCase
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
            'nama' => $admin ? $admin->nama : 'Administrator',
            'hasLogin' => true,
            'hak_akses' => json_encode(['akademik', 'dashboard', 'keuangan']),
        ];
    }

    private function buatFixtureKelasWalas(): array
    {
        $sekolah = jenis_sekolah::first();
        $tahunAjaran = tahun_ajaran::first();

        $walasGuruIds = wallas::pluck('guru_id')->filter()->toArray();
        $guruWalas = guru::whereNotIn('id', $walasGuruIds)->first();
        if (!$guruWalas) {
            $baseGuru = guru::firstOrFail();
            $guruWalas = $baseGuru->replicate();
            $guruWalas->nama = 'Guru Walas Uji Edit';
            $guruWalas->nig = 'NIG-WLS-' . uniqid();
            $guruWalas->save();
        }
        $guruWalas->guru_tetap = 1;
        $guruWalas->save();

        $ruang = ruang_kelas::create(['nama_ruang' => 'SD Kelas 3 Uji Edit Absensi']);

        wallas::create([
            'guru_id' => $guruWalas->id,
            'kelas_id' => $ruang->id,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
        ]);

        $siswa = siswa::create([
            'nama' => 'Siswa Uji Edit Kehadiran',
            'nis' => 'UJI-EDT-' . uniqid(),
            'gender' => 'l',
            'aktif' => 1,
            'kelas_id' => $ruang->id,
            'sekolah_id' => $sekolah ? $sekolah->id : 1,
            'tahun_ajaran_id' => $tahunAjaran ? $tahunAjaran->id : 1,
        ]);

        $walasSession = [
            'role' => 'g',
            'id' => $guruWalas->id,
            'id_akun' => $guruWalas->user_id,
            'nama' => $guruWalas->nama,
            'hasLogin' => true,
        ];

        return compact('guruWalas', 'ruang', 'siswa', 'walasSession');
    }

    public function test_walas_dapat_mengedit_status_kehadiran_lampau_dengan_alasan_dan_tercatat_di_log_serta_rapor()
    {
        $fx = $this->buatFixtureKelasWalas();
        $siswa = $fx['siswa'];
        $ruang = $fx['ruang'];
        $guruWalas = $fx['guruWalas'];
        $walasSession = $fx['walasSession'];

        absensi_siswa::create([
            'tanggal' => '2026-12-01',
            'status' => 'a',
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'guru_id' => $guruWalas->id,
            'jadwal_pelajaran_id' => null,
        ]);

        $res = $this->withSession($walasSession)->post('/sk/simpan-absensi-walas', [
            'tanggal' => '2026-12-01',
            'siswa_id' => $siswa->id,
            'status' => 's',
            'alasan' => 'Surat dokter menyusul karena demam',
        ]);
        $res->assertRedirect('/sk/absensi-walas?tab=harian&tanggal=2026-12-01');
        $res->assertSessionHas('success');

        $this->assertDatabaseHas('absensi_siswa', [
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'tanggal' => '2026-12-01',
            'jadwal_pelajaran_id' => null,
            'status' => 's',
            'keterangan' => 'Surat dokter menyusul karena demam',
        ]);

        $this->assertDatabaseHas('absensi_siswa_logs', [
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'tanggal' => '2026-12-01',
            'status_lama' => 'a',
            'status_baru' => 's',
            'alasan' => 'Surat dokter menyusul karena demam',
            'diubah_oleh_role' => 'Wali Kelas',
            'diubah_oleh_id' => $guruWalas->id,
            'diubah_oleh_nama' => $guruWalas->nama,
        ]);

        // Pastikan tampilan harian memprioritaskan hasil edit Wali Kelas
        $resView = $this->withSession($walasSession)->get('/sk/absensi-walas?tanggal=2026-12-01');
        $resView->assertStatus(200);
        $konsolidasi = $resView->viewData('konsolidasi_siswa');
        $this->assertEquals('s', $konsolidasi[$siswa->id]['status']);
        $this->assertEquals('walas', $konsolidasi[$siswa->id]['sumber']);

        // Pastikan rapor siswa mencerminkan hasil edit (Sakit = 1, Alpa = 0)
        $resRapor = $this->withSession($walasSession)->get("/sk/detail-rapor-walas/{$siswa->id}");
        $resRapor->assertStatus(200);
        $rekapRapor = $resRapor->viewData('rekap_absensi');
        $this->assertEquals(1, $rekapRapor['sakit']);
        $this->assertEquals(0, $rekapRapor['alpa']);

        // Pastikan tab Riwayat Perubahan menampilkan log
        $resLog = $this->withSession($walasSession)->get('/sk/absensi-walas?tab=log&tanggal=2026-12-01');
        $resLog->assertStatus(200);
        $resLog->assertSee('Surat dokter menyusul karena demam', false);
        $resLog->assertSee('Wali Kelas', false);
    }

    public function test_perubahan_status_tanpa_alasan_wajib_ditolak()
    {
        $fx = $this->buatFixtureKelasWalas();
        $siswa = $fx['siswa'];
        $ruang = $fx['ruang'];
        $guruWalas = $fx['guruWalas'];
        $walasSession = $fx['walasSession'];

        absensi_siswa::create([
            'tanggal' => '2026-12-01',
            'status' => 'a',
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'guru_id' => $guruWalas->id,
            'jadwal_pelajaran_id' => null,
        ]);

        // Wali Kelas ubah Alpa -> Hadir tanpa alasan
        $resWalas = $this->withSession($walasSession)->post('/sk/simpan-absensi-walas', [
            'tanggal' => '2026-12-01',
            'siswa_id' => $siswa->id,
            'status' => 'h',
            'alasan' => '',
        ]);
        $resWalas->assertRedirect();
        $resWalas->assertSessionHas('error');

        $this->assertDatabaseHas('absensi_siswa', [
            'siswa_id' => $siswa->id,
            'tanggal' => '2026-12-01',
            'status' => 'a',
        ]);
        $this->assertEquals(0, absensi_siswa_log::where('siswa_id', $siswa->id)->count());

        // Admin ubah Alpa -> Izin dengan spasi kosong
        $resAdmin = $this->withSession($this->adminSession)->post('/sk/simpan-absensi-walas', [
            'kelas_id' => $ruang->id,
            'tanggal' => '2026-12-01',
            'siswa_id' => $siswa->id,
            'status' => 'i',
            'alasan' => '   ',
        ]);
        $resAdmin->assertRedirect();
        $resAdmin->assertSessionHas('error');
        $this->assertEquals(0, absensi_siswa_log::where('siswa_id', $siswa->id)->count());
    }

    public function test_tidak_bisa_edit_status_untuk_tanggal_masa_depan()
    {
        $fx = $this->buatFixtureKelasWalas();
        $siswa = $fx['siswa'];
        $ruang = $fx['ruang'];
        $walasSession = $fx['walasSession'];
        $besok = date('Y-m-d', strtotime('+1 day'));

        $resWalas = $this->withSession($walasSession)->post('/sk/simpan-absensi-walas', [
            'tanggal' => $besok,
            'siswa_id' => $siswa->id,
            'status' => 'i',
            'alasan' => 'Izin acara keluarga',
        ]);
        $resWalas->assertRedirect();
        $resWalas->assertSessionHas('error');

        $resAdmin = $this->withSession($this->adminSession)->post('/sk/simpan-absensi-walas', [
            'kelas_id' => $ruang->id,
            'tanggal' => $besok,
            'siswa_id' => $siswa->id,
            'status' => 'i',
            'alasan' => 'Izin acara keluarga',
        ]);
        $resAdmin->assertRedirect();
        $resAdmin->assertSessionHas('error');

        $this->assertEquals(0, absensi_siswa_log::where('siswa_id', $siswa->id)->count());
    }

    public function test_admin_dapat_mengakses_dan_mengedit_status_semua_kelas_serta_lihat_log()
    {
        $fx = $this->buatFixtureKelasWalas();
        $siswa = $fx['siswa'];
        $ruang = $fx['ruang'];
        $guruWalas = $fx['guruWalas'];

        absensi_siswa::create([
            'tanggal' => '2026-12-02',
            'status' => 's',
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'guru_id' => $guruWalas->id,
            'jadwal_pelajaran_id' => null,
        ]);

        $resPage = $this->withSession($this->adminSession)->get("/sk/absensi-walas?kelas_id={$ruang->id}&tanggal=2026-12-02");
        $resPage->assertStatus(200);
        $resPage->assertSee($siswa->nama, false);
        $resPage->assertSee('bukaModalEditAbsensi', false);

        $resSave = $this->withSession($this->adminSession)->post('/sk/simpan-absensi-walas', [
            'kelas_id' => $ruang->id,
            'tanggal' => '2026-12-02',
            'siswa_id' => $siswa->id,
            'status' => 'h',
            'alasan' => 'Verifikasi kehadiran oleh admin setelah konfirmasi',
        ]);
        $resSave->assertRedirect("/sk/absensi-walas?tab=harian&tanggal=2026-12-02&kelas_id={$ruang->id}");
        $resSave->assertSessionHas('success');

        $this->assertDatabaseHas('absensi_siswa', [
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'tanggal' => '2026-12-02',
            'jadwal_pelajaran_id' => null,
            'status' => 'h',
        ]);

        $this->assertDatabaseHas('absensi_siswa_logs', [
            'siswa_id' => $siswa->id,
            'kelas_id' => $ruang->id,
            'tanggal' => '2026-12-02',
            'status_lama' => 's',
            'status_baru' => 'h',
            'alasan' => 'Verifikasi kehadiran oleh admin setelah konfirmasi',
            'diubah_oleh_role' => 'Admin',
        ]);

        $resLog = $this->withSession($this->adminSession)->get("/sk/absensi-walas?tab=log&kelas_id={$ruang->id}&log_scope=semua");
        $resLog->assertStatus(200);
        $resLog->assertSee('Verifikasi kehadiran oleh admin setelah konfirmasi', false);
        $resLog->assertSee('Admin', false);
    }

    public function test_guru_non_walas_dan_siswa_ditolak_mengakses_fitur_edit_absensi()
    {
        $fx = $this->buatFixtureKelasWalas();
        $siswa = $fx['siswa'];
        $ruang = $fx['ruang'];

        $walasGuruIds = wallas::pluck('guru_id')->filter()->toArray();
        $guruNonWalas = guru::whereNotIn('id', $walasGuruIds)->first();
        if (!$guruNonWalas) {
            $baseGuru = guru::firstOrFail();
            $guruNonWalas = $baseGuru->replicate();
            $guruNonWalas->nama = 'Guru Non Walas Uji';
            $guruNonWalas->nig = 'NIG-NON-' . uniqid();
            $guruNonWalas->save();
        }

        $nonWalasSession = [
            'role' => 'g',
            'id' => $guruNonWalas->id,
            'id_akun' => $guruNonWalas->user_id,
            'nama' => $guruNonWalas->nama,
            'hasLogin' => true,
        ];

        $this->withSession($nonWalasSession)
            ->get('/sk/absensi-walas')
            ->assertRedirect();

        $this->withSession($nonWalasSession)
            ->post('/sk/simpan-absensi-walas', [
                'tanggal' => '2026-12-01',
                'siswa_id' => $siswa->id,
                'status' => 'h',
                'alasan' => 'Coba ubah tanpa hak akses',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $siswaSession = [
            'role' => 's',
            'id' => $siswa->id,
            'id_akun' => $siswa->user_id,
            'nama' => $siswa->nama,
            'hasLogin' => true,
        ];

        $this->withSession($siswaSession)
            ->get('/sk/absensi-walas')
            ->assertRedirect('/sk/dbs');

        $this->withSession($siswaSession)
            ->post('/sk/simpan-absensi-walas', [
                'kelas_id' => $ruang->id,
                'tanggal' => '2026-12-01',
                'siswa_id' => $siswa->id,
                'status' => 'h',
                'alasan' => 'Siswa coba ubah sendiri',
            ])
            ->assertRedirect('/sk/dbs');
    }
}
