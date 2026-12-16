<?php

namespace App\Console\Commands;

use App\Models\Claim;
use App\Services\Research\KumoTabularService;
use Illuminate\Console\Command;

class TestKumoTabularCommand extends Command
{
    protected $signature = 'kumo:test
                            {claim? : Claim internal ID or database ID (defaults to the latest claim)}';

    protected $description = 'Test the NVIDIA Kumo Tabular advisory claim-outcome prediction';

    public function handle(KumoTabularService $kumo): int
    {
        $key = trim((string) config('services.kumo_tabular.key', ''));
        if ($key === '') {
            $this->error('Kumo Tabular API key not configured (KUMO_TABULAR_API_KEY / NVIDIA_API_KEY).');

            return self::FAILURE;
        }

        $argument = trim((string) $this->argument('claim'));
        $claim = $argument !== ''
            ? Claim::where('internal_id', $argument)->orWhere('id', $argument)->first()
            : Claim::latest('id')->first();

        if (! $claim) {
            $this->error('No claim found to predict.');

            return self::FAILURE;
        }

        $this->info('Predicting advisory outcome for claim '.$claim->internal_id.'…');
        $result = $kumo->predictClaimOutcome($claim);

        if ($result['error'] !== null) {
            $this->error($result['error']);
            $this->line('Context claims used: '.$result['context_size']);

            return self::FAILURE;
        }

        $this->info('Prediction: '.$result['prediction']);
        if ($result['probabilities']) {
            foreach ($result['probabilities'] as $label => $probability) {
                $this->line(sprintf('  • %s: %.1f%%', $label, $probability * 100));
            }
        }
        $this->line('Context claims used: '.$result['context_size']);
        $this->line('Advisory only — a human assessor decides.');

        return self::SUCCESS;
    }
}
