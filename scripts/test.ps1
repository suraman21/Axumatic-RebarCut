<#
.SYNOPSIS
    Run every test suite and print a summary table.
.DESCRIPTION
    PHP unit tests, front-controller smoke and device credential regressions,
    Python solver and health probe tests, the engine probe itself, migration
    status, the randomised
    validation against exact MIPs, and the documentation checker.
    Exit code 1 if any suite fails.
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\test.ps1
    powershell -ExecutionPolicy Bypass -File scripts\test.ps1 -Quick
    powershell -ExecutionPolicy Bypass -File scripts\test.ps1 -SkipDatabase
#>
[CmdletBinding()]
param(
    [switch] $Quick,        # fewer validation trials
    [switch] $SkipDatabase, # no database yet: skip the migration status check
    [switch] $SkipFrontend  # skip the TypeScript + bundle check
)

. "$PSScriptRoot\_common.ps1"

$php = Resolve-Tool -Name 'php' -EnvVar 'PHP_BIN'
$venvPython = Get-VenvPython
if (-not $venvPython) { $venvPython = Resolve-Tool -Name 'python' -EnvVar 'PYTHON_BIN' }

$results = @()

function Invoke-Suite {
    param(
        [string] $Name,
        [string] $Exe,
        [string[]] $Arguments,
        [string] $Expect
    )
    if (-not $Exe) {
        $script:results += [pscustomobject]@{ Suite = $Name; Status = 'SKIP'; Detail = 'tool not found' }
        return
    }
    $previousPreference = $ErrorActionPreference
    try {
        # Native tools may write expected diagnostics to stderr while exiting
        # successfully. Capture that output and use the exit code as the result.
        $ErrorActionPreference = 'Continue'
        $output = & $Exe @Arguments 2>&1 | Out-String
        $code = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previousPreference
    }
    if ($code -eq 0) {
        $script:results += [pscustomobject]@{ Suite = $Name; Status = 'PASS'; Detail = $Expect }
        Write-Host $output
    } else {
        $script:results += [pscustomobject]@{ Suite = $Name; Status = 'FAIL'; Detail = "exit $code" }
        Write-Host $output -ForegroundColor Red
    }
}

Push-Location $script:RepoRoot
try {
    Write-Host ""
    Write-Host "==> PHP unit tests" -ForegroundColor Cyan
    Invoke-Suite -Name 'php unit (tests/php/run.php)' -Exe $php -Arguments @('tests\php\run.php') -Expect 'see output above'

    Write-Host "==> PHP front-controller smoke test" -ForegroundColor Cyan
    Invoke-Suite -Name 'php smoke (tests/php/smoke.php)' -Exe $php -Arguments @('tests\php\smoke.php') -Expect 'PASS'

    Write-Host "==> Device credential front-controller regression" -ForegroundColor Cyan
    Invoke-Suite -Name 'device credentials (tests/e2e/device_credentials.php)' -Exe $php -Arguments @('tests\e2e\device_credentials.php') -Expect 'PASS (8 checks)'

    Write-Host "==> Front end (TypeScript + bundle)" -ForegroundColor Cyan
    $npm = Resolve-Tool -Name 'npm' -EnvVar 'NPM_BIN'
    if ($SkipFrontend) {
        $script:results += [pscustomobject]@{ Suite = 'front end (npm run build)'; Status = 'SKIP'; Detail = '-SkipFrontend' }
    } elseif (-not $npm) {
        $script:results += [pscustomobject]@{ Suite = 'front end (npm run build)'; Status = 'SKIP'; Detail = 'npm not installed' }
    } else {
        Invoke-Suite -Name 'front end (npm run build)' -Exe $npm -Arguments @('run', 'build') -Expect 'public/assets built'

        Write-Host "==> Front-end consistency (classes, tokens)" -ForegroundColor Cyan
        Invoke-Suite -Name 'check_frontend.py' -Exe $venvPython -Arguments @('tools\check_frontend.py') -Expect '0 problem(s)'
    }

    Write-Host "==> Python solver tests" -ForegroundColor Cyan
    Invoke-Suite -Name 'python unittest (solver + probe)' -Exe $venvPython -Arguments @('-m', 'unittest', 'discover', '-s', 'tests') -Expect '13 tests'

    Write-Host "==> Import pipeline end to end (reader -> job -> engine -> verified plan)" -ForegroundColor Cyan
    Invoke-Suite -Name 'pipeline (tools/pipeline.php)' -Exe $php -Arguments @('tools\pipeline.php', '--file', 'tests\fixtures\bbs\footing-schedule.xlsx') -Expect '23 bars of 12 000 mm'

    Write-Host "==> Engine probe (what /api/health runs)" -ForegroundColor Cyan
    Invoke-Suite -Name 'engine probe (optimizer/health_probe.py)' -Exe $venvPython -Arguments @('optimizer\health_probe.py') -Expect '"ok":true'

    Write-Host "==> Migrations (applied vs pending)" -ForegroundColor Cyan
    if ($SkipDatabase) {
        $script:results += [pscustomobject]@{ Suite = 'migrations (tools/migrate.php --status)'; Status = 'SKIP'; Detail = '-SkipDatabase' }
    } else {
        Invoke-Suite -Name 'migrations (tools/migrate.php --status)' -Exe $php -Arguments @('tools\migrate.php', '--status') -Expect '0 pending'
    }

    Write-Host "==> Validation against exact MIPs" -ForegroundColor Cyan
    $trials = if ($Quick) { '40' } else { '120' }
    Invoke-Suite -Name 'validate.py' -Exe $venvPython -Arguments @('tools\validate.py', '--trials', $trials, '--seed', '13') -Expect "$trials trials, 0 failures"

    Write-Host "==> Documentation checks" -ForegroundColor Cyan
    Invoke-Suite -Name 'check_docs.py' -Exe $venvPython -Arguments @('tools\check_docs.py') -Expect '0 problems'
} finally {
    Pop-Location
}

Write-Host ""
$results | Format-Table -AutoSize | Out-String | Write-Host

$failed = @($results | Where-Object { $_.Status -eq 'FAIL' })
if ($failed.Count -gt 0) {
    Write-Err ("{0} suite(s) failed. Paste the red output above when reporting." -f $failed.Count)
    exit 1
}
Write-Ok "All suites passed."
exit 0
