<?php

namespace Tests\Unit;

use App\Services\AttendanceService;
use Database\Seeders\AttendanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use stdClass;
use Tests\TestCase;

class AttendanceServiceStdClassTest extends TestCase
{
    use RefreshDatabase;

    public function test_evaluate_schedule_menerima_baris_stdclass_dari_query_mentah(): void
    {
        $attendance = new stdClass;
        $attendance->attendance_date = '2026-12-06';
        $attendance->check_in_at = '2026-12-06 08:14:30';
        $attendance->check_out_at = '2026-12-06 16:40:20';

        $site = new stdClass;
        $site->shift_start = '08:00:00';
        $site->shift_end = '17:00:00';

        $result = (new AttendanceService)->evaluateSchedule($attendance, $site);

        $this->assertSame('terlambat', $result['check_in_status_key']);
        $this->assertSame('Terlambat (+14 mnt)', $result['check_in_status_label']);
        $this->assertSame('pulang_cepat', $result['check_out_status_key']);
        $this->assertSame('Pulang Cepat (-19 mnt)', $result['check_out_status_label']);
    }

    public function test_evaluate_schedule_aman_saat_properti_stdclass_hilang_atau_null(): void
    {
        $attendance = new stdClass;
        $attendance->attendance_date = '2026-12-06';
        $attendance->check_in_at = null;

        $site = new stdClass;
        $site->shift_start = null;

        $result = (new AttendanceService)->evaluateSchedule($attendance, $site);

        $this->assertSame('08:00 - 17:00 WIB', $result['shift_label']);
        $this->assertSame('belum_absen', $result['check_in_status_key']);
        $this->assertSame('belum_pulang', $result['check_out_status_key']);
    }

    public function test_evaluate_schedule_menerima_array_dan_format_jam_rusak(): void
    {
        $result = (new AttendanceService)->evaluateSchedule(
            ['attendance_date' => '2026-12-06', 'check_in_at' => '2026-12-06 07:55:00', 'check_out_at' => 'bukan-tanggal'],
            ['shift_start' => 'abc', 'shift_end' => '']
        );

        $this->assertSame('08:00 - 17:00 WIB', $result['shift_label']);
        $this->assertSame('tepat_waktu', $result['check_in_status_key']);
        $this->assertSame('belum_pulang', $result['check_out_status_key']);
    }

    public function test_baris_db_table_bisa_langsung_dievaluasi(): void
    {
        $this->seed(AttendanceSeeder::class);

        $row = DB::table('attendances')->first();
        $site = DB::table('sites')->where('id', $row->site_id)->first();

        $result = (new AttendanceService)->evaluateSchedule($row, $site);

        $this->assertSame('08:00 - 17:00 WIB', $result['shift_label']);
        $this->assertNotSame('belum_absen', $result['check_in_status_key']);
    }

    public function test_check_in_dan_check_out_menerima_employee_stdclass_dan_array(): void
    {
        $this->seed(AttendanceSeeder::class);

        $empStdClass = DB::table('employees')->where('employee_code', 'OS-003')->first();
        $service = new AttendanceService;

        $checkedIn = $service->checkIn($empStdClass);
        $this->assertNotNull($checkedIn->check_in_at);

        $checkedOut = $service->checkOut([
            'id' => $empStdClass->id,
            'full_name' => $empStdClass->full_name,
            'employee_code' => $empStdClass->employee_code,
            'site_id' => $empStdClass->site_id,
        ]);
        $this->assertNotNull($checkedOut->check_out_at);
    }
}
