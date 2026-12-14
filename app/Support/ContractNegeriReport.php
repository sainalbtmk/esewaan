<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\ProcessLog;
use App\Models\RentalContract;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ContractNegeriReport
{
    public static function statusPermohonan(RentalContract $contract): string
    {
        return in_array($contract->workflow_tahap, RentalContract::workflowsSentToHeadquarters(), true)
            ? 'Terima'
            : 'Belum Terima';
    }

    public static function isStatusDiterima(RentalContract $contract): bool
    {
        return self::statusPermohonan($contract) === 'Terima';
    }

    public static function kategoriLabel(RentalContract $contract): string
    {
        $label = ApplicationCategories::label($contract->kategori_permohonan);

        return $label === '–' ? $label : mb_strtoupper($label, 'UTF-8');
    }

    public static function jenisLangganan(RentalContract $contract): string
    {
        $value = $contract->premise?->jenis_bangunan;

        if (! filled($value)) {
            return '–';
        }

        return BuildingTypes::all()[$value] ?? (string) $value;
    }

    public static function mula(RentalContract $contract): string
    {
        if (! $contract->usesPlaceholderContractDates() && $contract->tarikh_mula) {
            return $contract->tarikh_mula->format('d/m/Y');
        }

        return $contract->tarikh_mula_tawaran?->format('d/m/Y') ?? '–';
    }

    public static function tamat(RentalContract $contract): string
    {
        return $contract->contractEndDate()?->format('d/m/Y') ?? '–';
    }

    public static function bakiHari(RentalContract $contract): ?int
    {
        return $contract->daysUntilContractEnd();
    }

    public static function bakiBulan(RentalContract $contract): ?int
    {
        return RentalStatusReport::bakiBulan($contract);
    }

    public static function isBakiHariKritikal(RentalContract $contract): bool
    {
        $days = self::bakiHari($contract);

        return $days !== null && $days < RentalContract::REMINDER_THREE_MONTH_DAYS;
    }

    public static function isBakiHariAmaran(RentalContract $contract): bool
    {
        $days = self::bakiHari($contract);

        return $days !== null
            && $days >= RentalContract::REMINDER_THREE_MONTH_DAYS
            && $days < RentalContract::REMINDER_EIGHT_MONTH_DAYS;
    }

    public static function keluasan(RentalContract $contract): string
    {
        if ($contract->keluasan_mp === null) {
            return '–';
        }

        $area = (float) $contract->keluasan_mp;
        $decimals = abs($area - round($area)) < 0.001 ? 0 : 2;

        return number_format($area, $decimals);
    }

    public static function kadarSewa(RentalContract $contract): string
    {
        $amount = $contract->kadar_sewa_bulanan ?? $contract->premise?->kadar_sewa;

        if ($amount === null) {
            return '–';
        }

        return 'RM'.number_format((float) $amount, 2);
    }

    public static function rumusan(RentalContract $contract): string
    {
        if ($contract->workflow_tahap === RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ) {
            return HqJrpChecklist::pendingHqReviewStatusLabel($contract);
        }

        $notes = $contract->applicationFormNotes();

        if (filled($notes['rumusan_status'])) {
            return (string) $notes['rumusan_status'];
        }

        if (filled($contract->peringkat_proses)) {
            return (string) $contract->peringkat_proses;
        }

        if ($contract->isHqApproved()) {
            return 'Kontrak Aktif';
        }

        return match ($contract->workflow_tahap) {
            RentalContract::WORKFLOW_SEMAKAN_PUU => 'Semakan PUU',
            RentalContract::WORKFLOW_PINDAAN_BERDASARKAN_PUU => RentalContract::KUIRI_PUU_STATUS_LABEL,
            RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN => $contract->penyediaanDrafStatusLabel(),
            RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS => 'Draf Perjanjian Lulus',
            RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ => 'Dokumen dikembalikan ke Cawangan Pembangunan',
            RentalContract::WORKFLOW_MATI_SETEM => 'Mati Setem',
            RentalContract::WORKFLOW_PENGESAHAN_IBU_PEJABAT => 'Menunggu pengesahan Ibu Pejabat',
            RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ => 'Menunggu Semakan Ibu Pejabat',
            RentalContract::WORKFLOW_MENUNGGU_PROCEED_NEGERI => 'Menunggu Tindakan Negeri',
            default => $contract->workflowLabel(),
        };
    }

    public static function tindakan(RentalContract $contract): string
    {
        if ($contract->workflow_tahap === RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ) {
            return match (HqJrpChecklist::pendingHqReviewStatusLabel($contract)) {
                HqJrpChecklist::STATUS_PERMOHONAN_MOF => 'MOF',
                HqJrpChecklist::STATUS_PERMOHONAN_KE => 'KE',
                HqJrpChecklist::STATUS_PERMOHONAN_BPH => 'BPH',
                default => 'Cawangan Pembangunan',
            };
        }

        $notes = $contract->applicationFormNotes();

        if (filled($notes['tindakan'])) {
            return (string) $notes['tindakan'];
        }

        if ($contract->isHqApproved()) {
            return '–';
        }

        return match ($contract->workflow_tahap) {
            RentalContract::WORKFLOW_SEMAKAN_PUU,
            RentalContract::WORKFLOW_PINDAAN_BERDASARKAN_PUU => 'PUU',
            RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN,
            RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ,
            RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ,
            RentalContract::WORKFLOW_PENGESAHAN_IBU_PEJABAT => 'Cawangan Pembangunan',
            RentalContract::WORKFLOW_MATI_SETEM,
            RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS,
            RentalContract::WORKFLOW_MENUNGGU_PROCEED_NEGERI => 'Negeri',
            default => '–',
        };
    }

    public static function title(?string $negeri, ?string $daerah = null): string
    {
        if (filled($negeri) && filled($daerah)) {
            return 'Laporan Kontrak AADK Negeri '.$negeri.' — Daerah '.$daerah;
        }

        if (filled($negeri)) {
            return 'Laporan Kontrak AADK Negeri '.$negeri;
        }

        return 'Laporan Kontrak AADK Mengikut Negeri';
    }

    /**
     * @param  Collection<int, ActivityLog>  $activityLogs
     * @return list<string>
     */
    public static function chronologyLines(RentalContract $contract, Collection $activityLogs): array
    {
        /** @var list<array{day: int, rank: int, at: int, text: string}> $entries */
        $entries = [];

        foreach ($contract->processLogs as $log) {
            $raw = self::processLogText($log);
            $text = self::formatLine($log->tarikh_tindakan, $raw, false);

            if ($text !== '') {
                $entries[] = self::chronologyEntry($log->tarikh_tindakan, $raw, $text, false);
            }
        }

        foreach ($activityLogs as $log) {
            $raw = (string) $log->description;
            $text = self::formatLine($log->created_at, $raw, true);

            if ($text !== '') {
                $entries[] = self::chronologyEntry($log->created_at, $raw, $text, true);
            }
        }

        $checklist = is_array($contract->hq_jrp_checklist) ? $contract->hq_jrp_checklist : [];
        $dates = is_array($checklist['dates'] ?? null) ? $checklist['dates'] : [];

        foreach (HqJrpChecklist::definitions() as $key => $label) {
            if (! filter_var($checklist[$key] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            $parsed = self::parseDate($dates[$key] ?? null);

            if ($parsed === null) {
                continue;
            }

            $text = self::formatLine($parsed, $label, false);

            if ($text !== '') {
                $entries[] = self::chronologyEntry($parsed, $label, $text, false);
            }
        }

        usort($entries, function (array $left, array $right): int {
            return [$left['day'], $left['rank'], $left['at'], $left['text']]
                <=> [$right['day'], $right['rank'], $right['at'], $right['text']];
        });

        $lines = [];

        foreach ($entries as $entry) {
            if (in_array($entry['text'], $lines, true)) {
                continue;
            }

            $lines[] = $entry['text'];
        }

        return $lines;
    }

    /**
     * @return array{day: int, rank: int, at: int, text: string}
     */
    private static function chronologyEntry(?Carbon $date, string $raw, string $text, bool $hasTime): array
    {
        $moment = $date?->copy();

        if ($moment !== null && $hasTime) {
            $moment = $moment->timezone(config('app.timezone'));
        }

        return [
            'day' => $moment?->copy()->startOfDay()->getTimestamp() ?? 0,
            'rank' => self::chronologyRank($raw),
            'at' => $moment?->getTimestamp() ?? 0,
            'text' => $text,
        ];
    }

    /**
     * Sequence used by Perincian Proses Cawangan Pembangunan within one day.
     */
    private static function chronologyRank(string $text): int
    {
        if (preg_match('/Draf langkah tindakan (\d+)/', $text, $matches) === 1) {
            return self::proceedStepRank((int) $matches[1]) - 1;
        }

        if (preg_match('/Langkah tindakan (\d+)/', $text, $matches) === 1 && str_contains($text, 'disimpan')) {
            return self::proceedStepRank((int) $matches[1]);
        }

        if (str_contains($text, 'Draf permohonan premis ') || str_contains($text, 'Maklumat permohonan premis ')) {
            return 20;
        }

        if (str_contains($text, 'dicipta daripada kontrak sedia ada')) {
            return 30;
        }

        if (str_contains($text, 'dicipta.')) {
            return 5;
        }

        if (str_contains($text, 'dihantar kepada Ibu Pejabat untuk semakan')) {
            return 50;
        }

        if (str_contains($text, 'Checklist JRP bagi premis ')) {
            return 60;
        }

        $checklistRank = self::checklistRank($text);

        if ($checklistRank !== null) {
            return $checklistRank;
        }

        if (str_contains($text, 'diteruskan ke penyediaan draf perjanjian')) {
            return 90;
        }

        if (preg_match('/Semakan PUU (\d+)/', $text, $matches) === 1) {
            $base = 200 + ((max(1, (int) $matches[1]) - 1) * 2);

            if (str_contains($text, 'Draf perjanjian') && str_contains($text, 'dimuat naik')) {
                return $base;
            }

            if (str_contains($text, 'dibatalkan') || str_contains($text, 'diluluskan')) {
                return $base + 1;
            }
        }

        if (str_contains($text, 'diluluskan tanpa pindaan')) {
            return 280;
        }

        if (str_contains($text, 'Pengesahan draf negeri')) {
            return 300;
        }

        if (str_contains($text, 'dikembalikan kepada Cawangan Pembangunan')) {
            return 310;
        }

        if (str_contains($text, 'Pengesahan draf Ibu Pejabat')) {
            return 320;
        }

        if (str_contains($text, 'dihantar kepada Negeri untuk mati setem')) {
            return 330;
        }

        if (str_contains($text, 'Pengesahan mati setem negeri')) {
            return 340;
        }

        if (str_contains($text, 'dihantar ke Ibu Pejabat selepas mati setem')) {
            return 350;
        }

        if (str_contains($text, 'Pengesahan mati setem Ibu Pejabat')) {
            return 360;
        }

        if (str_contains($text, 'diselesaikan oleh Ibu Pejabat')) {
            return 370;
        }

        return 500;
    }

    private static function proceedStepRank(int $step): int
    {
        return match ($step) {
            1 => 10,
            2 => 15,
            3 => 40,
            4 => 42,
            default => 45,
        };
    }

    private static function checklistRank(string $text): ?int
    {
        $ranks = [
            HqJrpChecklist::KP => 61,
            HqJrpChecklist::MOF => 62,
            HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS => 63,
            HqJrpChecklist::EPU => 64,
            HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => 65,
            HqJrpChecklist::AADK_SUBMIT_BPH => 70,
            HqJrpChecklist::AADK_RECEIVE_BPH_APPROVAL => 80,
        ];

        foreach (HqJrpChecklist::definitions() as $key => $label) {
            if (str_contains($text, $label)) {
                return $ranks[$key] ?? 65;
            }
        }

        return null;
    }

    private static function processLogText(ProcessLog $log): string
    {
        if (filled($log->keterangan)) {
            return (string) $log->keterangan;
        }

        return (string) $log->jenis_tindakan;
    }

    private static function formatLine(?Carbon $date, string $text, bool $hasTime): string
    {
        $text = trim($text);

        if ($text === '') {
            return '';
        }

        if ($date === null) {
            return $text;
        }

        $formatted = $hasTime
            ? $date->copy()->timezone(config('app.timezone'))->format('d/m/Y')
            : $date->format('d/m/Y');

        return $formatted.' – '.$text;
    }

    private static function parseDate(mixed $value): ?Carbon
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }
}
