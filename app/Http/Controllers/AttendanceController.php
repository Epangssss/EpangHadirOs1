<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Services\AttendanceService;
use App\Services\GoAttendanceClient;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendanceService,
        private readonly GoAttendanceClient $goClient
    ) {}

    /**
     * Tampilkan halaman utama aplikasi absensi karyawan outsourcing (mengutamakan Go API bila aktif).
     */
    public function index(Request $request): View
    {
        [$dateFilter, $siteIdFilter] = $this->extractFilters($request);

        $payload = $this->goClient->fetchState($dateFilter, $siteIdFilter)
            ?? $this->attendanceService->getDashboardPayload($dateFilter, $siteIdFilter);

        return view('attendance.index', [
            'payload' => $payload,
        ]);
    }

    /**
     * Kembalikan data terbaru (karyawan, ringkasan, dan riwayat terfilter) dalam format JSON.
     */
    public function state(Request $request): JsonResponse
    {
        [$dateFilter, $siteIdFilter] = $this->extractFilters($request);

        $payload = $this->goClient->fetchState($dateFilter, $siteIdFilter)
            ?? $this->attendanceService->getDashboardPayload($dateFilter, $siteIdFilter);

        return response()->json($payload);
    }

    /**
     * Proses absen masuk karyawan yang dipilih (diteruskan ke Go API bila aktif, fallback ke Laravel).
     */
    public function checkIn(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'filter_date' => ['nullable', 'date_format:Y-m-d'],
            'filter_site_id' => ['nullable', 'integer', 'exists:sites,id'],
        ], [
            'employee_id.required' => 'Silakan pilih karyawan terlebih dahulu sebelum melakukan absen masuk.',
            'employee_id.exists' => 'Data karyawan yang dipilih tidak ditemukan.',
        ]);

        $filterDate = $validated['filter_date'] ?? null;
        $filterSiteId = isset($validated['filter_site_id']) ? (int) $validated['filter_site_id'] : null;

        try {
            $goResult = $this->goClient->checkIn((int) $validated['employee_id'], $filterDate, $filterSiteId);

            if ($goResult !== null) {
                $message = $goResult['message'];
                $payload = $goResult['payload'];
            } else {
                /** @var Employee $employee */
                $employee = Employee::with('site')->findOrFail((int) $validated['employee_id']);
                $attendance = $this->attendanceService->checkIn($employee);
                $schedule = $this->attendanceService->evaluateSchedule($attendance, $employee->site);
                $jamMasuk = $attendance->check_in_at?->copy()->timezone(AttendanceService::TIMEZONE)->format('H:i:s')
                    ?? now(AttendanceService::TIMEZONE)->format('H:i:s');
                $siteName = $employee->site?->name ?? '-';
                $message = "Absen masuk berhasil: {$employee->full_name} ({$employee->employee_code}) tercatat pukul {$jamMasuk} WIB di {$siteName} ({$schedule['check_in_status_label']}, jadwal masuk {$schedule['shift_start']} WIB).";
                $payload = $this->attendanceService->getDashboardPayload($filterDate, $filterSiteId);
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $message,
                    'payload' => $payload,
                ], 201);
            }

            return redirect()
                ->route('attendance.index')
                ->with('status_success', $message);
        } catch (DomainException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $exception->getMessage(),
                ], 422);
            }

            return redirect()
                ->route('attendance.index')
                ->withInput()
                ->with('status_error', $exception->getMessage());
        }
    }

    /**
     * Proses absen pulang karyawan yang dipilih (diteruskan ke Go API bila aktif, fallback ke Laravel).
     */
    public function checkOut(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'filter_date' => ['nullable', 'date_format:Y-m-d'],
            'filter_site_id' => ['nullable', 'integer', 'exists:sites,id'],
        ], [
            'employee_id.required' => 'Silakan pilih karyawan terlebih dahulu sebelum melakukan absen pulang.',
            'employee_id.exists' => 'Data karyawan yang dipilih tidak ditemukan.',
        ]);

        $filterDate = $validated['filter_date'] ?? null;
        $filterSiteId = isset($validated['filter_site_id']) ? (int) $validated['filter_site_id'] : null;

        try {
            $goResult = $this->goClient->checkOut((int) $validated['employee_id'], $filterDate, $filterSiteId);

            if ($goResult !== null) {
                $message = $goResult['message'];
                $payload = $goResult['payload'];
            } else {
                /** @var Employee $employee */
                $employee = Employee::with('site')->findOrFail((int) $validated['employee_id']);
                $attendance = $this->attendanceService->checkOut($employee);
                $schedule = $this->attendanceService->evaluateSchedule($attendance, $employee->site);
                $jamPulang = $attendance->check_out_at?->copy()->timezone(AttendanceService::TIMEZONE)->format('H:i:s')
                    ?? now(AttendanceService::TIMEZONE)->format('H:i:s');
                $siteName = $employee->site?->name ?? '-';
                $message = "Absen pulang berhasil: {$employee->full_name} ({$employee->employee_code}) tercatat pukul {$jamPulang} WIB di {$siteName} ({$schedule['check_out_status_label']}, jadwal pulang {$schedule['shift_end']} WIB).";
                $payload = $this->attendanceService->getDashboardPayload($filterDate, $filterSiteId);
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $message,
                    'payload' => $payload,
                ]);
            }

            return redirect()
                ->route('attendance.index')
                ->with('status_success', $message);
        } catch (DomainException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $exception->getMessage(),
                ], 422);
            }

            return redirect()
                ->route('attendance.index')
                ->withInput()
                ->with('status_error', $exception->getMessage());
        }
    }

    /**
     * Ambil parameter filter tanggal dan site secara aman.
     *
     * @return array{0: string|null, 1: int|null}
     */
    private function extractFilters(Request $request): array
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'site_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $dateFilter = $validated['date'] ?? null;
        $siteIdFilter = isset($validated['site_id']) ? (int) $validated['site_id'] : null;

        return [$dateFilter, $siteIdFilter];
    }
}
