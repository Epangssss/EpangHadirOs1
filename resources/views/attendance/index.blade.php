<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>HadirOS | Aplikasi Absensi Karyawan Outsourcing</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@500;600&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <a href="#main-content" class="skip-link">Langsung ke konten utama</a>

    <div class="hero-band">
        <header id="site-header" class="site-header">
            <div class="app-container header-inner">
                <div class="header-top">
                    <a href="#panel-absensi" class="brand-wordmark">
                        <span>HadirOS</span>
                        <span class="brand-dot" aria-hidden="true"></span>
                    </a>

                    <div class="header-controls">
                        <div class="clock-pill" aria-label="Waktu saat ini">
                            <svg width="16" height="16" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                <circle cx="10" cy="10" r="8" stroke="currentColor" stroke-width="1.75"/>
                                <path d="M10 5.5V10.2L13 12" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                            <span id="live-clock-wib" class="mono-num">--:--:-- WIB</span>
                        </div>

                        <button type="button"
                                id="mobile-nav-toggle"
                                class="nav-toggle"
                                aria-expanded="false"
                                aria-controls="primary-navigation"
                                aria-label="Buka menu navigasi">
                            <svg class="nav-icon-burger" width="22" height="22" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                <path d="M4 6.5H20M4 12H20M4 17.5H20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                            </svg>
                            <svg class="nav-icon-close" width="22" height="22" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                <path d="M6 6L18 18M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                            </svg>
                        </button>
                    </div>
                </div>

                <nav id="primary-navigation" class="main-nav" aria-label="Navigasi bagian halaman">
                    <a class="nav-link" href="#panel-absensi">Catat Absensi</a>
                    <a class="nav-link" href="#panel-riwayat">Riwayat &amp; Rekap</a>
                    <a class="nav-link" href="#panel-karyawan">Daftar Karyawan</a>
                </nav>
            </div>
        </header>

        <section class="app-container hero-grid" aria-labelledby="page-heading">
            <div class="hero-left">
                <div class="hero-headline-wrap">
                    <h1 id="page-heading" class="hero-title">
                        Catat Kehadiran<br>
                        Karyawan Per Site<span class="hero-title-accent" aria-hidden="true"></span>
                    </h1>
                </div>

                <p class="hero-subtitle">
                    Tanggal aktif: <strong>{{ $payload['today_formatted'] }}</strong>. Pilih lokasi penempatan site dan nama karyawan untuk mencatat jam masuk serta jam pulang otomatis dalam zona WIB.
                </p>

                <div id="panel-absensi" class="action-card">
                    <div class="schedule-rule-bar">
                        <span>Jadwal Shift Resmi: <strong class="mono-num">{{ $payload['default_shift_label'] }}</strong></span>
                        <span>Masuk maks. 08:00 (Tepat Waktu) | Pulang min. 17:00 (Sesuai Jadwal)</span>
                    </div>

                    <span class="filter-group-label" id="site-pill-label">Saring Pilihan Berdasarkan Site</span>
                    <div class="site-pills" role="group" aria-labelledby="site-pill-label">
                        <button type="button" class="pill-btn js-site-pill is-active" data-site="all" aria-pressed="true">
                            Semua Site ({{ count($payload['employees']) }})
                        </button>
                        @foreach ($payload['sites'] as $site)
                            <button type="button" class="pill-btn js-site-pill" data-site="{{ $site['id'] }}" aria-pressed="false">
                                {{ $site['code'] }} ({{ $site['employees_count'] }})
                            </button>
                        @endforeach
                    </div>

                    <form id="attendance-form"
                          method="POST"
                          action="{{ route('attendance.check-in') }}"
                          data-checkin-url="{{ route('attendance.check-in') }}"
                          data-checkout-url="{{ route('attendance.check-out') }}">
                        @csrf

                        <div class="field-group">
                            <label for="employee_id" class="field-label">Pilih Karyawan</label>
                            <select id="employee_id" name="employee_id" class="field-control" required>
                                <option value="">-- Pilih karyawan ({{ count($payload['employees']) }} tersedia) --</option>
                                @foreach ($payload['employees'] as $emp)
                                    <option value="{{ $emp['id'] }}" @selected((string) old('employee_id') === (string) $emp['id'])>
                                        {{ $emp['employee_code'] }} - {{ $emp['full_name'] }} ({{ $emp['site_name'] }})
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="action-row">
                            <button id="btn-check-in" type="submit" class="btn btn-primary" disabled>
                                Absen Masuk
                            </button>
                            <button id="btn-check-out" type="submit" formaction="{{ route('attendance.check-out') }}" class="btn btn-accent" disabled>
                                Absen Pulang
                            </button>
                        </div>
                    </form>

                    @if (session('status_success'))
                        <div id="attendance-feedback" class="feedback-banner is-success" role="status" aria-live="polite">
                            <span id="attendance-feedback-icon" class="feedback-icon"></span>
                            <span id="attendance-feedback-text">{{ session('status_success') }}</span>
                        </div>
                    @elseif (session('status_error') || $errors->any())
                        <div id="attendance-feedback" class="feedback-banner is-error" role="alert" aria-live="assertive">
                            <span id="attendance-feedback-icon" class="feedback-icon"></span>
                            <span id="attendance-feedback-text">{{ session('status_error') ?? $errors->first() }}</span>
                        </div>
                    @else
                        <div id="attendance-feedback" class="feedback-banner" role="alert" aria-live="assertive" hidden>
                            <span id="attendance-feedback-icon" class="feedback-icon"></span>
                            <span id="attendance-feedback-text"></span>
                        </div>
                    @endif
                </div>

                <div class="hero-stats" aria-label="Ringkasan kehadiran hari ini">
                    <div class="hero-stat-item">
                        <span class="hero-stat-value mono-num">
                            <span id="stat-total-employees">{{ $payload['summary']['total_employees'] }}</span><span class="hero-stat-plus" aria-hidden="true">+</span>
                        </span>
                        <span class="hero-stat-label">Total Karyawan</span>
                    </div>
                    <div class="hero-stat-item">
                        <span class="hero-stat-value mono-num">
                            <span id="stat-checked-in">{{ $payload['summary']['checked_in_today'] }}</span><span class="hero-stat-plus" aria-hidden="true">+</span>
                        </span>
                        <span class="hero-stat-label">Sudah Masuk</span>
                    </div>
                    <div class="hero-stat-item">
                        <span class="hero-stat-value mono-num">
                            <span id="stat-checked-out">{{ $payload['summary']['checked_out_today'] }}</span>
                        </span>
                        <span class="hero-stat-label">Sudah Pulang</span>
                    </div>
                    <div class="hero-stat-item">
                        <span class="hero-stat-value mono-num">
                            <span id="stat-not-checked-in">{{ $payload['summary']['not_checked_in_today'] }}</span>
                        </span>
                        <span class="hero-stat-label">Belum Absen</span>
                    </div>
                </div>
            </div>

            <aside class="hero-right" aria-labelledby="heading-ringkasan">
                <div class="arch-card">
                    <div>
                        <p class="arch-card-kicker">Panel Status Langsung</p>
                        <h2 id="heading-ringkasan" class="arch-card-title">Status Karyawan &amp; Site</h2>
                    </div>

                    <div class="employee-preview" aria-live="polite">
                        <div class="preview-header">
                            <div>
                                <h3 id="preview-name" class="preview-name">Belum ada karyawan dipilih</h3>
                                <p id="preview-meta" class="preview-meta">Pilih nama karyawan dari form di sebelah kiri.</p>
                            </div>
                            <span id="preview-status-badge" class="status-badge status-belum_absen">Menunggu Pilihan</span>
                        </div>
                        <div class="preview-times">
                            <div>
                                <span class="time-label">Jam Masuk (Jadwal 08:00)</span>
                                <span id="preview-check-in" class="time-value mono-num">-</span>
                                <span id="preview-check-in-note"></span>
                            </div>
                            <div>
                                <span class="time-label">Jam Pulang (Jadwal 17:00)</span>
                                <span id="preview-check-out" class="time-value mono-num">-</span>
                                <span id="preview-check-out-note"></span>
                            </div>
                        </div>
                    </div>

                    <div class="site-breakdown-block">
                        <h3 class="site-breakdown-title">Kehadiran per Site ({{ $payload['today'] }})</h3>
                        <ul id="site-breakdown-list" class="site-list">
                            @foreach ($payload['sites'] as $site)
                                <li class="site-item">
                                    <div>
                                        <p class="site-item-name">{{ $site['name'] }}</p>
                                        <p class="site-item-address">{{ $site['address'] }}</p>
                                        <p class="site-item-shift mono-num">Shift: {{ $site['shift_label'] }}</p>
                                    </div>
                                    <span class="site-item-count mono-num">{{ $site['checked_in_today'] }}/{{ $site['employees_count'] }} Hadir</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            </aside>
        </section>
    </div>

    <main id="main-content">
        {{-- Section 2: Riwayat dan Rekap Absensi --}}
        <section id="panel-riwayat" class="content-section" aria-labelledby="heading-riwayat">
            <div class="app-container">
                <div class="section-header">
                    <p class="section-kicker">Rekap Operasional</p>
                    <h2 id="heading-riwayat" class="section-title">Riwayat &amp; Rekap Absensi.</h2>
                    <p id="history-count-note" class="section-desc">
                        Menampilkan {{ count($payload['attendances']) }} catatan absensi.
                    </p>
                </div>

                <div class="filter-panel">
                    <form id="history-filter-form"
                          class="filter-form"
                          method="GET"
                          action="{{ route('attendance.index') }}"
                          data-state-url="{{ route('attendance.state') }}">
                        <div class="field-group">
                            <label for="filter-date" class="field-label">Filter Tanggal</label>
                            <input id="filter-date"
                                   name="date"
                                   type="date"
                                   class="field-control"
                                   value="{{ $payload['filters']['date'] ?? '' }}">
                        </div>

                        <div class="field-group">
                            <label for="filter-site" class="field-label">Filter Site Penempatan</label>
                            <select id="filter-site" name="site_id" class="field-control">
                                <option value="">Semua Site Penempatan</option>
                                @foreach ($payload['sites'] as $site)
                                    <option value="{{ $site['id'] }}" @selected((string) ($payload['filters']['site_id'] ?? '') === (string) $site['id'])>
                                        {{ $site['name'] }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="filter-actions">
                            <button type="submit" class="btn btn-primary">Terapkan Filter</button>
                            <button id="btn-filter-today" type="button" class="btn btn-secondary">Hari Ini</button>
                            <button id="btn-filter-reset" type="button" class="btn btn-secondary">Reset</button>
                        </div>
                    </form>
                </div>

                {{-- State: Loading --}}
                <div id="history-loading" class="state-box" role="status" aria-live="polite" hidden>
                    <p class="state-title">Memuat riwayat absensi...</p>
                    <p class="state-desc">Sedang mengambil data terbaru berdasarkan filter tanggal dan site yang dipilih.</p>
                </div>

                {{-- State: Error --}}
                <div id="history-error" class="state-box is-error" role="alert" hidden>
                    <p class="state-title">Gagal memuat data riwayat</p>
                    <p id="history-error-message" class="state-desc">Terjadi gangguan saat menghubungi server.</p>
                    <button id="btn-retry-history" type="button" class="btn btn-secondary">Muat Ulang Data</button>
                </div>

                {{-- State: Empty --}}
                <div id="history-empty" class="state-box" @if (count($payload['attendances']) > 0) hidden @endif>
                    <p class="state-title">Belum ada catatan absensi yang cocok</p>
                    <p id="history-empty-desc" class="state-desc">
                        @if ($payload['filters']['date'] || $payload['filters']['site_id'])
                            Tidak ada catatan absensi yang cocok dengan kombinasi filter tanggal dan site saat ini.
                        @else
                            Belum ada catatan absensi yang tersimpan di sistem.
                        @endif
                    </p>
                    <button id="btn-empty-reset" type="button" class="btn btn-secondary">Tampilkan Semua Riwayat</button>
                </div>

                {{-- Mobile Stacked Cards (< 768px) --}}
                <div id="history-cards" class="history-cards" @if (count($payload['attendances']) === 0) hidden @endif>
                    @foreach ($payload['attendances'] as $row)
                        <article class="history-card">
                            <div class="history-card-top">
                                <div class="history-card-person">
                                    <div class="history-card-title-row">
                                        <span class="history-card-code mono-num">{{ $row['employee_code'] }}</span>
                                        <h3 class="history-card-name">{{ $row['employee_name'] }}</h3>
                                    </div>
                                    <p class="history-card-sub">{{ $row['site_name'] }}</p>
                                </div>
                                <span class="status-badge status-{{ $row['status_key'] }}">{{ $row['status_label'] }}</span>
                            </div>

                            <div class="history-card-datebar">
                                <span class="history-date-main mono-num">{{ $row['attendance_date_formatted'] }}</span>
                                <span class="history-date-shift mono-num">Shift {{ $row['shift_label'] }}</span>
                            </div>

                            <div class="history-card-times">
                                <div class="history-time-box">
                                    <span class="time-label">Jam Masuk</span>
                                    <span class="time-value mono-num">{{ $row['check_in_time'] ? $row['check_in_time'] . ' WIB' : '-' }}</span>
                                    <span class="schedule-tag schedule-{{ $row['check_in_status_key'] }}">{{ $row['check_in_status_label'] }}</span>
                                </div>
                                <div class="history-time-box">
                                    <span class="time-label">Jam Pulang</span>
                                    <span class="time-value mono-num">{{ $row['check_out_time'] ? $row['check_out_time'] . ' WIB' : 'Belum tercatat' }}</span>
                                    <span class="schedule-tag schedule-{{ $row['check_out_status_key'] }}">{{ $row['check_out_status_label'] }}</span>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>

                {{-- Desktop Table (>= 768px) --}}
                <div id="history-table-wrap" class="history-table-wrap" @if (count($payload['attendances']) === 0) style="display: none;" @endif>
                    <table class="history-table">
                        <thead>
                            <tr>
                                <th scope="col">Karyawan</th>
                                <th scope="col">Site &amp; Jadwal</th>
                                <th scope="col">Tanggal</th>
                                <th scope="col">Jam Masuk</th>
                                <th scope="col">Jam Pulang</th>
                                <th scope="col">Status</th>
                            </tr>
                        </thead>
                        <tbody id="history-table-body">
                            @foreach ($payload['attendances'] as $row)
                                <tr>
                                    <td>
                                        <div style="font-weight: 700; color: var(--color-navy);">{{ $row['employee_name'] }}</div>
                                        <div class="mono-num" style="font-size: 0.8rem; color: var(--color-text-secondary);">{{ $row['employee_code'] }}</div>
                                    </td>
                                    <td>
                                        <div>{{ $row['site_name'] }}</div>
                                        <div class="mono-num" style="font-size: 0.78rem; color: var(--color-text-secondary);">Shift {{ $row['shift_label'] }}</div>
                                    </td>
                                    <td class="mono-num">{{ $row['attendance_date_formatted'] }}</td>
                                    <td>
                                        <div class="mono-num">{{ $row['check_in_time'] ? $row['check_in_time'] . ' WIB' : '-' }}</div>
                                        <span class="schedule-tag schedule-{{ $row['check_in_status_key'] }}">{{ $row['check_in_status_label'] }}</span>
                                    </td>
                                    <td>
                                        <div class="mono-num">{{ $row['check_out_time'] ? $row['check_out_time'] . ' WIB' : 'Belum tercatat' }}</div>
                                        <span class="schedule-tag schedule-{{ $row['check_out_status_key'] }}">{{ $row['check_out_status_label'] }}</span>
                                    </td>
                                    <td>
                                        <span class="status-badge status-{{ $row['status_key'] }}">{{ $row['status_label'] }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        {{-- Section 3: Daftar Karyawan --}}
        <section id="panel-karyawan" class="content-section is-alt" aria-labelledby="heading-karyawan">
            <div class="app-container">
                <div class="section-header">
                    <p class="section-kicker">Data Penempatan Simulasi</p>
                    <h2 id="heading-karyawan" class="section-title">Daftar Karyawan per Site.</h2>
                    <p class="section-desc">Memuat {{ count($payload['employees']) }} karyawan fiktif yang ditempatkan di {{ count($payload['sites']) }} lokasi site untuk simulasi aplikasi absensi.</p>
                </div>

                <div id="employee-directory-grid" class="employee-grid">
                    @foreach ($payload['employees'] as $emp)
                        <article class="employee-card">
                            <div>
                                <div class="employee-card-head">
                                    <span class="employee-code mono-num">{{ $emp['employee_code'] }}</span>
                                    <span class="status-badge status-{{ $emp['today_status'] }}">{{ $emp['today_status_label'] }}</span>
                                </div>
                                <h3 class="employee-name">{{ $emp['full_name'] }}</h3>
                                <p class="employee-site">{{ $emp['site_name'] }}</p>
                                <p class="employee-site mono-num" style="font-size: 0.8rem;">Shift: {{ $emp['shift_label'] }}</p>
                            </div>
                            <div class="employee-card-foot">
                                <span class="employee-time-note mono-num">
                                    Masuk: {{ $emp['check_in_time'] ? $emp['check_in_time'] . ' WIB (' . $emp['check_in_status_label'] . ')' : '-' }}
                                </span>
                                <button type="button"
                                        class="btn btn-soft-indigo js-select-employee"
                                        data-employee-id="{{ $emp['id'] }}"
                                        data-site-id="{{ $emp['site_id'] }}">
                                    Pilih untuk Absen
                                </button>
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- Section 4: Cobalt Blue Bottom Banner --}}
        <section class="cta-section" aria-labelledby="heading-cta">
            <div class="app-container">
                <div class="cta-banner">
                    <h2 id="heading-cta" class="cta-title">Validasi Kehadiran Otomatis di Setiap Site</h2>
                    <p class="cta-desc">
                        Sistem mencegah absen masuk atau pulang ganda pada tanggal yang sama dan memastikan jam pulang hanya tercatat setelah absen masuk selesai.
                    </p>
                    <a href="#panel-absensi" class="btn btn-cta-outline">Kembali ke Form Absensi</a>
                </div>
            </div>
        </section>
    </main>

    <footer class="site-footer">
        <div class="app-container footer-inner">
            <div>
                <span class="footer-brand">
                    <span>HadirOS</span>
                    <span class="brand-dot" aria-hidden="true"></span>
                </span>
                <p class="footer-note">Aplikasi absensi karyawan outsourcing berbasis site. Data karyawan pada halaman ini adalah data fiktif untuk keperluan simulasi.</p>
                <p id="engine-status-note" class="footer-note mono-num" style="font-size: 0.8rem; margin-top: 0.3rem;">
                    Engine aktif: {{ ($payload['engine'] ?? 'laravel') === 'go' ? 'Laravel + Go REST API' : 'Laravel Standalone' }}
                </p>
            </div>
            <nav class="footer-links" aria-label="Navigasi bawah halaman">
                <a class="footer-link" href="#panel-absensi">Catat Absensi</a>
                <a class="footer-link" href="#panel-riwayat">Riwayat &amp; Rekap</a>
                <a class="footer-link" href="#panel-karyawan">Daftar Karyawan</a>
            </nav>
        </div>
    </footer>

    <script id="initial-attendance-payload" type="application/json">@json($payload)</script>
</body>
</html>
