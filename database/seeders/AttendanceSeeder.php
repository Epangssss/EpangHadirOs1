<?php

namespace Database\Seeders;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Site;
use Illuminate\Database\Seeder;

class AttendanceSeeder extends Seeder
{
    /**
     * Seed 2 site penempatan (jadwal shift 08:00 - 17:00 WIB), 6 karyawan fiktif, dan riwayat contoh.
     */
    public function run(): void
    {
        $jakarta = Site::updateOrCreate(
            ['code' => 'SITE-JKT'],
            [
                'name' => 'Site Jakarta Pusat (Gedung Artha)',
                'address' => 'Jl. Jend. Sudirman Kav. 52, Jakarta Pusat',
                'shift_start' => '08:00:00',
                'shift_end' => '17:00:00',
            ]
        );

        $bekasi = Site::updateOrCreate(
            ['code' => 'SITE-BKS'],
            [
                'name' => 'Site Bekasi (Gudang Logistik Cikarang)',
                'address' => 'Kawasan Industri Jababeka Blok C, Bekasi',
                'shift_start' => '08:00:00',
                'shift_end' => '17:00:00',
            ]
        );

        $employees = [
            ['employee_code' => 'OS-001', 'full_name' => 'Budi Santoso', 'site_id' => $jakarta->id],
            ['employee_code' => 'OS-002', 'full_name' => 'Siti Rahmawati', 'site_id' => $jakarta->id],
            ['employee_code' => 'OS-003', 'full_name' => 'Agus Setiawan', 'site_id' => $jakarta->id],
            ['employee_code' => 'OS-004', 'full_name' => 'Dewi Lestari', 'site_id' => $bekasi->id],
            ['employee_code' => 'OS-005', 'full_name' => 'Hendra Wijaya', 'site_id' => $bekasi->id],
            ['employee_code' => 'OS-006', 'full_name' => 'Rina Kartika', 'site_id' => $bekasi->id],
        ];

        $createdEmployees = [];
        foreach ($employees as $item) {
            $createdEmployees[$item['employee_code']] = Employee::updateOrCreate(
                ['employee_code' => $item['employee_code']],
                [
                    'full_name' => $item['full_name'],
                    'site_id' => $item['site_id'],
                ]
            );
        }

        // Seed 4 riwayat absensi kemarin dengan variasi status jadwal 08:00 - 17:00 WIB:
        // Tepat Waktu + Sesuai Jadwal, Terlambat + Sesuai Jadwal, Tepat Waktu + Pulang Cepat, dan Terlambat + Belum Pulang.
        $yesterday = now('Asia/Jakarta')->subDay();
        $yesterdayDate = $yesterday->toDateString();

        $historicalRecords = [
            ['code' => 'OS-001', 'in' => '07:54:12', 'out' => '17:03:45'],
            ['code' => 'OS-002', 'in' => '08:14:30', 'out' => '17:10:15'],
            ['code' => 'OS-004', 'in' => '07:58:05', 'out' => '16:40:20'],
            ['code' => 'OS-005', 'in' => '08:05:40', 'out' => null],
        ];

        foreach ($historicalRecords as $record) {
            $employee = $createdEmployees[$record['code']];
            Attendance::updateOrCreate(
                [
                    'employee_id' => $employee->id,
                    'attendance_date' => $yesterdayDate,
                ],
                [
                    'site_id' => $employee->site_id,
                    'check_in_at' => $yesterday->copy()->setTimeFromTimeString($record['in']),
                    'check_out_at' => $record['out'] !== null
                        ? $yesterday->copy()->setTimeFromTimeString($record['out'])
                        : null,
                ]
            );
        }
    }
}
