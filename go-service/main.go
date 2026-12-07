package main

import (
	"bufio"
	"database/sql"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"log"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	_ "github.com/go-sql-driver/mysql"
	_ "modernc.org/sqlite"
)

const (
	defaultShiftStart = "08:00:00"
	defaultShiftEnd   = "17:00:00"
	sqlDateTimeLayout = "2006-01-02 15:04:05"
	sqlDateLayout     = "2006-01-02"
)

var (
	wibZone       = time.FixedZone("WIB", 7*3600)
	errValidation = errors.New("validation_error")
	errNotFound   = errors.New("not_found")
)

type Server struct {
	db      *sql.DB
	nowFunc func() time.Time
}

type SiteRecord struct {
	ID         int
	Code       string
	Name       string
	Address    string
	ShiftStart string
	ShiftEnd   string
	EmpCount   int
}

type EmployeeRecord struct {
	ID           int
	EmployeeCode string
	FullName     string
	SiteID       int
	SiteCode     string
	SiteName     string
	ShiftStart   string
	ShiftEnd     string
}

type AttendanceRecord struct {
	ID             int
	EmployeeID     int
	EmployeeCode   string
	EmployeeName   string
	SiteID         int
	SiteCode       string
	SiteName       string
	ShiftStart     string
	ShiftEnd       string
	AttendanceDate string
	CheckInAt      sql.NullString
	CheckOutAt     sql.NullString
}

type ScheduleEvaluation struct {
	ShiftStart          string
	ShiftEnd            string
	ShiftLabel          string
	CheckInStatusKey    string
	CheckInStatusLabel  string
	CheckOutStatusKey   string
	CheckOutStatusLabel string
}

type ActionRequest struct {
	EmployeeID   int     `json:"employee_id"`
	FilterDate   *string `json:"filter_date"`
	FilterSiteID *int    `json:"filter_site_id"`
}

func NewServer(db *sql.DB, nowFunc func() time.Time) *Server {
	if nowFunc == nil {
		nowFunc = func() time.Time { return time.Now().In(wibZone) }
	}
	return &Server{
		db:      db,
		nowFunc: nowFunc,
	}
}

func (s *Server) Routes() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /api/health", s.handleHealth)
	mux.HandleFunc("GET /api/state", s.handleState)
	mux.HandleFunc("POST /api/check-in", s.handleCheckIn)
	mux.HandleFunc("POST /api/check-out", s.handleCheckOut)
	return mux
}

func (s *Server) handleHealth(w http.ResponseWriter, _ *http.Request) {
	writeJSON(w, http.StatusOK, map[string]any{
		"status":  "ok",
		"service": "hadiros-go",
		"engine":  "go",
	})
}

func (s *Server) handleState(w http.ResponseWriter, r *http.Request) {
	dateFilter := strings.TrimSpace(r.URL.Query().Get("date"))
	var siteIDFilter int
	if rawSite := strings.TrimSpace(r.URL.Query().Get("site_id")); rawSite != "" {
		parsed, err := strconv.Atoi(rawSite)
		if err == nil && parsed > 0 {
			siteIDFilter = parsed
		}
	}

	payload, err := s.buildDashboardPayload(dateFilter, siteIDFilter)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"message": "Gagal memuat data absensi dari layanan Go: " + err.Error(),
		})
		return
	}

	writeJSON(w, http.StatusOK, payload)
}

func (s *Server) handleCheckIn(w http.ResponseWriter, r *http.Request) {
	var req ActionRequest
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || req.EmployeeID <= 0 {
		writeJSON(w, http.StatusUnprocessableEntity, map[string]any{
			"message": "Silakan pilih karyawan terlebih dahulu sebelum melakukan absen masuk.",
		})
		return
	}

	msg, err := s.performCheckIn(req.EmployeeID)
	if err != nil {
		if errors.Is(err, errValidation) || errors.Is(err, errNotFound) {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]any{
				"message": unwrapMessage(err),
			})
			return
		}
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"message": "Terjadi kesalahan pada layanan Go: " + err.Error(),
		})
		return
	}

	dateFilter := ""
	if req.FilterDate != nil {
		dateFilter = strings.TrimSpace(*req.FilterDate)
	}
	siteFilter := 0
	if req.FilterSiteID != nil && *req.FilterSiteID > 0 {
		siteFilter = *req.FilterSiteID
	}

	payload, err := s.buildDashboardPayload(dateFilter, siteFilter)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"message": "Absen masuk tersimpan tetapi gagal memuat ulang state: " + err.Error(),
		})
		return
	}

	writeJSON(w, http.StatusCreated, map[string]any{
		"engine":  "go",
		"message": msg,
		"payload": payload,
	})
}

func (s *Server) handleCheckOut(w http.ResponseWriter, r *http.Request) {
	var req ActionRequest
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || req.EmployeeID <= 0 {
		writeJSON(w, http.StatusUnprocessableEntity, map[string]any{
			"message": "Silakan pilih karyawan terlebih dahulu sebelum melakukan absen pulang.",
		})
		return
	}

	msg, err := s.performCheckOut(req.EmployeeID)
	if err != nil {
		if errors.Is(err, errValidation) || errors.Is(err, errNotFound) {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]any{
				"message": unwrapMessage(err),
			})
			return
		}
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"message": "Terjadi kesalahan pada layanan Go: " + err.Error(),
		})
		return
	}

	dateFilter := ""
	if req.FilterDate != nil {
		dateFilter = strings.TrimSpace(*req.FilterDate)
	}
	siteFilter := 0
	if req.FilterSiteID != nil && *req.FilterSiteID > 0 {
		siteFilter = *req.FilterSiteID
	}

	payload, err := s.buildDashboardPayload(dateFilter, siteFilter)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"message": "Absen pulang tersimpan tetapi gagal memuat ulang state: " + err.Error(),
		})
		return
	}

	writeJSON(w, http.StatusOK, map[string]any{
		"engine":  "go",
		"message": msg,
		"payload": payload,
	})
}

func (s *Server) findEmployee(employeeID int) (*EmployeeRecord, error) {
	row := s.db.QueryRow(`
		SELECT e.id, e.employee_code, e.full_name, e.site_id,
		       st.code, st.name, COALESCE(st.shift_start, '08:00:00'), COALESCE(st.shift_end, '17:00:00')
		FROM employees e
		JOIN sites st ON st.id = e.site_id
		WHERE e.id = ?
	`, employeeID)

	var emp EmployeeRecord
	if err := row.Scan(
		&emp.ID,
		&emp.EmployeeCode,
		&emp.FullName,
		&emp.SiteID,
		&emp.SiteCode,
		&emp.SiteName,
		&emp.ShiftStart,
		&emp.ShiftEnd,
	); err != nil {
		if errors.Is(err, sql.ErrNoRows) {
			return nil, fmt.Errorf("%w:Data karyawan yang dipilih tidak ditemukan.", errNotFound)
		}
		return nil, err
	}
	return &emp, nil
}

func (s *Server) performCheckIn(employeeID int) (string, error) {
	emp, err := s.findEmployee(employeeID)
	if err != nil {
		return "", err
	}

	now := s.nowFunc().In(wibZone)
	today := now.Format(sqlDateLayout)
	nowStr := now.Format(sqlDateTimeLayout)

	var existingID int
	var existingIn sql.NullString
	err = s.db.QueryRow(`
		SELECT id, check_in_at
		FROM attendances
		WHERE employee_id = ? AND date(attendance_date) = ?
		LIMIT 1
	`, emp.ID, today).Scan(&existingID, &existingIn)

	if err != nil && !errors.Is(err, sql.ErrNoRows) {
		return "", err
	}

	if err == nil && existingIn.Valid && strings.TrimSpace(existingIn.String) != "" {
		tIn := parseWIBTime(existingIn.String)
		return "", fmt.Errorf(
			"%w:Absen masuk ditolak: %s (%s) sudah melakukan absen masuk hari ini pada pukul %s WIB.",
			errValidation,
			emp.FullName,
			emp.EmployeeCode,
			tIn.Format("15:04:05"),
		)
	}

	if err == nil && existingID > 0 {
		_, err = s.db.Exec(`
			UPDATE attendances
			SET site_id = ?, check_in_at = ?, updated_at = ?
			WHERE id = ?
		`, emp.SiteID, nowStr, nowStr, existingID)
		if err != nil {
			return "", err
		}
	} else {
		_, err = s.db.Exec(`
			INSERT INTO attendances (employee_id, site_id, attendance_date, check_in_at, check_out_at, created_at, updated_at)
			VALUES (?, ?, ?, ?, NULL, ?, ?)
		`, emp.ID, emp.SiteID, today, nowStr, nowStr, nowStr)
		if err != nil {
			return "", err
		}
	}

	rec := &AttendanceRecord{
		AttendanceDate: today,
		CheckInAt:      sql.NullString{String: nowStr, Valid: true},
		ShiftStart:     emp.ShiftStart,
		ShiftEnd:       emp.ShiftEnd,
	}
	eval := evaluateSchedule(rec, emp.ShiftStart, emp.ShiftEnd)

	return fmt.Sprintf(
		"Absen masuk berhasil: %s (%s) tercatat pukul %s WIB di %s (%s, jadwal masuk %s WIB).",
		emp.FullName,
		emp.EmployeeCode,
		now.Format("15:04:05"),
		emp.SiteName,
		eval.CheckInStatusLabel,
		eval.ShiftStart,
	), nil
}

func (s *Server) performCheckOut(employeeID int) (string, error) {
	emp, err := s.findEmployee(employeeID)
	if err != nil {
		return "", err
	}

	now := s.nowFunc().In(wibZone)
	today := now.Format(sqlDateLayout)
	nowStr := now.Format(sqlDateTimeLayout)

	var existingID int
	var existingIn sql.NullString
	var existingOut sql.NullString
	err = s.db.QueryRow(`
		SELECT id, check_in_at, check_out_at
		FROM attendances
		WHERE employee_id = ? AND date(attendance_date) = ?
		LIMIT 1
	`, emp.ID, today).Scan(&existingID, &existingIn, &existingOut)

	if errors.Is(err, sql.ErrNoRows) || !existingIn.Valid || strings.TrimSpace(existingIn.String) == "" {
		return "", fmt.Errorf(
			"%w:Absen pulang ditolak: %s (%s) belum melakukan absen masuk hari ini.",
			errValidation,
			emp.FullName,
			emp.EmployeeCode,
		)
	}
	if err != nil {
		return "", err
	}

	if existingOut.Valid && strings.TrimSpace(existingOut.String) != "" {
		tOut := parseWIBTime(existingOut.String)
		return "", fmt.Errorf(
			"%w:Absen pulang ditolak: %s (%s) sudah melakukan absen pulang hari ini pada pukul %s WIB.",
			errValidation,
			emp.FullName,
			emp.EmployeeCode,
			tOut.Format("15:04:05"),
		)
	}

	_, err = s.db.Exec(`
		UPDATE attendances
		SET check_out_at = ?, updated_at = ?
		WHERE id = ?
	`, nowStr, nowStr, existingID)
	if err != nil {
		return "", err
	}

	rec := &AttendanceRecord{
		AttendanceDate: today,
		CheckInAt:      existingIn,
		CheckOutAt:     sql.NullString{String: nowStr, Valid: true},
		ShiftStart:     emp.ShiftStart,
		ShiftEnd:       emp.ShiftEnd,
	}
	eval := evaluateSchedule(rec, emp.ShiftStart, emp.ShiftEnd)

	return fmt.Sprintf(
		"Absen pulang berhasil: %s (%s) tercatat pukul %s WIB di %s (%s, jadwal pulang %s WIB).",
		emp.FullName,
		emp.EmployeeCode,
		now.Format("15:04:05"),
		emp.SiteName,
		eval.CheckOutStatusLabel,
		eval.ShiftEnd,
	), nil
}

func (s *Server) buildDashboardPayload(dateFilter string, siteIDFilter int) (map[string]any, error) {
	now := s.nowFunc().In(wibZone)
	today := now.Format(sqlDateLayout)

	// 1. Load sites
	siteRows, err := s.db.Query(`
		SELECT st.id, st.code, st.name, st.address,
		       COALESCE(st.shift_start, '08:00:00'),
		       COALESCE(st.shift_end, '08:00:00'),
		       COUNT(e.id) AS employees_count
		FROM sites st
		LEFT JOIN employees e ON e.site_id = st.id
		GROUP BY st.id, st.code, st.name, st.address, st.shift_start, st.shift_end
		ORDER BY st.name ASC
	`)
	if err != nil {
		return nil, err
	}
	defer siteRows.Close()

	var sites []SiteRecord
	for siteRows.Next() {
		var st SiteRecord
		if err := siteRows.Scan(&st.ID, &st.Code, &st.Name, &st.Address, &st.ShiftStart, &st.ShiftEnd, &st.EmpCount); err != nil {
			return nil, err
		}
		if st.ShiftStart == "" {
			st.ShiftStart = defaultShiftStart
		}
		if st.ShiftEnd == "" || st.ShiftEnd == "08:00:00" {
			st.ShiftEnd = defaultShiftEnd
		}
		sites = append(sites, st)
	}

	// Re-read exact shift_end cleanly (in case site has custom shift_end)
	siteShiftEndMap := map[int]string{}
	endRows, err := s.db.Query(`SELECT id, COALESCE(shift_end, '17:00:00') FROM sites`)
	if err == nil {
		for endRows.Next() {
			var id int
			var se string
			if endRows.Scan(&id, &se) == nil && se != "" {
				siteShiftEndMap[id] = se
			}
		}
		endRows.Close()
	}
	for i := range sites {
		if se, ok := siteShiftEndMap[sites[i].ID]; ok {
			sites[i].ShiftEnd = se
		}
	}

	// 2. Load employees + today's attendance
	empRows, err := s.db.Query(`
		SELECT e.id, e.employee_code, e.full_name, e.site_id,
		       st.code, st.name,
		       COALESCE(st.shift_start, '08:00:00'),
		       COALESCE(st.shift_end, '17:00:00'),
		       a.id, a.site_id, a.check_in_at, a.check_out_at
		FROM employees e
		JOIN sites st ON st.id = e.site_id
		LEFT JOIN attendances a ON a.employee_id = e.id AND date(a.attendance_date) = ?
		ORDER BY e.employee_code ASC
	`, today)
	if err != nil {
		return nil, err
	}
	defer empRows.Close()

	checkedInBySite := map[int]int{}
	employeesPayload := make([]map[string]any, 0)
	checkedInToday := 0
	checkedOutToday := 0

	for empRows.Next() {
		var emp EmployeeRecord
		var attID sql.NullInt64
		var attSiteID sql.NullInt64
		var checkIn sql.NullString
		var checkOut sql.NullString

		if err := empRows.Scan(
			&emp.ID, &emp.EmployeeCode, &emp.FullName, &emp.SiteID,
			&emp.SiteCode, &emp.SiteName, &emp.ShiftStart, &emp.ShiftEnd,
			&attID, &attSiteID, &checkIn, &checkOut,
		); err != nil {
			return nil, err
		}

		var todayAtt *AttendanceRecord
		statusKey := "belum_absen"
		statusLabel := "Belum Absen"
		var checkInTime any = nil
		var checkOutTime any = nil

		hasIn := checkIn.Valid && strings.TrimSpace(checkIn.String) != ""
		hasOut := checkOut.Valid && strings.TrimSpace(checkOut.String) != ""

		if attID.Valid {
			todayAtt = &AttendanceRecord{
				ID:             int(attID.Int64),
				AttendanceDate: today,
				CheckInAt:      checkIn,
				CheckOutAt:     checkOut,
			}
		}

		if hasIn && hasOut {
			statusKey = "lengkap"
			statusLabel = "Lengkap"
			checkedInToday++
			checkedOutToday++
		} else if hasIn {
			statusKey = "sudah_masuk"
			statusLabel = "Sedang Bertugas"
			checkedInToday++
		}

		if hasIn {
			tIn := parseWIBTime(checkIn.String)
			checkInTime = tIn.Format("15:04:05")
			targetSite := emp.SiteID
			if attSiteID.Valid {
				targetSite = int(attSiteID.Int64)
			}
			checkedInBySite[targetSite]++
		}
		if hasOut {
			tOut := parseWIBTime(checkOut.String)
			checkOutTime = tOut.Format("15:04:05")
		}

		eval := evaluateSchedule(todayAtt, emp.ShiftStart, emp.ShiftEnd)

		employeesPayload = append(employeesPayload, map[string]any{
			"id":                     emp.ID,
			"employee_code":          emp.EmployeeCode,
			"full_name":              emp.FullName,
			"site_id":                emp.SiteID,
			"site_code":              emp.SiteCode,
			"site_name":              emp.SiteName,
			"shift_label":            eval.ShiftLabel,
			"today_status":           statusKey,
			"today_status_label":     statusLabel,
			"check_in_time":          checkInTime,
			"check_out_time":         checkOutTime,
			"check_in_status_key":    eval.CheckInStatusKey,
			"check_in_status_label":  eval.CheckInStatusLabel,
			"check_out_status_key":   eval.CheckOutStatusKey,
			"check_out_status_label": eval.CheckOutStatusLabel,
		})
	}

	sitesPayload := make([]map[string]any, 0, len(sites))
	for _, st := range sites {
		sStart := shortTime(st.ShiftStart, "08:00")
		sEnd := shortTime(st.ShiftEnd, "17:00")
		sitesPayload = append(sitesPayload, map[string]any{
			"id":               st.ID,
			"code":             st.Code,
			"name":             st.Name,
			"address":          st.Address,
			"shift_start":      sStart,
			"shift_end":        sEnd,
			"shift_label":      fmt.Sprintf("%s - %s WIB", sStart, sEnd),
			"employees_count":  st.EmpCount,
			"checked_in_today": checkedInBySite[st.ID],
		})
	}

	// 3. Load filtered attendance history
	query := `
		SELECT a.id, a.employee_id, e.employee_code, e.full_name,
		       a.site_id, st.code, st.name,
		       COALESCE(st.shift_start, '08:00:00'),
		       COALESCE(st.shift_end, '17:00:00'),
		       date(a.attendance_date), a.check_in_at, a.check_out_at
		FROM attendances a
		JOIN employees e ON e.id = a.employee_id
		JOIN sites st ON st.id = a.site_id
		WHERE 1=1
	`
	var args []any
	if dateFilter != "" {
		query += ` AND date(a.attendance_date) = ?`
		args = append(args, dateFilter)
	}
	if siteIDFilter > 0 {
		query += ` AND a.site_id = ?`
		args = append(args, siteIDFilter)
	}
	query += ` ORDER BY date(a.attendance_date) DESC, a.check_in_at DESC`

	attRows, err := s.db.Query(query, args...)
	if err != nil {
		return nil, err
	}
	defer attRows.Close()

	attendancesPayload := make([]map[string]any, 0)
	for attRows.Next() {
		var rec AttendanceRecord
		if err := attRows.Scan(
			&rec.ID, &rec.EmployeeID, &rec.EmployeeCode, &rec.EmployeeName,
			&rec.SiteID, &rec.SiteCode, &rec.SiteName,
			&rec.ShiftStart, &rec.ShiftEnd,
			&rec.AttendanceDate, &rec.CheckInAt, &rec.CheckOutAt,
		); err != nil {
			return nil, err
		}

		hasIn := rec.CheckInAt.Valid && strings.TrimSpace(rec.CheckInAt.String) != ""
		hasOut := rec.CheckOutAt.Valid && strings.TrimSpace(rec.CheckOutAt.String) != ""
		isComplete := hasIn && hasOut

		var inTime any = nil
		var outTime any = nil
		if hasIn {
			inTime = parseWIBTime(rec.CheckInAt.String).Format("15:04:05")
		}
		if hasOut {
			outTime = parseWIBTime(rec.CheckOutAt.String).Format("15:04:05")
		}

		eval := evaluateSchedule(&rec, rec.ShiftStart, rec.ShiftEnd)
		dateParsed, _ := time.ParseInLocation(sqlDateLayout, rec.AttendanceDate, wibZone)

		statusKey := "belum_pulang"
		statusLabel := "Belum Pulang"
		if isComplete {
			statusKey = "lengkap"
			statusLabel = "Lengkap"
		}

		attendancesPayload = append(attendancesPayload, map[string]any{
			"id":                        rec.ID,
			"employee_id":               rec.EmployeeID,
			"employee_code":             rec.EmployeeCode,
			"employee_name":             rec.EmployeeName,
			"site_id":                   rec.SiteID,
			"site_code":                 rec.SiteCode,
			"site_name":                 rec.SiteName,
			"shift_label":               eval.ShiftLabel,
			"attendance_date":           rec.AttendanceDate,
			"attendance_date_formatted": formatIndonesianShortDate(dateParsed),
			"check_in_time":             inTime,
			"check_out_time":            outTime,
			"check_in_status_key":       eval.CheckInStatusKey,
			"check_in_status_label":     eval.CheckInStatusLabel,
			"check_out_status_key":      eval.CheckOutStatusKey,
			"check_out_status_label":    eval.CheckOutStatusLabel,
			"status_key":                statusKey,
			"status_label":              statusLabel,
		})
	}

	var filterDateVal any = nil
	if dateFilter != "" {
		filterDateVal = dateFilter
	}
	var filterSiteVal any = nil
	if siteIDFilter > 0 {
		filterSiteVal = siteIDFilter
	}

	totalEmployees := len(employeesPayload)
	notCheckedIn := totalEmployees - checkedInToday
	if notCheckedIn < 0 {
		notCheckedIn = 0
	}

	return map[string]any{
		"engine":              "go",
		"today":               today,
		"today_formatted":     formatIndonesianFullDate(now),
		"default_shift_label": "08:00 - 17:00 WIB",
		"filters": map[string]any{
			"date":    filterDateVal,
			"site_id": filterSiteVal,
		},
		"summary": map[string]any{
			"total_employees":      totalEmployees,
			"checked_in_today":     checkedInToday,
			"checked_out_today":    checkedOutToday,
			"not_checked_in_today": notCheckedIn,
		},
		"sites":       sitesPayload,
		"employees":   employeesPayload,
		"attendances": attendancesPayload,
	}, nil
}

func evaluateSchedule(att *AttendanceRecord, shiftStartRaw, shiftEndRaw string) ScheduleEvaluation {
	if strings.TrimSpace(shiftStartRaw) == "" {
		shiftStartRaw = defaultShiftStart
	}
	if strings.TrimSpace(shiftEndRaw) == "" {
		shiftEndRaw = defaultShiftEnd
	}
	sStart := shortTime(shiftStartRaw, "08:00")
	sEnd := shortTime(shiftEndRaw, "17:00")
	label := fmt.Sprintf("%s - %s WIB", sStart, sEnd)

	res := ScheduleEvaluation{
		ShiftStart:          sStart,
		ShiftEnd:            sEnd,
		ShiftLabel:          label,
		CheckInStatusKey:    "belum_absen",
		CheckInStatusLabel:  "Belum tercatat",
		CheckOutStatusKey:   "belum_pulang",
		CheckOutStatusLabel: "Belum tercatat",
	}

	if att == nil {
		return res
	}

	datePart := att.AttendanceDate
	if len(datePart) >= 10 {
		datePart = datePart[:10]
	}

	scheduledIn, errIn := time.ParseInLocation(sqlDateTimeLayout, datePart+" "+padTimeSeconds(shiftStartRaw), wibZone)
	scheduledOut, errOut := time.ParseInLocation(sqlDateTimeLayout, datePart+" "+padTimeSeconds(shiftEndRaw), wibZone)

	if att.CheckInAt.Valid && strings.TrimSpace(att.CheckInAt.String) != "" && errIn == nil {
		actualIn := parseWIBTime(att.CheckInAt.String)
		if !actualIn.After(scheduledIn) {
			res.CheckInStatusKey = "tepat_waktu"
			res.CheckInStatusLabel = "Tepat Waktu"
		} else {
			diffSecs := int(actualIn.Sub(scheduledIn).Seconds())
			lateMins := diffSecs / 60
			if lateMins < 1 {
				lateMins = 1
			}
			res.CheckInStatusKey = "terlambat"
			res.CheckInStatusLabel = fmt.Sprintf("Terlambat (+%s)", formatMinutes(lateMins))
		}
	}

	if att.CheckOutAt.Valid && strings.TrimSpace(att.CheckOutAt.String) != "" && errOut == nil {
		actualOut := parseWIBTime(att.CheckOutAt.String)
		if actualOut.Before(scheduledOut) {
			diffSecs := int(scheduledOut.Sub(actualOut).Seconds())
			earlyMins := diffSecs / 60
			if earlyMins < 1 {
				earlyMins = 1
			}
			res.CheckOutStatusKey = "pulang_cepat"
			res.CheckOutStatusLabel = fmt.Sprintf("Pulang Cepat (-%s)", formatMinutes(earlyMins))
		} else {
			res.CheckOutStatusKey = "sesuai_jadwal"
			res.CheckOutStatusLabel = "Sesuai Jadwal"
		}
	}

	return res
}

func formatMinutes(minutes int) string {
	if minutes < 60 {
		return fmt.Sprintf("%d mnt", minutes)
	}
	h := minutes / 60
	rem := minutes % 60
	if rem > 0 {
		return fmt.Sprintf("%dj %dm", h, rem)
	}
	return fmt.Sprintf("%dj", h)
}

func shortTime(val, fallback string) string {
	val = strings.TrimSpace(val)
	if len(val) >= 5 {
		return val[:5]
	}
	return fallback
}

func padTimeSeconds(val string) string {
	val = strings.TrimSpace(val)
	if len(val) == 5 {
		return val + ":00"
	}
	return val
}

func parseWIBTime(raw string) time.Time {
	raw = strings.TrimSpace(raw)
	for _, layout := range []string{
		sqlDateTimeLayout,
		time.RFC3339,
		"2006-01-02T15:04:05",
		"2006-01-02 15:04:05.000000",
	} {
		if t, err := time.ParseInLocation(layout, raw, wibZone); err == nil {
			return t.In(wibZone)
		}
	}
	return time.Now().In(wibZone)
}

func formatIndonesianFullDate(t time.Time) string {
	days := map[time.Weekday]string{
		time.Sunday:    "Minggu",
		time.Monday:    "Senin",
		time.Tuesday:   "Selasa",
		time.Wednesday: "Rabu",
		time.Thursday:  "Kamis",
		time.Friday:    "Jumat",
		time.Saturday:  "Sabtu",
	}
	months := []string{
		"", "Januari", "Februari", "Maret", "April", "Mei", "Juni",
		"Juli", "Agustus", "September", "Oktober", "November", "Desember",
	}
	return fmt.Sprintf("%s, %02d %s %d", days[t.Weekday()], t.Day(), months[int(t.Month())], t.Year())
}

func formatIndonesianShortDate(t time.Time) string {
	months := []string{
		"", "Jan", "Feb", "Mar", "Apr", "Mei", "Jun",
		"Jul", "Agu", "Sep", "Okt", "Nov", "Des",
	}
	if int(t.Month()) < 1 || int(t.Month()) > 12 {
		return t.Format(sqlDateLayout)
	}
	return fmt.Sprintf("%02d %s %d", t.Day(), months[int(t.Month())], t.Year())
}

func unwrapMessage(err error) string {
	msg := err.Error()
	for _, prefix := range []string{"validation_error:", "not_found:"} {
		if idx := strings.Index(msg, prefix); idx != -1 {
			return msg[idx+len(prefix):]
		}
	}
	return msg
}

func writeJSON(w http.ResponseWriter, status int, data any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(data)
}

func openSQLite(dbPath string) (*sql.DB, error) {
	dsn := dbPath + "?_pragma=busy_timeout(5000)&_pragma=foreign_keys(1)"
	db, err := sql.Open("sqlite", dsn)
	if err != nil {
		return nil, err
	}
	db.SetMaxOpenConns(1)
	if err := db.Ping(); err != nil {
		_ = db.Close()
		return nil, err
	}
	return db, nil
}

func openMySQL(host, port, database, user, pass string) (*sql.DB, error) {
	if host == "" {
		host = "127.0.0.1"
	}
	if port == "" {
		port = "3306"
	}
	tz := url.QueryEscape("'+07:00'")
	dsn := fmt.Sprintf("%s:%s@tcp(%s:%s)/%s?charset=utf8mb4&parseTime=false&time_zone=%s", user, pass, host, port, database, tz)
	db, err := sql.Open("mysql", dsn)
	if err != nil {
		return nil, err
	}
	db.SetMaxOpenConns(10)
	db.SetConnMaxLifetime(3 * time.Minute)
	if err := db.Ping(); err != nil {
		_ = db.Close()
		return nil, err
	}
	return db, nil
}

func loadDotEnv(path string) map[string]string {
	values := map[string]string{}
	f, err := os.Open(path)
	if err != nil {
		return values
	}
	defer f.Close()

	scanner := bufio.NewScanner(f)
	for scanner.Scan() {
		line := strings.TrimSpace(scanner.Text())
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		idx := strings.IndexByte(line, '=')
		if idx <= 0 {
			continue
		}
		key := strings.TrimSpace(line[:idx])
		val := strings.TrimSpace(line[idx+1:])
		if len(val) >= 2 && ((val[0] == '"' && val[len(val)-1] == '"') || (val[0] == '\'' && val[len(val)-1] == '\'')) {
			val = val[1 : len(val)-1]
		}
		values[key] = val
	}
	return values
}

func envOrMap(key string, dotEnv map[string]string, fallback string) string {
	if v := strings.TrimSpace(os.Getenv(key)); v != "" {
		return v
	}
	if v, ok := dotEnv[key]; ok && strings.TrimSpace(v) != "" {
		return strings.TrimSpace(v)
	}
	return fallback
}

func main() {
	envPathFlag := flag.String("env", "../.env", "Path to Laravel .env file")
	addrFlag := flag.String("addr", "", "HTTP listen address (default 127.0.0.1:8081)")
	driverFlag := flag.String("driver", "", "Database driver override (mysql or sqlite)")
	dbFlag := flag.String("db", "", "SQLite file path or MySQL database name override")
	flag.Parse()

	dotEnv := loadDotEnv(*envPathFlag)
	if len(dotEnv) == 0 && *envPathFlag == "../.env" {
		dotEnv = loadDotEnv(".env")
	}

	addr := *addrFlag
	if addr == "" {
		addr = envOrMap("GO_SERVICE_ADDR", dotEnv, "127.0.0.1:8081")
	}

	driver := strings.ToLower(*driverFlag)
	if driver == "" {
		driver = strings.ToLower(envOrMap("DB_CONNECTION", dotEnv, "sqlite"))
	}

	var (
		db     *sql.DB
		err    error
		dbDesc string
	)

	if driver == "mysql" || driver == "mariadb" {
		host := envOrMap("DB_HOST", dotEnv, "127.0.0.1")
		port := envOrMap("DB_PORT", dotEnv, "3306")
		dbName := *dbFlag
		if dbName == "" {
			dbName = envOrMap("DB_DATABASE", dotEnv, "laravel")
		}
		user := envOrMap("DB_USERNAME", dotEnv, "root")
		pass := os.Getenv("DB_PASSWORD")
		if pass == "" {
			pass = dotEnv["DB_PASSWORD"]
		}
		dbDesc = fmt.Sprintf("mysql://%s@%s:%s/%s", user, host, port, dbName)
		db, err = openMySQL(host, port, dbName, user, pass)
	} else {
		sqlitePath := *dbFlag
		if sqlitePath == "" {
			sqlitePath = envOrMap("GO_DB_PATH", dotEnv, "")
		}
		if sqlitePath == "" {
			envDb := envOrMap("DB_DATABASE", dotEnv, "")
			if envDb != "" && strings.HasSuffix(strings.ToLower(envDb), ".sqlite") {
				sqlitePath = envDb
			} else {
				baseDir := filepath.Dir(*envPathFlag)
				sqlitePath = filepath.Join(baseDir, "database", "database.sqlite")
			}
		}
		dbDesc = fmt.Sprintf("sqlite://%s", sqlitePath)
		db, err = openSQLite(sqlitePath)
	}

	if err != nil {
		log.Fatalf("Gagal menghubungkan database (%s): %v", dbDesc, err)
	}
	defer db.Close()

	srv := NewServer(db, nil)
	log.Printf("HadirOS Go Attendance API berjalan di http://%s (%s)", addr, dbDesc)
	if err := http.ListenAndServe(addr, srv.Routes()); err != nil {
		log.Fatalf("Server Go berhenti: %v", err)
	}
}
