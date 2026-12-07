<?php

namespace App\Services;

use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoAttendanceClient
{
    public function isEnabled(): bool
    {
        return (bool) config('services.go_attendance.enabled', false);
    }

    private function baseUrl(): string
    {
        return (string) config('services.go_attendance.url', 'http://127.0.0.1:8081');
    }

    private function timeout(): float
    {
        return (float) config('services.go_attendance.timeout', 2.0);
    }

    /**
     * Ambil payload dashboard dari layanan Go. Mengembalikan null jika layanan Go tidak aktif/terjangkau.
     *
     * @return array<string, mixed>|null
     */
    public function fetchState(?string $dateFilter = null, ?int $siteIdFilter = null): ?array
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $query = [];
        if ($dateFilter !== null && $dateFilter !== '') {
            $query['date'] = $dateFilter;
        }
        if ($siteIdFilter !== null && $siteIdFilter > 0) {
            $query['site_id'] = $siteIdFilter;
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->get($this->baseUrl().'/api/state', $query);

            if ($response->successful()) {
                $data = $response->json();

                return is_array($data) ? $data : null;
            }
        } catch (ConnectionException) {
            return null;
        }

        return null;
    }

    /**
     * Kirim permintaan absen masuk ke layanan Go.
     * Mengembalikan null hanya bila layanan Go tidak aktif/terjangkau agar controller bisa fallback ke Eloquent.
     *
     * @return array{message: string, payload: array<string, mixed>, engine: string}|null
     *
     * @throws DomainException Jika validasi bisnis ditolak oleh layanan Go (422).
     */
    public function checkIn(int $employeeId, ?string $dateFilter = null, ?int $siteIdFilter = null): ?array
    {
        return $this->sendAction('/api/check-in', $employeeId, $dateFilter, $siteIdFilter);
    }

    /**
     * Kirim permintaan absen pulang ke layanan Go.
     *
     * @return array{message: string, payload: array<string, mixed>, engine: string}|null
     *
     * @throws DomainException Jika validasi bisnis ditolak oleh layanan Go (422).
     */
    public function checkOut(int $employeeId, ?string $dateFilter = null, ?int $siteIdFilter = null): ?array
    {
        return $this->sendAction('/api/check-out', $employeeId, $dateFilter, $siteIdFilter);
    }

    /**
     * @return array{message: string, payload: array<string, mixed>, engine: string}|null
     */
    private function sendAction(string $path, int $employeeId, ?string $dateFilter, ?int $siteIdFilter): ?array
    {
        if (! $this->isEnabled()) {
            return null;
        }

        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->asJson()
                ->post($this->baseUrl().$path, [
                    'employee_id' => $employeeId,
                    'filter_date' => $dateFilter,
                    'filter_site_id' => $siteIdFilter,
                ]);
        } catch (ConnectionException) {
            return null;
        }

        if ($response->status() === 422 || $response->status() === 404) {
            $msg = (string) ($response->json('message') ?: 'Permintaan absensi ditolak oleh validasi layanan Go.');
            throw new DomainException($msg);
        }

        if (! $response->successful()) {
            throw new RuntimeException('Layanan Go mengembalikan status HTTP '.$response->status());
        }

        $json = $response->json();

        return [
            'engine' => (string) ($json['engine'] ?? 'go'),
            'message' => (string) ($json['message'] ?? 'Absensi berhasil dicatat.'),
            'payload' => is_array($json['payload'] ?? null) ? $json['payload'] : [],
        ];
    }
}
