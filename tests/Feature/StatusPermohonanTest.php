<?php

use App\Mail\ApplicationApprovedByHqNotification;
use App\Mail\ApplicationSubmittedToAdminNegeriNotification;
use App\Mail\ApplicationSubmittedToHqNotification;
use App\Models\ContractDocument;
use App\Models\EmelJawatan;
use App\Models\Premise;
use App\Models\RentalContract;
use App\Models\User;
use App\Support\AdminProceedSteps;
use App\Support\ApplicationCategories;
use App\Support\HqDraftAcknowledgements;
use App\Support\HqJrpChecklist;
use App\Support\HqMatiSetemAcknowledgements;
use App\Support\StatusTindakan;
use App\Support\UploadLimits;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

uses(RefreshDatabase::class);

function puuAmendmentPdf(string $name = 'pindaan-puu.pdf', int $kilobytes = 100): UploadedFile
{
    return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
}

function createStatusListContract(
    string $negeri = 'Johor',
    string $workflow = RentalContract::WORKFLOW_MENUNGGU_PROCEED_NEGERI,
    ?User $submittedBy = null,
): RentalContract {
    $premise = Premise::query()->create([
        'nama_ptj' => 'Premis Status',
        'negeri' => $negeri,
        'daerah' => $negeri,
        'alamat_penuh' => 'Alamat',
        'nama_pemilik' => 'Pemilik',
    ]);

    return RentalContract::query()->create([
        'premise_id' => $premise->id,
        'submitted_by_user_id' => $submittedBy?->id,
        'tarikh_mula' => RentalContract::PLACEHOLDER_CONTRACT_DATE,
        'tarikh_tamat' => RentalContract::PLACEHOLDER_CONTRACT_DATE,
        'kadar_sewa_bulanan' => 0,
        'status_aktif' => 'dalam_proses',
        'workflow_tahap' => $workflow,
        'kategori_permohonan' => ApplicationCategories::BARU,
    ]);
}

function attachStatusParentRent(RentalContract $contract, float $parentRent, float $childRent): void
{
    $parent = RentalContract::query()->create([
        'premise_id' => $contract->premise_id,
        'tarikh_mula' => RentalContract::PLACEHOLDER_CONTRACT_DATE,
        'tarikh_tamat' => RentalContract::PLACEHOLDER_CONTRACT_DATE,
        'kadar_sewa_bulanan' => $parentRent,
        'status_aktif' => 'aktif',
        'kategori_permohonan' => ApplicationCategories::BARU,
    ]);

    $contract->update([
        'parent_contract_id' => $parent->id,
        'kadar_sewa_bulanan' => $childRent,
    ]);
}

test('admin negeri can delete permohonan in their negeri from status list', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor');

    $this->actingAs($admin)
        ->delete(route('status-permohonan.destroy', $contract), [
            'delete_reason' => 'Permohonan dibuat secara tidak sengaja dan perlu dibatalkan.',
        ])
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    expect(RentalContract::query()->count())->toBe(0)
        ->and(RentalContract::withTrashed()->count())->toBe(1)
        ->and(Premise::query()->count())->toBe(1);

    $deleted = RentalContract::withTrashed()->first();
    expect($deleted->delete_reason)->toBe('Permohonan dibuat secara tidak sengaja dan perlu dibatalkan.')
        ->and($deleted->deleted_by_user_id)->toBe($admin->id);
});

test('admin negeri must provide delete reason when deleting permohonan', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor');

    $this->actingAs($admin)
        ->from(route('status-permohonan.index'))
        ->delete(route('status-permohonan.destroy', $contract), [
            'delete_reason' => 'pendek',
        ])
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHasErrors('delete_reason');

    expect(RentalContract::query()->count())->toBe(1);
});

test('admin hq can view deleted permohonan in history tab', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor', 'name' => 'Admin Johor']);
    $hqAdmin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor');
    $contract->premise->update(['nama_ptj' => 'Premis Sejarah Ibu Pejabat']);

    $this->actingAs($negeriAdmin)
        ->delete(route('status-permohonan.destroy', $contract), [
            'delete_reason' => 'Maklumat premis tidak tepat dan perlu diisi semula.',
        ]);

    $this->actingAs($hqAdmin)
        ->get(route('status-permohonan.index', ['tab' => 'history']))
        ->assertSuccessful()
        ->assertSee('Sejarah')
        ->assertSee('Premis Sejarah Ibu Pejabat')
        ->assertSee('Maklumat premis tidak tepat dan perlu diisi semula.')
        ->assertSee('Admin Johor');
});

test('admin negeri cannot delete permohonan after sent to hq', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->delete(route('status-permohonan.destroy', $contract), [
            'delete_reason' => 'Cuba padam selepas dihantar ke Ibu Pejabat.',
        ])
        ->assertForbidden();

    expect(RentalContract::query()->count())->toBe(1);
});

test('admin negeri can request withdrawal for hq submitted permohonan', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->post(route('status-permohonan.request-withdrawal', $contract), [
            'withdrawal_reason' => 'Maklumat premis perlu dikemaskini sebelum semakan Ibu Pejabat.',
        ])
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    $contract->refresh();

    expect($contract->withdrawal_status)->toBe(RentalContract::WITHDRAWAL_PENDING)
        ->and($contract->withdrawal_reason)->toBe('Maklumat premis perlu dikemaskini sebelum semakan Ibu Pejabat.')
        ->and($contract->withdrawal_requested_by_user_id)->toBe($admin->id)
        ->and($contract->workflow_tahap)->toBe(RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
});

test('admin hq can approve withdrawal request and return permohonan to negeri', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $hqAdmin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($negeriAdmin)
        ->post(route('status-permohonan.request-withdrawal', $contract), [
            'withdrawal_reason' => 'Maklumat premis perlu dikemaskini sebelum semakan Ibu Pejabat.',
        ]);

    $this->actingAs($hqAdmin)
        ->post(route('status-permohonan.resolve-withdrawal', $contract), [
            'decision' => 'approve',
        ])
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    $contract->refresh();

    expect($contract->workflow_tahap)->toBe(RentalContract::WORKFLOW_MENUNGGU_PROCEED_NEGERI)
        ->and($contract->withdrawal_status)->toBe(RentalContract::WITHDRAWAL_APPROVED)
        ->and($contract->withdrawal_resolved_by_user_id)->toBe($hqAdmin->id);
});

test('admin hq can reject withdrawal request', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $hqAdmin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($negeriAdmin)
        ->post(route('status-permohonan.request-withdrawal', $contract), [
            'withdrawal_reason' => 'Maklumat premis perlu dikemaskini sebelum semakan Ibu Pejabat.',
        ]);

    $this->actingAs($hqAdmin)
        ->post(route('status-permohonan.resolve-withdrawal', $contract), [
            'decision' => 'reject',
        ])
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    $contract->refresh();

    expect($contract->workflow_tahap)->toBe(RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ)
        ->and($contract->withdrawal_status)->toBe(RentalContract::WITHDRAWAL_REJECTED);
});

test('admin hq cannot approve permohonan while withdrawal is pending', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $hqAdmin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($negeriAdmin)
        ->post(route('status-permohonan.request-withdrawal', $contract), [
            'withdrawal_reason' => 'Maklumat premis perlu dikemaskini sebelum semakan Ibu Pejabat.',
        ]);

    $this->actingAs($hqAdmin)
        ->post(route('status-permohonan.approve', $contract), hqJrpChecklistFor($contract))
        ->assertForbidden();
});

test('admin hq sees withdrawal notification icon on pending withdrawal permohonan', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor', 'name' => 'Admin Johor Tarik']);
    $hqAdmin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $contract->update(['admin_negeri_user_id' => $negeriAdmin->id]);

    $this->actingAs($negeriAdmin)
        ->post(route('status-permohonan.request-withdrawal', $contract), [
            'withdrawal_reason' => 'Maklumat premis perlu dikemaskini sebelum semakan Ibu Pejabat.',
        ]);

    $this->actingAs($hqAdmin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee('Admin Johor Tarik')
        ->assertSee('Negeri memohon untuk tarik semula')
        ->assertDontSee('Menunggu kelulusan tarik semula')
        ->assertSee('Lihat Permohonan')
        ->assertSee(route('status-permohonan.review', $contract, false))
        ->assertSee(route('status-permohonan.resolve-withdrawal', $contract, false));

    $this->actingAs($hqAdmin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('Permohonan Tarik Semula')
        ->assertSee('Maklumat premis perlu dikemaskini sebelum semakan Ibu Pejabat.')
        ->assertSee('Luluskan Tarik Semula')
        ->assertSee('Tolak Tarik Semula')
        ->assertDontSee('Sahkan Permohonan');
});

test('admin negeri sees menunggu kelulusan tarik semula label for own withdrawal request', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($negeriAdmin)
        ->post(route('status-permohonan.request-withdrawal', $contract), [
            'withdrawal_reason' => 'Maklumat premis perlu dikemaskini sebelum semakan Ibu Pejabat.',
        ]);

    $this->actingAs($negeriAdmin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee('Menunggu kelulusan tarik semula')
        ->assertDontSee('Negeri memohon untuk tarik semula');
});

test('status permohonan sync endpoint returns fingerprint for admin hq', function () {
    $hqAdmin = User::factory()->create(['role' => 'admin_hq']);
    createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($hqAdmin)
        ->getJson(route('status-permohonan.sync'))
        ->assertSuccessful()
        ->assertJsonStructure(['fingerprint']);
});

test('status permohonan sync fingerprint changes after withdrawal request', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $hqAdmin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $before = $this->actingAs($hqAdmin)
        ->getJson(route('status-permohonan.sync'))
        ->assertSuccessful()
        ->json('fingerprint');

    $this->actingAs($negeriAdmin)
        ->post(route('status-permohonan.request-withdrawal', $contract), [
            'withdrawal_reason' => 'Maklumat premis perlu dikemaskini sebelum semakan Ibu Pejabat.',
        ]);

    $after = $this->actingAs($hqAdmin)
        ->getJson(route('status-permohonan.sync'))
        ->assertSuccessful()
        ->json('fingerprint');

    expect($after)->not->toBe($before);
});

test('status permohonan index includes realtime sync metadata', function () {
    $hqAdmin = User::factory()->create(['role' => 'admin_hq']);

    $this->actingAs($hqAdmin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee('data-sync-url="'.route('status-permohonan.sync').'"', false);
});

test('guest cannot access status permohonan sync endpoint', function () {
    $this->getJson(route('status-permohonan.sync'))
        ->assertUnauthorized();
});

test('admin negeri cannot delete permohonan from other negeri', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Selangor');

    $this->actingAs($admin)
        ->delete(route('status-permohonan.destroy', $contract))
        ->assertNotFound();

    expect(RentalContract::query()->count())->toBe(1);
});

test('admin hq cannot delete submitted permohonan from status list', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->delete(route('status-permohonan.destroy', $contract))
        ->assertForbidden();

    expect(RentalContract::query()->count())->toBe(1);
});

test('admin hq sees senarai permohonan with semak and sahkan actions', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee('Senarai Permohonan')
        ->assertSee(route('status-permohonan.review', $contract, false))
        ->assertDontSee('Muat Naik Dokumen')
        ->assertDontSee('Kemaskini Status');
});

test('admin hq can review application content', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $contract->premise->update(['nama_ptj' => 'Premis Semakan Ibu Pejabat']);
    $contract->update([
        'sah_sehingga' => now()->addMonths(3),
        'admin_proceed_progress' => [
            \App\Support\AdminProceedSteps::STEP_SURAT_NIAT => [
                'completed' => true,
                'confirmed_accurate' => true,
                'confirmed_promis' => true,
                'notes' => 'Surat niat telah dikeluarkan kepada pemilik.',
                'no_rujukan' => 'AADK/BKP/PB 200-3/02',
                'tarikh_surat' => '2026-01-15',
                'completed_at' => now()->toIso8601String(),
            ],
            \App\Support\AdminProceedSteps::STEP_SURAT_AGENSI => [
                'completed' => true,
                'confirmed_accurate' => true,
                'confirmed_promis' => true,
                'notes' => 'Surat agensi lengkap.',
                'no_rujukan' => 'AADK/AGENSI/01',
                'tarikh_surat' => '2026-01-20',
                'agencies' => collect(\App\Support\AdminProceedSteps::agencyKeys())
                    ->mapWithKeys(fn (string $key): array => [$key => true])
                    ->all(),
                'agency_dates' => collect(\App\Support\AdminProceedSteps::agenciesRequiringDate())
                    ->mapWithKeys(fn (string $key): array => [$key => '2026-01-15'])
                    ->all(),
            ],
        ],
    ]);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('Maklumat Asas')
        ->assertSee('Maklumat Premis & Pemilik', false)
        ->assertSee('Premis Semakan Ibu Pejabat')
        ->assertSee('Langkah Tindakan Pegawai Negeri')
        ->assertSee('Pengesahan Ibu Pejabat')
        ->assertSee('Surat niat telah dikeluarkan kepada pemilik.')
        ->assertSee('Surat agensi lengkap.')
        ->assertSee('No. Rujukan')
        ->assertSee('AADK/BKP/PB 200-3/02')
        ->assertSee('Tarikh Surat')
        ->assertSee('Saya mengesahkan surat niat telah dihantar ke pemilik premis')
        ->assertSee('Surat tawaran pemilik premis telah diterima dan dimuat naik ke PROMIS')
        ->assertSee('Saya mengesahkan maklumat ini tepat dan benar')
        ->assertSee('Maklumat ini telah dimuat naik ke dalam sistem PROMIS.')
        ->assertSee('Saya mengesahkan langkah ini telah selesai dilaksanakan.')
        ->assertSee('Jabatan Bomba dan Penyelamat Malaysia')
        ->assertDontSee('Mengemukakan Borang JRP kepada KDN untuk mendapatkan ulasan/kelulusan daripada agensi berikut')
        ->assertSee('Permohonan kepada Kementerian Kewangan (MOF) untuk permohonan Baru / Pindah / Pelanjutan dengan Kenaikan Sewa Lebih 10% @ minimum RM500')
        ->assertSee('Cawangan Pembangunan AADK menerima Kelulusan daripada MOF melalui KDN')
        ->assertSee('Cawangan Pembangunan AADK terima surat kelulusan daripada BPH');
});

test('admin hq can approve without ticking jrp checklist items', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->post(route('status-permohonan.approve', $contract), ['jrp_checklist' => []])
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN)
        ->and($contract->fresh()->hq_jrp_checklist[\App\Support\HqJrpChecklist::KP])->toBeFalse();
});

test('admin hq can approve with partial jrp checklist including mof', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->post(route('status-permohonan.approve', $contract), hqJrpChecklistFor($contract, withMofOrEpu: true))
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    $saved = $contract->fresh()->hq_jrp_checklist;

    expect($saved[\App\Support\HqJrpChecklist::MOF])->toBeTrue()
        ->and($saved[\App\Support\HqJrpChecklist::KP])->toBeFalse();
});

test('jrp normalize input preserves submitted values and records dates for items 4 to 7', function () {
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $normalized = \App\Support\HqJrpChecklist::normalizeInput([
        \App\Support\HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => '1',
        \App\Support\HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS => '1',
        \App\Support\HqJrpChecklist::AADK_SUBMIT_BPH => '1',
        \App\Support\HqJrpChecklist::AADK_RECEIVE_BPH_APPROVAL => '1',
        'dates' => [
            \App\Support\HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => '2026-07-16',
            \App\Support\HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS => '2026-07-16',
            \App\Support\HqJrpChecklist::AADK_SUBMIT_BPH => '2026-07-16',
            \App\Support\HqJrpChecklist::AADK_RECEIVE_BPH_APPROVAL => '2026-07-16',
        ],
    ], $contract);

    expect($normalized[\App\Support\HqJrpChecklist::KP])->toBeFalse()
        ->and($normalized[\App\Support\HqJrpChecklist::MOF])->toBeFalse()
        ->and($normalized[\App\Support\HqJrpChecklist::EPU])->toBeFalse()
        ->and($normalized[\App\Support\HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS])->toBeTrue()
        ->and($normalized[\App\Support\HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS])->toBeTrue()
        ->and($normalized['dates'][\App\Support\HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS])->toBe('2026-07-16')
        ->and($normalized['dates'][\App\Support\HqJrpChecklist::AADK_RECEIVE_BPH_APPROVAL])->toBe('2026-07-16')
        ->and($normalized['dates'][\App\Support\HqJrpChecklist::KP])->toBeNull()
        ->and($normalized['notes'][\App\Support\HqJrpChecklist::MOF])->toBeNull()
        ->and($normalized['notes'][\App\Support\HqJrpChecklist::EPU])->toBeNull();
});

test('hq review page shows date fields for checklist items 4 to 7', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $html = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->getContent();

    foreach (\App\Support\HqJrpChecklist::keysRequiringDate() as $key) {
        expect($html)->toContain('data-jrp-date-for="'.$key.'"')
            ->and($html)->toContain('name="jrp_checklist[dates]['.$key.']"');
    }

    expect($html)->toContain('data-jrp-date-for="kp"')
        ->and($html)->toContain('data-jrp-date-for="mof_negeri_budget_office"')
        ->and($html)->toContain('data-jrp-date-for="epu_jpm_planning"');
});

test('admin hq approval stores dates for checked jrp checklist items 4 to 7', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->post(route('status-permohonan.approve', $contract), hqJrpChecklistFor($contract))
        ->assertRedirect(route('status-permohonan.index'));

    $saved = $contract->fresh()->hq_jrp_checklist;

    expect($saved['dates'][\App\Support\HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS])->toBe('2026-07-16')
        ->and($saved['dates'][\App\Support\HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS])->toBe('2026-07-16')
        ->and($saved['dates'][\App\Support\HqJrpChecklist::AADK_SUBMIT_BPH])->toBe('2026-07-16')
        ->and($saved['dates'][\App\Support\HqJrpChecklist::AADK_RECEIVE_BPH_APPROVAL])->toBe('2026-07-16');
});

test('hq review page always shows all seven jrp checklist items', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $contract->update(['keluasan_mp' => 300, 'kategori_permohonan' => ApplicationCategories::LANJUTAN]);

    $response = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful();

    foreach (\App\Support\HqJrpChecklist::allKeys() as $key) {
        $response->assertSee(\App\Support\HqJrpChecklist::definitions()[$key], false);
    }

    expect(\App\Support\HqJrpChecklist::applicableKeys($contract))->toHaveCount(7);
});

test('hq review page places mof approval receipt directly below the mof application task', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $html = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->getContent();

    $definitions = \App\Support\HqJrpChecklist::definitions();
    $mofTask = strpos($html, $definitions[\App\Support\HqJrpChecklist::MOF]);
    $mofReceipt = strpos($html, $definitions[\App\Support\HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS]);
    $keTask = strpos($html, $definitions[\App\Support\HqJrpChecklist::EPU]);

    expect(\App\Support\HqJrpChecklist::allKeys()[2])->toBe(\App\Support\HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS)
        ->and($mofTask)->not->toBeFalse()
        ->and($mofReceipt)->toBeGreaterThan($mofTask)
        ->and($keTask)->toBeGreaterThan($mofReceipt);
});

test('hq review page auto ticks epu when keluasan exceeds 465 mps', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $contract->update(['keluasan_mp' => 500]);

    $html = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->getContent();

    preg_match('/<input\b[^>]*data-jrp-key="epu_jpm_planning"[^>]*>/', $html, $epuInput);
    preg_match('/<input\b[^>]*data-jrp-key="kp"[^>]*>/', $html, $kpInput);

    expect(\App\Support\HqJrpChecklist::requiresEpuCheckbox($contract))->toBeTrue()
        ->and($epuInput[0] ?? '')->toContain('checked')
        ->and($epuInput[0] ?? '')->not->toContain('data-jrp-locked="1"')
        ->and($kpInput[0] ?? '')->toContain('checked')
        ->and($kpInput[0] ?? '')->not->toContain('data-jrp-locked="1"');
});

test('hq review page auto ticks kelulusan pengurusan tertinggi for baru applications', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $contract->update(['keluasan_mp' => 465, 'kategori_permohonan' => ApplicationCategories::BARU]);

    $html = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->getContent();

    preg_match('/<input\b[^>]*data-jrp-key="epu_jpm_planning"[^>]*>/s', $html, $epuInput);
    preg_match('/<input\b[^>]*data-jrp-key="kp"[^>]*>/s', $html, $kpInput);

    expect(\App\Support\HqJrpChecklist::requiresEpuCheckbox($contract))->toBeFalse()
        ->and($epuInput[0] ?? '')->not->toContain('checked')
        ->and($epuInput[0] ?? '')->not->toContain('data-jrp-locked="1"')
        ->and($kpInput[0] ?? '')->toContain('checked')
        ->and($kpInput[0] ?? '')->not->toContain('data-jrp-locked="1"');
});

test('hq review page does not auto tick kelulusan pengurusan tertinggi for lanjutan applications', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $contract->update(['kategori_permohonan' => ApplicationCategories::LANJUTAN]);

    $html = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->getContent();

    preg_match('/<input\b[^>]*data-jrp-key="kp"[^>]*>/s', $html, $kpInput);

    expect($kpInput[0] ?? '')->not->toContain('checked')
        ->and($kpInput[0] ?? '')->toContain('data-jrp-locked="1"');
});

test('lanjutan disables rent increase checklist items when the increase is under 10 percent or under RM499', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);

    $belowPercent = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($belowPercent, 5000, 5499);
    $belowPercent->update(['kategori_permohonan' => ApplicationCategories::LANJUTAN]);

    $belowAmount = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($belowAmount, 2000, 2200);
    $belowAmount->update(['kategori_permohonan' => ApplicationCategories::LANJUTAN]);

    $required = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($required, 4000, 4499);
    $required->update(['kategori_permohonan' => ApplicationCategories::LANJUTAN]);

    $baru = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($baru, 2000, 2100);
    $baru->update(['kategori_permohonan' => ApplicationCategories::BARU]);

    expect(HqJrpChecklist::lanjutanRentIncreaseItemsDisabled($belowPercent->fresh()))->toBeTrue()
        ->and(HqJrpChecklist::lanjutanRentIncreaseItemsDisabled($belowAmount->fresh()))->toBeTrue()
        ->and(HqJrpChecklist::lanjutanRequiresRentIncreaseAcknowledgement($required->fresh()))->toBeTrue()
        ->and(HqJrpChecklist::lanjutanRentIncreaseItemsDisabled($required->fresh()))->toBeFalse()
        ->and(HqJrpChecklist::lanjutanRentIncreaseItemsDisabled($baru->fresh()))->toBeFalse()
        ->and($belowPercent->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_SEMAKAN_IBU_PEJABAT)
        ->and($required->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_SEMAKAN_IBU_PEJABAT);

    $normalized = HqJrpChecklist::normalizeInput([
        HqJrpChecklist::KP => '1',
        HqJrpChecklist::MOF => '1',
        HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS => '1',
        HqJrpChecklist::AADK_SUBMIT_BPH => '1',
        'dates' => [
            HqJrpChecklist::KP => '2026-07-16',
            HqJrpChecklist::MOF => '2026-07-16',
            HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS => '2026-07-16',
            HqJrpChecklist::AADK_SUBMIT_BPH => '2026-07-16',
        ],
        'notes' => [
            HqJrpChecklist::MOF => 'Catatan MOF',
        ],
    ], $belowPercent->fresh());

    expect($normalized[HqJrpChecklist::KP])->toBeFalse()
        ->and($normalized[HqJrpChecklist::MOF])->toBeFalse()
        ->and($normalized[HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS])->toBeFalse()
        ->and($normalized[HqJrpChecklist::AADK_SUBMIT_BPH])->toBeTrue()
        ->and($normalized['dates'][HqJrpChecklist::KP])->toBeNull()
        ->and($normalized['notes'][HqJrpChecklist::MOF])->toBeNull()
        ->and($normalized['dates'][HqJrpChecklist::AADK_SUBMIT_BPH])->toBe('2026-07-16');

    $html = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $belowPercent))
        ->assertSuccessful()
        ->getContent();

    foreach (HqJrpChecklist::rentIncreaseAcknowledgementKeys() as $key) {
        preg_match('/<input\b[^>]*data-jrp-key="'.$key.'"[^>]*>/s', $html, $input);

        expect($input[0] ?? '')->toContain('data-jrp-locked="1"')
            ->and($input[0] ?? '')->not->toContain('checked');
    }

    preg_match('/<input\b[^>]*data-jrp-key="aadk_development_submit_bph"[^>]*>/s', $html, $bphInput);

    expect($bphInput[0] ?? '')->not->toContain('data-jrp-locked="1"');

    $requiredHtml = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $required))
        ->assertSuccessful()
        ->getContent();

    preg_match('/<input\b[^>]*data-jrp-key="kp"[^>]*>/s', $requiredHtml, $requiredKp);

    expect($requiredKp[0] ?? '')->not->toContain('data-jrp-locked="1"');
});

test('pindah below 465 mps disables the ke checklist items', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);

    $below = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $below->update([
        'kategori_permohonan' => ApplicationCategories::PINDAH,
        'keluasan_mp' => 464.99,
        'hq_jrp_checklist' => [
            HqJrpChecklist::EPU => true,
            HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => true,
        ],
    ]);

    $exact = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $exact->update([
        'kategori_permohonan' => ApplicationCategories::PINDAH,
        'keluasan_mp' => 465,
    ]);

    $above = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $above->update([
        'kategori_permohonan' => ApplicationCategories::PINDAH,
        'keluasan_mp' => 465.01,
        'hq_jrp_checklist' => [HqJrpChecklist::EPU => true],
    ]);

    $unknown = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $unknown->update(['kategori_permohonan' => ApplicationCategories::PINDAH]);

    $baru = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $baru->update([
        'kategori_permohonan' => ApplicationCategories::BARU,
        'keluasan_mp' => 100,
    ]);

    expect(HqJrpChecklist::pindahKeItemsDisabled($below->fresh()))->toBeTrue()
        ->and(HqJrpChecklist::pindahKeItemsDisabled($exact->fresh()))->toBeFalse()
        ->and(HqJrpChecklist::pindahKeItemsDisabled($above->fresh()))->toBeFalse()
        ->and(HqJrpChecklist::pindahKeItemsDisabled($unknown->fresh()))->toBeFalse()
        ->and(HqJrpChecklist::pindahKeItemsDisabled($baru->fresh()))->toBeTrue()
        ->and($below->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_SEMAKAN_IBU_PEJABAT)
        ->and(StatusTindakan::matchingIds(StatusTindakan::PERTIMBANGAN_KE))->toBe([$above->id]);

    $normalized = HqJrpChecklist::normalizeInput([
        HqJrpChecklist::EPU => '1',
        HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => '1',
        HqJrpChecklist::AADK_SUBMIT_BPH => '1',
        'dates' => [
            HqJrpChecklist::EPU => '2026-07-16',
            HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => '2026-07-16',
            HqJrpChecklist::AADK_SUBMIT_BPH => '2026-07-16',
        ],
        'notes' => [
            HqJrpChecklist::EPU => 'Catatan KE',
        ],
    ], $below->fresh());

    expect($normalized[HqJrpChecklist::EPU])->toBeFalse()
        ->and($normalized[HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS])->toBeFalse()
        ->and($normalized[HqJrpChecklist::AADK_SUBMIT_BPH])->toBeTrue()
        ->and($normalized['dates'][HqJrpChecklist::EPU])->toBeNull()
        ->and($normalized['dates'][HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS])->toBeNull()
        ->and($normalized['notes'][HqJrpChecklist::EPU])->toBeNull()
        ->and($normalized['dates'][HqJrpChecklist::AADK_SUBMIT_BPH])->toBe('2026-07-16');

    $html = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $below))
        ->assertSuccessful()
        ->getContent();

    foreach (HqJrpChecklist::keAcknowledgementKeys() as $key) {
        preg_match('/<input\b[^>]*data-jrp-key="'.$key.'"[^>]*>/s', $html, $input);

        expect($input[0] ?? '')->toContain('data-jrp-locked="1"')
            ->and($input[0] ?? '')->not->toContain('checked');
    }

    preg_match('/<input\b[^>]*data-jrp-key="aadk_development_submit_bph"[^>]*>/s', $html, $bphInput);

    expect($bphInput[0] ?? '')->not->toContain('data-jrp-locked="1"');

    $exactHtml = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $exact))
        ->assertSuccessful()
        ->getContent();

    preg_match('/<input\b[^>]*data-jrp-key="epu_jpm_planning"[^>]*>/s', $exactHtml, $exactEpu);

    expect($exactEpu[0] ?? '')->not->toContain('data-jrp-locked="1"');
});

test('lanjutan disables the ke checklist items regardless of floor area', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);

    $above = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $above->update([
        'kategori_permohonan' => ApplicationCategories::LANJUTAN,
        'keluasan_mp' => 500,
        'hq_jrp_checklist' => [
            HqJrpChecklist::EPU => true,
            HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => true,
        ],
    ]);

    $unknown = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $unknown->update(['kategori_permohonan' => ApplicationCategories::LANJUTAN]);

    $pindah = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $pindah->update([
        'kategori_permohonan' => ApplicationCategories::PINDAH,
        'keluasan_mp' => 500,
    ]);

    expect(HqJrpChecklist::pindahKeItemsDisabled($above->fresh()))->toBeTrue()
        ->and(HqJrpChecklist::pindahKeItemsDisabled($unknown->fresh()))->toBeTrue()
        ->and(HqJrpChecklist::pindahKeItemsDisabled($pindah->fresh()))->toBeFalse()
        ->and(HqJrpChecklist::requiresKePath($above->fresh()))->toBeFalse()
        ->and($above->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_SEMAKAN_IBU_PEJABAT);

    $normalized = HqJrpChecklist::normalizeInput([
        HqJrpChecklist::EPU => '1',
        HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => '1',
        HqJrpChecklist::AADK_SUBMIT_BPH => '1',
        'dates' => [
            HqJrpChecklist::EPU => '2026-11-25',
            HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => '2026-11-25',
            HqJrpChecklist::AADK_SUBMIT_BPH => '2026-11-25',
        ],
        'notes' => [
            HqJrpChecklist::EPU => 'Catatan KE',
        ],
    ], $above->fresh());

    expect($normalized[HqJrpChecklist::EPU])->toBeFalse()
        ->and($normalized[HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS])->toBeFalse()
        ->and($normalized[HqJrpChecklist::AADK_SUBMIT_BPH])->toBeTrue()
        ->and($normalized['dates'][HqJrpChecklist::EPU])->toBeNull()
        ->and($normalized['dates'][HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS])->toBeNull()
        ->and($normalized['notes'][HqJrpChecklist::EPU])->toBeNull()
        ->and($normalized['dates'][HqJrpChecklist::AADK_SUBMIT_BPH])->toBe('2026-11-25');

    $html = $this->actingAs($admin)
        ->get(route('status-permohonan.review', $above))
        ->assertSuccessful()
        ->getContent();

    foreach (HqJrpChecklist::keAcknowledgementKeys() as $key) {
        preg_match('/<input\b[^>]*data-jrp-key="'.$key.'"[^>]*>/s', $html, $input);

        expect($input[0] ?? '')->toContain('data-jrp-locked="1"')
            ->and($input[0] ?? '')->not->toContain('checked');
    }

    preg_match('/<input\b[^>]*data-jrp-key="aadk_development_submit_bph"[^>]*>/s', $html, $bphInput);

    expect($bphInput[0] ?? '')->not->toContain('data-jrp-locked="1"');
});

test('admin hq can approve application after review', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->post(route('status-permohonan.approve', $contract), hqJrpChecklistFor($contract))
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN)
        ->and($contract->fresh()->hq_jrp_checklist)->not->toBeNull();
});

test('approving application by hq sends email notification to admin hq and relevant admin negeri user', function () {
    Mail::fake();
    config(['mail.test_recipient' => null]);

    $hqAdmin = User::factory()->create([
        'role' => 'admin_hq',
        'name' => 'Admin',
        'email' => 'hq-active@example.test',
        'is_active' => true,
    ]);
    User::factory()->create([
        'role' => 'admin_hq',
        'is_active' => false,
        'email' => 'hq-inactive@example.test',
    ]);
    $negeriAdmin = User::factory()->create([
        'role' => 'admin_negeri',
        'negeri' => 'Melaka',
        'name' => 'Negeri Melaka',
        'email' => 'negeri-melaka@example.test',
        'is_active' => true,
    ]);
    User::factory()->create([
        'role' => 'admin_negeri',
        'negeri' => 'Johor',
        'email' => 'negeri-johor@example.test',
        'is_active' => true,
    ]);

    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $contract->update(['admin_negeri_user_id' => $negeriAdmin->id]);

    $this->actingAs($hqAdmin)
        ->post(route('status-permohonan.approve', $contract), hqJrpChecklistFor($contract))
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    Mail::assertSent(ApplicationApprovedByHqNotification::class, function (ApplicationApprovedByHqNotification $mail) use ($negeriAdmin, $hqAdmin, $contract): bool {
        $html = $mail->render();

        return $mail->hasTo($negeriAdmin->email)
            && $mail->contract->is($contract->fresh())
            && $mail->approvedBy->is($hqAdmin)
            && str_contains($html, 'Penyediaan draf Perjanjian')
            && str_contains($html, 'tujuh (7) hari bekerja')
            && str_contains($html, 'TELAH DILULUSKAN')
            && ! str_contains($html, 'No. Fail Rujukan')
            && ! str_contains($html, 'Menunggu maklum balas daripada PTJ');
    });

    Mail::assertSent(ApplicationApprovedByHqNotification::class, function (ApplicationApprovedByHqNotification $mail) use ($hqAdmin, $contract): bool {
        return $mail->hasTo($hqAdmin->email)
            && $mail->contract->is($contract->fresh())
            && $mail->approvedBy->is($hqAdmin)
            && $mail->audience === 'hq'
            && ! str_contains($mail->render(), 'tujuh (7) hari bekerja');
    });

    Mail::assertNotSent(ApplicationApprovedByHqNotification::class, function (ApplicationApprovedByHqNotification $mail): bool {
        return $mail->hasTo('negeri-johor@example.test') || $mail->hasTo('hq-inactive@example.test');
    });

    foreach (EmelJawatan::query()->pluck('email') as $email) {
        Mail::assertNotSent(ApplicationApprovedByHqNotification::class, function (ApplicationApprovedByHqNotification $mail) use ($email): bool {
            return $mail->hasTo($email);
        });
    }

    Mail::assertSent(ApplicationApprovedByHqNotification::class, 2);
});

test('approving application by hq sends email to configured test recipient when set', function () {
    Mail::fake();
    config(['mail.test_recipient' => 'muhammad.hafiz@aadk.gov.my']);

    $hqAdmin = User::factory()->create(['role' => 'admin_hq']);
    $negeriAdmin = User::factory()->create([
        'role' => 'admin_negeri',
        'negeri' => 'Melaka',
        'email' => 'negeri-melaka@example.test',
        'is_active' => true,
    ]);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $contract->update(['admin_negeri_user_id' => $negeriAdmin->id]);

    $this->actingAs($hqAdmin)
        ->post(route('status-permohonan.approve', $contract), hqJrpChecklistFor($contract))
        ->assertRedirect(route('status-permohonan.index'));

    Mail::assertSent(ApplicationApprovedByHqNotification::class, function (ApplicationApprovedByHqNotification $mail): bool {
        return $mail->hasTo('muhammad.hafiz@aadk.gov.my');
    });

    Mail::assertSent(ApplicationApprovedByHqNotification::class, 2);
});

test('status list shows daerah between negeri and status', function () {
    $hq = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Perak', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $contract->commit(['workflow_tahap' => RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ]);
    $contract->premise->update(['daerah' => 'Kerian']);

    $response = $this->actingAs($hq)->get(route('status-permohonan.index'));

    $response->assertSuccessful()
        ->assertSee('Daerah')
        ->assertSee('Kerian');

    $html = $response->getContent();
    $header = strstr($html, '<thead>');
    $header = $header === false ? '' : strstr($header, '</thead>', true);

    $negeriPos = strpos($header, '>Negeri<');
    $daerahPos = strpos($header, '>Daerah<');
    $statusPos = strpos($header, '>Status<');

    expect($negeriPos)->not->toBeFalse()
        ->and($daerahPos)->toBeGreaterThan($negeriPos)
        ->and($statusPos)->toBeGreaterThan($daerahPos);
});

test('status list displays admin negeri column', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Selangor', 'name' => 'Admin Selangor']);
    $contract = createStatusListContract('Selangor');
    $contract->update(['admin_negeri_user_id' => $admin->id]);
    $contract->premise->update(['nama_ptj' => 'Premis Selangor']);

    $this->actingAs($admin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee('Negeri')
        ->assertDontSee('Pengguna PTJ')
        ->assertSee('Admin Selangor');
});

test('status list search filters by nama premis', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $matchAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor', 'name' => 'Admin Premis Khas']);
    $otherAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor', 'name' => 'Admin Premis Lain']);

    $match = createStatusListContract('Johor');
    $match->update(['admin_negeri_user_id' => $matchAdmin->id]);
    $match->premise->update(['nama_ptj' => 'AADK Daerah Khas']);

    $other = createStatusListContract('Johor');
    $other->update(['admin_negeri_user_id' => $otherAdmin->id]);
    $other->premise->update(['nama_ptj' => 'AADK Daerah Lain']);

    $this->actingAs($admin)
        ->get(route('status-permohonan.index', ['search' => 'Khas']))
        ->assertSuccessful()
        ->assertSee('Admin Premis Khas')
        ->assertDontSee('Admin Premis Lain');
});

test('status list search matches displayed status label', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);

    $match = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $match->premise->update(['negeri' => 'Johor']);

    $other = createStatusListContract('Johor');
    $other->premise->update(['nama_ptj' => 'Premis Tindakan']);

    $response = $this->actingAs($admin)
        ->get(route('status-permohonan.index', ['search' => 'Semakan Ibu Pejabat']));

    $response->assertSuccessful()
        ->assertSee('Semakan Ibu Pejabat');

    expect($response->viewData('contracts')->pluck('id')->all())->toBe([$match->id]);
});

test('hq review status follows the page five conditions for negeri and hq', function () {
    $hq = User::factory()->create(['role' => 'admin_hq']);
    $negeri = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);

    $unticked = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $unticked->update(['kategori_permohonan' => ApplicationCategories::LANJUTAN]);

    $minitBeforeTick = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($minitBeforeTick, 4000, 4500);
    $minitBeforeTick->update([
        'kategori_permohonan' => ApplicationCategories::LANJUTAN,
        'hq_jrp_checklist' => [HqJrpChecklist::KP => true],
    ]);

    $keBeforeTick = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $keBeforeTick->update([
        'kategori_permohonan' => ApplicationCategories::PINDAH,
        'keluasan_mp' => 500,
        'hq_jrp_checklist' => [
            HqJrpChecklist::KP => true,
            HqJrpChecklist::MOF => true,
            HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS => true,
        ],
    ]);

    $baruBeforeTick = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $baruBeforeTick->update([
        'kategori_permohonan' => ApplicationCategories::BARU,
        'keluasan_mp' => 1010.94,
    ]);

    $minit = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($minit, 1000, 1600);
    $minit->update([
        'kategori_permohonan' => ApplicationCategories::LANJUTAN,
        'hq_jrp_checklist' => [HqJrpChecklist::KP => true],
    ]);

    $mof = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($mof, 1000, 1600);
    $mof->update([
        'kategori_permohonan' => ApplicationCategories::PINDAH,
        'keluasan_mp' => 500,
        'hq_jrp_checklist' => [
            HqJrpChecklist::KP => true,
            HqJrpChecklist::MOF => true,
        ],
    ]);

    $ke = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($ke, 1000, 1600);
    $ke->update([
        'kategori_permohonan' => ApplicationCategories::BARU,
        'keluasan_mp' => 500,
        'hq_jrp_checklist' => [
            HqJrpChecklist::KP => true,
            HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS => true,
        ],
    ]);

    $bph = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($bph, 1000, 1600);
    $bph->update([
        'kategori_permohonan' => ApplicationCategories::PINDAH,
        'keluasan_mp' => 500,
        'hq_jrp_checklist' => [
            HqJrpChecklist::KP => true,
            HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS => true,
            HqJrpChecklist::AADK_RECEIVE_EPU_COMMENTS => true,
        ],
    ]);

    $lanjutan = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($lanjutan, 1000, 1100);
    $lanjutan->update([
        'kategori_permohonan' => ApplicationCategories::LANJUTAN,
        'keluasan_mp' => 800,
        'hq_jrp_checklist' => [HqJrpChecklist::AADK_SUBMIT_BPH => true],
    ]);

    $rentOnly = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    attachStatusParentRent($rentOnly, 10000, 10600);
    $rentOnly->update([
        'kategori_permohonan' => ApplicationCategories::BARU,
        'keluasan_mp' => 1010.94,
        'hq_jrp_checklist' => [HqJrpChecklist::KP => true],
    ]);

    $belowArea = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $belowArea->update([
        'kategori_permohonan' => ApplicationCategories::BARU,
        'keluasan_mp' => 400,
        'hq_jrp_checklist' => [
            HqJrpChecklist::KP => true,
            HqJrpChecklist::MOF => true,
            HqJrpChecklist::AADK_RECEIVE_MOF_COMMENTS => true,
        ],
    ]);

    $replied = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $replied->update([
        'kategori_permohonan' => ApplicationCategories::LANJUTAN,
        'hq_jrp_checklist' => [HqJrpChecklist::AADK_RECEIVE_BPH_APPROVAL => true],
    ]);

    expect($unticked->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_SEMAKAN_IBU_PEJABAT)
        ->and($minitBeforeTick->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_MINIT_CERAIAN)
        ->and($keBeforeTick->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_PERMOHONAN_KE)
        ->and($baruBeforeTick->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_SEMAKAN_IBU_PEJABAT)
        ->and($minit->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_MINIT_CERAIAN)
        ->and($mof->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_PERMOHONAN_MOF)
        ->and($ke->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_PERMOHONAN_KE)
        ->and($bph->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_PERMOHONAN_BPH)
        ->and($belowArea->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_PERMOHONAN_BPH)
        ->and($lanjutan->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_PERMOHONAN_BPH)
        ->and($rentOnly->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_MINIT_CERAIAN)
        ->and($replied->fresh()->applicationStatusLabel())->toBe(HqJrpChecklist::STATUS_SEMAKAN_IBU_PEJABAT)
        ->and($mof->fresh()->applicationStatusLabel($negeri))->toBe($mof->applicationStatusLabel($hq));

    $mofIds = $this->actingAs($hq)
        ->get(route('status-permohonan.index', ['search' => 'Permohonan ke MOF']))
        ->assertSuccessful()
        ->assertSee('Permohonan ke MOF')
        ->viewData('contracts')
        ->pluck('id')
        ->all();

    $keIds = $this->actingAs($negeri)
        ->get(route('status-permohonan.index', ['search' => 'Permohonan ke KE']))
        ->assertSuccessful()
        ->viewData('contracts')
        ->pluck('id')
        ->all();

    expect($mofIds)->toBe([$mof->id])
        ->and($keIds)->toBe([$ke->id, $keBeforeTick->id]);
});

test('status list live search returns table partial only', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor', 'name' => 'Admin Partial']);
    $contract = createStatusListContract('Johor');
    $contract->update(['admin_negeri_user_id' => $admin->id]);
    $contract->premise->update(['nama_ptj' => 'Premis Partial']);

    $response = $this->actingAs($admin)
        ->get(route('status-permohonan.index', ['search' => 'Partial', 'partial' => 1]), [
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'text/html',
        ]);

    $response->assertSuccessful();
    expect($response->getContent())->not->toContain('<!DOCTYPE html>');
    expect($response->getContent())->toContain('Admin Partial');
});

test('admin hq cannot see pending proceed permohonan in status list', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_PROCEED_NEGERI);
    $contract->premise->update(['nama_ptj' => 'Premis Rahsia Negeri']);

    $this->actingAs($admin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertDontSee('Premis Rahsia Negeri');
});

test('admin hq can see permohonan after admin negeri submits to hq', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Melaka', 'name' => 'Admin Melaka HQ']);
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $contract->update(['admin_negeri_user_id' => $negeriAdmin->id]);

    $this->actingAs($admin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee('Admin Melaka HQ')
        ->assertSee('Semakan Ibu Pejabat');
});

test('status list shows edit and hantar ke hq actions when ready', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor');

    $this->actingAs($admin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee(route('application.edit', $contract, false))
        ->assertDontSee('Teruskan', false)
        ->assertSee(route('status-permohonan.destroy', $contract, false));
});

test('admin negeri can send completed application to hq from status list', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor');

    foreach (\App\Support\AdminProceedSteps::activeStepsFor($contract) as $step) {
        $key = \App\Support\AdminProceedSteps::keyForStep($step);
        $stepData = [
            'completed' => '1',
            'confirmed_accurate' => '1',
            'confirmed_promis' => '1',
            'notes' => 'Catatan '.$step,
            'no_rujukan' => 'AADK/REF/'.$step,
            'tarikh_surat' => '2026-01-15',
        ];

        if ($key === \App\Support\AdminProceedSteps::STEP_SURAT_AGENSI) {
            $stepData['agencies'] = collect(\App\Support\AdminProceedSteps::agencyKeys())
                ->mapWithKeys(fn (string $agencyKey): array => [$agencyKey => '1'])
                ->all();
            $stepData['agency_dates'] = collect(\App\Support\AdminProceedSteps::agenciesRequiringDate())
                ->mapWithKeys(fn (string $agencyKey): array => [$agencyKey => '2026-01-15'])
                ->all();
        }

        $this->actingAs($admin)->put(route('admin-proceed.update', $contract), [
            'current_step' => $step,
            'proceed_steps' => [$key => $stepData],
        ]);
        $contract->refresh();
    }

    $this->actingAs($admin)
        ->post(route('status-permohonan.submit-hq', $contract))
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
});

test('submitting application to hq sends email notification to active admin hq users', function () {
    Mail::fake();
    config(['mail.test_recipient' => null]);

    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor', 'name' => 'Admin Johor']);
    $hqActive = User::factory()->create(['role' => 'admin_hq', 'is_active' => true, 'email' => 'hq-active@example.test']);
    User::factory()->create(['role' => 'admin_hq', 'is_active' => false, 'email' => 'hq-inactive@example.test']);
    User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Selangor', 'email' => 'negeri@example.test']);

    $contract = createStatusListContract('Johor');

    foreach (\App\Support\AdminProceedSteps::activeStepsFor($contract) as $step) {
        $key = \App\Support\AdminProceedSteps::keyForStep($step);
        $stepData = [
            'completed' => '1',
            'confirmed_accurate' => '1',
            'confirmed_promis' => '1',
            'notes' => 'Catatan '.$step,
            'no_rujukan' => 'AADK/REF/'.$step,
            'tarikh_surat' => '2026-01-15',
        ];

        if ($key === \App\Support\AdminProceedSteps::STEP_SURAT_AGENSI) {
            $stepData['agencies'] = collect(\App\Support\AdminProceedSteps::agencyKeys())
                ->mapWithKeys(fn (string $agencyKey): array => [$agencyKey => '1'])
                ->all();
            $stepData['agency_dates'] = collect(\App\Support\AdminProceedSteps::agenciesRequiringDate())
                ->mapWithKeys(fn (string $agencyKey): array => [$agencyKey => '2026-01-15'])
                ->all();
        }

        $this->actingAs($admin)->put(route('admin-proceed.update', $contract), [
            'current_step' => $step,
            'proceed_steps' => [$key => $stepData],
        ]);
        $contract->refresh();
    }

    $this->actingAs($admin)
        ->post(route('status-permohonan.submit-hq', $contract))
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    Mail::assertSent(ApplicationSubmittedToHqNotification::class, function (ApplicationSubmittedToHqNotification $mail) use ($hqActive, $admin, $contract): bool {
        $html = $mail->render();

        return $mail->hasTo($hqActive->email)
            && $mail->envelope()->subject === 'SPEKTRA: PERMOHONAN BAHARU UNTUK SEMAKAN IBU PEJABAT'
            && $mail->contract->is($contract)
            && $mail->submittedBy->is($admin)
            && str_contains($html, 'Semakan Permohonan (Ibu Pejabat)')
            && str_contains($html, 'dikemukakan oleh '.$admin->name)
            && ! str_contains($html, 'dikemukakan oleh '.$admin->id)
            && ! str_contains($html, 'semakan lanjut')
            && ! str_contains($html, 'No. Fail Rujukan');
    });

    Mail::assertSent(ApplicationSubmittedToAdminNegeriNotification::class, function (ApplicationSubmittedToAdminNegeriNotification $mail) use ($admin, $contract): bool {
        $html = $mail->render();

        return $mail->hasTo($admin->email)
            && $mail->envelope()->subject === 'SPEKTRA: PERMOHONAN DIHANTAR KE IBU PEJABAT UNTUK SEMAKAN'
            && $mail->contract->is($contract)
            && $mail->submittedBy->is($admin)
            && str_contains($html, 'semakan lanjut')
            && str_contains($html, 'https://spektra.aadk.gov.my/')
            && ! str_contains($html, 'No. Fail Rujukan');
    });

    Mail::assertNotSent(ApplicationSubmittedToHqNotification::class, function (ApplicationSubmittedToHqNotification $mail): bool {
        return $mail->hasTo('hq-inactive@example.test') || $mail->hasTo('negeri@example.test');
    });

    Mail::assertNotSent(ApplicationSubmittedToAdminNegeriNotification::class, function (ApplicationSubmittedToAdminNegeriNotification $mail): bool {
        return $mail->hasTo('negeri@example.test');
    });

    foreach (EmelJawatan::query()->pluck('email') as $email) {
        Mail::assertNotSent(ApplicationSubmittedToHqNotification::class, function (ApplicationSubmittedToHqNotification $mail) use ($email): bool {
            return $mail->hasTo($email);
        });
    }

    Mail::assertSent(ApplicationSubmittedToHqNotification::class, 1);
    Mail::assertSent(ApplicationSubmittedToAdminNegeriNotification::class, 1);
});

test('submitting application to hq sends email to configured test recipient when set', function () {
    Mail::fake();
    config(['mail.test_recipient' => 'muhammad.hafiz@aadk.gov.my']);

    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    User::factory()->create(['role' => 'admin_hq', 'is_active' => true, 'email' => 'hq-active@example.test']);
    $contract = createStatusListContract('Johor');

    foreach (\App\Support\AdminProceedSteps::activeStepsFor($contract) as $step) {
        $key = \App\Support\AdminProceedSteps::keyForStep($step);
        $stepData = [
            'completed' => '1',
            'confirmed_accurate' => '1',
            'confirmed_promis' => '1',
            'notes' => 'Catatan '.$step,
            'no_rujukan' => 'AADK/REF/'.$step,
            'tarikh_surat' => '2026-01-15',
        ];

        if ($key === \App\Support\AdminProceedSteps::STEP_SURAT_AGENSI) {
            $stepData['agencies'] = collect(\App\Support\AdminProceedSteps::agencyKeys())
                ->mapWithKeys(fn (string $agencyKey): array => [$agencyKey => '1'])
                ->all();
            $stepData['agency_dates'] = collect(\App\Support\AdminProceedSteps::agenciesRequiringDate())
                ->mapWithKeys(fn (string $agencyKey): array => [$agencyKey => '2026-01-15'])
                ->all();
        }

        $this->actingAs($admin)->put(route('admin-proceed.update', $contract), [
            'current_step' => $step,
            'proceed_steps' => [$key => $stepData],
        ]);
        $contract->refresh();
    }

    $this->actingAs($admin)
        ->post(route('status-permohonan.submit-hq', $contract))
        ->assertRedirect(route('status-permohonan.index'));

    Mail::assertSent(ApplicationSubmittedToHqNotification::class, function (ApplicationSubmittedToHqNotification $mail): bool {
        return $mail->hasTo('muhammad.hafiz@aadk.gov.my');
    });

    Mail::assertSent(ApplicationSubmittedToAdminNegeriNotification::class, function (ApplicationSubmittedToAdminNegeriNotification $mail): bool {
        return $mail->hasTo('muhammad.hafiz@aadk.gov.my');
    });

    Mail::assertSent(ApplicationSubmittedToHqNotification::class, 1);
    Mail::assertSent(ApplicationSubmittedToAdminNegeriNotification::class, 1);
});

test('submitting application to hq still succeeds when email delivery fails', function () {
    config(['mail.test_recipient' => null]);

    Mail::setSymfonyTransport(new class implements TransportInterface
    {
        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            throw new TransportException('535 Username and Password not accepted');
        }

        public function __toString(): string
        {
            return 'failing';
        }
    });

    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    User::factory()->create(['role' => 'admin_hq', 'is_active' => true, 'email' => 'hq-active@example.test']);
    $contract = createStatusListContract('Johor');
    $contract->update([
        'admin_proceed_progress' => collect(AdminProceedSteps::definitions())
            ->mapWithKeys(fn (array $definition): array => [
                $definition['key'] => ['completed' => true],
            ])
            ->all(),
    ]);

    $this->actingAs($admin)
        ->post(route('status-permohonan.submit-hq', $contract))
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('error', 'Permohonan telah dihantar kepada Ibu Pejabat untuk semakan. Notifikasi emel gagal dihantar.');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
});

test('admin negeri can edit pending proceed application from status list', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor');

    $this->actingAs($admin)
        ->get(route('application.edit', $contract))
        ->assertSuccessful()
        ->assertSee('Kemaskini Borang Permohonan Sewaan')
        ->assertSee('id="proceed-stepper"', false);

    $originalKategori = $contract->kategori_permohonan;

    $this->actingAs($admin)
        ->put(route('application.update', $contract), [
            'negeri' => 'Johor',
            'daerah' => 'Johor Bahru',
            'nama_ptj' => 'Premis Dikemaskini',
            'alamat_penuh' => 'Alamat dikemaskini',
            'nama_pemilik' => 'Pemilik Dikemaskini',
            'jenis_bangunan' => 'kompleks kerajaan',
            'kadar_sewa' => '1500.00',
            'keluasan_mp' => '180.00',
            'tarikh_mula_tawaran' => now()->format('Y-m-d'),
            'sah_sehingga' => now()->addMonths(6)->format('Y-m-d'),
            'step' => \App\Support\AdminProceedSteps::firstIncompleteStep($contract),
        ])
        ->assertRedirect(route('application.edit', $contract))
        ->assertSessionHas('success');

    $contract->refresh()->load('premise');

    expect($contract->kategori_permohonan)->toBe($originalKategori)
        ->and($contract->premise?->nama_ptj)->toBe('Premis Dikemaskini')
        ->and((float) $contract->keluasan_mp)->toBe(180.0)
        ->and($contract->submitted_by_user_id)->toBeNull();
});

test('admin hq list shows semak only for semakan puu application', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_SEMAKAN_PUU);
    $contract->update(['semakan_count' => 1]);

    $this->actingAs($admin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee('Semakan PUU')
        ->assertSee(route('status-permohonan.review', $contract, false))
        ->assertDontSee(route('status-permohonan.approve-puu', $contract, false))
        ->assertDontSee(route('status-permohonan.reject-puu', $contract, false));

    $search = $this->actingAs($admin)
        ->get(route('status-permohonan.index', ['search' => 'Semakan PUU']));

    expect($search->viewData('contracts')->pluck('id'))->toContain($contract->id);
});

test('admin hq sees luluskan and batalkan actions on semakan puu review page', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_SEMAKAN_PUU);
    $contract->update(['semakan_count' => 1]);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('Dalam tindakan PUU')
        ->assertSee(route('status-permohonan.approve-puu', $contract, false))
        ->assertSee(route('status-permohonan.reject-puu', $contract, false))
        ->assertSee('Luluskan')
        ->assertSee('Semak Semula')
        ->assertSee('data-confirm-upload="true"', false)
        ->assertSee('data-confirm-upload-label="Dokumen yang telah lulus (PDF) *"', false)
        ->assertSee('data-confirm-upload-label="Dokumen pindaan PUU (PDF) *"', false)
        ->assertSee('Hanya PDF, maksimum '.\App\Support\UploadLimits::humanDraftLimit(), false);
});

test('admin negeri upload draft requires pdf file', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.upload-draft', $contract), [
            'document' => UploadedFile::fake()->create('not-a-pdf.txt', 100, 'text/plain'),
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors('document');
});

test('admin negeri upload draft rejects file larger than app size limit', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);
    $oversizedKilobytes = \App\Support\UploadLimits::DRAFT_MAX_KILOBYTES + 1;

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.upload-draft', $contract), [
            'document' => UploadedFile::fake()->create('huge.pdf', $oversizedKilobytes, 'application/pdf'),
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors('document');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN)
        ->and($contract->fresh()->documents()->count())->toBe(0);
});

test('draft upload form shows size limit and client side size guard', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);
    $contract->update(['admin_negeri_user_id' => $admin->id]);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('draft-document-size-error', false)
        ->assertSee('Had maksimum ialah', false)
        ->assertSee(\App\Support\UploadLimits::humanDraftLimit())
        ->assertSee('Semakan PUU');
});

test('admin negeri can upload a draft pdf larger than the supporting document limit', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);
    $contract->update(['admin_negeri_user_id' => $admin->id]);

    $this->actingAs($admin)
        ->post(route('status-permohonan.upload-draft', $contract), [
            'document' => UploadedFile::fake()->create('draf-besar.pdf', UploadLimits::APP_MAX_KILOBYTES + 1024, 'application/pdf'),
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHas('success');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_SEMAKAN_PUU)
        ->and($contract->fresh()->applicationStatusLabel())->toBe('Semakan PUU')
        ->and($contract->fresh()->documents()->count())->toBe(1);
});

test('admin negeri upload draft pdf moves application to semakan puu', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);
    $contract->update(['admin_negeri_user_id' => $admin->id]);

    $this->actingAs($admin)
        ->post(route('status-permohonan.upload-draft', $contract), [
            'document' => UploadedFile::fake()->create('draf-perjanjian.pdf', 100, 'application/pdf'),
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHas('success');

    $contract->refresh();

    expect($contract->workflow_tahap)->toBe(RentalContract::WORKFLOW_SEMAKAN_PUU)
        ->and($contract->semakan_count)->toBe(1)
        ->and($contract->applicationStatusLabel())->toBe('Semakan PUU')
        ->and($contract->workflowLabel())->toBe('Semakan PUU')
        ->and($contract->documents()->count())->toBe(1)
        ->and($contract->documents()->first()?->semakan_round)->toBe(1);
});

test('draft agreement pdf opens via authenticated download route not public storage url', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_SEMAKAN_PUU);
    $path = 'contract-documents/'.$contract->id.'/draf.pdf';
    Storage::disk('local')->put($path, '%PDF-1.4 test');
    $document = ContractDocument::query()->create([
        'contract_id' => $contract->id,
        'nama_fail' => 'draf.pdf',
        'path' => $path,
        'jenis' => ContractDocument::JENIS_DRAF_PERJANJIAN,
        'semakan_round' => 1,
        'user_id' => $admin->id,
    ]);

    expect($document->downloadUrl())->toBe('/kontrak/'.$contract->id.'/dokumen/'.$document->id);

    $this->actingAs($admin)
        ->get($document->downloadUrl())
        ->assertSuccessful()
        ->assertHeader('content-type', 'application/pdf');
});

test('approve and reject puu review label semakan documents as diluluskan or dibatalkan', function () {
    Storage::fake('local');
    $negeri = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $hq = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);

    $this->actingAs($negeri)
        ->post(route('status-permohonan.upload-draft', $contract), [
            'document' => UploadedFile::fake()->create('semakan-1.pdf', 100, 'application/pdf'),
        ]);

    $firstDocument = $contract->fresh()->documents()->first();
    expect($firstDocument?->semakan_status)->toBe(ContractDocument::SEMAKAN_MENUNGGU);

    $this->actingAs($hq)
        ->post(route('status-permohonan.reject-puu', $contract->fresh()), [
            'document' => puuAmendmentPdf('pindaan-semakan-1.pdf'),
        ]);

    expect($firstDocument->fresh()->semakan_status)->toBe(ContractDocument::SEMAKAN_DIBATALKAN)
        ->and($firstDocument->fresh()->semakanStatusLabel())->toBe('Pindaan berdasarkan ulasan PUU');

    $this->actingAs($negeri)
        ->post(route('status-permohonan.upload-draft', $contract->fresh()), [
            'document' => UploadedFile::fake()->create('semakan-2.pdf', 100, 'application/pdf'),
        ]);

    $secondDocument = $contract->fresh()->documents()->where('semakan_round', 2)->first();

    $this->actingAs($hq)
        ->post(route('status-permohonan.approve-puu', $contract->fresh()), [
            'document' => puuAmendmentPdf('lulus-semakan-2.pdf'),
        ]);

    expect($secondDocument?->fresh()->semakan_status)->toBe(ContractDocument::SEMAKAN_DILULUSKAN)
        ->and($secondDocument?->fresh()->semakanStatusLabel())->toBe('Diluluskan')
        ->and($firstDocument->fresh()->semakanStatusLabel())->toBe('Pindaan berdasarkan ulasan PUU');
});

test('admin negeri review page shows semakan status labels in draft history', function () {
    Storage::fake('local');
    $negeri = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $hq = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);
    $contract->update(['admin_negeri_user_id' => $negeri->id]);

    $this->actingAs($negeri)
        ->post(route('status-permohonan.upload-draft', $contract), [
            'document' => UploadedFile::fake()->create('semakan-1.pdf', 100, 'application/pdf'),
        ]);

    $this->actingAs($hq)
        ->post(route('status-permohonan.reject-puu', $contract->fresh()), [
            'document' => puuAmendmentPdf('pindaan-sejarah.pdf'),
        ]);

    $this->actingAs($negeri)
        ->get(route('status-permohonan.review', $contract->fresh()))
        ->assertSuccessful()
        ->assertSee('Semakan PUU 1')
        ->assertSee('Pindaan berdasarkan ulasan PUU')
        ->assertSee('Dokumen pindaan PUU: pindaan-sejarah.pdf')
        ->assertSee('Sejarah Muat Naik Draf');

    $this->actingAs($negeri)
        ->post(route('status-permohonan.upload-draft', $contract->fresh()), [
            'document' => UploadedFile::fake()->create('semakan-2.pdf', 100, 'application/pdf'),
        ]);

    $this->actingAs($negeri)
        ->get(route('status-permohonan.review', $contract->fresh()))
        ->assertSuccessful()
        ->assertSee('Semakan PUU 2')
        ->assertSee('Menunggu Semakan PUU');

    $this->actingAs($hq)
        ->post(route('status-permohonan.approve-puu', $contract->fresh()), [
            'document' => puuAmendmentPdf('lulus-sejarah.pdf'),
        ]);

    $this->actingAs($negeri)
        ->get(route('status-permohonan.review', $contract->fresh()))
        ->assertSuccessful()
        ->assertSee('Semakan PUU 2')
        ->assertSee('Diluluskan')
        ->assertSee('Pindaan berdasarkan ulasan PUU')
        ->assertSee('Dokumen lulus PUU: lulus-sejarah.pdf');
});

test('admin negeri re-upload after puu rejection increments semakan count and keeps history', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $hq = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);
    $contract->update(['admin_negeri_user_id' => $admin->id]);

    $this->actingAs($admin)
        ->post(route('status-permohonan.upload-draft', $contract), [
            'document' => UploadedFile::fake()->create('draf-semakan-1.pdf', 100, 'application/pdf'),
        ]);

    $this->actingAs($hq)
        ->post(route('status-permohonan.reject-puu', $contract->fresh()), [
            'document' => puuAmendmentPdf(),
        ]);

    $this->actingAs($admin)
        ->post(route('status-permohonan.upload-draft', $contract->fresh()), [
            'document' => UploadedFile::fake()->create('draf-semakan-2.pdf', 100, 'application/pdf'),
        ])
        ->assertRedirect(route('status-permohonan.review', $contract));

    $contract->refresh();

    $draftRounds = $contract->documents()
        ->where('jenis', ContractDocument::JENIS_DRAF_PERJANJIAN)
        ->orderBy('semakan_round')
        ->pluck('semakan_round')
        ->all();

    expect($contract->semakan_count)->toBe(2)
        ->and($contract->applicationStatusLabel())->toBe('Semakan PUU')
        ->and($contract->documents()->where('jenis', ContractDocument::JENIS_DRAF_PERJANJIAN)->where('semakan_round', 1)->first()?->semakanLabel())->toBe('Semakan PUU 1')
        ->and($contract->documents()->where('jenis', ContractDocument::JENIS_DRAF_PERJANJIAN)->where('semakan_round', 2)->first()?->semakanLabel())->toBe('Semakan PUU 2')
        ->and($draftRounds)->toBe([1, 2])
        ->and($contract->documents()->where('jenis', ContractDocument::JENIS_PINDAAN_PUU)->where('semakan_round', 1)->exists())->toBeTrue();
});

test('admin hq approve puu review moves application to draf lulus with selesai status', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_SEMAKAN_PUU);
    $contract->update(['semakan_count' => 1]);

    $this->actingAs($admin)
        ->post(route('status-permohonan.approve-puu', $contract), [
            'document' => puuAmendmentPdf('dokumen-lulus.pdf'),
        ])
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success', 'Semakan PUU diluluskan. Status permohonan dikemaskini kepada '.RentalContract::DRAF_LULUS_STATUS_LABEL.'.');

    $contract->refresh();

    $approvedDocument = $contract->documents()->where('jenis', ContractDocument::JENIS_LULUS_PUU)->first();

    expect($contract->workflow_tahap)->toBe(RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS)
        ->and($contract->applicationStatusLabel())->toBe(RentalContract::DRAF_LULUS_STATUS_LABEL)
        ->and($contract->workflowLabel())->toBe(RentalContract::DRAF_LULUS_STATUS_LABEL)
        ->and($contract->draftAgreementCurrentStepIndex())->toBe(4)
        ->and($approvedDocument)->not->toBeNull()
        ->and($approvedDocument->nama_fail)->toBe('dokumen-lulus.pdf')
        ->and($approvedDocument->semakan_round)->toBe(1)
        ->and(Storage::disk('local')->exists($approvedDocument->path))->toBeTrue();

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee(RentalContract::DRAF_LULUS_STATUS_LABEL);

    $returnedToHq = createStatusListContract('Melaka', RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);
    $search = $this->actingAs($admin)
        ->get(route('status-permohonan.index', ['search' => 'Tandatangan Pemilik Premis']));

    expect($search->viewData('contracts')->pluck('id')->all())
        ->toContain($contract->id)
        ->not->toContain($returnedToHq->id);
});

test('admin hq reject puu review returns application to penyediaan draf with next semakan label', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_SEMAKAN_PUU);
    $contract->update(['semakan_count' => 1]);

    $preparing = createStatusListContract('Melaka', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);

    $this->actingAs($admin)
        ->post(route('status-permohonan.reject-puu', $contract), [
            'document' => puuAmendmentPdf('pindaan-kuiri.pdf'),
        ])
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success', 'Draf Perjanjian dikembalikan oleh PUU untuk pindaan lanjut.');

    $contract->refresh();

    expect($contract->workflow_tahap)->toBe(RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN)
        ->and($contract->semakan_count)->toBe(1)
        ->and($contract->applicationStatusLabel())->toBe('Kuiri PUU')
        ->and($contract->workflowLabel())->toBe('Kuiri PUU')
        ->and($contract->draftAgreementCurrentStepIndex())->toBe(2);

    $search = $this->actingAs($admin)
        ->get(route('status-permohonan.index', ['search' => 'Kuiri PUU']));

    expect($search->viewData('contracts')->pluck('id')->all())
        ->toContain($contract->id)
        ->not->toContain($preparing->id);

    $amendment = $contract->documents()->where('jenis', ContractDocument::JENIS_PINDAAN_PUU)->first();

    expect($amendment)->not->toBeNull()
        ->and($amendment->nama_fail)->toBe('pindaan-kuiri.pdf')
        ->and($amendment->semakan_round)->toBe(1)
        ->and(Storage::disk('local')->exists($amendment->path))->toBeTrue();
});

test('kuiri puu status list shows kuiri puu instead of pindaan berdasarkan puu', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Perak', RentalContract::WORKFLOW_PINDAAN_BERDASARKAN_PUU);
    $contract->update([
        'semakan_count' => 1,
        'kategori_permohonan' => ApplicationCategories::LANJUTAN,
    ]);

    ContractDocument::query()->create([
        'contract_id' => $contract->id,
        'nama_fail' => 'kuiri-puu.pdf',
        'path' => 'contract-documents/kuiri-puu.pdf',
        'jenis' => ContractDocument::JENIS_DRAF_PERJANJIAN,
        'semakan_round' => 1,
        'semakan_status' => ContractDocument::SEMAKAN_DIBATALKAN,
    ]);

    $other = createStatusListContract('Kedah', RentalContract::WORKFLOW_SEMAKAN_PUU);

    expect($contract->fresh()->applicationStatusLabel())->toBe(RentalContract::KUIRI_PUU_STATUS_LABEL)
        ->and($contract->fresh()->workflowLabel())->toBe(RentalContract::KUIRI_PUU_STATUS_LABEL);

    $list = $this->actingAs($admin)
        ->get(route('status-permohonan.index', [
            'status_tindakan' => StatusTindakan::KUIRI_PUU,
        ]));

    $list->assertSuccessful()
        ->assertSee('Senarai projek bagi status')
        ->assertSee(RentalContract::KUIRI_PUU_STATUS_LABEL)
        ->assertDontSee('Pindaan Berdasarkan PUU');

    expect($list->viewData('contracts')->pluck('id')->all())
        ->toContain($contract->id)
        ->not->toContain($other->id);

    $search = $this->actingAs($admin)
        ->get(route('status-permohonan.index', ['search' => 'Kuiri PUU']));

    expect($search->viewData('contracts')->pluck('id')->all())
        ->toContain($contract->id)
        ->not->toContain($other->id);
});

test('admin hq reject puu review requires a pdf within the draft size limit', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_SEMAKAN_PUU);
    $contract->update(['semakan_count' => 2]);

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.reject-puu', $contract))
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors('document');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_SEMAKAN_PUU);

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.reject-puu', $contract), [
            'document' => UploadedFile::fake()->create('ulasan.txt', 20, 'text/plain'),
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors('document');

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.reject-puu', $contract), [
            'document' => UploadedFile::fake()->create('besar.pdf', UploadLimits::DRAFT_MAX_KILOBYTES + 1, 'application/pdf'),
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors('document');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_SEMAKAN_PUU)
        ->and($contract->documents()->count())->toBe(0);
});

test('admin hq approve puu review requires a pdf within the draft size limit', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_SEMAKAN_PUU);
    $contract->update(['semakan_count' => 1]);

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.approve-puu', $contract))
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors('document');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_SEMAKAN_PUU);

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.approve-puu', $contract), [
            'document' => UploadedFile::fake()->create('lulus.txt', 20, 'text/plain'),
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors('document');

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.approve-puu', $contract), [
            'document' => UploadedFile::fake()->create('besar.pdf', UploadLimits::DRAFT_MAX_KILOBYTES + 1, 'application/pdf'),
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors('document');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_SEMAKAN_PUU)
        ->and($contract->documents()->count())->toBe(0);
});

test('admin negeri only sees semak action for draft agreement application', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor', 'name' => 'Admin Johor Draf']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);
    $contract->update(['admin_negeri_user_id' => $admin->id]);

    $this->actingAs($admin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee('Penyediaan Draf Perjanjian')
        ->assertSee(route('status-permohonan.review', $contract, false))
        ->assertDontSee(route('status-permohonan.approve-puu', $contract, false))
        ->assertDontSee(route('status-permohonan.reject-puu', $contract, false))
        ->assertDontSee('data-confirm-title="Padam Permohonan"', false);
});

test('admin negeri cannot upload draft when not in penyediaan draf stage', function () {
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_SEMAKAN_PUU);

    $this->actingAs($admin)
        ->post(route('status-permohonan.upload-draft', $contract), [
            'document' => UploadedFile::fake()->create('draf.pdf', 100, 'application/pdf'),
        ])
        ->assertForbidden();

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_SEMAKAN_PUU);
});

test('admin hq cannot approve puu when not in semakan puu stage', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);

    $this->actingAs($admin)
        ->post(route('status-permohonan.approve-puu', $contract))
        ->assertForbidden();
});

test('admin hq selesai moves pindaan stage to draf perjanjian lulus status', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_PINDAAN_BERDASARKAN_PUU);
    $contract->update(['semakan_count' => 3]);

    $this->actingAs($admin)
        ->post(route('status-permohonan.complete', $contract))
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS)
        ->and($contract->fresh()->applicationStatusLabel())->toBe(RentalContract::DRAF_LULUS_STATUS_LABEL);
});

test('admin cannot selesai when application is not awaiting hq pindaan completion', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);

    $this->actingAs($admin)
        ->post(route('status-permohonan.complete', $contract))
        ->assertForbidden();

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);
});

test('admin negeri sees acknowledgement checkbox on draf perjanjian lulus review page', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);
    $contract->update(['admin_negeri_user_id' => $admin->id]);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('Draf akhir diterima untuk penyediaan dokumen perjanjian')
        ->assertSee('3 Salinan Dokumen Perjanjian telah disediakan')
        ->assertSee('Dokumen Perjanjian telah ditandatangani oleh pemilik premis')
        ->assertSee('Dokumen perjanjian telah dihantar melalui kurier / Serahan tangan kepada Cawangan Pembangunan')
        ->assertSee('name="dates[dokumen_asal_dihantar_acknowledged]"', false)
        ->assertSee('Hantar Semula ke Ibu Pejabat')
        ->assertSee('Simpan')
        ->assertSee(route('status-permohonan.negeri-acknowledgements-autosave', $contract, false))
        ->assertSee(route('status-permohonan.return-hq', $contract, false));
});

test('admin negeri autosave persists partial draft acknowledgements', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-23 20:00:00', 'UTC'));

    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);
    $contract->update([
        'negeri_draft_acknowledgements' => [
            'draf_akhir_diterima_acknowledged' => true,
        ],
    ]);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('checked', false);

    $this->actingAs($admin)
        ->patchJson(route('status-permohonan.negeri-acknowledgements-autosave', $contract), [
            'acknowledgements' => [
                'draf_akhir_diterima_acknowledged' => '1',
                'dokumen_perjanjian_disediakan_acknowledged' => '1',
                'dokumen_perjanjian_ditandatangani_acknowledged' => '0',
                'dokumen_asal_dihantar_acknowledged' => '0',
                'dates' => [
                    'dokumen_perjanjian_disediakan_acknowledged' => '2026-01-15',
                ],
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Data disimpan');

    $saved = $contract->fresh()->negeri_draft_acknowledgements;

    expect($saved['draf_akhir_diterima_acknowledged'])->toBeTrue()
        ->and($saved['dokumen_perjanjian_disediakan_acknowledged'])->toBeTrue()
        ->and($saved['dokumen_perjanjian_ditandatangani_acknowledged'])->toBeFalse()
        ->and($saved['dates']['draf_akhir_diterima_acknowledged'])->toBe('2026-10-24')
        ->and($saved['dates']['dokumen_perjanjian_disediakan_acknowledged'])->toBe('2026-01-15')
        ->and($saved['dates'])->not->toHaveKey('dokumen_perjanjian_ditandatangani_acknowledged')
        ->and($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);

    Carbon::setTestNow();
});

function negeriReturnDraftAcknowledgements(): array
{
    return [
        'draf_akhir_diterima_acknowledged' => '1',
        'dokumen_perjanjian_disediakan_acknowledged' => '1',
        'dokumen_perjanjian_ditandatangani_acknowledged' => '1',
        'dokumen_asal_dihantar_acknowledged' => '1',
        'dates' => [
            'dokumen_asal_dihantar_acknowledged' => '2026-04-09',
        ],
    ];
}

test('admin negeri returns draft to hq after ticking acknowledgement checkbox', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);

    $this->actingAs($admin)
        ->post(route('status-permohonan.return-hq', $contract), negeriReturnDraftAcknowledgements())
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    $contract->refresh();

    expect($contract->workflow_tahap)->toBe(RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ)
        ->and($contract->applicationStatusLabel())->toBe(RentalContract::DRAF_DIKEMBALIKAN_HQ_STATUS_LABEL)
        ->and($contract->workflowLabel())->toBe(RentalContract::DRAF_DIKEMBALIKAN_HQ_STATUS_LABEL)
        ->and($contract->negeri_draft_acknowledgements['draf_akhir_diterima_acknowledged'])->toBeTrue()
        ->and($contract->negeri_draft_acknowledgements['dokumen_perjanjian_disediakan_acknowledged'])->toBeTrue()
        ->and($contract->negeri_draft_acknowledgements['dokumen_perjanjian_ditandatangani_acknowledged'])->toBeTrue()
        ->and($contract->negeri_draft_acknowledgements['dokumen_asal_dihantar_acknowledged'])->toBeTrue()
        ->and($contract->negeri_draft_acknowledgements['dates']['dokumen_asal_dihantar_acknowledged'])->toBe('2026-04-09');

    $stillWithNegeri = createStatusListContract('Johor', RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);
    $search = $this->actingAs($admin)
        ->get(route('status-permohonan.index', ['search' => 'Tandatangan Penyewa']));

    expect($search->viewData('contracts')->pluck('id')->all())
        ->toContain($contract->id)
        ->not->toContain($stillWithNegeri->id);
});

test('completed negeri acknowledgements stay visible to negeri and ibu pejabat', function () {
    $negeri = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $hq = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);
    $contract->update([
        'negeri_draft_acknowledgements' => [
            'draf_akhir_diterima_acknowledged' => true,
            'dokumen_perjanjian_disediakan_acknowledged' => true,
            'dokumen_perjanjian_ditandatangani_acknowledged' => true,
            'dokumen_asal_dihantar_acknowledged' => true,
            'dates' => [
                'dokumen_asal_dihantar_acknowledged' => '2026-03-02',
            ],
        ],
    ]);

    foreach ([$negeri, $hq] as $user) {
        $this->actingAs($user)
            ->get(route('status-permohonan.review', $contract))
            ->assertSuccessful()
            ->assertSee('Draf perjanjian telah diluluskan dan tindakan Negeri telah selesai.')
            ->assertSee('Draf akhir diterima untuk penyediaan dokumen perjanjian')
            ->assertSee('3 Salinan Dokumen Perjanjian telah disediakan')
            ->assertSee('Dokumen Perjanjian telah ditandatangani oleh pemilik premis')
            ->assertSee('Dokumen perjanjian telah dihantar melalui kurier / Serahan tangan kepada Cawangan Pembangunan')
            ->assertSee('02/03/2026')
            ->assertSee('disabled', false)
            ->assertDontSee('Hantar Semula ke Ibu Pejabat');
    }
});

test('negeri acknowledgement autosave rejects an invalid date', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);

    $this->actingAs($admin)
        ->patchJson(route('status-permohonan.negeri-acknowledgements-autosave', $contract), [
            'acknowledgements' => [
                'draf_akhir_diterima_acknowledged' => '1',
                'dates' => [
                    'draf_akhir_diterima_acknowledged' => '15/01/2026',
                ],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('acknowledgements.dates.draf_akhir_diterima_acknowledged');
});

test('admin negeri must tick acknowledgement checkbox before returning draft', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.return-hq', $contract), [])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors([
            'draf_akhir_diterima_acknowledged',
            'dokumen_perjanjian_disediakan_acknowledged',
            'dokumen_perjanjian_ditandatangani_acknowledged',
            'dokumen_asal_dihantar_acknowledged',
        ]);

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);
});

test('admin negeri cannot return draft from another negeri', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Selangor', RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);

    $this->actingAs($admin)
        ->post(route('status-permohonan.return-hq', $contract), negeriReturnDraftAcknowledgements())
        ->assertNotFound();
});

test('admin negeri cannot return draft when not in draf perjanjian lulus stage', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);

    $this->actingAs($admin)
        ->post(route('status-permohonan.return-hq', $contract), negeriReturnDraftAcknowledgements())
        ->assertForbidden();
});

test('review page shows progress stepper reflecting current stage', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('Kemajuan Permohonan')
        ->assertSee('Permohonan Baru')
        ->assertSee('Semakan Ibu Pejabat')
        ->assertSee('Penyediaan Draf')
        ->assertSee('Dalam tindakan PUU')
        ->assertSee('Pengesahan & Tandatangan')
        ->assertSee('Mati Setem')
        ->assertSee('Selesai')
        ->assertDontSee('Pindaan Berdasarkan PUU');

    expect($contract->draftAgreementCurrentStepIndex())->toBe(5);

    $steps = $contract->draftAgreementProgressSteps();
    expect($steps)->toHaveCount(8)
        ->and($steps[0]['state'])->toBe('completed')
        ->and($steps[5]['state'])->toBe('current')
        ->and($steps[6]['state'])->toBe('upcoming');
});

test('review page stepper shows dalam tindakan puu at semakan stage', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_SEMAKAN_PUU);
    $contract->update(['semakan_count' => 1]);

    expect($contract->draftAgreementCurrentStepIndex())->toBe(3);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('Dalam tindakan PUU')
        ->assertSee('Semakan PUU');
});

test('status list kemajuan uses overall lifecycle progress not proceed-only percent', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);

    $pendingProceed = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_PROCEED_NEGERI);
    $pendingHq = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);
    $draftPrep = createStatusListContract('Johor', RentalContract::WORKFLOW_PENYEDIAAN_DRAF_PERJANJIAN);
    $returned = createStatusListContract('Johor', RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);
    $completed = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_NEGERI);

    expect($pendingProceed->overallProgressPercent())->toBe(0)
        ->and($pendingHq->overallProgressPercent())->toBe(14)
        ->and($draftPrep->overallProgressPercent())->toBe(29)
        ->and($returned->overallProgressPercent())->toBe(71)
        ->and($completed->overallProgressPercent())->toBe(100)
        ->and($pendingHq->adminListProgressWidthPercent())->toBe(14);

    $this->actingAs($admin)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee('14%')
        ->assertSee('29%')
        ->assertSee('71%')
        ->assertSee('100%');
});

function hqFinalizeAcknowledgements(): array
{
    return [
        HqDraftAcknowledgements::TERIMA_PERJANJIAN_PEMILIK => '1',
        HqDraftAcknowledgements::DIHANTAR_PKP_SAKSI => '1',
        HqDraftAcknowledgements::DIHANTAR_TKPP_PENYEWA => '1',
        HqDraftAcknowledgements::DIKEMBALIKAN_NEGERI => '1',
        'dates' => [
            HqDraftAcknowledgements::DIKEMBALIKAN_NEGERI => '2026-05-01',
        ],
    ];
}

test('admin hq sees the replacement finalize actions with a date on the right', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('Cawangan Pembangunan terima Perjanjian yang telah ditandatangani oleh Pemilik Premis')
        ->assertSee('Perjanjian dihantar ke Pejabat PKP untuk tandatangan Saksi')
        ->assertSee('Perjanjian dihantar ke Pejabat TKPP untuk tandatangan Penyewa')
        ->assertSee('Perjanjian dikembalikan ke AADK Negeri untuk tindakan mati setem dan edaran kepada Pemilik Premis')
        ->assertDontSee('1 salinan perjanjian dihantar ke Cawangan Pembangunan AADK')
        ->assertSee('name="dates['.HqDraftAcknowledgements::DIHANTAR_TKPP_PENYEWA.']"', false)
        ->assertSee('Hantar ke Negeri')
        ->assertSee('Mati Setem')
        ->assertSee('Simpan')
        ->assertSee(route('status-permohonan.hq-acknowledgements-autosave', $contract, false))
        ->assertSee(route('status-permohonan.finalize', $contract, false));
});

test('admin hq autosave persists partial draft acknowledgements', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-23 20:00:00', 'UTC'));

    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);

    $this->actingAs($admin)
        ->patchJson(route('status-permohonan.hq-acknowledgements-autosave', $contract), [
            'acknowledgements' => [
                HqDraftAcknowledgements::TERIMA_PERJANJIAN_PEMILIK => '1',
                HqDraftAcknowledgements::DIHANTAR_PKP_SAKSI => '0',
                HqDraftAcknowledgements::DIHANTAR_TKPP_PENYEWA => '1',
                HqDraftAcknowledgements::DIKEMBALIKAN_NEGERI => '0',
                'dates' => [
                    HqDraftAcknowledgements::DIHANTAR_TKPP_PENYEWA => '2026-03-18',
                ],
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Data disimpan');

    $saved = $contract->fresh()->hq_draft_acknowledgements;

    expect($saved[HqDraftAcknowledgements::TERIMA_PERJANJIAN_PEMILIK])->toBeTrue()
        ->and($saved[HqDraftAcknowledgements::DIHANTAR_PKP_SAKSI])->toBeFalse()
        ->and($saved[HqDraftAcknowledgements::DIHANTAR_TKPP_PENYEWA])->toBeTrue()
        ->and($saved[HqDraftAcknowledgements::DIKEMBALIKAN_NEGERI])->toBeFalse()
        ->and($saved['dates'][HqDraftAcknowledgements::TERIMA_PERJANJIAN_PEMILIK])->toBe('2026-10-24')
        ->and($saved['dates'][HqDraftAcknowledgements::DIHANTAR_TKPP_PENYEWA])->toBe('2026-03-18')
        ->and($saved['dates'])->not->toHaveKey(HqDraftAcknowledgements::DIHANTAR_PKP_SAKSI)
        ->and($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);

    Carbon::setTestNow();
});

test('admin hq finalizes application into mati setem after ticking all acknowledgement actions', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Melaka', 'name' => 'Admin Melaka Selesai']);
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);
    $contract->update(['admin_negeri_user_id' => $negeriAdmin->id, 'hq_approved_at' => now()]);

    $this->actingAs($admin)
        ->post(route('status-permohonan.finalize', $contract), hqFinalizeAcknowledgements())
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_MATI_SETEM)
        ->and($contract->fresh()->isHqApproved())->toBeFalse()
        ->and($contract->fresh()->hq_draft_acknowledgements[HqDraftAcknowledgements::TERIMA_PERJANJIAN_PEMILIK])->toBeTrue()
        ->and($contract->fresh()->hq_draft_acknowledgements[HqDraftAcknowledgements::DIHANTAR_PKP_SAKSI])->toBeTrue()
        ->and($contract->fresh()->hq_draft_acknowledgements[HqDraftAcknowledgements::DIHANTAR_TKPP_PENYEWA])->toBeTrue()
        ->and($contract->fresh()->hq_draft_acknowledgements[HqDraftAcknowledgements::DIKEMBALIKAN_NEGERI])->toBeTrue()
        ->and($contract->fresh()->hq_draft_acknowledgements['dates'][HqDraftAcknowledgements::DIKEMBALIKAN_NEGERI])->toBe('2026-05-01');
});

test('admin negeri sends completed mati setem to ibu pejabat', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Melaka', 'name' => 'Admin Melaka Hantar']);
    $hq = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MATI_SETEM);
    $contract->update(['admin_negeri_user_id' => $negeriAdmin->id]);
    $contract->premise->update(['nama_ptj' => 'Premis Belum Kontrak Aktif']);

    $this->actingAs($negeriAdmin)
        ->post(route('status-permohonan.complete-mati-setem', $contract), [
            'mati_setem_lhdn_acknowledged' => '1',
            'edaran_pemilik_acknowledged' => '1',
            'salinan_dihantar_cawangan_pembangunan_acknowledged' => '1',
            'dates' => [
                'salinan_dihantar_cawangan_pembangunan_acknowledged' => '2026-04-09',
            ],
        ])
        ->assertRedirect(route('status-permohonan.index'))
        ->assertSessionHas('success');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_PENGESAHAN_IBU_PEJABAT)
        ->and($contract->fresh()->isHqApproved())->toBeFalse()
        ->and($contract->fresh()->status_aktif)->toBe('dalam_proses')
        ->and($contract->fresh()->applicationStatusLabel())->toBe('Menunggu pengesahan Ibu Pejabat')
        ->and($contract->fresh()->negeri_mati_setem_acknowledgements['mati_setem_lhdn_acknowledged'])->toBeTrue()
        ->and($contract->fresh()->negeri_mati_setem_acknowledgements['edaran_pemilik_acknowledged'])->toBeTrue()
        ->and($contract->fresh()->negeri_mati_setem_acknowledgements['salinan_dihantar_cawangan_pembangunan_acknowledged'])->toBeTrue()
        ->and($contract->fresh()->negeri_mati_setem_acknowledgements['dates']['salinan_dihantar_cawangan_pembangunan_acknowledged'])->toBe('2026-04-09');

    $kontrakIds = $this->actingAs($negeriAdmin)
        ->get(route('kontrak-sewaan.index'))
        ->assertSuccessful()
        ->viewData('contracts')
        ->pluck('id')
        ->all();

    $statusIds = $this->actingAs($hq)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->assertSee('Menunggu pengesahan Ibu Pejabat')
        ->viewData('contracts')
        ->pluck('id')
        ->all();

    expect($kontrakIds)->not->toContain($contract->id)
        ->and($statusIds)->toContain($contract->id);
});

test('admin hq completes the final stamp confirmation and moves the application into kontrak aktif', function () {
    $negeriAdmin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Melaka', 'name' => 'Admin Melaka Akhir']);
    $hq = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_PENGESAHAN_IBU_PEJABAT);
    $contract->update(['admin_negeri_user_id' => $negeriAdmin->id]);

    $this->actingAs($hq)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('1 Salinan Dokumen Perjanjian yang telah dimatikan setem diterima dari AADK Negeri')
        ->assertSee('Perjanjian telah dimuat naik ke dalam Sistem PROMIS')
        ->assertSee('Simpan')
        ->assertSee('Selesai')
        ->assertDontSee('Hantar ke Ibu Pejabat');

    $this->actingAs($hq)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.complete-hq-mati-setem', $contract), [
            HqMatiSetemAcknowledgements::SALINAN_DITERIMA => '1',
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors(HqMatiSetemAcknowledgements::DIMUAT_NAIK_SISTEM_PREMIS);

    expect($contract->fresh()->isHqApproved())->toBeFalse();

    $this->actingAs($negeriAdmin)
        ->post(route('status-permohonan.complete-hq-mati-setem', $contract), [
            HqMatiSetemAcknowledgements::SALINAN_DITERIMA => '1',
            HqMatiSetemAcknowledgements::DIMUAT_NAIK_SISTEM_PREMIS => '1',
        ])
        ->assertForbidden();

    $this->actingAs($hq)
        ->post(route('status-permohonan.complete-hq-mati-setem', $contract), [
            HqMatiSetemAcknowledgements::SALINAN_DITERIMA => '1',
            HqMatiSetemAcknowledgements::DIMUAT_NAIK_SISTEM_PREMIS => '1',
            'dates' => [
                HqMatiSetemAcknowledgements::DIMUAT_NAIK_SISTEM_PREMIS => '2026-04-10',
            ],
        ])
        ->assertRedirect(route('kontrak-sewaan.index'))
        ->assertSessionHas('success');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_NEGERI)
        ->and($contract->fresh()->isHqApproved())->toBeTrue()
        ->and($contract->fresh()->status_aktif)->toBe('aktif')
        ->and($contract->fresh()->hq_mati_setem_acknowledgements[HqMatiSetemAcknowledgements::SALINAN_DITERIMA])->toBeTrue()
        ->and($contract->fresh()->hq_mati_setem_acknowledgements[HqMatiSetemAcknowledgements::DIMUAT_NAIK_SISTEM_PREMIS])->toBeTrue()
        ->and($contract->fresh()->hq_mati_setem_acknowledgements['dates'][HqMatiSetemAcknowledgements::DIMUAT_NAIK_SISTEM_PREMIS])->toBe('2026-04-10');

    $hqKontrakIds = $this->actingAs($hq)
        ->get(route('kontrak-sewaan.index'))
        ->assertSuccessful()
        ->viewData('contracts')
        ->pluck('id')
        ->all();

    $hqStatusIds = $this->actingAs($hq)
        ->get(route('status-permohonan.index'))
        ->assertSuccessful()
        ->viewData('contracts')
        ->pluck('id')
        ->all();

    $negeriKontrakIds = $this->actingAs($negeriAdmin)
        ->get(route('kontrak-sewaan.index'))
        ->assertSuccessful()
        ->viewData('contracts')
        ->pluck('id')
        ->all();

    expect($hqKontrakIds)->toContain($contract->id)
        ->and($hqStatusIds)->not->toContain($contract->id)
        ->and($negeriKontrakIds)->toContain($contract->id);
});

test('admin negeri sees the third mati setem checkbox with a date on the right', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Melaka']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MATI_SETEM);
    $contract->update(['admin_negeri_user_id' => $admin->id]);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('3 Salinan Dokumen Perjanjian telah dimatikan setem di LHDN')
        ->assertSee('1 Salinan Dokumen Perjanjian telah diedar kepada Pemilik Premis')
        ->assertSee('Salinan dihantar ke Cawangan Pembangunan melalui Pos/Kourier')
        ->assertSee('name="dates[salinan_dihantar_cawangan_pembangunan_acknowledged]"', false)
        ->assertSee('Hantar ke Ibu Pejabat');
});

test('admin negeri autosave stores the mati setem date beside a ticked checkbox', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-23 20:00:00', 'UTC'));

    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Melaka']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MATI_SETEM);
    $contract->update(['admin_negeri_user_id' => $admin->id]);

    $this->actingAs($admin)
        ->patchJson(route('status-permohonan.mati-setem-autosave', $contract), [
            'acknowledgements' => [
                'mati_setem_lhdn_acknowledged' => '1',
                'edaran_pemilik_acknowledged' => '0',
                'salinan_dihantar_cawangan_pembangunan_acknowledged' => '1',
                'dates' => [
                    'salinan_dihantar_cawangan_pembangunan_acknowledged' => '2026-02-11',
                ],
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('success', true);

    $saved = $contract->fresh()->negeri_mati_setem_acknowledgements;

    expect($saved['mati_setem_lhdn_acknowledged'])->toBeTrue()
        ->and($saved['edaran_pemilik_acknowledged'])->toBeFalse()
        ->and($saved['salinan_dihantar_cawangan_pembangunan_acknowledged'])->toBeTrue()
        ->and($saved['dates']['mati_setem_lhdn_acknowledged'])->toBe('2026-10-24')
        ->and($saved['dates']['salinan_dihantar_cawangan_pembangunan_acknowledged'])->toBe('2026-02-11')
        ->and($saved['dates'])->not->toHaveKey('edaran_pemilik_acknowledged');

    Carbon::setTestNow();
});

test('admin negeri cannot complete mati setem without the third acknowledgement', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Melaka']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MATI_SETEM);

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.complete-mati-setem', $contract), [
            'mati_setem_lhdn_acknowledged' => '1',
            'edaran_pemilik_acknowledged' => '1',
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors('salinan_dihantar_cawangan_pembangunan_acknowledged');

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_MATI_SETEM);
});

test('admin hq must tick every acknowledgement before finalizing', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);

    $this->actingAs($admin)
        ->from(route('status-permohonan.review', $contract))
        ->post(route('status-permohonan.finalize', $contract), [
            HqDraftAcknowledgements::TERIMA_PERJANJIAN_PEMILIK => '1',
            HqDraftAcknowledgements::DIHANTAR_PKP_SAKSI => '1',
            HqDraftAcknowledgements::DIHANTAR_TKPP_PENYEWA => '1',
        ])
        ->assertRedirect(route('status-permohonan.review', $contract))
        ->assertSessionHasErrors(HqDraftAcknowledgements::DIKEMBALIKAN_NEGERI);

    expect($contract->fresh()->workflow_tahap)->toBe(RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);
});

test('admin hq cannot finalize when not in returned draft stage', function () {
    $admin = User::factory()->create(['role' => 'admin_hq']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_DRAF_PERJANJIAN_LULUS);

    $this->actingAs($admin)
        ->post(route('status-permohonan.finalize', $contract), hqFinalizeAcknowledgements())
        ->assertForbidden();
});

test('admin negeri cannot finalize application', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Melaka']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_DRAF_DIKEMBALIKAN_HQ);

    $this->actingAs($admin)
        ->post(route('status-permohonan.finalize', $contract), hqFinalizeAcknowledgements())
        ->assertForbidden();
});

test('admin negeri cannot edit application after it has been sent to hq', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->get(route('application.edit', $contract))
        ->assertForbidden();
});

test('admin negeri can view review page while application waits for hq', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Johor', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertSuccessful()
        ->assertSee('Semakan Ibu Pejabat')
        ->assertDontSee('Permohonan kepada MOF')
        ->assertSee('Permohonan ini sedang menunggu semakan Ibu Pejabat.')
        ->assertDontSee('Teruskan Dengan Draf Perjanjian')
        ->assertDontSee(route('status-permohonan.approve', $contract, false));
});

test('admin negeri cannot view hq review for another negeri', function () {
    $admin = User::factory()->create(['role' => 'admin_negeri', 'negeri' => 'Johor']);
    $contract = createStatusListContract('Melaka', RentalContract::WORKFLOW_MENUNGGU_SEMAKAN_HQ);

    $this->actingAs($admin)
        ->get(route('status-permohonan.review', $contract))
        ->assertNotFound();
});
