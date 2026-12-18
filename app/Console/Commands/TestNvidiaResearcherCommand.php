<?php

namespace App\Console\Commands;

use App\Services\Research\NvidiaResearcher;
use Illuminate\Console\Command;

class TestNvidiaResearcherCommand extends Command
{
    protected $signature = 'nvidia:test
                            {query? : Research query (defaults to a short connectivity prompt)}';

    protected $description = 'Test the NVIDIA NIM researcher (hosted chat model) integration';

    public function handle(NvidiaResearcher $researcher): int
    {
        $query = (string) ($this->argument('query') ?: 'Reply with exactly: OK');

        $this->info('Calling NVIDIA researcher…');
        $result = $researcher->research($query);

        if ($result['error'] !== null) {
            $this->error($result['error']);

            return self::FAILURE;
        }

        $this->info('Success — '.count($result['results']).' result(s) via '.$result['model'].'.');

        foreach ($result['results'] as $row) {
            $text = trim((string) preg_replace('/\s+/', ' ', (string) $row['content']));
            $this->line('  • '.substr($text, 0, 160));
        }

        return self::SUCCESS;
    }
}
