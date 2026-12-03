<?php

namespace App\Http\Controllers\User;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\BmnBarang;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Str;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Imagick;
use ImagickException;
use App\Models\PerawatanInventaris;

class InventarisUserController extends Controller
{
    public function index()
    {
        $title = "Inventaris Barang";
        // Filter agar barang yang sudah di 'penghapusan' tidak tampil
        $barang = BmnBarang::with('perawatan')
            ->whereDoesntHave('perawatan', function ($q) {
                $q->where('jenis_perawatan', 'penghapusan');
            })
            ->latest()
            ->paginate(10);

        return view('user.inventaris', compact('title', 'barang'));
    }

    public function showAll()
    {
        $title = "Semua Inventaris (Scan ALL)";

        $barang = BmnBarang::with('perawatan')
            ->whereDoesntHave('perawatan', function ($q) {
                $q->where('jenis_perawatan', 'penghapusan');
            })
            ->latest()
            ->paginate(12);

        $ruangan = request('ruangan') ?? 'default';

        return view(
            'user.inventaris.show_all',
            compact('title', 'barang', 'ruangan')
        );
    }

    public function scan(Request $request, $kode) // <-- Tambahkan Request $request
    {
        $kode = trim($kode);
        $from = $request->query('from'); // <-- Tangkap parameter asal

        if (strtoupper($kode) === 'ALL') {
            return redirect()
                ->route('user.inventaris.show_all')
                ->with('success', 'Menampilkan semua barang.');
        }

        // Cari berdasarkan uuid (QR code berisi uuid)
        // Pastikan QR yang di scan bukan barang yang sudah di 'penghapusan'
        $barang = BmnBarang::whereDoesntHave('perawatan', function ($q) {
                $q->where('jenis_perawatan', 'penghapusan');
            })->where('uuid', $kode)->first();

        // Fallback untuk QR BMN lama yang UUID pada nama file qr_code berbeda dari kolom uuid
        if (!$barang && Str::isUuid($kode)) {
            $exactQrPath = 'bmn/qrcode/qr_' . $kode . '.svg';
            $exactQrFile = 'qr_' . $kode . '.svg';

            $barang = BmnBarang::whereDoesntHave('perawatan', function ($q) {
                $q->where('jenis_perawatan', 'penghapusan');
            })->where(function ($q) use ($exactQrPath, $exactQrFile) {
                $q->where('qr_code', $exactQrPath)
                  ->orWhere('qr_code', $exactQrFile);
            })->first();
        }

        if ($barang) {
            // <-- Teruskan parameter 'from' ke halaman detail
            return redirect()->route('user.inventaris.detail', [
                'id' => $barang->id,
                'from' => $from,
            ]);
        }

        return redirect()->route('user.inventaris.show_all')
            ->with('warning', 'QR tidak dikenali atau barang sudah dihapus. Menampilkan semua barang.');
    }

    public function detail($id)
    {
        // Pastikan load perawatan dan pastikan bukan barang terhapus
        $barang = BmnBarang::with('perawatan')
            ->whereDoesntHave('perawatan', function ($q) {
                $q->where('jenis_perawatan', 'penghapusan');
            })
            ->findOrFail($id);

        $title = "Detail Barang";

        return view(
            'user.inventaris.detail',
            compact('title', 'barang')
        );
    }

    /**
     * Download QR Inventaris.
     */
    public function downloadAllQR()
    {
        $url = route('user.inventaris.scan', 'ALL');

        // Generate QR dalam memori
        $qrData = QrCode::format('png')
            ->size(600)
            ->margin(1)
            ->generate($url);

        try {
            $qr = new Imagick();
            $qr->readImageBlob($qrData);

            $logoPath = public_path('img/assets/esimprod_logo_bg.png');

            if (file_exists($logoPath)) {
                $logo = new Imagick($logoPath);

                // Resize tetap proporsional
                $logoSize = intval($qr->getImageWidth() * 0.20);

                $logo->resizeImage(
                    $logoSize,
                    $logoSize,
                    Imagick::FILTER_LANCZOS,
                    1
                );

                // Posisi tengah
                $x = intval(($qr->getImageWidth() - $logoSize) / 2);
                $y = intval(($qr->getImageHeight() - $logoSize) / 2);

                $qr->compositeImage(
                    $logo,
                    Imagick::COMPOSITE_OVER,
                    $x,
                    $y
                );

                $logo->clear();
                $logo->destroy();
            }

            $qrOutput = $qr->getImageBlob();

            $qr->clear();
            $qr->destroy();

            return Response::streamDownload(
                function () use ($qrOutput) {
                    echo $qrOutput;
                },
                'QR-Inventaris.png',
                [
                    'Content-Type' => 'image/png',
                ]
            );

        } catch (ImagickException $e) {
            return back()->with(
                'error',
                'Gagal membuat QR. Error: ' . $e->getMessage()
            );
        }
    }

    /**
     * Form laporan kerusakan.
     */
    public function laporKerusakanForm($id)
    {
        $barang = BmnBarang::findOrFail($id);
        // Pastikan path view sesuai dengan letak file .blade.php Anda
        // Jika file ada di resources/views/user/inventaris/lapor_kerusakan.blade.php
        return view('user.inventaris.lapor_kerusakan', compact('barang'));
    }

    /**
     * Menyimpan laporan kerusakan inventaris.
     */
    public function laporKerusakanSubmit(Request $request)
    {
        $request->validate([
            'barang_id' => 'required|exists:bmn_barangs,id',
            'jenis_kerusakan' => 'required|string',
            'deskripsi' => 'required|string',
            'foto' => 'required|image|mimes:jpg,jpeg,png|max:2048',
        ]);

        $path = $request->file('foto')->store(
            'laporan/foto',
            'public'
        );

        PerawatanInventaris::create([
            'barang_id' => $request->barang_id,
            'tanggal_perawatan' => now(),
            'deskripsi' => $request->jenis_kerusakan
                . ' - '
                . $request->deskripsi,
            'foto' => $path,
            'status' => 'pending',
            'jenis' => 'laporan_kerusakan',
        ]);

        return redirect()
            ->route('user.inventaris.detail', $request->barang_id)
            ->with(
                'success',
                'Laporan kerusakan berhasil dikirim.'
            );
    }

    public function scanRak($uuid)
    {
        // Cari ruangan berdasarkan uuid
        $ruangan = \App\Models\BmnRuangan::where('uuid', $uuid)->first();

        if (!$ruangan) {
            return view('user.inventaris.hasil_scan_rak', [
                'barang'    => collect(),
                'nama_rak'  => 'Tidak Dikenal',
            ]);
        }

        $nama_rak = $ruangan->nama_ruangan;

        // Cari barang di ruangan ini, kecualikan yang sudah di 'penghapusan'
        $barang = \App\Models\BmnBarang::with('perawatan')
            ->whereDoesntHave('perawatan', function ($q) {
                $q->where('jenis_perawatan', 'penghapusan');
            })
            ->where('ruangan', $nama_rak)
            ->get();

        return view('user.inventaris.hasil_scan_rak', [
            'barang' => $barang,
            'nama_rak' => $nama_rak,
        ]);
    }
}
