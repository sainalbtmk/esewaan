<?php

namespace App\Http\Requests;

use App\Support\PremiseImportAccess;
use App\Support\UploadLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\File;

class ImportPremiseWorkbookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return PremiseImportAccess::allows($this->user());
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'fail' => [
                'required',
                File::types(['xlsx', 'xls'])->max(UploadLimits::effectiveMaxKilobytes()),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $limit = UploadLimits::humanEffectiveLimit();

        return [
            'fail.required' => 'Sila pilih fail Excel.',
            'fail.mimes' => 'Hanya fail Excel (.xlsx atau .xls) dibenarkan.',
            'fail.extensions' => 'Hanya fail Excel (.xlsx atau .xls) dibenarkan.',
            'fail.max' => "Saiz fail tidak boleh melebihi {$limit}.",
        ];
    }
}
