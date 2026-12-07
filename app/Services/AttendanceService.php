<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Site;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

class AttendanceService
{
    public const TIMEZONE = 'Asia/Jakarta';

    public const DEFAULT_SHIFT_START = '08:00:00';

    public const DEFAULT_SHIFT_END = '17:00:00';

    /**
     * @throws DomainException
     */
    public function checkIn(Employee|stdClass|array|int $employee): Attendance
    {
        $emp = $this->resolveEmployeeContext($employee);
        $now = now(self::TIMEZONE);
        $today = $now->toDateString();

        // Check-in stays unlocked outside shift hours; punctuality is evaluated separately.
        try {
            return DB::transaction(function () use ($emp, $now, $today): Attendance {
                /** @var Attendance|null $existing */
                $existing = Attendance::query()
                    ->where('employee_id', $emp['id'])
                    ->whereDate('attendance_date', $today)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null && $existing->check_in_at !== null) {
                    $jamMasuk = $existing->check_in_at->copy()->timezone(self::TIMEZONE)->format('H:i:s');
                    throw new DomainException(
                        "Absen masuk ditolak: {$emp['full_name']} ({$emp['employee_code']}) sudah melakukan absen masuk hari ini pada pukul {$jamMasuk} WIB."
                    );
                }

                if ($existing !== null) {
                    $existing->update([
                        'site_id' => $emp['site_id'],
                        'check_in_at' => $now,
                    ]);
                    $existing->refresh();

                    return $existing->load(['employee', 'site']);
                }

                return Attendance::query()->create([
                    'employee_id' => $emp['id'],
                    'site_id' => $emp['site_id'],
                    'attendance_date' => $today,
                    'check_in_at' => $now,
                ])->load(['employee', 'site']);
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainException(
                "Absen masuk ditolak: {$emp['full_name']} ({$emp['employee_code']}) sudah melakukan absen masuk hari ini."
            );
        }
    }

    /**
     * @throws DomainException
     */
    public function checkOut(Employee|stdClass|array|int $employee): Attendance
    {
        $emp = $this->resolveEmployeeContext($employee);
        $now = now(self::TIMEZONE);
        $today = $now->toDateString();

        return DB::transaction(function () use ($emp, $now, $today): Attendance {
            /** @var Attendance|null $existing */
            $existing = Attendance::query()
                ->where('employee_id', $emp['id'])
                ->whereDate('attendance_date', $today)
                ->lockForUpdate()
                ->first();

            if ($existing === null || $existing->check_in_at === null) {
                throw new DomainException(
                    "Absen pulang ditolak: {$emp['full_name']} ({$emp['employee_code']}) belum melakukan absen masuk hari ini."
                );
            }

            if ($existing->check_out_at !== null) {
                $jamPulang = $existing->check_out_at->copy()->timezone(self::TIMEZONE)->format('H:i:s');
                throw new DomainException(
                    "Absen pulang ditolak: {$emp['full_name']} ({$emp['employee_code']}) sudah melakukan absen pulang hari ini pada pukul {$jamPulang} WIB."
                );
            }

            $existing->update([
                'check_out_at' => $now,
            ]);
            $existing->refresh();

            return $existing->load(['employee', 'site']);
        });
    }

    /**
     * @return array{
     *     shift_start: string,
     *     shift_end: string,
     *     shift_label: string,
     *     check_in_status_key: string,
     *     check_in_status_label: string,
     *     check_out_status_key: string,
     *     check_out_status_label: string
     * }
     */
    public function evaluateSchedule(Attendance|stdClass|array|null $attendance, Site|stdClass|array|null $site = null): array
    {
        $shiftStartRaw = $this->shiftTime($this->readAttr($site, 'shift_start'), self::DEFAULT_SHIFT_START);
        $shiftEndRaw = $this->shiftTime($this->readAttr($site, 'shift_end'), self::DEFAULT_SHIFT_END);
        $shiftStartShort = substr($shiftStartRaw, 0, 5);
        $shiftEndShort = substr($shiftEndRaw, 0, 5);
        $shiftLabel = "{$shiftStartShort} - {$shiftEndShort} WIB";

        if ($attendance === null || $this->readAttr($attendance, 'attendance_date') === null) {
            return [
                'shift_start' => $shiftStartShort,
                'shift_end' => $shiftEndShort,
                'shift_label' => $shiftLabel,
                'check_in_status_key' => 'belum_absen',
                'check_in_status_label' => 'Belum tercatat',
                'check_out_status_key' => 'belum_pulang',
                'check_out_status_label' => 'Belum tercatat',
            ];
        }

        $dateString = $this->resolveAttendanceDate($attendance)->toDateString();
        $scheduledIn = Carbon::parse("{$dateString} {$shiftStartRaw}", self::TIMEZONE);
        $scheduledOut = Carbon::parse("{$dateString} {$shiftEndRaw}", self::TIMEZONE);
        $actualIn = $this->toCarbon($this->readAttr($attendance, 'check_in_at'));
        $actualOut = $this->toCarbon($this->readAttr($attendance, 'check_out_at'));

        $checkInStatusKey = 'belum_absen';
        $checkInStatusLabel = 'Belum tercatat';

        if ($actualIn !== null) {
            if ($actualIn->lte($scheduledIn)) {
                $checkInStatusKey = 'tepat_waktu';
                $checkInStatusLabel = 'Tepat Waktu';
            } else {
                $diffSecs = (int) abs($scheduledIn->diffInSeconds($actualIn));
                $lateMins = max(1, intdiv($diffSecs, 60));
                $checkInStatusKey = 'terlambat';
                $checkInStatusLabel = 'Terlambat (+'.$this->formatMinutes($lateMins).')';
            }
        }

        $checkOutStatusKey = 'belum_pulang';
        $checkOutStatusLabel = 'Belum tercatat';

        if ($actualOut !== null) {
            if ($actualOut->lt($scheduledOut)) {
                $diffSecs = (int) abs($actualOut->diffInSeconds($scheduledOut));
                $earlyMins = max(1, intdiv($diffSecs, 60));
                $checkOutStatusKey = 'pulang_cepat';
                $checkOutStatusLabel = 'Pulang Cepat (-'.$this->formatMinutes($earlyMins).')';
            } else {
                $checkOutStatusKey = 'sesuai_jadwal';
                $checkOutStatusLabel = 'Sesuai Jadwal';
            }
        }

        return [
            'shift_start' => $shiftStartShort,
            'shift_end' => $shiftEndShort,
            'shift_label' => $shiftLabel,
            'check_in_status_key' => $checkInStatusKey,
            'check_in_status_label' => $checkInStatusLabel,
            'check_out_status_key' => $checkOutStatusKey,
            'check_out_status_label' => $checkOutStatusLabel,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDashboardPayload(?string $dateFilter = null, ?int $siteIdFilter = null): array
    {
        $now = now(self::TIMEZONE);
        $today = $now->toDateString();

        $sites = Site::query()
            ->withCount('employees')
            ->orderBy('name')
            ->get();

        $employees = Employee::query()
            ->with([
                'site',
                'attendances' => fn ($query) => $query->whereDate('attendance_date', $today),
            ])
            ->orderBy('employee_code')
            ->get();

        $checkedInBySite = $employees
            ->map(function (Employee|stdClass|array $emp): Attendance|stdClass|array|null {
                $atts = $this->readAttr($emp, 'attendances');

                if ($atts instanceof Collection) {
                    return $atts->first();
                }

                return is_array($atts) ? ($atts[0] ?? null) : null;
            })
            ->filter(fn (Attendance|stdClass|array|null $att): bool => $att !== null && $this->toCarbon($this->readAttr($att, 'check_in_at')) !== null)
            ->groupBy(fn (Attendance|stdClass|array $att): int => (int) $this->readAttr($att, 'site_id', 0))
            ->map(fn (Collection $group): int => $group->count());

        // Rows may arrive as Site models or stdClass (DB::table / raw queries); read them the same way.
        $sitesPayload = $sites->map(function (Site|stdClass|array $site) use ($checkedInBySite): array {
            $siteId = (int) $this->readAttr($site, 'id', 0);
            $shiftStart = substr($this->shiftTime($this->readAttr($site, 'shift_start'), self::DEFAULT_SHIFT_START), 0, 5);
            $shiftEnd = substr($this->shiftTime($this->readAttr($site, 'shift_end'), self::DEFAULT_SHIFT_END), 0, 5);

            return [
                'id' => $siteId,
                'code' => (string) $this->readAttr($site, 'code', ''),
                'name' => (string) $this->readAttr($site, 'name', ''),
                'address' => (string) $this->readAttr($site, 'address', ''),
                'shift_start' => $shiftStart,
                'shift_end' => $shiftEnd,
                'shift_label' => "{$shiftStart} - {$shiftEnd} WIB",
                'employees_count' => (int) $this->readAttr($site, 'employees_count', 0),
                'checked_in_today' => (int) $checkedInBySite->get($siteId, 0),
            ];
        })->values()->all();

        $employeesPayload = $employees->map(function (Employee|stdClass|array $employee): array {
            $atts = $this->readAttr($employee, 'attendances');
            /** @var Attendance|stdClass|array|null $todayAtt */
            $todayAtt = $atts instanceof Collection ? $atts->first() : (is_array($atts) ? ($atts[0] ?? null) : null);
            $site = $this->readAttr($employee, 'site');

            $checkInCarbon = $this->toCarbon($this->readAttr($todayAtt, 'check_in_at'));
            $checkOutCarbon = $this->toCarbon($this->readAttr($todayAtt, 'check_out_at'));

            $statusKey = 'belum_absen';
            $statusLabel = 'Belum Absen';

            if ($checkInCarbon !== null && $checkOutCarbon !== null) {
                $statusKey = 'lengkap';
                $statusLabel = 'Lengkap';
            } elseif ($checkInCarbon !== null) {
                $statusKey = 'sudah_masuk';
                $statusLabel = 'Sedang Bertugas';
            }

            $schedule = $this->evaluateSchedule($todayAtt, $site);

            return [
                'id' => (int) $this->readAttr($employee, 'id', 0),
                'employee_code' => (string) $this->readAttr($employee, 'employee_code', ''),
                'full_name' => (string) $this->readAttr($employee, 'full_name', ''),
                'site_id' => (int) $this->readAttr($employee, 'site_id', 0),
                'site_code' => $this->readAttr($site, 'code'),
                'site_name' => $this->readAttr($site, 'name'),
                'shift_label' => $schedule['shift_label'],
                'today_status' => $statusKey,
                'today_status_label' => $statusLabel,
                'check_in_time' => $checkInCarbon?->format('H:i:s'),
                'check_out_time' => $checkOutCarbon?->format('H:i:s'),
                'check_in_status_key' => $schedule['check_in_status_key'],
                'check_in_status_label' => $schedule['check_in_status_label'],
                'check_out_status_key' => $schedule['check_out_status_key'],
                'check_out_status_label' => $schedule['check_out_status_label'],
            ];
        })->values()->all();

        $checkedInToday = collect($employeesPayload)->whereIn('today_status', ['sudah_masuk', 'lengkap'])->count();
        $checkedOutToday = collect($employeesPayload)->where('today_status', 'lengkap')->count();
        $totalEmployees = count($employeesPayload);

        $historyQuery = Attendance::query()
            ->with(['employee', 'site'])
            ->orderByDesc('attendance_date')
            ->orderByDesc('check_in_at');

        if ($dateFilter !== null && $dateFilter !== '') {
            $historyQuery->whereDate('attendance_date', $dateFilter);
        }

        if ($siteIdFilter !== null && $siteIdFilter > 0) {
            $historyQuery->where('site_id', $siteIdFilter);
        }

        $attendancesPayload = $historyQuery->get()->map(function (Attendance|stdClass|array $attendance): array {
            $employee = $this->readAttr($attendance, 'employee');
            $site = $this->readAttr($attendance, 'site');
            $checkInCarbon = $this->toCarbon($this->readAttr($attendance, 'check_in_at'));
            $checkOutCarbon = $this->toCarbon($this->readAttr($attendance, 'check_out_at'));
            $dateObj = $this->resolveAttendanceDate($attendance)->locale('id');
            $isComplete = $checkInCarbon !== null && $checkOutCarbon !== null;
            $schedule = $this->evaluateSchedule($attendance, $site);

            return [
                'id' => (int) $this->readAttr($attendance, 'id', 0),
                'employee_id' => (int) $this->readAttr($attendance, 'employee_id', 0),
                'employee_code' => $this->readAttr($employee, 'employee_code'),
                'employee_name' => $this->readAttr($employee, 'full_name'),
                'site_id' => (int) $this->readAttr($attendance, 'site_id', 0),
                'site_code' => $this->readAttr($site, 'code'),
                'site_name' => $this->readAttr($site, 'name'),
                'shift_label' => $schedule['shift_label'],
                'attendance_date' => $dateObj->toDateString(),
                'attendance_date_formatted' => $dateObj->translatedFormat('d M Y'),
                'check_in_time' => $checkInCarbon?->format('H:i:s'),
                'check_out_time' => $checkOutCarbon?->format('H:i:s'),
                'check_in_status_key' => $schedule['check_in_status_key'],
                'check_in_status_label' => $schedule['check_in_status_label'],
                'check_out_status_key' => $schedule['check_out_status_key'],
                'check_out_status_label' => $schedule['check_out_status_label'],
                'status_key' => $isComplete ? 'lengkap' : 'belum_pulang',
                'status_label' => $isComplete ? 'Lengkap' : 'Belum Pulang',
            ];
        })->values()->all();

        return [
            'engine' => 'laravel',
            'today' => $today,
            'today_formatted' => $now->copy()->locale('id')->translatedFormat('l, d F Y'),
            'default_shift_label' => substr(self::DEFAULT_SHIFT_START, 0, 5).' - '.substr(self::DEFAULT_SHIFT_END, 0, 5).' WIB',
            'filters' => [
                'date' => ($dateFilter !== null && $dateFilter !== '') ? $dateFilter : null,
                'site_id' => ($siteIdFilter !== null && $siteIdFilter > 0) ? $siteIdFilter : null,
            ],
            'summary' => [
                'total_employees' => $totalEmployees,
                'checked_in_today' => $checkedInToday,
                'checked_out_today' => $checkedOutToday,
                'not_checked_in_today' => max(0, $totalEmployees - $checkedInToday),
            ],
            'sites' => $sitesPayload,
            'employees' => $employeesPayload,
            'attendances' => $attendancesPayload,
        ];
    }

    /**
     * Normalize Employee model, stdClass row, array, or ID into a consistent record.
     *
     * @return array{id: int, full_name: string, employee_code: string, site_id: int}
     */
    private function resolveEmployeeContext(Employee|stdClass|array|int $employee): array
    {
        if (is_int($employee)) {
            $employee = Employee::query()->findOrFail($employee);
        }

        return [
            'id' => (int) $this->readAttr($employee, 'id', 0),
            'full_name' => (string) $this->readAttr($employee, 'full_name', ''),
            'employee_code' => (string) $this->readAttr($employee, 'employee_code', ''),
            'site_id' => (int) $this->readAttr($employee, 'site_id', 0),
        ];
    }

    private function resolveAttendanceDate(Attendance|stdClass|array $attendance): Carbon
    {
        $date = $this->toCarbon($this->readAttr($attendance, 'attendance_date'));

        return $date ?? now(self::TIMEZONE)->startOfDay();
    }

    /**
     * Read a field from an Eloquent model, stdClass row, or array without "undefined property" errors.
     */
    private function readAttr(Model|stdClass|array|null $source, string $key, mixed $default = null): mixed
    {
        if ($source === null) {
            return $default;
        }

        if ($source instanceof Model) {
            return $source->getAttribute($key) ?? $default;
        }

        if ($source instanceof stdClass) {
            return property_exists($source, $key) ? ($source->{$key} ?? $default) : $default;
        }

        return $source[$key] ?? $default;
    }

    /**
     * Raw rows hold datetimes as strings in app time (WIB); casted models hold Carbon instances.
     */
    private function toCarbon(mixed $value): ?Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->timezone(self::TIMEZONE);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value, self::TIMEZONE);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private function shiftTime(mixed $value, string $default): string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $value) === 1 ? $value : $default;
    }

    private function formatMinutes(int $minutes): string
    {
        if ($minutes < 60) {
            return "{$minutes} mnt";
        }

        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        return $remaining > 0 ? "{$hours}j {$remaining}m" : "{$hours}j";
    }
}
