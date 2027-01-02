<#
.SYNOPSIS
    Check that this PC has everything Axumatic RebarCut needs.
.DESCRIPTION
    Read-only. Prints one line per tool with OK/MISSING and the exact winget
    command to fix it. Exit code 1 if anything required is missing.
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\doctor.ps1
#>
[CmdletBinding()]
param()

. "$PSScriptRoot\_common.ps1"

$required = @(
    @{ Name = 'php';      Args = @('-v');            Min = '8.2'; Env = 'PHP_BIN';      Winget = 'winget install --id PHP.PHP.8.3 -e' },
    @{ Name = 'python';   Args = @('--version');     Min = '3.11'; Env = 'PYTHON_BIN';  Winget = 'winget install --id Python.Python.3.12 -e' },
    @{ Name = 'composer'; Args = @('-V');            Min = '2.7'; Env = 'COMPOSER_BIN'; Winget = 'winget install --id OpenComposer.Composer -e' },
    @{ Name = 'node';     Args = @('-v');            Min = '20.0'; Env = 'NODE_BIN';    Winget = 'winget install --id OpenJS.NodeJS.LTS -e' },
    @{ Name = 'npm';      Args = @('-v');            Min = $null; Env = 'NPM_BIN';      Winget = 'winget install --id OpenJS.NodeJS.LTS -e' }
)

$optional = @(
    @{ Name = 'mysql';    Args = @('--version');     Min = $null; Env = 'MYSQL_BIN';    Winget = 'winget install --id MariaDB.Server -e' },
    @{ Name = 'git';      Args = @('--version');     Min = $null; Env = $null;          Winget = 'winget install --id Git.Git -e' }
)

Write-Host ""
Write-Host "Axumatic RebarCut - environment check" -ForegroundColor White
Write-Host ("Repo: " + $script:RepoRoot)
Write-Host ""

$missing = @()
$notes = @()

function Test-Tool {
    param($Spec, [bool] $IsRequired)
    $path = Resolve-Tool -Name $Spec.Name -EnvVar $Spec.Env
    if (-not $path) {
        $label = if ($IsRequired) { 'MISSING' } else { 'optional' }
        $color = if ($IsRequired) { 'Red' } else { 'DarkGray' }
        Write-Host ("{0,-10} {1,-8} {2}" -f $Spec.Name, $label, $Spec.Winget) -ForegroundColor $color
        return $false
    }
    $version = Get-ToolVersion -Path $path -Arguments $Spec.Args
    $ok = $true
    if ($Spec.Min) { $ok = Test-VersionAtLeast -Version $version -Minimum $Spec.Min }
    $label = if ($ok) { 'OK' } else { 'OLD' }
    $color = if ($ok) { 'Green' } else { 'Red' }
    $shown = if ($version) { $version } else { 'unknown' }
    $min = if ($Spec.Min) { " (need >= $($Spec.Min))" } else { '' }
    Write-Host ("{0,-10} {1,-8} {2}{3}" -f $Spec.Name, $label, $shown, $min) -ForegroundColor $color
    Write-Host ("{0,-10} {1}" -f '', $path) -ForegroundColor DarkGray
    return $ok
}

Write-Host "Required:" -ForegroundColor White
foreach ($spec in $required) {
    if (-not (Test-Tool -Spec $spec -IsRequired $true)) { $missing += $spec }
}
Write-Host ""
Write-Host "Optional:" -ForegroundColor White
foreach ($spec in $optional) {
    [void](Test-Tool -Spec $spec -IsRequired $false)
}

# PHP extensions matter as much as the version: PhpSpreadsheet needs zip/dom,
# Excel export needs mbstring/gd, and the app needs pdo_mysql.
Write-Host ""
$php = Resolve-Tool -Name 'php' -EnvVar 'PHP_BIN'
if ($php) {
    Write-Host "PHP extensions:" -ForegroundColor White
    $needed = @('mbstring', 'zip', 'dom', 'xml', 'xmlreader', 'xmlwriter', 'gd', 'fileinfo', 'pdo_mysql', 'ctype', 'openssl', 'zlib', 'curl')
    $loaded = (& $php -m 2>&1 | Out-String)
    foreach ($ext in $needed) {
        if ($loaded -match ("(?im)^" + [regex]::Escape($ext) + "\s*$")) {
            Write-Host ("  {0,-12} OK" -f $ext) -ForegroundColor Green
        } else {
            Write-Host ("  {0,-12} MISSING  - enable extension={0} in php.ini" -f $ext) -ForegroundColor Red
            $missing += @{ Name = "ext:$ext" }
        }
    }
    $ini = (& $php --ini 2>&1 | Out-String)
    if ($ini -match '(?im)Loaded Configuration File:\s*(.+)') {
        Write-Host ("  php.ini      " + $Matches[1].Trim()) -ForegroundColor DarkGray
    }
}

# proc_open is what starts the Python optimiser. It is normally available in a
# local PHP build; if a hardened php.ini blocks it, say so now, not later.
if ($php) {
    $disabled = (& $php -r "echo ini_get('disable_functions');" 2>&1 | Out-String).Trim()
    if ($disabled -match 'proc_open') {
        Write-Host ""
        Write-Host "  proc_open is disabled in this php.ini - the optimiser cannot run." -ForegroundColor Red
        Write-Host "  Remove proc_open from disable_functions and restart your terminal." -ForegroundColor Yellow
        $missing += @{ Name = 'proc_open' }
    }
}

Write-Host ""
if ($missing.Count -gt 0) {
    Write-Err ("{0} problem(s) found. Fix the lines marked MISSING/OLD above, then open a new terminal." -f $missing.Count)
    exit 1
}
Write-Ok "All required tools found."
exit 0
