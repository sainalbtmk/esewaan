<?php

use App\Models\ActivityLog;
use App\Models\Premise;
use App\Models\RentalContract;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class);

test('only admin@esewa.test can open premise import under the audit log', function () {
    $operator = User::factory()->create([
        'role' => 'admin_hq',
        'email' => 'admin@esewa.test',
        'name' => 'Ibu Pejabat',
    ]);
    $sameOperator = User::factory()->create([
        'role' => 'admin_hq',
        'email' => 'Admin@Esewa.Test',
        'name' => 'Ibu Pejabat Huruf Besar',
    ]);
    $otherHq = User::factory()->create([
        'role' => 'admin_hq',
        'email' => 'hq-lain@esewa.test',
    ]);
    $negeri = User::factory()->create([
        'role' => 'admin_negeri',
        'negeri' => 'Johor',
    ]);

    $this->actingAs($operator)
        ->get(route('users.index'))
        ->assertSuccessful()
        ->assertSee('Log Audit')
        ->assertSee('Import Data Premis')
        ->assertSee(route('users.audit-log.import'));

    $this->actingAs($operator)
        ->get(route('users.audit-log'))
        ->assertSuccessful()
        ->assertSee('Import Data Premis')
        ->assertSee(route('users.audit-log.import'));

    $this->actingAs($operator)
        ->get(route('users.audit-log.import'))
        ->assertSuccessful()
        ->assertSee('Import pangkalan data premis')
        ->assertSee('ALL (76)')
        ->assertSee('admin@esewa.test');

    $this->actingAs($sameOperator)
        ->get(route('users.audit-log.import'))
        ->assertSuccessful();

    $this->actingAs($otherHq)
        ->get(route('users.index'))
        ->assertSuccessful()
        ->assertSee('Log Audit')
        ->assertDontSee(route('users.audit-log.import'));

    $this->actingAs($otherHq)
        ->get(route('users.audit-log'))
        ->assertSuccessful()
        ->assertDontSee(route('users.audit-log.import'));

    $this->actingAs($otherHq)
        ->get(route('users.audit-log.import'))
        ->assertForbidden();

    $this->actingAs($otherHq)
        ->post(route('users.audit-log.import.store'))
        ->assertForbidden();

    $this->actingAs($negeri)
        ->get(route('users.audit-log.import'))
        ->assertForbidden();
});

test('guests are redirected to login from premise import', function () {
    $this->get(route('users.audit-log.import'))
        ->assertRedirect(route('login'));
});

test('admin@esewa.test can import a premise workbook and the import is audited', function () {
    $operator = User::factory()->create([
        'role' => 'admin_hq',
        'email' => 'admin@esewa.test',
        'name' => 'Ibu Pejabat',
    ]);
    $path = premiseImportWorkbook();
    $upload = new UploadedFile(
        $path,
        'premis.xlsx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        null,
        true,
    );

    $this->actingAs($operator)
        ->post(route('users.audit-log.import.store'), ['fail' => $upload])
        ->assertRedirect(route('users.audit-log.import'))
        ->assertSessionHas('success');

    $premise = Premise::query()->where('nama_ptj', 'AADK DAERAH BATU PAHAT')->first();
    $contract = RentalContract::query()->where('no_fail_rujukan', 'PREMIS/2026/001')->first();

    expect($premise)->not->toBeNull()
        ->and($premise->negeri)->toBe('Johor')
        ->and($contract)->not->toBeNull()
        ->and($contract->submitted_by_user_id)->toBe($operator->id)
        ->and(ActivityLog::query()->where('action', 'premise_workbook_imported')->where('performed_by_user_id', $operator->id)->exists())->toBeTrue();

    $this->actingAs($operator)
        ->get(route('users.audit-log'))
        ->assertSuccessful()
        ->assertSee('Import pangkalan data premis')
        ->assertSee('premis.xlsx');

    unlink($path);
});

test('the premise import rejects a file that is not excel', function () {
    $operator = User::factory()->create([
        'role' => 'admin_hq',
        'email' => 'admin@esewa.test',
    ]);

    $this->actingAs($operator)
        ->post(route('users.audit-log.import.store'), [
            'fail' => UploadedFile::fake()->create('nota.pdf', 20, 'application/pdf'),
        ])
        ->assertSessionHasErrors('fail');
});

function premiseImportWorkbook(): string
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('ALL (76)');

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

    $row = [1, 'JOHOR', 'AADK DAERAH BATU PAHAT', 'Lot 1, Johor', 'Rumah Kedai', '2026-03-01', '2028-02-29', 297.06, 2000, 'Ali Bin Abu', 'PELANJUTAN', 'SELESAI', 'SELESAI'];

    foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'K', 'L', 'M', 'N', 'O', 'P'] as $index => $column) {
        $sheet->setCellValue($column.'3', $row[$index]);
    }

    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'premis-import-halaman.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}
