<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Site;
use Carbon\Carbon;
use Database\Seeders\AttendanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AttendanceSeeder::class);
    }

    public function test_halaman_utama_memuat_minimal_lima_karyawan_dan_dua_site(): void
    {
        $this->assertGreaterThanOrEqual(2, Site::count());
        $this->assertGreaterThanOrEqual(5, Employee::count());

        $response = $this->get('/');
        $response->assertOk();
        $response->assertSee('HadirOS');
        $response->assertSee('id="mobile-nav-toggle"', false);
        $response->assertSee('aria-controls="primary-navigation"', false);
        $response->assertSee('Budi Santoso');
        $response->assertSee('Dewi Lestari');
        $response->assertSee('Site Jakarta Pusat');
        $response->assertSee('Site Bekasi');
    }

    public function test_karyawan_dapat_melakukan_absen_masuk_dengan_waktu_otomatis(): void
    {
        $employee = Employee::where('employee_code', 'OS-001')->firstOrFail();

        $response = $this->postJson(route('attendance.check-in'), [
            'employee_id' => $employee->id,
        ]);

        $response->assertCreated();
        $response->assertJsonPath('payload.summary.checked_in_today', 1);

        $record = Attendance::where('employee_id', $employee->id)
            ->whereDate('attendance_date', now('Asia/Jakarta')->toDateString())
            ->first();

        $this->assertNotNull($record);
        $this->assertNotNull($record->check_in_at);
        $this->assertNull($record->check_out_at);
    }

    public function test_mencegah_absen_masuk_lebih_dari_sekali_di_hari_yang_sama(): void
    {
        $employee = Employee::where('employee_code', 'OS-002')->firstOrFail();

        $this->postJson(route('attendance.check-in'), ['employee_id' => $employee->id])
            ->assertCreated();

        $second = $this->postJson(route('attendance.check-in'), ['employee_id' => $employee->id]);

        $second->assertStatus(422);
        $second->assertJsonFragment([
            'message' => $second->json('message'),
        ]);
        $this->assertStringContainsString('sudah melakukan absen masuk', $second->json('message'));
    }

    public function test_mencegah_absen_pulang_sebelum_absen_masuk(): void
    {
        $employee = Employee::where('employee_code', 'OS-003')->firstOrFail();

        $response = $this->postJson(route('attendance.check-out'), [
            'employee_id' => $employee->id,
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('belum melakukan absen masuk', $response->json('message'));
    }

    public function test_karyawan_dapat_absen_pulang_setelah_absen_masuk(): void
    {
        $employee = Employee::where('employee_code', 'OS-004')->firstOrFail();

        $this->postJson(route('attendance.check-in'), ['employee_id' => $employee->id])
            ->assertCreated();

        $checkOut = $this->postJson(route('attendance.check-out'), ['employee_id' => $employee->id]);

        $checkOut->assertOk();
        $checkOut->assertJsonPath('payload.summary.checked_out_today', 1);

        $record = Attendance::where('employee_id', $employee->id)
            ->whereDate('attendance_date', now('Asia/Jakarta')->toDateString())
            ->first();

        $this->assertNotNull($record?->check_in_at);
        $this->assertNotNull($record?->check_out_at);
    }

    public function test_mencegah_absen_pulang_lebih_dari_sekali_di_hari_yang_sama(): void
    {
        $employee = Employee::where('employee_code', 'OS-005')->firstOrFail();

        $this->postJson(route('attendance.check-in'), ['employee_id' => $employee->id])
            ->assertCreated();

        $this->postJson(route('attendance.check-out'), ['employee_id' => $employee->id])
            ->assertOk();

        $duplicateCheckOut = $this->postJson(route('attendance.check-out'), ['employee_id' => $employee->id]);

        $duplicateCheckOut->assertStatus(422);
        $this->assertStringContainsString('sudah melakukan absen pulang', $duplicateCheckOut->json('message'));
    }

    public function test_filter_riwayat_berdasarkan_tanggal_dan_site_berfungsi_akurat(): void
    {
        $yesterday = now('Asia/Jakarta')->subDay()->toDateString();
        $jakarta = Site::where('code', 'SITE-JKT')->firstOrFail();
        $bekasi = Site::where('code', 'SITE-BKS')->firstOrFail();

        // Yesterday seeded 4 rows total (2 Jakarta, 2 Bekasi)
        $allYesterday = $this->getJson(route('attendance.state', ['date' => $yesterday]));
        $allYesterday->assertOk();
        $this->assertCount(4, $allYesterday->json('attendances'));

        // Filter yesterday + Jakarta -> 2 rows
        $jktYesterday = $this->getJson(route('attendance.state', [
            'date' => $yesterday,
            'site_id' => $jakarta->id,
        ]));
        $jktYesterday->assertOk();
        $this->assertCount(2, $jktYesterday->json('attendances'));
        foreach ($jktYesterday->json('attendances') as $row) {
            $this->assertSame($jakarta->id, $row['site_id']);
        }

        // Filter today + Bekasi before any check-in -> 0 rows
        $emptyToday = $this->getJson(route('attendance.state', [
            'date' => now('Asia/Jakarta')->toDateString(),
            'site_id' => $bekasi->id,
        ]));
        $emptyToday->assertOk();
        $this->assertCount(0, $emptyToday->json('attendances'));
    }

    public function test_absen_sesuai_jadwal_mencatat_status_tepat_waktu_dan_sesuai_jadwal(): void
    {
        try {
            $employee = Employee::where('employee_code', 'OS-001')->firstOrFail();

            Carbon::setTestNow(Carbon::parse('2026-12-08 07:55:00', 'Asia/Jakarta'));
            $checkIn = $this->postJson(route('attendance.check-in'), ['employee_id' => $employee->id]);
            $checkIn->assertCreated();
            $this->assertStringContainsString('Tepat Waktu', $checkIn->json('message'));

            Carbon::setTestNow(Carbon::parse('2026-12-08 17:05:00', 'Asia/Jakarta'));
            $checkOut = $this->postJson(route('attendance.check-out'), ['employee_id' => $employee->id]);
            $checkOut->assertOk();
            $this->assertStringContainsString('Sesuai Jadwal', $checkOut->json('message'));

            $todayRecord = collect($checkOut->json('payload.attendances'))
                ->firstWhere('attendance_date', '2026-12-08');

            $this->assertNotNull($todayRecord);
            $this->assertSame('tepat_waktu', $todayRecord['check_in_status_key']);
            $this->assertSame('Tepat Waktu', $todayRecord['check_in_status_label']);
            $this->assertSame('sesuai_jadwal', $todayRecord['check_out_status_key']);
            $this->assertSame('Sesuai Jadwal', $todayRecord['check_out_status_label']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_absen_di_luar_jadwal_tetap_berjalan_dengan_status_terlambat_dan_pulang_cepat(): void
    {
        try {
            $employee = Employee::where('employee_code', 'OS-006')->firstOrFail();

            Carbon::setTestNow(Carbon::parse('2026-12-08 08:20:00', 'Asia/Jakarta'));
            $checkIn = $this->postJson(route('attendance.check-in'), ['employee_id' => $employee->id]);
            $checkIn->assertCreated();
            $this->assertStringContainsString('Terlambat (+20 mnt)', $checkIn->json('message'));

            Carbon::setTestNow(Carbon::parse('2026-12-08 16:30:00', 'Asia/Jakarta'));
            $checkOut = $this->postJson(route('attendance.check-out'), ['employee_id' => $employee->id]);
            $checkOut->assertOk();
            $this->assertStringContainsString('Pulang Cepat (-30 mnt)', $checkOut->json('message'));

            $todayRecord = collect($checkOut->json('payload.attendances'))
                ->firstWhere('attendance_date', '2026-12-08');

            $this->assertNotNull($todayRecord);
            $this->assertSame('terlambat', $todayRecord['check_in_status_key']);
            $this->assertSame('Terlambat (+20 mnt)', $todayRecord['check_in_status_label']);
            $this->assertSame('pulang_cepat', $todayRecord['check_out_status_key']);
            $this->assertSame('Pulang Cepat (-30 mnt)', $todayRecord['check_out_status_label']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_laravel_mendelegasikan_permintaan_absensi_ke_layanan_go_saat_aktif(): void
    {
        config([
            'services.go_attendance.enabled' => true,
            'services.go_attendance.url' => 'http://127.0.0.1:8081',
        ]);

        $employee = Employee::where('employee_code', 'OS-001')->firstOrFail();

        Http::fake([
            'http://127.0.0.1:8081/api/check-in' => Http::response([
                'engine' => 'go',
                'message' => 'Absen masuk berhasil via Go Engine.',
                'payload' => [
                    'engine' => 'go',
                    'today' => '2026-12-07',
                    'summary' => ['checked_in_today' => 1],
                ],
            ], 201),
            'http://127.0.0.1:8081/api/check-out' => Http::response([
                'message' => 'Absen pulang ditolak oleh Go Engine.',
            ], 422),
        ]);

        $okResp = $this->postJson(route('attendance.check-in'), [
            'employee_id' => $employee->id,
        ]);
        $okResp->assertCreated();
        $okResp->assertJsonPath('payload.engine', 'go');
        $okResp->assertJsonPath('message', 'Absen masuk berhasil via Go Engine.');

        $errResp = $this->postJson(route('attendance.check-out'), [
            'employee_id' => $employee->id,
        ]);
        $errResp->assertStatus(422);
        $errResp->assertJsonPath('message', 'Absen pulang ditolak oleh Go Engine.');
    }
}
