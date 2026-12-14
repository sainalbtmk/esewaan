<?php

namespace App\Models;

use App\Support\AdminProceedSteps;
use App\Support\ApplicationCategories;
use App\Support\HqJrpChecklist;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class RentalContract extends Model
{
    use SoftDeletes;

    protected $table = 'status_permohonan';

    protected static function booted(): void
    {
        static::updating(function (RentalContract $contract): void {
            if ($contract->isDirty('workflow_tahap') || $contract->isDirty('withdrawal_status')) {
                RentalContractNotificationView::query()
                    ->where('rental_contract_id', $contract->id)
                    ->delete();
            }
        });
    }

    /**
     * Decision fields that must be written with forceFill or commit().
     *
     * @var list<string>
     */
    public const STATE_ATTRIBUTES = [
        'workflow_tahap',
        'semakan_count',
        'withdrawal_status',
        'withdrawal_resolved_at',
        'withdrawal_resolved_by_user_id',
        'hq_approved_at',
        'superseded_at',
        'superseded_by_contract_id',
    ];

    private static bool $allowStateAssignment = false;

    protected $fillable = [
        'premise_id',
        'parent_contract_id',
        'submitted_by_user_id',
        'no_fail_rujukan',
        'tarikh_mula',
        'tarikh_tamat',
        'kadar_sewa_bulanan',
        'keluasan_mp',
        'status_aktif',
        'peringkat_proses',
        'tarikh_surat_niat',
        'catatan_hq',
        'remark',
        'kategori_permohonan',
        'tarikh_mula_tawaran',
        'sah_sehingga',
        'admin_proceed_progress',
        'delete_reason',
        'deleted_by_user_id',
        'withdrawal_reason',
        'withdrawal_requested_at',
        'withdrawal_requested_by_user_id',
        'withdrawal_resolution_note',
        'hq_jrp_checklist',
        'negeri_draft_acknowledgements',
        'hq_draft_acknowledgements',
        'negeri_mati_setem_acknowledgements',
        'hq_mati_setem_acknowledgements',
        'admin_negeri_user_id',
    ];

    public static function allowStateAssignment(): void
    {
        self::$allowStateAssignment = true;
    }

    public static function preventStateAssignment(): void
    {
        self::$allowStateAssignment = false;
    }

    public function isFillable($key): bool
    {
        if (in_array($key, self::STATE_ATTRIBUTES, true)) {
            return self::$allowStateAssignment;
        }

        return parent::isFillable($key);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function fillableFromArray(array $attributes)
    {
        if (! self::$allowStateAssignment) {
            foreach (self::STATE_ATTRIBUTES as $attribute) {
                unset($attributes[$attribute]);
            }

            return parent::fillableFromArray($attributes);
        }

        if (count($this->getFillable()) > 0 && ! static::isUnguarded()) {
            return array_intersect_key(
                $attributes,
                array_flip([...$this->getFillable(), ...self::STATE_ATTRIBUTES]),
            );
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function commit(array $attributes): bool
    {
        $state = [];

        foreach (self::STATE_ATTRIBUTES as $attribute) {
            if (array_key_exists($attribute, $attributes)) {
                $state[$attribute] = $attributes[$attribute];
                unset($attributes[$attribute]);
            }
        }

        if ($attributes !== []) {
            $this->fill($attributes);
        }

        foreach ($state as $attribute => $value) {
            $this->setAttribute($attribute, $value);
        }

        return $this->save();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function createCommitted(array $attributes): static
    {
        $contract = new static;
        $contract->commit($attributes);

        return $contract;
    }

    public const PLACEHOLDER_CONTRACT_DATE = '1000-01-01';

    public const REMINDER_EIGHT_MONTH_DAYS = 240;

    public const REMINDER_FIVE_MONTH_DAYS = 150;

    public const REMINDER_THREE_MONTH_DAYS = 90;

    public const RENT_DIFFERENCE_THRESHOLD = 500;

    public const WITHDRAWAL_PENDING = 'pending';

    public const WITHDRAWAL_APPROVED = 'approved';

    public const WITHDRAWAL_REJECTED = 'rejected';

    public const WORKFLOW_MENUNGGU_PROCEED_NEGERI = 'menunggu_proceed_negeri';

    public const WORKFLOW_MENUNGGU_SEMAKAN_HQ = 'menunggu_semakan_hq';

    public const WORKFLOW_MENUNGGU_SEMAKAN_NEGERI = 'menunggu_semakan_negeri';

    public const WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN = 'penyediaan_draf_perjanjian';

    public const WORKFLOW_SEMAKAN_PUU = 'semakan_puu';

    public const WORKFLOW_PINDAAN_BERDASARKAN_PUU = 'pindaan_berdasarkan_puu';

    public const KUIRI_PUU_STATUS_LABEL = 'Kuiri PUU';

    public const WORKFLOW_DRAF_PERJANJIAN_LULUS = 'draf_perjanjian_lulus';

    public const DRAF_LULUS_STATUS_LABEL = 'Draf Perjanjian dikembalikan ke Pentadbir Negeri untuk dapatkan Tandatangan Pemilik Premis';

    public const WORKFLOW_DRAF_DIKEMBALIKAN_HQ = 'draf_dikembalikan_hq';

    public const DRAF_DIKEMBALIKAN_HQ_STATUS_LABEL = 'Dokumen Perjanjian dikembalikan ke Cawangan Pembangunan untuk tindakan Tandatangan Penyewa';

    public const WORKFLOW_MATI_SETEM = 'mati_setem';

    public const WORKFLOW_PENGESAHAN_IBU_PEJABAT = 'pengesahan_ibu_pejabat';

    /**
     * Workflow stages handled within the "Senarai Permohonan" / "Status Permohonan"
     * draft-agreement flow after HQ decides to proceed with the draft agreement.
     *
     * @return list<string>
     */
    public static function draftAgreementWorkflows(): array
    {
        return [
            self::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN,
            self::WORKFLOW_SEMAKAN_PUU,
            self::WORKFLOW_PINDAAN_BERDASARKAN_PUU,
            self::WORKFLOW_DRAF_PERJANJIAN_LULUS,
            self::WORKFLOW_DRAF_DIKEMBALIKAN_HQ,
            self::WORKFLOW_MATI_SETEM,
            self::WORKFLOW_PENGESAHAN_IBU_PEJABAT,
        ];
    }

    /**
     * Draft-agreement stages where HQ (Admin) is the party acting on the
     * application (PUU review round / mark as complete).
     *
     * @return list<string>
     */
    public static function hqDraftActionWorkflows(): array
    {
        return [
            self::WORKFLOW_SEMAKAN_PUU,
        ];
    }

    /**
     * Draft-agreement stages where HQ marks pindaan as complete (Draf Lulus).
     *
     * @return list<string>
     */
    public static function hqPindaanCompletionWorkflows(): array
    {
        return [
            self::WORKFLOW_PINDAAN_BERDASARKAN_PUU,
        ];
    }

    /**
     * @return list<string>
     */
    public static function hqApprovedWorkflows(): array
    {
        return [
            self::WORKFLOW_MENUNGGU_SEMAKAN_NEGERI,
        ];
    }

    /**
     * Stages reached after Negeri confirms "Ya, Hantar" on "Hantar ke Ibu Pejabat".
     *
     * @return list<string>
     */
    public static function workflowsSentToHeadquarters(): array
    {
        return [
            self::WORKFLOW_MENUNGGU_SEMAKAN_HQ,
            self::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN,
            self::WORKFLOW_SEMAKAN_PUU,
            self::WORKFLOW_PINDAAN_BERDASARKAN_PUU,
            self::WORKFLOW_DRAF_PERJANJIAN_LULUS,
            self::WORKFLOW_DRAF_DIKEMBALIKAN_HQ,
            self::WORKFLOW_MATI_SETEM,
            self::WORKFLOW_PENGESAHAN_IBU_PEJABAT,
            self::WORKFLOW_MENUNGGU_SEMAKAN_NEGERI,
        ];
    }

    public function isHqApproved(): bool
    {
        return in_array($this->workflow_tahap, self::hqApprovedWorkflows(), true);
    }

    /**
     * @param  Builder<RentalContract>  $query
     * @return Builder<RentalContract>
     */
    public function scopeHqApproved(Builder $query): Builder
    {
        return $query->whereIn('workflow_tahap', self::hqApprovedWorkflows());
    }

    /**
     * Contracts that are still current, i.e. not replaced by an approved
     * pindah/lanjutan follow-up application.
     *
     * @param  Builder<RentalContract>  $query
     * @return Builder<RentalContract>
     */
    public function scopeNotSuperseded(Builder $query): Builder
    {
        return $query->whereNull('superseded_at');
    }

    /**
     * HQ-approved kontrak whose contract end date has passed.
     *
     * @param  Builder<RentalContract>  $query
     * @return Builder<RentalContract>
     */
    public function scopeKontrakExpired(Builder $query): Builder
    {
        $today = Carbon::today()->toDateString();
        $placeholder = self::PLACEHOLDER_CONTRACT_DATE;

        return $query->where(function (Builder $expiredQuery) use ($today, $placeholder) {
            $expiredQuery
                ->where(function (Builder $realDatesQuery) use ($today, $placeholder) {
                    $realDatesQuery
                        ->whereDate('tarikh_mula', '!=', $placeholder)
                        ->whereDate('tarikh_tamat', '<', $today);
                })
                ->orWhere(function (Builder $offerDatesQuery) use ($today, $placeholder) {
                    $offerDatesQuery
                        ->whereDate('tarikh_mula', $placeholder)
                        ->whereNotNull('sah_sehingga')
                        ->whereDate('sah_sehingga', '<', $today);
                });
        });
    }

    /**
     * HQ-approved kontrak that is still within its contract / offer period.
     *
     * Real agreement dates use tarikh_tamat. Placeholder dates use sah_sehingga
     * (tarikh akhir tempoh tawaran). Once that end date has passed, the kontrak
     * moves to Sejarah automatically.
     *
     * @param  Builder<RentalContract>  $query
     * @return Builder<RentalContract>
     */
    public function scopeKontrakNotExpired(Builder $query): Builder
    {
        $today = Carbon::today()->toDateString();
        $placeholder = self::PLACEHOLDER_CONTRACT_DATE;

        return $query->where(function (Builder $activeQuery) use ($today, $placeholder) {
            $activeQuery
                ->where(function (Builder $realDatesQuery) use ($today, $placeholder) {
                    $realDatesQuery
                        ->whereDate('tarikh_mula', '!=', $placeholder)
                        ->whereDate('tarikh_tamat', '>=', $today);
                })
                ->orWhere(function (Builder $offerDatesQuery) use ($today, $placeholder) {
                    $offerDatesQuery
                        ->whereDate('tarikh_mula', $placeholder)
                        ->where(function (Builder $stillValidOffer) use ($today) {
                            $stillValidOffer
                                ->whereNull('sah_sehingga')
                                ->orWhereDate('sah_sehingga', '>=', $today);
                        });
                });
        });
    }

    protected function casts(): array
    {
        return [
            'tarikh_mula' => 'date',
            'tarikh_tamat' => 'date',
            'tarikh_surat_niat' => 'date',
            'tarikh_mula_tawaran' => 'date',
            'sah_sehingga' => 'date',
            'kadar_sewa_bulanan' => 'decimal:2',
            'keluasan_mp' => 'decimal:2',
            'admin_proceed_progress' => 'array',
            'semakan_count' => 'integer',
            'withdrawal_requested_at' => 'datetime',
            'withdrawal_resolved_at' => 'datetime',
            'hq_approved_at' => 'datetime',
            'hq_jrp_checklist' => 'array',
            'negeri_draft_acknowledgements' => 'array',
            'hq_draft_acknowledgements' => 'array',
            'negeri_mati_setem_acknowledgements' => 'array',
            'hq_mati_setem_acknowledgements' => 'array',
            'superseded_at' => 'datetime',
        ];
    }

    public function premise(): BelongsTo
    {
        return $this->belongsTo(Premise::class, 'premise_id');
    }

    public function parentContract(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_contract_id');
    }

    public function followUpApplications(): HasMany
    {
        return $this->hasMany(self::class, 'parent_contract_id');
    }

    public function followUpHasBeenSentToHq(): bool
    {
        $submitted = self::workflowsSentToHeadquarters();

        if ($this->relationLoaded('followUpApplications')) {
            return $this->followUpApplications->contains(
                fn (self $followUp): bool => in_array($followUp->workflow_tahap, $submitted, true)
            );
        }

        return $this->followUpApplications()
            ->whereIn('workflow_tahap', $submitted)
            ->exists();
    }

    /**
     * @return HasMany<ContractExpiryReminderSend, $this>
     */
    public function expiryReminderSends(): HasMany
    {
        return $this->hasMany(ContractExpiryReminderSend::class, 'rental_contract_id');
    }

    public function supersededByContract(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_contract_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function adminNegeriUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_negeri_user_id');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by_user_id');
    }

    public function withdrawalRequestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawal_requested_by_user_id');
    }

    public function withdrawalResolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawal_resolved_by_user_id');
    }

    public function notificationViews(): HasMany
    {
        return $this->hasMany(RentalContractNotificationView::class);
    }

    public function isUnseenBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->relationLoaded('notificationViews')) {
            return $this->notificationViews
                ->where('user_id', $user->id)
                ->isEmpty();
        }

        return ! $this->notificationViews()->where('user_id', $user->id)->exists();
    }

    /**
     * Prefer unseen (new) rows first, then most recently updated.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOrderForUserList(Builder $query, User $user, string $recencyColumn = 'updated_at'): Builder
    {
        $contractTable = $query->getModel()->getTable();
        $notificationTable = (new RentalContractNotificationView)->getTable();

        return $query
            ->orderByRaw(
                "(select count(*) from {$notificationTable} where {$notificationTable}.rental_contract_id = {$contractTable}.id and {$notificationTable}.user_id = ?) asc",
                [$user->id]
            )
            ->orderByDesc($recencyColumn)
            ->orderByDesc("{$contractTable}.id");
    }

    public function displayNamaPtj(): string
    {
        if (filled($this->premise?->nama_ptj)) {
            return (string) $this->premise->nama_ptj;
        }

        return '–';
    }

    public function displayPusatTanggungjawab(): ?string
    {
        if (! filled($this->premise?->nama_ptj)) {
            return null;
        }

        return (string) $this->premise->nama_ptj;
    }

    public function displayPremisePtjName(): string
    {
        if (filled($this->premise?->nama_ptj)) {
            return (string) $this->premise->nama_ptj;
        }

        return '–';
    }

    public function displayAdminNegeriName(): string
    {
        if (filled($this->adminNegeriUser?->name)) {
            return (string) $this->adminNegeriUser->name;
        }

        return '–';
    }

    public function displayPemohonName(): string
    {
        $user = $this->submittedBy ?? $this->adminNegeriUser;

        if ($user === null || ! filled($user->name)) {
            return '–';
        }

        return (string) $user->name;
    }

    /**
     * @return array{tindakan: ?string, rumusan_status: ?string}
     */
    public function applicationFormNotes(): array
    {
        $catatan = (string) ($this->catatan_hq ?? '');
        $tindakan = null;
        $rumusan = null;

        if (preg_match('/^Tindakan: (.+)$/m', $catatan, $matches)) {
            $tindakan = trim($matches[1]);
        }

        if (preg_match('/^Rumusan: (.+)$/m', $catatan, $matches)) {
            $rumusan = trim($matches[1]);
        }

        return [
            'tindakan' => $tindakan,
            'rumusan_status' => $rumusan,
        ];
    }

    public function processLogs(): HasMany
    {
        return $this->hasMany(ProcessLog::class, 'contract_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ContractDocument::class, 'contract_id');
    }

    public function isPendingProceed(): bool
    {
        return $this->workflow_tahap === self::WORKFLOW_MENUNGGU_PROCEED_NEGERI;
    }

    public function isProceedComplete(): bool
    {
        return AdminProceedSteps::allCompleted($this);
    }

    public function isReadyToSendToHq(): bool
    {
        return $this->isPendingProceed()
            && $this->isProceedComplete()
            && $this->hasRequiredFollowUpRemark();
    }

    /**
     * Whether the "Hantar ke Ibu Pejabat" action should appear in the list.
     * Follow-up applications (pindah/lanjutan) always show the button while
     * pending proceed; validation runs when the admin clicks submit.
     */
    public function showsSubmitToAdminHqButton(): bool
    {
        if (! $this->isPendingProceed()) {
            return false;
        }

        if ($this->isFollowUpApplication()) {
            return true;
        }

        return $this->isProceedComplete();
    }

    public function hasRequiredFollowUpRemark(): bool
    {
        if (! $this->isFollowUpApplication()) {
            return true;
        }

        return filled(trim((string) ($this->remark ?? '')));
    }

    public function isAwaitingFollowUpRemark(): bool
    {
        return $this->isPendingProceed()
            && $this->isProceedComplete()
            && $this->isFollowUpApplication()
            && ! $this->hasRequiredFollowUpRemark();
    }

    public function isPendingHqReview(): bool
    {
        return $this->workflow_tahap === self::WORKFLOW_MENUNGGU_SEMAKAN_HQ;
    }

    public function isPenyediaanDrafPerjanjian(): bool
    {
        return $this->workflow_tahap === self::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN;
    }

    public function isSemakanPuu(): bool
    {
        return $this->workflow_tahap === self::WORKFLOW_SEMAKAN_PUU;
    }

    public function isPindaanBerdasarkanPuu(): bool
    {
        return $this->workflow_tahap === self::WORKFLOW_PINDAAN_BERDASARKAN_PUU;
    }

    public function canUploadDraftAgreement(): bool
    {
        return $this->isPenyediaanDrafPerjanjian();
    }

    public function isAwaitingHqPindaanCompletion(): bool
    {
        return in_array($this->workflow_tahap, self::hqPindaanCompletionWorkflows(), true);
    }

    public function isInDraftAgreementStage(): bool
    {
        return in_array($this->workflow_tahap, self::draftAgreementWorkflows(), true);
    }

    public function isAwaitingHqDraftAction(): bool
    {
        return in_array($this->workflow_tahap, self::hqDraftActionWorkflows(), true);
    }

    public function isDrafPerjanjianLulus(): bool
    {
        return $this->workflow_tahap === self::WORKFLOW_DRAF_PERJANJIAN_LULUS;
    }

    public function isDrafDikembalikanHq(): bool
    {
        return $this->workflow_tahap === self::WORKFLOW_DRAF_DIKEMBALIKAN_HQ;
    }

    public function isMatiSetem(): bool
    {
        return $this->workflow_tahap === self::WORKFLOW_MATI_SETEM;
    }

    public function isAwaitingHqMatiSetemConfirmation(): bool
    {
        return $this->workflow_tahap === self::WORKFLOW_PENGESAHAN_IBU_PEJABAT;
    }

    public function semakanLabel(): string
    {
        return 'Semakan PUU '.max(1, (int) $this->semakan_count);
    }

    public function penyediaanDrafStatusLabel(): string
    {
        return (int) $this->semakan_count > 0
            ? self::KUIRI_PUU_STATUS_LABEL
            : 'Penyediaan Draf Perjanjian';
    }

    /**
     * Zero-based index of the current stage within the draft-agreement lifecycle.
     */
    public function draftAgreementCurrentStepIndex(): int
    {
        return match (true) {
            $this->isHqApproved() => 7,
            $this->isMatiSetem(), $this->isAwaitingHqMatiSetemConfirmation() => 6,
            $this->isDrafDikembalikanHq() => 5,
            $this->isDrafPerjanjianLulus() => 4,
            $this->isPindaanBerdasarkanPuu(), $this->isSemakanPuu() => 3,
            $this->isPenyediaanDrafPerjanjian() => 2,
            $this->isPendingHqReview() => 1,
            default => 0,
        };
    }

    /**
     * Ordered lifecycle steps used by the review page progress stepper.
     *
     * @return list<array{label: string, description: string, state: string}>
     */
    public function draftAgreementProgressSteps(): array
    {
        $currentIndex = $this->draftAgreementCurrentStepIndex();

        $puuDescription = match (true) {
            $this->isPindaanBerdasarkanPuu() => 'Pindaan mengikut ulasan PUU',
            $this->isSemakanPuu() => 'Semakan PUU',
            default => 'Semakan oleh PUU',
        };

        $drafLulusDescription = $this->isDrafPerjanjianLulus()
            ? 'Selesai'
            : 'Draf perjanjian diluluskan';

        $steps = [
            ['label' => 'Permohonan Baru', 'description' => 'Butiran permohonan'],
            ['label' => 'Semakan Ibu Pejabat', 'description' => 'Pengesahan permohonan'],
            ['label' => 'Penyediaan Draf', 'description' => 'Penyediaan draf perjanjian'],
            ['label' => 'Dalam tindakan PUU', 'description' => $puuDescription],
            ['label' => 'Draf Lulus', 'description' => $drafLulusDescription],
            ['label' => 'Pengesahan & Tandatangan', 'description' => 'Dokumen ditandatangani'],
            ['label' => 'Mati Setem', 'description' => 'Setem dimatikan'],
            ['label' => 'Selesai', 'description' => 'Kontrak sewaan'],
        ];

        foreach ($steps as $index => $step) {
            $steps[$index]['state'] = match (true) {
                $index < $currentIndex => 'completed',
                $index === $currentIndex => 'current',
                default => 'upcoming',
            };
        }

        return $steps;
    }

    public function hasPendingWithdrawalRequest(): bool
    {
        return $this->withdrawal_status === self::WITHDRAWAL_PENDING;
    }

    public function hasRejectedWithdrawalRequest(): bool
    {
        return $this->withdrawal_status === self::WITHDRAWAL_REJECTED;
    }

    public function canRequestWithdrawal(): bool
    {
        return $this->isPendingHqReview()
            && ! $this->hasPendingWithdrawalRequest();
    }

    public function canBeDeletedByAdminNegeri(): bool
    {
        return ! $this->isPendingHqReview()
            && ! $this->hasPendingWithdrawalRequest()
            && ! $this->isInDraftAgreementStage();
    }

    public function isPendingAdminReview(): bool
    {
        return $this->workflow_tahap === self::WORKFLOW_MENUNGGU_SEMAKAN_NEGERI;
    }

    public function isFollowUpApplication(): bool
    {
        return $this->parent_contract_id !== null;
    }

    public function isPindah(): bool
    {
        return $this->kategori_permohonan === ApplicationCategories::PINDAH;
    }

    public function isLanjutan(): bool
    {
        return $this->kategori_permohonan === ApplicationCategories::LANJUTAN;
    }

    public function isSuperseded(): bool
    {
        return $this->superseded_at !== null;
    }

    /**
     * Whether an unresolved pindah/lanjutan application already exists for this
     * contract, to prevent starting a duplicate follow-up.
     */
    public function hasPendingFollowUp(): bool
    {
        return $this->pendingFollowUp() !== null;
    }

    public function pendingFollowUp(): ?self
    {
        if ($this->relationLoaded('followUpApplications')) {
            return $this->followUpApplications->first();
        }

        return $this->followUpApplications()->first();
    }

    public function pendingFollowUpInProgressLabel(): string
    {
        return $this->pendingFollowUp()?->followUpInProgressStatusLabel()
            ?? 'Dalam Tindakan Lanjutan/Pindah';
    }

    public function followUpInProgressStatusLabel(): string
    {
        return match ($this->kategori_permohonan) {
            ApplicationCategories::LANJUTAN => 'Dalam Tindakan Lanjutan',
            ApplicationCategories::PINDAH => 'Dalam Tindakan Pindah',
            default => 'Dalam Tindakan Lanjutan/Pindah',
        };
    }

    public function followUpWorkspaceUrl(): string
    {
        if ($this->isPendingProceed()) {
            return route('application.edit', $this);
        }

        if ($this->isHqApproved()) {
            return route('kontrak-sewaan.show', $this);
        }

        return route('status-permohonan.review', $this);
    }

    public function parentRent(): ?float
    {
        $parentRent = $this->parentContract?->kadar_sewa_bulanan;

        return $parentRent === null ? null : (float) $parentRent;
    }

    public function rentDifferenceFromParent(): ?float
    {
        $parentRent = $this->parentRent();

        if ($parentRent === null) {
            return null;
        }

        return (float) $this->kadar_sewa_bulanan - $parentRent;
    }

    /**
     * @return 'below'|'above'|null
     */
    public function rentDifferenceBand(): ?string
    {
        $difference = $this->rentDifferenceFromParent();

        if ($difference === null) {
            return null;
        }

        return abs($difference) < self::RENT_DIFFERENCE_THRESHOLD ? 'below' : 'above';
    }

    public function rentDifferenceBandLabel(): ?string
    {
        return match ($this->rentDifferenceBand()) {
            'below' => 'Perbezaan < RM500',
            'above' => 'Perbezaan ≥ RM500',
            default => null,
        };
    }

    /**
     * @return 'baru'|'sedia_hq'|'menunggu_hq'|'semakan'|'lain'
     */
    public function adminListStatus(): string
    {
        if ($this->isReadyToSendToHq()) {
            return 'sedia_hq';
        }

        if ($this->isPendingProceed()) {
            return 'baru';
        }

        if ($this->isPendingAdminReview()) {
            return 'semakan';
        }

        if ($this->isPendingHqReview()) {
            return 'menunggu_hq';
        }

        return 'lain';
    }

    public function adminListRowClasses(?User $viewer = null): string
    {
        $unseenClass = $viewer && $this->isUnseenBy($viewer) ? ' glass-row-unseen' : '';

        if ($this->isReadyToSendToHq()) {
            return 'glass-row-ready-hq'.$unseenClass;
        }

        if ($this->isPendingProceed()) {
            return 'glass-row-pending'.$unseenClass;
        }

        if ($this->isPendingHqReview()) {
            return ($this->hasPendingWithdrawalRequest()
                ? 'glass-row-withdrawal-pending'
                : 'glass-row-hq-review').$unseenClass;
        }

        return 'glass-row-neutral'.$unseenClass;
    }

    public function adminListProgressPercentClass(): string
    {
        $progressPercent = $this->overallProgressPercent();

        if ($progressPercent >= 100) {
            return 'font-medium text-emerald-700';
        }

        if ($this->isPendingHqReview() || $this->isInDraftAgreementStage()) {
            return 'font-medium text-indigo-700';
        }

        if ($progressPercent > 0) {
            return 'font-medium text-amber-700';
        }

        return 'font-medium text-slate-700';
    }

    public function adminListProgressBarFillClass(): string
    {
        $progressPercent = $this->overallProgressPercent();

        if ($progressPercent >= 100) {
            return 'glass-progress-fill-emerald';
        }

        if ($this->isPendingHqReview() || $this->isInDraftAgreementStage()) {
            return 'glass-progress-fill-indigo';
        }

        if ($progressPercent > 0) {
            return 'glass-progress-fill-amber';
        }

        return '';
    }

    public function adminListProgressWidthPercent(): int
    {
        return $this->overallProgressPercent();
    }

    /**
     * Overall application progress across the full lifecycle (not just negeri proceed steps).
     */
    public function overallProgressPercent(): int
    {
        $totalSteps = count($this->draftAgreementProgressSteps());
        $maxIndex = max(1, $totalSteps - 1);
        $currentIndex = $this->draftAgreementCurrentStepIndex();

        if ($this->isHqApproved() || $currentIndex >= $maxIndex) {
            return 100;
        }

        $segmentSize = 100 / $maxIndex;

        if ($currentIndex === 0) {
            $proceedPercent = $this->isReadyToSendToHq()
                ? 100
                : min(100, $this->proceedProgressPercent());

            return (int) round(($proceedPercent / 100) * $segmentSize);
        }

        return (int) round(($currentIndex / $maxIndex) * 100);
    }

    public function applicationStatusLabel(?User $viewer = null): string
    {
        if ($this->hasPendingWithdrawalRequest()) {
            return $viewer?->isAdminHq() === true
                ? 'Negeri memohon untuk tarik semula'
                : 'Menunggu kelulusan tarik semula';
        }

        if ($this->hasRejectedWithdrawalRequest() && $this->isPendingHqReview()) {
            return 'Permohonan tarik semula ditolak';
        }

        if ($this->isFollowUpApplication() && $this->isPendingProceed()) {
            return $this->followUpInProgressStatusLabel();
        }

        if ($this->isReadyToSendToHq()) {
            return 'Permohonan sedia untuk dihantar ke Ibu Pejabat';
        }

        return match ($this->workflow_tahap) {
            self::WORKFLOW_MENUNGGU_PROCEED_NEGERI => 'Menunggu langkah tindakan',
            self::WORKFLOW_MENUNGGU_SEMAKAN_HQ => HqJrpChecklist::pendingHqReviewStatusLabel($this),
            self::WORKFLOW_MENUNGGU_SEMAKAN_NEGERI => 'Menunggu semakan pentadbir negeri',
            self::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN => $this->penyediaanDrafStatusLabel(),
            self::WORKFLOW_SEMAKAN_PUU => 'Semakan PUU',
            self::WORKFLOW_PINDAAN_BERDASARKAN_PUU => self::KUIRI_PUU_STATUS_LABEL,
            self::WORKFLOW_DRAF_PERJANJIAN_LULUS => self::DRAF_LULUS_STATUS_LABEL,
            self::WORKFLOW_DRAF_DIKEMBALIKAN_HQ => self::DRAF_DIKEMBALIKAN_HQ_STATUS_LABEL,
            self::WORKFLOW_MATI_SETEM => 'Menunggu Mati Setem',
            self::WORKFLOW_PENGESAHAN_IBU_PEJABAT => 'Menunggu pengesahan Ibu Pejabat',
            default => match ($this->status_aktif) {
                'aktif' => 'Aktif',
                'tamat_tempoh' => 'Tamat tempoh',
                'dalam_proses' => 'Dalam proses',
                'batal' => 'Batal',
                default => ucwords(str_replace('_', ' ', (string) $this->status_aktif)),
            },
        };
    }

    public function applicationStatusBadgeClass(): string
    {
        if ($this->hasPendingWithdrawalRequest()) {
            return 'glass-status-badge glass-status-badge--withdrawal';
        }

        if ($this->hasRejectedWithdrawalRequest() && $this->isPendingHqReview()) {
            return 'glass-status-badge glass-status-badge--withdrawal-rejected';
        }

        if ($this->isReadyToSendToHq()) {
            return 'glass-status-badge glass-status-badge--ready';
        }

        if ($this->isFollowUpApplication() && $this->isPendingProceed()) {
            return 'glass-status-badge glass-status-badge--pending';
        }

        if ($this->isPendingProceed()) {
            return 'glass-status-badge glass-status-badge--pending';
        }

        if ($this->isPendingHqReview()) {
            return 'glass-status-badge glass-status-badge--hq-review';
        }

        if ($this->isInDraftAgreementStage()) {
            return 'glass-status-badge glass-status-badge--hq-review';
        }

        return 'glass-status-badge';
    }

    public function usesPlaceholderContractDates(): bool
    {
        return $this->tarikh_mula?->toDateString() === self::PLACEHOLDER_CONTRACT_DATE;
    }

    public function proceedProgressPercent(): int
    {
        return AdminProceedSteps::progressSummary($this)['progressPercent'];
    }

    public function workflowLabel(): string
    {
        return match ($this->workflow_tahap) {
            self::WORKFLOW_MENUNGGU_PROCEED_NEGERI => $this->isProceedComplete()
                ? 'Permohonan sedia untuk dihantar ke Ibu Pejabat'
                : 'Menunggu langkah tindakan pentadbir negeri',
            self::WORKFLOW_MENUNGGU_SEMAKAN_HQ => 'Menunggu semakan Ibu Pejabat',
            self::WORKFLOW_MENUNGGU_SEMAKAN_NEGERI => 'Menunggu semakan pentadbir negeri',
            self::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN => $this->penyediaanDrafStatusLabel(),
            self::WORKFLOW_SEMAKAN_PUU => 'Semakan PUU',
            self::WORKFLOW_PINDAAN_BERDASARKAN_PUU => self::KUIRI_PUU_STATUS_LABEL,
            self::WORKFLOW_DRAF_PERJANJIAN_LULUS => self::DRAF_LULUS_STATUS_LABEL,
            self::WORKFLOW_DRAF_DIKEMBALIKAN_HQ => self::DRAF_DIKEMBALIKAN_HQ_STATUS_LABEL,
            self::WORKFLOW_MATI_SETEM => 'Menunggu Mati Setem',
            self::WORKFLOW_PENGESAHAN_IBU_PEJABAT => 'Menunggu pengesahan Ibu Pejabat',
            default => $this->workflow_tahap ?? '–',
        };
    }

    public function getTempohBulanAttribute(): int
    {
        return $this->tarikh_mula && $this->tarikh_tamat && ! $this->usesPlaceholderContractDates()
            ? (int) $this->tarikh_mula->diffInMonths($this->tarikh_tamat)
            : 0;
    }

    public function getBakiBulanAttribute(): ?int
    {
        if (! $this->tarikh_tamat || $this->usesPlaceholderContractDates()) {
            return null;
        }
        $today = Carbon::today();
        if ($this->tarikh_tamat->isPast()) {
            return (int) $this->tarikh_tamat->diffInMonths($today, false);
        }

        return (int) $today->diffInMonths($this->tarikh_tamat, false);
    }

    public function getBakiHariAttribute(): ?int
    {
        if (! $this->tarikh_tamat || $this->usesPlaceholderContractDates()) {
            return null;
        }

        return (int) Carbon::today()->diffInDays($this->tarikh_tamat, false);
    }

    public function isExpiringWithinEightMonths(): bool
    {
        $bakiHari = $this->baki_hari;

        return $bakiHari !== null && $bakiHari >= 0 && $bakiHari <= 240;
    }

    public function isExpired(): bool
    {
        $end = $this->contractEndDate();

        return $end !== null && $end->startOfDay()->lt(Carbon::today());
    }

    public function contractStartDate(): ?Carbon
    {
        if ($this->tarikh_mula && ! $this->usesPlaceholderContractDates()) {
            return $this->tarikh_mula;
        }

        return $this->tarikh_mula_tawaran;
    }

    public function contractEndDate(): ?Carbon
    {
        if ($this->tarikh_tamat && ! $this->usesPlaceholderContractDates()) {
            return $this->tarikh_tamat;
        }

        return $this->sah_sehingga;
    }

    public function contractPeriodLabel(): string
    {
        if (! $this->usesPlaceholderContractDates()) {
            $months = $this->tempoh_bulan;

            if ($months > 0) {
                return $months.' bulan';
            }

            if ($this->tarikh_mula && $this->tarikh_tamat) {
                return $this->tarikh_mula->format('d/m/Y').' – '.$this->tarikh_tamat->format('d/m/Y');
            }
        }

        if ($this->tarikh_mula_tawaran && $this->sah_sehingga) {
            return $this->tarikh_mula_tawaran->format('d/m/Y').' – '.$this->sah_sehingga->format('d/m/Y');
        }

        if ($this->sah_sehingga) {
            return $this->sah_sehingga->format('d/m/Y');
        }

        return '–';
    }

    public function contractRemainderLabel(): string
    {
        $end = $this->contractEndDate()?->copy()->startOfDay();

        if ($end === null) {
            return '–';
        }

        $today = Carbon::today();

        if ($end->lt($today)) {
            return 'Tamat tempoh ('.(int) $end->diffInDays($today).' hari lalu)';
        }

        if ($end->equalTo($today)) {
            return 'Tamat hari ini';
        }

        $months = (int) $today->diffInMonths($end, false);
        $days = (int) $today->copy()->addMonths(max($months, 0))->diffInDays($end, false);
        $parts = [];

        if ($months > 0) {
            $parts[] = $months.' bulan';
        }

        if ($days > 0) {
            $parts[] = $days.' hari';
        }

        return $parts === [] ? 'Tamat hari ini' : implode(' ', $parts);
    }

    public function daysUntilContractEndLabel(): string
    {
        $end = $this->contractEndDate();

        if (! $end) {
            return '–';
        }

        $days = (int) Carbon::today()->diffInDays($end, false);

        if ($days < 0) {
            return 'Tamat tempoh ('.abs($days).' hari lalu)';
        }

        if ($days === 0) {
            return 'Tamat hari ini';
        }

        return $days.' hari lagi';
    }

    public function daysUntilContractEnd(): ?int
    {
        $end = $this->contractEndDate();

        if (! $end) {
            return null;
        }

        return (int) Carbon::today()->diffInDays($end, false);
    }

    public function isContractEndWithinThreeMonths(): bool
    {
        $days = $this->daysUntilContractEnd();

        return $days !== null && $days < self::REMINDER_THREE_MONTH_DAYS;
    }

    public function isContractEndWithinEightMonths(): bool
    {
        $days = $this->daysUntilContractEnd();

        return $days !== null && $days >= 0 && $days < self::REMINDER_EIGHT_MONTH_DAYS;
    }

    public function isDueForEightMonthReminder(): bool
    {
        $days = $this->daysUntilContractEnd();

        return $days !== null
            && $days > self::REMINDER_FIVE_MONTH_DAYS
            && $days < self::REMINDER_EIGHT_MONTH_DAYS;
    }

    public function isDueForFiveMonthFirmReminder(): bool
    {
        $days = $this->daysUntilContractEnd();

        return $days !== null
            && $days > self::REMINDER_THREE_MONTH_DAYS
            && $days <= self::REMINDER_FIVE_MONTH_DAYS;
    }

    public function isDueForThreeMonthWarning(): bool
    {
        $days = $this->daysUntilContractEnd();

        return $days !== null
            && $days >= 0
            && $days <= self::REMINDER_THREE_MONTH_DAYS;
    }
}
