<#
.SYNOPSIS
    Start the local development server.
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\serve.ps1
    powershell -ExecutionPolicy Bypass -File scripts\serve.ps1 -Port 8081
#>
[CmdletBinding()]
param(
    [int] $Port = 8080,
    [string] $BindAddress = '127.0.0.1'
)

. "$PSScriptRoot\_common.ps1"

$php = Resolve-Tool -Name 'php' -EnvVar 'PHP_BIN'
if (-not $php) {
    Write-Err "PHP not found. Run scripts\doctor.ps1 for setup hints."
    exit 1
}

$envFile = Join-Path $script:RepoRoot '.env'
if (-not (Test-Path -LiteralPath $envFile)) {
    Copy-Item (Join-Path $script:RepoRoot '.env.example') $envFile
    Write-Warn2 ".env did not exist - created from .env.example. Edit it, then re-run."
}

$publicDir = Join-Path $script:RepoRoot 'public'
$router = Join-Path $publicDir 'index.php'

Write-Host ""
Write-Host "Axumatic RebarCut - local server" -ForegroundColor White
Write-Host ("  PHP       " + (Get-ToolVersion -Path $php -Arguments @('-v')))
Write-Host ("  Document  " + $publicDir)
Write-Host ("  URL       http://" + $BindAddress + ":" + $Port)
Write-Host "  Endpoints /  and  /api/health"
Write-Host "  Press Ctrl+C to stop."
Write-Host ""

Push-Location $script:RepoRoot
try {
    # The router script makes /api/* work with PHP's built-in server, and
    # returns false for real files so assets are served directly.
    & $php -S "${BindAddress}:${Port}" -t $publicDir $router
} finally {
    Pop-Location
}
