<?php

namespace App\Services\Research;

/**
 * Perplexity Decider — structured decisions via NVIDIA's Perplexity Decider
 * endpoint (POST /v1/decisions).
 *
 * Supports three answer types:
 *   - noul:    binary yes/no with probability P(yes)
 *   - choice:  multi-class choice with confidence
 *   - score:   numeric score 0..1 with confidence
 *
 * Usage:
 *   $decider->decide($stateText, $questions)
 *     $questions = [
 *       'question_name' => [
 *         'type' => 'noul|choice|score',
 *         'instructions' => '...',
 *         'criteria' => [...],   // map of label => description (or list for score)
 *       ],
 *     ];
 *
 * Returns:
 *   [
 *     'model' => string|null,
 *     'answers' => ['name' => ['type' => ..., ...]],
 *     'usage' => array|null,
 *     'error' => string|null,
 *   ]
 */
class PerplexityDecider
{
    private NvidiaApiClient $client;

    private string $model;

    public function __construct(?NvidiaApiClient $client = null)
    {
        // The decider is called from web requests (PHP's default 30s execution
        // limit), so its HTTP timeout must stay well below that even though
        // the service config defaults to 120s for CLI/batch use.
        $timeout = max(3, min((int) config('services.nemotron_decision.timeout', 12), 12));
        $this->client = $client ?? new NvidiaApiClient(timeout: $timeout, configKey: 'nemotron_decision');
        $this->model = (string) config('services.nemotron_decision.model', 'perplexity-ai/pplx-decider-v1.3');
    }

    /**
     * @param  string  $state  State text describing the situation to decide on.
     * @param  array<string, array<string, mixed>>  $questions  Question definitions.
     * @return array<string, mixed>
     */
    public function decide(string $state, array $questions): array
    {
        if (! (bool) config('services.nvidia_ai_enabled', true)) {
            return [
                'model' => $this->model,
                'answers' => [],
                'usage' => null,
                'error' => 'Hosted AI is disabled.',
            ];
        }

        if (! $this->client->hasApiKey()) {
            return [
                'model' => $this->model,
                'answers' => [],
                'usage' => null,
                'error' => 'NVIDIA decision API key not configured.',
            ];
        }

        if (trim($state) === '') {
            return [
                'model' => $this->model,
                'answers' => [],
                'usage' => null,
                'error' => 'Empty state text.',
            ];
        }

        try {
            $response = $this->client->post('decisions', [
                'model' => $this->model,
                'state' => trim($state),
                'questions' => $questions,
            ]);

            if ($response->failed()) {
                return [
                    'model' => $this->model,
                    'answers' => [],
                    'usage' => null,
                    'error' => 'Perplexity Decider error (HTTP '.$response->status().'): '.$this->client->errorDetail($response),
                ];
            }

            $data = $response->json();
            $answers = is_array($data['answers'] ?? null) ? $data['answers'] : [];
            $usage = is_array($data['usage'] ?? null) ? $data['usage'] : null;
            $model = is_string($data['model'] ?? null) ? $data['model'] : $this->model;

            // Normalise answer shapes so callers can rely on 'type' being present.
            foreach ($answers as $name => $answer) {
                if (! is_array($answer)) {
                    $answers[$name] = ['type' => 'unknown', 'value' => $answer];

                    continue;
                }
                if (! isset($answer['type'])) {
                    if (isset($answer['noul'])) {
                        $answer['type'] = 'noul';
                    } elseif (isset($answer['choice'])) {
                        $answer['type'] = 'choice';
                    } elseif (isset($answer['score'])) {
                        $answer['type'] = 'score';
                    } else {
                        $answer['type'] = 'unknown';
                    }
                    $answers[$name] = $answer;
                }
            }

            return [
                'model' => $model,
                'answers' => $answers,
                'usage' => $usage,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return [
                'model' => $this->model,
                'answers' => [],
                'usage' => null,
                'error' => 'Perplexity Decider error: '.$e->getMessage(),
            ];
        }
    }
}
