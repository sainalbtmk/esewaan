<?php

use App\Models\ContractDocument;
use App\Models\Premise;
use App\Models\RentalContract;
use App\Models\User;
use App\Support\ApplicationCategories;
use App\Support\BuildingTypes;
use App\Support\PremiseStatuses;
use App\Support\PremiseWorkbookImporter;
use App\Support\RentalStatusReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class);

it('imports premise workbook rows and updates them when the file is imported again', function () {
    $admin = User::factory()->create([
        'role' => 'admin_negeri',
        'negeri' => 'Johor',
    ]);

    $catalog = require database_path('data/aadk_daerah.php');
    $path = writePremisWorkbook();

    $result = app(PremiseWorkbookImporter::class)->import($path, 'ALL (76)', $catalog);

    expect($result['created'])->toBe(7)
        ->and($result['updated'])->toBe(0)
        ->and(Premise::query()->count())->toBe(7)
        ->and(RentalContract::query()->count())->toBe(7);

    $batuPahat = Premise::query()->where('nama_ptj', 'AADK DAERAH BATU PAHAT')->first();

    expect($batuPahat)->not->toBeNull()
        ->and($batuPahat->negeri)->toBe('Johor')
        ->and($batuPahat->daerah)->toBe('Batu Pahat')
        ->and($batuPahat->jenis_bangunan)->toBe(BuildingTypes::RUMAH_KEDAI)
        ->and($batuPahat->nama_pemilik)->toBe('Ali Bin Abu')
        ->and($batuPahat->alamat_pemilik)->toBe("No. 1, Jalan Contoh\n83000 Batu Pahat")
        ->and($batuPahat->kadar_sewa)->toBe('2000.00')
        ->and($batuPahat->status_premis)->toBe(PremiseStatuses::RENTED)
        ->and($batuPahat->tarikh_mula->toDateString())->toBe('2026-03-01')
        ->and($batuPahat->tarikh_akhir->toDateString())->toBe('2028-02-29');

    $contract = $batuPahat->rentalContracts()->first();

    expect($contract->no_fail_rujukan)->toBe('PREMIS/2026/001')
        ->and($contract->workflow_tahap)->toBe(RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_NEGERI)
        ->and($contract->kategori_permohonan)->toBe(ApplicationCategories::LANJUTAN)
        ->and($contract->keluasan_mp)->toBe('297.06')
        ->and($contract->kadar_sewa_bulanan)->toBe('2000.00')
        ->and($contract->status_aktif)->toBe('aktif')
        ->and($contract->admin_negeri_user_id)->toBe($admin->id)
        ->and($contract->isHqApproved())->toBeTrue();

    $larut = Premise::query()->where('nama_ptj', 'AADK DAERAH LARUT, MATANG DAN SELAMA')->first();

    expect($larut->negeri)->toBe('Perak')
        ->and($larut->daerah)->toBe('Larut Matang & Selama')
        ->and($larut->jenis_bangunan)->toBe(BuildingTypes::KOMPLEKS_KERAJAAN);

    $kuiri = RentalContract::query()->where('no_fail_rujukan', 'PREMIS/2026/003')->first();

    expect($kuiri->workflow_tahap)->toBe(RentalContract::WORKFLOW_PINDAAN_BERDASARKAN_PUU)
        ->and(RentalStatusReport::placement($kuiri)['rumusan'])->toBe('Kuiri PUU')
        ->and($kuiri->applicationStatusLabel())->toBe('Kuiri PUU')
        ->and($kuiri->workflowLabel())->toBe('Kuiri PUU')
        ->and($kuiri->documents()->count())->toBe(1);

    $bph = RentalContract::query()->where('no_fail_rujukan', 'PREMIS/2026/004')->first();

    expect(RentalStatusReport::placement($bph)['rumusan'])->toBe('Pertimbangan BPH');

    $labuan = Premise::query()->where('nama_ptj', 'AADK WILAYAH PERSEKUTUAN LABUAN (BANGUNAN BAHARU)')->first();

    expect($labuan->negeri)->toBe('W.P. Labuan')
        ->and($labuan->daerah)->toBe('W.P. Labuan');

    $negeriOffice = Premise::query()->where('nama_ptj', 'AADK NEGERI KELANTAN')->first();

    expect($negeriOffice->daerah)->toBe('Ibu Pejabat Negeri')
        ->and($negeriOffice->status_premis)->toBe(PremiseStatuses::TIDAK_AKTIF);

    $pontian = Premise::query()->where('nama_ptj', 'AADK DAERAH PONTIAN')->first();

    expect($pontian->negeri)->toBe('Johor')
        ->and($pontian->daerah)->toBe('Pontian');

    $again = app(PremiseWorkbookImporter::class)->import($path, 'ALL (76)', $catalog);

    expect($again['created'])->toBe(0)
        ->and($again['updated'])->toBe(7)
        ->and(Premise::query()->count())->toBe(7)
        ->and(ContractDocument::query()->count())->toBe(1);

    unlink($path);
});

it('rejects a workbook that is not a premise register', function () {
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->setTitle('Kosong');
    $spreadsheet->getActiveSheet()->setCellValue('A1', 'Tiada data');
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'premis-import-kosong.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    expect(fn () => app(PremiseWorkbookImporter::class)->import($path, 'Kosong', []))
        ->toThrow(RuntimeException::class);

    unlink($path);
});

function writePremisWorkbook(): string
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('ALL (76)');
    $sheet->setCellValue('A1', 'PANGKALAN DATA PREMIS SEWAAN AADK 2026');

    foreach ([
        'A' => 'No',
        'B' => 'NEGERI',
        'C' => 'NAMA PREMIS',
        'D' => 'ALAMAT',
        'E' => 'JENIS BANGUNAN',
        'F' => 'MULA',
        'G' => 'TAMAT',
        'K' => 'KELUASAN (mp)',
        'L' => 'KADAR SEWA',
        'M' => 'PEMILIK',
        'N' => 'KATEGORI',
        'O' => 'RUMUSAN STATUS TERKINI',
        'P' => 'TINDAKAN',
    ] as $column => $label) {
        $sheet->setCellValue($column.'2', $label);
    }

    $rows = [
        [1, 'JOHOR', 'AADK DAERAH BATU PAHAT', "Lot 1\nJohor", 'Rumah Kedai', '2026-03-01', '2028-02-29', 297.06, 2000, "Ali Bin Abu\nNo. 1, Jalan Contoh\n83000 Batu Pahat", 'PELANJUTAN', 'SELESAI', 'SELESAI'],
        [2, 'PERAK', 'AADK DAERAH LARUT, MATANG DAN SELAMA', 'Taiping', 'Bangunan Pejabat', '2024-01-01', '2026-12-31', 100, 500, 'Siti Aminah', 'PINDAH', 'Tandatangan Pemilik Premis', 'PTJ'],
        [3, 'KEDAH', 'AADK DAERAH BALING', 'Baling', 'Rumah Kedai', '2023-01-01', '2025-12-31', 80, 900, 'Pemilik Baling', 'PELANJUTAN', 'Kuiri PUU', 'PTJ'],
        [4, 'PAHANG', 'AADK DAERAH MARAN', 'Maran', 'Rumah Kediaman', '2025-01-01', '2027-12-31', 50, 4500, 'Badrul', 'PELANJUTAN', 'Pertimbangan BPH', 'BPH'],
        [5, 'WP KUALA LUMPUR', 'AADK WILAYAH PERSEKUTUAN LABUAN (BANGUNAN BAHARU)', 'Labuan', '', '2022-01-01', '2024-12-31', null, 1000, 'Jabatan Contoh', 'BAHARU', 'SELESAI', 'SELESAI'],
        [6, 'KELANTAN', 'AADK NEGERI KELANTAN', 'Kota Bharu', 'Komersial', '2020-01-01', '2022-12-31', 10, 100, '', 'PELANJUTAN', 'SELESAI', 'SELESAI'],
        [7, 'TERENGGANU', 'AADK DAERAH PONTIAN', "No. 13, Jalan Delima 4\n82000 Pontian\nJohor", 'Rumah Kedai', '2024-01-01', '2026-06-01', 10, 100, 'Pemilik Pontian', 'PELANJUTAN', 'SELESAI', 'PTJ'],
    ];

    foreach ($rows as $index => $row) {
        $line = $index + 3;
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'K', 'L', 'M', 'N', 'O', 'P'] as $columnIndex => $column) {
            $sheet->setCellValue($column.$line, $row[$columnIndex]);
        }
    }

    $sheet->setCellValue('F3', \PhpOffice\PhpSpreadsheet\Shared\Date::stringToExcel('2026-03-01'));

    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'premis-import-ujian.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}
