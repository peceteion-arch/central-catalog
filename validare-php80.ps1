# Validare source_channel_id. Se ruleaza din radacina central-catalog. Fisier ASCII (PowerShell 5.1).
#   powershell -ExecutionPolicy Bypass -File validare-php80.ps1
param([string]$Php = "E:\RUN\php80\php.exe")

$report = Join-Path ([System.IO.Path]::GetTempPath()) "validare-source-channel-id.txt"
$script:lines = @()
$script:problems = @()
function Out-Line([string]$text) { Write-Host $text; $script:lines += $text }

if (-not (Test-Path $Php)) { Write-Host "Nu exista PHP la $Php"; exit 2 }
$required = @("database/migrations/003-source-channel-identity.sql", "tests/channel-identity.php")
foreach ($f in $required) {
    if (-not (Test-Path $f)) { Write-Host "Lipseste $f (rulezi din radacina central-catalog?)"; exit 2 }
}

$probe = Join-Path ([System.IO.Path]::GetTempPath()) "cc-version.php"
Set-Content -Path $probe -Encoding Ascii -Value '<?php echo PHP_VERSION, " ", (new PDO("sqlite::memory:"))->query("select sqlite_version()")->fetchColumn();'
$version = "$(& $Php $probe)"
Remove-Item $probe
$phpVersion, $sqliteVersion = $version -split " "
Out-Line "PHP $phpVersion  SQLite $sqliteVersion  ($Php)"
if ($phpVersion -notlike "8.0.*") { $script:problems += "PHP nu este 8.0 (sau pdo_sqlite lipseste)" }
Out-Line "HEAD: $(git log -1 --format='%h %s')"

Out-Line "--- teste"
$totalPass = 0; $totalFail = 0
foreach ($test in Get-ChildItem tests\*.php | Sort-Object Name) {
    $output = & $Php $test.FullName 2>&1 | ForEach-Object { "$_" }
    $code = $LASTEXITCODE
    $pass = @($output | Where-Object { $_ -match '\[PASS\]' }).Count
    $fail = @($output | Where-Object { $_ -match '\[FAIL\]' }).Count
    $totalPass += $pass; $totalFail += $fail
    Out-Line "$($test.Name): exit=$code PASS=$pass FAIL=$fail"
    $output | Where-Object { $_ -match '\[FAIL\]|Fatal error|Warning:|Deprecated:' } | ForEach-Object { Out-Line "    $_" }
    if ($code -ne 0 -or $fail -gt 0 -or $pass -eq 0) { $script:problems += "test: $($test.Name)" }
}
Out-Line "TOTAL: PASS=$totalPass FAIL=$totalFail"

Out-Line "--- lint"
$files = @(Get-ChildItem src, public, config, database, tests -Recurse -Filter *.php)
if (Test-Path check.php) { $files += Get-Item check.php }
$errors = 0
foreach ($file in $files) {
    $output = & $Php -l $file.FullName 2>&1 | ForEach-Object { "$_" }
    if ($LASTEXITCODE -ne 0) { $errors++; $output | ForEach-Object { Out-Line "    $_" } }
}
Out-Line "fisiere=$($files.Count) erori=$errors"
if ($errors -gt 0) { $script:problems += "lint" }

Out-Line "--- git status"
git status --short | ForEach-Object { Out-Line $_ }

if ($script:problems.Count -eq 0) { Out-Line "VERDICT: VALIDATA" }
else { Out-Line "VERDICT: NEVALIDATA -> $($script:problems -join '; ')" }
Set-Content -Path $report -Value $script:lines -Encoding UTF8
Write-Host "Raport salvat in $report"
if ($script:problems.Count -gt 0) { exit 1 }
