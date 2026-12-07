param(
    [int]$Port = 8000,
    [int]$GoPort = 8081
)

$ErrorActionPreference = "Stop"
$rootDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$goDir = Join-Path $rootDir "go-service"
$goExe = Join-Path $goDir "hadiros-go.exe"
$envFile = Join-Path $rootDir ".env"

$goCmd = Get-Command go -ErrorAction SilentlyContinue
$goBin = if ($goCmd) { $goCmd.Source } elseif (Test-Path "C:\Program Files (x86)\Go\bin\go.exe") { "C:\Program Files (x86)\Go\bin\go.exe" } elseif (Test-Path "C:\Program Files\Go\bin\go.exe") { "C:\Program Files\Go\bin\go.exe" } else { $null }

$needBuild = -not (Test-Path $goExe)
if (-not $needBuild) {
    $exeTime = (Get-Item $goExe).LastWriteTime
    $srcTime = (Get-Item (Join-Path $goDir "main.go")).LastWriteTime
    if ($srcTime -gt $exeTime) { $needBuild = $true }
}

if ($needBuild -and $goBin) {
    Write-Host "[1/2] Mengompilasi layanan Go (hadiros-go.exe)..." -ForegroundColor Cyan
    Push-Location $goDir
    $env:GOARCH = "amd64"
    $env:CGO_ENABLED = "0"
    & $goBin build -o $goExe .
    Pop-Location
}

$goProc = $null
if (Test-Path $goExe) {
    Write-Host "[1/2] Menjalankan Go Attendance API pada http://127.0.0.1:$GoPort (membaca konfigurasi .env)..." -ForegroundColor Cyan
    $goProc = Start-Process -FilePath $goExe -ArgumentList @("-addr", "127.0.0.1:$GoPort", "-env", $envFile) -WorkingDirectory $goDir -PassThru -NoNewWindow
    Start-Sleep -Milliseconds 700
} else {
    Write-Warning "Binary Go tidak ditemukan; Laravel akan berjalan dalam mode standalone fallback."
}

try {
    $env:GO_ATTENDANCE_ENABLED = "true"
    $env:GO_ATTENDANCE_URL = "http://127.0.0.1:$GoPort"
    Write-Host "[2/2] Menjalankan Laravel Web App pada http://127.0.0.1:$Port (terhubung ke Go API)..." -ForegroundColor Green
    php -d extension=pdo_sqlite -d extension=sqlite3 -S "127.0.0.1:$Port" -t public
} finally {
    if ($goProc -and -not $goProc.HasExited) {
        Write-Host "Menghentikan Go Attendance API (PID $($goProc.Id))..." -ForegroundColor Yellow
        Stop-Process -Id $goProc.Id -Force -ErrorAction SilentlyContinue
    }
}
