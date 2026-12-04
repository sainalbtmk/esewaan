<?php

namespace App\Support;

use App\Models\ContractDocument;
use App\Models\Premise;
use App\Models\RentalContract;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use Throwable;

class PremiseWorkbookImporter
{
    public const REFERENCE_PREFIX = 'PREMIS/2026/';

    public const DEFAULT_SHEET = 'ALL (76)';

    private const IMPORTED_DOCUMENT_PATH = 'imports/premis/tiada-fail-asal.txt';

    /**
     * @var array<string, string>
     */
    private const STATES = [
        'JOHOR' => 'Johor',
        'KEDAH' => 'Kedah',
        'KELANTAN' => 'Kelantan',
        'MELAKA' => 'Melaka',
        'NEGERI SEMBILAN' => 'Negeri Sembilan',
        'PAHANG' => 'Pahang',
        'PERAK' => 'Perak',
        'PERLIS' => 'Perlis',
        'PULAU PINANG' => 'Pulau Pinang',
        'SABAH' => 'Sabah',
        'SARAWAK' => 'Sarawak',
        'SELANGOR' => 'Selangor',
        'TERENGGANU' => 'Terengganu',
        'WP KUALA LUMPUR' => 'W.P. Kuala Lumpur',
        'W.P. KUALA LUMPUR' => 'W.P. Kuala Lumpur',
        'WP LABUAN' => 'W.P. Labuan',
        'W.P. LABUAN' => 'W.P. Labuan',
        'WP PUTRAJAYA' => 'W.P. Putrajaya',
        'W.P. PUTRAJAYA' => 'W.P. Putrajaya',
    ];

    /**
     * @param  list<array{negeri: string, daerah: string}>  $catalog
     * @return array{
     *     created: int,
     *     updated: int,
     *     warnings: list<string>,
     *     by_negeri: array<string, int>,
     *     by_rumusan: array<string, int>
     * }
     */
    public function import(string $path, string $sheetName, array $catalog, ?User $operator = null): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('Fail tidak dijumpai: '.$path);
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([$sheetName]);
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getSheetByName($sheetName);

        if ($sheet === null) {
            throw new RuntimeException('Helaian tidak dijumpai: '.$sheetName);
        }

        $header = $this->headerMap($sheet);
        $admins = User::query()
            ->where('role', 'admin_negeri')
            ->whereNotNull('negeri')
            ->orderBy('id')
            ->get()
            ->groupBy('negeri');

        $created = 0;
        $updated = 0;
        $warnings = [];
        $byNegeri = [];
        $byRumusan = [];

        Premise::query()->getConnection()->transaction(function () use (
            $sheet,
            $header,
            $catalog,
            $admins,
            $operator,
            &$created,
            &$updated,
            &$warnings,
            &$byNegeri,
            &$byRumusan,
        ): void {
            for ($row = $header['row'] + 1; $row <= $sheet->getHighestDataRow(); $row++) {
                $nama = $this->text($this->cell($sheet, $header['columns'], 'NAMA PREMIS', $row));
                $negeriRaw = $this->text($this->cell($sheet, $header['columns'], 'NEGERI', $row));

                if ($nama === '' || $negeriRaw === '') {
                    continue;
                }

                $outcome = $this->importRow($sheet, $header['columns'], $row, $nama, $negeriRaw, $catalog, $admins, $operator);
                $warnings = [...$warnings, ...$outcome['warnings']];
                $byNegeri[$outcome['negeri']] = ($byNegeri[$outcome['negeri']] ?? 0) + 1;
                $byRumusan[$outcome['rumusan']] = ($byRumusan[$outcome['rumusan']] ?? 0) + 1;

                if ($outcome['created']) {
                    $created++;
                } else {
                    $updated++;
                }
            }
        });

        ksort($byNegeri);
        ksort($byRumusan);

        return [
            'created' => $created,
            'updated' => $updated,
            'warnings' => $warnings,
            'by_negeri' => $byNegeri,
            'by_rumusan' => $byRumusan,
        ];
    }

    /**
     * @param  array<string, string>  $columns
     * @param  list<array{negeri: string, daerah: string}>  $catalog
     * @param  Collection<string, Collection<int, User>>  $admins
     * @return array{created: bool, negeri: string, rumusan: string, warnings: list<string>}
     */
    private function importRow(
        Worksheet $sheet,
        array $columns,
        int $row,
        string $nama,
        string $negeriRaw,
        array $catalog,
        Collection $admins,
        ?User $operator = null,
    ): array {
        $warnings = [];
        $negeri = $this->negeri($negeriRaw);

        if ($negeri === null) {
            throw new RuntimeException('Negeri tidak dikenali pada baris '.$row.': '.$negeriRaw);
        }

        if ($this->namesLabuan($nama) && $negeri !== 'W.P. Labuan') {
            $warnings[] = 'Baris '.$row.': '.$nama.' disimpan di bawah W.P. Labuan.';
            $negeri = 'W.P. Labuan';
        }

        $daerah = $this->daerah($nama, $negeri, $catalog);
        $address = $this->text($this->cell($sheet, $columns, 'ALAMAT', $row));

        if ($daerah['warning'] !== null) {
            $correctedNegeri = $this->negeriNamedInAddress($address, $daerah['name'], $catalog);

            if ($correctedNegeri !== null) {
                $warnings[] = 'Baris '.$row.': negeri dalam Excel ialah '.$negeri.', alamat menunjukkan '.$correctedNegeri.'. Disimpan sebagai '.$correctedNegeri.'.';
                $negeri = $correctedNegeri;
                $daerah = $this->daerah($nama, $negeri, $catalog);
            } else {
                $warnings[] = 'Baris '.$row.': '.$daerah['warning'];
            }
        }

        $start = $this->date($this->cell($sheet, $columns, 'MULA', $row));
        $end = $this->date($this->cell($sheet, $columns, 'TAMAT', $row));

        if ($start === null || $end === null) {
            $warnings[] = 'Baris '.$row.': tarikh mula atau tarikh tamat kosong untuk '.$nama.'.';
            $start ??= Carbon::parse(RentalContract::PLACEHOLDER_CONTRACT_DATE);
            $end ??= Carbon::parse(RentalContract::PLACEHOLDER_CONTRACT_DATE);
        }

        $rumusan = $this->text($this->cell($sheet, $columns, 'RUMUSAN STATUS TERKINI', $row));
        $stage = $this->stage($rumusan);

        if ($stage['unknown']) {
            $warnings[] = 'Baris '.$row.': rumusan "'.$rumusan.'" tidak dipetakan. Disimpan sebagai semakan Ibu Pejabat.';
        }

        $number = $this->number($this->cell($sheet, $columns, 'NO', $row), $row);
        $reference = self::REFERENCE_PREFIX.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
        $rent = $this->money($this->cell($sheet, $columns, 'KADAR SEWA', $row));
        $area = $this->money($this->cell($sheet, $columns, 'KELUASAN (MP)', $row));
        $owner = $this->owner($this->text($this->cell($sheet, $columns, 'PEMILIK', $row)));
        $building = $this->building($this->text($this->cell($sheet, $columns, 'JENIS BANGUNAN', $row)));
        $category = $this->category($this->text($this->cell($sheet, $columns, 'KATEGORI', $row)));
        $action = $this->text($this->cell($sheet, $columns, 'TINDAKAN', $row));
        $detail = $this->text($this->cell($sheet, $columns, 'PERINCIAN PROSES CAWANGAN PEMBANGUNAN', $row));
        $expired = $end->toDateString() !== RentalContract::PLACEHOLDER_CONTRACT_DATE
            && $end->copy()->startOfDay()->lt(Carbon::today());
        $completed = $stage['completed'];
        $admin = $admins->get($negeri)?->first();

        $contract = RentalContract::withTrashed()->firstOrNew([
            'no_fail_rujukan' => $reference,
        ]);
        $created = ! $contract->exists;

        if ($contract->trashed()) {
            $contract->restore();
        }

        $premise = $contract->premise ?? new Premise;
        $premise->fill([
            'nama_ptj' => $nama,
            'negeri' => $negeri,
            'daerah' => $daerah['name'],
            'alamat_penuh' => $address !== '' ? $address : $nama,
            'jenis_bangunan' => $building,
            'status_premis' => $this->premiseStatus($completed, $expired),
            'tarikh_mula' => $start->toDateString() === RentalContract::PLACEHOLDER_CONTRACT_DATE ? null : $start->toDateString(),
            'tarikh_akhir' => $end->toDateString() === RentalContract::PLACEHOLDER_CONTRACT_DATE ? null : $end->toDateString(),
            'kadar_sewa' => $rent,
            'nama_pemilik' => $owner['name'],
            'status_pemilikan' => OwnershipStatuses::SEWA,
            'alamat_pemilik' => $owner['address'],
        ])->save();

        $usesRealDates = $start->toDateString() !== RentalContract::PLACEHOLDER_CONTRACT_DATE;
        $contract->commit([
            'premise_id' => $premise->id,
            'submitted_by_user_id' => $operator?->id ?? $contract->submitted_by_user_id,
            'admin_negeri_user_id' => $admin?->id ?? $contract->admin_negeri_user_id,
            'no_fail_rujukan' => $reference,
            'tarikh_mula' => $start->toDateString(),
            'tarikh_tamat' => $end->toDateString(),
            'tarikh_mula_tawaran' => $usesRealDates ? $start->toDateString() : null,
            'sah_sehingga' => $usesRealDates ? $end->toDateString() : null,
            'kadar_sewa_bulanan' => $rent ?? '0.00',
            'keluasan_mp' => $area,
            'status_aktif' => $completed ? ($expired ? 'tamat_tempoh' : 'aktif') : 'dalam_proses',
            'peringkat_proses' => $rumusan !== '' ? mb_substr($rumusan, 0, 100) : null,
            'catatan_hq' => $this->note($rumusan, $action, $detail),
            'kategori_permohonan' => $category,
            'workflow_tahap' => $stage['workflow'],
            'semakan_count' => $stage['semakan_count'],
            'hq_approved_at' => $completed ? ($contract->hq_approved_at ?? now()) : null,
            'hq_jrp_checklist' => $stage['checklist'],
            'superseded_at' => null,
            'superseded_by_contract_id' => null,
        ]);

        $this->syncKuiriDocument($contract, $stage['kuiri']);

        return [
            'created' => $created,
            'negeri' => $negeri,
            'rumusan' => $rumusan !== '' ? $rumusan : '(kosong)',
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array{row: int, columns: array<string, string>}
     */
    private function headerMap(Worksheet $sheet): array
    {
        $highestColumn = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 30);
        $scanRows = min(15, $sheet->getHighestDataRow());

        for ($row = 1; $row <= $scanRows; $row++) {
            $columns = [];

            for ($index = 1; $index <= $highestColumn; $index++) {
                $column = Coordinate::stringFromColumnIndex($index);
                $label = $this->headerLabel($this->text($sheet->getCell($column.$row)->getValue()));

                if ($label !== '') {
                    $columns[$label] = $column;
                }
            }

            if (isset($columns['NAMA PREMIS'], $columns['NEGERI'], $columns['MULA'], $columns['TAMAT'])) {
                return ['row' => $row, 'columns' => $columns];
            }
        }

        throw new RuntimeException('Lajur premis tidak dijumpai. Fail mesti ada NAMA PREMIS, NEGERI, MULA dan TAMAT.');
    }

    /**
     * @param  array<string, string>  $columns
     */
    private function cell(Worksheet $sheet, array $columns, string $label, int $row): mixed
    {
        $column = $columns[$label] ?? null;

        if ($column === null) {
            return null;
        }

        $cell = $sheet->getCell($column.$row);
        $value = $cell->getValue();

        if ($value instanceof RichText) {
            $value = $value->getPlainText();
        }

        if (is_string($value) && str_starts_with(trim($value), '=')) {
            try {
                $value = $cell->getCalculatedValue();
            } catch (Throwable) {
                return null;
            }
        }

        return $value instanceof RichText ? $value->getPlainText() : $value;
    }

    private function headerLabel(string $value): string
    {
        $value = strtoupper(trim($value));

        return preg_replace('/\s+/', ' ', $value) ?? $value;
    }

    private function text(mixed $value): string
    {
        if ($value instanceof RichText) {
            $value = $value->getPlainText();
        }

        if (! is_scalar($value)) {
            return '';
        }

        $text = trim((string) $value);

        return preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
    }

    private function negeri(string $value): ?string
    {
        $key = $this->headerLabel($value);

        return self::STATES[$key] ?? (in_array($value, MalaysianStates::values(), true) ? $value : null);
    }

    private function namesLabuan(string $nama): bool
    {
        return str_contains($this->matchText($nama), 'LABUAN');
    }

    /**
     * @param  list<array{negeri: string, daerah: string}>  $catalog
     * @return array{name: string, warning: ?string}
     */
    private function daerah(string $nama, string $negeri, array $catalog): array
    {
        $haystack = $this->matchText($nama);

        if ($negeri === 'W.P. Labuan') {
            return ['name' => 'W.P. Labuan', 'warning' => null];
        }

        if (! str_contains($haystack, 'DAERAH')) {
            return ['name' => 'Ibu Pejabat Negeri', 'warning' => null];
        }

        $match = null;
        $matchLength = 0;

        foreach ($catalog as $row) {
            if ($row['negeri'] !== $negeri) {
                continue;
            }

            $needle = $this->matchText($row['daerah']);

            if ($needle !== '' && str_contains($haystack, $needle) && strlen($needle) > $matchLength) {
                $match = $row['daerah'];
                $matchLength = strlen($needle);
            }
        }

        if ($match !== null) {
            return ['name' => $match, 'warning' => null];
        }

        $fallback = $nama;

        if (preg_match('/daerah\s+([^\n(]+)/i', $nama, $found) === 1) {
            $fallback = trim($found[1], " \t,");
        }

        $fallback = trim((string) preg_replace('/\s+/', ' ', $fallback));

        return [
            'name' => mb_convert_case(mb_strtolower($fallback), MB_CASE_TITLE, 'UTF-8'),
            'warning' => 'Daerah "'.$fallback.'" tidak tersenarai untuk '.$negeri.'. Disimpan sebagaimana dalam Excel.',
        ];
    }

    /**
     * @param  list<array{negeri: string, daerah: string}>  $catalog
     */
    private function negeriNamedInAddress(string $address, string $daerah, array $catalog): ?string
    {
        $addressText = $this->matchText($address);
        $daerahText = $this->matchText($daerah);
        $found = [];

        foreach ($catalog as $row) {
            if ($this->matchText($row['daerah']) !== $daerahText) {
                continue;
            }

            if (str_contains($addressText, $this->matchText($row['negeri']))) {
                $found[$row['negeri']] = true;
            }
        }

        if (count($found) !== 1) {
            return null;
        }

        return array_key_first($found);
    }

    private function matchText(string $value): string
    {
        $value = strtoupper($value);
        $value = str_replace([',', '.', '&', '/', '-', '(', ')'], ' ', $value);
        $value = preg_replace('/\bDAN\b/', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim($value);
    }

    private function date(mixed $value): ?Carbon
    {
        if ($value instanceof CarbonInterface) {
            return Carbon::parse($value->format('Y-m-d'));
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::parse($value->format('Y-m-d'));
        }

        if (is_numeric($value) && (float) $value > 20000) {
            $date = ExcelDate::excelToDateTimeObject((float) $value);

            return Carbon::parse($date->format('Y-m-d'));
        }

        $text = $this->text($value);

        if ($text === '') {
            return null;
        }

        try {
            return Carbon::parse($text)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    private function money(mixed $value): ?string
    {
        if (is_string($value)) {
            $value = str_replace([',', 'RM', 'rm', ' '], '', $value);
        }

        if (! is_numeric($value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function number(mixed $value, int $row): int
    {
        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $row;
    }

    /**
     * @return array{name: ?string, address: ?string}
     */
    private function owner(string $value): array
    {
        if ($value === '') {
            return ['name' => null, 'address' => null];
        }

        $lines = array_values(array_filter(
            array_map(trim(...), preg_split('/\R/', $value) ?: []),
            fn (string $line): bool => $line !== '',
        ));

        $addressStart = null;

        foreach ($lines as $index => $line) {
            if ($index === 0) {
                continue;
            }

            if (preg_match('/\d|jalan|no\.?\s|lot\s|tingkat|taman|peti surat|persiaran/i', $line) === 1) {
                $addressStart = $index;
                break;
            }
        }

        if ($addressStart === null) {
            $name = implode(' ', $lines);

            return [
                'name' => mb_substr($name, 0, 255),
                'address' => null,
            ];
        }

        return [
            'name' => mb_substr(implode(' ', array_slice($lines, 0, $addressStart)), 0, 255),
            'address' => implode("\n", array_slice($lines, $addressStart)),
        ];
    }

    private function building(string $value): ?string
    {
        return match (mb_strtolower(trim($value))) {
            'rumah kedai' => BuildingTypes::RUMAH_KEDAI,
            'rumah kediaman' => BuildingTypes::RUMAH_KEDIAMAN,
            'komersial' => BuildingTypes::KOMERSIAL,
            'bangunan pejabat', 'kompleks kerajaan' => BuildingTypes::KOMPLEKS_KERAJAAN,
            '' => null,
            default => null,
        };
    }

    private function category(string $value): string
    {
        return match ($this->headerLabel($value)) {
            'PINDAH' => ApplicationCategories::PINDAH,
            'BAHARU', 'BARU' => ApplicationCategories::BARU,
            default => ApplicationCategories::LANJUTAN,
        };
    }

    /**
     * @return array{workflow: string, completed: bool, semakan_count: int, checklist: ?array<string, bool>, kuiri: bool, unknown: bool}
     */
    private function stage(string $rumusan): array
    {
        $key = mb_strtolower(trim($rumusan));
        $completed = [
            'workflow' => RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_NEGERI,
            'completed' => true,
            'semakan_count' => 0,
            'checklist' => null,
            'kuiri' => false,
            'unknown' => false,
        ];

        return match ($key) {
            'selesai', 'fail perjanjian', 'untuk fail perjanjian', 'muat naik perjanjian', 'muat naik perjanjian dalam sistem', 'belum terima permohonan' => $completed,
            'mati setem' => [
                'workflow' => RentalContract::WORKFLOW_MATI_SETEM,
                'completed' => false,
                'semakan_count' => 1,
                'checklist' => null,
                'kuiri' => false,
                'unknown' => false,
            ],
            'semakan puu' => [
                'workflow' => RentalContract::WORKFLOW_SEMAKAN_PUU,
                'completed' => false,
                'semakan_count' => 1,
                'checklist' => null,
                'kuiri' => false,
                'unknown' => false,
            ],
            'kuiri puu' => [
                'workflow' => RentalContract::WORKFLOW_PINDAAN_BERDASARKAN_PUU,
                'completed' => false,
                'semakan_count' => 1,
                'checklist' => null,
                'kuiri' => true,
                'unknown' => false,
            ],
            'tandatangan pemilik premis' => [
                'workflow' => RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS,
                'completed' => false,
                'semakan_count' => 1,
                'checklist' => null,
                'kuiri' => false,
                'unknown' => false,
            ],
            'tandatangan penyewa' => [
                'workflow' => RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ,
                'completed' => false,
                'semakan_count' => 1,
                'checklist' => null,
                'kuiri' => false,
                'unknown' => false,
            ],
            'sedia draf perjanjian' => [
                'workflow' => RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN,
                'completed' => false,
                'semakan_count' => 0,
                'checklist' => null,
                'kuiri' => false,
                'unknown' => false,
            ],
            'pertimbangan bph' => [
                'workflow' => RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ,
                'completed' => false,
                'semakan_count' => 0,
                'checklist' => [
                    HqJrpChecklist::AADK_SUBMIT_BPH => true,
                    HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => true,
                ],
                'kuiri' => false,
                'unknown' => false,
            ],
            '' => $completed,
            default => [
                'workflow' => RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ,
                'completed' => false,
                'semakan_count' => 0,
                'checklist' => null,
                'kuiri' => false,
                'unknown' => true,
            ],
        };
    }

    private function premiseStatus(bool $completed, bool $expired): string
    {
        if (! $completed) {
            return $expired ? PremiseStatuses::DALAM_PROSES_KELULUSAN : PremiseStatuses::RENTED;
        }

        return $expired ? PremiseStatuses::TIDAK_AKTIF : PremiseStatuses::RENTED;
    }

    private function note(string $rumusan, string $action, string $detail): string
    {
        $note = trim(implode("\n", array_filter([
            'Diimport daripada pangkalan data premis.',
            $rumusan !== '' ? 'Rumusan: '.$rumusan : null,
            $action !== '' ? 'Tindakan: '.$action : null,
            $detail !== '' ? "\n".$detail : null,
        ])));

        return mb_substr($note, 0, 60000);
    }

    private function syncKuiriDocument(RentalContract $contract, bool $kuiri): void
    {
        $documents = ContractDocument::query()
            ->where('contract_id', $contract->id)
            ->where('path', self::IMPORTED_DOCUMENT_PATH);

        if (! $kuiri) {
            $documents->delete();

            return;
        }

        ContractDocument::query()->updateOrCreate(
            [
                'contract_id' => $contract->id,
                'path' => self::IMPORTED_DOCUMENT_PATH,
            ],
            [
                'nama_fail' => 'Diimport — fail asal tiada dalam Excel',
                'jenis' => ContractDocument::JENIS_DRAF_PERJANJIAN,
                'semakan_round' => 1,
                'semakan_status' => ContractDocument::SEMAKAN_DIBATALKAN,
                'user_id' => null,
            ],
        );
    }
}
