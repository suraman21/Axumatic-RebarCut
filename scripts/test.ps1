<#
.SYNOPSIS
    Run every test suite and print a summary table.
.DESCRIPTION
    PHP unit tests, Python solver tests, the randomised validation against exact
    MIPs, and the documentation checker. Exit code 1 if any suite fails.
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\test.ps1
    powershell -ExecutionPolicy Bypass -File scripts\test.ps1 -Quick
#>
[CmdletBinding()]
param(
    [switch] $Quick   # fewer validation trials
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
    $output = & $Exe @Arguments 2>&1 | Out-String
    $code = $LASTEXITCODE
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

    Write-Host "==> Python solver tests" -ForegroundColor Cyan
    Invoke-Suite -Name 'python unittest' -Exe $venvPython -Arguments @('-m', 'unittest', 'discover', '-s', 'tests') -Expect 'OK'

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
