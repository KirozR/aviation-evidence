<?php

namespace App\Services\Search;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Flight Disruption Verification Service.
 *
 * Queries external flight data APIs to verify if a flight was actually
 * disrupted (delayed, cancelled, diverted) on a given date.
 *
 * Uses AviationStack as the primary source (free tier available).
 * Zero-key honesty rule: with no API key, or when the API fails, the
 * result is explicitly "unavailable" / "not_verified". This service never
 * fabricates flight times, delays, or disruption evidence.
 */
class FlightStatusService
{
    protected ?string $apiKey;

    protected string $baseUrl;

    protected int $cacheMinutes = 60;

    public function __construct()
    {
        $this->apiKey = config('services.aviationstack.key');
        $this->baseUrl = config('services.aviationstack.base_url') ?? 'http://api.aviationstack.com/v1';
    }

    /**
     * Check flight status for a specific flight.
     *
     * @param  string  $flightNumber  Flight number (e.g., "VY123", "BA456")
     * @param  string  $departureDate  Date in Y-m-d format
     * @param  string|null  $departureAirport  Optional airport code to narrow search
     * @param  string|null  $arrivalAirport  Optional destination code
     * @return array Flight data, or an explicit unavailable/not_verified
     *               result when no key is configured or the API fails
     */
    public function checkFlight(
        string $flightNumber,
        string $departureDate,
        ?string $departureAirport = null,
        ?string $arrivalAirport = null
    ): array {
        $depAirport = $departureAirport ?? 'all';
        $arrAirport = $arrivalAirport ?? 'all';
        $cacheKey = "flight_{$flightNumber}_{$departureDate}_{$depAirport}_{$arrAirport}";

        return Cache::remember($cacheKey, now()->addMinutes($this->cacheMinutes), function () use ($flightNumber, $departureDate, $departureAirport, $arrivalAirport) {
            if (empty($this->apiKey)) {
                return $this->unavailableResult($flightNumber, $departureDate, $departureAirport, $arrivalAirport, 'Flight status API key not configured (AVIATIONSTACK_API_KEY).');
            }

            $params = [
                'flight_number' => $flightNumber,
                'flight_date' => $departureDate,
            ];

            if ($departureAirport) {
                $params['departure_airport'] = $departureAirport;
            }

            if ($arrivalAirport) {
                $params['arrival_airport'] = $arrivalAirport;
            }

            $response = $this->queryApi($params);

            if ($response === null || ! isset($response['data'][0])) {
                return $this->unavailableResult($flightNumber, $departureDate, $departureAirport, $arrivalAirport, 'Flight status could not be verified from the flight data API.');
            }

            $flight = $response['data'][0];

            return $this->formatFlightResult($flight);
        });
    }

    /**
     * Query the flight API.
     */
    protected function queryApi(array $params): ?array
    {
        if (empty($this->apiKey)) {
            return null;
        }

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    'Access-Control-Allow-Origin' => '*',
                ])
                ->get($this->baseUrl, array_merge($params, ['access_key' => $this->apiKey]));

            if ($response->failed()) {
                return null;
            }

            return $response->json();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Explicit unavailable result: no flight fact is asserted. Delay and
     * times stay null so the UI cannot present them as "on time" or
     * "delayed".
     */
    protected function unavailableResult(
        string $flightNumber,
        string $departureDate,
        ?string $departureAirport,
        ?string $arrivalAirport,
        string $reason
    ): array {
        return [
            'status' => 'unavailable',
            'verification' => 'not_verified',
            'is_disrupted' => false,
            'delay_minutes' => null,
            'scheduled_departure' => null,
            'actual_departure' => null,
            'scheduled_arrival' => null,
            'actual_arrival' => null,
            'departure_airport' => $departureAirport ?? '',
            'arrival_airport' => $arrivalAirport ?? '',
            'airline' => 'Unknown',
            'flight_number' => $flightNumber,
            'flight_date' => $departureDate,
            'source' => 'unavailable',
            'reason' => $reason,
        ];
    }

    /**
     * Format the raw flight response into a clean structure.
     */
    protected function formatFlightResult(array $flight): array
    {
        $status = $flight['flight_status'] ?? 'unknown';
        $delay = $flight['delay'] ?? 0;

        return [
            'status' => $status,
            'verification' => 'verified',
            'is_disrupted' => in_array($status, ['delayed', 'cancelled', 'diverted']),
            'delay_minutes' => $status === 'delayed' ? (int) $delay : 0,
            'scheduled_departure' => $flight['departure']['scheduled'] ?? null,
            'actual_departure' => $flight['departure']['actual'] ?? null,
            'scheduled_arrival' => $flight['arrival']['scheduled'] ?? null,
            'actual_arrival' => $flight['arrival']['actual'] ?? null,
            'departure_airport' => $flight['departure']['airport'] ?? '',
            'arrival_airport' => $flight['arrival']['airport'] ?? '',
            'airline' => $flight['airline']['name'] ?? 'Unknown',
            'flight_number' => $flight['flight_number'] ?? '',
            'source' => 'Flight API',
        ];
    }

    /**
     * Check multiple flight legs and return disruption summary.
     *
     * @param  array  $legs  Array of legs with flight_number, dep_date, dep_airport, arr_airport
     * @return array Summary of any disruptions found
     */
    public function checkClaimLegs(array $legs): array
    {
        $results = [];

        foreach ($legs as $index => $leg) {
            $flightData = $this->checkFlight(
                $leg['flight_number'] ?? '',
                $leg['dep_date'] ?? now()->format('Y-m-d'),
                $leg['dep_airport'] ?? null,
                $leg['arr_airport'] ?? null
            );

            $results[$index] = [
                'leg_order' => $leg['leg_order'] ?? $index + 1,
                'flight_number' => $leg['flight_number'] ?? '',
                'disruption' => $flightData['is_disrupted'] ?? false,
                'delay_minutes' => $flightData['delay_minutes'] ?? null,
                'status' => $flightData['status'] ?? 'unavailable',
                'flight_data' => $flightData,
            ];
        }

        return $results;
    }

    /**
     * Format delay minutes into human-readable string.
     */
    public function formatDelay(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' min';
        }

        $hours = floor($minutes / 60);
        $mins = $minutes % 60;

        if ($mins === 0) {
            return $hours.'h';
        }

        return $hours.'h '.$mins.'m';
    }
}
