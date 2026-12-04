<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportPremiseWorkbookRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\PremiseImportAccess;
use App\Support\PremiseWorkbookImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class PremiseWorkbookImportController extends Controller
{
    public function create(Request $request): View
    {
        abort_unless(PremiseImportAccess::allows($request->user()), 403);

        return view('audit-log.import', [
            'sheet' => PremiseWorkbookImporter::DEFAULT_SHEET,
        ]);
    }

    public function store(ImportPremiseWorkbookRequest $request, PremiseWorkbookImporter $importer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var UploadedFile $file */
        $file = $request->file('fail');
        $path = $this->spreadsheetCopy($file);

        try {
            $result = $importer->import(
                $path,
                PremiseWorkbookImporter::DEFAULT_SHEET,
                require database_path('data/aadk_daerah.php'),
                $user,
            );
        } catch (RuntimeException $exception) {
            return redirect()
                ->route('users.audit-log.import')
                ->with('error', $exception->getMessage());
        } catch (Throwable) {
            return redirect()
                ->route('users.audit-log.import')
                ->with('error', 'Fail Excel tidak dapat dibaca. Pastikan fail ialah pangkalan data premis.');
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        ActivityLogger::log(
            $user,
            'premise_workbook_imported',
            sprintf(
                'Pangkalan data premis diimport daripada %s. %d baharu, %d dikemas kini.',
                $file->getClientOriginalName(),
                $result['created'],
                $result['updated'],
            ),
            [
                'fail' => $file->getClientOriginalName(),
                'helaian' => PremiseWorkbookImporter::DEFAULT_SHEET,
                'baharu' => $result['created'],
                'dikemas_kini' => $result['updated'],
            ],
            $user,
        );

        return redirect()
            ->route('users.audit-log.import')
            ->with('success', sprintf(
                'Import selesai. %d premis baharu, %d premis dikemas kini.',
                $result['created'],
                $result['updated'],
            ))
            ->with('import_warnings', $result['warnings']);
    }

    private function spreadsheetCopy(UploadedFile $file): string
    {
        $temporary = tempnam(sys_get_temp_dir(), 'premis');
        $path = $temporary.'.xlsx';
        copy($file->getRealPath(), $path);

        if (is_file($temporary)) {
            unlink($temporary);
        }

        return $path;
    }
}
