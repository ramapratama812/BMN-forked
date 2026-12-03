<?php

namespace Tests\Feature;

use App\Models\BmnBarang;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventarisLegacyQrScanTest extends TestCase
{
    use DatabaseTransactions;

    private function createBmnBarang(array $overrides = []): BmnBarang
    {
        return BmnBarang::create(array_merge([
            'kode_barang' => 'BRG-TEST-INV-' . strtoupper(Str::random(6)),
            'nup' => (string) random_int(1000, 9999),
            'kategori' => 'Elektronik',
            'nama_barang' => 'Barang Uji Inventaris',
            'merk' => 'Sony',
            'nomor_seri' => 'SN-' . strtoupper(Str::random(6)),
            'jumlah' => 1,
            'persentase_kondisi' => 100,
            'kondisi' => 'Baik',
            'ruangan' => 'Studio',
        ], $overrides));
    }

    public function test_qr_uuid_database_normal_tetap_dikenali(): void
    {
        $barang = $this->createBmnBarang();

        $response = $this->get('/user/scan-barang/' . $barang->uuid);

        $response->assertRedirect(route('user.inventaris.detail', [
            'id' => $barang->id,
            'from' => null,
        ]));
    }

    public function test_qr_uuid_lama_dari_exact_filename_dikenali_untuk_inventaris_dan_teknisi(): void
    {
        $legacyQrUuid = Str::uuid()->toString();
        $barang = $this->createBmnBarang([
            'qr_code' => 'bmn/qrcode/qr_' . $legacyQrUuid . '.svg',
        ]);

        // Pastikan UUID DB memang berbeda dari UUID filename QR
        $this->assertNotSame($legacyQrUuid, $barang->uuid);

        // Scan dari halaman Inventaris
        $respInventaris = $this->get('/user/scan-barang/' . $legacyQrUuid);
        $respInventaris->assertRedirect(route('user.inventaris.detail', [
            'id' => $barang->id,
            'from' => null,
        ]));

        // Scan dari halaman Teknisi (?from=teknisi)
        $respTeknisi = $this->get('/user/scan-barang/' . $legacyQrUuid . '?from=teknisi');
        $respTeknisi->assertRedirect(route('user.inventaris.detail', [
            'id' => $barang->id,
            'from' => 'teknisi',
        ]));
    }

    public function test_uuid_tidak_dikenal_ditolak_dan_tidak_salah_mengarah_ke_barang_lain(): void
    {
        $legacyQrUuid = Str::uuid()->toString();
        $this->createBmnBarang([
            'qr_code' => 'bmn/qrcode/qr_' . $legacyQrUuid . '.svg',
        ]);

        $unknownUuid = Str::uuid()->toString();

        $response = $this->get('/user/scan-barang/' . $unknownUuid);

        $response->assertRedirect(route('user.inventaris.show_all'))
            ->assertSessionHas('warning');
    }
}
