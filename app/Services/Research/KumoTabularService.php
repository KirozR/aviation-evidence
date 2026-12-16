<?php

namespace App\Services\Research;

use App\Models\Claim;
use Illuminate\Support\Facades\Http;

/**
 * NVIDIA Kumo Tabular — in-context tabular foundation model.
 *
 * Predicts an advisory binary outcome for a claim ("pursue" vs
 * "close_or_hold") from already-assessed claims used as labeled context.
 * Advisory only: never the sole basis for a claim decision.
 *
 * Endpoint: POST {base_url}/structured-data/nvidia/kumo-tabular/predictions
 */
class KumoTabularService
{
    private const MIN_CONTEXT_ROWS = 10;

    private const COLUMNS = ['row_id', 'claim_type', 'jurisdiction', 'leg_count', 'total_delay_minutes', 'has_eoc', 'refusal_present', 'compensation_amount', 'target_col'];

    private const SCHEMA_TYPES = [
        'row_id' => 'string',
        'claim_type' => 'string',
        'jurisdiction' => 'string',
        'leg_count' => 'int64',
        'total_delay_minutes' => 'int64',
        'has_eoc' => 'string',
        'refusal_present' => 'string',
        'compensation_amount' => 'int64',
        'target_col' => 'string',
    ];

    /**
     * @return array{status: string, prediction: string|null, probabilities: array<string, float>|null, context_size: int, error: string|null}
     */
    public function predictClaimOutcome(Claim $claim): array
    {
        if (! (bool) config('services.kumo_tabular.enabled', false)) {
            return ['status' => 'disabled', 'prediction' => null, 'probabilities' => null, 'context_size' => 0, 'error' => 'Kumo Tabular disabled (KUMO_TABULAR_ENABLED=false).'];
        }

        if (! (bool) config('services.nvidia_ai_enabled', true)) {
            return $this->errorResult('NVIDIA AI modules are disabled (NVIDIA_AI_ENABLED=false).');
        }

        $key = trim((string) config('services.kumo_tabular.key', ''));
        if ($key === '') {
            return $this->errorResult('Kumo Tabular API key not configured (KUMO_TABULAR_API_KEY / NVIDIA_API_KEY).');
        }

        $claim->loadMissing('legs');

        $contextRows = [];
        $labeled = Claim::with('legs')
            ->whereNotNull('eoc_recommendation')
            ->where('id', '!=', $claim->id)
            ->latest('assessed_at')
            ->limit(500)
            ->get();

        foreach ($labeled as $other) {
            $contextRows[] = $this->rowFor($other, $this->outcomeLabel($other));
        }

        if (count($contextRows) < self::MIN_CONTEXT_ROWS) {
            return $this->errorResult(
                'Insufficient labeled claims for Kumo context ('.count($contextRows).' found, need at least '.self::MIN_CONTEXT_ROWS.' assessed claims with a recommendation).',
                count($contextRows)
            );
        }

        $queryRow = $this->rowFor($claim, null);

        $columns = [];
        foreach (self::SCHEMA_TYPES as $name => $dtype) {
            $columns[$name] = [
                'dtype' => $dtype,
                'stype' => $name === 'row_id' ? 'ID' : ($dtype === 'string' ? 'categorical' : 'numerical'),
            ];
        }

        $payload = [
            'model' => (string) config('services.kumo_tabular.model', 'kumo-tabular'),
            'task' => [
                'kind' => 'classification',
                'target' => [
                    'column_name' => 'target_col',
                    'dtype' => 'string',
                    'classes' => ['pursue', 'close_or_hold'],
                    'positive_class' => 'pursue',
                ],
            ],
            'schema' => [
                'instance_table' => [
                    'columns' => $columns,
                    'primary_key' => 'row_id',
                ],
                'related_tables' => [],
                'relationships' => [],
            ],
            'context' => [
                'instance_table' => [
                    'format' => 'arrays',
                    'columns' => self::COLUMNS,
                    'rows' => $contextRows,
                ],
                'related_tables' => [],
            ],
            'predict' => [
                'instance_table' => [
                    'format' => 'arrays',
                    'columns' => array_values(array_diff(self::COLUMNS, ['target_col'])),
                    'rows' => [array_slice($queryRow, 0, -1)],
                ],
                'related_tables' => [],
            ],
            'output' => ['fields' => ['prediction', 'probabilities']],
            'metadata' => ['request_id' => 'aviation-evidence-claim-'.$claim->id],
        ];

        $endpoint = (string) config('services.kumo_tabular.endpoint', 'https://ai.api.nvidia.com/v1/structured-data/nvidia/kumo-tabular/predictions');

        try {
            $response = Http::timeout((int) config('services.kumo_tabular.timeout', 180))
                ->withHeaders([
                    'Authorization' => 'Bearer '.$key,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, $payload);

            if ($response->failed()) {
                return $this->errorResult('Kumo Tabular error (HTTP '.$response->status().'): '.$this->errorDetail($response), count($contextRows));
            }

            $parsed = $this->parsePrediction($response->json());

            if ($parsed === null) {
                return $this->errorResult('Kumo Tabular returned no usable prediction.', count($contextRows));
            }

            return [
                'status' => 'completed',
                'prediction' => $parsed['prediction'],
                'probabilities' => $parsed['probabilities'],
                'context_size' => count($contextRows),
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return $this->errorResult('Kumo Tabular error: '.$e->getMessage(), count($contextRows));
        }
    }

    private function outcomeLabel(Claim $claim): string
    {
        return ($claim->eoc_recommendation ?? '') === 'Pursue' ? 'pursue' : 'close_or_hold';
    }

    /**
     * @return array<int, mixed>
     */
    private function rowFor(Claim $claim, ?string $label): array
    {
        $legs = $claim->legs ?? collect();

        $row = [
            (string) $claim->id,
            (string) ($claim->claim_type ?: 'unknown'),
            (string) ($claim->jurisdiction ?: 'unknown'),
            $legs->count(),
            (int) $legs->sum(fn ($leg) => (int) ($leg->delay_minutes ?? 0)),
            $legs->contains(fn ($leg) => ! empty($leg->eoc_event_id ?? $leg->eocEvent ?? null)) ? 'yes' : 'no',
            trim((string) ($claim->refusal_reason ?? '')) !== '' ? 'yes' : 'no',
            (int) ($claim->compensation_amount ?? 0),
        ];

        if ($label !== null) {
            $row[] = $label;
        }

        return $row;
    }

    /**
     * @return array{prediction: string|null, probabilities: array<string, float>|null}|null
     */
    private function parsePrediction(mixed $data): ?array
    {
        if (! is_array($data)) {
            return null;
        }

        $node = $this->findPredictionNode($data);
        if ($node === null) {
            return null;
        }

        $probabilities = null;
        if (isset($node['probabilities']) && is_array($node['probabilities'])) {
            $probabilities = [];
            foreach ($node['probabilities'] as $k => $v) {
                if (is_numeric($v)) {
                    $probabilities[(string) $k] = (float) $v;
                }
            }
            if ($probabilities === []) {
                $probabilities = null;
            }
        }

        return [
            'prediction' => isset($node['prediction']) ? (string) $node['prediction'] : null,
            'probabilities' => $probabilities,
        ];
    }

    private function findPredictionNode(array $data): ?array
    {
        if (isset($data['prediction']) && is_string($data['prediction'])) {
            return $data;
        }

        foreach ($data as $value) {
            if (is_array($value)) {
                $found = $this->findPredictionNode($value);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @return array{status: string, prediction: null, probabilities: null, context_size: int, error: string}
     */
    private function errorResult(string $error, int $contextSize = 0): array
    {
        return ['status' => 'error', 'prediction' => null, 'probabilities' => null, 'context_size' => $contextSize, 'error' => $error];
    }

    private function errorDetail($response): string
    {
        $json = $response->json();
        if (is_array($json)) {
            $error = $json['error']['message'] ?? $json['error'] ?? $json['detail'] ?? null;
            if (is_string($error)) {
                return $error;
            }

            return (string) json_encode($json);
        }

        $body = trim($response->body());

        return $body !== '' ? substr($body, 0, 300) : 'Unknown Kumo Tabular error.';
    }
}
