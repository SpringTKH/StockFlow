[CmdletBinding()]
param(
    [switch]$Init,
    [switch]$Rebuild,
    [string]$EnvFile = 'docker/.env.demo'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$ProjectName = 'stockflow-demo'
$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$EnvPath = Join-Path $RepoRoot $EnvFile
$TemplatePath = Join-Path $RepoRoot 'docker/.env.demo.example'
$ComposeBase = Join-Path $RepoRoot 'docker-compose.yml'
$ComposeLocal = Join-Path $RepoRoot 'docker-compose.local.yml'

function New-RandomSecret {
    param([int]$Length = 28)
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%^*_-'
    $bytes = New-Object byte[] $Length
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $rng.GetBytes($bytes)
    } finally {
        $rng.Dispose()
    }
    $sb = New-Object System.Text.StringBuilder
    for ($i = 0; $i -lt $Length; $i++) {
        [void]$sb.Append($chars[$bytes[$i] % $chars.Length])
    }
    return $sb.ToString()
}

function Get-EnvValue {
    param([string]$Path, [string]$Key, [string]$Default = '')
    if (-not (Test-Path $Path)) { return $Default }
    $line = Get-Content -Path $Path | Where-Object { $_ -match "^\s*$([regex]::Escape($Key))=" } | Select-Object -Last 1
    if (-not $line) { return $Default }
    $val = ($line -split '=', 2)[1].Trim()
    if (($val.StartsWith('"') -and $val.EndsWith('"')) -or ($val.StartsWith("'") -and $val.EndsWith("'"))) {
        $val = $val.Substring(1, $val.Length - 2)
    }
    return $val
}

function Set-EnvValue {
    param([string]$Path, [string]$Key, [string]$Value)
    $lines = [System.Collections.Generic.List[string]](Get-Content -Path $Path)
    $updated = $false
    for ($i = 0; $i -lt $lines.Count; $i++) {
        if ($lines[$i] -match "^\s*$([regex]::Escape($Key))=") {
            $lines[$i] = "$Key=$Value"
            $updated = $true
            break
        }
    }
    if (-not $updated) {
        $lines.Add("$Key=$Value")
    }
    [System.IO.File]::WriteAllText($Path, ($lines -join "`n") + "`n", (New-Object System.Text.UTF8Encoding($false)))
}

function Invoke-DemoCompose {
    param([Parameter(ValueFromRemainingArguments = $true)][string[]]$ComposeArgs)
    & docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal @ComposeArgs
    if ($LASTEXITCODE -ne 0) {
        throw "docker compose failed (exit $LASTEXITCODE): $($ComposeArgs -join ' ')"
    }
}

function Assert-DemoBindConfiguration {
    param(
        [AllowEmptyString()][string]$BindAddress,
        [AllowEmptyString()][string]$PortRaw
    )

    if ($BindAddress -cne '127.0.0.1') {
        throw "Security preflight failed: WEB_BIND_ADDRESS ('$BindAddress') must be strictly '127.0.0.1' for the local StockFlow Demo."
    }

    $parsedPort = 0
    if ([string]::IsNullOrWhiteSpace($PortRaw) -or -not [int]::TryParse($PortRaw, [ref]$parsedPort) -or $parsedPort -lt 1 -or $parsedPort -gt 65535) {
        throw "Security preflight failed: WEB_PORT ('$PortRaw') must be a valid TCP port between 1 and 65535."
    }

    return $parsedPort
}

function Assert-DemoComposeConfigBindings {
    param(
        [Parameter(Mandatory = $true)][psobject]$ComposeConfig,
        [Parameter(Mandatory = $true)][string]$ExpectedBindAddress,
        [Parameter(Mandatory = $true)][int]$ExpectedWebPort
    )

    $null = Assert-DemoBindConfiguration -BindAddress $ExpectedBindAddress -PortRaw ([string]$ExpectedWebPort)

    if ($null -eq $ComposeConfig.PSObject.Properties['services'] -or $null -eq $ComposeConfig.services) {
        throw 'Security preflight failed: resolved Docker Compose config does not contain a services definition.'
    }

    $servicesObj = $ComposeConfig.services
    foreach ($requiredSvc in @('web', 'app', 'scheduler', 'db')) {
        if ($null -eq $servicesObj.PSObject.Properties[$requiredSvc] -or $null -eq $servicesObj.$requiredSvc) {
            throw "Security preflight failed: resolved Docker Compose config is missing required service '$requiredSvc'."
        }
    }

    foreach ($svcProp in $servicesObj.PSObject.Properties) {
        $svcName = $svcProp.Name
        $svcDef = $svcProp.Value
        if ($svcName -eq 'web') { continue }

        if ($null -ne $svcDef -and $null -ne $svcDef.PSObject.Properties['ports'] -and $null -ne $svcDef.ports -and @($svcDef.ports).Count -gt 0) {
            throw "Security preflight failed: internal service '$svcName' unexpectedly publishes host port(s) in resolved Compose config."
        }
    }

    $webDef = $servicesObj.web
    $webPorts = @()
    if ($null -ne $webDef.PSObject.Properties['ports'] -and $null -ne $webDef.ports) {
        $webPorts = @($webDef.ports)
    }

    if (@($webPorts).Count -ne 1) {
        throw "Security preflight failed: 'web' must publish exactly one host binding for 80/tcp in resolved Compose config (found $(@($webPorts).Count))."
    }

    $binding = $webPorts[0]
    $targetPort = if ($null -ne $binding.PSObject.Properties['target']) { [string]$binding.target } else { '' }
    $protocol = if ($null -ne $binding.PSObject.Properties['protocol'] -and -not [string]::IsNullOrWhiteSpace([string]$binding.protocol)) { ([string]$binding.protocol).ToLowerInvariant() } else { 'tcp' }
    $hostIp = if ($null -ne $binding.PSObject.Properties['host_ip']) { [string]$binding.host_ip } else { '' }
    $publishedPort = if ($null -ne $binding.PSObject.Properties['published']) { [string]$binding.published } else { '' }

    if ($targetPort -ne '80' -or $protocol -ne 'tcp') {
        throw "Security preflight failed: 'web' must publish only container port 80/tcp (found '${targetPort}/${protocol}')."
    }
    if ($hostIp -cne $ExpectedBindAddress) {
        throw "Security preflight failed: 'web' resolved host_ip ('$hostIp') does not match required loopback address '$ExpectedBindAddress'. Wildcard/LAN bindings are forbidden."
    }
    if ($publishedPort -cne [string]$ExpectedWebPort) {
        throw "Security preflight failed: 'web' resolved published port ('$publishedPort') does not match configured WEB_PORT ('$ExpectedWebPort')."
    }
}

function Assert-DemoComposePreflight {
    param(
        [Parameter(Mandatory = $true)][string]$ExpectedBindAddress,
        [Parameter(Mandatory = $true)][string]$ExpectedWebPortRaw
    )

    $validatedPort = Assert-DemoBindConfiguration -BindAddress $ExpectedBindAddress -PortRaw $ExpectedWebPortRaw
    $configJson = (& docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal config --format json) -join "`n"
    if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($configJson)) {
        throw "Security preflight failed: unable to resolve Docker Compose configuration (exit $LASTEXITCODE)."
    }

    $configObj = $configJson | ConvertFrom-Json
    Assert-DemoComposeConfigBindings -ComposeConfig $configObj -ExpectedBindAddress $ExpectedBindAddress -ExpectedWebPort $validatedPort
    return $validatedPort
}

function Assert-DemoLivePortBindings {
    param(
        [Parameter(Mandatory = $true)][hashtable]$ServicePortsMap,
        [Parameter(Mandatory = $true)][string]$ExpectedBindAddress,
        [Parameter(Mandatory = $true)][int]$ExpectedWebPort
    )

    $null = Assert-DemoBindConfiguration -BindAddress $ExpectedBindAddress -PortRaw ([string]$ExpectedWebPort)

    foreach ($svc in @('app', 'scheduler', 'db')) {
        if (-not $ServicePortsMap.ContainsKey($svc) -or $null -eq $ServicePortsMap[$svc]) {
            throw "Security check failed: missing live port inspection data for internal service '$svc'."
        }
        $portsObj = $ServicePortsMap[$svc]
        foreach ($prop in $portsObj.PSObject.Properties) {
            if ($null -ne $prop.Value -and @($prop.Value).Count -gt 0) {
                throw "Security check failed: internal service '$svc' unexpectedly exposes host port(s) on $($prop.Name)."
            }
        }
    }

    if (-not $ServicePortsMap.ContainsKey('web') -or $null -eq $ServicePortsMap['web']) {
        throw "Security check failed: missing live port inspection data for 'web'."
    }

    $webPortsObj = $ServicePortsMap['web']
    $published80 = @()
    foreach ($prop in $webPortsObj.PSObject.Properties) {
        $bindings = @()
        if ($null -ne $prop.Value) { $bindings = @($prop.Value) }
        if ($prop.Name -eq '80/tcp') {
            $published80 = @($bindings)
        } elseif (@($bindings).Count -gt 0) {
            throw "Security check failed: 'web' exposes unexpected container port $($prop.Name)."
        }
    }
    if (@($published80).Count -ne 1) {
        throw "Security check failed: 'web' must expose exactly one host binding for 80/tcp (found $(@($published80).Count))."
    }

    $hostIp = [string]$published80[0].HostIp
    $hostPort = [string]$published80[0].HostPort
    if ($hostIp -cne $ExpectedBindAddress) {
        throw "Security check failed: 'web' HostIp ('$hostIp') is not the expected loopback address '$ExpectedBindAddress'. Wildcard/LAN bindings are forbidden."
    }
    if ($hostPort -cne [string]$ExpectedWebPort) {
        throw "Security check failed: 'web' HostPort ('$hostPort') does not match configured WEB_PORT ('$ExpectedWebPort')."
    }
}

function Assert-DemoPortBindings {
    param(
        [Parameter(Mandatory = $true)][string]$ExpectedBindAddress,
        [Parameter(Mandatory = $true)][int]$ExpectedWebPort
    )

    $null = Assert-DemoBindConfiguration -BindAddress $ExpectedBindAddress -PortRaw ([string]$ExpectedWebPort)
    $servicePortsMap = @{}

    foreach ($svc in @('app', 'scheduler', 'db', 'web')) {
        $cid = (& docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal ps -q $svc).Trim()
        if ([string]::IsNullOrWhiteSpace($cid)) {
            throw "Security check failed: service '$svc' container ID not found."
        }
        $portsJson = (& docker inspect --format '{{json .NetworkSettings.Ports}}' $cid).Trim()
        if ($LASTEXITCODE -ne 0) {
            throw "Security check failed: unable to inspect ports for '$svc'."
        }
        $servicePortsMap[$svc] = ($portsJson | ConvertFrom-Json)
    }

    Assert-DemoLivePortBindings -ServicePortsMap $servicePortsMap -ExpectedBindAddress $ExpectedBindAddress -ExpectedWebPort $ExpectedWebPort
}

Write-Host "=== StockFlow Local Docker Demo Startup ($ProjectName) ===" -ForegroundColor Cyan

# 1. Verify Docker Engine is running
& docker info *> $null
if ($LASTEXITCODE -ne 0) {
    throw 'Docker Engine is not reachable. Start Docker Desktop (Engine Running) and try again.'
}

# 2. Validate mode (-Init vs daily start)
$existingContainers = @(& docker ps -a --filter "label=com.docker.compose.project=$ProjectName" --format '{{.Names}}' 2>$null | Where-Object { $_ -and $_.Trim() -ne '' })
$existingVolumes = @(& docker volume ls --filter "label=com.docker.compose.project=$ProjectName" --format '{{.Name}}' 2>$null | Where-Object { $_ -and $_.Trim() -ne '' })
$existingNetworks = @(& docker network ls --filter "label=com.docker.compose.project=$ProjectName" --format '{{.Name}}' 2>$null | Where-Object { $_ -and $_.Trim() -ne '' })

if ($Init) {
    if ($existingContainers.Count -gt 0 -or $existingVolumes.Count -gt 0 -or $existingNetworks.Count -gt 0) {
        throw "Compose project '$ProjectName' already has existing resources (containers=$($existingContainers.Count), volumes=$($existingVolumes.Count), networks=$($existingNetworks.Count)). Refusing to overwrite. Run '.\scripts\demo-up.ps1' for daily startup."
    }

    if (-not (Test-Path $EnvPath)) {
        if (-not (Test-Path $TemplatePath)) {
            throw "Missing demo environment template: $TemplatePath"
        }
        Copy-Item -Path $TemplatePath -Destination $EnvPath
        Write-Host "Created private demo env file: $EnvFile"
    } else {
        Write-Host "Using existing private demo env file: $EnvFile"
    }
    $dbPass = Get-EnvValue -Path $EnvPath -Key 'DB_PASSWORD' -Default ''
    if ([string]::IsNullOrWhiteSpace($dbPass) -or $dbPass -match 'REPLACE_WITH') {
        Set-EnvValue -Path $EnvPath -Key 'DB_PASSWORD' -Value (New-RandomSecret -Length 28)
        Write-Host 'Generated random local DB_PASSWORD into private demo env file (not printed).'
    }
    $rootPass = Get-EnvValue -Path $EnvPath -Key 'MYSQL_ROOT_PASSWORD' -Default ''
    if ([string]::IsNullOrWhiteSpace($rootPass) -or $rootPass -match 'REPLACE_WITH') {
        Set-EnvValue -Path $EnvPath -Key 'MYSQL_ROOT_PASSWORD' -Value (New-RandomSecret -Length 32)
        Write-Host 'Generated random local MYSQL_ROOT_PASSWORD into private demo env file (not printed).'
    }
} else {
    if (-not (Test-Path $EnvPath)) {
        throw "Demo environment file '$EnvFile' does not exist yet. Run '.\scripts\demo-up.ps1 -Init' once to initialize the demo environment."
    }
}

# 3. Preflight: validate WEB_BIND_ADDRESS, WEB_PORT, and resolved Compose port bindings BEFORE starting any container
$WebBindAddress = Get-EnvValue -Path $EnvPath -Key 'WEB_BIND_ADDRESS' -Default '127.0.0.1'
$WebPortRaw = Get-EnvValue -Path $EnvPath -Key 'WEB_PORT' -Default '8080'
Write-Host 'Running pre-start Docker Compose port-binding security preflight...'
$WebPort = Assert-DemoComposePreflight -ExpectedBindAddress $WebBindAddress -ExpectedWebPortRaw $WebPortRaw

# 4. Check configured loopback host port for conflicts (never overwrite an existing service)
$demoWebRunning = @(& docker ps --filter "label=com.docker.compose.project=$ProjectName" --filter 'label=com.docker.compose.service=web' --format '{{.Names}}' 2>$null | Where-Object { $_ -and $_.Trim() -ne '' })
if ($demoWebRunning.Count -eq 0) {
    $listeners = @(Get-NetTCPConnection -State Listen -LocalPort $WebPort -ErrorAction SilentlyContinue)
    if ($listeners.Count -gt 0) {
        $pids = ($listeners | Select-Object -ExpandProperty OwningProcess -Unique) -join ', '
        throw "Host port $WebPort is already in use by PID(s): $pids. Stop that service or choose a free WEB_PORT in $EnvFile (and matching APP_URL, SANCTUM_STATEFUL_DOMAINS, CORS_ALLOWED_ORIGINS)."
    }
}

# 5. Build images on -Init or -Rebuild
if ($Init -or $Rebuild) {
    Write-Host '[1/5] Building Docker images (web, app, scheduler)...'
    Invoke-DemoCompose build
}

# 6. Ensure APP_KEY is generated (never print key)
$currentKey = Get-EnvValue -Path $EnvPath -Key 'APP_KEY' -Default ''
if ([string]::IsNullOrWhiteSpace($currentKey) -or $currentKey -match 'REPLACE_WITH') {
    Write-Host '[2/5] Generating Laravel APP_KEY into private demo env file...'
    $generatedKey = (& docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal run --rm --no-deps app php artisan key:generate --show | Select-Object -Last 1).Trim()
    if ($LASTEXITCODE -ne 0 -or -not $generatedKey.StartsWith('base64:')) {
        throw 'Failed to generate a valid Laravel APP_KEY.'
    }
    Set-EnvValue -Path $EnvPath -Key 'APP_KEY' -Value $generatedKey
}

if ($Init) {
    Write-Host '[3/5] Booting isolated Demo MySQL 8.4 database and running migrations + seeders...'
    Invoke-DemoCompose up -d --wait db
    Invoke-DemoCompose run --rm app php artisan migrate --force
    Invoke-DemoCompose run --rm app php artisan db:seed --force

    Write-Host '[4/5] Starting all four Demo services (web, app, scheduler, db)...'
    Invoke-DemoCompose up -d --wait

    # Independent post-start verification before running provisioning
    try {
        Assert-DemoPortBindings -ExpectedBindAddress $WebBindAddress -ExpectedWebPort $WebPort
    } catch {
        Write-Warning "Post-start port binding verification failed. Stopping 'web' container to prevent unintended exposure (volumes and data are preserved)..."
        try {
            & docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal stop web | Out-Null
        } catch {
            Write-Warning "Unable to stop 'web' container automatically: $($_.Exception.Message)"
        }
        throw
    }

    Write-Host '[5/5] Provisioning Demo accounts and Demo business data...'
    & (Join-Path $PSScriptRoot 'demo-init.ps1') -EnvFile $EnvFile
    if ($LASTEXITCODE -ne 0) {
        throw "Demo provisioning failed (exit $LASTEXITCODE)."
    }
} else {
    Write-Host 'Starting existing StockFlow Demo stack (preserving existing volumes)...'
    Invoke-DemoCompose up -d --wait
}

# 7. Independent post-start Docker Inspect verification (with non-destructive stop of web on failure) and health checks
Write-Host 'Verifying container health, loopback binding, and endpoints...'
Invoke-DemoCompose ps

try {
    Assert-DemoPortBindings -ExpectedBindAddress $WebBindAddress -ExpectedWebPort $WebPort
} catch {
    Write-Warning "Post-start port binding verification failed. Stopping 'web' container to prevent unintended exposure (volumes and data are preserved)..."
    try {
        & docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal stop web | Out-Null
    } catch {
        Write-Warning "Unable to stop 'web' container automatically: $($_.Exception.Message)"
    }
    throw
}

$upResp = Invoke-WebRequest -Uri "http://localhost:$WebPort/up" -UseBasicParsing -TimeoutSec 10
$readyResp = Invoke-WebRequest -Uri "http://localhost:$WebPort/api/ready" -UseBasicParsing -TimeoutSec 10
if ($upResp.StatusCode -ne 200 -or $readyResp.StatusCode -ne 200) {
    throw "Health check failed: /up=$($upResp.StatusCode), /api/ready=$($readyResp.StatusCode)"
}

$credPath = Join-Path $env:USERPROFILE '.stockflow-demo\credentials.txt'
Write-Host ''
Write-Host "StockFlow Local Demo is ready at: http://localhost:$WebPort" -ForegroundColor Green
Write-Host "Health: /up -> $($upResp.StatusCode) | /api/ready -> $($readyResp.StatusCode) $($readyResp.Content)"
if (Test-Path $credPath) {
    Write-Host "Demo credentials stored privately at: $credPath (never committed or printed)"
}
Write-Host "To stop without deleting data: .\scripts\demo-down.ps1"
