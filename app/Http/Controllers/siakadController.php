<?php

namespace App\Http\Controllers;

use App\Models\akun;
use App\Models\ruang_kelas;
use App\Models\siswa;
use App\Models\slip_pembayaran_ipp;
use App\Models\slip_pembayaran_pangkal;
use App\Models\slip_pembayaran_pendidikan;
use App\Services\FonteService;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class siakadController extends Controller
{
    private function getGuruInfo() {
        if (session('role') !== 'g') {
            return null;
        }
        $guruId = session('id');
        $guru = $guruId ? \App\Models\guru::find($guruId) : null;
        if (!$guru && session('id_akun')) {
            $guru = \App\Models\guru::where('user_id', session('id_akun'))->first();
        }
        return $guru;
    }

    private function isKepsekOrWakasek() {
        if (session('role') === 'g') {
            $guru = $this->getGuruInfo();
            return $guru && ($guru->kepala_sekolah == 1 || $guru->wakil_sekolah == 1);
        }
        return false;
    }

    private function isBendahara() {
        if (session('role') === 'g') {
            $guru = $this->getGuruInfo();
            return $guru && ($guru->bendahara == 1);
        }
        return false;
    }

    private function guardRoles(array $allowedRoles, string $scope = 'general') {
        $currentRole = session('role');

        if (!session('hasLogin') || empty($currentRole)) {
            return redirect('/')->with('error', 'Silakan masuk terlebih dahulu.');
        }

        // Admin selalu memiliki akses penuh ke fitur admin, akademik, keuangan, dan dashboard
        if ($currentRole === 'a') {
            if (!in_array('a', $allowedRoles) && !in_array($scope, ['akademik', 'keuangan', 'dashboard'])) {
                return redirect('/sk/das')->with('error', 'Akses dialihkan ke Portal Admin.');
            }
            return null;
        }

        // Guru / Staf
        if ($currentRole === 'g') {
            $guru = $this->getGuruInfo();
            $isKepsek = $guru && ($guru->kepala_sekolah == 1 || $guru->wakil_sekolah == 1);
            $isBendahara = $guru && ($guru->bendahara == 1);

            // Scope Dashboard: Admin, Kepala Sekolah, Wakil Kepala Sekolah, & Bendahara dapat mengakses /sk/das
            if ($scope === 'dashboard') {
                if ($isKepsek || $isBendahara) {
                    return null;
                }
                return redirect('/sk/dsg')->with('error', 'Akses dialihkan ke Portal Guru.');
            }

            // Scope Akademik: Admin, Kepala Sekolah, & Wakil Kepala Sekolah diizinkan. Bendahara dilarang.
            if ($scope === 'akademik') {
                if ($isKepsek) {
                    return null;
                }
                if ($isBendahara) {
                    return redirect('/sk/das')->with('error', 'Bendahara tidak memiliki hak akses ke bagian akademik.');
                }
                return redirect('/sk/dsg')->with('error', 'Akses dialihkan ke Portal Guru.');
            }

            // Scope Keuangan: Admin & Bendahara diizinkan. Kepala & Wakil Kepala Sekolah dilarang.
            if ($scope === 'keuangan') {
                if ($isBendahara) {
                    return null;
                }
                if ($isKepsek) {
                    return redirect('/sk/das')->with('error', 'Kepala / Wakil Kepala Sekolah tidak memiliki hak akses ke bagian keuangan.');
                }
                return redirect('/sk/dsg')->with('error', 'Akses dialihkan ke Portal Guru.');
            }

            // Scope Khusus Admin: Kepala Sekolah, Wakil Kepala Sekolah, Bendahara, & Guru dilarang
            if ($scope === 'admin_only') {
                if ($isKepsek || $isBendahara) {
                    return redirect('/sk/das')->with('error', 'Akses tidak diizinkan. Menu ini hanya dapat diakses oleh Administrator.');
                }
                return redirect('/sk/dsg')->with('error', 'Akses dialihkan ke Portal Guru.');
            }

            // General role check
            if (!in_array('g', $allowedRoles)) {
                if ($isKepsek || $isBendahara) {
                    return redirect('/sk/das')->with('error', 'Akses tidak diizinkan.');
                }
                return redirect('/sk/dsg')->with('error', 'Akses dialihkan ke Portal Guru.');
            }

            return null;
        }

        // Siswa
        if ($currentRole === 's') {
            if (!in_array('s', $allowedRoles)) {
                return redirect('/sk/dbs')->with('error', 'Akses dialihkan ke Portal Siswa.');
            }
            return null;
        }

        return redirect('/')->with('error', 'Silakan masuk terlebih dahulu.');
    }

    // ==========================================
    // MANAJEMEN NILAI (GURU PENGAJAR & WALI KELAS)
    // ==========================================
    public function inputNilaiDetail(Request $request, $jadwal_id) {
        $check = $this->guardRoles(['g']);
        if ($check) return $check;
        $guru_id = session('id');
        $jadwal = \App\Models\jadwal_pelajaran::with(['kelas', 'mata_pelajaran.kkm_tingkat', 'jam_pelajaran', 'tahun_ajaran', 'guru'])->find($jadwal_id);
        
        if (!$jadwal) {
            return redirect()->back()->with('error', 'Jadwal tidak ditemukan.');
        }

        // Cek apakah user adalah Guru Pengajar jadwal ini ATAU Wali Kelas dari kelas jadwal ini
        $nama_kelas = $jadwal->kelas->nama_kelas ?? '';
        $ruang_kelas = \App\Models\ruang_kelas::where('nama_ruang', $nama_kelas)->first();
        $ruang_kelas_id = $ruang_kelas ? $ruang_kelas->id : $jadwal->kelas_id;

        $wallas = \App\Models\wallas::with('ruangKelas')->where('guru_id', $guru_id)->first();
        $isWalasKelasIni = $wallas && ($wallas->kelas_id == $ruang_kelas_id || ($wallas->ruangKelas && $wallas->ruangKelas->nama_ruang === $nama_kelas));

        if ($jadwal->guru_id != $guru_id && !$isWalasKelasIni) {
            return redirect()->back()->with('error', 'Anda tidak memiliki akses untuk mengelola nilai mata pelajaran ini.');
        }

        $isWalasAccess = ($request->query('from') === 'walas') || ($jadwal->guru_id != $guru_id && $isWalasKelasIni);

        $siswa = \App\Models\siswa::where('kelas_id', $ruang_kelas_id)->orderBy('nama')->get();

        $jenis_penilaian = \App\Models\jenis_penilaian::all();
        if ($jenis_penilaian->isEmpty()) {
            \App\Models\jenis_penilaian::insert([
                ['nama_jenis' => 'Tugas', 'bobot' => 20],
                ['nama_jenis' => 'Ulangan Harian', 'bobot' => 30],
                ['nama_jenis' => 'UTS', 'bobot' => 20],
                ['nama_jenis' => 'UAS', 'bobot' => 30]
            ]);
            $jenis_penilaian = \App\Models\jenis_penilaian::all();
        }
        
        // Ambil nilai yang sudah ada untuk mata pelajaran & siswa di kelas ini
        $nilai_db = \App\Models\nilai::where('mapel_id', $jadwal->mapel_id)
                        ->whereIn('siswa_id', $siswa->pluck('id'))
                        ->get();
                        
        // Kelompokkan nilai agar mudah diakses di blade: $nilai[siswa_id][jenis_penilaian_id] = nilai
        $nilai = [];
        foreach ($nilai_db as $n) {
            $nilai[$n->siswa_id][$n->jenis_penilaian_id] = $n->nilai;
        }

        $kkm = $jadwal->getKkm();

        return view('modul.siakad.guru.inputNilaiDetail', compact('jadwal', 'siswa', 'jenis_penilaian', 'nilai', 'isWalasAccess', 'kkm'));
    }

    public function simpanNilaiSiswa(Request $request, $jadwal_id) {
        $check = $this->guardRoles(['g']);
        if ($check) return $check;
        $guru_id = session('id');
        $jadwal = \App\Models\jadwal_pelajaran::with('kelas')->find($jadwal_id);
        
        if (!$jadwal) {
            return redirect()->back()->with('error', 'Jadwal tidak ditemukan.');
        }

        // Validasi hak akses: Guru Pengajar jadwal ini ATAU Wali Kelas dari kelas ini
        $nama_kelas = $jadwal->kelas->nama_kelas ?? '';
        $ruang_kelas = \App\Models\ruang_kelas::where('nama_ruang', $nama_kelas)->first();
        $ruang_kelas_id = $ruang_kelas ? $ruang_kelas->id : $jadwal->kelas_id;

        $wallas = \App\Models\wallas::with('ruangKelas')->where('guru_id', $guru_id)->first();
        $isWalasKelasIni = $wallas && ($wallas->kelas_id == $ruang_kelas_id || ($wallas->ruangKelas && $wallas->ruangKelas->nama_ruang === $nama_kelas));

        if ($jadwal->guru_id != $guru_id && !$isWalasKelasIni) {
            return redirect()->back()->with('error', 'Akses ditolak.');
        }

        $input_nilai = $request->input('nilai'); // format: nilai[siswa_id][jenis_penilaian_id] = angka

        if ($input_nilai) {
            foreach ($input_nilai as $siswa_id => $penilaian) {
                foreach ($penilaian as $jenis_id => $angka) {
                    if ($angka !== null && $angka !== '') {
                        $cleanScore = min(100, max(0, floatval($angka)));
                        \App\Models\nilai::updateOrCreate(
                            [
                                'siswa_id' => $siswa_id,
                                'mapel_id' => $jadwal->mapel_id,
                                'jenis_penilaian_id' => $jenis_id,
                                'semester' => 'ganjil', // Default ganjil sementara
                                'tahun_ajaran_id' => $jadwal->tahun_ajaran_id
                            ],
                            [
                                'guru_id' => $jadwal->guru_id,
                                'nilai' => $cleanScore
                            ]
                        );
                    }

                }
            }
        }

        return redirect()->back()->with('success', 'Data nilai siswa berhasil disimpan dan diperbarui!');
    }
    // ==========================================
    // MANAJEMEN KENAIKAN KELAS & KELULUSAN (ADMIN)
    // ==========================================
    public function kenaikanKelasAdmin(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $sekolah_id = $request->query('sekolah_id');
        $kelas_id = $request->input('kelas_id');
        
        $kelas_query = \App\Models\ruang_kelas::orderBy('nama_ruang');
        if ($sekolah_id) {
            $jenis = \App\Models\jenis_sekolah::find($sekolah_id);
            if ($jenis) {
                $prefix = strtoupper($jenis->jenis);
                $kelas_query->where('nama_ruang', 'like', $prefix . ' %');
            }
        }
        $data_kelas = $kelas_query->get();
        
        $siswa = collect();
        if ($kelas_id) {
            $siswa = \App\Models\siswa::where('kelas_id', $kelas_id)->where('aktif', 1)->orderBy('nama')->get();
        }

        $data_sekolah = \App\Models\jenis_sekolah::all();
        return view('modul.siakad.admin.kenaikanKelas', compact('data_kelas', 'siswa', 'kelas_id', 'data_sekolah', 'sekolah_id'));
    }

    public function prosesKenaikanKelas(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'siswa_id' => 'required|array',
            'aksi' => 'required|in:naik,lulus',
            'kelas_tujuan' => 'required_if:aksi,naik'
        ]);

        $siswa_ids = $request->input('siswa_id');
        $aksi = $request->input('aksi');

        if ($aksi === 'naik') {
            $kelas_tujuan = $request->input('kelas_tujuan');
            \App\Models\siswa::whereIn('id', $siswa_ids)->update(['kelas_id' => $kelas_tujuan]);
            return redirect()->back()->with('success', count($siswa_ids) . ' siswa berhasil dipindahkan ke kelas baru.');
        } else if ($aksi === 'lulus') {
            \App\Models\siswa::whereIn('id', $siswa_ids)->update(['aktif' => 0]);
            return redirect()->back()->with('success', count($siswa_ids) . ' siswa berhasil diluluskan (dinonaktifkan dari akademik aktif).');
        }
        
        return redirect()->back();
    }

    // ==========================================
    // MANAJEMEN PEMBAGIAN KELAS (ROMBEL)
    // ==========================================
    public function pembagianKelas(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $sekolah_id = $request->query('sekolah_id');
        $kelas_id = $request->query('kelas_id');
        
        $kelas_query = \App\Models\ruang_kelas::orderBy('nama_ruang');
        $siswa_query = \App\Models\siswa::whereNull('kelas_id')->with('sekolah')->orderBy('nama');

        if ($sekolah_id) {
            $jenis = \App\Models\jenis_sekolah::find($sekolah_id);
            if ($jenis) {
                $prefix = strtoupper($jenis->jenis);
                $kelas_query->where('nama_ruang', 'like', $prefix . ' %');
            }
            $siswa_query->where('sekolah_id', $sekolah_id);
        }
        $data_kelas = $kelas_query->get();
        $siswa_belum_ada_kelas = $siswa_query->get();
        
        $kelas_terpilih = null;
        $siswa_di_kelas = collect();
        
        if ($kelas_id) {
            $kelas_terpilih = \App\Models\ruang_kelas::find($kelas_id);
            if ($kelas_terpilih) {
                $siswa_di_kelas = \App\Models\siswa::where('kelas_id', $kelas_id)->with('sekolah')->orderBy('nama')->get();
            }
        }
        $siswa_kelas_ini = $siswa_di_kelas;
        
        $data_sekolah = \App\Models\jenis_sekolah::all();
        return view('modul.siakad.admin.pembagianKelas', compact('data_kelas', 'siswa_belum_ada_kelas', 'kelas_terpilih', 'siswa_di_kelas', 'siswa_kelas_ini', 'kelas_id', 'data_sekolah', 'sekolah_id'));
    }

    public function simpanPembagianKelas(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'kelas_id' => 'required|exists:ruang_kelas,id',
            'siswa_ids' => 'required|array'
        ]);

        \App\Models\siswa::whereIn('id', $request->siswa_ids)
            ->update(['kelas_id' => $request->kelas_id]);

        return redirect()->back()->with('success', count($request->siswa_ids) . ' siswa berhasil ditambahkan ke kelas.');
    }

    public function keluarkanSiswaDariKelas($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $siswa = \App\Models\siswa::find($id);
        if ($siswa) {
            $siswa->update(['kelas_id' => null]);
            return redirect()->back()->with('success', 'Siswa berhasil dikeluarkan dari kelas.');
        }
        return redirect()->back()->with('error', 'Siswa tidak ditemukan.');
    }
    function tampilanBuatTagihan_Siswa(){
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;

        $data_siswa = siswa::all();
        return view("/modul/siakad/buatTagihan",[
            "data_siswa" => $data_siswa
        ]);
    }

    function edit_siswa(){
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        return view ('/modul/siakad/admin/editSiswa');
    }

    function dashboard_siakad(){
        $check = $this->guardRoles(['a'], 'dashboard');
        if ($check) return $check;

        $guru = $this->getGuruInfo();
        $isKepsek = $this->isKepsekOrWakasek();
        $isBendahara = $this->isBendahara();
        $isAdmin = session('role') === 'a';

        $roleTitle = 'Administrator';
        if ($isKepsek) {
            $roleTitle = ($guru && $guru->kepala_sekolah == 1) ? 'Kepala Sekolah' : 'Wakil Kepala Sekolah';
        } elseif ($isBendahara) {
            $roleTitle = 'Bendahara Sekolah';
        }

        $jumlahSiswa = siswa::count();
        $jumlahSiswaAktif = siswa::where(function ($query) {
            $query->where('aktif', true)->orWhereNull('aktif');
        })->count();
        $jumlahKelas = ruang_kelas::count();
        $jumlahMapel = \App\Models\mata_pelajaran::count();
        $jumlahJadwal = \App\Models\jadwal_pelajaran::count();
        $jumlahTagihan = slip_pembayaran_ipp::count()
            + slip_pembayaran_pangkal::count()
            + slip_pembayaran_pendidikan::count();
        $jumlahTunggakan = slip_pembayaran_ipp::where('status', false)->count()
            + slip_pembayaran_pangkal::where('status', false)->count()
            + slip_pembayaran_pendidikan::where('status', false)->count();
        $kelasDenganSiswa = ruang_kelas::query()
            ->leftJoin('siswa', 'siswa.kelas_id', '=', 'ruang_kelas.id')
            ->select('ruang_kelas.id', 'ruang_kelas.nama_ruang', DB::raw('COUNT(siswa.id) as jumlah_siswa'))
            ->groupBy('ruang_kelas.id', 'ruang_kelas.nama_ruang')
            ->orderByDesc('jumlah_siswa')
            ->limit(5)
            ->get();

        return view('/modul/siakad/admin/dasboard', compact(
            'jumlahSiswa',
            'jumlahSiswaAktif',
            'jumlahKelas',
            'jumlahMapel',
            'jumlahJadwal',
            'jumlahTagihan',
            'jumlahTunggakan',
            'kelasDenganSiswa',
            'isKepsek',
            'isBendahara',
            'isAdmin',
            'roleTitle'
        ));
    }

    function tampilanDashboardGuru(){
        $check = $this->guardRoles(['g']);
        if ($check) return $check;

        $guru_id = session('id');
        $guru = \App\Models\guru::find($guru_id);
        
        $wallas = \App\Models\wallas::with('ruangKelas')->where('guru_id', $guru_id)->first();
        $isWallas = $wallas ? true : false;

        // Walas sudah tentu menjadi guru pengajar juga, bahkan jika checkbox di modul guru dimatikan
        $isPengajar = $isWallas || ($guru && ($guru->guru_tetap || $guru->guru_honor)) || \App\Models\jadwal_pelajaran::where('guru_id', $guru_id)->exists();
        
        $hari_ini = date('l');
        $hari_indo = [
            'Monday' => 'Senin',
            'Tuesday' => 'Selasa',
            'Wednesday' => 'Rabu',
            'Thursday' => 'Kamis',
            'Friday' => 'Jumat',
            'Saturday' => 'Sabtu',
            'Sunday' => 'Minggu'
        ];
        $nama_hari = $hari_indo[$hari_ini] ?? 'Senin';
        
        $jadwal_hari_ini = collect();
        $kelas_diampu = collect();
        if ($isPengajar) {
            $jadwal_hari_ini = \App\Models\jadwal_pelajaran::with(['kelas', 'mata_pelajaran', 'jam_pelajaran'])
                                ->where('guru_id', $guru_id)
                                ->where('hari', strtolower($nama_hari))
                                ->get()
                                ->sortBy(function($j) {
                                    return $j->jam_pelajaran->jam_mulai ?? '00:00';
                                });
                                
            $kelas_mapel_ids = \App\Models\jadwal_pelajaran::where('guru_id', $guru_id)->pluck('kelas_id')->unique();
            $kelas_diampu = \App\Models\kelas::whereIn('id', $kelas_mapel_ids)->get();
        }

        // Data siswa binaan wali kelas
        $siswa_walas = collect();
        if ($isWallas && $wallas) {
            $siswa_walas = \App\Models\siswa::where('kelas_id', $wallas->kelas_id)->get();
        }

        // --- FITUR SISTEM GURU PENGGANTI (INVAL / JADWAL KOSONG) ---
        $tanggal_hari_ini = \Carbon\Carbon::today()->toDateString();

        // Fallback handler jika form/link mengirim aksi langsung ke halaman ini
        if (request()->has('aksi_pengganti')) {
            $aksi = request('aksi_pengganti');
            $idSlot = request('slot_id');

            if ($aksi === 'ambil' && $idSlot) {
                $slot = \App\Models\guru_pengganti::find($idSlot);
                if ($slot && $slot->status === 'kosong' && $slot->guru_asli_id != $guru_id && !$slot->cekBentrokDenganGuru($guru_id)) {
                    $slot->guru_pengganti_id = $guru_id;
                    $slot->status = 'diambil';
                    $slot->taken_at = now();
                    $slot->save();
                    return redirect('/sk/dsg')->with('success', 'Alhamdulillah! Anda berhasil mengambil jadwal mengajar pengganti ini.');
                }
            } elseif ($aksi === 'batal' && $idSlot) {
                $slot = \App\Models\guru_pengganti::find($idSlot);
                if ($slot && ($slot->guru_pengganti_id == $guru_id || session('role') === 'a')) {
                    $slot->guru_pengganti_id = null;
                    $slot->status = 'kosong';
                    $slot->taken_at = null;
                    $slot->save();
                    return redirect('/sk/dsg')->with('info', 'Jadwal pengganti telah dibatalkan dan statusnya kembali menjadi kosong.');
                }
            }
        }

        // Ambil semua daftar jadwal guru pengganti hari ini
        $jadwal_pengganti_hari_ini = \App\Models\guru_pengganti::with([
            'jadwal.mata_pelajaran',
            'jadwal.kelas',
            'jadwal.jam_pelajaran',
            'guruAsli',
            'guruPengganti'
        ])
        ->where('tanggal', $tanggal_hari_ini)
        ->orderByRaw("FIELD(status, 'kosong', 'diambil', 'selesai', 'dibatalkan')")
        ->orderBy('created_at', 'desc')
        ->get();

        // Evaluasi bentrok jadwal dan hak akses untuk guru yang sedang login
        foreach ($jadwal_pengganti_hari_ini as $gp) {
            $gp->is_bentrok = $gp->cekBentrokDenganGuru($guru_id);
            $gp->is_guru_asli = ($gp->guru_asli_id == $guru_id);
            $gp->is_guru_pengganti = ($gp->guru_pengganti_id == $guru_id);
        }

        $total_jadwal_kosong = $jadwal_pengganti_hari_ini->where('status', 'kosong')->count();
        $jadwal_pengganti_saya = $jadwal_pengganti_hari_ini->where('guru_pengganti_id', $guru_id)->where('status', 'diambil');

        return view("/modul/siakad/guru/dashboard_guru", compact(
            'guru', 'wallas', 'isWallas', 'isPengajar', 'jadwal_hari_ini',
            'kelas_diampu', 'nama_hari', 'siswa_walas', 'tanggal_hari_ini',
            'jadwal_pengganti_hari_ini', 'total_jadwal_kosong', 'jadwal_pengganti_saya'
        ));
    }

    /**
     * Guru mengambil jadwal mengajar yang kosong sebagai guru pengganti
     */
    public function ambilJadwalPengganti(Request $request)
    {
        $check = $this->guardRoles(['g']);
        if ($check) return $check;

        $guru_id = session('id');
        $idSlot = $request->input('id');

        $slot = \App\Models\guru_pengganti::with(['jadwal.mata_pelajaran', 'jadwal.kelas', 'jadwal.jam_pelajaran'])->find($idSlot);
        if (!$slot) {
            return redirect()->back()->with('error', 'Data jadwal pengganti tidak ditemukan.');
        }

        if ($slot->guru_asli_id == $guru_id) {
            return redirect()->back()->with('error', 'Anda tidak dapat menjadi guru pengganti pada jadwal mengajar Anda sendiri.');
        }

        if ($slot->status !== 'kosong') {
            return redirect()->back()->with('error', 'Jadwal ini sudah diambil oleh guru lain.');
        }

        if ($slot->cekBentrokDenganGuru($guru_id)) {
            return redirect()->back()->with('error', 'Jadwal mengajar ini bentrok dengan jadwal mengajar Anda yang lain.');
        }

        $slot->guru_pengganti_id = $guru_id;
        $slot->status = 'diambil';
        $slot->taken_at = now();
        $slot->save();

        $mapelNama = $slot->jadwal->mata_pelajaran->nama_mapel ?? 'Mata Pelajaran';
        $kelasNama = $slot->jadwal->kelas->nama_kelas ?? ($slot->jadwal->kelas->nama_ruang ?? 'Kelas');

        return redirect()->back()->with('success', "Alhamdulillah! Anda berhasil mengambil jadwal pengganti {$mapelNama} ({$kelasNama}).");
    }

    /**
     * Membatalkan komitmen sebagai guru pengganti (mengembalikan status menjadi kosong)
     */
    public function batalkanJadwalPengganti(Request $request)
    {
        $check = $this->guardRoles(['g', 'a']);
        if ($check) return $check;

        $guru_id = session('id');
        $idSlot = $request->input('id');

        $slot = \App\Models\guru_pengganti::find($idSlot);
        if (!$slot) {
            return redirect()->back()->with('error', 'Data jadwal pengganti tidak ditemukan.');
        }

        if ($slot->guru_pengganti_id != $guru_id && session('role') !== 'a') {
            return redirect()->back()->with('error', 'Anda tidak berwenang membatalkan jadwal pengganti ini.');
        }

        $slot->guru_pengganti_id = null;
        $slot->status = 'kosong';
        $slot->taken_at = null;
        $slot->save();

        return redirect()->back()->with('info', 'Jadwal pengganti telah dibatalkan dan statusnya kembali menjadi KOSONG.');
    }

    /**
     * Menandai jadwal mata pelajaran tertentu sebagai KOSONG (karena guru izin/tidak masuk)
     * Dapat dipanggil oleh Guru dari dashboard, Admin, atau dihubungkan ke fitur Absensi Modul Guru.
     */
    public function tandaiJadwalKosong(Request $request)
    {
        $check = $this->guardRoles(['g', 'a']);
        if ($check) return $check;

        $guru_id = session('id');
        $jadwal_id = $request->input('jadwal_pelajaran_id');
        $tanggal = $request->input('tanggal', \Carbon\Carbon::today()->toDateString());
        $alasan = $request->input('alasan_izin', 'Izin jam pelajaran');
        $tugas = $request->input('keterangan_tugas');

        $jadwal = \App\Models\jadwal_pelajaran::find($jadwal_id);
        if (!$jadwal) {
            return redirect()->back()->with('error', 'Jadwal pelajaran tidak ditemukan.');
        }

        // Pastikan hanya guru pemilik jadwal atau admin yang dapat menandai izin
        if ($jadwal->guru_id != $guru_id && session('role') !== 'a') {
            return redirect()->back()->with('error', 'Anda hanya dapat menandai jadwal mengajar Anda sendiri.');
        }

        $slot = \App\Models\guru_pengganti::where('jadwal_pelajaran_id', $jadwal_id)
                    ->where('tanggal', $tanggal)
                    ->first();

        if (!$slot) {
            $slot = new \App\Models\guru_pengganti();
            $slot->jadwal_pelajaran_id = $jadwal_id;
            $slot->guru_asli_id = $jadwal->guru_id;
            $slot->tanggal = $tanggal;
        }

        $slot->status = 'kosong';
        $slot->guru_pengganti_id = null;
        $slot->alasan_izin = $alasan;
        $slot->keterangan_tugas = $tugas;
        $slot->taken_at = null;
        $slot->save();

        return redirect()->back()->with('success', 'Jadwal mengajar berhasil ditandai sebagai status KOSONG dan kini dapat diambil oleh guru lain.');
    }
   
    function tambah_kelas(){
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        // Sinkronisasi otomatis dari Modul Guru (ruang_kelas) ke tabel kelas SIAKAD
        $ruang_kelas_all = \App\Models\ruang_kelas::all();
        foreach($ruang_kelas_all as $rk) {
            if (!\App\Models\kelas::where('nama_kelas', $rk->nama_ruang)->exists()) {
                \App\Models\kelas::create([
                    'nama_kelas' => $rk->nama_ruang
                ]);
            }
        }

        $ruang_kelas_map = $ruang_kelas_all->keyBy('nama_ruang');
        $wallas_map = \App\Models\wallas::with('guru')->get()->keyBy('kelas_id');
        $siswa_counts = \App\Models\siswa::whereNotNull('kelas_id')
            ->selectRaw('kelas_id, count(*) as total')
            ->groupBy('kelas_id')
            ->pluck('total', 'kelas_id');

        $data_kelas = \App\Models\kelas::orderBy('nama_kelas')->get();
        foreach ($data_kelas as $k) {
            $rk = $ruang_kelas_map->get($k->nama_kelas);
            $rk_id = $rk ? $rk->id : null;
            $k->ruang_id = $rk_id ?? $k->id;
            
            // Hitung siswa di kelas ini
            $k->total_siswa = ($rk_id && isset($siswa_counts[$rk_id])) ? $siswa_counts[$rk_id] : (isset($siswa_counts[$k->id]) ? $siswa_counts[$k->id] : 0);
            
            // Cek wali kelas
            $walas = $rk_id && isset($wallas_map[$rk_id]) ? $wallas_map[$rk_id] : (isset($wallas_map[$k->id]) ? $wallas_map[$k->id] : null);
            $k->nama_walas = $walas && $walas->guru ? $walas->guru->nama : null;
            
            // Ekstrak jenjang dari nama kelas (misal: "TK Kelas A Unggulan" -> "TK")
            $parts = explode(' ', trim($k->nama_kelas));
            $k->jenjang = strtoupper($parts[0] ?? 'UMUM');
        }

        $total_siswa_semua = \App\Models\siswa::whereNotNull('kelas_id')->count();
        $total_walas_terisi = $data_kelas->whereNotNull('nama_walas')->count();
        $total_walas_kosong = $data_kelas->whereNull('nama_walas')->count();

        return view("/modul/siakad/admin/tambahKelas", compact('data_kelas', 'total_siswa_semua', 'total_walas_terisi', 'total_walas_kosong'));
    }
    public function laporanAbsensiGuru(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;
        $tanggal = $request->input('tanggal', date('Y-m-d'));
        $status_filter = $request->input('status', 'semua');
        
        $carbonTanggal = \Carbon\Carbon::parse($tanggal)->locale('id');
        $hari_terpilih = strtolower($carbonTanggal->isoFormat('dddd'));
        $hari_indonesia = ucfirst($carbonTanggal->isoFormat('dddd, D MMMM Y'));

        // Ambil semua jadwal pelajaran pada hari yang sesuai dengan tanggal terpilih
        $semua_jadwal = \App\Models\jadwal_pelajaran::with(['guru', 'mata_pelajaran', 'jam_pelajaran', 'kelas'])
            ->where('hari', $hari_terpilih)
            ->get()
            ->sortBy(function($j) {
                return $j->jam_pelajaran->jam_mulai ?? '00:00';
            });

        // Ambil absensi mengajar guru yang tercatat pada tanggal tersebut
        $absensi_guru_db = \App\Models\absensi_mengajar_guru::where('tanggal', $tanggal)
            ->get()
            ->keyBy('jadwal_pelajaran_id');

        // Ambil data rekap absensi siswa per jadwal pada tanggal tersebut
        $absensi_siswa_db = \App\Models\absensi_siswa::where('tanggal', $tanggal)
            ->whereNotNull('jadwal_pelajaran_id')
            ->get()
            ->groupBy('jadwal_pelajaran_id');

        $laporan = collect();
        $total_sesi = $semua_jadwal->count();
        $total_tepat_waktu = 0;
        $total_terlambat = 0;
        $total_belum_absen = 0;

        foreach ($semua_jadwal as $jadwal) {
            $absen = $absensi_guru_db->get($jadwal->id);
            $siswa_absen = $absensi_siswa_db->get($jadwal->id, collect());
            
            $jam_mulai = $jadwal->jam_pelajaran ? \Carbon\Carbon::parse($jadwal->jam_pelajaran->jam_mulai) : null;
            $jam_batas = $jam_mulai ? $jam_mulai->copy()->addMinutes(5) : null;
            
            $status = 'belum_absen';
            $jam_masuk = null;

            if ($absen) {
                $status = $absen->status; // 'tepat_waktu' | 'terlambat'
                $jam_masuk = $absen->jam_masuk;
                if ($status === 'tepat_waktu') {
                    $total_tepat_waktu++;
                } else {
                    $total_terlambat++;
                }
            } else {
                $total_belum_absen++;
            }

            // Filter status jika ada
            if ($status_filter !== 'semua' && $status !== $status_filter) {
                continue;
            }

            $laporan->push((object)[
                'jadwal' => $jadwal,
                'guru' => $jadwal->guru,
                'mata_pelajaran' => $jadwal->mata_pelajaran,
                'kelas' => $jadwal->kelas,
                'jam_pelajaran' => $jadwal->jam_pelajaran,
                'jam_mulai' => $jam_mulai ? $jam_mulai->format('H:i') : '-',
                'jam_selesai' => $jadwal->jam_pelajaran ? substr($jadwal->jam_pelajaran->jam_selesai, 0, 5) : '-',
                'jam_batas_toleransi' => $jam_batas ? $jam_batas->format('H:i') : '-',
                'jam_masuk' => $jam_masuk,
                'status' => $status,
                'materi' => $absen->materi ?? null,
                'catatan' => $absen->catatan ?? null,
                'rekap_siswa' => [
                    'hadir' => $siswa_absen->where('status', 'h')->count(),
                    'sakit' => $siswa_absen->where('status', 's')->count(),
                    'izin'  => $siswa_absen->where('status', 'i')->count(),
                    'alpa'  => $siswa_absen->where('status', 'a')->count(),
                    'total' => $siswa_absen->count()
                ]
            ]);
        }

        $stats = [
            'total_sesi' => $total_sesi,
            'tepat_waktu' => $total_tepat_waktu,
            'terlambat' => $total_terlambat,
            'belum_absen' => $total_belum_absen
        ];

        return view('/modul/siakad/admin/laporanAbsensiGuru', compact('laporan', 'tanggal', 'hari_indonesia', 'stats', 'status_filter'));
    }

    function absenSiswa(Request $request){
        $check = $this->guardRoles(['g']);
        if ($check) return $check;

        $guru_id = session('id');
        $guru = \App\Models\guru::find($guru_id);
        $isWallas = \App\Models\wallas::where('guru_id', $guru_id)->exists();
        $isPengajar = $isWallas || ($guru && ($guru->guru_tetap || $guru->guru_honor)) || \App\Models\jadwal_pelajaran::where('guru_id', $guru_id)->exists() || \App\Models\guru_pengganti::where('guru_pengganti_id', $guru_id)->exists();
        if (!$isPengajar) {
            return redirect('/sk/dsg')->with('error', 'Status Anda pada modul guru bukan sebagai Guru Pengajar.');
        }

        $tanggal = $request->input('tanggal', date('Y-m-d'));
        $carbonTanggal = \Carbon\Carbon::parse($tanggal)->locale('id');
        $hari_terpilih = strtolower($carbonTanggal->isoFormat('dddd'));
        $hari_indonesia = ucfirst($carbonTanggal->isoFormat('dddd, D MMMM Y'));
        
        // Ambil jadwal mengajar reguler guru pada hari tanggal terpilih
        $jadwal_reguler = \App\Models\jadwal_pelajaran::with(['kelas', 'mata_pelajaran', 'jam_pelajaran', 'guru'])
            ->where('guru_id', $guru_id)
            ->where('hari', $hari_terpilih)
            ->get()
            ->map(function($j) use ($tanggal) {
                $j->is_pengganti = false;
                $inval = \App\Models\guru_pengganti::with('guruPengganti')
                    ->where('jadwal_pelajaran_id', $j->id)
                    ->where('tanggal', $tanggal)
                    ->first();
                $j->inval_status = $inval;
                return $j;
            });

        // Ambil jadwal di mana guru ini bertindak sebagai GURU PENGGANTI (INVAL) pada tanggal ini
        $substitutions = \App\Models\guru_pengganti::with(['guruAsli', 'guruPengganti'])
            ->where('guru_pengganti_id', $guru_id)
            ->where('tanggal', $tanggal)
            ->where('status', 'diambil')
            ->get()
            ->keyBy('jadwal_pelajaran_id');

        $jadwal_pengganti = collect();
        if ($substitutions->isNotEmpty()) {
            $jadwal_pengganti = \App\Models\jadwal_pelajaran::with(['kelas', 'mata_pelajaran', 'jam_pelajaran', 'guru'])
                ->whereIn('id', $substitutions->keys())
                ->get()
                ->map(function($j) use ($substitutions) {
                    $j->is_pengganti = true;
                    $j->sub_info = $substitutions->get($j->id);
                    return $j;
                });
        }

        // Gabungkan jadwal reguler & pengganti, lalu urutkan sesuai jam mulai
        $jadwal_hari_ini = $jadwal_reguler->concat($jadwal_pengganti)->sortBy(function($j) {
            return $j->jam_pelajaran->jam_mulai ?? '00:00';
        });

        // Ambil data absensi guru untuk semua jadwal hari itu
        $absensi_guru_semua = \App\Models\absensi_mengajar_guru::whereIn('jadwal_pelajaran_id', $jadwal_hari_ini->pluck('id'))
            ->where('tanggal', $tanggal)
            ->get()
            ->keyBy('jadwal_pelajaran_id');

        // Ambil data absensi siswa untuk semua jadwal hari itu
        $absensi_siswa_semua = \App\Models\absensi_siswa::whereIn('jadwal_pelajaran_id', $jadwal_hari_ini->pluck('id'))
            ->where('tanggal', $tanggal)
            ->get()
            ->groupBy('jadwal_pelajaran_id');
            
        $jadwal_id = $request->input('jadwal_id');
        if (!$jadwal_id && $jadwal_hari_ini->isNotEmpty()) {
            $sekarang_time = now()->format('H:i:s');
            $sesi_aktif = $jadwal_hari_ini->first(function($j) use ($sekarang_time) {
                $mulai = $j->jam_pelajaran->jam_mulai ?? '00:00:00';
                $selesai = $j->jam_pelajaran->jam_selesai ?? '23:59:59';
                return $sekarang_time >= $mulai && $sekarang_time <= $selesai;
            });
            $jadwal_id = $sesi_aktif ? $sesi_aktif->id : $jadwal_hari_ini->first()->id;
        }

        $siswa = collect();
        $absensi_db = collect();
        $jadwal_terpilih = null;
        $absen_guru = null;
        $toleransi_info = null;
        
        if ($jadwal_id) {
            $jadwal_terpilih = \App\Models\jadwal_pelajaran::with(['kelas', 'mata_pelajaran', 'jam_pelajaran', 'guru'])->find($jadwal_id);
            $isGuruAsli = ($jadwal_terpilih && $jadwal_terpilih->guru_id == $guru_id);
            $subRecord = $jadwal_terpilih ? \App\Models\guru_pengganti::with('guruAsli')
                ->where('jadwal_pelajaran_id', $jadwal_terpilih->id)
                ->where('guru_pengganti_id', $guru_id)
                ->where('tanggal', $tanggal)
                ->where('status', 'diambil')
                ->first() : null;
            $isGuruPengganti = !is_null($subRecord);

            if ($jadwal_terpilih && ($isGuruAsli || $isGuruPengganti)) {
                $jadwal_terpilih->is_pengganti = $isGuruPengganti;
                $jadwal_terpilih->sub_info = $subRecord;

                // Sinkronisasi kelas ke ruang_kelas
                $nama_kelas = $jadwal_terpilih->kelas->nama_kelas ?? '';
                $ruang_kelas = \App\Models\ruang_kelas::where('nama_ruang', $nama_kelas)->first();
                $ruang_kelas_id = $ruang_kelas ? $ruang_kelas->id : $jadwal_terpilih->kelas_id;

                $siswa = \App\Models\siswa::where('kelas_id', $ruang_kelas_id)->orderBy('nama')->get();
                $absensi_db = \App\Models\absensi_siswa::where('jadwal_pelajaran_id', $jadwal_id)
                    ->where('tanggal', $tanggal)
                    ->get()
                    ->keyBy('siswa_id');

                $absen_guru = $absensi_guru_semua->get($jadwal_id);

                $jam_mulai = $jadwal_terpilih->jam_pelajaran ? \Carbon\Carbon::parse($jadwal_terpilih->jam_pelajaran->jam_mulai) : null;
                $jam_buka = $jam_mulai ? $jam_mulai->copy()->subMinutes(5) : null; // Buka 5 mnt sebelum bel
                $jam_batas = $jam_mulai ? $jam_mulai->copy()->addMinutes(5) : null; // Toleransi 5 mnt setelah bel
                $sekarang = now();
                $is_today = ($tanggal === date('Y-m-d'));

                // Cek apakah belum boleh absen (terlalu dini sebelum waktu buka)
                $terlalu_dini = false;
                if ($is_today && !$absen_guru) {
                    $terlalu_dini = $jam_buka && ($sekarang->format('H:i:s') < $jam_buka->format('H:i:s'));
                }

                $estimasi = 'tepat_waktu';
                if ($is_today) {
                    if ($terlalu_dini) {
                        $estimasi = 'belum_buka';
                    } else if ($jam_batas && $sekarang->format('H:i:s') <= $jam_batas->format('H:i:s')) {
                        $estimasi = 'tepat_waktu';
                    } else {
                        $estimasi = 'terlambat';
                    }
                } else if ($tanggal < date('Y-m-d')) {
                    $estimasi = 'terlambat';
                }

                $toleransi_info = [
                    'jam_mulai' => $jam_mulai ? $jam_mulai->format('H:i') : '-',
                    'jam_selesai' => $jadwal_terpilih->jam_pelajaran ? substr($jadwal_terpilih->jam_pelajaran->jam_selesai, 0, 5) : '-',
                    'jam_buka' => $jam_buka ? $jam_buka->format('H:i') : '-',
                    'jam_batas' => $jam_batas ? $jam_batas->format('H:i') : '-',
                    'estimasi_status' => $estimasi,
                    'terlalu_dini' => $terlalu_dini,
                    'is_today' => $is_today
                ];
            }
        }
        
        $rekap_siswa = [
            'total' => $siswa->count(),
            'hadir' => $absensi_db->where('status', 'h')->count(),
            'sakit' => $absensi_db->where('status', 's')->count(),
            'izin'  => $absensi_db->where('status', 'i')->count(),
            'alpa'  => $absensi_db->where('status', 'a')->count(),
        ];

        return view("/modul/siakad/guru/absensiMapel", compact(
            'jadwal_hari_ini', 'siswa', 'absensi_db', 'tanggal', 'jadwal_id', 'jadwal_terpilih', 
            'absen_guru', 'toleransi_info', 'rekap_siswa', 'hari_indonesia', 'absensi_guru_semua', 'absensi_siswa_semua'
        ));
    }

    public function simpanAbsensiMapel(Request $request) {
        $check = $this->guardRoles(['g']);
        if ($check) return $check;

        $guru_id = session('id');
        $jadwal_id = $request->input('jadwal_id');
        $tanggal = $request->input('tanggal', date('Y-m-d'));
        $absensi = $request->input('absensi', []);
        $materi = $request->input('materi') ?: 'Pertemuan Pembelajaran Rutin';
        $catatan = $request->input('catatan') ?? $request->input('catatan_jurnal');
        $aksi = $request->input('aksi', 'simpan_semua');
        
        if ($tanggal > date('Y-m-d')) {
            return redirect()->back()->with('error', 'Tidak dapat melakukan absensi untuk tanggal di masa depan.');
        }

        $jadwal = \App\Models\jadwal_pelajaran::with(['jam_pelajaran', 'mata_pelajaran', 'kelas'])->find($jadwal_id);
        $isGuruAsli = ($jadwal && $jadwal->guru_id == $guru_id);
        $isGuruPengganti = $jadwal ? \App\Models\guru_pengganti::where('jadwal_pelajaran_id', $jadwal->id)
            ->where('guru_pengganti_id', $guru_id)
            ->where('tanggal', $tanggal)
            ->where('status', 'diambil')
            ->exists() : false;

        if (!$jadwal || (!$isGuruAsli && !$isGuruPengganti)) {
            return redirect()->back()->with('error', 'Jadwal mengajar tidak valid atau Anda tidak memiliki hak akses pada sesi ini.');
        }

        // Cek & Rekam Kehadiran Guru Mengajar
        $absen_guru = \App\Models\absensi_mengajar_guru::where('jadwal_pelajaran_id', $jadwal_id)
            ->where('tanggal', $tanggal)
            ->first();

        $jam_mulai_str = $jadwal->jam_pelajaran->jam_mulai ?? '07:00:00';
        $jam_mulai = \Carbon\Carbon::parse($jam_mulai_str);
        $jam_buka = $jam_mulai->copy()->subMinutes(5); // buka 5 menit sebelum jam mulai
        $jam_batas = $jam_mulai->copy()->addMinutes(5); // batas toleransi 5 menit setelah jam mulai
        $sekarang = now();

        // 1. TAHAP 1: PRESENSI MASUK GURU & JURNAL MATERI
        if ($aksi === 'presensi_guru') {
            // Validasi Anti-Kecurangan Absen Terlalu Dini
            if (!$absen_guru && $tanggal === date('Y-m-d')) {
                if ($sekarang->format('H:i:s') < $jam_buka->format('H:i:s')) {
                    return redirect()->back()->with('error', 'Presensi belum dapat dilakukan. Sesi ini baru dapat dibuka mulai pukul ' . $jam_buka->format('H:i') . ' WIB (5 menit sebelum jam mulai).');
                }
            }

            if (!$absen_guru) {
                if ($tanggal === date('Y-m-d')) {
                    $jam_masuk = $sekarang->format('H:i:s');
                    $status_guru = ($jam_masuk <= $jam_batas->format('H:i:s')) ? 'tepat_waktu' : 'terlambat';
                } else if ($tanggal < date('Y-m-d')) {
                    // Input susulan setelah hari H dianggap terlambat
                    $status_guru = 'terlambat';
                    $jam_masuk = $jam_batas->copy()->addMinutes(15)->format('H:i:s');
                } else {
                    $status_guru = 'tepat_waktu';
                    $jam_masuk = $jam_mulai->format('H:i:s');
                }

                \App\Models\absensi_mengajar_guru::create([
                    'jadwal_pelajaran_id' => $jadwal_id,
                    'guru_id' => $guru_id,
                    'tanggal' => $tanggal,
                    'jam_masuk' => $jam_masuk,
                    'status' => $status_guru,
                    'materi' => $materi,
                    'catatan' => $catatan
                ]);

                $status_badge = ($status_guru === 'tepat_waktu') ? 'Tepat Waktu' : 'Terlambat';
                return redirect("/sk/ass?tanggal={$tanggal}&jadwal_id={$jadwal_id}#tahap-siswa")->with('success', "Presensi masuk kelas Anda berhasil dicatat ({$status_badge} pukul " . substr($jam_masuk, 0, 5) . " WIB)! Silakan lanjutkan pengisian absensi siswa di bawah.");
            } else {
                // Perbarui materi atau catatan jurnal jika sudah presensi sebelumnya
                $absen_guru->update([
                    'materi' => $materi,
                    'catatan' => $catatan
                ]);
                return redirect("/sk/ass?tanggal={$tanggal}&jadwal_id={$jadwal_id}")->with('success', "Materi & catatan jurnal mengajar berhasil diperbarui.");
            }
        }

        // 2. TAHAP 2: SIMPAN PRESENSI SISWA
        if ($aksi === 'absensi_siswa' || !empty($absensi)) {
            // Pastikan guru telah melakukan presensi masuk terlebih dahulu
            if (!$absen_guru) {
                return redirect("/sk/ass?tanggal={$tanggal}&jadwal_id={$jadwal_id}")->with('error', 'Harap lakukan presensi masuk kelas dan isi materi pembelajaran terlebih dahulu sebelum mengisi absensi siswa.');
            }

            // Sinkronisasi kelas jadwal ke ruang_kelas
            $nama_kelas = $jadwal->kelas->nama_kelas ?? ($jadwal->kelas->nama_ruang ?? '');
            $ruang_kelas = \App\Models\ruang_kelas::where('nama_ruang', $nama_kelas)->first();
            $ruang_kelas_id = $jadwal->kelas->ruang_kelas_id ?? ($ruang_kelas ? $ruang_kelas->id : null);

            // Simpan Absensi Siswa
            foreach ($absensi as $siswa_id => $data) {
                $siswa_obj = \App\Models\siswa::find($siswa_id);
                $kelas_id_to_save = $ruang_kelas_id ?? ($siswa_obj ? $siswa_obj->kelas_id : $jadwal->kelas_id);

                \App\Models\absensi_siswa::updateOrCreate(
                    [
                        'jadwal_pelajaran_id' => $jadwal_id,
                        'siswa_id' => $siswa_id,
                        'tanggal' => $tanggal
                    ],
                    [
                        'kelas_id' => $kelas_id_to_save,
                        'guru_id' => $guru_id,
                        'status' => $data['status'] ?? 'h',
                        'keterangan' => $data['keterangan'] ?? null
                    ]
                );
            }

            // Update catatan materi opsional jika dikirimkan bersamaan
            if ($request->filled('materi')) {
                $absen_guru->update([
                    'materi' => $materi,
                    'catatan' => $catatan
                ]);
            }

            return redirect("/sk/ass?tanggal={$tanggal}&jadwal_id={$jadwal_id}")->with('success', 'Data absensi siswa (' . count($absensi) . ' siswa) berhasil disimpan!');
        }

        return redirect()->back()->with('info', 'Tidak ada data presensi yang diperbarui.');
    }

    function profilGuru(){
        $check = $this->guardRoles(['g']);
        if ($check) return $check;

        $guru_id = session('id');
        $guru = \App\Models\guru::with(['getCabang', 'getSekolah'])->find($guru_id);
        $wallas = \App\Models\wallas::with('ruangKelas')->where('guru_id', $guru_id)->first();
        $total_jadwal = \App\Models\jadwal_pelajaran::where('guru_id', $guru_id)->count();
        return view("/modul/siakad/guru/profilGuru", compact('guru', 'wallas', 'total_jadwal'));
    }

    function slipPembayaranGuru(Request $request){
        $check = $this->guardRoles(['a'], 'admin_only');
        if ($check) return $check;

        $bulan = $request->query('bulan', date('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $bulan)) {
            $bulan = date('Y-m');
        }
        $carbonBulan = \Carbon\Carbon::createFromFormat('Y-m', $bulan)->locale('id');

        $sekolah_id = $request->query('sekolah_id');
        $status_pegawai = $request->query('status');
        $search = $request->query('q');

        // Query Guru
        $guru_query = \App\Models\guru::with(['getSekolah', 'getCabang', 'getGaji']);

        if ($sekolah_id) {
            $guru_query->where('sekolah_id', $sekolah_id);
        }

        if ($status_pegawai === 'tetap') {
            $guru_query->where('guru_tetap', 1);
        } elseif ($status_pegawai === 'honor') {
            $guru_query->where('guru_honor', 1);
        } elseif ($status_pegawai === 'wallas') {
            $wallas_guru_ids = \App\Models\wallas::pluck('guru_id')->toArray();
            $guru_query->whereIn('id', $wallas_guru_ids);
        }

        if ($search) {
            $guru_query->where(function($q) use ($search) {
                $q->where('nama', 'like', "%{$search}%")
                  ->orWhere('nig', 'like', "%{$search}%");
            });
        }

        $all_guru = $guru_query->orderBy('nama', 'asc')->get();

        // Ambil semua wali kelas sekaligus
        $all_wallas = \App\Models\wallas::with('ruangKelas')->get()->keyBy('guru_id');

        // Ambil jadwal mengajar per guru sekaligus
        $jadwal_counts = \App\Models\jadwal_pelajaran::selectRaw('guru_id, count(*) as total')
            ->groupBy('guru_id')
            ->pluck('total', 'guru_id');

        // Ambil presensi mengajar guru pada bulan terpilih
        $absensi_bulan = \App\Models\absensi_mengajar_guru::with(['jadwal.mata_pelajaran', 'jadwal.kelas', 'jadwal.jam_pelajaran'])
            ->where('tanggal', 'like', "{$bulan}%")
            ->orderBy('tanggal', 'desc')
            ->get()
            ->groupBy('guru_id');

        // Hitung data dan rekapitulasi per guru
        $data_guru_rekap = [];
        $total_seluruh_sesi = 0;
        $total_seluruh_tepat_waktu = 0;
        $total_seluruh_terlambat = 0;

        foreach ($all_guru as $g) {
            $wallas = $all_wallas->get($g->id);
            $jadwal_mingguan = $jadwal_counts->get($g->id, 0);
            $absen_list = $absensi_bulan->get($g->id, collect());

            $total_sesi = $absen_list->count();
            $tepat_waktu = $absen_list->where('status', 'tepat_waktu')->count();
            $terlambat = $absen_list->where('status', 'terlambat')->count();
            $indeks = $total_sesi > 0 ? round(($tepat_waktu / $total_sesi) * 100) : 100;

            $total_seluruh_sesi += $total_sesi;
            $total_seluruh_tepat_waktu += $tepat_waktu;
            $total_seluruh_terlambat += $terlambat;

            $data_guru_rekap[] = [
                'guru' => $g,
                'wallas' => $wallas,
                'jadwal_mingguan' => $jadwal_mingguan,
                'total_sesi' => $total_sesi,
                'tepat_waktu' => $tepat_waktu,
                'terlambat' => $terlambat,
                'indeks_disiplin' => $indeks,
                'gaji' => $g->getGaji,
                'log_absen' => $absen_list->values()
            ];
        }

        // Hitung KPI Stats
        $stats = [
            'total_guru' => \App\Models\guru::count(),
            'guru_tetap' => \App\Models\guru::where('guru_tetap', 1)->count(),
            'guru_honor' => \App\Models\guru::where('guru_honor', 1)->count(),
            'total_wallas' => \App\Models\wallas::count(),
            'total_sesi_bulan' => $total_seluruh_sesi,
            'tepat_waktu_bulan' => $total_seluruh_tepat_waktu,
            'terlambat_bulan' => $total_seluruh_terlambat,
            'rata_disiplin' => $total_seluruh_sesi > 0 ? round(($total_seluruh_tepat_waktu / $total_seluruh_sesi) * 100) : 100
        ];

        $data_sekolah = \App\Models\jenis_sekolah::all();

        return view('modul.siakad.admin.slipPembayaranGuru', compact(
            'data_guru_rekap',
            'stats',
            'bulan',
            'carbonBulan',
            'data_sekolah',
            'sekolah_id',
            'status_pegawai',
            'search'
        ));
    }
    function tampilanPembayaranPemeliharaan(Request $request){
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;

        $q = trim($request->input('q', ''));
        $jenis = $request->input('jenis', ''); // all, ipp, pangkal, pendidikan
        $status = $request->input('status', ''); // all, lunas, menunggak, cicilan
        $kelas_id = $request->input('kelas_id', '');
        $tanggal_mulai = $request->input('tanggal_mulai', '');
        $tanggal_akhir = $request->input('tanggal_akhir', '');

        $all_records = collect();

        // 1. DATA IPP
        if (empty($jenis) || $jenis === 'all' || $jenis === 'ipp') {
            $ippQuery = slip_pembayaran_ipp::with(['siswa.kelas', 'siswa.sekolah', 'siswa.tahunAjaran']);

            if (!empty($q)) {
                $ippQuery->whereHas('siswa', function($sq) use ($q) {
                    $sq->where('nama', 'like', "%{$q}%")
                       ->orWhere('nis', 'like', "%{$q}%");
                });
            }
            if (!empty($kelas_id)) {
                $ippQuery->whereHas('siswa', function($sq) use ($kelas_id) {
                    $sq->where('kelas_id', $kelas_id);
                });
            }
            if (!empty($tanggal_mulai)) {
                $ippQuery->whereDate('created_at', '>=', $tanggal_mulai);
            }
            if (!empty($tanggal_akhir)) {
                $ippQuery->whereDate('created_at', '<=', $tanggal_akhir);
            }

            $ippData = $ippQuery->get();
            foreach ($ippData as $item) {
                $nominal = (float) $item->nominal;
                $dibayar = (float) ($item->jumlah_dibayar ?? 0);
                $isLunas = (bool) $item->status || ($nominal > 0 && $dibayar >= $nominal);
                $sisa = max(0, $nominal - $dibayar);
                $itemStatus = $isLunas ? 'lunas' : ($dibayar > 0 ? 'cicilan' : 'menunggak');

                if (!empty($status) && $status !== 'all') {
                    if ($status === 'lunas' && !$isLunas) continue;
                    if ($status === 'menunggak' && ($isLunas || $dibayar > 0)) continue;
                    if ($status === 'cicilan' && ($isLunas || $dibayar == 0)) continue;
                }

                $tglAwal = $item->tanggal_awal ? Carbon::parse($item->tanggal_awal) : ($item->created_at ? Carbon::parse($item->created_at) : now());
                $all_records->push((object)[
                    'id' => $item->id,
                    'kode' => 'IPP-' . str_pad($item->id, 4, '0', STR_PAD_LEFT),
                    'tipe' => 'ipp',
                    'tipe_label' => 'SPP / IPP Bulanan',
                    'tipe_badge' => 'badge-ipp',
                    'deskripsi' => 'SPP ' . $tglAwal->locale('id')->isoFormat('MMMM Y'),
                    'tanggal' => $tglAwal,
                    'tanggal_raw' => $item->created_at ? Carbon::parse($item->created_at)->format('Y-m-d') : $tglAwal->format('Y-m-d'),
                    'tanggal_bayar_formatted' => ($item->created_at ? Carbon::parse($item->created_at) : $tglAwal)->locale('id')->isoFormat('D MMM Y'),
                    'created_at' => $item->created_at ? Carbon::parse($item->created_at) : $tglAwal,
                    'siswa_id' => $item->siswa_id,
                    'siswa' => $item->siswa,
                    'nama_siswa' => $item->siswa->nama ?? 'Siswa #' . $item->siswa_id,
                    'nis' => $item->siswa->nis ?? '-',
                    'nama_kelas' => ($item->siswa && $item->siswa->kelas) ? $item->siswa->kelas->nama_ruang : 'Belum Ditentukan',
                    'kelas_id' => $item->siswa->kelas_id ?? null,
                    'nama_sekolah' => ($item->siswa && $item->siswa->sekolah) ? $item->siswa->sekolah->jenis : '-',
                    'nominal' => $nominal,
                    'dibayar' => $dibayar,
                    'sisa' => $sisa,
                    'is_lunas' => $isLunas,
                    'status_label' => $isLunas ? 'Lunas' : ($dibayar > 0 ? 'Dicicil' : 'Menunggak'),
                    'status_key' => $itemStatus,
                ]);
            }
        }

        // 2. DATA PANGKAL
        if (empty($jenis) || $jenis === 'all' || $jenis === 'pangkal') {
            $pangkalQuery = slip_pembayaran_pangkal::with(['siswa.kelas', 'siswa.sekolah', 'siswa.tahunAjaran']);

            if (!empty($q)) {
                $pangkalQuery->whereHas('siswa', function($sq) use ($q) {
                    $sq->where('nama', 'like', "%{$q}%")
                       ->orWhere('nis', 'like', "%{$q}%");
                });
            }
            if (!empty($kelas_id)) {
                $pangkalQuery->whereHas('siswa', function($sq) use ($kelas_id) {
                    $sq->where('kelas_id', $kelas_id);
                });
            }
            if (!empty($tanggal_mulai)) {
                $pangkalQuery->whereDate('created_at', '>=', $tanggal_mulai);
            }
            if (!empty($tanggal_akhir)) {
                $pangkalQuery->whereDate('created_at', '<=', $tanggal_akhir);
            }

            $pangkalData = $pangkalQuery->get();
            foreach ($pangkalData as $item) {
                $nominal = (float) $item->nominal;
                $dibayar = (float) ($item->jumlah_di_bayar ?? 0);
                $isLunas = (bool) $item->status || ($nominal > 0 && $dibayar >= $nominal);
                $sisa = max(0, $nominal - $dibayar);
                $itemStatus = $isLunas ? 'lunas' : ($dibayar > 0 ? 'cicilan' : 'menunggak');

                if (!empty($status) && $status !== 'all') {
                    if ($status === 'lunas' && !$isLunas) continue;
                    if ($status === 'menunggak' && ($isLunas || $dibayar > 0)) continue;
                    if ($status === 'cicilan' && ($isLunas || $dibayar == 0)) continue;
                }

                $tgl = $item->created_at ? Carbon::parse($item->created_at) : now();
                $all_records->push((object)[
                    'id' => $item->id,
                    'kode' => 'PKL-' . str_pad($item->id, 4, '0', STR_PAD_LEFT),
                    'tipe' => 'pangkal',
                    'tipe_label' => 'Uang Pangkal Masuk',
                    'tipe_badge' => 'badge-pangkal',
                    'deskripsi' => 'Uang Pangkal Santri/Siswa',
                    'tanggal' => $tgl,
                    'tanggal_raw' => $tgl->format('Y-m-d'),
                    'tanggal_bayar_formatted' => $tgl->locale('id')->isoFormat('D MMM Y'),
                    'created_at' => $tgl,
                    'siswa_id' => $item->siswa_id,
                    'siswa' => $item->siswa,
                    'nama_siswa' => $item->siswa->nama ?? 'Siswa #' . $item->siswa_id,
                    'nis' => $item->siswa->nis ?? '-',
                    'nama_kelas' => ($item->siswa && $item->siswa->kelas) ? $item->siswa->kelas->nama_ruang : 'Belum Ditentukan',
                    'kelas_id' => $item->siswa->kelas_id ?? null,
                    'nama_sekolah' => ($item->siswa && $item->siswa->sekolah) ? $item->siswa->sekolah->jenis : '-',
                    'nominal' => $nominal,
                    'dibayar' => $dibayar,
                    'sisa' => $sisa,
                    'is_lunas' => $isLunas,
                    'status_label' => $isLunas ? 'Lunas' : ($dibayar > 0 ? 'Dicicil' : 'Menunggak'),
                    'status_key' => $itemStatus,
                ]);
            }
        }

        // 3. DATA PENDIDIKAN
        if (empty($jenis) || $jenis === 'all' || $jenis === 'pendidikan') {
            $pendidikanQuery = slip_pembayaran_pendidikan::with(['siswa.kelas', 'siswa.sekolah', 'siswa.tahunAjaran']);

            if (!empty($q)) {
                $pendidikanQuery->whereHas('siswa', function($sq) use ($q) {
                    $sq->where('nama', 'like', "%{$q}%")
                       ->orWhere('nis', 'like', "%{$q}%");
                });
            }
            if (!empty($kelas_id)) {
                $pendidikanQuery->whereHas('siswa', function($sq) use ($kelas_id) {
                    $sq->where('kelas_id', $kelas_id);
                });
            }
            if (!empty($tanggal_mulai)) {
                $pendidikanQuery->whereDate('created_at', '>=', $tanggal_mulai);
            }
            if (!empty($tanggal_akhir)) {
                $pendidikanQuery->whereDate('created_at', '<=', $tanggal_akhir);
            }

            $pendidikanData = $pendidikanQuery->get();
            foreach ($pendidikanData as $item) {
                $nominal = (float) $item->nominal;
                $dibayar = (float) ($item->jumlah_di_bayar ?? 0);
                $isLunas = (bool) $item->status || ($nominal > 0 && $dibayar >= $nominal);
                $sisa = max(0, $nominal - $dibayar);
                $itemStatus = $isLunas ? 'lunas' : ($dibayar > 0 ? 'cicilan' : 'menunggak');

                if (!empty($status) && $status !== 'all') {
                    if ($status === 'lunas' && !$isLunas) continue;
                    if ($status === 'menunggak' && ($isLunas || $dibayar > 0)) continue;
                    if ($status === 'cicilan' && ($isLunas || $dibayar == 0)) continue;
                }

                $tgl = $item->created_at ? Carbon::parse($item->created_at) : now();
                $all_records->push((object)[
                    'id' => $item->id,
                    'kode' => 'PDD-' . str_pad($item->id, 4, '0', STR_PAD_LEFT),
                    'tipe' => 'pendidikan',
                    'tipe_label' => 'Dana Pendidikan',
                    'tipe_badge' => 'badge-pendidikan',
                    'deskripsi' => 'Pengembangan Pendidikan & Sarana',
                    'tanggal' => $tgl,
                    'tanggal_raw' => $tgl->format('Y-m-d'),
                    'tanggal_bayar_formatted' => $tgl->locale('id')->isoFormat('D MMM Y'),
                    'created_at' => $tgl,
                    'siswa_id' => $item->siswa_id,
                    'siswa' => $item->siswa,
                    'nama_siswa' => $item->siswa->nama ?? 'Siswa #' . $item->siswa_id,
                    'nis' => $item->siswa->nis ?? '-',
                    'nama_kelas' => ($item->siswa && $item->siswa->kelas) ? $item->siswa->kelas->nama_ruang : 'Belum Ditentukan',
                    'kelas_id' => $item->siswa->kelas_id ?? null,
                    'nama_sekolah' => ($item->siswa && $item->siswa->sekolah) ? $item->siswa->sekolah->jenis : '-',
                    'nominal' => $nominal,
                    'dibayar' => $dibayar,
                    'sisa' => $sisa,
                    'is_lunas' => $isLunas,
                    'status_label' => $isLunas ? 'Lunas' : ($dibayar > 0 ? 'Dicicil' : 'Menunggak'),
                    'status_key' => $itemStatus,
                ]);
            }
        }

        // Urutkan transaksi terbaru di atas
        $sorted_records = $all_records->sortByDesc(function($item) {
            return $item->created_at ? $item->created_at->timestamp : 0;
        })->values();

        // Statistik ringkasan
        $total_transaksi = $sorted_records->count();
        $total_nominal = $sorted_records->sum('nominal');
        $total_terbayar = $sorted_records->sum('dibayar');
        $total_sisa = $sorted_records->sum('sisa');
        $total_lunas = $sorted_records->where('is_lunas', true)->count();
        $total_menunggak = $sorted_records->where('is_lunas', false)->count();

        // Pagination
        $perPage = 10;
        $currentPage = \Illuminate\Pagination\Paginator::resolveCurrentPage() ?: 1;
        $currentItems = $sorted_records->slice(($currentPage - 1) * $perPage, $perPage)->all();
        $paginated_records = new \Illuminate\Pagination\LengthAwarePaginator(
            $currentItems,
            $sorted_records->count(),
            $perPage,
            $currentPage,
            ['path' => \Illuminate\Pagination\Paginator::resolveCurrentPath(), 'query' => $request->query()]
        );

        $daftar_siswa = siswa::with('kelas')->where('aktif', 1)->orderBy('nama')->get();
        if ($daftar_siswa->isEmpty()) {
            $daftar_siswa = siswa::with('kelas')->orderBy('nama')->get();
        }
        $daftar_kelas = ruang_kelas::orderBy('nama_ruang')->get();

        return view("/modul/siakad/admin/pemeliharaan", compact(
            'paginated_records',
            'total_transaksi',
            'total_nominal',
            'total_terbayar',
            'total_sisa',
            'total_lunas',
            'total_menunggak',
            'daftar_siswa',
            'daftar_kelas',
            'q',
            'jenis',
            'status',
            'kelas_id',
            'tanggal_mulai',
            'tanggal_akhir'
        ));
    }

    function tambahTagihan_Siswa(Request $request){
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;

        $is_manual = $request->boolean('is_manual') || $request->filled('jumlah_dibayar') || $request->filled('tanggal_bayar');
        $nominal = (float) str_replace(['.', ','], ['', '.'], $request->nominal ?? 0);
        $jumlah_dibayar = (float) str_replace(['.', ','], ['', '.'], $request->jumlah_dibayar ?? 0);

        $status = false;
        if ($request->has('status') && $request->status !== null && $request->status !== '') {
            $status = in_array(strtolower((string)$request->status), ['1', 'lunas', 'true']);
        } elseif ($nominal > 0 && $jumlah_dibayar >= $nominal) {
            $status = true;
        }

        $tanggal_bayar = $request->tanggal_bayar ? Carbon::parse($request->tanggal_bayar) : Carbon::now();

        if ($request->jenis_pembayaran == "ipp"){
            if ($is_manual) {
                $tgl_awal = $request->tanggal_awal ? Carbon::parse($request->tanggal_awal)->startOfMonth() : $tanggal_bayar->copy()->startOfMonth();
                $dibayar_final = $status ? ($jumlah_dibayar > 0 ? $jumlah_dibayar : $nominal) : $jumlah_dibayar;
                slip_pembayaran_ipp::create([
                    "nominal" => $nominal,
                    "jumlah_dibayar" => $dibayar_final,
                    "status" => $status ? 1 : 0,
                    "tanggal_awal" => $tgl_awal,
                    "siswa_id" => $request->siswa_id,
                    "created_at" => $tanggal_bayar,
                    "updated_at" => $tanggal_bayar,
                ]);
            } else {
                $data_awal_bulan = Carbon::parse($request->tanggal_mulai)->startOfMonth();
                $data_akhir_bulan = Carbon::parse($request->tanggal_akhir)->startOfMonth();
                while ($data_awal_bulan->lte($data_akhir_bulan)){
                    slip_pembayaran_ipp::create([
                        "nominal" => $nominal,
                        "tanggal_awal" => $data_awal_bulan,
                        "siswa_id" => $request->siswa_id
                    ]);

                    $data_awal_bulan->addMonth();
                }
            }
        }elseif ($request->jenis_pembayaran == "pangkal"){
            $dibayar_final = $status ? ($jumlah_dibayar > 0 ? $jumlah_dibayar : $nominal) : $jumlah_dibayar;
            slip_pembayaran_pangkal::create([
                "nominal" => $nominal,
                "jumlah_di_bayar" => $dibayar_final,
                "status" => $status ? 1 : 0,
                "siswa_id" => $request->siswa_id,
                "created_at" => $tanggal_bayar,
                "updated_at" => $tanggal_bayar,
            ]);
        }else{
            $dibayar_final = $status ? ($jumlah_dibayar > 0 ? $jumlah_dibayar : $nominal) : $jumlah_dibayar;
            slip_pembayaran_pendidikan::create([
                "nominal" => $nominal,
                "jumlah_di_bayar" => $dibayar_final,
                "status" => $status ? 1 : 0,
                "siswa_id" => $request->siswa_id,
                "created_at" => $tanggal_bayar,
                "updated_at" => $tanggal_bayar,
            ]);
        }
        return back()->with("success", $is_manual ? "Berhasil mencatat transaksi pembayaran manual!" : "Berhasil buat tagihan!");
    }

    function tampilanPembayaranIpp_siswa(){
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;

        $data_slip_ipp = slip_pembayaran_ipp::paginate(5)->onEachSide(1);
        $data_kelas = ruang_kelas::all();
        $jumlah_total_bayar_lunas = slip_pembayaran_ipp::where("status",true)->sum("jumlah_dibayar");
        return view ('/modul/siakad/admin/pembayaran',[
            "data_slip_ipp" => $data_slip_ipp,
            "data_ruang_kelas" => $data_kelas,
            "total_bayar_lunas" => $jumlah_total_bayar_lunas
        ]);
    }

    function tampilanPembayaranPangkal(){
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;

        $data_slip_pangkal = slip_pembayaran_pangkal::paginate(5)->onEachSide(1);
        $data_kelas = ruang_kelas::all();
        $target_pangkal_belum_lunas = slip_pembayaran_pangkal::sum("nominal");
        $total_lunas_pangkal = slip_pembayaran_pangkal::sum("jumlah_di_bayar");
        $total_target_pangkal = $target_pangkal_belum_lunas  - $total_lunas_pangkal;
        $total_siswa_lunas = slip_pembayaran_pangkal::where("status",true)->count();
        $total_siswa_belum_lunas = slip_pembayaran_pangkal::where("status",false)->count();
        return view ('/modul/siakad/admin/pangkal',compact('data_slip_pangkal','data_kelas',"total_target_pangkal","total_lunas_pangkal","total_siswa_lunas","total_siswa_belum_lunas"));  
    }

    function tampilanPembayaranPendidikan(){
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;
        $data_slip_pendidikan = slip_pembayaran_pendidikan::paginate(5)->onEachSide(1);
        $data_kelas = ruang_kelas::all();
        $target_pendidikan_belum_lunas = slip_pembayaran_pendidikan::sum("nominal");
        $total_lunas_pendidikan = slip_pembayaran_pendidikan::sum("jumlah_di_bayar");
        $total_target_pendidikan = $target_pendidikan_belum_lunas  - $total_lunas_pendidikan;
        $total_siswa_lunas = slip_pembayaran_pendidikan::where("status",true)->count();
        $total_siswa_belum_lunas = slip_pembayaran_pendidikan::where("status",false)->count();
        return view("/modul/siakad/admin/pendidikan",compact("data_slip_pendidikan","data_kelas","total_lunas_pendidikan","total_target_pendidikan","total_siswa_lunas","total_siswa_belum_lunas"));
       
    }

    function edit_slipPembayaranIpp(Request $request)
    {
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;

        $id = $request->id ?? $request->id_siswa;
        $data_slip = slip_pembayaran_ipp::find($id);
        if (!$data_slip) {
            return back()->with('error', 'Data slip pembayaran IPP tidak ditemukan.');
        }
        if ($request->filled('tanggal_awal')) {
            $data_slip->tanggal_awal = Carbon::parse($request->tanggal_awal)->translatedFormat("Y-m-d");
        }
        if ($request->filled('nominal')) {
            $data_slip->nominal = (float) $request->nominal;
        }
        if ($request->filled('jumlah_dibayar')) {
            $data_slip->jumlah_dibayar = (float) $request->jumlah_dibayar;
        } elseif ($request->filled('bayar')) {
            $data_slip->jumlah_dibayar += (float) $request->bayar;
        }

        $nominal = (float) $data_slip->nominal;
        $dibayar = (float) $data_slip->jumlah_dibayar;

        if ($request->has('status') && $request->status !== null && $request->status !== '') {
            $data_slip->status = (strtolower((string)$request->status) === 'lunas' || $request->status === '1' || $request->status === true);
        } else {
            $data_slip->status = ($dibayar >= $nominal && $nominal > 0);
        }

        $data_slip->save();
        return back()->with('success','Berhasil memperbarui data pembayaran IPP');
    }


    function edit_slipPembayaranPangkal(Request $request){
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;

        $id = $request->id ?? $request->id_siswa;
        $data_slip = slip_pembayaran_pangkal::find($id);
        if (!$data_slip) {
            return back()->with('error', 'Data slip pembayaran uang pangkal tidak ditemukan.');
        }
        if ($request->filled('nominal')) {
            $data_slip->nominal = (float) $request->nominal;
        }
        if ($request->filled('jumlah_dibayar')) {
            $data_slip->jumlah_di_bayar = (float) $request->jumlah_dibayar;
        } elseif ($request->filled('bayar')) {
            $data_slip->jumlah_di_bayar += (float) $request->bayar;
        }

        $nominal = (float) $data_slip->nominal;
        $dibayar = (float) $data_slip->jumlah_di_bayar;

        if ($request->has('status') && $request->status !== null && $request->status !== '') {
            $data_slip->status = (strtolower((string)$request->status) === 'lunas' || $request->status === '1' || $request->status === true);
        } else {
            $data_slip->status = ($dibayar >= $nominal && $nominal > 0);
        }

        $data_slip->save();
        return back()->with("success","Berhasil memperbarui data pembayaran uang pangkal");
    }

    function edit_slipPembayaranPendidikan(Request $request){
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;

        $id = $request->id ?? $request->id_siswa;
        $data_slip = slip_pembayaran_pendidikan::find($id);
        if (!$data_slip) {
            return back()->with('error', 'Data slip pembayaran dana pendidikan tidak ditemukan.');
        }
        if ($request->filled('nominal')) {
            $data_slip->nominal = (float) $request->nominal;
        }
        if ($request->filled('jumlah_dibayar')) {
            $data_slip->jumlah_di_bayar = (float) $request->jumlah_dibayar;
        } elseif ($request->filled('bayar')) {
            $data_slip->jumlah_di_bayar += (float) $request->bayar;
        }

        $nominal = (float) $data_slip->nominal;
        $dibayar = (float) $data_slip->jumlah_di_bayar;

        if ($request->has('status') && $request->status !== null && $request->status !== '') {
            $data_slip->status = (strtolower((string)$request->status) === 'lunas' || $request->status === '1' || $request->status === true);
        } else {
            $data_slip->status = ($dibayar >= $nominal && $nominal > 0);
        }

        $data_slip->save();
        return back()->with("success","Berhasil memperbarui data pembayaran dana pendidikan");
    }

    function publish_slipPembayaran(Request $request){
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;

        $data_siswa = siswa::where('id',$request->id_siswa)->first();
        if (!$data_siswa) {
            return back()->with('error', 'Data siswa tidak ditemukan.');
        }
        $data_akun = akun::where("id",$data_siswa->user_id)->first();

        $pesan = "";

        if ($request->pembayaran == "pendidikan"){
            $pesan = "pembayaran pendidikan anda sudah lunas cek web anda untuk melihat update pembayaran";
        }elseif ($request->pembayaran == "pangkal"){
            $pesan = "pembayaran pangkal anda sudah lunas cek web anda untuk melihat update pembayaran";
        }else{
            $pesan = "pembayaran spp anda sudah lunas cek web anda untuk melihat update pembayaran";
        }

        try {
            $data_fonte = new FonteService();
            if ($data_akun && $data_akun->noWa) {
                $data_fonte->sendMassage($data_akun->noWa,$pesan);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Gagal kirim notifikasi WA publish: " . $e->getMessage());
        }
        return back()->with("success","tagihan berhasil di publish");
    }

    function hapus_SlipPembayaran(Request $request){
        $check = $this->guardRoles(['a'], 'keuangan');
        if ($check) return $check;
        $data_slipPembayaran = null;

        if ($request->pembayaran == "pendidikan"){
            $data_slipPembayaran = slip_pembayaran_pendidikan::where("id",$request->id)->first();
        }elseif ($request->pembayaran == "pangkal"){
            $data_slipPembayaran = slip_pembayaran_pangkal::where("id",$request->id)->first();
        }else{
            $data_slipPembayaran = slip_pembayaran_ipp::where("id",$request->id)->first();
        }

        if (!$data_slipPembayaran) {
            return back()->with('error', 'Data pembayaran tidak ditemukan.');
        }

        $data_slipPembayaran->delete();

        return back()->with("success","pembayaran berhasil dihapus");
    }

    function tampian_daftarSiswa(Request $request){
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $sekolah_id = $request->query('sekolah_id');
        $status_rombel = $request->query('status_rombel');

        $query = siswa::with(['kelas', 'sekolah']);
        if ($sekolah_id) {
            $query->where('sekolah_id', $sekolah_id);
        }

        // Hitung jumlah siswa belum punya kelas
        $tanpa_kelas_query = siswa::whereNull('kelas_id');
        if ($sekolah_id) {
            $tanpa_kelas_query->where('sekolah_id', $sekolah_id);
        }
        $jumlahTanpaKelas = $tanpa_kelas_query->count();

        // Terapkan filter status rombel jika ada
        if ($status_rombel === 'tanpa_kelas') {
            $query->whereNull('kelas_id');
        } elseif ($status_rombel === 'ada_kelas') {
            $query->whereNotNull('kelas_id');
        }

        $data_siswa = $query->get();
        $data_sekolah = \App\Models\jenis_sekolah::all();
        $data_kelas = \App\Models\ruang_kelas::all();
        return view('/modul/siakad/admin/daftar_siswa', compact("data_siswa", "data_sekolah", "data_kelas", "sekolah_id", "status_rombel", "jumlahTanpaKelas"));
    }

    function tampilan_detailSiswa($id){
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $data_siswa = siswa::with(['kelas', 'sekolah', 'tahunAjaran'])->find($id);
        if (!$data_siswa) {
            return redirect('/sk/ds')->with('error', 'Data siswa tidak ditemukan.');
        }
        $data_kelas = $data_siswa->kelas;
        $semua_kelas = \App\Models\ruang_kelas::all();
        $data_sekolah = \App\Models\jenis_sekolah::all();
        return view ('/modul/siakad/admin/detailSiswa',compact("data_siswa","data_kelas", "semua_kelas", "data_sekolah"));
    }

    public function updateSiswa(Request $request, $id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $siswa = \App\Models\siswa::find($id);
        if (!$siswa) {
            return redirect()->back()->with('error', 'Data siswa tidak ditemukan.');
        }

        $request->validate([
            'nama' => 'required|string|max:255',
            'nis' => 'required|string|max:50',
            'sekolah_id' => 'required',
            'gender' => 'required|in:l,p',
            'tempat_lahir' => 'nullable|string|max:100',
            'tanggal_lahir' => 'nullable|date',
            'alamat' => 'nullable|string|max:500',
            'url_foto' => 'nullable|file|mimes:jpg,jpeg,png|max:2048'
        ], [
            'nama.required' => 'Nama lengkap wajib diisi.',
            'nis.required' => 'Nomor Induk Siswa (NIS) wajib diisi.',
            'sekolah_id.required' => 'Jenjang sekolah wajib dipilih.',
            'gender.required' => 'Jenis kelamin wajib dipilih.',
            'url_foto.mimes' => 'Format foto profil harus JPG, JPEG, atau PNG.',
            'url_foto.max' => 'Ukuran file foto maksimal 2MB.'
        ]);

        // Cek keunikan NIS (kecuali milik siswa ini sendiri)
        $cekNis = \App\Models\siswa::where('nis', $request->nis)->where('id', '!=', $id)->first();
        if ($cekNis) {
            return redirect()->back()->with('error', "NIS '{$request->nis}' sudah digunakan oleh siswa '{$cekNis->nama}'.")->withInput();
        }

        // Upload foto baru jika ada
        $path_foto = $siswa->url_foto;
        if ($request->hasFile('url_foto')) {
            $path_foto = $request->file('url_foto')->store('uploads');
        }

        $tanggal_lahir = null;
        if ($request->filled('tanggal_lahir')) {
            try {
                $tanggal_lahir = \Carbon\Carbon::parse($request->tanggal_lahir)->format('Y-m-d');
            } catch (\Exception $e) {
                $tanggal_lahir = null;
            }
        }

        $siswa->update([
            'nama' => $request->nama,
            'nis' => $request->nis,
            'tempat_lahir' => $request->tempat_lahir,
            'tanggal_lahir' => $tanggal_lahir,
            'gender' => $request->gender ?? 'l',
            'alamat' => $request->alamat,
            'aktif' => $request->has('aktif') ? (int)$request->aktif : 1,
            'kelas_id' => $request->filled('kelas_id') ? $request->kelas_id : null,
            'sekolah_id' => $request->sekolah_id,
            'url_foto' => $path_foto
        ]);

        return redirect()->back()->with('success', "Data siswa '{$siswa->nama}' berhasil diperbarui!");
    }

    public function hapusSiswa($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $siswa = \App\Models\siswa::findOrFail($id);
        $namaSiswa = $siswa->nama;
        $userId = $siswa->user_id;

        // Bersihkan data akademik terkait agar tidak ada orphan records
        \App\Models\nilai::where('siswa_id', $id)->delete();
        \App\Models\absensi_siswa::where('siswa_id', $id)->delete();
        \App\Models\evaluasi_rapor_siswa::where('siswa_id', $id)->delete();
        \App\Models\prestasi_siswa::where('siswa_id', $id)->delete();

        // Hapus data siswa
        $siswa->delete();

        // Hapus akun user login jika ada
        if ($userId) {
            $user = \App\Models\User::find($userId);
            if ($user && ($user->role === 's' || $user->role === 'siswa')) {
                $user->delete();
            }
        }

        return redirect('/sk/ds')->with('success', "Data santri '{$namaSiswa}' dan seluruh riwayat terkait berhasil dihapus.");
    }

    function simpan_kelas(Request $request){
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'tingkat_sekolah' => 'required',
            'no_kelas' => 'required',
            'tipe_kelas' => 'required'
        ]);

        $nama_ruang = $request->tingkat_sekolah . ' Kelas ' . $request->no_kelas . ' ' . $request->tipe_kelas;

        // Check for duplicates
        $exists = \App\Models\ruang_kelas::where('nama_ruang', $nama_ruang)->exists();
        $exists2 = \App\Models\kelas::where('nama_kelas', $nama_ruang)->exists();
        if ($exists || $exists2) {
            return back()->with('error', 'Kelas dengan nama tersebut sudah ada.');
        }

        if (!$exists) {
            \App\Models\ruang_kelas::create([
                'nama_ruang' => $nama_ruang
            ]);
        }
        if (!$exists2) {
            \App\Models\kelas::create([
                'nama_kelas' => $nama_ruang
            ]);
        }

        return back()->with('success', 'Ruang kelas berhasil ditambahkan.');
    }

    function editKelas($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $kelas = \App\Models\kelas::findOrFail($id);
        return view('/modul/siakad/admin/editKelas', compact('kelas'));
    }

    function updateKelas(Request $request, $id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate(['nama_kelas' => 'required']);
        
        $kelas = \App\Models\kelas::findOrFail($id);
        $nama_lama = $kelas->nama_kelas;
        $nama_baru = $request->nama_kelas;
        
        // Sinkronisasi pembaruan ke tabel ruang_kelas jika ada
        \App\Models\ruang_kelas::where('nama_ruang', $nama_lama)->update(['nama_ruang' => $nama_baru]);
        
        $kelas->update(['nama_kelas' => $nama_baru]);
        
        return redirect('/sk/tk')->with('success', 'Nama kelas berhasil diperbarui.');
    }

    function hapusKelas($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $kelas = \App\Models\kelas::findOrFail($id);
        $nama_ruang = $kelas->nama_kelas;

        $ruang = \App\Models\ruang_kelas::where('nama_ruang', $nama_ruang)->first();
        $ruang_id = $ruang ? $ruang->id : $kelas->id;

        $adaSiswa = \App\Models\siswa::where('kelas_id', $ruang_id)->orWhere('kelas_id', $kelas->id)->exists();
        if ($adaSiswa) {
            return back()->with('error', 'Tidak dapat menghapus kelas karena masih ada siswa yang terdaftar di kelas ini.');
        }

        $adaJadwal = \App\Models\jadwal_pelajaran::where('kelas_id', $kelas->id)->exists();
        if ($adaJadwal) {
            return back()->with('error', 'Tidak dapat menghapus kelas karena masih terdapat jadwal pelajaran aktif.');
        }

        \App\Models\ruang_kelas::where('nama_ruang', $nama_ruang)->delete();
        $kelas->delete();
        return back()->with('success', 'Ruang kelas berhasil dihapus.');
    }

    function jadwalMengajarGuru(Request $request) {
        $check = $this->guardRoles(['g']);
        if ($check) return $check;

        $guru_id = session('id'); 
        $guru = \App\Models\guru::find($guru_id);
        $isWallas = \App\Models\wallas::where('guru_id', $guru_id)->exists();
        $isPengajar = $isWallas || ($guru && ($guru->guru_tetap || $guru->guru_honor)) || \App\Models\jadwal_pelajaran::where('guru_id', $guru_id)->exists();
        if (!$isPengajar) {
            return redirect('/sk/dsg')->with('error', 'Status Anda pada modul guru bukan sebagai Guru Pengajar.');
        }

        $jadwal = \App\Models\jadwal_pelajaran::with(['kelas', 'mata_pelajaran', 'jam_pelajaran'])
            ->where('guru_id', $guru_id)
            ->orderBy('hari')
            ->get();
        return view('/modul/siakad/guru/jadwalMengajar', compact('jadwal'));
    }

    function inputNilaiGuru(Request $request) {
        $check = $this->guardRoles(['g']);
        if ($check) return $check;

        $guru_id = session('id');
        $guru = \App\Models\guru::find($guru_id);
        $isWallas = \App\Models\wallas::where('guru_id', $guru_id)->exists();
        $isPengajar = $isWallas || ($guru && ($guru->guru_tetap || $guru->guru_honor)) || \App\Models\jadwal_pelajaran::where('guru_id', $guru_id)->exists();
        if (!$isPengajar) {
            return redirect('/sk/dsg')->with('error', 'Status Anda pada modul guru bukan sebagai Guru Pengajar.');
        }

        $mapel_guru = \App\Models\jadwal_pelajaran::with(['kelas', 'mata_pelajaran.kkm_tingkat', 'jam_pelajaran', 'tahun_ajaran'])
            ->where('guru_id', $guru_id)
            ->get();

        // Hitung progres kelengkapan nilai per jadwal
        foreach ($mapel_guru as $mapel) {
            $nama_kelas = $mapel->kelas->nama_kelas ?? '';
            $ruang = \App\Models\ruang_kelas::where('nama_ruang', $nama_kelas)->first();
            $ruang_id = $ruang ? $ruang->id : $mapel->kelas_id;

            $siswa_ids = \App\Models\siswa::where('kelas_id', $ruang_id)->pluck('id');
            $total_siswa = $siswa_ids->count();

            $siswa_dinilai = 0;
            if ($total_siswa > 0) {
                $siswa_dinilai = \App\Models\nilai::where('mapel_id', $mapel->mapel_id)
                    ->whereIn('siswa_id', $siswa_ids)
                    ->distinct('siswa_id')
                    ->count('siswa_id');
            }

            $mapel->total_siswa = $total_siswa;
            $mapel->siswa_dinilai = $siswa_dinilai;
            $mapel->persentase_selesai = $total_siswa > 0 ? (int) round(($siswa_dinilai / $total_siswa) * 100) : 0;
            $mapel->is_tuntas = ($total_siswa > 0 && $siswa_dinilai >= $total_siswa);
        }

        $total_kelas = count($mapel_guru);
        $kelas_tuntas = $mapel_guru->filter(fn($m) => $m->is_tuntas)->count();
        $kelas_belum = $total_kelas - $kelas_tuntas;

        return view('/modul/siakad/guru/inputNilai', compact('mapel_guru', 'total_kelas', 'kelas_tuntas', 'kelas_belum'));
    }

    function dataWaliKelas(Request $request) {
        $check = $this->guardRoles(['g']);
        if ($check) return $check;

        $guru_id = session('id');
        $wallas = \App\Models\wallas::with(['guru', 'ruangKelas'])->where('guru_id', $guru_id)->first();
        
        if (!$wallas) {
            return redirect('/sk/dsg')->with('eror', 'Anda bukan wali kelas.');
        }
        $siswa = collect();
        $jadwal_mingguan = collect();
        $jadwal_hari_ini = collect();
        $absensi_mengajar_hari_ini = collect();
        $hari_ini_indonesia = ucfirst(now()->locale('id')->isoFormat('dddd, D MMMM Y'));
        $absensi_siswa_hari_ini = collect();
        
        if ($wallas && $wallas->ruangKelas) {
            $siswa = \App\Models\siswa::where('kelas_id', $wallas->kelas_id)->get();
            // Sinkronisasi kelas dan ruang_kelas berdasarkan nama
            $kelas = \App\Models\kelas::where('nama_kelas', $wallas->ruangKelas->nama_ruang)->first();
            $kelas_id_jadwal = $kelas ? $kelas->id : $wallas->kelas_id;

            $jadwal_semua = \App\Models\jadwal_pelajaran::with(['guru', 'mata_pelajaran', 'jam_pelajaran'])
                ->where('kelas_id', $kelas_id_jadwal)
                ->get();

            $jadwal_mingguan = $jadwal_semua
                ->sortBy(function($j) {
                    return $j->jam_pelajaran->jam_mulai ?? '00:00';
                })
                ->groupBy('hari');

            // Jadwal Pelajaran Kelas Binaan Hari Ini
            $hari_ini = strtolower(now()->locale('id')->isoFormat('dddd'));
            $jadwal_hari_ini = $jadwal_semua->where('hari', $hari_ini)->sortBy(function($j) {
                return $j->jam_pelajaran->jam_mulai ?? '00:00';
            });

            if ($jadwal_hari_ini->isNotEmpty()) {
                $absensi_mengajar_hari_ini = \App\Models\absensi_mengajar_guru::whereIn('jadwal_pelajaran_id', $jadwal_hari_ini->pluck('id'))
                    ->where('tanggal', date('Y-m-d'))
                    ->get()
                    ->keyBy('jadwal_pelajaran_id');

                $absensi_siswa_hari_ini = \App\Models\absensi_siswa::whereIn('jadwal_pelajaran_id', $jadwal_hari_ini->pluck('id'))
                    ->where('tanggal', date('Y-m-d'))
                    ->get()
                    ->groupBy('jadwal_pelajaran_id');
            }
        }
        return view('/modul/siakad/guru/dataWaliKelas', compact(
            'wallas', 'siswa', 'jadwal_mingguan', 'jadwal_hari_ini', 'absensi_mengajar_hari_ini', 'hari_ini_indonesia', 'absensi_siswa_hari_ini'
        ));
    }

    public function absensiWalas(Request $request) {
        $check = $this->guardRoles(['g', 'a']);
        if ($check) return $check;

        $isAdmin = session('role') === 'a';
        $daftar_semua_kelas = collect();

        if ($isAdmin) {
            $daftar_semua_kelas = \App\Models\ruang_kelas::orderBy('nama_ruang')->get();
            $kelas_id = $request->query('kelas_id', $daftar_semua_kelas->first()->id ?? null);
            $wallas = $kelas_id
                ? \App\Models\wallas::with(['ruangKelas', 'guru'])->where('kelas_id', $kelas_id)->first()
                : null;
            if (!$wallas && $kelas_id) {
                $rk = \App\Models\ruang_kelas::find($kelas_id);
                if (!$rk) {
                    return redirect('/sk/das')->with('error', 'Data kelas tidak ditemukan.');
                }
                $wallas = (object) [
                    'kelas_id' => $rk->id,
                    'ruangKelas' => $rk,
                    'guru' => (object) ['nama' => 'Belum Ditentukan', 'nip' => '-'],
                ];
            }
            if (!$wallas) {
                return redirect('/sk/das')->with('error', 'Data kelas tidak ditemukan.');
            }
        } else {
            $guru_id = session('id');
            $wallas = \App\Models\wallas::with(['ruangKelas', 'guru'])->where('guru_id', $guru_id)->first();
            if (!$wallas) {
                return redirect()->back()->with('error', 'Anda bukan Wali Kelas.');
            }
        }

        $tanggal = trim((string) $request->input('tanggal', date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            $tanggal = date('Y-m-d');
        }
        if ($tanggal > date('Y-m-d')) {
            session()->flash('error', 'Tanggal masa depan tidak dapat dipilih. Menampilkan presensi hari ini.');
            $tanggal = date('Y-m-d');
        }

        $tab = $request->input('tab', 'harian');
        $carbonTanggal = \Carbon\Carbon::parse($tanggal)->locale('id');
        $hari_terpilih = strtolower($carbonTanggal->isoFormat('dddd'));
        $hari_indonesia = ucfirst($carbonTanggal->isoFormat('dddd, D MMMM Y'));

        $siswa = \App\Models\siswa::where('kelas_id', $wallas->kelas_id)->orderBy('nama')->get();
        
        // Sinkronisasi ID ruang_kelas dan kelas untuk query jadwal
        $kelas_id_absensi = $wallas->kelas_id;
        $nama_kelas = $wallas->ruangKelas->nama_ruang ?? '';
        $kelas = \App\Models\kelas::where('nama_kelas', $nama_kelas)->first();
        $kelas_id_jadwal = $kelas ? $kelas->id : $wallas->kelas_id;
        $kelas_ids_query = array_unique(array_filter([$kelas_id_absensi, $kelas ? $kelas->id : null]));

        // 1. Ambil Jadwal Pelajaran kelas ini pada hari yang dipilih
        $jadwal_hari_ini = \App\Models\jadwal_pelajaran::with(['mata_pelajaran', 'guru', 'jam_pelajaran'])
            ->where('kelas_id', $kelas_id_jadwal)
            ->where('hari', $hari_terpilih)
            ->get()
            ->sortBy(function($j) {
                return $j->jam_pelajaran->jam_mulai ?? '00:00';
            })
            ->values();

        // 2. Ambil Rekam Presensi Masuk & Jurnal Mengajar Guru Mapel pada tanggal tersebut
        $absensi_guru_hari_ini = \App\Models\absensi_mengajar_guru::whereIn('jadwal_pelajaran_id', $jadwal_hari_ini->pluck('id'))
            ->where('tanggal', $tanggal)
            ->get()
            ->keyBy('jadwal_pelajaran_id');

        // 3. Ambil Data Presensi Siswa dari Guru Pengajar (per mapel) pada tanggal tersebut
        $absensi_mapel_siswa = \App\Models\absensi_siswa::whereIn('jadwal_pelajaran_id', $jadwal_hari_ini->pluck('id'))
            ->where('tanggal', $tanggal)
            ->get()
            ->groupBy('siswa_id');

        // 4. Ambil Absensi Harian Wali Kelas / Admin yang sudah pernah diverifikasi/diedit (jadwal_pelajaran_id = null)
        $absensi_walas_db = \App\Models\absensi_siswa::whereIn('kelas_id', $kelas_ids_query)
            ->whereNull('jadwal_pelajaran_id')
            ->whereDate('tanggal', $tanggal)
            ->orderByDesc('id')
            ->get()
            ->keyBy('siswa_id');

        // Ambil catatan perubahan terakhir per siswa pada tanggal terpilih
        $logs_hari_ini = $siswa->isNotEmpty()
            ? \App\Models\absensi_siswa_log::whereIn('siswa_id', $siswa->pluck('id'))
                ->whereDate('tanggal', $tanggal)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('siswa_id')
                ->map(fn ($items) => $items->first())
            : collect();

        // 5. Konsolidasi Kehadiran Otomatis Siswa Hari Ini (Prioritaskan hasil edit/verifikasi harian Walas/Admin)
        $konsolidasi_siswa = [];
        $total_hadir = 0;
        $total_sakit = 0;
        $total_izin = 0;
        $total_alpa = 0;
        $total_belum = 0;

        foreach ($siswa as $s) {
            $catatan_mapel = $absensi_mapel_siswa->get($s->id, collect());
            $absen_walas = $absensi_walas_db->get($s->id);

            $status_terpilih = 'h';
            $sumber = 'belum';
            $keterangan_default = '';

            $catatan_khusus = $catatan_mapel->first(function($c) {
                return !empty($c->keterangan);
            });
            $ket_teks = $catatan_khusus ? $catatan_khusus->keterangan : '';

            if ($absen_walas) {
                $status_terpilih = $absen_walas->status;
                $sumber = 'walas';
                $keterangan_default = $absen_walas->keterangan ?? '';
            } elseif ($catatan_mapel->isNotEmpty()) {
                $sumber = 'mapel';
                if ($catatan_mapel->contains('status', 's')) {
                    $status_terpilih = 's';
                    $keterangan_default = $ket_teks ?: 'Sakit';
                } elseif ($catatan_mapel->contains('status', 'i')) {
                    $status_terpilih = 'i';
                    $keterangan_default = $ket_teks ?: 'Izin';
                } elseif ($catatan_mapel->contains('status', 'a')) {
                    $status_terpilih = 'a';
                    $keterangan_default = $ket_teks ?: 'Alpa';
                } else {
                    $status_terpilih = 'h';
                    $keterangan_default = $ket_teks ?: '';
                }
            } else {
                $status_terpilih = 'h';
                $sumber = 'belum';
                $keterangan_default = '';
            }

            // Hitung ringkasan
            if ($sumber === 'belum') {
                $total_belum++;
            } else {
                if ($status_terpilih === 'h') $total_hadir++;
                elseif ($status_terpilih === 's') $total_sakit++;
                elseif ($status_terpilih === 'i') $total_izin++;
                elseif ($status_terpilih === 'a') $total_alpa++;
            }

            // Detail per mapel hari ini untuk siswa ini
            $mapel_info = [];
            foreach ($jadwal_hari_ini as $j) {
                $rec = $catatan_mapel->where('jadwal_pelajaran_id', $j->id)->first();
                $guru_absen = $absensi_guru_hari_ini->get($j->id);
                $mapel_info[] = [
                    'jadwal_id' => $j->id,
                    'mapel_id' => $j->mapel_id,
                    'mapel' => $j->mata_pelajaran->nama_mapel ?? 'Mapel',
                    'guru' => $j->guru->nama ?? 'Guru',
                    'jam' => $j->jam_pelajaran ? substr($j->jam_pelajaran->jam_mulai, 0, 5) . '-' . substr($j->jam_pelajaran->jam_selesai, 0, 5) : '',
                    'guru_hadir' => $guru_absen ? true : false,
                    'status_siswa' => $rec ? $rec->status : ($guru_absen ? 'a' : 'belum'),
                    'keterangan_guru' => $rec->keterangan ?? ($guru_absen ? '' : 'Belum diabsen')
                ];
            }

            $konsolidasi_siswa[$s->id] = [
                'status' => $status_terpilih,
                'status_awal' => $sumber === 'belum' ? '' : $status_terpilih,
                'sumber' => $sumber,
                'keterangan' => $keterangan_default,
                'last_log' => $logs_hari_ini->get($s->id),
                'mapel_info' => $mapel_info,
                'total_mapel_hadir' => $catatan_mapel->where('status', 'h')->count(),
                'total_mapel_sesi' => $catatan_mapel->count()
            ];
        }

        $rekap = [
            'total' => $siswa->count(),
            'hadir' => $total_hadir,
            'sakit' => $total_sakit,
            'izin'  => $total_izin,
            'alpa'  => $total_alpa,
            'belum' => $total_belum,
            'total_sesi' => $jadwal_hari_ini->count(),
            'sesi_diabsen' => $absensi_guru_hari_ini->count()
        ];

        // 6. Rekap Akumulasi Absensi Kelas (Seluruh Hari Efektif) - Mengintegrasikan Otomatis Data Mapel & Data Walas
        $semua_absensi_siswa = \App\Models\absensi_siswa::whereIn('kelas_id', $kelas_ids_query)->get();
        $semua_tanggal_efektif = $semua_absensi_siswa->map(fn ($r) => substr((string) $r->tanggal, 0, 10))->unique()->values();
        $total_hari_efektif = $semua_tanggal_efektif->count();

        // Rekapitulasi per siswa dihitung secara terpadu (tepat 1 status per hari)
        $rekap_akumulasi = [];
        foreach ($siswa as $s) {
            $rekap_siswa_harian = \App\Models\absensi_siswa::rekapHarianDariKoleksi(
                $semua_absensi_siswa->where('siswa_id', $s->id),
                0
            );

            $rekap_akumulasi[$s->id] = [
                'hadir' => $rekap_siswa_harian['hadir'],
                'sakit' => $rekap_siswa_harian['sakit'],
                'izin' => $rekap_siswa_harian['izin'],
                'alpa' => $rekap_siswa_harian['alpa'],
                'total' => $rekap_siswa_harian['total'],
                'persentase' => $rekap_siswa_harian['persentase'],
            ];
        }

        // 7. Data Riwayat Perubahan Status Kehadiran (Log Audit)
        $log_scope = $isAdmin ? $request->query('log_scope', 'kelas') : 'kelas';
        $logQuery = \App\Models\absensi_siswa_log::with(['siswa', 'ruangKelas'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        if (!$isAdmin || ($log_scope !== 'semua' && $wallas && $wallas->kelas_id)) {
            $logQuery->where('kelas_id', $wallas->kelas_id);
        }
        $riwayat_log = $logQuery->limit(200)->get();

        return view('modul.siakad.guru.absensisiswa', compact(
            'wallas', 'siswa', 'tanggal', 'hari_indonesia', 'jadwal_hari_ini',
            'absensi_guru_hari_ini', 'konsolidasi_siswa', 'rekap', 'rekap_akumulasi', 
            'total_hari_efektif', 'tab', 'isAdmin', 'daftar_semua_kelas', 'riwayat_log', 'log_scope'
        ));
    }

    public function simpanAbsensiWalas(Request $request) {
        $check = $this->guardRoles(['g', 'a']);
        if ($check) return $check;

        $tanggal = trim((string) $request->input('tanggal', ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return redirect()->back()->with('error', 'Format tanggal tidak valid.');
        }
        if ($tanggal > date('Y-m-d')) {
            return redirect()->back()->with('error', 'Tidak dapat mengedit status kehadiran untuk tanggal di masa depan.');
        }

        $isAdmin = session('role') === 'a';
        if ($isAdmin) {
            $kelas_id_absensi = (int) $request->input('kelas_id');
            $ruangKelas = $kelas_id_absensi ? \App\Models\ruang_kelas::find($kelas_id_absensi) : null;
            if (!$ruangKelas) {
                return redirect()->back()->with('error', 'Data kelas tidak ditemukan.');
            }
            $wallasKelas = \App\Models\wallas::where('kelas_id', $kelas_id_absensi)->first();
            $guru_id_record = $wallasKelas && $wallasKelas->guru_id
                ? (int) $wallasKelas->guru_id
                : (int) \App\Models\guru::value('id');
            $aktorRole = 'Admin';
            $aktorId = (int) session('id');
            $aktorNama = session('nama') ?: 'Administrator';
        } else {
            $guru_id = session('id');
            $wallas = \App\Models\wallas::with(['ruangKelas', 'guru'])->where('guru_id', $guru_id)->first();
            if (!$wallas) {
                return redirect()->back()->with('error', 'Anda bukan Wali Kelas.');
            }
            $kelas_id_absensi = (int) $wallas->kelas_id;
            $guru_id_record = (int) $guru_id;
            $aktorRole = 'Wali Kelas';
            $aktorId = (int) $guru_id;
            $aktorNama = session('nama') ?: ($wallas->guru->nama ?? 'Wali Kelas');
        }

        $items = [];
        if ($request->filled('siswa_id') && !is_array($request->input('status'))) {
            $items[(int) $request->input('siswa_id')] = [
                'status' => strtolower(trim((string) $request->input('status'))),
                'alasan' => trim((string) $request->input('alasan', $request->input('keterangan', ''))),
            ];
        } else {
            $status_absen = $request->input('status', []);
            $keterangan = $request->input('keterangan', []);
            $alasan_map = $request->input('alasan', []);
            if (is_array($status_absen)) {
                foreach ($status_absen as $sid => $st) {
                    $items[(int) $sid] = [
                        'status' => strtolower(trim((string) $st)),
                        'alasan' => trim((string) ($alasan_map[$sid] ?? $keterangan[$sid] ?? '')),
                    ];
                }
            }
        }

        if (empty($items)) {
            return redirect()->back()->with('error', 'Tidak ada data status kehadiran yang dikirim.');
        }

        $prepared = [];
        foreach ($items as $siswa_id => $payload) {
            $statusBaru = $payload['status'];
            $alasan = $payload['alasan'];

            if (!in_array($statusBaru, ['h', 's', 'i', 'a'], true)) {
                return redirect()->back()->with('error', 'Status kehadiran tidak valid.');
            }

            $siswaMilikKelas = \App\Models\siswa::where('id', $siswa_id)
                ->where('kelas_id', $kelas_id_absensi)
                ->exists();
            if (!$siswaMilikKelas) {
                return redirect()->back()->with('error', 'Siswa tidak terdaftar pada kelas yang dipilih.');
            }

            $recordsOnDate = \App\Models\absensi_siswa::where('siswa_id', $siswa_id)
                ->whereDate('tanggal', $tanggal)
                ->get();
            $statusLama = \App\Models\absensi_siswa::resolveStatusHarian($recordsOnDate);

            $isChanged = ($statusLama !== null && $statusLama !== $statusBaru);
            if (($isChanged || in_array($statusBaru, ['s', 'i', 'a'], true)) && $alasan === '') {
                return redirect()->back()->with('error', 'Keterangan / alasan perubahan wajib diisi saat mengubah status kehadiran.');
            }

            $prepared[] = [
                'siswa_id' => $siswa_id,
                'status_lama' => $statusLama,
                'status_baru' => $statusBaru,
                'alasan' => $alasan,
            ];
        }

        foreach ($prepared as $item) {
            $absenRecord = \App\Models\absensi_siswa::updateOrCreate(
                [
                    'tanggal' => $tanggal,
                    'siswa_id' => $item['siswa_id'],
                    'kelas_id' => $kelas_id_absensi,
                    'jadwal_pelajaran_id' => null,
                ],
                [
                    'status' => $item['status_baru'],
                    'keterangan' => $item['alasan'] !== '' ? $item['alasan'] : null,
                    'guru_id' => $guru_id_record,
                ]
            );

            if ($item['status_lama'] !== $item['status_baru'] || $item['alasan'] !== '') {
                \App\Models\absensi_siswa_log::create([
                    'absensi_siswa_id' => $absenRecord->id,
                    'siswa_id' => $item['siswa_id'],
                    'kelas_id' => $kelas_id_absensi,
                    'tanggal' => $tanggal,
                    'status_lama' => $item['status_lama'],
                    'status_baru' => $item['status_baru'],
                    'alasan' => $item['alasan'] !== '' ? $item['alasan'] : ('Penyesuaian status harian oleh ' . $aktorRole),
                    'diubah_oleh_role' => $aktorRole,
                    'diubah_oleh_id' => $aktorId,
                    'diubah_oleh_nama' => $aktorNama,
                ]);
            }
        }

        $redirectUrl = "/sk/absensi-walas?tab=harian&tanggal={$tanggal}" . ($isAdmin ? "&kelas_id={$kelas_id_absensi}" : '');
        return redirect($redirectUrl)->with('success', 'Status kehadiran harian siswa berhasil diperbarui!');
    }

    public function raporWalas(Request $request) {
        $check = $this->guardRoles(['g', 'a']);
        if ($check) return $check;

        $daftar_semua_kelas = collect();
        if (session('role') === 'a') {
            $daftar_semua_kelas = \App\Models\ruang_kelas::orderBy('nama_ruang')->get();
            $kelas_id = $request->query('kelas_id', $daftar_semua_kelas->first()->id ?? null);
            $wallas = \App\Models\wallas::with(['ruangKelas', 'guru'])->where('kelas_id', $kelas_id)->first();
            if (!$wallas && $kelas_id) {
                $rk = \App\Models\ruang_kelas::find($kelas_id);
                $wallas = (object)[
                    'kelas_id' => $kelas_id,
                    'ruangKelas' => $rk,
                    'guru' => (object)['nama' => 'Wali Kelas', 'nip' => '-']
                ];
            }
        } else {
            $guru_id = session('id');
            $wallas = \App\Models\wallas::with(['ruangKelas', 'guru'])->where('guru_id', $guru_id)->first();
            if (!$wallas) {
                return redirect()->back()->with('error', 'Anda bukan Wali Kelas.');
            }
        }

        if (!$wallas || !$wallas->kelas_id) {
            return redirect()->back()->with('error', 'Data kelas tidak ditemukan.');
        }

        $rankingContext = app(\App\Services\SiakadRankingService::class)->buildClassRankingContext((int) $wallas->kelas_id);
        $siswa = $rankingContext['siswa'];
        $jadwal_kelas = $rankingContext['jadwal_kelas'];
        $daftar_jadwal_mapel = $rankingContext['daftar_jadwal_mapel'];
        $jenis_penilaian = $rankingContext['jenis_penilaian'];
        $rekap_mapel = $rankingContext['rekap_mapel'];
        $leger_siswa = $rankingContext['leger_siswa'];
        $stats_nilai = $rankingContext['stats_nilai'];

        $tahun_aktif = \App\Models\tahun_ajaran::where('aktif', 1)->first() ?? \App\Models\tahun_ajaran::orderByDesc('id')->first();
        $siswa_ids = $siswa->pluck('id');
        $evaluasi_kelas = \App\Models\evaluasi_rapor_siswa::whereIn('siswa_id', $siswa_ids)
            ->where(function($q) use ($tahun_aktif) {
                if ($tahun_aktif) $q->where('tahun_ajaran_id', $tahun_aktif->id);
            })
            ->get()
            ->keyBy('siswa_id');
        $prestasi_kelas = \App\Models\prestasi_siswa::whereIn('siswa_id', $siswa_ids)
            ->where(function($q) use ($tahun_aktif) {
                if ($tahun_aktif) $q->where('tahun_ajaran_id', $tahun_aktif->id);
            })
            ->get()
            ->groupBy('siswa_id');

        $kelas_jenjang = $this->resolveJenjang(
            $wallas->ruangKelas->nama_ruang ?? ($wallas->ruangKelas->nama_kelas ?? null),
            null,
            'smp'
        );

        $daftar_preset_prestasi = \App\Models\master_prestasi::where('aktif', true)
            ->where(function($q) use ($kelas_jenjang) {
                $q->where('jenjang', 'semua')->orWhere('jenjang', $kelas_jenjang);
            })
            ->orderBy('urutan')
            ->get();
        $daftar_kegiatan_sekolah = \App\Models\kegiatan_sekolah::where('aktif', true)
            ->where(function($q) use ($kelas_jenjang) {
                $q->where('jenjang', 'semua')->orWhere('jenjang', $kelas_jenjang);
            })
            ->orderBy('urutan')
            ->get();

        $pengaturan_default = new \App\Models\pengaturan_rapor([
            'jenjang' => 'semua',
            'tempat_rapor' => 'Tinggede',
            'tanggal_rapor' => '20 Desember 2025',
            'nama_kepsek' => 'Rajihul Haq, S.Sos',
            'nip_kepsek' => '-',
            'catatan_walas_template' => 'Alhamdulillah, ananda menunjukkan kemajuan yang luar biasa dalam hafalan Al-Qur\'an dan akhlak terpuji. Pertahankan dan terus istiqomah.'
        ]);
        $pengaturan_rapor = $this->resolvePengaturanRaporByJenjang($kelas_jenjang, true) ?? $pengaturan_default;

        $req_jenjang = strtolower(trim((string) $request->query('jenjang', '')));
        $selected_filter_jenjang = in_array($req_jenjang, ['all', 'semua', 'tk', 'sd', 'smp', 'sma'], true) ? $req_jenjang : 'all';
        $pengaturan_jenjang_list = ['tk', 'sd', 'smp'];
        $default_pengaturan_jenjang = in_array($kelas_jenjang, $pengaturan_jenjang_list, true) ? $kelas_jenjang : 'tk';
        $selected_pengaturan_jenjang = in_array($req_jenjang, $pengaturan_jenjang_list, true)
            ? $req_jenjang
            : $default_pengaturan_jenjang;

        $pengaturan_per_jenjang = [];
        $pengaturan_semua = $this->resolvePengaturanRaporByJenjang('semua', true) ?? $pengaturan_default;
        if (session('role') === 'a') {
            $pengaturan_rows = \App\Models\pengaturan_rapor::all()->keyBy(function($item) {
                return strtolower(trim((string) ($item->jenjang ?: 'semua')));
            });
            foreach ($pengaturan_jenjang_list as $jKey) {
                $exact = $pengaturan_rows->get($jKey);
                $source = $exact ?? $pengaturan_semua;
                $pengaturan_per_jenjang[$jKey] = [
                    'jenjang' => $jKey,
                    'is_custom' => (bool) $exact,
                    'tempat_rapor' => $source->tempat_rapor ?? 'Tinggede',
                    'tanggal_rapor' => $source->tanggal_rapor ?? '20 Desember 2025',
                    'nama_kepsek' => $source->nama_kepsek ?? 'Rajihul Haq, S.Sos',
                    'nip_kepsek' => $source->nip_kepsek ?? '-',
                    'catatan_walas_template' => $source->catatan_walas_template ?? $pengaturan_default->catatan_walas_template,
                    'ttd_kepsek' => $source->ttd_kepsek ?? null,
                ];
            }
        }

        $data_kegiatan = session('role') === 'a'
            ? \App\Models\kegiatan_sekolah::orderBy('urutan')->orderBy('id')->get()
            : collect();
        $data_prestasi = session('role') === 'a'
            ? \App\Models\master_prestasi::orderBy('urutan')->orderBy('id')->get()
            : collect();

        // Fitur 1: Cetak Leger Nilai Kelas (Landscape)
        if ($request->query('print') === 'leger') {
            return view('modul.siakad.guru.cetakLegerWalas', compact(
                'wallas', 'siswa', 'rekap_mapel', 'leger_siswa', 'stats_nilai', 'tahun_aktif', 'pengaturan_rapor', 'daftar_jadwal_mapel'
            ));
        }

        // Fitur 2: Cetak Rapor Massal Seluruh Siswa Satu Kelas Sekaligus
        if ($request->query('print') === 'massal') {
            $data_massal = [];
            foreach ($siswa as $s) {
                $data_massal[] = array_merge([
                    'siswa' => $s
                ], $this->prepareStudentRaporData($s, $wallas, $jadwal_kelas, $tahun_aktif));
            }
            return view('modul.siakad.guru.cetakRaporMassal', compact(
                'wallas', 'data_massal', 'tahun_aktif'
            ));
        }

        if ($request->query('tab') === 'nilai') {
            return view('modul.siakad.guru.manajemenNilaiWalas', compact(
                'wallas', 'siswa', 'rekap_mapel', 'leger_siswa', 'stats_nilai', 'jenis_penilaian', 'daftar_semua_kelas'
            ));
        }

        return view('modul.siakad.guru.raporWalas', compact(
            'wallas', 'siswa', 'rekap_mapel', 'leger_siswa', 'stats_nilai', 'evaluasi_kelas', 'prestasi_kelas', 'tahun_aktif', 'daftar_semua_kelas', 'daftar_preset_prestasi', 'daftar_kegiatan_sekolah', 'pengaturan_rapor', 'data_kegiatan', 'data_prestasi', 'kelas_jenjang', 'selected_pengaturan_jenjang', 'selected_filter_jenjang', 'pengaturan_per_jenjang'
        ));
    }

    /**
     * Helper Penyiapan Data Rapor per Siswa (Nilai, Capaian Kompetensi, Absensi, & Metadata)
     */
    protected function prepareStudentRaporData($siswa, $wallas, $jadwal_kelas, $tahun_aktif) {
        $nilai_db = \App\Models\nilai::with(['mata_pelajaran', 'jenis_penilaian'])
                        ->where('siswa_id', $siswa->id)
                        ->get();

        $rekap_nilai = [];
        $tingkat_siswa = \App\Models\mata_pelajaran::extractTingkat($siswa->kelas->nama_ruang ?? $siswa->kelas->nama_kelas ?? '');

        foreach ($jadwal_kelas as $jk) {
            if (!$jk->mata_pelajaran) continue;
            $rekap_nilai[$jk->mata_pelajaran->nama_mapel] = [
                'kkm' => $jk->getKkm(),
                'rincian' => [],
                'nilai_akhir' => 0,
                'ada_nilai' => false,
                'deskripsi' => 'Nilai belum diinput oleh Guru Pengajar.'
            ];
        }

        foreach ($nilai_db as $n) {
            if (!$n->mata_pelajaran || !$n->jenis_penilaian) continue;
            $mapel = $n->mata_pelajaran->nama_mapel;
            if (!isset($rekap_nilai[$mapel])) {
                $rekap_nilai[$mapel] = [
                    'kkm' => $n->mata_pelajaran->getKkmTingkat($tingkat_siswa),
                    'rincian' => [],
                    'nilai_akhir' => 0,
                    'ada_nilai' => false,
                    'deskripsi' => 'Nilai belum diinput oleh Guru Pengajar.'
                ];
            }
            $rekap_nilai[$mapel]['ada_nilai'] = true;
            $rekap_nilai[$mapel]['rincian'][$n->jenis_penilaian->nama_jenis] = $n->nilai;
            $bobot = $n->jenis_penilaian->bobot / 100;
            $rekap_nilai[$mapel]['nilai_akhir'] += ($n->nilai * $bobot);
        }

        $total_nilai_akhir = 0;
        $mapel_dinilai = 0;
        foreach ($rekap_nilai as $m => &$d) {
            if (!empty($d['ada_nilai'])) {
                $d['nilai_akhir'] = round($d['nilai_akhir'], 1);
                $total_nilai_akhir += $d['nilai_akhir'];
                $mapel_dinilai++;
                $d['deskripsi_auto'] = $this->getCapaianKompetensiMapel($m, $d['nilai_akhir'], $d['kkm'] ?? 75);
            } else {
                $d['deskripsi_auto'] = 'Nilai belum diinput oleh Guru Pengajar.';
            }
            $d['deskripsi'] = $d['deskripsi_auto'];
        }
        unset($d);

        $rata_rata_rapor = $mapel_dinilai > 0 ? round($total_nilai_akhir / $mapel_dinilai, 1) : 0;

        $rekap_absensi = \App\Models\absensi_siswa::rekapHarianSiswa((int) $siswa->id);

        $raporMeta = $this->getRaporMetadata($siswa, $tahun_aktif, $rata_rata_rapor);

        $catatanMapelDb = $raporMeta['catatan_mapel_db'] ?? [];
        foreach ($rekap_nilai as $m => &$d) {
            $manualDesc = isset($catatanMapelDb[$m]) && is_string($catatanMapelDb[$m])
                ? trim($catatanMapelDb[$m])
                : null;
            $d['deskripsi_manual'] = ($manualDesc !== null && $manualDesc !== '') ? $manualDesc : null;
            $d['deskripsi'] = $d['deskripsi_manual'] ?? $d['deskripsi_auto'];
        }
        unset($d);

        return compact('rekap_nilai', 'rekap_absensi', 'rata_rata_rapor', 'total_nilai_akhir', 'raporMeta');
    }

    public function detailRaporWalas(Request $request, $siswa_id) {
        $check = $this->guardRoles(['g', 'a']);
        if ($check) return $check;

        if (session('role') === 'a') {
            $siswa = \App\Models\siswa::with(['sekolah', 'kelas', 'tahunAjaran'])->findOrFail($siswa_id);
            $wallas = \App\Models\wallas::with(['ruangKelas', 'guru'])->where('kelas_id', $siswa->kelas_id)->first();
            if (!$wallas) {
                $wallas = (object)[
                    'kelas_id' => $siswa->kelas_id,
                    'ruangKelas' => $siswa->kelas,
                    'guru' => (object)[
                        'nama' => 'Wali Kelas',
                        'nip' => '-'
                    ]
                ];
            }
        } else {
            $guru_id = session('id');
            $wallas = \App\Models\wallas::with(['ruangKelas', 'guru'])->where('guru_id', $guru_id)->first();
            if (!$wallas) {
                return redirect()->back()->with('error', 'Akses ditolak. Anda bukan Wali Kelas.');
            }
            $siswa = \App\Models\siswa::with(['sekolah', 'kelas', 'tahunAjaran'])->where('id', $siswa_id)->where('kelas_id', $wallas->kelas_id)->firstOrFail();
        }
        $semua_siswa_kelas = \App\Models\siswa::where('kelas_id', $wallas->kelas_id)->get();
        $total_siswa_kelas = $semua_siswa_kelas->count();
        
        // Ambil Tahun Ajaran Aktif
        $tahun_aktif = \App\Models\tahun_ajaran::where('aktif', 1)->first() ?? \App\Models\tahun_ajaran::orderByDesc('id')->first();

        // Ambil sinkronisasi nama_ruang kelas dengan tabel kelas
        $nama_kelas = $wallas->ruangKelas->nama_ruang ?? '';
        $kelas_jadwal = \App\Models\kelas::where('nama_kelas', $nama_kelas)->first();
        $kelas_id_jadwal = $kelas_jadwal ? $kelas_jadwal->id : $wallas->kelas_id;

        $jadwal_kelas = collect();
        if ($kelas_id_jadwal) {
            $jadwal_kelas = \App\Models\jadwal_pelajaran::with(['kelas', 'mata_pelajaran.kkm_tingkat', 'guru'])
                ->where('kelas_id', $kelas_id_jadwal)
                ->get()
                ->unique('mapel_id');
        }

        $studentData = $this->prepareStudentRaporData($siswa, $wallas, $jadwal_kelas, $tahun_aktif);
        $rekap_nilai = $studentData['rekap_nilai'];
        $rekap_absensi = $studentData['rekap_absensi'];
        $rata_rata_rapor = $studentData['rata_rata_rapor'];
        $total_nilai_akhir = $studentData['total_nilai_akhir'];
        $raporMeta = $studentData['raporMeta'];

        return view('modul.siakad.guru.detailRaporWalas', compact(
            'siswa', 'wallas', 'rekap_nilai', 'rekap_absensi', 'rata_rata_rapor', 'total_nilai_akhir', 'total_siswa_kelas', 'tahun_aktif', 'raporMeta'
        ));
    }


    function kelolaJadwalAdmin(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $sekolah_id = $request->query('sekolah_id');
        $data_sekolah = \App\Models\jenis_sekolah::all();

        $kelas_query = \App\Models\kelas::orderBy('nama_kelas');
        $mapel_query = \App\Models\mata_pelajaran::with('sekolah')->orderBy('nama_mapel');
        $jadwal_query = \App\Models\jadwal_pelajaran::with(['kelas', 'mata_pelajaran.sekolah', 'guru', 'jam_pelajaran.sekolah', 'tahun_ajaran'])->orderBy('hari');

        if ($sekolah_id) {
            $jenis = \App\Models\jenis_sekolah::find($sekolah_id);
            if ($jenis) {
                $prefix = strtoupper($jenis->jenis);
                $kelas_query->where('nama_kelas', 'like', $prefix . ' %');
                $jadwal_query->whereHas('kelas', function($q) use ($prefix) {
                    $q->where('nama_kelas', 'like', $prefix . ' %');
                });
            }
            $mapel_query->where(function($q) use ($sekolah_id) {
                $q->where('sekolah_id', $sekolah_id)->orWhereNull('sekolah_id');
            });
        }

        $data_kelas = $kelas_query->get();
        $data_mapel = $mapel_query->get();
        $data_jadwal = $jadwal_query->get();
        
        $data_guru = \App\Models\guru::all();
        $data_jam = \App\Models\jam_pelajaran::with('sekolah')->orderBy('jam_mulai')->get();
        $data_tahun = \App\Models\tahun_ajaran::all();
        
        return view('/modul/siakad/admin/kelolaJadwal', compact('data_kelas', 'data_guru', 'data_mapel', 'data_jam', 'data_tahun', 'data_jadwal', 'data_sekolah', 'sekolah_id'));
    }

    function simpanJadwalAdmin(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'kelas_id' => 'required',
            'guru_id' => 'required',
            'mapel_id' => 'required',
            'hari' => 'required',
            'jam_pelajaran_id' => 'required',
            'tahun_ajaran_id' => 'required',
        ]);

        $hari = strtolower($request->hari);
        $jamBaru = \App\Models\jam_pelajaran::find($request->jam_pelajaran_id);
        if ($jamBaru && $jamBaru->is_istirahat) {
            return back()->with('error', 'Jam yang dipilih adalah Jam Istirahat (' . ($jamBaru->jam_ke ?: 'Istirahat') . ') dan tidak dapat dialokasikan untuk jadwal KBM.');
        }
        $mulaiBaru = $jamBaru ? $jamBaru->jam_mulai : null;
        $selesaiBaru = $jamBaru ? $jamBaru->jam_selesai : null;

        // Validasi Bentrok Jadwal Mengajar Guru (Cek irisan waktu / time overlap lintas jenjang & kelas)
        $jadwalGuruBentrok = \App\Models\jadwal_pelajaran::with(['kelas', 'jam_pelajaran'])
            ->where('guru_id', $request->guru_id)
            ->where('hari', $hari)
            ->where('tahun_ajaran_id', $request->tahun_ajaran_id)
            ->where(function($q) use ($request, $mulaiBaru, $selesaiBaru) {
                $q->where('jam_pelajaran_id', $request->jam_pelajaran_id);
                if ($mulaiBaru && $selesaiBaru) {
                    $q->orWhereHas('jam_pelajaran', function($qj) use ($mulaiBaru, $selesaiBaru) {
                        $qj->where('jam_mulai', '<', $selesaiBaru)
                           ->where('jam_selesai', '>', $mulaiBaru);
                    });
                }
            })
            ->first();

        if ($jadwalGuruBentrok) {
            $infoKelas = $jadwalGuruBentrok->kelas->nama_kelas ?? 'kelas lain';
            $infoJam = $jadwalGuruBentrok->jam_pelajaran ? $jadwalGuruBentrok->jam_pelajaran->rentang_waktu : '';
            return back()->with('error', "Jadwal bentrok! Guru tersebut sudah mengajar di {$infoKelas} pada hari " . ucfirst($hari) . " pukul {$infoJam}.");
        }

        // Validasi Bentrok Jadwal Kelas (Ruang Kelas tidak boleh memiliki 2 mapel yang waktunya beririsan)
        $jadwalKelasBentrok = \App\Models\jadwal_pelajaran::with(['mata_pelajaran', 'jam_pelajaran'])
            ->where('kelas_id', $request->kelas_id)
            ->where('hari', $hari)
            ->where('tahun_ajaran_id', $request->tahun_ajaran_id)
            ->where(function($q) use ($request, $mulaiBaru, $selesaiBaru) {
                $q->where('jam_pelajaran_id', $request->jam_pelajaran_id);
                if ($mulaiBaru && $selesaiBaru) {
                    $q->orWhereHas('jam_pelajaran', function($qj) use ($mulaiBaru, $selesaiBaru) {
                        $qj->where('jam_mulai', '<', $selesaiBaru)
                           ->where('jam_selesai', '>', $mulaiBaru);
                    });
                }
            })
            ->first();

        if ($jadwalKelasBentrok) {
            $infoMapel = $jadwalKelasBentrok->mata_pelajaran->nama_mapel ?? 'mata pelajaran lain';
            $infoJam = $jadwalKelasBentrok->jam_pelajaran ? $jadwalKelasBentrok->jam_pelajaran->rentang_waktu : '';
            return back()->with('error', "Jadwal kelas bentrok! Kelas ini sudah terisi mapel {$infoMapel} pada hari " . ucfirst($hari) . " pukul {$infoJam}.");
        }

        \App\Models\jadwal_pelajaran::create([
            'kelas_id' => $request->kelas_id,
            'guru_id' => $request->guru_id,
            'mapel_id' => $request->mapel_id,
            'hari' => $hari,
            'jam_pelajaran_id' => $request->jam_pelajaran_id,
            'tahun_ajaran_id' => $request->tahun_ajaran_id
        ]);
        return back()->with('success', 'Jadwal pelajaran berhasil ditambahkan.');
    }

    function kelolaMapel(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $sekolah_id = $request->query('sekolah_id');
        $query = \App\Models\mata_pelajaran::with(['sekolah', 'kkm_tingkat'])->withCount(['nilai', 'jadwal_pelajaran']);
        if ($sekolah_id) {
            $query->where('sekolah_id', $sekolah_id);
        }
        $data_mapel = $query->orderBy('sekolah_id')->orderBy('nama_mapel')->get();
        $data_sekolah = \App\Models\jenis_sekolah::all();
        return view('/modul/siakad/admin/kelolaMapel', compact('data_mapel', 'data_sekolah', 'sekolah_id'));
    }

    function simpanMapel(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'nama_mapel' => 'required|string|max:100',
            'sekolah_id' => 'nullable'
        ]);

        $sekolahId = ($request->sekolah_id === 'umum' || empty($request->sekolah_id)) ? null : $request->sekolah_id;
        $sekolah = $sekolahId ? \App\Models\jenis_sekolah::find($sekolahId) : null;
        $isTk = $sekolah && (stripos($sekolah->jenis, 'tk') !== false || stripos($sekolah->jenis, 'paud') !== false);
        $kkm = $isTk ? ($request->filled('kkm') ? intval($request->kkm) : 0) : ($request->filled('kkm') ? intval($request->kkm) : 75);

        \App\Models\mata_pelajaran::create([
            'nama_mapel' => trim($request->nama_mapel),
            'sekolah_id' => $sekolahId,
            'kkm' => $kkm
        ]);

        $jenjangNama = $sekolah ? 'Jenjang ' . strtoupper($sekolah->jenis) : 'Umum (Semua Jenjang)';
        return back()->with('success', "Mata Pelajaran '{$request->nama_mapel}' berhasil ditambahkan untuk {$jenjangNama}.");
    }

    function hapusMapel(Request $request, $id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        if (\App\Models\jadwal_pelajaran::where('mapel_id', $id)->exists()) {
            return back()->with('error', 'Tidak dapat menghapus mata pelajaran karena masih digunakan pada jadwal pelajaran aktif. Hapus jadwal terkait terlebih dahulu di menu Kelola Jadwal.');
        }

        $jmlNilai = \App\Models\nilai::where('mapel_id', $id)->count();
        if ($jmlNilai > 0) {
            if ($request->query('force') == '1' || $request->input('force') == '1') {
                \App\Models\nilai::where('mapel_id', $id)->delete();
            } else {
                return back()->with('error', "Tidak dapat menghapus mata pelajaran karena memiliki {$jmlNilai} data nilai siswa.");
            }
        }

        \App\Models\mata_pelajaran::findOrFail($id)->delete();
        return back()->with('success', 'Mata Pelajaran berhasil dihapus.');
    }

    function editMapel($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $mapel = \App\Models\mata_pelajaran::findOrFail($id);
        $data_sekolah = \App\Models\jenis_sekolah::all();
        return view('/modul/siakad/admin/editMapel', compact('mapel', 'data_sekolah'));
    }

    function updateMapel(Request $request, $id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'nama_mapel' => 'required|string|max:100',
            'sekolah_id' => 'nullable'
        ]);

        $mapel = \App\Models\mata_pelajaran::findOrFail($id);
        $oldKkm = (int) ($mapel->kkm ?? 75);
        $sekolahId = ($request->sekolah_id === 'umum' || empty($request->sekolah_id)) ? null : $request->sekolah_id;
        $sekolah = $sekolahId ? \App\Models\jenis_sekolah::find($sekolahId) : null;
        $isTk = $sekolah && (stripos($sekolah->jenis, 'tk') !== false || stripos($sekolah->jenis, 'paud') !== false);
        $kkm = $isTk ? ($request->filled('kkm') ? intval($request->kkm) : 0) : ($request->filled('kkm') ? intval($request->kkm) : ($mapel->kkm ?? 75));

        $mapel->update([
            'nama_mapel' => trim($request->nama_mapel),
            'sekolah_id' => $sekolahId,
            'kkm' => $kkm
        ]);

        if ($request->filled('kkm') && $kkm !== $oldKkm) {
            \App\Models\kkm_mapel_tingkat::where('mapel_id', $mapel->id)->update(['kkm' => $kkm]);
        }
        $jenjangNama = $sekolah ? 'Jenjang ' . strtoupper($sekolah->jenis) : 'Umum (Semua Jenjang)';
        return redirect('/sk/kelola-mapel')->with('success', "Mata Pelajaran '{$request->nama_mapel}' ({$jenjangNama}) berhasil diperbarui.");
    }

    // ==========================================
    // MANAJEMEN ATURAN PENILAIAN & KKM (ADMIN SIAKAD)
    // ==========================================
    public function kelolaBobotPenilaian(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $jenis_penilaian = \App\Models\jenis_penilaian::all();
        if ($jenis_penilaian->isEmpty()) {
            \App\Models\jenis_penilaian::insert([
                ['nama_jenis' => 'Tugas', 'bobot' => 20],
                ['nama_jenis' => 'Ulangan Harian', 'bobot' => 30],
                ['nama_jenis' => 'UTS', 'bobot' => 20],
                ['nama_jenis' => 'UAS', 'bobot' => 30]
            ]);
            $jenis_penilaian = \App\Models\jenis_penilaian::all();
        }

        $sekolah_id = $request->query('sekolah_id');
        $query_mapel = \App\Models\mata_pelajaran::with(['sekolah', 'kkm_tingkat']);
        if ($sekolah_id) {
            $query_mapel->where('sekolah_id', $sekolah_id);
        }
        $data_mapel = $query_mapel->orderBy('sekolah_id')->orderBy('nama_mapel')->get();
        $data_sekolah = \App\Models\jenis_sekolah::all();

        // Konfigurasi daftar tingkatan kelas per jenjang sekolah
        $tingkat_options = [
            'sd' => [
                ['tingkat' => '1', 'label' => 'Kelas 1'],
                ['tingkat' => '2', 'label' => 'Kelas 2'],
                ['tingkat' => '3', 'label' => 'Kelas 3'],
                ['tingkat' => '4', 'label' => 'Kelas 4'],
                ['tingkat' => '5', 'label' => 'Kelas 5'],
                ['tingkat' => '6', 'label' => 'Kelas 6'],
            ],
            'smp' => [
                ['tingkat' => '7', 'label' => 'Kelas 7 (1 SMP)'],
                ['tingkat' => '8', 'label' => 'Kelas 8 (2 SMP)'],
                ['tingkat' => '9', 'label' => 'Kelas 9 (3 SMP)'],
            ],
            'sma' => [
                ['tingkat' => '10', 'label' => 'Kelas 10 (1 SMA)'],
                ['tingkat' => '11', 'label' => 'Kelas 11 (2 SMA)'],
                ['tingkat' => '12', 'label' => 'Kelas 12 (3 SMA)'],
            ],
            'tk' => [
                ['tingkat' => 'A', 'label' => 'TK A'],
                ['tingkat' => 'B', 'label' => 'TK B'],
            ],
        ];

        $filter_tingkat = $request->query('tingkat');

        $total_bobot = $jenis_penilaian->sum('bobot');
        $avg_kkm = $data_mapel->avg('kkm') ? round($data_mapel->avg('kkm'), 1) : 75;

        return view('modul.siakad.admin.kelolaPenilaian', compact(
            'jenis_penilaian', 'data_mapel', 'data_sekolah', 'sekolah_id', 'total_bobot', 'avg_kkm', 'tingkat_options', 'filter_tingkat'
        ));
    }

    public function simpanBobotPenilaian(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $bobot_input = $request->input('bobot', []);
        $total = 0;

        foreach ($bobot_input as $id => $val) {
            $val = max(0, min(100, intval($val)));
            $total += $val;
            \App\Models\jenis_penilaian::where('id', $id)->update(['bobot' => $val]);
        }

        if ($total != 100) {
            return redirect()->back()->with('error', "Bobot penilaian berhasil diperbarui, namun total saat ini adalah {$total}% (disarankan tepat 100% agar perhitungan nilai akhir akurat).");
        }

        return redirect()->back()->with('success', 'Persentase bobot penilaian (Tugas, Ulangan Harian, UTS, UAS) berhasil diperbarui (Total: 100%).');
    }

    public function simpanKkmMapel(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $updated_count = 0;

        // 1. Simpan KKM per Tingkatan (kkm_tingkat[mapel_id][tingkat] = val)
        if ($request->has('kkm_tingkat') && is_array($request->input('kkm_tingkat'))) {
            $kkm_tingkat = $request->input('kkm_tingkat');
            foreach ($kkm_tingkat as $mapel_id => $tingkats) {
                if (is_array($tingkats)) {
                    $vals = [];
                    foreach ($tingkats as $tingkat => $val) {
                        if ($val !== null && $val !== '') {
                            $kkm_val = max(0, min(100, intval($val)));
                            \App\Models\kkm_mapel_tingkat::updateOrCreate(
                                ['mapel_id' => $mapel_id, 'tingkat' => (string)$tingkat],
                                ['kkm' => $kkm_val]
                            );
                            $vals[] = $kkm_val;
                            $updated_count++;
                        }
                    }
                    if (!empty($vals)) {
                        $avg = round(array_sum($vals) / count($vals));
                        \App\Models\mata_pelajaran::where('id', $mapel_id)->update(['kkm' => $avg]);
                    }
                }
            }
        }

        // 2. Simpan KKM massal/keseluruhan (kkm[mapel_id] = val) jika dikirim secara flat
        if ($request->has('kkm') && is_array($request->input('kkm'))) {
            $kkm_input = $request->input('kkm');
            foreach ($kkm_input as $mapel_id => $val) {
                if ($val !== null && $val !== '') {
                    $kkm_val = max(0, min(100, intval($val)));
                    \App\Models\mata_pelajaran::where('id', $mapel_id)->update(['kkm' => $kkm_val]);
                    \App\Models\kkm_mapel_tingkat::where('mapel_id', $mapel_id)->update(['kkm' => $kkm_val]);
                    $updated_count++;
                }
            }
        } elseif ($request->filled('mapel_id') && $request->filled('kkm_tunggal')) {
            $kkm_val = max(0, min(100, intval($request->kkm_tunggal)));
            \App\Models\mata_pelajaran::where('id', $request->mapel_id)->update(['kkm' => $kkm_val]);
            \App\Models\kkm_mapel_tingkat::where('mapel_id', $request->mapel_id)->update(['kkm' => $kkm_val]);
            $updated_count++;
        }

        if ($updated_count > 0) {
            return redirect()->back()->with('success', 'Nilai KKM per tingkatan kelas berhasil diperbarui.');
        }

        return redirect()->back()->with('info', 'Tidak ada data KKM yang diperbarui.');
    }

    function hapusJadwal($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        \App\Models\jadwal_pelajaran::findOrFail($id)->delete();
        return back()->with('success', 'Jadwal berhasil dihapus.');
    }

    function editJadwal($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $jadwal = \App\Models\jadwal_pelajaran::with(['kelas', 'mata_pelajaran.sekolah', 'jam_pelajaran.sekolah'])->findOrFail($id);
        $data_kelas = \App\Models\kelas::orderBy('nama_kelas')->get();
        $data_guru = \App\Models\guru::all();
        $data_mapel = \App\Models\mata_pelajaran::with('sekolah')->orderBy('nama_mapel')->get();
        $data_jam = \App\Models\jam_pelajaran::with('sekolah')->orderBy('jam_mulai')->get();
        $data_tahun = \App\Models\tahun_ajaran::all();
        return view('/modul/siakad/admin/editJadwal', compact('jadwal', 'data_kelas', 'data_guru', 'data_mapel', 'data_jam', 'data_tahun'));
    }

    function updateJadwal(Request $request, $id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'kelas_id' => 'required',
            'guru_id' => 'required',
            'mapel_id' => 'required',
            'hari' => 'required',
            'jam_pelajaran_id' => 'required',
            'tahun_ajaran_id' => 'required',
        ]);

        $hari = strtolower($request->hari);
        $jamBaru = \App\Models\jam_pelajaran::find($request->jam_pelajaran_id);
        if ($jamBaru && $jamBaru->is_istirahat) {
            return back()->with('error', 'Jam yang dipilih adalah Jam Istirahat (' . ($jamBaru->jam_ke ?: 'Istirahat') . ') dan tidak dapat dialokasikan untuk jadwal KBM.');
        }
        $mulaiBaru = $jamBaru ? $jamBaru->jam_mulai : null;
        $selesaiBaru = $jamBaru ? $jamBaru->jam_selesai : null;

        // Validasi Bentrok Jadwal Mengajar Guru (Cek irisan waktu / time overlap)
        $jadwalGuruBentrok = \App\Models\jadwal_pelajaran::with(['kelas', 'jam_pelajaran'])
            ->where('guru_id', $request->guru_id)
            ->where('hari', $hari)
            ->where('tahun_ajaran_id', $request->tahun_ajaran_id)
            ->where('id', '!=', $id)
            ->where(function($q) use ($request, $mulaiBaru, $selesaiBaru) {
                $q->where('jam_pelajaran_id', $request->jam_pelajaran_id);
                if ($mulaiBaru && $selesaiBaru) {
                    $q->orWhereHas('jam_pelajaran', function($qj) use ($mulaiBaru, $selesaiBaru) {
                        $qj->where('jam_mulai', '<', $selesaiBaru)
                           ->where('jam_selesai', '>', $mulaiBaru);
                    });
                }
            })
            ->first();

        if ($jadwalGuruBentrok) {
            $infoKelas = $jadwalGuruBentrok->kelas->nama_kelas ?? 'kelas lain';
            $infoJam = $jadwalGuruBentrok->jam_pelajaran ? $jadwalGuruBentrok->jam_pelajaran->rentang_waktu : '';
            return back()->with('error', "Jadwal bentrok! Guru tersebut sudah mengajar di {$infoKelas} pada hari " . ucfirst($hari) . " pukul {$infoJam}.");
        }

        // Validasi Bentrok Jadwal Kelas (Cek irisan waktu / time overlap)
        $jadwalKelasBentrok = \App\Models\jadwal_pelajaran::with(['mata_pelajaran', 'jam_pelajaran'])
            ->where('kelas_id', $request->kelas_id)
            ->where('hari', $hari)
            ->where('tahun_ajaran_id', $request->tahun_ajaran_id)
            ->where('id', '!=', $id)
            ->where(function($q) use ($request, $mulaiBaru, $selesaiBaru) {
                $q->where('jam_pelajaran_id', $request->jam_pelajaran_id);
                if ($mulaiBaru && $selesaiBaru) {
                    $q->orWhereHas('jam_pelajaran', function($qj) use ($mulaiBaru, $selesaiBaru) {
                        $qj->where('jam_mulai', '<', $selesaiBaru)
                           ->where('jam_selesai', '>', $mulaiBaru);
                    });
                }
            })
            ->first();

        if ($jadwalKelasBentrok) {
            $infoMapel = $jadwalKelasBentrok->mata_pelajaran->nama_mapel ?? 'mata pelajaran lain';
            $infoJam = $jadwalKelasBentrok->jam_pelajaran ? $jadwalKelasBentrok->jam_pelajaran->rentang_waktu : '';
            return back()->with('error', "Jadwal kelas bentrok! Kelas ini sudah terisi mapel {$infoMapel} pada hari " . ucfirst($hari) . " pukul {$infoJam}.");
        }

        \App\Models\jadwal_pelajaran::findOrFail($id)->update([
            'kelas_id' => $request->kelas_id,
            'guru_id' => $request->guru_id,
            'mapel_id' => $request->mapel_id,
            'hari' => $hari,
            'jam_pelajaran_id' => $request->jam_pelajaran_id,
            'tahun_ajaran_id' => $request->tahun_ajaran_id
        ]);
        return redirect('/sk/kelola-jadwal')->with('success', 'Jadwal pelajaran berhasil diperbarui.');
    }


    // ==========================================
    // KELOLA REFERENSI AKADEMIK (Tahun & Jam)
    // ==========================================
    public function kelolaReferensi(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        // Kompatibilitas tautan lama: fitur rapor kini dipusatkan di halaman Rapor Siswa
        $requestedTab = $request->query('tab');
        if ($requestedTab === 'kegiatan') {
            return redirect('/sk/rapor-walas?tab=kegiatan');
        }
        if ($requestedTab === 'prestasi') {
            return redirect('/sk/rapor-walas?tab=template_prestasi');
        }
        if ($requestedTab === 'pengesahan') {
            return redirect('/sk/rapor-walas?tab=pengesahan');
        }

        $data_tahun = \App\Models\tahun_ajaran::orderBy('id', 'desc')->get();
        $data_jam = \App\Models\jam_pelajaran::with('sekolah')->orderBy('sekolah_id', 'asc')->orderBy('jam_mulai', 'asc')->get();
        $data_sekolah = \App\Models\jenis_sekolah::all();

        return view('modul.siakad.admin.kelolaReferensi', compact(
            'data_tahun', 'data_jam', 'data_sekolah'
        ));
    }

    public function simpanKegiatanSekolah(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'nama_kegiatan' => 'required|string|max:150',
            'jenjang' => 'required|string',
            'keterangan_default' => 'nullable|string'
        ]);

        $maxUrutan = \App\Models\kegiatan_sekolah::max('urutan') ?? 0;
        \App\Models\kegiatan_sekolah::create([
            'nama_kegiatan' => $request->nama_kegiatan,
            'jenjang' => $request->jenjang,
            'keterangan_default' => $request->keterangan_default,
            'urutan' => $maxUrutan + 1,
            'aktif' => true,
        ]);

        $filterJenjang = strtolower(trim((string) $request->input('filter_jenjang', '')));
        $querySuffix = in_array($filterJenjang, ['semua', 'tk', 'sd', 'smp', 'sma'], true) ? '&jenjang=' . urlencode($filterJenjang) : '';
        return redirect('/sk/rapor-walas?tab=kegiatan' . $querySuffix)->with('success', 'Master Program Kegiatan Sekolah berhasil ditambahkan.');
    }

    public function updateKegiatanSekolah(Request $request, $id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'nama_kegiatan' => 'required|string|max:150',
            'jenjang' => 'required|string',
            'keterangan_default' => 'nullable|string'
        ]);

        $kegiatan = \App\Models\kegiatan_sekolah::findOrFail($id);
        $kegiatan->update([
            'nama_kegiatan' => $request->nama_kegiatan,
            'jenjang' => $request->jenjang,
            'keterangan_default' => $request->keterangan_default,
            'aktif' => $request->has('aktif') ? (bool)$request->aktif : true,
        ]);

        $filterJenjang = strtolower(trim((string) $request->input('filter_jenjang', '')));
        $querySuffix = in_array($filterJenjang, ['semua', 'tk', 'sd', 'smp', 'sma'], true) ? '&jenjang=' . urlencode($filterJenjang) : '';
        return redirect('/sk/rapor-walas?tab=kegiatan' . $querySuffix)->with('success', 'Master Program Kegiatan Sekolah berhasil diperbarui.');
    }

    public function hapusKegiatanSekolah($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $kegiatan = \App\Models\kegiatan_sekolah::findOrFail($id);
        $kegiatan->delete();

        $filterJenjang = strtolower(trim((string) request()->input('filter_jenjang', '')));
        $querySuffix = in_array($filterJenjang, ['semua', 'tk', 'sd', 'smp', 'sma'], true) ? '&jenjang=' . urlencode($filterJenjang) : '';
        return redirect('/sk/rapor-walas?tab=kegiatan' . $querySuffix)->with('success', 'Master Program Kegiatan Sekolah berhasil dihapus.');
    }

    public function simpanMasterPrestasi(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'nama_prestasi' => 'required|string|max:200',
            'kategori' => 'required|string|max:100',
            'jenjang' => 'required|string|max:50',
        ]);

        $maxUrutan = \App\Models\master_prestasi::max('urutan') ?? 0;
        \App\Models\master_prestasi::create([
            'nama_prestasi' => $request->nama_prestasi,
            'kategori' => $request->kategori,
            'jenjang' => $request->jenjang,
            'urutan' => $maxUrutan + 1,
            'aktif' => true,
        ]);

        $filterJenjang = strtolower(trim((string) $request->input('filter_jenjang', '')));
        $querySuffix = in_array($filterJenjang, ['semua', 'tk', 'sd', 'smp', 'sma'], true) ? '&jenjang=' . urlencode($filterJenjang) : '';
        return redirect('/sk/rapor-walas?tab=template_prestasi' . $querySuffix)->with('success', 'Template Jenis Prestasi berhasil ditambahkan ke database.');
    }

    public function updateMasterPrestasi(Request $request, $id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'nama_prestasi' => 'required|string|max:200',
            'kategori' => 'required|string|max:100',
            'jenjang' => 'required|string|max:50',
        ]);

        $prestasi = \App\Models\master_prestasi::findOrFail($id);
        $prestasi->update([
            'nama_prestasi' => $request->nama_prestasi,
            'kategori' => $request->kategori,
            'jenjang' => $request->jenjang,
            'aktif' => $request->has('aktif') ? (bool)$request->aktif : true,
        ]);

        $filterJenjang = strtolower(trim((string) $request->input('filter_jenjang', '')));
        $querySuffix = in_array($filterJenjang, ['semua', 'tk', 'sd', 'smp', 'sma'], true) ? '&jenjang=' . urlencode($filterJenjang) : '';
        return redirect('/sk/rapor-walas?tab=template_prestasi' . $querySuffix)->with('success', 'Template Jenis Prestasi berhasil diperbarui.');
    }

    public function hapusMasterPrestasi($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $prestasi = \App\Models\master_prestasi::findOrFail($id);
        $prestasi->delete();

        $filterJenjang = strtolower(trim((string) request()->input('filter_jenjang', '')));
        $querySuffix = in_array($filterJenjang, ['semua', 'tk', 'sd', 'smp', 'sma'], true) ? '&jenjang=' . urlencode($filterJenjang) : '';
        return redirect('/sk/rapor-walas?tab=template_prestasi' . $querySuffix)->with('success', 'Template Jenis Prestasi berhasil dihapus.');
    }

    public function simpanPengaturanRapor(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $masterAction = $request->input('_master_action');
        if ($masterAction === 'simpan_master_prestasi') {
            return $this->simpanMasterPrestasi($request);
        }
        if ($masterAction === 'update_master_prestasi') {
            return $this->updateMasterPrestasi($request, $request->input('prestasi_id'));
        }
        if ($masterAction === 'hapus_master_prestasi') {
            return $this->hapusMasterPrestasi($request->input('prestasi_id'));
        }

        $request->validate([
            'jenjang' => 'nullable|in:semua,tk,sd,smp,sma',
            'tempat_rapor' => 'required|string|max:100',
            'tanggal_rapor' => 'required|string|max:100',
            'nama_kepsek' => 'required|string|max:150',
            'nip_kepsek' => 'nullable|string|max:50',
            'catatan_walas_template' => 'nullable|string',
            'ttd_kepsek' => 'nullable|string'
        ]);

        $jenjangInputProvided = $request->filled('jenjang');
        $jenjang = strtolower(trim((string) ($request->input('jenjang') ?: 'semua')));
        $ttdKepsek = $request->filled('ttd_kepsek') ? trim($request->input('ttd_kepsek')) : null;

        $pengaturanData = [
            'jenjang' => $jenjang,
            'tempat_rapor' => $request->tempat_rapor,
            'tanggal_rapor' => $request->tanggal_rapor,
            'nama_kepsek' => $request->nama_kepsek,
            'nip_kepsek' => $request->nip_kepsek ?? '-',
            'catatan_walas_template' => $request->catatan_walas_template,
        ];

        if ($request->exists('ttd_kepsek')) {
            $pengaturanData['ttd_kepsek'] = $ttdKepsek;
        }

        \App\Models\pengaturan_rapor::updateOrCreate(
            ['jenjang' => $jenjang],
            $pengaturanData
        );

        // Sinkronkan siswa di jenjang terkait agar tidak tertahan override nama_kepsek/tanggal_rapor lama
        $customJenjangList = \App\Models\pengaturan_rapor::where('jenjang', '!=', 'semua')
            ->pluck('jenjang')
            ->map(fn($v) => strtolower(trim((string) $v)))
            ->toArray();

        $affectedSiswaIds = [];
        foreach (\App\Models\siswa::with(['kelas', 'sekolah'])->get(['id', 'kelas_id', 'sekolah_id']) as $sItem) {
            $sJenjang = $this->resolveJenjang(
                $sItem->kelas->nama_ruang ?? ($sItem->kelas->nama_kelas ?? null),
                $sItem->sekolah->jenis ?? null,
                'smp'
            );
            if ($jenjang === 'semua') {
                if (!in_array($sJenjang, $customJenjangList, true)) {
                    $affectedSiswaIds[] = $sItem->id;
                }
            } elseif ($sJenjang === $jenjang) {
                $affectedSiswaIds[] = $sItem->id;
            }
        }
        if (!empty($affectedSiswaIds)) {
            \App\Models\evaluasi_rapor_siswa::whereIn('siswa_id', $affectedSiswaIds)
                ->update(['nama_kepsek' => null, 'tanggal_rapor' => null]);
        }

        $redirectUrl = '/sk/rapor-walas?tab=pengesahan' . ($jenjangInputProvided ? '&jenjang=' . urlencode($jenjang) : '');
        $labelJenjang = $jenjang === 'semua' ? 'Semua Jenjang (Default)' : 'Jenjang ' . strtoupper($jenjang);
        return redirect($redirectUrl)->with('success', "Pengaturan pengesahan, tanggal, dan tanda tangan rapor ({$labelJenjang}) berhasil disimpan ke database.");
    }

    public function simpanTahunAjaran(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'nama' => 'required',
            'tanggal_mulai' => 'required|date',
            'tanggal_selesai' => 'required|date'
        ]);
        \App\Models\tahun_ajaran::create([
            'nama' => $request->nama,
            'tanggal_mulai' => $request->tanggal_mulai,
            'tanggal_selesai' => $request->tanggal_selesai,
            'aktif' => $request->has('aktif') ? 1 : 0
        ]);
        return redirect()->back()->with('success', 'Tahun Ajaran baru berhasil ditambahkan.');
    }

    public function updateTahunAjaran(Request $request, $id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'nama' => 'required',
            'tanggal_mulai' => 'required|date',
            'tanggal_selesai' => 'required|date'
        ]);
        \App\Models\tahun_ajaran::findOrFail($id)->update([
            'nama' => $request->nama,
            'tanggal_mulai' => $request->tanggal_mulai,
            'tanggal_selesai' => $request->tanggal_selesai,
            'aktif' => $request->has('aktif') ? 1 : 0
        ]);
        return redirect()->back()->with('success', 'Tahun Ajaran berhasil diperbarui.');
    }

    public function hapusTahunAjaran($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        if (\App\Models\jadwal_pelajaran::where('tahun_ajaran_id', $id)->exists()) {
            return back()->with('error', 'Tidak dapat menghapus tahun ajaran yang masih digunakan oleh jadwal pelajaran aktif.');
        }

        \App\Models\tahun_ajaran::findOrFail($id)->delete();
        return redirect()->back()->with('success', 'Tahun Ajaran berhasil dihapus.');
    }

    public function simpanJamPelajaran(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        // MODE 1: Generate Paket Jam Pelajaran Otomatis Berdasarkan Sistem JP (SD = 35m, SMP = 45m)
        if ($request->input('mode') === 'generate_paket') {
            $request->validate([
                'sekolah_id' => 'required',
                'jam_awal' => 'required',
                'total_jp_harian' => 'required|integer|min:1|max:14',
                'jp_per_sesi' => 'required|integer|min:1|max:4',
            ]);

            $sekolah = \App\Models\jenis_sekolah::findOrFail($request->sekolah_id);
            $durasi_per_jp = $request->filled('durasi_per_jp')
                ? max(15, intval($request->durasi_per_jp))
                : \App\Models\jam_pelajaran::standarMenitPerJp($sekolah->jenis);

            $total_jp_harian = intval($request->total_jp_harian);
            $jp_per_sesi = intval($request->jp_per_sesi);
            $istirahat_setelah_jp = intval($request->input('istirahat_setelah_jp', 0));
            $durasi_istirahat = intval($request->input('durasi_istirahat', 15));

            $waktu_berjalan = \Carbon\Carbon::parse($request->jam_awal);
            $jp_ke = 1;
            $created = 0;

            while ($jp_ke <= $total_jp_harian) {
                $ambil_jp = min($jp_per_sesi, $total_jp_harian - $jp_ke + 1);
                $jam_mulai = $waktu_berjalan->format('H:i');
                $waktu_berjalan->addMinutes($ambil_jp * $durasi_per_jp);
                $jam_selesai = $waktu_berjalan->format('H:i');

                $label_jam = $ambil_jp > 1
                    ? 'Jam Ke-' . $jp_ke . ' s/d ' . ($jp_ke + $ambil_jp - 1)
                    : 'Jam Ke-' . $jp_ke;

                $sudahAda = \App\Models\jam_pelajaran::where('sekolah_id', $sekolah->id)
                    ->where('jam_mulai', $jam_mulai)
                    ->where('jam_selesai', $jam_selesai)
                    ->exists();

                if (!$sudahAda) {
                    \App\Models\jam_pelajaran::create([
                        'sekolah_id' => $sekolah->id,
                        'jam_ke' => $label_jam,
                        'jumlah_jp' => $ambil_jp,
                        'durasi_per_jp' => $durasi_per_jp,
                        'jam_mulai' => $jam_mulai,
                        'jam_selesai' => $jam_selesai,
                    ]);
                    $created++;
                }

                $jp_sebelum = $jp_ke;
                $jp_ke += $ambil_jp;

                // Tambahkan slot istirahat jika melewati titik jeda istirahat
                if ($istirahat_setelah_jp > 0 && $durasi_istirahat > 0) {
                    if ($jp_sebelum <= $istirahat_setelah_jp && $jp_ke > $istirahat_setelah_jp && $jp_ke <= $total_jp_harian) {
                        $istirahatMulai = $waktu_berjalan->format('H:i');
                        $waktu_berjalan->addMinutes($durasi_istirahat);
                        $istirahatSelesai = $waktu_berjalan->format('H:i');

                        $sudahAdaIstirahat = \App\Models\jam_pelajaran::where('sekolah_id', $sekolah->id)
                            ->where('jam_mulai', $istirahatMulai)
                            ->where('jam_selesai', $istirahatSelesai)
                            ->exists();

                        if (!$sudahAdaIstirahat) {
                            \App\Models\jam_pelajaran::create([
                                'sekolah_id' => $sekolah->id,
                                'jam_ke' => 'Istirahat (Setelah Jam Ke-' . $jp_sebelum . ')',
                                'jumlah_jp' => 0,
                                'durasi_per_jp' => null,
                                'jam_mulai' => $istirahatMulai,
                                'jam_selesai' => $istirahatSelesai,
                            ]);
                            $created++;
                        }
                    }
                }
            }

            return redirect()->back()->with('success', "Berhasil men-generate {$created} slot Jam Pelajaran & Istirahat otomatis untuk jenjang " . strtoupper($sekolah->jenis) . " (1 JP = {$durasi_per_jp} menit).");
        }

        // MODE 2: Tambah Khusus Jam Istirahat
        if ($request->input('mode') === 'istirahat' || $request->boolean('is_istirahat')) {
            $request->validate([
                'jam_mulai' => 'required',
                'jam_selesai' => 'required'
            ]);

            $sekolah_id = $request->input('sekolah_id') ?: null;
            $label = $request->input('jam_ke') ?: 'Jam Istirahat';

            \App\Models\jam_pelajaran::create([
                'sekolah_id' => $sekolah_id,
                'jam_ke' => $label,
                'jumlah_jp' => 0,
                'durasi_per_jp' => null,
                'jam_mulai' => $request->jam_mulai,
                'jam_selesai' => $request->jam_selesai
            ]);

            return redirect()->back()->with('success', "Jam Istirahat '{$label}' berhasil ditambahkan.");
        }

        // MODE 3: Tambah Satuan Jam Pelajaran dengan Kalkulator JP
        $request->validate([
            'jam_mulai' => 'required',
            'jam_selesai' => 'required'
        ]);

        $sekolah_id = $request->input('sekolah_id') ?: null;
        $sekolah = $sekolah_id ? \App\Models\jenis_sekolah::find($sekolah_id) : null;
        $pakaiJp = $sekolah ? \App\Models\jam_pelajaran::pakaiSistemJp($sekolah->jenis) : true;

        $durasi_per_jp = $pakaiJp
            ? ($request->filled('durasi_per_jp') ? intval($request->durasi_per_jp) : ($sekolah ? \App\Models\jam_pelajaran::standarMenitPerJp($sekolah->jenis) : 35))
            : null;
        $jumlah_jp = $pakaiJp ? max(1, intval($request->input('jumlah_jp', 1))) : 0;

        \App\Models\jam_pelajaran::create([
            'sekolah_id' => $sekolah_id,
            'jam_ke' => $request->input('jam_ke') ?: null,
            'jumlah_jp' => $jumlah_jp,
            'durasi_per_jp' => $durasi_per_jp,
            'jam_mulai' => $request->jam_mulai,
            'jam_selesai' => $request->jam_selesai
        ]);
        return redirect()->back()->with('success', 'Jam Pelajaran baru berhasil ditambahkan.');
    }

    public function updateJamPelajaran(Request $request, $id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'jam_mulai' => 'required',
            'jam_selesai' => 'required'
        ]);

        $jam = \App\Models\jam_pelajaran::findOrFail($id);
        $isIstirahat = $request->input('mode') === 'istirahat'
            || $request->input('jumlah_jp') === '0'
            || (int)$request->input('jumlah_jp') === 0
            || $jam->is_istirahat;

        if ($isIstirahat) {
            $label = $request->input('jam_ke') ?: ($jam->jam_ke ?: 'Jam Istirahat');
            $sekolah_id = $request->has('sekolah_id') ? ($request->input('sekolah_id') ?: null) : $jam->sekolah_id;

            $jam->update([
                'sekolah_id' => $sekolah_id,
                'jam_ke' => $label,
                'jumlah_jp' => 0,
                'durasi_per_jp' => null,
                'jam_mulai' => $request->jam_mulai,
                'jam_selesai' => $request->jam_selesai
            ]);

            return redirect()->back()->with('success', "Jam Istirahat '{$label}' berhasil diperbarui.");
        }

        $sekolah_id = $request->input('sekolah_id') ?: null;
        $sekolah = $sekolah_id ? \App\Models\jenis_sekolah::find($sekolah_id) : null;
        $pakaiJp = $sekolah ? \App\Models\jam_pelajaran::pakaiSistemJp($sekolah->jenis) : true;

        $durasi_per_jp = $pakaiJp
            ? ($request->filled('durasi_per_jp') ? intval($request->durasi_per_jp) : ($sekolah ? \App\Models\jam_pelajaran::standarMenitPerJp($sekolah->jenis) : 35))
            : null;
        $jumlah_jp = $pakaiJp ? max(1, intval($request->input('jumlah_jp', 1))) : 0;

        $jam->update([
            'sekolah_id' => $sekolah_id,
            'jam_ke' => $request->input('jam_ke') ?: null,
            'jumlah_jp' => $jumlah_jp,
            'durasi_per_jp' => $durasi_per_jp,
            'jam_mulai' => $request->jam_mulai,
            'jam_selesai' => $request->jam_selesai
        ]);
        return redirect()->back()->with('success', 'Jam Pelajaran berhasil diperbarui.');
    }

    public function hapusJamPelajaran($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        if (\App\Models\jadwal_pelajaran::where('jam_pelajaran_id', $id)->exists()) {
            return back()->with('error', 'Tidak dapat menghapus jam pelajaran yang masih digunakan oleh jadwal pelajaran aktif.');
        }

        \App\Models\jam_pelajaran::findOrFail($id)->delete();
        return redirect()->back()->with('success', 'Jam Pelajaran berhasil dihapus.');
    }

    // ==========================================
    // KELOLA WALI KELAS (ADMIN)
    // ==========================================
    public function kelolaWaliKelas(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $sekolah_id = $request->query('sekolah_id');
        
        $wallas_query = \App\Models\wallas::with(['guru', 'ruangKelas']);
        $kelas_query = \App\Models\ruang_kelas::orderBy('nama_ruang');

        if ($sekolah_id) {
            $jenis = \App\Models\jenis_sekolah::find($sekolah_id);
            if ($jenis) {
                $prefix = strtoupper($jenis->jenis);
                $kelas_query->where('nama_ruang', 'like', $prefix . ' %');
                $wallas_query->whereHas('ruangKelas', function($q) use ($prefix) {
                    $q->where('nama_ruang', 'like', $prefix . ' %');
                });
            }
        }
        
        $data_wallas = $wallas_query->get();
        $data_kelas = $kelas_query->get();
        $data_guru = \App\Models\guru::all();
        $data_sekolah = \App\Models\jenis_sekolah::all();

        return view('modul.siakad.admin.kelolaWallas', compact('data_wallas', 'data_guru', 'data_kelas', 'data_sekolah', 'sekolah_id'));
    }

    public function simpanWaliKelas(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'guru_id' => 'required',
            'kelas_id' => 'required'
        ]);

        // Cek apakah kelas sudah memiliki wali kelas
        if (\App\Models\wallas::where('kelas_id', $request->kelas_id)->exists()) {
            return redirect()->back()->with('error', 'Kelas tersebut sudah memiliki wali kelas.');
        }

        // Cek apakah guru sudah menjadi wali kelas di kelas lain
        if (\App\Models\wallas::where('guru_id', $request->guru_id)->exists()) {
            return redirect()->back()->with('error', 'Guru tersebut sudah ditugaskan sebagai wali kelas di kelas lain.');
        }

        \App\Models\wallas::create([
            'guru_id' => $request->guru_id,
            'kelas_id' => $request->kelas_id
        ]);
        return redirect()->back()->with('success', 'Penugasan Wali Kelas berhasil ditambahkan.');
    }

    public function updateWaliKelas(Request $request, $id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'guru_id' => 'required',
            'kelas_id' => 'required'
        ]);

        // Cek duplikasi jika kelas_id diubah ke kelas lain yang sudah ada wali kelasnya
        $cek = \App\Models\wallas::where('kelas_id', $request->kelas_id)->where('id', '!=', $id)->exists();
        if ($cek) {
            return redirect()->back()->with('error', 'Kelas tersebut sudah memiliki wali kelas.');
        }

        // Cek duplikasi guru sudah jadi walas di kelas lain
        $cekGuru = \App\Models\wallas::where('guru_id', $request->guru_id)->where('id', '!=', $id)->exists();
        if ($cekGuru) {
            return redirect()->back()->with('error', 'Guru tersebut sudah ditugaskan sebagai wali kelas di kelas lain.');
        }

        \App\Models\wallas::findOrFail($id)->update([
            'guru_id' => $request->guru_id,
            'kelas_id' => $request->kelas_id
        ]);
        return redirect()->back()->with('success', 'Data Wali Kelas berhasil diperbarui.');
    }

    public function hapusWaliKelas($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        \App\Models\wallas::findOrFail($id)->delete();
        return redirect()->back()->with('success', 'Penugasan Wali Kelas berhasil dihapus.');
    }

    // ==========================================
    // MENU SISWA (PORTAL ORANG TUA & SISWA)
    // ==========================================
    public function jadwalSiswa(Request $request) {
        if (session('role') !== 's') {
            return redirect(session('role') === 'g' ? '/sk/dsg' : '/sk/das')->with('error', 'Akses khusus Siswa / Wali Murid.');
        }

        $siswa_id = session('id');
        $siswa = \App\Models\siswa::with(['kelas', 'sekolah', 'tahunAjaran'])->find($siswa_id);
        
        if (!$siswa) {
            return redirect('/sk/dbs')->with('error', 'Data siswa tidak ditemukan.');
        }

        $tab = $request->query('tab', 'jadwal');
        $wallas = $siswa->kelas_id ? \App\Models\wallas::with(['guru', 'ruangKelas'])->where('kelas_id', $siswa->kelas_id)->first() : null;

        // Sinkronisasi ruang_kelas (siswa->kelas_id) dengan tabel kelas (jadwal_pelajaran->kelas_id)
        $nama_ruang = $siswa->kelas->nama_ruang ?? '';
        $kelas_jadwal = $nama_ruang ? \App\Models\kelas::where('nama_kelas', $nama_ruang)->first() : null;
        $kelas_id_jadwal = $kelas_jadwal ? $kelas_jadwal->id : $siswa->kelas_id;

        // Ambil jadwal pelajaran berdasarkan kelas siswa
        $jadwal = collect();
        if ($kelas_id_jadwal) {
            $jadwal = \App\Models\jadwal_pelajaran::with(['mata_pelajaran', 'guru', 'jam_pelajaran', 'tahun_ajaran'])
                ->where('kelas_id', $kelas_id_jadwal)
                ->get()
                ->sortBy(function($j) {
                    return $j->jam_pelajaran->jam_mulai ?? '00:00:00';
                })
                ->values();
        }

        $jadwal_per_hari = $jadwal->groupBy(function($j) {
            return strtolower($j->hari ?? '');
        });

        // Jadwal Hari Ini & Jurnal Materi
        $hari_ini = strtolower(now()->locale('id')->isoFormat('dddd'));
        $hari_ini_label = ucfirst(now()->locale('id')->isoFormat('dddd, D MMMM Y'));
        $jadwal_hari_ini = $jadwal_per_hari->get($hari_ini, collect());

        $absensi_guru_hari_ini = collect();
        $absensi_siswa_hari_ini = collect();
        if ($jadwal_hari_ini->isNotEmpty()) {
            $absensi_guru_hari_ini = \App\Models\absensi_mengajar_guru::select(['id', 'jadwal_pelajaran_id', 'materi', 'catatan'])
                ->whereIn('jadwal_pelajaran_id', $jadwal_hari_ini->pluck('id'))
                ->whereDate('tanggal', date('Y-m-d'))
                ->get()
                ->keyBy('jadwal_pelajaran_id');

            $absensi_siswa_hari_ini = \App\Models\absensi_siswa::where('siswa_id', $siswa_id)
                ->whereIn('jadwal_pelajaran_id', $jadwal_hari_ini->pluck('id'))
                ->whereDate('tanggal', date('Y-m-d'))
                ->get()
                ->keyBy('jadwal_pelajaran_id');
        }

        // Semua data absensi siswa
        $semua_absensi = \App\Models\absensi_siswa::with(['jadwal.mata_pelajaran', 'jadwal.guru', 'jadwal.jam_pelajaran', 'guru'])
            ->where('siswa_id', $siswa_id)
            ->orderByDesc('tanggal')
            ->orderByDesc('id')
            ->get();

        // 1. Riwayat Absensi Harian Kelas (Wali Kelas: jadwal_pelajaran_id = null)
        $riwayat_absensi_harian = $semua_absensi->whereNull('jadwal_pelajaran_id')->values();

        // 2. Riwayat Absensi Sesi Mata Pelajaran (Guru Pengajar: jadwal_pelajaran_id != null) + Jurnal Materi
        $absensi_mapel_raw = $semua_absensi->whereNotNull('jadwal_pelajaran_id')->values();
        $jurnal_guru_map = collect();
        if ($absensi_mapel_raw->isNotEmpty()) {
            $jurnal_list = \App\Models\absensi_mengajar_guru::select(['id', 'jadwal_pelajaran_id', 'tanggal', 'materi', 'catatan'])
                ->whereIn('jadwal_pelajaran_id', $absensi_mapel_raw->pluck('jadwal_pelajaran_id')->unique())
                ->get();
            foreach ($jurnal_list as $jg) {
                $jurnal_guru_map[$jg->jadwal_pelajaran_id . '_' . $jg->tanggal] = $jg;
            }
        }

        $riwayat_absensi_mapel = $absensi_mapel_raw->map(function($item) use ($jurnal_guru_map) {
            $jurnal = $jurnal_guru_map[$item->jadwal_pelajaran_id . '_' . $item->tanggal] ?? null;
            $item->jurnal_materi = $jurnal->materi ?? null;
            $item->jurnal_catatan = $jurnal->catatan ?? null;
            return $item;
        });

        // Rekap Absensi Utama (1 status kehadiran per hari)
        $rekap_absen = \App\Models\absensi_siswa::rekapHarianDariKoleksi($semua_absensi, 100);

        $total_mapel_sesi = $riwayat_absensi_mapel->count();
        $hadir_mapel_sesi = $riwayat_absensi_mapel->where('status', 'h')->count();
        $rekap_absen_mapel = [
            'h' => $hadir_mapel_sesi,
            'i' => $riwayat_absensi_mapel->where('status', 'i')->count(),
            's' => $riwayat_absensi_mapel->where('status', 's')->count(),
            'a' => $riwayat_absensi_mapel->where('status', 'a')->count(),
            'total' => $total_mapel_sesi,
            'persentase' => $total_mapel_sesi > 0 ? round(($hadir_mapel_sesi / $total_mapel_sesi) * 100) : 100,
        ];

        return view('modul.siakad.siswa.jadwalSiswa', compact(
            'siswa', 'wallas', 'jadwal', 'jadwal_per_hari', 'jadwal_hari_ini', 'hari_ini_label',
            'absensi_guru_hari_ini', 'absensi_siswa_hari_ini',
            'riwayat_absensi_harian', 'riwayat_absensi_mapel',
            'rekap_absen', 'rekap_absen_mapel', 'tab'
        ));
    }

    public function raporSiswa(Request $request) {
        if (session('role') !== 's') {
            return redirect(session('role') === 'g' ? '/sk/dsg' : '/sk/das')->with('error', 'Akses khusus Siswa / Wali Murid.');
        }

        $siswa_id = session('id');
        $siswa = \App\Models\siswa::with(['kelas', 'sekolah', 'tahunAjaran'])->findOrFail($siswa_id);

        $tab = $request->query('tab', 'transkrip');

        $wallas = $siswa->kelas_id ? \App\Models\wallas::with(['guru', 'ruangKelas'])->where('kelas_id', $siswa->kelas_id)->first() : null;
        $tahun_aktif = \App\Models\tahun_ajaran::where('aktif', 1)->first() ?? \App\Models\tahun_ajaran::orderByDesc('id')->first();

        $jenis_penilaian = \App\Models\jenis_penilaian::all();
        if ($jenis_penilaian->isEmpty()) {
            \App\Models\jenis_penilaian::insert([
                ['nama_jenis' => 'Tugas', 'bobot' => 20],
                ['nama_jenis' => 'Ulangan Harian', 'bobot' => 30],
                ['nama_jenis' => 'UTS', 'bobot' => 20],
                ['nama_jenis' => 'UAS', 'bobot' => 30]
            ]);
            $jenis_penilaian = \App\Models\jenis_penilaian::all();
        }

        // Sinkronisasi kelas siswa dengan jadwal pelajaran
        $nama_ruang = $siswa->kelas->nama_ruang ?? '';
        $kelas_jadwal = $nama_ruang ? \App\Models\kelas::where('nama_kelas', $nama_ruang)->first() : null;
        $kelas_id_jadwal = $kelas_jadwal ? $kelas_jadwal->id : $siswa->kelas_id;

        $jadwal_kelas = collect();
        if ($kelas_id_jadwal) {
            $jadwal_kelas = \App\Models\jadwal_pelajaran::with(['mata_pelajaran', 'guru'])
                ->where('kelas_id', $kelas_id_jadwal)
                ->get()
                ->unique('mapel_id');
        }

        $nilai = \App\Models\nilai::with(['mata_pelajaran', 'jenis_penilaian', 'guru'])
            ->where('siswa_id', $siswa_id)
            ->get();

        $rekap_nilai = [];

        $tingkat_siswa = \App\Models\mata_pelajaran::extractTingkat($siswa->kelas->nama_ruang ?? '');

        // Inisialisasi daftar mapel dari jadwal kelas agar semua mapel kelas terlihat
        foreach ($jadwal_kelas as $jk) {
            if (!$jk->mata_pelajaran) continue;
            $rekap_nilai[$jk->mapel_id] = [
                'mata_pelajaran' => $jk->mata_pelajaran,
                'guru_nama' => $jk->guru->nama ?? '-',
                'kkm' => $jk->getKkm(),
                'nilai_detail' => [],
                'ada_nilai' => false,
                'nilai_akhir' => 0,
            ];
        }

        // Masukkan nilai aktual dari tabel nilai
        foreach ($nilai as $n) {
            if (!$n->mata_pelajaran) continue;
            $mapel_id = $n->mapel_id;
            if (!isset($rekap_nilai[$mapel_id])) {
                $rekap_nilai[$mapel_id] = [
                    'mata_pelajaran' => $n->mata_pelajaran,
                    'guru_nama' => $n->guru->nama ?? '-',
                    'kkm' => $n->mata_pelajaran->getKkmTingkat($tingkat_siswa),
                    'nilai_detail' => [],
                    'ada_nilai' => false,
                    'nilai_akhir' => 0,
                ];
            }
            $rekap_nilai[$mapel_id]['ada_nilai'] = true;
            $rekap_nilai[$mapel_id]['nilai_detail'][$n->jenis_penilaian_id] = $n->nilai;

            if ($n->jenis_penilaian) {
                $bobot = $n->jenis_penilaian->bobot / 100;
                $rekap_nilai[$mapel_id]['nilai_akhir'] += ($n->nilai * $bobot);
            }
        }

        // Hitung predikat, ketuntasan, dan statistik keseluruhan
        $total_nilai_akhir = 0;
        $mapel_dinilai = 0;
        $mapel_tuntas = 0;

        foreach ($rekap_nilai as $m_id => &$item) {
            $na = round($item['nilai_akhir'], 1);
            $item['nilai_akhir'] = $na;
            $kkm = $item['kkm'];
            $namaMapel = $item['mata_pelajaran']->nama_mapel ?? 'Mata Pelajaran';

            if ($item['ada_nilai']) {
                $mapel_dinilai++;
                $total_nilai_akhir += $na;
                $tuntas = $na >= $kkm;
                if ($tuntas) $mapel_tuntas++;

                $predikat = 'D';
                if ($na >= 90) $predikat = 'A';
                elseif ($na >= 80) $predikat = 'B';
                elseif ($na >= 70) $predikat = 'C';

                $item['predikat'] = $predikat;
                $item['tuntas'] = $tuntas;
                $item['deskripsi'] = $this->getCapaianKompetensiMapel($namaMapel, $na, $kkm);
            } else {
                $item['predikat'] = '-';
                $item['tuntas'] = false;
                $item['deskripsi'] = 'Nilai belum diinput oleh Guru Pengajar.';
            }
        }
        unset($item);

        $rata_rata = $mapel_dinilai > 0 ? round($total_nilai_akhir / $mapel_dinilai, 1) : 0;
        $predikat_umum = '-';
        if ($mapel_dinilai > 0) {
            if ($rata_rata >= 90) $predikat_umum = 'A (Sangat Baik)';
            elseif ($rata_rata >= 80) $predikat_umum = 'B (Baik)';
            elseif ($rata_rata >= 75) $predikat_umum = 'C (Cukup)';
            else $predikat_umum = 'D (Perlu Bimbingan)';
        }

        $stats_akademik = [
            'total_mapel' => count($rekap_nilai),
            'mapel_dinilai' => $mapel_dinilai,
            'mapel_tuntas' => $mapel_tuntas,
            'total_nilai_akhir' => round($total_nilai_akhir, 1),
            'rata_rata' => $rata_rata,
            'predikat_umum' => $predikat_umum,
        ];

        // Ambil rekap absen harian (1 status kehadiran per hari) untuk ditampilkan di rapor
        $rekap_absen = \App\Models\absensi_siswa::rekapHarianSiswa((int) $siswa_id);

        $raporMeta = $this->getRaporMetadata($siswa, $tahun_aktif, $rata_rata);
        $catatanMapelDb = $raporMeta['catatan_mapel_db'] ?? [];
        foreach ($rekap_nilai as $m_id => &$item) {
            $namaMapel = $item['mata_pelajaran']->nama_mapel ?? 'Mata Pelajaran';
            $item['deskripsi_auto'] = $item['deskripsi'];
            $manualDesc = null;
            if (isset($catatanMapelDb[$namaMapel]) && is_string($catatanMapelDb[$namaMapel])) {
                $manualDesc = trim($catatanMapelDb[$namaMapel]);
            } elseif (isset($catatanMapelDb[(string) $m_id]) && is_string($catatanMapelDb[(string) $m_id])) {
                $manualDesc = trim($catatanMapelDb[(string) $m_id]);
            }
            if ($manualDesc !== null && $manualDesc !== '') {
                $item['deskripsi_manual'] = $manualDesc;
                $item['deskripsi'] = $manualDesc;
            } else {
                $item['deskripsi_manual'] = null;
            }
        }
        unset($item);

        $rankingInfo = app(\App\Services\SiakadRankingService::class)
            ->buildClassRankingContext($siswa->kelas_id ? (int) $siswa->kelas_id : null, (int) $siswa->id)['ranking_siswa'];

        return view('modul.siakad.siswa.raporSiswa', compact(
            'siswa', 'wallas', 'tahun_aktif', 'rekap_nilai', 'jenis_penilaian', 'rekap_absen', 'stats_akademik', 'tab', 'raporMeta', 'rankingInfo'
        ));
    }

    // ==========================================
    // MANAJEMEN PENGUMUMAN (ADMIN SIAKAD)
    // ==========================================
    public function kelolaPengumumanAdmin(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $target_filter = $request->query('target');
        $query = \App\Models\pengumuman::with(['sekolah', 'ruangKelas', 'siswa', 'guru'])
            ->orderByDesc('tanggal')
            ->orderByDesc('id');

        if ($target_filter && $target_filter !== 'semua_filter') {
            $query->where('target_tipe', $target_filter);
        }

        $pengumuman_list = $query->paginate(5);

        $daftar_sekolah = \App\Models\jenis_sekolah::all();
        $daftar_kelas = \App\Models\ruang_kelas::orderBy('nama_ruang')->get();
        $daftar_siswa = \App\Models\siswa::where('aktif', 1)->orderBy('nama')->get(['id', 'nama', 'nis', 'kelas_id']);
        $daftar_guru = \App\Models\guru::orderBy('nama')->get(['id', 'nama']);

        $stats = [
            'total' => \App\Models\pengumuman::count(),
            'semua' => \App\Models\pengumuman::where('target_tipe', 'semua')->count(),
            'sekolah' => \App\Models\pengumuman::where('target_tipe', 'sekolah')->count(),
            'kelas' => \App\Models\pengumuman::where('target_tipe', 'kelas')->count(),
            'role' => \App\Models\pengumuman::where('target_tipe', 'role')->count(),
            'spesifik' => \App\Models\pengumuman::where('target_tipe', 'spesifik')->count(),
        ];

        return view('modul.siakad.admin.kelolaPengumuman', compact(
            'pengumuman_list', 'daftar_sekolah', 'daftar_kelas', 'daftar_siswa', 'daftar_guru', 'stats', 'target_filter'
        ));
    }

    public function simpanPengumumanAdmin(Request $request) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $request->validate([
            'judul' => 'required|string|max:255',
            'isi' => 'required|string',
            'tanggal' => 'required|date',
            'target_tipe' => 'required|in:semua,sekolah,kelas,role,spesifik',
            'sekolah_id' => 'nullable|exists:jenis_sekolah,id',
            'kelas_id' => 'nullable|exists:ruang_kelas,id',
            'target_role' => 'nullable|in:g,s,all',
            'siswa_id' => 'nullable|exists:siswa,id',
            'guru_id' => 'nullable|exists:guru,id',
            'lampiran' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120'
        ]);

        $lampiran_path = null;
        if ($request->hasFile('lampiran')) {
            $file = $request->file('lampiran');
            $filename = 'pengumuman_' . time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
            $destination = public_path('storage/pengumuman');
            if (!file_exists($destination)) {
                @mkdir($destination, 0755, true);
            }
            $file->move($destination, $filename);
            $lampiran_path = 'storage/pengumuman/' . $filename;
        }

        \App\Models\pengumuman::create([
            'judul' => $request->judul,
            'penulis' => 'Admin SIAKAD',
            'isi' => $request->isi,
            'lampiran' => $lampiran_path,
            'tanggal' => $request->tanggal,
            'target_tipe' => $request->target_tipe,
            'target_role' => $request->target_role,
            'sekolah_id' => $request->target_tipe === 'sekolah' ? $request->sekolah_id : null,
            'kelas_id' => $request->target_tipe === 'kelas' ? $request->kelas_id : null,
            'siswa_id' => ($request->target_tipe === 'spesifik' && $request->tipe_spesifik === 'siswa') ? $request->siswa_id : null,
            'guru_id' => ($request->target_tipe === 'spesifik' && $request->tipe_spesifik === 'guru') ? $request->guru_id : null,
        ]);

        return redirect()->back()->with('success', 'Pengumuman baru berhasil diterbitkan.');
    }

    public function hapusPengumumanAdmin($id) {
        $check = $this->guardRoles(['a'], 'akademik');
        if ($check) return $check;

        $p = \App\Models\pengumuman::find($id);
        if ($p) {
            if ($p->lampiran && file_exists(public_path($p->lampiran))) {
                @unlink(public_path($p->lampiran));
            }
            $p->delete();
            return redirect()->back()->with('success', 'Pengumuman berhasil dihapus.');
        }
        return redirect()->back()->with('error', 'Pengumuman tidak ditemukan.');
    }

    // ==========================================
    // PENGUMUMAN UNTUK GURU SIAKAD
    // ==========================================
    public function pengumumanGuru(Request $request) {
        $check = $this->guardRoles(['g']);
        if ($check) return $check;

        $guru_id = session('id');
        $guru = \App\Models\guru::find($guru_id);
        $sekolah_id = $guru->sekolah_id ?? null;

        $pengumuman_db = \App\Models\pengumuman::where(function($q) use ($guru_id, $sekolah_id) {
                // 1. Target Semua
                $q->where('target_tipe', 'semua')
                // 2. Target Sekolah/Jenjang Guru
                ->orWhere(function($sub) use ($sekolah_id) {
                    $sub->where('target_tipe', 'sekolah');
                    if ($sekolah_id) {
                        $sub->where('sekolah_id', $sekolah_id);
                    }
                })
                // 3. Target Role Guru
                ->orWhere(function($sub) {
                    $sub->where('target_tipe', 'role')
                        ->whereIn('target_role', ['g', 'all']);
                })
                // 4. Target Personal Guru
                ->orWhere(function($sub) use ($guru_id) {
                    $sub->where('target_tipe', 'spesifik')
                        ->where('guru_id', $guru_id);
                });
            })
            ->orderByDesc('tanggal')
            ->orderByDesc('id')
            ->get();

        $list_pengumuman = $pengumuman_db->map(function ($p) {
            $target_label = 'Seluruh Civitas';
            if ($p->target_tipe === 'sekolah') {
                $target_label = 'Jenjang ' . ($p->sekolah->jenis ?? 'Sekolah');
            } elseif ($p->target_tipe === 'kelas') {
                $target_label = 'Kelas ' . ($p->ruangKelas->nama_ruang ?? '-');
            } elseif ($p->target_tipe === 'role') {
                $target_label = $p->target_role === 'g' ? 'Dewan Guru' : 'Siswa / Orang Tua';
            } elseif ($p->target_tipe === 'spesifik') {
                $target_label = 'Khusus Personal';
            }

            return (object)[
                'id' => $p->id,
                'tanggal' => $p->tanggal ? \Carbon\Carbon::parse($p->tanggal)->locale('id')->isoFormat('D MMMM Y') : now()->locale('id')->isoFormat('D MMMM Y'),
                'judul' => $p->judul,
                'penulis' => $p->penulis ?? 'Admin SIAKAD',
                'ringkasan' => \Illuminate\Support\Str::limit(strip_tags($p->isi), 140),
                'isi' => $p->isi,
                'lampiran' => $p->lampiran,
                'target_label' => $target_label,
            ];
        });

        return view('modul.siakad.guru.pengumumanGuru', compact('guru', 'list_pengumuman'));
    }

    /**
     * Simpan Evaluasi Rapor Santri (Catatan, Predikat Kegiatan, dan Prestasi) ke Database
     */
    public function simpanEvaluasiRapor(Request $request) {
        $check = $this->guardRoles(['g', 'a']);
        if ($check) return $check;

        $siswa_id = $request->input('siswa_id');
        $tahun_aktif = \App\Models\tahun_ajaran::where('aktif', 1)->first() ?? \App\Models\tahun_ajaran::orderByDesc('id')->first();
        $tahun_id = $request->input('tahun_ajaran_id', $tahun_aktif->id ?? null);
        $semester = $request->input('semester', ($tahun_aktif->semester ?? 1) == 2 ? 2 : 1);

        $catatan = $request->input('catatan_walas');
        $kegiatan = $request->input('kegiatan'); // array [{kegiatan, predikat, keterangan}]
        $prestasi = $request->input('prestasi'); // array of string
        $tanggal = $request->input('tanggal_rapor');
        $kepsek = $request->input('nama_kepsek');
        $walas = $request->input('nama_walas');

        $updateData = [
            'catatan_walas' => $catatan,
            'evaluasi_kegiatan' => $kegiatan,
            'tanggal_rapor' => $tanggal,
            'nama_kepsek' => $kepsek,
            'nama_walas' => $walas,
        ];

        if ($request->exists('catatan_mapel')) {
            $rawCatatanMapel = $request->input('catatan_mapel');
            $cleanCatatanMapel = [];
            if (is_array($rawCatatanMapel)) {
                foreach ($rawCatatanMapel as $mapelKey => $descVal) {
                    $cleanKey = trim((string) $mapelKey);
                    $cleanVal = is_string($descVal) ? trim($descVal) : '';
                    if ($cleanKey !== '' && $cleanVal !== '') {
                        $cleanCatatanMapel[$cleanKey] = $cleanVal;
                    }
                }
            }
            $updateData['catatan_mapel'] = !empty($cleanCatatanMapel) ? $cleanCatatanMapel : null;
        }

        $evaluasi = \App\Models\evaluasi_rapor_siswa::updateOrCreate(
            [
                'siswa_id' => $siswa_id, 
                'tahun_ajaran_id' => $tahun_id, 
                'semester' => $semester
            ],
            $updateData
        );

        if (is_array($prestasi)) {
            \App\Models\prestasi_siswa::where('siswa_id', $siswa_id)
                ->where('tahun_ajaran_id', $tahun_id)
                ->where('semester', $semester)
                ->delete();

            foreach ($prestasi as $pres) {
                if (trim($pres) !== '') {
                    \App\Models\prestasi_siswa::create([
                        'siswa_id' => $siswa_id,
                        'tahun_ajaran_id' => $tahun_id,
                        'semester' => $semester,
                        'nama_prestasi' => trim($pres),
                        'created_by' => session('role') === 'a' ? 'admin' : 'walas',
                    ]);
                }
            }
        }

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Evaluasi dan prestasi rapor berhasil disimpan ke database.',
                'evaluasi' => $evaluasi
            ]);
        }

        return redirect()->back()->with('success', 'Evaluasi dan prestasi rapor santri berhasil disimpan ke database.');
    }

    /**
     * Simpan Massal Catatan & Prestasi Santri Kelas (Rapor Walas)
     */
    public function simpanMassalPrestasiWalas(Request $request) {
        $check = $this->guardRoles(['g', 'a']);
        if ($check) return $check;

        if ($request->input('action') === 'simpan_ttd_walas') {
            $request->validate([
                'kelas_id' => 'nullable|integer',
                'ttd_walas' => 'nullable|string',
            ]);

            if (session('role') === 'a') {
                $kelasId = $request->input('kelas_id');
                $wallas = $kelasId ? \App\Models\wallas::where('kelas_id', $kelasId)->first() : null;
                if (!$wallas) {
                    $msg = 'Kelas ini belum memiliki Wali Kelas yang ditugaskan. Silakan tugaskan Wali Kelas terlebih dahulu.';
                    if ($request->ajax() || $request->wantsJson()) {
                        return response()->json(['success' => false, 'message' => $msg], 422);
                    }
                    return redirect()->back()->with('error', $msg);
                }
            } else {
                $wallas = \App\Models\wallas::where('guru_id', session('id'))->first();
                if (!$wallas || ($request->filled('kelas_id') && (int)$request->input('kelas_id') !== (int)$wallas->kelas_id)) {
                    $msg = 'Akses ditolak. Anda hanya dapat mengubah tanda tangan kelas perwalian Anda sendiri.';
                    if ($request->ajax() || $request->wantsJson()) {
                        return response()->json(['success' => false, 'message' => $msg], 403);
                    }
                    return redirect()->back()->with('error', $msg);
                }
            }

            $ttdWalas = $request->filled('ttd_walas') ? trim($request->input('ttd_walas')) : null;
            $wallas->update(['ttd_walas' => $ttdWalas]);

            // Bersihkan override lama per-siswa di kelas ini agar seluruh siswa mengikuti TTD kelas terbaru
            $siswaIds = \App\Models\siswa::where('kelas_id', $wallas->kelas_id)->pluck('id');
            if ($siswaIds->isNotEmpty()) {
                \App\Models\evaluasi_rapor_siswa::whereIn('siswa_id', $siswaIds)->update(['ttd_walas' => null]);
            }

            $msg = $ttdWalas
                ? 'Tanda tangan Wali Kelas berhasil disimpan dan otomatis berlaku untuk seluruh siswa di kelas.'
                : 'Tanda tangan Wali Kelas berhasil dihapus dari kelas ini.';

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $msg,
                    'ttd_walas' => $ttdWalas,
                ]);
            }

            $redirectUrl = '/sk/rapor-walas' . (session('role') === 'a' ? '?kelas_id=' . $wallas->kelas_id : '');
            return redirect($redirectUrl)->with('success', $msg);
        }

        $tahun_aktif = \App\Models\tahun_ajaran::where('aktif', 1)->first() ?? \App\Models\tahun_ajaran::orderByDesc('id')->first();
        $tahun_id = $tahun_aktif->id ?? null;
        $semester = ($tahun_aktif->semester ?? 1) == 2 ? 2 : 1;

        $items = $request->input('siswa', []); // array keyed by siswa_id
        foreach ($items as $s_id => $data) {
            $catatan = $data['catatan'] ?? null;
            $prestasi_text = $data['prestasi'] ?? null;

            if ($catatan !== null) {
                \App\Models\evaluasi_rapor_siswa::updateOrCreate(
                    ['siswa_id' => $s_id, 'tahun_ajaran_id' => $tahun_id, 'semester' => $semester],
                    ['catatan_walas' => $catatan]
                );
            }

            if ($prestasi_text !== null) {
                \App\Models\prestasi_siswa::where('siswa_id', $s_id)
                    ->where('tahun_ajaran_id', $tahun_id)
                    ->where('semester', $semester)
                    ->delete();

                $lines = explode("\n", str_replace("\r", "", $prestasi_text));
                foreach ($lines as $line) {
                    $trim = trim($line);
                    if ($trim !== '') {
                        \App\Models\prestasi_siswa::create([
                            'siswa_id' => $s_id,
                            'tahun_ajaran_id' => $tahun_id,
                            'semester' => $semester,
                            'nama_prestasi' => $trim,
                            'created_by' => session('role') === 'a' ? 'admin' : 'walas',
                        ]);
                    }
                }
            }
        }

        return redirect('/sk/rapor-walas?tab=prestasi')->with('success', 'Seluruh catatan dan prestasi siswa kelas berhasil disimpan ke database.');
    }

    /**
     * Resolusi jenjang sekolah (tk, sd, smp, sma) berdasarkan nama kelas/ruang dan fallback jenis sekolah.
     */
    protected function resolveJenjang(?string $namaRuang = null, ?string $jenisDb = null, string $default = 'smp'): string
    {
        $nama = strtolower(trim((string) $namaRuang));
        $jenis = strtolower(trim((string) $jenisDb));

        if ($nama !== '') {
            if (preg_match('/\btk\b/', $nama)) return 'tk';
            if (preg_match('/\bsd\b/', $nama)) return 'sd';
            if (preg_match('/\bsmp\b/', $nama)) return 'smp';
            if (preg_match('/\bsma\b/', $nama)) return 'sma';

            if (preg_match('/\b(7|8|9)\b/', $nama)) return 'smp';
            if (preg_match('/\b(1|2|3|4|5|6)\b/', $nama)) return 'sd';
            if (preg_match('/\b(10|11|12)\b/', $nama)) return 'sma';
        }

        if (in_array($jenis, ['tk', 'sd', 'smp', 'sma'], true)) {
            return $jenis;
        }

        return $default;
    }

    /**
     * Ambil Pengaturan Rapor sesuai jenjang dengan fallback ke pengaturan 'semua'.
     */
    protected function resolvePengaturanRaporByJenjang(?string $jenjang = 'semua', bool $withFallback = true)
    {
        $jenjang = strtolower(trim((string) ($jenjang ?: 'semua')));

        if ($jenjang !== 'semua') {
            $specific = \App\Models\pengaturan_rapor::where('jenjang', $jenjang)->first();
            if ($specific) {
                return $specific;
            }
            if (!$withFallback) {
                return null;
            }
        }

        return \App\Models\pengaturan_rapor::where('jenjang', 'semua')->first()
            ?? ($withFallback ? \App\Models\pengaturan_rapor::first() : null);
    }

    /**
     * Helper Metadata Rapor Siswa (Jenjang, Fase, Watermark Logo, Master Kegiatan & Database Values)
     */
    protected function getRaporMetadata($siswa, $tahun_aktif = null, $rata_rata_rapor = 0)
    {
        $nama_ruang = strtolower($siswa->kelas->nama_ruang ?? ($siswa->kelas->nama_kelas ?? ''));
        $jenis_db = strtolower($siswa->sekolah->jenis ?? '');

        $jenjang = $this->resolveJenjang($nama_ruang, $jenis_db, 'smp');

        $nama_sekolah = match($jenjang) {
            'sd' => "SD QUR'AN IMAM SYAFI'I",
            'smp' => "SMP QUR'AN IMAM SYAFI'I",
            'tk' => "TK QUR'AN IMAM SYAFI'I",
            'sma' => "SMA QUR'AN IMAM SYAFI'I",
            default => "SMP QUR'AN IMAM SYAFI'I"
        };

        // Watermark: SD = logo_sd.jpg, SMP = logo_smp.webp, TK = KOSONG (null tanpa logo)
        $watermark_logo = null;
        if ($jenjang === 'sd') {
            $watermark_logo = asset('img/logo_sd.jpg');
        } elseif ($jenjang === 'smp') {
            $watermark_logo = asset('img/logo_smp.webp');
        } elseif ($jenjang === 'tk') {
            $watermark_logo = null;
        }

        // Ekstrak tingkat dan tentukan Fase Kurikulum Merdeka
        $tingkat = \App\Models\mata_pelajaran::extractTingkat($nama_ruang);
        $fase = match(true) {
            $jenjang === 'tk' => 'Fondasi',
            in_array($tingkat, [1, 2]) => 'A',
            in_array($tingkat, [3, 4]) => 'B',
            in_array($tingkat, [5, 6]) => 'C',
            in_array($tingkat, [7, 8, 9]) => 'D',
            $tingkat == 10 => 'E',
            in_array($tingkat, [11, 12]) => 'F',
            default => ($jenjang === 'sd' ? 'B' : 'D')
        };

        $kelas_label = $tingkat ? (string)$tingkat : ($siswa->kelas->nama_ruang ?? '-');
        $alamat_sekolah = "Jl. Rapolinja Tinggede, lrg. Imam Syafii, Kec. Marawola, Kab. Sigi";
        $tempat_rapor = "Tinggede";
        $nama_kepsek = "Rajihul Haq, S.Sos";
        $nip_kepsek = "-";
        $tanggal_rapor = "20 Desember 2025";
        $nama_walas = null;
        $catatan_walas_default = "Alhamdulillah {$siswa->nama} mulai menunjukkan semangat belajar yang lebih baik dan keberanian untuk bertanya dalam memahami materi. Hasil belajar ananda semakin menunjukkan kemajuan.\n\nHarapan ustadzah, ananda dapat lebih fokus dan konsisten dalam belajar, memanfaatkan waktu dengan efektif, serta melibatkan Allah dalam proses belajar.\n\nBaarakAllahu fiik nak shalih";

        // Ambil Pengaturan Rapor & Pengesahan per jenjang yang dikelola Admin dari Database
        $pengaturanRapor = $this->resolvePengaturanRaporByJenjang($jenjang, true);
        if ($pengaturanRapor) {
            if (!empty($pengaturanRapor->tanggal_rapor)) $tanggal_rapor = $pengaturanRapor->tanggal_rapor;
            if (!empty($pengaturanRapor->nama_kepsek)) $nama_kepsek = $pengaturanRapor->nama_kepsek;
            if (!empty($pengaturanRapor->nip_kepsek)) $nip_kepsek = $pengaturanRapor->nip_kepsek;
            if (!empty($pengaturanRapor->tempat_rapor)) $tempat_rapor = $pengaturanRapor->tempat_rapor;
            if (!empty($pengaturanRapor->catatan_walas_template)) {
                $catatan_walas_default = str_replace('{nama}', $siswa->nama, $pengaturanRapor->catatan_walas_template);
            }
        }

        // Ambil Master Kegiatan Sekolah dari Database (Dikelola oleh Admin)
        $masterKegiatan = \App\Models\kegiatan_sekolah::where('aktif', true)
            ->where(function($q) use ($jenjang) {
                $q->where('jenjang', 'semua')->orWhere('jenjang', $jenjang);
            })
            ->orderBy('urutan')
            ->get();

        $kegiatan_sekolah_default = [];
        if ($masterKegiatan->isNotEmpty()) {
            foreach ($masterKegiatan as $mk) {
                $kegiatan_sekolah_default[] = [
                    'kegiatan' => $mk->nama_kegiatan,
                    'predikat' => 'Sangat baik',
                    'keterangan' => $mk->keterangan_default ?: "Sangat baik, aktif dan disiplin dalam mengikuti kegiatan {$mk->nama_kegiatan}."
                ];
            }
        } else {
            // Fallback jika tabel master belum ada isi
            $kegiatan_sekolah_default = [
                ['kegiatan' => 'Mabit', 'predikat' => 'Sangat baik', 'keterangan' => 'Sangat baik, Mengikuti kegiatan Mabit dengan antusias dan melaksanakan ibadah secara mandiri dan berjamaah dengan disiplin'],
                ['kegiatan' => 'Dzikir Pagi', 'predikat' => 'Sangat baik', 'keterangan' => 'Sangat baik, Berpartisipasi aktif dalam kegiatan dzikir pagi serta menjaga adab selama kegiatan berlangsung'],
                ['kegiatan' => 'Ilqai Kalimat', 'predikat' => 'Baik', 'keterangan' => 'Baik, Menunjukkan kemampuan berbicara di depan umum melalui kegiatan ini dengan baik'],
                ['kegiatan' => 'Puasa Sunnah Kamis', 'predikat' => 'Cukup baik', 'keterangan' => 'Cukup baik, Perlu peningkatan kebiasaan puasa Sunnah kamis secara rutin'],
            ];
        }

        // Ambil Master Jenis Prestasi (Template Prestasi) yang dikelola Admin dari Database
        $masterPrestasi = \App\Models\master_prestasi::where('aktif', true)
            ->where(function($q) use ($jenjang) {
                $q->where('jenjang', 'semua')->orWhere('jenjang', $jenjang);
            })
            ->orderBy('urutan')
            ->pluck('nama_prestasi')
            ->toArray();

        $prestasi_default = !empty($masterPrestasi) ? array_slice($masterPrestasi, 0, 1) : ['Tasmi hafalan juz 30 & 29 sekali duduk'];
        $daftar_preset_prestasi = !empty($masterPrestasi) ? $masterPrestasi : ['Tasmi hafalan juz 30 & 29 sekali duduk', 'Juara 1 MHQ Tingkat Kota'];

        // Sinkronisasi data aktual dari Database jika sudah disimpan sebelumnya
        $tahun_id = $tahun_aktif->id ?? null;
        $semester_val = ($tahun_aktif->semester ?? 1) == 2 ? 2 : 1;

        $evaluasiDb = \App\Models\evaluasi_rapor_siswa::where('siswa_id', $siswa->id)
            ->where(function($q) use ($tahun_id, $semester_val) {
                if ($tahun_id) $q->where('tahun_ajaran_id', $tahun_id);
                $q->where('semester', $semester_val);
            })->first();

        if ($evaluasiDb) {
            if (!empty($evaluasiDb->catatan_walas)) {
                $catatan_walas_default = $evaluasiDb->catatan_walas;
            }
            if (!empty($evaluasiDb->evaluasi_kegiatan) && is_array($evaluasiDb->evaluasi_kegiatan)) {
                // Sinkronkan penilaian tersimpan dengan daftar master kegiatan terkini dari Admin
                $existingMap = [];
                foreach ($evaluasiDb->evaluasi_kegiatan as $ek) {
                    if (isset($ek['kegiatan'])) {
                        $existingMap[$ek['kegiatan']] = $ek;
                    }
                }
                $mergedKegiatan = [];
                foreach ($kegiatan_sekolah_default as $mk) {
                    if (isset($existingMap[$mk['kegiatan']])) {
                        $mergedKegiatan[] = $existingMap[$mk['kegiatan']];
                        unset($existingMap[$mk['kegiatan']]);
                    } else {
                        $mergedKegiatan[] = $mk;
                    }
                }
                foreach ($existingMap as $rem) {
                    $mergedKegiatan[] = $rem;
                }
                $kegiatan_sekolah_default = $mergedKegiatan;
            }
            if (!empty($evaluasiDb->tanggal_rapor)) {
                $tanggal_rapor = $evaluasiDb->tanggal_rapor;
            }
            if (!empty($evaluasiDb->nama_kepsek)) {
                $nama_kepsek = $evaluasiDb->nama_kepsek;
            }
            if (!empty($evaluasiDb->nama_walas)) {
                $nama_walas = $evaluasiDb->nama_walas;
            }
        }

        $prestasiDb = \App\Models\prestasi_siswa::where('siswa_id', $siswa->id)
            ->where(function($q) use ($tahun_id, $semester_val) {
                if ($tahun_id) $q->where('tahun_ajaran_id', $tahun_id);
                $q->where('semester', $semester_val);
            })->get();

        if ($prestasiDb->isNotEmpty()) {
            $prestasi_default = $prestasiDb->pluck('nama_prestasi')->toArray();
        }

        $has_evaluasi_db = ($evaluasiDb && !empty($evaluasiDb->catatan_walas));
        $catatan_mapel_db = ($evaluasiDb && is_array($evaluasiDb->catatan_mapel)) ? $evaluasiDb->catatan_mapel : [];
        $has_catatan_mapel_db = !empty($catatan_mapel_db);
        $has_prestasi_db = $prestasiDb->isNotEmpty();

        $wallasKelas = $siswa->kelas_id ? \App\Models\wallas::where('kelas_id', $siswa->kelas_id)->first() : null;
        $ttd_walas = !empty($wallasKelas->ttd_walas) ? $wallasKelas->ttd_walas : null;
        $ttd_kepsek = !empty($pengaturanRapor->ttd_kepsek) ? $pengaturanRapor->ttd_kepsek : null;

        return compact(
            'jenjang', 'nama_sekolah', 'watermark_logo', 'fase', 'kelas_label', 'alamat_sekolah', 'tempat_rapor',
            'nama_kepsek', 'nip_kepsek', 'tanggal_rapor', 'nama_walas', 'kegiatan_sekolah_default', 'prestasi_default', 'catatan_walas_default', 'daftar_preset_prestasi',
            'has_evaluasi_db', 'has_prestasi_db', 'catatan_mapel_db', 'has_catatan_mapel_db', 'ttd_walas', 'ttd_kepsek'
        );
    }

    /**
     * Generator Deskripsi Capaian Kompetensi Kurikulum Merdeka Islami (Sesuai dokumen acuan zaky.docx)
     */
    protected function getCapaianKompetensiMapel($namaMapel, $nilai, $kkm = 75)
    {
        $mapel = strtolower($namaMapel);
        $na = (float)$nilai;

        if (str_contains($mapel, 'agama') || str_contains($mapel, 'pai') || str_contains($mapel, 'islam') || str_contains($mapel, 'aqidah')) {
            if ($na >= 85) {
                return "Alhamdulillah ananda sangat memahami konsep Utsulu Atsalasta (Pengetahuan Tentang Allah, Agama Islam, dan Rasulullah) serta mengamalkannya dalam adab sehari-hari dengan sangat baik.";
            } elseif ($na >= $kkm) {
                return "Alhamdulillah Peserta didik cukup memahami konsep Utsulu Atsalasta (Pengetahuan Tentang Allah, Pengetahuan Tentang Agama Islam Pengetahuan Tentang Nabi Muhammad) dengan baik.";
            } else {
                return "Perlu bimbingan dan penguatan lebih lanjut dalam memahami konsep dasar Aqidah dan adab ibadah praktis.";
            }
        }

        if (str_contains($mapel, 'pancasila') || str_contains($mapel, 'pkn') || str_contains($mapel, 'kewarganegaraan')) {
            if ($na >= 80) {
                return "Alhamdulillah Ananda mampu memahami proses perumusan Pancasila mulai dari sidang BPUPKI, peran Panitia Sembilan dalam Piagam Jakarta, hingga penetapan Pancasila sebagai dasar negara, menguasai makna setiap sila dan pentingnya penerapan nilai-nilai Pancasila dalam kehidupan sehari-hari, terlihat dari kemampuannya mengaitkan peristiwa sejarah dengan sikap yang sesuai nilai Pancasila.";
            } elseif ($na >= $kkm) {
                return "Alhamdulillah ananda memahami makna setiap sila dan pentingnya penerapan nilai-nilai Pancasila dalam kehidupan sehari-hari.";
            } else {
                return "Perlu pendampingan dalam memahami sejarah perumusan dasar negara dan nilai-nilai kebangsaan.";
            }
        }

        if (str_contains($mapel, 'bahasa indonesia') || str_contains($mapel, 'indonesia')) {
            if ($na >= 80) {
                return "Alhamdulillah ananda sangat mampu memahami pengertian teks deskripsi dan fungsinya dalam sebuah tulisan, mengidentifikasi ciri kebahasaan teks deskripsi, seperti kata konkret dan kata pemerincian, membedakan jenis-jenis teks deskripsi (objektif, subjektif, bagian). Menjelaskan pengertian puisi rakyat dan ciri khas sastra lisan, membedakan pantun dan puisi rakyat lain dari segi struktur dan karakteristiknya dan memahami fungsi puisi rakyat. Menjelaskan pengertian cerita fantasi dan ciri-cirinya, dan menentukan nilai-nilai dalam cerita fantasi (ketuhanan, sosial, budaya)";
            } elseif ($na >= $kkm) {
                return "Alhamdulillah ananda mampu memahami gagasan utama dalam teks deskripsi dan menyusun kalimat efektif dengan baik.";
            } else {
                return "Perlu latihan membaca pemahaman dan memperkaya perbendaharaan kosakata bahasa Indonesia.";
            }
        }

        if (str_contains($mapel, 'matematika')) {
            if ($na >= 85) {
                return "Sangat menguasai konsep dasar bilangan bulat (positif dan negatif), operasi hitung campuran, bilangan rasional (pecahan, desimal, persen), serta terampil menyelesaikan masalah pemodelan rasio dan perbandingan secara tepat.";
            } elseif ($na >= $kkm) {
                return "Memahami konsep dasar bilangan bulat (positif dan negatif), mampu mengurutkan, serta melakukan operasi hitung campuran; Memahami konsep bilangan rasional (pecahan, desimal, persen) dan mampu mengubah bentuknya dengan tepat; Menguasai konsep rasio (perbandingan), dapat menentukan rasio dari dua besaran serta menyelesaikan masalah perbandingan.";
            } else {
                return "Perlu latihan intensif pada operasi hitung campuran bilangan bulat dan pecahan.";
            }
        }

        if (str_contains($mapel, 'inggris') || str_contains($mapel, 'english')) {
            if ($na >= 85) {
                return "Alhamdulillah, ananda sangat mahir menggunakan berbagai ungkapan greetings dan responsnya dengan percaya diri, memperkenalkan diri dengan lancar, menguasai subject pronouns, serta terampil dalam percakapan sehari-hari.";
            } elseif ($na >= $kkm) {
                return "Alhamdulillah, ananda mampu menggunakan berbagai ungkapan greetings (Hi, Hello, Good morning, etc.) dan mampu merespons sapaan dengan tepat. Mampu memperkenalkan diri menggunakan berbagai pola kalimat (Hello, my name is..., Let me introduce myself...) Mampu membedakan dan menggunakan subject pronouns. Mampu membedakan pembagian makanan (Snack, Food & Drinks) dan mampu menggunakan ungkapan ketika berada di restoran";
            } else {
                return "Perlu pembiasaan menghafal kosakata dasar harian (vocabulary) dan melatih pelafalan bahasa Inggris.";
            }
        }

        if (str_contains($mapel, 'biologi') || str_contains($mapel, 'ipa') || str_contains($mapel, 'alam')) {
            if ($na >= 85) {
                return "Alhamdulillah ananda sangat terampil dalam analisis sistem organisasi kehidupan, pengukuran besaran, perubahan wujud zat, perpindahan kalor, dan pemahaman konsep dasar gaya dan gerak.";
            } elseif ($na >= $kkm) {
                return "Alhamdulilah ananda mampu dalam pengukuran besaran, analisis perubahan wujud zat, mekanisme perpindahan kalor, dan pemahaman konsep dasar gaya dan gerak (perpindahan, kelajuan).";
            } else {
                return "Perlu bimbingan dalam memahami konsep perpindahan kalor dan penerapan prinsip metode ilmiah.";
            }
        }

        if (str_contains($mapel, 'ips') || str_contains($mapel, 'sosial')) {
            if ($na >= 85) {
                return "Alhamdulillah ananda sangat baik dalam menganalisis interaksi sosial budaya, sejarah kepulauan nusantara, serta potensi ekonomi sumber daya alam dan kegiatan ekonomi masyarakat.";
            } elseif ($na >= $kkm) {
                return "Alhamdulillah ananda mampu memahami konsep dasar kehidupan awal keluarga dan sosialisasi, serta mampu mengenali lingkungan sekitar dan isu-isu pelestarian. Memiliki pemahaman yang cukup baik mengenai potensi ekonomi sumber daya alam dan kegiatan ekonomi masyarakat.";
            } else {
                return "Perlu pendampingan dalam memahami peta lingkungan geografis dan dinamika interaksi sosial.";
            }
        }

        if (str_contains($mapel, 'pjok') || str_contains($mapel, 'penjas') || str_contains($mapel, 'olahraga') || str_contains($mapel, 'memanah')) {
            if ($na >= 85) {
                return "Alhamdulillah ananda mampu menggunakan peralatan memanah dengan baik, memanah dengan fokus tinggi dan presisi, memahami nilai-nilai sunnah memanah, serta menguasai teknik dasar pembelajaran bela diri dengan disiplin.";
            } elseif ($na >= $kkm) {
                return "Alhamdulillah ananda mampu, Menggunakan peralatan memanah dengan baik, Memanah dengan baik, Memahani nilai-nilai sunnah memanah, Memahami pembelajaran bela diri";
            } else {
                return "Perlu meningkatkan kebugaran jasmani, konsentrasi, dan ketertiban dalam olahraga sunnah memanah.";
            }
        }

        if (str_contains($mapel, 'arab')) {
            if ($na >= 85) {
                return "Alhamdulillah ananda sangat fasih menyebut makanan dan minuman, mengungkapkan kesukaan secara sederhana, menyebut nama dan waktu salat serta memahami kosakata ibadah. Siswa juga mahir mendeskripsikan tempat tinggal dan aktivitas harian dengan bahasa Arab.";
            } elseif ($na >= $kkm) {
                return "Alhamdulillah ananda sangat mampu menyebut makanan dan minuman serta mengungkapkan kesukaan secara sederhana, menyebut nama dan waktu salat serta memahami kosakata dasar tentang ibadah. Siswa juga mampu mengenali kosakata rumah dan menjelaskan tempat tinggal dengan kalimat sederhana, menyebutkan aktivitas harian dan menceritakan rutinitas dengan bahasa sederhana, mengenali benda-benda di sekolah dan mengikuti instruksi dasar pembelajaran, menyebut profesi dan mendeskripsikan pekerjaan dengan kalimat sederhana.";
            } else {
                return "Perlu muroja'ah mufrodat dasar (kosakata harian) dan latihan merangkai kalimat bahasa Arab sederhana.";
            }
        }

        if (str_contains($mapel, 'tahfidz') || str_contains($mapel, 'qur') || str_contains($mapel, 'tajwid')) {
            if ($na >= 85) {
                return "Alhamdulillah ananda memiliki hafalan yang mutqin, menguasai makharijul huruf dan kaidah tajwid, serta istiqomah dalam muroja'ah hafalan.";
            } elseif ($na >= $kkm) {
                return "Alhamdulillah ananda lancar dalam membaca Al-Qur'an bertajwid dan bersemangat menambah hafalan ayat-ayat Al-Qur'an.";
            } else {
                return "Perlu bimbingan khusus pada kelancaran makharijul huruf dan kedisiplinan jadwal muroja'ah.";
            }
        }

        // Generic fallback
        if ($na >= 85) {
            return "Alhamdulillah ananda menunjukkan penguasaan yang sangat baik terhadap seluruh tujuan pembelajaran pada mata pelajaran {$namaMapel} dan berakhlak terpuji.";
        } elseif ($na >= $kkm) {
            return "Alhamdulillah ananda telah mencapai ketuntasan tujuan pembelajaran pada mata pelajaran {$namaMapel} dengan baik.";
        } else {
            return "Perlu bimbingan dan pendampingan lebih lanjut untuk mencapai kriteria ketercapaian tujuan pembelajaran pada mata pelajaran {$namaMapel}.";
        }
    }
}



