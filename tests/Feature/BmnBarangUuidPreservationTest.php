<?php

namespace Tests\Feature;

use App\Models\BmnBarang;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class BmnBarangUuidPreservationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_uuid_eksplisit_dipertahankan_saat_create_bmn_barang(): void
    {
        $explicitUuid = Str::uuid()->toString();

        $barang = BmnBarang::create([
            'uuid' => $explicitUuid,
            'kode_barang' => 'BRG-TEST-UUID-001',
            'nup' => '1',
            'kategori' => 'Elektronik',
            'nama_barang' => 'Kamera Uji UUID',
            'merk' => 'Sony',
            'nomor_seri' => 'SN-UUID-001',
            'jumlah' => 1,
            'persentase_kondisi' => 100,
            'kondisi' => 'Baik',
            'ruangan' => 'Studio',
            'qr_code' => 'bmn/qrcode/qr_' . $explicitUuid . '.svg',
        ]);

        $barang->refresh();

        $this->assertSame($explicitUuid, $barang->uuid);
        $this->assertSame('bmn/qrcode/qr_' . $explicitUuid . '.svg', $barang->qr_code);
    }

    public function test_uuid_otomatis_tetap_dibuat_jika_kosong(): void
    {
        $barang = BmnBarang::create([
            'kode_barang' => 'BRG-TEST-UUID-002',
            'nup' => '2',
            'kategori' => 'Elektronik',
            'nama_barang' => 'Tripod Uji UUID',
            'merk' => 'Manfrotto',
            'nomor_seri' => 'SN-UUID-002',
            'jumlah' => 1,
            'persentase_kondisi' => 100,
            'kondisi' => 'Baik',
            'ruangan' => 'Studio',
        ]);

        $barang->refresh();

        $this->assertNotEmpty($barang->uuid);
        $this->assertTrue(Str::isUuid($barang->uuid));
    }
}
