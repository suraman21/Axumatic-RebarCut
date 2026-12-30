<#
.SYNOPSIS
    Install everything the app needs on this PC. Safe to re-run.
.DESCRIPTION
    Creates the Python venv, installs Composer/NPM dependencies when those tools
    exist, creates the database, and writes the interpreter path into .env.
    Each step reports ok / skipped with a reason; nothing is silently ignored.
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\setup.ps1
    powershell -ExecutionPolicy Bypass -File scripts\setup.ps1 -SkipDatabase -SkipNode
#>
[CmdletBinding()]
param(
    [switch] $SkipDatabase,
    [switch] $SkipNode,
    [switch] $SkipComposer
)

. "$PSScriptRoot\_common.ps1"

Write-Host ""
Write-Host "Axumatic RebarCut - setup" -ForegroundColor White
Write-Host ("Repo: " + $script:RepoRoot)
Write-Host ""

# --- 0. environment ---------------------------------------------------------
Write-Step "Checking tools"
& (Join-Path $PSScriptRoot 'doctor.ps1')
if ($LASTEXITCODE -ne 0) {
    Write-Err "Fix the environment problems above, then re-run setup."
    exit 1
}

$php = Resolve-Tool -Name 'php' -EnvVar 'PHP_BIN'
$python = Resolve-Tool -Name 'python' -EnvVar 'PYTHON_BIN'
$composer = Resolve-Tool -Name 'composer' -EnvVar 'COMPOSER_BIN'
$npm = Resolve-Tool -Name 'npm' -EnvVar 'NPM_BIN'

# --- 1. .env ----------------------------------------------------------------
$envFile = Join-Path $script:RepoRoot '.env'
if (-not (Test-Path -LiteralPath $envFile)) {
    Copy-Item (Join-Path $script:RepoRoot '.env.example') $envFile
    Write-Ok ".env created from .env.example"
} else {
    Write-Ok ".env present"
}

# --- 2. storage directories -------------------------------------------------
foreach ($dir in @('uploads', 'jobs', 'results', 'logs')) {
    $path = Join-Path $script:RepoRoot "storage\$dir"
    if (-not (Test-Path -LiteralPath $path)) { New-Item -ItemType Directory -Path $path -Force | Out-Null }
}
Write-Ok "storage directories ready"

# --- 3. Python venv ---------------------------------------------------------
$venvPython = Get-VenvPython
if (-not $venvPython) {
    Write-Step "Creating Python virtual environment (.venv)"
    & $python -m venv (Join-Path $script:RepoRoot '.venv')
    Confirm-LastExitCode "python -m venv"
    $venvPython = Get-VenvPython
}
if (-not $venvPython) {
    Write-Err "Could not create .venv. Check that Python is 3.11-3.13 and writable."
    exit 1
}
Write-Ok ("python venv  " + $venvPython)

Write-Step "Installing Python dependencies (prebuilt wheels only)"
& $venvPython -m pip install --upgrade pip --quiet
# --only-binary=:all: fails loudly instead of trying to compile OR-Tools,
# which needs a C++ toolchain no one should need for this project.
& $venvPython -m pip install --only-binary=:all: -r (Join-Path $script:RepoRoot 'requirements.txt') --quiet
if ($LASTEXITCODE -ne 0) {
    Write-Err "pip install failed. OR-Tools needs Python 3.11-3.13 with a matching wheel."
    exit 1
}
$ortoolsVersion = (& $venvPython -c "import ortools; print(ortools.__version__)" 2>&1 | Out-String).Trim()
Write-Ok ("ortools      " + $ortoolsVersion)

# Write the interpreter path into .env so the app does not depend on PATH.
$envText = Get-Content -LiteralPath $envFile -Raw
$forwardPython = $venvPython -replace '\\', '/'
$envText = [regex]::Replace($envText, '(?m)^PYTHON_BIN=.*$', "PYTHON_BIN=$forwardPython")
$envText = [regex]::Replace($envText, '(?m)^PYTHON_PROJECT_ROOT=.*$', "PYTHON_PROJECT_ROOT=" + ($script:RepoRoot -replace '\\', '/'))
Set-Content -LiteralPath $envFile -Value $envText -NoNewline -Encoding UTF8
Write-Ok ".env updated with PYTHON_BIN"

# --- 4. Composer ------------------------------------------------------------
if ($SkipComposer) {
    Write-Warn2 "composer     skipped (-SkipComposer)"
} elseif (-not $composer) {
    Write-Warn2 "composer     skipped (not installed); app still boots without it"
} else {
    Write-Step "Installing PHP dependencies"
    Push-Location $script:RepoRoot
    try {
        & $composer install --no-interaction --no-progress
        if ($LASTEXITCODE -ne 0) { Write-Warn2 "composer install failed - run it manually to see the error" }
        else { Write-Ok "composer     vendor\ installed" }
    } finally { Pop-Location }
}

# --- 5. Node ----------------------------------------------------------------
$packageJson = Join-Path $script:RepoRoot 'package.json'
if ($SkipNode) {
    Write-Warn2 "node         skipped (-SkipNode)"
} elseif (-not $npm) {
    Write-Warn2 "node         skipped (npm not installed)"
} elseif (-not (Test-Path -LiteralPath $packageJson)) {
    Write-Warn2 "node         skipped (no package.json yet - front end lands in Phase 1)"
} else {
    Write-Step "Installing front-end dependencies"
    Push-Location $script:RepoRoot
    try {
        & $npm install --no-audit --no-fund
        if ($LASTEXITCODE -ne 0) {
            Write-Warn2 "npm install failed - run it manually to see the error"
        } else {
            Write-Ok "node         packages installed"
            # The bundle is generated (public/assets is git-ignored), so without
            # this step the app serves the "front end not built" page.
            Write-Step "Building the interface"
            & $npm run build
            if ($LASTEXITCODE -ne 0) {
                Write-Warn2 "front end  build failed - the API still works, the UI will not"
                Write-Host "  Run alone to see the error:  npm run build" -ForegroundColor DarkGray
            } else {
                Write-Ok "front end  public\assets\ built"
            }
        }
    } finally { Pop-Location }
}

# --- 6. Database ------------------------------------------------------------
if ($SkipDatabase) {
    Write-Warn2 "database     skipped (-SkipDatabase)"
} else {
    $mysql = Resolve-Tool -Name 'mysql' -EnvVar 'MYSQL_BIN'
    if (-not $mysql) { $mysql = Resolve-Tool -Name 'mariadb' -EnvVar 'MYSQL_BIN' }
    if (-not $mysql) {
        Write-Warn2 "database     skipped (mysql/mariadb client not on PATH; set `$env:MYSQL_BIN)"
    } else {
        Write-Step "Ensuring database exists"
        $dbHost = '127.0.0.1'; $dbPort = 3306; $dbName = 'axumatic_rebarcut'; $dbUser = 'root'; $dbPass = ''
        foreach ($line in Get-Content -LiteralPath $envFile) {
            if ($line -match '^\s*DB_HOST\s*=\s*(.+)$') { $dbHost = $Matches[1].Trim() }
            if ($line -match '^\s*DB_PORT\s*=\s*(.+)$') { $dbPort = [int]$Matches[1].Trim() }
            if ($line -match '^\s*DB_DATABASE\s*=\s*(.+)$') { $dbName = $Matches[1].Trim() }
            if ($line -match '^\s*DB_USERNAME\s*=\s*(.+)$') { $dbUser = $Matches[1].Trim() }
            if ($line -match '^\s*DB_PASSWORD\s*=\s*(.+)$') { $dbPass = $Matches[1].Trim() }
        }
        $mysqlArgs = @("-h", $dbHost, "-P", "$dbPort", "-u", $dbUser)
        if ($dbPass -ne '') { $mysqlArgs += "-p$dbPass" }
        $mysqlArgs += @("-e", "CREATE DATABASE IF NOT EXISTS ``$dbName`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;")
        & $mysql @mysqlArgs 2>&1 | Out-String | Write-Verbose
        if ($LASTEXITCODE -ne 0) {
            Write-Warn2 "database     could not create '$dbName' - check DB_* values in .env"
        } else {
            Write-Ok ("database     " + $dbName)
        }
    }
}

# --- 7. Migrations ----------------------------------------------------------
# Migrations need a reachable database, so they are skipped together with it.
$migrate = Join-Path $script:RepoRoot 'tools\migrate.php'
if ($SkipDatabase) {
    Write-Warn2 "migrations   skipped (-SkipDatabase)"
} elseif (-not (Test-Path -LiteralPath $migrate)) {
    Write-Warn2 "migrations   tools\migrate.php is missing from this checkout"
} else {
    Write-Step "Running migrations"
    & $php $migrate
    if ($LASTEXITCODE -ne 0) {
        Write-Host ""
        Write-Warn2 "migrations   FAILED - nothing after this point depends on them, but the app needs the schema."
        Write-Host "  Re-run alone to see the failing statement:  php tools\migrate.php" -ForegroundColor DarkGray
        Write-Host "  Inspect without changing anything:          php tools\migrate.php --status" -ForegroundColor DarkGray
        Write-Host "  Full log: see the text above the [FAIL] line." -ForegroundColor DarkGray
        exit 1
    }
    Write-Ok "migrations   applied"
}

Write-Host ""
Write-Ok "Environment ready."
Write-Host "  Start the app:  powershell -File scripts\serve.ps1" -ForegroundColor DarkGray
Write-Host "  Run the tests:  powershell -File scripts\test.ps1" -ForegroundColor DarkGray
exit 0
