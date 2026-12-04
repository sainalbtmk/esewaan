<?php

namespace App\Console\Commands;

use App\Support\PremiseWorkbookImporter;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class ImportPremisCommand extends Command
{
    protected $signature = 'premis:import
        {file : Laluan fail Excel pangkalan data premis}
        {--sheet=ALL (76) : Nama helaian yang hendak diimport}';

    protected $description = 'Import pangkalan data premis sewaan AADK ke dalam jadual premis dan kontrak';

    public function handle(PremiseWorkbookImporter $importer): int
    {
        $path = (string) $this->argument('file');
        $sheet = (string) $this->option('sheet');

        if (! is_file($path)) {
            $this->error('Fail tidak dijumpai: '.$path);

            return self::FAILURE;
        }

        $this->info('Membaca '.$sheet.' daripada '.$path);

        try {
            $result = $importer->import($path, $sheet, require database_path('data/aadk_daerah.php'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Selesai. %d premis baharu, %d premis dikemas kini.',
            $result['created'],
            $result['updated'],
        ));

        $this->table(
            ['Negeri', 'Bilangan'],
            collect($result['by_negeri'])->map(fn (int $count, string $negeri): array => [$negeri, $count])->values()->all(),
        );

        $this->table(
            ['Rumusan', 'Bilangan'],
            collect($result['by_rumusan'])->map(fn (int $count, string $rumusan): array => [$rumusan, $count])->values()->all(),
        );

        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        return self::SUCCESS;
    }
}
