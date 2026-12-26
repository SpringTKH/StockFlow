[CmdletBinding()]
param(
    [string]$EnvFile = 'docker/.env.demo'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$ProjectName = 'stockflow-demo'
$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$EnvPath = Join-Path $RepoRoot $EnvFile
$ComposeBase = Join-Path $RepoRoot 'docker-compose.yml'
$ComposeLocal = Join-Path $RepoRoot 'docker-compose.local.yml'

Write-Host "=== Stopping StockFlow Local Docker Demo ($ProjectName) ===" -ForegroundColor Cyan

& docker info *> $null
if ($LASTEXITCODE -ne 0) {
    throw 'Docker Engine is not reachable. Start Docker Desktop first.'
}

if (-not (Test-Path $EnvPath)) {
    throw "Demo env file '$EnvFile' not found. Refusing to guess project configuration."
}

# Stop ONLY the stockflow-demo project and NEVER pass -v so database and private storage volumes persist.
& docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal down
if ($LASTEXITCODE -ne 0) {
    throw "Failed to stop '$ProjectName' (exit $LASTEXITCODE)."
}

Write-Host "Stopped '$ProjectName' containers and network. Persistent volumes were preserved:" -ForegroundColor Green
& docker volume ls --filter "label=com.docker.compose.project=$ProjectName" --format 'table {{.Driver}}\t{{.Name}}'
