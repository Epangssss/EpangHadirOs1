package main

import (
	"bytes"
	"database/sql"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func setupTestDB(t *testing.T) *sql.DB {
	t.Helper()
	db, err := sql.Open("sqlite", ":memory:")
	if err != nil {
		t.Fatalf("open sqlite: %v", err)
	}
	db.SetMaxOpenConns(1)

	schema := `
	CREATE TABLE sites (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		code TEXT UNIQUE NOT NULL,
		name TEXT NOT NULL,
		address TEXT NOT NULL,
		shift_start TEXT DEFAULT '08:00:00',
		shift_end TEXT DEFAULT '17:00:00'
	);
	CREATE TABLE employees (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		employee_code TEXT UNIQUE NOT NULL,
		full_name TEXT NOT NULL,
		site_id INTEGER NOT NULL
	);
	CREATE TABLE attendances (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		employee_id INTEGER NOT NULL,
		site_id INTEGER NOT NULL,
		attendance_date TEXT NOT NULL,
		check_in_at TEXT NULL,
		check_out_at TEXT NULL,
		created_at TEXT NULL,
		updated_at TEXT NULL,
		UNIQUE(employee_id, attendance_date)
	);
	INSERT INTO sites (id, code, name, address, shift_start, shift_end) VALUES
		(1, 'SITE-JKT', 'Site Jakarta Pusat (Gedung Artha)', 'Jakarta Pusat', '08:00:00', '17:00:00'),
		(2, 'SITE-BKS', 'Site Bekasi (Gudang Logistik Cikarang)', 'Bekasi', '08:00:00', '17:00:00');
	INSERT INTO employees (id, employee_code, full_name, site_id) VALUES
		(1, 'OS-001', 'Budi Santoso', 1),
		(2, 'OS-004', 'Dewi Lestari', 2);
	`
	if _, err := db.Exec(schema); err != nil {
		t.Fatalf("init schema: %v", err)
	}
	return db
}

func TestAttendanceWorkflowAndScheduleInGo(t *testing.T) {
	db := setupTestDB(t)
	defer db.Close()

	currentNow := time.Date(2026, 12, 8, 7, 55, 0, 0, wibZone)
	srv := NewServer(db, func() time.Time { return currentNow })
	handler := srv.Routes()

	// 1. Check-out before check-in -> 422
	reqOutBefore := httptest.NewRequest(http.MethodPost, "/api/check-out", bytes.NewBufferString(`{"employee_id":1}`))
	recOutBefore := httptest.NewRecorder()
	handler.ServeHTTP(recOutBefore, reqOutBefore)
	if recOutBefore.Code != http.StatusUnprocessableEntity {
		t.Fatalf("expected 422 before check-in, got %d", recOutBefore.Code)
	}

	// 2. On-time check-in (07:55 WIB) -> 201 + Tepat Waktu
	reqIn := httptest.NewRequest(http.MethodPost, "/api/check-in", bytes.NewBufferString(`{"employee_id":1}`))
	recIn := httptest.NewRecorder()
	handler.ServeHTTP(recIn, reqIn)
	if recIn.Code != http.StatusCreated {
		t.Fatalf("expected 201 on check-in, got %d: %s", recIn.Code, recIn.Body.String())
	}
	if !strings.Contains(recIn.Body.String(), "Tepat Waktu") {
		t.Fatalf("expected Tepat Waktu in response: %s", recIn.Body.String())
	}

	// 3. Duplicate check-in -> 422
	reqDupIn := httptest.NewRequest(http.MethodPost, "/api/check-in", bytes.NewBufferString(`{"employee_id":1}`))
	recDupIn := httptest.NewRecorder()
	handler.ServeHTTP(recDupIn, reqDupIn)
	if recDupIn.Code != http.StatusUnprocessableEntity {
		t.Fatalf("expected 422 on duplicate check-in, got %d", recDupIn.Code)
	}

	// 4. Valid check-out at 17:05 WIB -> 200 + Sesuai Jadwal
	currentNow = time.Date(2026, 12, 8, 17, 5, 0, 0, wibZone)
	reqOut := httptest.NewRequest(http.MethodPost, "/api/check-out", bytes.NewBufferString(`{"employee_id":1}`))
	recOut := httptest.NewRecorder()
	handler.ServeHTTP(recOut, reqOut)
	if recOut.Code != http.StatusOK {
		t.Fatalf("expected 200 on check-out, got %d: %s", recOut.Code, recOut.Body.String())
	}
	if !strings.Contains(recOut.Body.String(), "Sesuai Jadwal") {
		t.Fatalf("expected Sesuai Jadwal in response: %s", recOut.Body.String())
	}

	// 5. Duplicate check-out -> 422
	reqDupOut := httptest.NewRequest(http.MethodPost, "/api/check-out", bytes.NewBufferString(`{"employee_id":1}`))
	recDupOut := httptest.NewRecorder()
	handler.ServeHTTP(recDupOut, reqDupOut)
	if recDupOut.Code != http.StatusUnprocessableEntity {
		t.Fatalf("expected 422 on duplicate check-out, got %d", recDupOut.Code)
	}

	// 6. Late check-in (08:25) & Early check-out (16:40) on employee 2
	currentNow = time.Date(2026, 12, 8, 8, 25, 0, 0, wibZone)
	reqLate := httptest.NewRequest(http.MethodPost, "/api/check-in", bytes.NewBufferString(`{"employee_id":2}`))
	recLate := httptest.NewRecorder()
	handler.ServeHTTP(recLate, reqLate)
	if recLate.Code != http.StatusCreated || !strings.Contains(recLate.Body.String(), "Terlambat (+25 mnt)") {
		t.Fatalf("expected Terlambat (+25 mnt), got %d: %s", recLate.Code, recLate.Body.String())
	}

	currentNow = time.Date(2026, 12, 8, 16, 40, 0, 0, wibZone)
	reqEarly := httptest.NewRequest(http.MethodPost, "/api/check-out", bytes.NewBufferString(`{"employee_id":2}`))
	recEarly := httptest.NewRecorder()
	handler.ServeHTTP(recEarly, reqEarly)
	if recEarly.Code != http.StatusOK || !strings.Contains(recEarly.Body.String(), "Pulang Cepat (-20 mnt)") {
		t.Fatalf("expected Pulang Cepat (-20 mnt), got %d: %s", recEarly.Code, recEarly.Body.String())
	}

	// 7. Filter state by site_id=2
	reqState := httptest.NewRequest(http.MethodGet, "/api/state?date=2026-12-08&site_id=2", nil)
	recState := httptest.NewRecorder()
	handler.ServeHTTP(recState, reqState)
	if recState.Code != http.StatusOK {
		t.Fatalf("expected 200 on state, got %d", recState.Code)
	}
	var stateBody map[string]any
	if err := json.Unmarshal(recState.Body.Bytes(), &stateBody); err != nil {
		t.Fatalf("decode state: %v", err)
	}
	atts, _ := stateBody["attendances"].([]any)
	if len(atts) != 1 {
		t.Fatalf("expected 1 filtered record for site 2, got %d", len(atts))
	}
}
