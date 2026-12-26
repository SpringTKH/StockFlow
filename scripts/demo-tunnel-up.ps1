[CmdletBinding()]
param(
    [switch]$AcknowledgePublicExposure,
    [string]$EnvFile = 'docker/.env.demo'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$ProjectName = 'stockflow-demo'
$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$EnvPath = Join-Path $RepoRoot $EnvFile
$ComposeBase = Join-Path $RepoRoot 'docker-compose.yml'
$ComposeLocal = Join-Path $RepoRoot 'docker-compose.local.yml'

function Get-EnvValue {
    param([string]$Path, [string]$Key, [string]$Default = '')
    if (-not (Test-Path $Path)) { return $Default }
    $line = Get-Content -Path $Path | Where-Object { $_ -match "^\s*$([regex]::Escape($Key))=" } | Select-Object -Last 1
    if (-not $line) { return $Default }
    return (($line -split '=', 2)[1].Trim().Trim('"').Trim("'"))
}

function Assert-DemoTunnelBindConfig {
    param(
        [AllowEmptyString()][string]$BindAddress,
        [AllowEmptyString()][string]$PortRaw
    )

    if ($BindAddress -cne '127.0.0.1') {
        throw "Refusing to open tunnel: WEB_BIND_ADDRESS ('$BindAddress') must be strictly '127.0.0.1' (IPv6, wildcard, and LAN addresses are forbidden for this local Demo)."
    }

    $parsedPort = 0
    if ([string]::IsNullOrWhiteSpace($PortRaw) -or -not [int]::TryParse($PortRaw, [ref]$parsedPort) -or $parsedPort -lt 1 -or $parsedPort -gt 65535) {
        throw "Refusing to open tunnel: WEB_PORT ('$PortRaw') must be a valid TCP port between 1 and 65535."
    }

    return [pscustomobject]@{
        BindAddress = '127.0.0.1'
        WebPort     = $parsedPort
        TargetUrl   = "http://127.0.0.1:$parsedPort"
    }
}

function Assert-DemoTunnelLivePortBindings {
    param(
        [Parameter(Mandatory = $true)][hashtable]$ServicePortsMap,
        [Parameter(Mandatory = $true)][string]$ExpectedBindAddress,
        [Parameter(Mandatory = $true)][int]$ExpectedWebPort
    )

    $null = Assert-DemoTunnelBindConfig -BindAddress $ExpectedBindAddress -PortRaw ([string]$ExpectedWebPort)

    foreach ($svc in @('app', 'scheduler', 'db')) {
        if (-not $ServicePortsMap.ContainsKey($svc) -or $null -eq $ServicePortsMap[$svc]) {
            throw "Refusing to open tunnel: missing live port inspection data for internal service '$svc'."
        }
        $portsObj = $ServicePortsMap[$svc]
        foreach ($prop in $portsObj.PSObject.Properties) {
            if ($null -ne $prop.Value -and @($prop.Value).Count -gt 0) {
                throw "Refusing to open tunnel: internal service '$svc' unexpectedly publishes a host port on $($prop.Name)."
            }
        }
    }

    if (-not $ServicePortsMap.ContainsKey('web') -or $null -eq $ServicePortsMap['web']) {
        throw "Refusing to open tunnel: missing live port inspection data for 'web'."
    }

    $webPortsObj = $ServicePortsMap['web']
    $published80 = @()
    foreach ($prop in $webPortsObj.PSObject.Properties) {
        $bindings = @()
        if ($null -ne $prop.Value) { $bindings = @($prop.Value) }
        if ($prop.Name -eq '80/tcp') {
            $published80 = @($bindings)
        } elseif (@($bindings).Count -gt 0) {
            throw "Refusing to open tunnel: 'web' exposes unexpected container port $($prop.Name)."
        }
    }
    if (@($published80).Count -ne 1) {
        throw "Refusing to open tunnel: 'web' must expose exactly one host binding for 80/tcp (found $(@($published80).Count))."
    }

    $hostIp = [string]$published80[0].HostIp
    $hostPort = [string]$published80[0].HostPort
    if ($hostIp -cne $ExpectedBindAddress) {
        throw "Refusing to open tunnel: 'web' HostIp ('$hostIp') is not the expected loopback address '$ExpectedBindAddress'. Wildcard/LAN bindings are forbidden."
    }
    if ($hostPort -cne [string]$ExpectedWebPort) {
        throw "Refusing to open tunnel: 'web' HostPort ('$hostPort') does not match configured WEB_PORT ('$ExpectedWebPort')."
    }
}

Write-Host '=== StockFlow Optional External Demo Access (Cloudflare Quick Tunnel) ===' -ForegroundColor Cyan

# 1. Verify isolated stockflow-demo environment and strict 127.0.0.1 bind configuration
if (-not (Test-Path $EnvPath)) {
    throw "Missing demo env file '$EnvFile'. Initialize the isolated demo stack first with '.\scripts\demo-up.ps1 -Init'."
}

$WebBindAddressRaw = Get-EnvValue -Path $EnvPath -Key 'WEB_BIND_ADDRESS' -Default '127.0.0.1'
$WebPortRaw = Get-EnvValue -Path $EnvPath -Key 'WEB_PORT' -Default '8080'
$bindConfig = Assert-DemoTunnelBindConfig -BindAddress $WebBindAddressRaw -PortRaw $WebPortRaw
$WebBindAddress = $bindConfig.BindAddress
$WebPort = $bindConfig.WebPort
$TargetUrl = $bindConfig.TargetUrl

# 2. Inspect live Docker container port bindings before readiness or tunnel launch
$servicePortsMap = @{}
foreach ($svc in @('app', 'scheduler', 'db', 'web')) {
    $cid = (& docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal ps -q $svc 2>$null).Trim()
    if ([string]::IsNullOrWhiteSpace($cid)) {
        throw "Required demo service '$svc' in project '$ProjectName' is not running. Run '.\scripts\demo-up.ps1' first."
    }
    $portsJson = (& docker inspect --format '{{json .NetworkSettings.Ports}}' $cid).Trim()
    if ($LASTEXITCODE -ne 0) {
        throw "Refusing to open tunnel: unable to inspect ports for '$svc'."
    }
    $servicePortsMap[$svc] = ($portsJson | ConvertFrom-Json)
}

Assert-DemoTunnelLivePortBindings -ServicePortsMap $servicePortsMap -ExpectedBindAddress $WebBindAddress -ExpectedWebPort $WebPort

# 3. Verify readiness against the validated 127.0.0.1 target URL before tunnel launch
try {
    $readyResp = Invoke-WebRequest -Uri "$TargetUrl/api/ready" -UseBasicParsing -TimeoutSec 10
    if ($readyResp.StatusCode -ne 200) {
        throw "Demo readiness check failed (HTTP $($readyResp.StatusCode))."
    }
} catch {
    throw "Cannot reach $TargetUrl/api/ready. Start the local demo stack first with '.\scripts\demo-up.ps1'."
}

# 4. Verify cloudflared is installed (zero-cost, no account/domain required)
$cloudflared = Get-Command cloudflared -ErrorAction SilentlyContinue
if (-not $cloudflared) {
    Write-Host ''
    Write-Host 'cloudflared is not installed on this machine.' -ForegroundColor Yellow
    Write-Host 'Install the official free binary on Windows with:'
    Write-Host '  winget install --id Cloudflare.cloudflared'
    Write-Host 'Or download from: https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/do-more-with-tunnels/trycloudflare/'
    exit 1
}

# 5. Display mandatory security warning before exposing any public URL
Write-Host ''
Write-Host 'SECURITY WARNING — TEMPORARY PUBLIC EXPOSURE' -ForegroundColor Red
Write-Host "  Target: $TargetUrl (Nginx web service ONLY; MySQL, PHP-FPM, Scheduler stay internal)"
Write-Host '  1. Cloudflare Quick Tunnel generates a temporary public https://<random>.trycloudflare.com URL.'
Write-Host '  2. It has NO SLA and terminates immediately when this window closes, Docker stops, or your PC sleeps.'
Write-Host '  3. Confirm this stack uses ONLY isolated demo data (zero real customer/personal data).'
Write-Host '  4. NEVER share Admin demo credentials publicly; prefer Visitor/Viewer/Customer views for external links.'
Write-Host '  5. Do NOT set TRUSTED_PROXIES=* or disable Laravel authentication/RBAC.'
Write-Host '  6. Note: Because SANCTUM_STATEFUL_DOMAINS defaults to localhost:8080, public catalogue browsing works'
Write-Host '     immediately over Quick Tunnel, while stateful cookie login over a trycloudflare.com host requires'
Write-Host '     temporarily matching that exact temporary host in docker/.env.demo (see docs/DEMO_GUIDE.md).'
Write-Host ''

if (-not $AcknowledgePublicExposure) {
    $confirm = Read-Host 'Type YES to open a temporary public Cloudflare Quick Tunnel (anything else cancels)'
    if ($confirm -cne 'YES') {
        Write-Host 'Cancelled. No tunnel was started.' -ForegroundColor Yellow
        exit 0
    }
}

Write-Host "Starting temporary Quick Tunnel forwarding ONLY to $TargetUrl (press Ctrl+C to close)..." -ForegroundColor Green
& $cloudflared.Source tunnel --no-autoupdate --url $TargetUrl
