<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\ActivityLogger;
use App\Http\Controllers\Controller;
use App\Models\BmnBarang;
use App\Models\BmnJenisKerusakan;
use App\Models\BmnKategori;
use App\Models\BmnRuangan;
use App\Models\Pengguna;
use App\Models\PerawatanInventaris;
use App\Models\UnitKerja;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class BmnController extends Controller
{
    private function tentukanKondisi($persentase)
    {
        if ($persentase >= 90) return 'Sangat Baik';
        if ($persentase >= 70) return 'Baik';
        if ($persentase >= 50) return 'Kurang Baik';
        return 'Rusak / Cacat';
    }

    private function generateUniqueKode()
    {
        $prefix = 'BRG';
        $year = Carbon::now()->format('Y');

        $last = BmnBarang::where('kode_barang', 'like', "{$prefix}-{$year}-%")
            ->orderBy('kode_barang', 'desc')
            ->first();

        $next = $last ? intval(substr($last->kode_barang, -4)) + 1 : 1;

        return sprintf("%s-%s-%04d", $prefix, $year, $next);
    }

    public function ruanganIndex()
    {
        $ruangan = BmnRuangan::orderBy('nama_ruangan', 'asc')->paginate(10);
        $title = 'Ruangan BMN';
        return view('admin.bmn.ruangan.index', compact('ruangan', 'title'));
    }

    public function ruanganStore(Request $request)
    {
        $validated = $request->validate([
            'nama_ruangan'   => 'required|unique:bmn_ruangans,nama_ruangan',
            'gambar_ruangan'  => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
        ], [
            'nama_ruangan.required' => 'Nama ruangan wajib diisi.',
            'nama_ruangan.unique'   => 'Nama ruangan sudah terdaftar, gunakan nama lain.',
        ]);

        $validated['uuid'] = Str::uuid();

        if ($request->hasFile('gambar_ruangan')) {
            $file = $request->file('gambar_ruangan');
            $manager = new ImageManager(new Driver());
            $name = 'ruangan_' . time() . '.' . $file->getClientOriginalExtension();
            $img = $manager->read($file)->scaleDown(800, 800);
            $path = 'bmn/ruangan/' . $name;
            Storage::disk('public')->put($path, $img->encodeByExtension($file->getClientOriginalExtension(), quality: 80));
            $validated['gambar_ruangan'] = $path;
        }

        $ruangan = BmnRuangan::create($validated);

        ActivityLogger::catat(
            'Tambah',
            'Ruangan',
            'Menambahkan ruangan "' . $ruangan->nama_ruangan . '"'
        );

        return redirect()->back()->with('success', 'Ruangan berhasil ditambahkan.');
    }

    public function ruanganEdit($uuid)
    {
        $ruangan = BmnRuangan::where('uuid', $uuid)->firstOrFail();
        return response()->json($ruangan);
    }

    public function ruanganUpdate(Request $request, $uuid)
    {
        $ruangan = BmnRuangan::where('uuid', $uuid)->firstOrFail();

        $request->validate([
            'nama_ruangan'   => 'required|unique:bmn_ruangans,nama_ruangan,' . $ruangan->id,
            'gambar_ruangan'  => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
        ], [
            'nama_ruangan.required' => 'Nama ruangan wajib diisi.',
            'nama_ruangan.unique'   => 'Nama ruangan sudah terdaftar, gunakan nama lain.',
        ]);

        $namaLama = $ruangan->nama_ruangan;
        $namaBaru = $request->nama_ruangan;

        $updateData = ['nama_ruangan' => $namaBaru];

        if ($request->hasFile('gambar_ruangan')) {
            // Hapus gambar lama jika ada
            if ($ruangan->gambar_ruangan && Storage::disk('public')->exists($ruangan->gambar_ruangan)) {
                Storage::disk('public')->delete($ruangan->gambar_ruangan);
            }
            $file = $request->file('gambar_ruangan');
            $manager = new ImageManager(new Driver());
            $name = 'ruangan_' . time() . '.' . $file->getClientOriginalExtension();
            $img = $manager->read($file)->scaleDown(800, 800);
            $path = 'bmn/ruangan/' . $name;
            Storage::disk('public')->put($path, $img->encodeByExtension($file->getClientOriginalExtension(), quality: 80));
            $updateData['gambar_ruangan'] = $path;
        }

        $ruangan->update($updateData);

        // Cascade: update semua barang yang tertaut pada ruangan ini
        if ($namaLama !== $namaBaru) {
            BmnBarang::where('ruangan', $namaLama)->update(['ruangan' => $namaBaru]);
        }

        // Cascade: jika gambar ruangan baru ditambahkan, isi posisi barang
        // yang tertaut pada ruangan ini dan belum memiliki foto posisi sendiri.
        if ($request->hasFile('gambar_ruangan') && isset($updateData['gambar_ruangan'])) {
            $newGambarPath = $updateData['gambar_ruangan'];
            $ruanganNamaBaru = $namaBaru; // nama ruangan setelah update

            $barangsWithoutPosisi = BmnBarang::where('ruangan', $ruanganNamaBaru)
                ->whereNull('posisi')
                ->get();

            foreach ($barangsWithoutPosisi as $b) {
                // Salin file agar tiap barang punya copy independen
                $ext      = pathinfo($newGambarPath, PATHINFO_EXTENSION);
                $copyName = time() . '_' . $b->id . '_posisi_ruangan.' . $ext;
                $copyPath = 'bmn/posisi/' . $copyName;
                Storage::disk('public')->copy($newGambarPath, $copyPath);
                $b->update(['posisi' => $copyPath]);
            }
        }

        ActivityLogger::catat(
            'Edit',
            'Ruangan',
            'Mengubah ruangan "' . $namaLama . '" menjadi "' . $ruangan->nama_ruangan . '"'
        );

        return response()->json(['success' => true]);
    }

    public function ruanganDestroy($uuid)
    {
        $ruangan = BmnRuangan::where('uuid', $uuid)->firstOrFail();
        $namaRuangan = $ruangan->nama_ruangan;

        // Hapus gambar jika ada
        if ($ruangan->gambar_ruangan && Storage::disk('public')->exists($ruangan->gambar_ruangan)) {
            Storage::disk('public')->delete($ruangan->gambar_ruangan);
        }

        $ruangan->delete();

        ActivityLogger::catat(
            'Hapus',
            'Ruangan',
            'Menghapus ruangan "' . $namaRuangan . '"'
        );

        return redirect()->back()->with('success', 'Ruangan berhasil dihapus.');
    }

    /**
     * API: Ambil gambar ruangan berdasarkan nama ruangan (untuk form create BMN)
     */
    public function ruanganGetImage(Request $request)
    {
        $nama = $request->input('nama_ruangan');
        $ruangan = BmnRuangan::where('nama_ruangan', $nama)->first();

        if ($ruangan && $ruangan->gambar_ruangan && Storage::disk('public')->exists($ruangan->gambar_ruangan)) {
            return response()->json([
                'success' => true,
                'gambar_url' => asset('storage/' . $ruangan->gambar_ruangan),
            ]);
        }

        return response()->json(['success' => false]);
    }

    public function ruanganSearch(Request $request)
    {
        $keyword = $request->search;
        $ruangan = BmnRuangan::where('nama_ruangan', 'like', "%{$keyword}%")
            ->paginate(10);
        $title = 'Hasil Pencarian Ruangan';
        return view('admin.bmn.ruangan.index', compact('ruangan', 'title'));
    }

    public function kategoriIndex()
    {
        $kategori = BmnKategori::orderBy('nama_kategori', 'asc')->paginate(10);
        $title = 'Kategori BMN';
        return view('admin.bmn.kategori.index', compact('kategori', 'title'));
    }

    public function kategoriStore(Request $request)
    {
        $validated = $request->validate([
            'nama_kategori' => 'required|unique:bmn_kategoris,nama_kategori',
        ], [
            'nama_kategori.required' => 'Nama kategori wajib diisi.',
            'nama_kategori.unique'   => 'Nama kategori sudah terdaftar, gunakan nama lain.',
        ]);

        $validated['uuid'] = Str::uuid();
        $kategori = BmnKategori::create($validated);

        ActivityLogger::catat(
            'Tambah',
            'Kategori',
            'Menambahkan kategori "' . $kategori->nama_kategori . '"'
        );

        return redirect()->back()->with('success', 'Kategori berhasil ditambahkan.');
    }

    public function kategoriEdit($uuid)
    {
        $kategori = BmnKategori::where('uuid', $uuid)->firstOrFail();
        return response()->json($kategori);
    }

    public function kategoriUpdate(Request $request, $uuid)
    {
        $kategori = BmnKategori::where('uuid', $uuid)->firstOrFail();

        $request->validate([
            'nama_kategori' => 'required|unique:bmn_kategoris,nama_kategori,' . $kategori->id,
        ], [
            'nama_kategori.required' => 'Nama kategori wajib diisi.',
            'nama_kategori.unique'   => 'Nama kategori sudah terdaftar, gunakan nama lain.',
        ]);

        $namaLama = $kategori->nama_kategori;
        $namaBaru = $request->nama_kategori;
        $kategori->update(['nama_kategori' => $namaBaru]);
        // Cascade: update semua barang yang tertaut pada kategori ini
        if ($namaLama !== $namaBaru) {
            BmnBarang::where('kategori', $namaLama)->update(['kategori' => $namaBaru]);
        }

        ActivityLogger::catat(
            'Edit',
            'Kategori',
            'Mengubah kategori "' . $namaLama . '" menjadi "' . $kategori->nama_kategori . '"'
        );

        return response()->json(['success' => true]);
    }

    public function kategoriDestroy($uuid)
    {
        $kategori = BmnKategori::where('uuid', $uuid)->firstOrFail();
        $namaKategori = $kategori->nama_kategori;
        $kategori->delete();

        ActivityLogger::catat(
            'Hapus',
            'Kategori',
            'Menghapus kategori "' . $namaKategori . '"'
        );

        return redirect()->back()->with('success', 'Kategori berhasil dihapus.');
    }

    public function kategoriSearch(Request $request)
    {
        $keyword = $request->search;
        $kategori = BmnKategori::where('nama_kategori', 'like', "%{$keyword}%")
            ->paginate(10);
        $title = 'Hasil Pencarian Kategori';
        return view('admin.bmn.kategori.index', compact('kategori', 'title'));
    }

    public function jenisKerusakanIndex()
    {
        $jenis_kerusakan = BmnJenisKerusakan::orderBy('nama_jenis_kerusakan', 'asc')->paginate(10);
        $title = 'Jenis Kerusakan BMN';
        return view('admin.bmn.jenis_kerusakan.index', compact('jenis_kerusakan', 'title'));
    }

    public function jenisKerusakanStore(Request $request)
    {
        $request->validate([
            'nama_jenis_kerusakan' => 'required|unique:bmn_jenis_kerusakans,nama_jenis_kerusakan',
        ], [
            'nama_jenis_kerusakan.required' => 'Nama jenis kerusakan wajib diisi.',
            'nama_jenis_kerusakan.unique'   => 'Nama jenis kerusakan sudah terdaftar, gunakan nama lain.',
        ]);

        $jenisKerusakan = BmnJenisKerusakan::create([
            'nama_jenis_kerusakan' => $request->nama_jenis_kerusakan
        ]);

        ActivityLogger::catat(
            'Tambah',
            'Jenis Kerusakan',
            'Menambahkan jenis kerusakan "' . $jenisKerusakan->nama_jenis_kerusakan . '"'
        );

        return redirect()->back()->with('success', 'Jenis kerusakan berhasil ditambahkan.');
    }

    public function jenisKerusakanEdit($uuid)
    {
        $data = BmnJenisKerusakan::where('uuid', $uuid)->firstOrFail();
        return response()->json($data);
    }

    public function jenisKerusakanUpdate(Request $request, $uuid)
    {
        $data = BmnJenisKerusakan::where('uuid', $uuid)->firstOrFail();
        $request->validate([
            'nama_jenis_kerusakan' => 'required|unique:bmn_jenis_kerusakans,nama_jenis_kerusakan,' . $data->id,
        ], [
            'nama_jenis_kerusakan.required' => 'Nama jenis kerusakan wajib diisi.',
            'nama_jenis_kerusakan.unique'   => 'Nama jenis kerusakan sudah terdaftar, gunakan nama lain.',
        ]);

        $namaLama = $data->nama_jenis_kerusakan;
        $data->update(['nama_jenis_kerusakan' => $request->nama_jenis_kerusakan]);

        ActivityLogger::catat(
            'Edit',
            'Jenis Kerusakan',
            'Mengubah jenis kerusakan "' . $namaLama . '" menjadi "' . $data->nama_jenis_kerusakan . '"'
        );

        return response()->json(['success' => true]);
    }

    public function jenisKerusakanDestroy($uuid)
    {
        DB::transaction(function () use ($uuid) {
            $data = BmnJenisKerusakan::where('uuid', $uuid)->firstOrFail();
            $namaJenisKerusakan = $data->nama_jenis_kerusakan;

            $data->delete();

            ActivityLogger::catat(
                'Hapus',
                'Jenis Kerusakan',
                'Menghapus jenis kerusakan "' . $namaJenisKerusakan . '"'
            );
        });

        return redirect()->back()->with('success', 'Data jenis kerusakan berhasil dihapus.');
    }

    public function jenisKerusakanSearch(Request $request)
    {
        $keyword = $request->search;
        $jenis_kerusakan = BmnJenisKerusakan::where('nama_jenis_kerusakan', 'like', "%{$keyword}%")
            ->paginate(10);
        $title = 'Hasil Pencarian Jenis Kerusakan';
        return view('admin.bmn.jenis_kerusakan.index', compact('jenis_kerusakan', 'title'));
    }

    public function penggunaIndex()
    {
        $pengguna = Pengguna::orderBy('nama', 'asc')->paginate(10);
        $title = 'Daftar Pengguna BMN';
        return view('admin.bmn.pengguna.index', compact('pengguna', 'title'));
    }

    public function penggunaStore(Request $request)
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:255',
            'nip'  => 'required|string|unique:penggunas,nip|max:50',
        ]);

        $validated['uuid'] = Str::uuid();
        $pengguna = Pengguna::create($validated);

        ActivityLogger::catat(
            'Tambah',
            'Pengguna',
            'Menambahkan pengguna "' . $pengguna->nama . '"'
        );

        return redirect()->back()->with('success', 'Pengguna berhasil ditambahkan.');
    }

    public function penggunaEdit($uuid)
    {
        $pengguna = Pengguna::where('uuid', $uuid)->firstOrFail();
        return response()->json($pengguna);
    }

    public function penggunaUpdate(Request $request, $uuid)
    {
        $pengguna = Pengguna::where('uuid', $uuid)->firstOrFail();

        $validated = $request->validate([
            'nama' => 'required|string|max:255',
            'nip'  => 'required|string|max:50|unique:penggunas,nip,' . $pengguna->id,
        ]);

        $namaLama = $pengguna->nama;
        $pengguna->update($validated);

        ActivityLogger::catat(
            'Edit',
            'Pengguna',
            'Mengubah pengguna "' . $namaLama . '" menjadi "' . $pengguna->nama . '"'
        );

        return response()->json(['success' => true]);
    }

    public function penggunaDestroy($uuid)
    {
        $pengguna = Pengguna::where('uuid', $uuid)->firstOrFail();
        $namaPengguna = $pengguna->nama;
        $pengguna->delete();

        ActivityLogger::catat(
            'Hapus',
            'Pengguna',
            'Menghapus pengguna "' . $namaPengguna . '"'
        );

        return redirect()->back()->with('success', 'Data pengguna berhasil dihapus.');
    }

    public function penggunaSearch(Request $request)
    {
        $keyword = $request->search;
        $pengguna = Pengguna::where('nama', 'like', "%{$keyword}%")
            ->orWhere('nip', 'like', "%{$keyword}%")
            ->paginate(10);

        $title = 'Hasil Pencarian Pengguna';
        return view('admin.bmn.pengguna.index', compact('pengguna', 'title'));
    }

    public function unitKerjaIndex()
    {
        $unit_kerja = UnitKerja::orderBy('nama_unit_kerja', 'asc')->paginate(10);
        $title = 'Daftar Unit Kerja BMN';
        return view('admin.bmn.unit_kerja.index', compact('unit_kerja', 'title'));
    }

    public function unitKerjaStore(Request $request)
    {
        $validated = $request->validate([
            'nama_unit_kerja' => 'required|unique:unit_kerjas,nama_unit_kerja|max:255',
        ], [
            'nama_unit_kerja.required' => 'Nama unit kerja wajib diisi.',
            'nama_unit_kerja.unique'   => 'Nama unit kerja sudah terdaftar, gunakan nama lain.',
        ]);

        $validated['uuid'] = Str::uuid();
        $unitKerja = UnitKerja::create($validated);

        ActivityLogger::catat(
            'Tambah',
            'Unit Kerja',
            'Menambahkan unit kerja "' . $unitKerja->nama_unit_kerja . '"'
        );

        return redirect()->back()->with('success', 'Unit Kerja berhasil ditambahkan.');
    }

    public function unitKerjaEdit($uuid)
    {
        $unit_kerja = UnitKerja::where('uuid', $uuid)->firstOrFail();
        return response()->json($unit_kerja);
    }

    public function unitKerjaUpdate(Request $request, $uuid)
    {
        $unit_kerja = UnitKerja::where('uuid', $uuid)->firstOrFail();

        $request->validate([
            'nama_unit_kerja' => 'required|max:255|unique:unit_kerjas,nama_unit_kerja,' . $unit_kerja->id,
        ], [
            'nama_unit_kerja.required' => 'Nama unit kerja wajib diisi.',
            'nama_unit_kerja.unique'   => 'Nama unit kerja sudah terdaftar, gunakan nama lain.',
        ]);

        $namaLama = $unit_kerja->nama_unit_kerja;
        $namaBaru = $request->nama_unit_kerja;
        $unit_kerja->update(['nama_unit_kerja' => $namaBaru]);
        // Cascade: update semua barang yang tertaut pada unit_kerja ini
        if ($namaLama !== $namaBaru) {
            BmnBarang::where('unit_kerja', $namaLama)->update(['unit_kerja' => $namaBaru]);
        }

        ActivityLogger::catat(
            'Edit',
            'Unit Kerja',
            'Mengubah unit kerja "' . $namaLama . '" menjadi "' . $unit_kerja->nama_unit_kerja . '"'
        );

        return response()->json(['success' => true]);
    }

    public function unitKerjaDestroy($uuid)
    {
        $unit_kerja = UnitKerja::where('uuid', $uuid)->firstOrFail();
        $namaUnitKerja = $unit_kerja->nama_unit_kerja;
        $unit_kerja->delete();

        ActivityLogger::catat(
            'Hapus',
            'Unit Kerja',
            'Menghapus unit kerja "' . $namaUnitKerja . '"'
        );

        return redirect()->back()->with('success', 'Unit kerja berhasil dihapus.');
    }

    public function unitKerjaSearch(Request $request)
    {
        $keyword = $request->search;
        $unit_kerja = UnitKerja::where('nama_unit_kerja', 'like', "%{$keyword}%")
            ->paginate(10);

        $title = 'Hasil Pencarian Unit Kerja';
        return view('admin.bmn.unit_kerja.index', compact('unit_kerja', 'title'));
    }

    public function index(Request $request, $ruangan)
    {
        $keyword = $request->input('q') ?? $request->input('search');
        $list_ruangan = BmnRuangan::orderBy('nama_ruangan', 'asc')->get();

        $data = BmnBarang::with([
            'perawatan' => function ($q) {
                $q->orderBy('tanggal_perawatan', 'desc');
            }
        ])
            // Sembunyikan barang di data penghapusan
            ->whereDoesntHave('perawatan', function ($q) {
                $q->where('jenis_perawatan', 'penghapusan');
            })
            ->where('ruangan', 'LIKE', ucfirst($ruangan) . '%')
            ->when($keyword, function ($query) use ($keyword) {
                $query->where(function ($q) use ($keyword) {
                    $q->where('nama_barang', 'like', "%{$keyword}%")
                        ->orWhere('kode_barang', 'like', "%{$keyword}%")
                        ->orWhere('nup', 'like', "%{$keyword}%")
                        ->orWhere('kategori', 'like', "%{$keyword}%");
                });
            })
            ->orderBy('nama_barang')
            ->paginate(20);

        $title = 'Data BMN - ' . ucfirst($ruangan);

        return view('admin.bmn.index', compact('data', 'ruangan', 'title', 'keyword', 'list_ruangan'));
    }

    public function create($ruangan)
    {
        $ruangans = BmnRuangan::orderBy('nama_ruangan', 'asc')->get();
        $kategoris = BmnKategori::orderBy('nama_kategori', 'asc')->get();
        $penggunas = Pengguna::orderBy('nama', 'asc')->get();

        // TAMBAHKAN INI: Ambil data Unit Kerja
        $unit_kerjas = UnitKerja::orderBy('nama_unit_kerja', 'asc')->get();

        $title = ($ruangan == 'general') ? 'Tambah Barang BMN' : 'Tambah Barang - ' . ucfirst($ruangan);

        return view('admin.bmn.create', compact('ruangan', 'title', 'ruangans', 'kategoris', 'penggunas', 'unit_kerjas'));
    }

    public function store(Request $request, $ruangan)
    {
        $rules = [
            'nama_barang'        => 'required',
            'nup'                => ['required','string','max:255',
                Rule::unique('bmn_barangs')->where(function ($query) use ($request) {
                    return $query->where('nama_barang', $request->nama_barang);
                }),],
            'kode_barang'        => 'nullable|string|max:255|unique:bmn_barangs',
            'kategori'           => 'required',
            'tipe_penempatan'    => 'required|in:lokasi,pengguna', // Disesuaikan dengan value di Blade
            'unit_kerja_pilihan' => 'required|exists:unit_kerjas,nama_unit_kerja', // Unit kerja wajib diisi
            'merk'               => 'nullable',
            'nomor_seri'         => 'nullable',
            'jumlah'             => 'required|integer|min:1',
            'persentase_kondisi' => 'required|numeric|min:0|max:100',
            'tanggal_perolehan'  => 'nullable|date',
            'nilai_perolehan'    => 'nullable|numeric|min:0',
            'asal_pengadaan'     => 'nullable',
            'catatan'            => 'nullable',
            'foto'               => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'posisi'             => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
        ];

        $validated = $request->validate($rules, [
            'kode_barang.unique' =>
                'Kode barang sudah terdaftar. Gunakan kode yang berbeda.',
        ]);

        // LOGIKA PENENTUAN LOKASI & UNIT KERJA
        if ($ruangan == 'general') {
            $finalRuangan = ($request->tipe_penempatan == 'lokasi')
                ? $request->ruangan_pilihan
                : $request->user_id;

            // Simpan Unit Kerja secara terpisah
            $validated['unit_kerja'] = $request->unit_kerja_pilihan;
        } else {
            $finalRuangan = ucfirst($ruangan);
            $validated['unit_kerja'] = $request->unit_kerja_pilihan ?? null;
        }

        $validated['ruangan'] = $finalRuangan;
        $validated['kode_barang'] = $validated['kode_barang'] ?? $this->generateUniqueKode();
        $validated['uuid']        = Str::uuid();
        $validated['kondisi']     = $this->tentukanKondisi($validated['persentase_kondisi']);

        // Hapus key yang tidak ada di kolom database sebelum create
        unset($validated['tipe_penempatan'], $validated['ruangan_pilihan'], $validated['user_id'], $validated['unit_kerja_pilihan']);

        $manager = new ImageManager(new Driver());

        if ($request->hasFile('foto')) {
            $file = $request->file('foto');
            $name = time() . "_barang." . $file->getClientOriginalExtension();

            // Hanya resize maksimal 800px tanpa menambah background putih
            $img = $manager->read($file)->scaleDown(800, 800);

            $path = 'bmn/foto/' . $name;
            Storage::disk('public')->put($path, $img->encodeByExtension($file->getClientOriginalExtension(), quality: 80));
            $validated['foto'] = $path;
        }

        if ($request->hasFile('posisi')) {
            $file   = $request->file('posisi');
            $name   = time() . "_posisi." . $file->getClientOriginalExtension();

            // Hanya resize maksimal 800px tanpa menambah background putih
            $img    = $manager->read($file)->scaleDown(800, 800);

            $path = 'bmn/posisi/' . $name;
            Storage::disk('public')->put($path, $img->encodeByExtension($file->getClientOriginalExtension(), quality: 80));
            $validated['posisi'] = $path;
        } elseif ($request->input('use_gambar_ruangan') == '1') {
            // Gunakan gambar ruangan yang sudah tersimpan sebagai foto posisi
            $namaRuanganTarget = $validated['ruangan'] ?? $finalRuangan ?? null;
            if ($namaRuanganTarget) {
                $ruanganData = BmnRuangan::where('nama_ruangan', $namaRuanganTarget)->first();
                if ($ruanganData && $ruanganData->gambar_ruangan && Storage::disk('public')->exists($ruanganData->gambar_ruangan)) {
                    // Copy gambar ruangan ke folder posisi agar independen
                    $ext = pathinfo($ruanganData->gambar_ruangan, PATHINFO_EXTENSION);
                    $copyName = time() . '_posisi_ruangan.' . $ext;
                    $copyPath = 'bmn/posisi/' . $copyName;
                    Storage::disk('public')->copy($ruanganData->gambar_ruangan, $copyPath);
                    $validated['posisi'] = $copyPath;
                }
            }
        }

        // Generate QR Code menggunakan SvgImageBackEnd (cepat, tidak butuh Imagick)
        $qrRenderer = new \BaconQrCode\Renderer\ImageRenderer(
            new \BaconQrCode\Renderer\RendererStyle\RendererStyle(300, 2),
            new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
        );
        $qrWriter  = new \BaconQrCode\Writer($qrRenderer);
        $qrName    = 'qr_' . $validated['uuid'] . '.svg';
        $qrPath    = 'bmn/qrcode/' . $qrName;
        $scanUrl   = route('user.inventaris.scan', $validated['uuid']);
        Storage::disk('public')->makeDirectory('bmn/qrcode');
        Storage::disk('public')->put($qrPath, $qrWriter->writeString($scanUrl));
        $validated['qr_code'] = $qrPath;

        $barang = BmnBarang::create($validated);

        ActivityLogger::catat(
            'Tambah',
            'Barang',
            'Menambahkan barang "' . $barang->nama_barang . '"'
        );

        return redirect()->route('barang.bmn_index')
            ->with('success', 'Barang berhasil ditambahkan ke ' . $finalRuangan);
    }

    public function show($ruangan, $id)
    {
        // Load semua perawatan terkait untuk pengecekan status
        $barang = BmnBarang::with('perawatan')->findOrFail($id);

        $title = 'Detail Barang - ' . ucfirst($ruangan);

        // Cek apakah ada rencana penghapusan
        $isRencanaPenghapusan = $barang->perawatan
            ->where('jenis_perawatan', 'rencana_penghapusan')
            ->isNotEmpty();

        // Cek maintenance (perbaikan biasa)
        $cek_perawatan = $barang->perawatan()
            ->where('status', '!=', 'selesai')
            ->where('jenis_perawatan', '!=', 'rencana_penghapusan')
            ->exists();

        $cek_laporan = \App\Models\LaporanKerusakan::where('barang_id', $id)
            ->whereIn('status', ['disetujui', 'proses'])
            ->exists();

        $sedang_maintenance = $cek_perawatan || $cek_laporan;

        // Ambil data ruangan untuk fallback foto posisi
        $ruanganData = BmnRuangan::where('nama_ruangan', $barang->ruangan)->first();

        return view('admin.bmn.show', compact(
            'barang', 'ruangan', 'title',
            'sedang_maintenance', 'isRencanaPenghapusan',
            'ruanganData'
        ));
    }

    public function edit($ruangan, $id)
    {
        $barang = BmnBarang::findOrFail($id);
        $ruangans = BmnRuangan::orderBy('nama_ruangan', 'asc')->get();
        $kategoris = BmnKategori::orderBy('nama_kategori', 'asc')->get();
        $penggunas = Pengguna::orderBy('nama', 'asc')->get();

        // TAMBAHKAN INI
        $unit_kerjas = UnitKerja::orderBy('nama_unit_kerja', 'asc')->get();

        $title = 'Edit Barang - ' . ucfirst($ruangan);

        return view('admin.bmn.edit', compact('barang', 'ruangan', 'title', 'ruangans', 'kategoris', 'penggunas', 'unit_kerjas'));
    }

    public function update(Request $request, $ruangan, $id)
    {
        $barang = BmnBarang::findOrFail($id);

        $rules = [
            'nama_barang'        => 'required',
            'nup'                => [
                'required', 'string', 'max:255',
                Rule::unique('bmn_barangs')->where(function ($query) use ($request) {
                    return $query->where('nama_barang', $request->nama_barang);
                })->ignore($barang->id),
            ],
            'kode_barang'        => 'required|string|max:255|unique:bmn_barangs,kode_barang,' . $barang->id,
            'kategori'           => 'required',
            'jumlah'             => 'required|integer|min:1',
            'persentase_kondisi' => 'required|numeric|min:0|max:100',
            'tanggal_perolehan'  => 'nullable|date',
            'nilai_perolehan'    => 'nullable|numeric|min:0',
            'tipe_penempatan'    => 'required|in:lokasi,pengguna',
            'unit_kerja_pilihan' => 'required|exists:unit_kerjas,nama_unit_kerja',
            'foto'               => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'posisi'             => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'merk'               => 'nullable|string',
            'nomor_seri'         => 'nullable|string',
            'asal_pengadaan'     => 'nullable|string',
            'catatan'            => 'nullable|string',
        ];

        if ($request->tipe_penempatan == 'lokasi') {
            $rules['ruangan_pilihan'] = 'required|exists:bmn_ruangans,nama_ruangan';
        } else {
            $rules['user_id'] = 'required';
        }

        $validated = $request->validate($rules, [
            'kode_barang.unique' =>
                'Kode barang sudah terdaftar. Gunakan kode yang berbeda.',
        ]);

        // Update Lokasi & Unit Kerja
        $validated['ruangan'] = ($request->tipe_penempatan == 'lokasi')
            ? $request->ruangan_pilihan
            : $request->user_id;
        $validated['unit_kerja'] = $request->unit_kerja_pilihan;

        $validated['kondisi'] = $this->tentukanKondisi($validated['persentase_kondisi']);

        $manager = new ImageManager(new Driver());

        if ($request->hasFile('foto')) {
            if ($barang->foto) Storage::disk('public')->delete($barang->foto);
            $file = $request->file('foto');
            $name = time() . "_barang." . $file->getClientOriginalExtension();

            $img = $manager->read($file)->scaleDown(800, 800);

            $path = 'bmn/foto/' . $name;
            Storage::disk('public')->put($path, $img->encodeByExtension($file->getClientOriginalExtension(), quality: 80));
            $validated['foto'] = $path;
        }

        if ($request->hasFile('posisi')) {
            if ($barang->posisi) Storage::disk('public')->delete($barang->posisi);
            $file = $request->file('posisi');
            $name = time() . "_posisi." . $file->getClientOriginalExtension();

            $img = $manager->read($file)->scaleDown(800, 800);

            $path = 'bmn/posisi/' . $name;
            Storage::disk('public')->put($path, $img->encodeByExtension($file->getClientOriginalExtension(), quality: 80));
            $validated['posisi'] = $path;
        } elseif ($request->input('use_gambar_ruangan') == '1') {
            // Gunakan gambar ruangan yang sudah tersimpan sebagai foto posisi
            $namaRuanganTarget = $validated['ruangan'] ?? null;
            if ($namaRuanganTarget) {
                $ruanganData = BmnRuangan::where('nama_ruangan', $namaRuanganTarget)->first();
                if ($ruanganData && $ruanganData->gambar_ruangan && Storage::disk('public')->exists($ruanganData->gambar_ruangan)) {
                    if ($barang->posisi) Storage::disk('public')->delete($barang->posisi);
                    $ext = pathinfo($ruanganData->gambar_ruangan, PATHINFO_EXTENSION);
                    $copyName = time() . '_posisi_ruangan.' . $ext;
                    $copyPath = 'bmn/posisi/' . $copyName;
                    Storage::disk('public')->copy($ruanganData->gambar_ruangan, $copyPath);
                    $validated['posisi'] = $copyPath;
                }
            }
        }

        // QR code di-generate berdasarkan uuid (stabil, tidak berubah saat kode_barang diubah)
        // Regenerate hanya jika QR belum ada
        if (!$barang->qr_code || !Storage::disk('public')->exists($barang->qr_code)) {
            if ($barang->qr_code) Storage::disk('public')->delete($barang->qr_code);
            $qrRenderer = new \BaconQrCode\Renderer\ImageRenderer(
                new \BaconQrCode\Renderer\RendererStyle\RendererStyle(300, 2),
                new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
            );
            $qrWriter  = new \BaconQrCode\Writer($qrRenderer);
            $qrName    = 'qr_' . $barang->uuid . '.svg';
            $qrPath    = 'bmn/qrcode/' . $qrName;
            $scanUrl   = route('user.inventaris.scan', $barang->uuid);
            Storage::disk('public')->makeDirectory('bmn/qrcode');
            Storage::disk('public')->put($qrPath, $qrWriter->writeString($scanUrl));
            $validated['qr_code'] = $qrPath;
        }

        unset($validated['ruangan_pilihan'], $validated['user_id'], $validated['tipe_penempatan'], $validated['unit_kerja_pilihan']);

        $namaLama = $barang->nama_barang;
        $barang->update($validated);

        ActivityLogger::catat(
            'Edit',
            'Barang',
            'Mengubah barang "' . $namaLama . '" menjadi "' . $barang->nama_barang . '"'
        );

        return redirect()->route('barang.bmn_index')
            ->with('success', 'Data barang BMN berhasil diperbarui.');
    }

    public function destroy($ruangan, $id)
    {
        $barang = BmnBarang::findOrFail($id);
        $namaBarang = $barang->nama_barang;

        if ($barang->foto && Storage::disk('public')->exists($barang->foto)) {
            Storage::disk('public')->delete($barang->foto);
        }
        if ($barang->posisi && Storage::disk('public')->exists($barang->posisi)) {
            Storage::disk('public')->delete($barang->posisi);
        }
        if ($barang->qr_code && Storage::disk('public')->exists($barang->qr_code)) {
            Storage::disk('public')->delete($barang->qr_code);
        }

        $barang->delete();

        ActivityLogger::catat(
            'Hapus',
            'Barang',
            'Menghapus barang "' . $namaBarang . '"'
        );

        return redirect()->route('barang.bmn_index', $ruangan)
            ->with('success', 'Barang berhasil dihapus.');
    }

    public function print($ruangan)
    {
        $data = BmnBarang::where('ruangan', 'like', ucfirst($ruangan) . '%')
            // Sembunyikan barang di data penghapusan
            ->whereDoesntHave('perawatan', function ($q) {
                $q->where('jenis_perawatan', 'penghapusan');
            })
            ->orderBy('nama_barang')
            ->get();

        $title = 'Cetak Data BMN - ' . ucfirst($ruangan);
        return view('admin.bmn.print', compact('data', 'ruangan', 'title'));
    }

    public function search(Request $request, $ruangan)
    {
        $keyword = $request->input('search');

        $data = BmnBarang::where('ruangan', ucfirst($ruangan))
            // Sembunyikan barang di data penghapusan
            ->whereDoesntHave('perawatan', function ($q) {
                $q->where('jenis_perawatan', 'penghapusan');
            })
            ->when($keyword, function ($query) use ($keyword) {
                $query->where(function ($q) use ($keyword) {
                    $q->where('nama_barang', 'like', "%{$keyword}%")
                        ->orWhere('kode_barang', 'like', "%{$keyword}%")
                        ->orWhere('kategori', 'like', "%{$keyword}%");
                });
            })
            ->orderBy('nama_barang', 'asc')
            ->paginate(10)
            ->appends($request->all());

        $title = 'Hasil Pencarian BMN - ' . ucfirst($ruangan);

        return view('admin.bmn.index', compact('data', 'ruangan', 'title', 'keyword'));
    }

    public function showFilterForm($ruangan)
    {
        $kategoriList = BmnBarang::select('kategori')->distinct()->pluck('kategori');
        $asalList = BmnBarang::select('asal_pengadaan')->distinct()->pluck('asal_pengadaan');
        $posisiList = BmnBarang::select('posisi')->distinct()->pluck('posisi');
        $tahunList = BmnBarang::select('tahun_pengadaan')->distinct()->orderBy('tahun_pengadaan', 'desc')->pluck('tahun_pengadaan');

        return view('admin.bmn.filter_form', compact('ruangan', 'kategoriList', 'asalList', 'posisiList', 'tahunList'));
    }

    public function printFiltered(Request $request, $ruangan)
    {
        $query = BmnBarang::where('ruangan', ucfirst($ruangan))
            // Sembunyikan barang di data penghapusan
            ->whereDoesntHave('perawatan', function ($q) {
                $q->where('jenis_perawatan', 'penghapusan');
            });

        if ($request->filled('tahun_pengadaan')) $query->where('tahun_pengadaan', $request->tahun_pengadaan);
        if ($request->filled('kondisi')) $query->where('kondisi', $request->kondisi);
        if ($request->filled('kategori')) $query->where('kategori', $request->kategori);
        if ($request->filled('asal_pengadaan')) $query->where('asal_pengadaan', $request->asal_pengadaan);

        $data = $query->orderBy('nama_barang', 'asc')->get();
        $title = 'Laporan BMN (Filtered) - ' . ucfirst($ruangan);

        $pdf = Pdf::loadView('admin.bmn.print_filtered', compact('data', 'ruangan', 'title'))
            ->setPaper('a4', 'landscape')
            ->setOption(['isPhpEnabled' => true]);

        return $pdf->stream('Laporan_BMN_Filtered_' . ucfirst($ruangan) . '.pdf');
    }

    /** 🔥 Download QR ALL Barang */
    public function downloadQRAll()
    {
        $url = route('user.inventaris.index');

        // Buat QR PNG
        $qr = QrCode::format('png')
            ->size(400)
            ->errorCorrection('H')
            ->generate($url);

        $filename = 'QR-ALL-INVENTARIS.png';

        return response($qr)
            ->header('Content-Type', 'image/png')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"');
    }

    /**
     * Regenerate QR Code secara batch (AJAX).
     * Menggunakan SvgImageBackEnd (tidak butuh Imagick, jauh lebih cepat).
     * Menerima: offset, limit (default 50)
     * Return JSON: { processed, total, done }
     */
    public function regenerateQrCodes(Request $request)
    {
        set_time_limit(120);

        $offset = max(0, (int) $request->input('offset', 0));
        $limit  = max(1, min(100, (int) $request->input('limit', 50)));

        $total  = BmnBarang::count();

        $barangList = BmnBarang::orderBy('id')
            ->skip($offset)
            ->take($limit)
            ->get();

        Storage::disk('public')->makeDirectory('bmn/qrcode');

        // Gunakan BaconQrCode langsung dengan SvgImageBackEnd (tidak butuh Imagick)
        $renderer = new \BaconQrCode\Renderer\ImageRenderer(
            new \BaconQrCode\Renderer\RendererStyle\RendererStyle(300, 2),
            new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
        );
        $writer = new \BaconQrCode\Writer($renderer);

        foreach ($barangList as $barang) {
            // Hapus QR lama jika ada
            if ($barang->qr_code && Storage::disk('public')->exists($barang->qr_code)) {
                Storage::disk('public')->delete($barang->qr_code);
            }

            // Generate QR baru berdasarkan uuid — simpan sebagai SVG
            $qrName  = 'qr_' . $barang->uuid . '.svg';
            $qrPath  = 'bmn/qrcode/' . $qrName;
            $scanUrl = route('user.inventaris.scan', $barang->uuid);

            $svgData = $writer->writeString($scanUrl);
            Storage::disk('public')->put($qrPath, $svgData);

            $barang->update(['qr_code' => $qrPath]);
        }

        $processed = $offset + $barangList->count();

        return response()->json([
            'processed' => $processed,
            'total'     => $total,
            'done'      => $processed >= $total,
        ]);
    }
}
