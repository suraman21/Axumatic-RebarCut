# Shared helpers for the Axumatic RebarCut PowerShell scripts.
# Dot-source from another script:  . "$PSScriptRoot\_common.ps1"

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$script:RepoRoot = Split-Path -Parent $PSScriptRoot

function Write-Step {
    param([Parameter(Mandatory)][string] $Message)
    Write-Host ("==> " + $Message) -ForegroundColor Cyan
}

function Write-Ok {
    param([Parameter(Mandatory)][string] $Message)
    Write-Host ("[ok]   " + $Message) -ForegroundColor Green
}

function Write-Warn2 {
    param([Parameter(Mandatory)][string] $Message)
    Write-Host ("[warn] " + $Message) -ForegroundColor Yellow
}

function Write-Err {
    param([Parameter(Mandatory)][string] $Message)
    Write-Host ("[fail] " + $Message) -ForegroundColor Red
}

<#
.SYNOPSIS
    Find an executable: an explicit env var path first, then PATH.
.DESCRIPTION
    Returns $null when not found, so callers can decide whether a missing tool
    is fatal (PHP) or merely skips an optional step (Composer, Node).
#>
function Resolve-Tool {
    param(
        [Parameter(Mandatory)][string] $Name,
        [string] $EnvVar
    )
    if ($EnvVar) {
        $explicit = [Environment]::GetEnvironmentVariable($EnvVar)
        if ($explicit -and (Test-Path -LiteralPath $explicit)) {
            return (Resolve-Path -LiteralPath $explicit).Path
        }
    }
    $cmd = Get-Command $Name -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    return $null
}

function Get-ToolVersion {
    param(
        [Parameter(Mandatory)][string] $Path,
        [Parameter(Mandatory)][string[]] $Arguments,
        [string] $Pattern = '(\d+\.\d+(?:\.\d+)?)'
    )
    $previousPreference = $ErrorActionPreference
    try {
        # Some Windows launchers (notably Composer's .bat shim) print version
        # details to stderr. Keep those lines available for parsing instead of
        # letting Stop turn an otherwise successful version check into failure.
        $ErrorActionPreference = 'Continue'
        $output = & $Path @Arguments 2>&1 | Out-String
        if ($output -match $Pattern) { return $Matches[1] }
    } catch { }
    finally { $ErrorActionPreference = $previousPreference }
    return $null
}

function Test-VersionAtLeast {
    param(
        [string] $Version,
        [Parameter(Mandatory)][string] $Minimum
    )
    if (-not $Version) { return $false }
    try {
        return ([version]($Version -replace '[^0-9.].*$', '')) -ge ([version]$Minimum)
    } catch { return $false }
}

function Get-VenvPython {
    $windows = Join-Path $script:RepoRoot '.venv\Scripts\python.exe'
    $posix = Join-Path $script:RepoRoot '.venv/bin/python'
    if (Test-Path -LiteralPath $windows) { return $windows }
    if (Test-Path -LiteralPath $posix) { return $posix }
    return $null
}

function Confirm-LastExitCode {
    param([Parameter(Mandatory)][string] $What)
    if ($LASTEXITCODE -ne 0) {
        throw "$What failed with exit code $LASTEXITCODE."
    }
}
