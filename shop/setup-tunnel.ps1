$ErrorActionPreference = "Stop"

$hostname = "alaa-haddad-system-2.fyi"
$tunnelName = "sadad"
$origin = "http://127.0.0.1:8000"
$cloudflaredDir = Join-Path $env:LOCALAPPDATA "cloudflared"
$exe = Join-Path $cloudflaredDir "cloudflared.exe"
$homeCf = Join-Path $env:USERPROFILE ".cloudflared"
$cert = Join-Path $homeCf "cert.pem"
$configPath = Join-Path $cloudflaredDir "config.yml"

New-Item -ItemType Directory -Force -Path $cloudflaredDir | Out-Null
New-Item -ItemType Directory -Force -Path $homeCf | Out-Null

if (-not (Test-Path $exe)) {
    throw "cloudflared.exe was not found in $cloudflaredDir"
}

$env:PATH = "$cloudflaredDir;" + $env:PATH
& $exe --version

if (-not (Test-Path $cert)) {
    Write-Host "LOGIN_REQUIRED"
    Write-Host "A Cloudflare page will open. Select the zone $hostname and click Allow."
    & $exe tunnel login
    if (-not (Test-Path $cert)) {
        throw "Cloudflare login did not finish. cert.pem is missing."
    }
}

$uuidRe = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'
$tunnelId = $null
$listText = & $exe tunnel list 2>&1 | Out-String
$lines = $listText -split "`r?`n"
foreach ($line in $lines) {
    if ($line -like "*$tunnelName*" -and $line -match $uuidRe) {
        $tunnelId = $Matches[0]
        break
    }
}

if (-not $tunnelId) {
    & $exe tunnel create $tunnelName
    $created = & $exe tunnel list 2>&1 | Out-String
    if ($created -match $uuidRe) {
        $tunnelId = $Matches[0]
    }
}

if (-not $tunnelId) {
    throw "Could not create or find tunnel $tunnelName"
}

$cred = Join-Path $homeCf "$tunnelId.json"
if (-not (Test-Path $cred)) {
    throw "Tunnel credentials file is missing: $cred"
}

foreach ($name in @($hostname, "www.$hostname")) {
    & $exe tunnel route dns --overwrite-dns $tunnelName $name
}

@(
    "tunnel: $tunnelId",
    "credentials-file: $cred",
    "logfile: $cloudflaredDir\cloudflared.log",
    "ingress:",
    "  - hostname: $hostname",
    "    service: $origin",
    "  - hostname: www.$hostname",
    "    service: $origin",
    "  - service: http_status:404"
) | Set-Content -Path $configPath -Encoding ascii

Write-Host "TUNNEL_ID=$tunnelId"
Write-Host "CONFIG=$configPath"
Write-Host "URL=https://$hostname/ui-sales-system/"
