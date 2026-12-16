<?php

namespace App\Console\Commands;

use App\Services\Research\NemotronEmbedService;
use Illuminate\Console\Command;

class RebuildNemotronEmbeddingsCommand extends Command
{
    protected $signature = 'nemotron:embed-rebuild';

    protected $description = 'Rebuild Nemotron 8B embeddings for EoC events and court decisions';

    public function handle(NemotronEmbedService $embeddings): int
    {
        $this->info('Rebuilding Nemotron 8B semantic index…');

        $stats = $embeddings->rebuildAll();

        $this->info('Indexed EoC events: '.$stats['eoc_event']);
        $this->info('Indexed court decisions: '.$stats['court_decision']);

        if ($stats['errors'] !== []) {
            $this->warn('Records without embeddings: '.count($stats['errors']));
            foreach (array_slice($stats['errors'], 0, 20) as $error) {
                $this->line('  • '.$error);
            }

            return self::FAILURE;
        }

        $this->info('Nemotron embedding index rebuilt successfully.');

        return self::SUCCESS;
    }
}
