<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MlService
{
    public function clusterEducation(array $payload, ?string $candidateId = null): array
    {
        return $this->callEducationEndpoint(
            $candidateId
                ? '/api/ml/pendidikan/cluster-students-by-version'
                : '/api/ml/pendidikan/cluster-students',
            $candidateId
                ? [...$payload, 'candidate_id' => $candidateId]
                : $payload,
        );
    }

    public function trainEducation(array $payload): array
    {
        return $this->callEducationEndpoint(
            '/api/ml/pendidikan/train-students',
            $payload,
        );
    }

    public function activateEducationModel(string $candidateId): array
    {
        return $this->callEducationEndpoint(
            '/api/ml/pendidikan/activate-students',
            ['candidate_id' => $candidateId],
        );
    }

    public function rollbackEducationModel(): array
    {
        return $this->callEducationEndpoint(
            '/api/ml/pendidikan/rollback-students',
            [],
            'POST',
        );
    }

    private function callEducationEndpoint(
        string $path,
        array $payload,
        string $method = 'POST',
    ): array {
        $baseUrl = rtrim((string) config('services.ml.url'), '/');
        $apiKey = (string) config('services.ml.api_key');
        $timeout = (int) config('services.ml.timeout', 30);

        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException(
                'ML Service is not configured correctly.',
                502,
            );
        }

        try {
            $pending = Http::acceptJson()
                ->asJson()
                ->withHeaders(['X-ML-API-Key' => $apiKey])
                ->connectTimeout(5)
                ->timeout($timeout);

            $response = $method === 'POST'
                ? $pending->post($baseUrl . $path, $payload)
                : $pending->send($method, $baseUrl . $path);

            if ($response->failed()) {
                throw new RuntimeException(
                    'ML Service gagal memproses target pendidikan.',
                    $response->status() === 501 ? 501 : 502,
                );
            }

            $result = $response->json();
            if (! is_array($result)
                || ($result['status'] ?? null) !== 'success'
                || ! is_array($result['data'] ?? null)) {
                throw new RuntimeException(
                    'ML Service mengembalikan kontrak pendidikan yang tidak valid.',
                    502,
                );
            }

            return $result;
        } catch (ConnectionException) {
            throw new RuntimeException(
                'ML Service is currently unreachable.',
                502,
            );
        }
    }

    public function activatePopulationModel(string $candidateId): array
    {
        $baseUrl = rtrim((string) config('services.ml.url'), '/');
        $apiKey = (string) config('services.ml.api_key');

        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException(
                'ML Service is not configured correctly.',
                502
            );
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['X-ML-API-Key' => $apiKey])
                ->timeout((int) config('services.ml.timeout', 30))
                ->post(
                    "{$baseUrl}/api/ml/kependudukan/activate",
                    ['candidate_id' => $candidateId],
                );

            if ($response->failed()) {
                throw new RuntimeException(
                    'ML Service gagal mengaktifkan model kependudukan.',
                    $response->status() === 404 ? 404 : 502,
                );
            }

            $result = $response->json();
            if (! is_array($result) || ($result['status'] ?? null) !== 'success') {
                throw new RuntimeException(
                    'ML Service mengembalikan kontrak aktivasi yang tidak valid.',
                    502,
                );
            }

            return $result;
        } catch (ConnectionException) {
            throw new RuntimeException(
                'ML Service is currently unreachable.',
                502,
            );
        }
    }

    public function rollbackPopulationModel(): array
    {
        $baseUrl = rtrim((string) config('services.ml.url'), '/');
        $apiKey = (string) config('services.ml.api_key');

        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException(
                'ML Service is not configured correctly.',
                502
            );
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['X-ML-API-Key' => $apiKey])
                ->timeout((int) config('services.ml.timeout', 30))
                ->post("{$baseUrl}/api/ml/kependudukan/rollback");

            if ($response->failed()) {
                throw new RuntimeException(
                    'ML Service gagal melakukan rollback model kependudukan.',
                    $response->status() === 404 ? 404 : 502,
                );
            }

            $result = $response->json();
            if (! is_array($result) || ($result['status'] ?? null) !== 'success') {
                throw new RuntimeException(
                    'ML Service mengembalikan kontrak rollback yang tidak valid.',
                    502,
                );
            }

            return $result;
        } catch (ConnectionException) {
            throw new RuntimeException(
                'ML Service is currently unreachable.',
                502,
            );
        }
    }

    public function trainPopulation(array $payload): array
    {
        $baseUrl = rtrim((string) config('services.ml.url'), '/');
        $apiKey = (string) config('services.ml.api_key');
        $timeout = (int) config('services.ml.timeout', 30);

        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException(
                'ML Service is not configured correctly.',
                502
            );
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['X-ML-API-Key' => $apiKey])
                ->connectTimeout(5)
                ->timeout($timeout)
                ->post(
                    "{$baseUrl}/api/ml/kependudukan/train",
                    $payload
                );

            if ($response->failed()) {
                throw new RuntimeException(
                    'ML Service gagal melakukan training kependudukan.',
                    $response->status() === 501 ? 501 : 502
                );
            }

            $result = $response->json();
            if (! is_array($result)
                || ($result['status'] ?? null) !== 'success'
                || ! is_array($result['data'] ?? null)) {
                throw new RuntimeException(
                    'ML Service mengembalikan kontrak training yang tidak valid.',
                    502
                );
            }

            return $result;
        } catch (ConnectionException) {
            throw new RuntimeException(
                'ML Service is currently unreachable.',
                502
            );
        }
    }

    public function clusterPopulation(array $payload, ?string $candidateId = null): array
    {
        $baseUrl = rtrim((string) config('services.ml.url'), '/');
        $apiKey = (string) config('services.ml.api_key');
        $timeout = (int) config('services.ml.timeout', 30);

        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException(
                'ML Service is not configured correctly.',
                502
            );
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['X-ML-API-Key' => $apiKey])
                ->connectTimeout(5)
                ->timeout($timeout)
                ->post(
                    $candidateId
                        ? "{$baseUrl}/api/ml/kependudukan/cluster-by-version"
                        : "{$baseUrl}/api/ml/kependudukan/cluster",
                    $candidateId
                        ? [...$payload, 'candidate_id' => $candidateId]
                        : $payload,
                );

            if ($response->failed()) {
                throw new RuntimeException(
                    'ML Service gagal memproses clustering kependudukan.',
                    $response->status() === 501 ? 501 : 502
                );
            }

            $result = $response->json();
            $clusterId = is_array($result)
                ? ($result['data']['cluster_id'] ?? null)
                : null;

            if (! is_array($result) || ($result['status'] ?? null) !== 'success'
                || ! is_int($clusterId)) {
                throw new RuntimeException(
                    'ML Service mengembalikan kontrak clustering yang tidak valid.',
                    502
                );
            }

            return $result;
        } catch (ConnectionException) {
            throw new RuntimeException(
                'ML Service is currently unreachable.',
                502
            );
        }
    }

    public function predictDisaster(array $payload): array
    {
        $baseUrl = rtrim((string) config('services.ml.url'), '/');
        $apiKey = (string) config('services.ml.api_key');
        $timeout = (int) config('services.ml.timeout', 30);

        if ($baseUrl === '' || $apiKey === '') {
            Log::error('ML Service configuration is incomplete.');
            throw new RuntimeException(
                'ML Service is not configured correctly.',
                502
            );
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['X-ML-API-Key' => $apiKey])
                ->connectTimeout(5)
                ->timeout($timeout)
                ->post(
                    "{$baseUrl}/api/ml/kebencanaan/predict-disaster",
                    $payload
                );

            if ($response->status() === 501) {
                throw new RuntimeException(
                    'Model prediksi kebencanaan belum tersedia.',
                    501
                );
            }

            if ($response->failed()) {
                Log::error('ML Service returned an error response.', [
                    'status' => $response->status(),
                ]);

                throw new RuntimeException(
                    'ML Service failed to process the request.',
                    502
                );
            }

            $result = $response->json();

            if (
                ! is_array($result) ||
                ($result['status'] ?? null) !== 'success' ||
                ! is_array($result['data'] ?? null)
            ) {
                Log::error('ML Service returned an invalid response contract.', [
                    'status' => $response->status(),
                ]);

                throw new RuntimeException(
                    'ML Service returned an invalid response.',
                    502
                );
            }

            return $result;
        } catch (ConnectionException $e) {
            Log::error('Failed to connect to ML Service.');

            throw new RuntimeException(
                'ML Service is currently unreachable.',
                502
            );
        }
    }
}
