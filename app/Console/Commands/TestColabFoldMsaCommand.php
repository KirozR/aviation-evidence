<?php

namespace App\Console\Commands;

use App\Services\Research\ColabFoldMsaSearch;
use Illuminate\Console\Command;

class TestColabFoldMsaCommand extends Command
{
    protected $signature = 'colabfold:test
                            {sequence? : Protein sequence or FASTA (defaults to a short sample)}
                            {--format= : Comma-separated alignment formats, e.g. a3m,fasta}';

    protected $description = 'Test the NVIDIA ColabFold MSA Search integration with a protein sequence';

    public function handle(ColabFoldMsaSearch $msa): int
    {
        $sequence = (string) ($this->argument('sequence') ?: 'SGSMKTAISLPDETFDRVSRRASELGMSRSEFFTKAAQR');

        $options = [];
        if ($this->option('format')) {
            $options['output_alignment_formats'] = array_values(array_filter(array_map(
                'trim',
                explode(',', (string) $this->option('format'))
            )));
        }

        $this->info('Calling ColabFold MSA Search…');
        $result = $msa->search($sequence, $options);

        if ($result['error'] !== null) {
            $this->error($result['error']);
            if ($result['endpoint']) {
                $this->line('Endpoint: '.$result['endpoint']);
            }

            return self::FAILURE;
        }

        $this->info('Success — '.count($result['results']).' alignment(s) returned from '.$result['endpoint'].'.');

        foreach ($result['results'] as $row) {
            $this->line(sprintf('  • %s — %d sequences', $row['title'], $row['sequences']));
        }

        if ($result['metrics']) {
            $this->line('Metrics: '.json_encode($result['metrics']));
        }

        return self::SUCCESS;
    }
}
