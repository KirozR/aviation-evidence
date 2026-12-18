<?php

namespace App\Console\Commands;

use App\Services\Optimization\CuOptRouting;
use Illuminate\Console\Command;

class TestCuOptRoutingCommand extends Command
{
    protected $signature = 'cuopt:test
                            {--payload= : Path to a JSON file containing the NVIDIA cuOpt payload}';

    protected $description = 'Test the NVIDIA cuOpt Optimized Routing integration';

    public function handle(CuOptRouting $cuopt): int
    {
        $path = trim((string) $this->option('payload'));

        if ($path === '') {
            $payload = $this->samplePayload();
        } else {
            $fullPath = realpath($path) ?: $path;
            if (! is_file($fullPath)) {
                $this->error('Payload file not found: '.$path);

                return self::FAILURE;
            }

            $decoded = json_decode((string) file_get_contents($fullPath), true);
            if (! is_array($decoded)) {
                $this->error('Payload must be valid JSON.');

                return self::FAILURE;
            }
            $payload = $decoded;
        }

        $this->info('Submitting cuOpt routing job…');
        $result = $cuopt->optimize($payload);

        if ($result['error'] !== null) {
            $this->error($result['error']);
            if ($result['request_id']) {
                $this->line('Request ID: '.$result['request_id']);
            }

            return self::FAILURE;
        }

        $this->info('cuOpt job '.$result['status'].'.');
        if ($result['request_id']) {
            $this->line('Request ID: '.$result['request_id']);
        }
        $this->line(json_encode($result['result'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function samplePayload(): array
    {
        return [
            'action' => 'cuOpt_OptimizedRouting',
            'data' => [
                'cost_matrix_data' => [
                    'data' => [
                        '1' => [[0, 1], [1, 0]],
                    ],
                ],
                'travel_time_matrix_data' => [
                    'data' => [
                        '1' => [[0, 1], [1, 0]],
                    ],
                ],
                'fleet_data' => [
                    'vehicle_locations' => [[0, 0]],
                    'vehicle_ids' => ['veh-1'],
                    'capacities' => [[2]],
                    'vehicle_time_windows' => [[0, 10]],
                    'vehicle_types' => [1],
                ],
                'task_data' => [
                    'task_locations' => [1],
                    'task_ids' => ['Task-A'],
                    'demand' => [[1]],
                    'task_time_windows' => [[0, 5]],
                    'service_times' => [0],
                ],
                'solver_config' => [
                    'time_limit' => 1,
                    'objectives' => [
                        'cost' => 1,
                        'travel_time' => 0,
                        'variance_route_size' => 0,
                        'variance_route_service_time' => 0,
                        'prize' => 0,
                    ],
                    'verbose_mode' => false,
                    'error_logging' => true,
                ],
            ],
            'client_version' => '',
        ];
    }
}
