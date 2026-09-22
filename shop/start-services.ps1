$ErrorActionPreference = "SilentlyContinue"

$php = "C:\php\php.exe"
$backend = "C:\Users\BRQ\sales-system-backend"
$public = Join-Path $backend "public"
$serverPhp = Join-Path $backend "vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php"
$mariadb = Join-Path $env:LOCALAPPDATA "MariaDB"
$mysqld = Join-Path $mariadb "bin\mysqld.exe"
$myIni = Join-Path $mariadb "my.ini"
$chrome = Join-Path $env:ProgramFiles "Google\Chrome\Application\chrome.exe"
$chromeProfile = Join-Path $env:LOCALAPPDATA "SadadChrome"
$url = "http://127.0.0.1:8000/ui-sales-system/"
New-Item -ItemType Directory -Force -Path $chromeProfile | Out-Null
$qzCandidates = @(
    (Join-Path $env:LOCALAPPDATA "QZ Tray\qz-tray.exe"),
    (Join-Path $env:ProgramFiles "QZ Tray\qz-tray.exe"),
    (Join-Path ${env:ProgramFiles(x86)} "QZ Tray\qz-tray.exe")
)
$qz = $qzCandidates | Where-Object { Test-Path $_ } | Select-Object -First 1
$cert = Join-Path $backend "storage\app\private\qz\digital-certificate.txt"
$override = Join-Path $env:LOCALAPPDATA "QZ Tray\override.crt"
$cloudflaredDir = Join-Path $env:LOCALAPPDATA "cloudflared"
$cloudflared = Join-Path $cloudflaredDir "cloudflared.exe"
$tunnelConfig = Join-Path $cloudflaredDir "config.yml"

function Test-Port([int]$Port) {
    try {
        $client = New-Object System.Net.Sockets.TcpClient
        $client.Connect("127.0.0.1", $Port)
        $client.Close()
        return $true
    } catch {
        return $false
    }
}

function Wait-Port([int]$Port, [int]$Seconds = 40) {
    for ($i = 0; $i -lt $Seconds; $i++) {
        if (Test-Port $Port) { return $true }
        Start-Sleep -Seconds 1
    }
    return $false
}

function Start-HiddenProcess([string]$File, [string]$Arguments, [string]$WorkDir) {
    $info = New-Object System.Diagnostics.ProcessStartInfo
    $info.FileName = $File
    $info.Arguments = $Arguments
    $info.WorkingDirectory = $WorkDir
    $info.UseShellExecute = $false
    $info.CreateNoWindow = $true
    $info.WindowStyle = [System.Diagnostics.ProcessWindowStyle]::Hidden
    [System.Diagnostics.Process]::Start($info) | Out-Null
}

if (-not (Test-Path $php)) { exit 1 }
if (-not (Test-Path $mysqld)) { exit 1 }

if (-not (Get-Process -Name mysqld -ErrorAction SilentlyContinue)) {
    Start-HiddenProcess $mysqld "--defaults-file=`"$myIni`"" $mariadb
}
Wait-Port 3306 | Out-Null

Get-CimInstance Win32_Process -Filter "Name='php.exe'" | ForEach-Object {
    $cmd = [string]$_.CommandLine
    if ($cmd -match "artisan serve|-S 127\.0\.0\.1:8000|schedule:work") {
        Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue
    }
}
Start-Sleep -Milliseconds 400

Start-HiddenProcess $php "-S 127.0.0.1:8000 `"$serverPhp`"" $public
Start-HiddenProcess $php "artisan schedule:work" $backend

if ($qz) {
    if (Test-Path $cert) {
        Copy-Item $cert $override -Force
    }
    if (-not (Get-Process -Name "qz-tray" -ErrorAction SilentlyContinue)) {
        Start-Process -FilePath $qz -WindowStyle Hidden
    }
}

Wait-Port 8000 | Out-Null

if ((Test-Path $cloudflared) -and (Test-Path $tunnelConfig) -and -not (Get-Process -Name cloudflared -ErrorAction SilentlyContinue)) {
    $online = $false
    try {
        $null = Invoke-WebRequest -Uri "https://1.1.1.1" -UseBasicParsing -TimeoutSec 3
        $online = $true
    } catch {
        $online = $false
    }
    if ($online) {
        Start-HiddenProcess $cloudflared "--no-autoupdate --config `"$tunnelConfig`" tunnel run" $cloudflaredDir
    }
}

if (Test-Path $chrome) {
    Start-Process -FilePath $chrome -ArgumentList @(
        "--kiosk",
        "--app=$url",
        "--user-data-dir=$chromeProfile",
        "--profile-directory=Default",
        "--disable-infobars",
        "--noerrdialogs",
        "--disable-session-crashed-bubble"
    )
} else {
    Start-Process $url
}
