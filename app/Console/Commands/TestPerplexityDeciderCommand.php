<?php

namespace App\Console\Commands;

use App\Services\Research\PerplexityDecider;
use Illuminate\Console\Command;

class TestPerplexityDeciderCommand extends Command
{
    protected $signature = 'perplexity:test
                            {state? : Text state to evaluate (defaults to a sample disruption report)}';

    protected $description = 'Test the NVIDIA Perplexity Decider (structured decisions) integration';

    public function handle(PerplexityDecider $decider): int
    {
        $state = (string) ($this->argument('state') ?: implode(' ', [
            'Flight BA2490 from London Heathrow to Rome was cancelled after a technical fault',
            'was found during pre-flight checks. The airline offered rebooking for the next day.',
        ]));

        $questions = [
            'technical_fault' => [
                'type' => 'noul',
                'instructions' => 'Is the cancellation attributed to an airline technical fault rather than extraordinary circumstances?',
                'criteria' => [
                    'true' => 'The text attributes the disruption to an airline-controlled technical or maintenance issue.',
                    'false' => 'The text attributes it to weather, ATC, strike, security, or another external cause.',
                ],
            ],
            'event_category' => [
                'type' => 'choice',
                'instructions' => 'Which category best describes the disruption?',
                'criteria' => [
                    'technical' => 'Aircraft technical fault or maintenance issue',
                    'weather' => 'Weather conditions',
                    'strike' => 'Industrial action',
                    'atc' => 'Air traffic control restriction',
                    'security' => 'Security incident',
                    'other' => 'None of the above',
                ],
            ],
        ];

        $this->info('Calling Perplexity Decider…');
        $result = $decider->decide($state, $questions);

        if ($result['error'] !== null) {
            $this->error($result['error']);

            return self::FAILURE;
        }

        $this->info('Success — answers from '.$result['model'].'.');

        foreach ($result['answers'] as $name => $answer) {
            $type = $answer['type'] ?? 'unknown';

            if ($type === 'noul') {
                $this->line(sprintf('  • %s: P(yes) = %.4f', $name, (float) ($answer['noul'] ?? 0)));
            } elseif ($type === 'choice') {
                $this->line(sprintf(
                    '  • %s: %s (confidence %.4f)',
                    $name,
                    (string) ($answer['choice'] ?? '?'),
                    (float) ($answer['confidence'] ?? 0)
                ));
            } elseif ($type === 'score') {
                $this->line(sprintf(
                    '  • %s: score %.3f (confidence %.4f)',
                    $name,
                    (float) ($answer['score'] ?? 0),
                    (float) ($answer['confidence'] ?? 0)
                ));
            } else {
                $this->line('  • '.$name.': '.json_encode($answer));
            }
        }

        if ($result['usage']) {
            $this->line('Usage: '.json_encode($result['usage']));
        }

        return self::SUCCESS;
    }
}
