@extends('layouts.app')

@section('title', 'Import Data Premis')
@section('header_title', 'Import Data Premis')
@section('header_subtitle', 'Muat naik pangkalan data premis sewaan')

@section('content')
<div class="mx-auto max-w-2xl space-y-4">
    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
        Fungsi ini hanya untuk <strong class="font-medium text-slate-800">admin@esewa.test</strong>.
        Fail dibaca daripada helaian <strong class="font-medium text-slate-800">{{ $sheet }}</strong>.
        Import semula fail yang sama mengemas kini rekod sedia ada.
    </div>

    @if(session('import_warnings'))
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <p class="font-medium">Amaran import</p>
            <ul class="mt-2 list-inside list-disc space-y-1">
                @foreach(session('import_warnings') as $warning)
                    <li>{{ $warning }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form id="premise-import-form" method="POST" action="{{ route('users.audit-log.import.store') }}" enctype="multipart/form-data" class="glass-card p-6">
        @csrf
        <h1 class="text-xl font-bold text-slate-800">Import pangkalan data premis</h1>
        <p class="mt-2 text-sm text-slate-600">Pilih fail Excel pangkalan data premis sewaan AADK.</p>

        <div class="mt-6">
            <label for="fail" class="mb-1 block text-sm font-medium text-slate-700">
                Fail Excel * (maksimum {{ \App\Support\UploadLimits::humanEffectiveLimit() }})
            </label>
            <input
                type="file"
                name="fail"
                id="fail"
                required
                accept=".xlsx,.xls,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel"
                class="glass-input w-full rounded-xl px-3 py-2 text-sm"
            >
            @include('partials.file-size-guard', [
                'inputId' => 'fail',
                'errorId' => 'fail-size-error',
                'formId' => 'premise-import-form',
            ])
            @error('fail')
                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
            @enderror
        </div>

        <div class="mt-6 flex gap-3">
            <button type="submit" class="glass-btn-primary rounded-xl px-4 py-2 text-sm font-medium">Import</button>
            <a href="{{ route('users.audit-log') }}" class="glass-btn-secondary rounded-xl px-4 py-2 text-sm font-medium">Kembali ke Log Audit</a>
        </div>
    </form>
</div>
@endsection
