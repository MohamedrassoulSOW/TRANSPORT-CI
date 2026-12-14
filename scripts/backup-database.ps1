$ErrorActionPreference = "Stop"
$root = Split-Path -Parent $PSScriptRoot
$envFile = Join-Path $root ".env"
$values = @{}
if (Test-Path $envFile) {
    Get-Content $envFile | ForEach-Object {
        if ($_ -match '^\s*#' -or $_ -notmatch '=') { return }
        $parts = $_.Split('=', 2)
        $values[$parts[0].Trim()] = $parts[1].Trim().Trim('"').Trim("'")
    }
}

$dbName = if ($values["DB_NAME"]) { $values["DB_NAME"] } else { "transport-ci" }
$dbHost = if ($values["DB_HOST"]) { $values["DB_HOST"] } else { "127.0.0.1" }
$dbPort = if ($values["DB_PORT"]) { $values["DB_PORT"] } else { "3306" }
$dbUser = if ($values["DB_USER"]) { $values["DB_USER"] } else { "root" }
$dbPassword = if ($values.ContainsKey("DB_PASSWORD")) { $values["DB_PASSWORD"] } else { "" }

$dump = "C:\wamp64\bin\mysql\mysql8.4.7\bin\mysqldump.exe"
if (-not (Test-Path $dump)) {
    throw "mysqldump introuvable : $dump"
}

$directory = Join-Path $root "database\backups"
New-Item -ItemType Directory -Force -Path $directory | Out-Null
$target = Join-Path $directory ("transport-ci-" + (Get-Date -Format "yyyyMMdd-HHmmss") + ".sql")

$arguments = @(
    "--host=$dbHost",
    "--port=$dbPort",
    "--user=$dbUser",
    "--single-transaction",
    "--routines",
    "--result-file=$target",
    $dbName
)
if ($dbPassword -ne "") {
    $arguments = @("--password=$dbPassword") + $arguments
}

& $dump @arguments
if ($LASTEXITCODE -ne 0) { throw "La sauvegarde a échoué." }
Write-Output $target
