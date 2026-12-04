# Teste HTTP reale (server php -S + Invoke-WebRequest).
# Compatibil PowerShell 5.1 si 7+. Fisier intentionat ASCII-only.
#   powershell -File tests\run-http-tests.ps1

$script:fail = 0
$baseDir = Split-Path -Parent $PSScriptRoot
$php = if ($env:PHP_BIN) { $env:PHP_BIN } else { "E:\RUN\php80\php.exe" }
$port = 8080
$baseUrl = "http://127.0.0.1:$port"
$serverPid = 0
$tmpDir = Join-Path ([System.IO.Path]::GetTempPath()) ("cc-http-" + [guid]::NewGuid().ToString("N"))

# Mesaje asteptate (construite din code points, ca scriptul sa ramana ASCII).
$a = [string][char]0x0103
$msgNotFound = "Resurs" + $a + " neg" + $a + "sit" + $a + "."
$msgNotAllowed = "Metod" + $a + " HTTP nepermis" + $a + "."

# Variabile de mediu salvate pentru restaurare.
$envNames = @("APP_ENV", "DB_PATH", "LOG_DIR")
$savedEnv = @{}
foreach ($n in $envNames) { $savedEnv[$n] = [Environment]::GetEnvironmentVariable($n, "Process") }

function Write-Fail {
    param([string]$msg)
    Write-Host "  [FAIL] $msg"
    $script:fail++
}

function Write-Pass {
    param([string]$msg)
    Write-Host "  [PASS] $msg"
}

# Returneaza un obiect normalizat { StatusCode; Headers (hashtable); Content } sau $null.
function Get-Response {
    param([string]$url, [string]$method)
    try {
        $res = Invoke-WebRequest -Uri $url -Method $method -UseBasicParsing -TimeoutSec 10 -ErrorAction Stop
        $h = @{}
        foreach ($k in $res.Headers.Keys) { $h[[string]$k] = ($res.Headers[$k] -join ", ") }
        return [PSCustomObject]@{ StatusCode = [int]$res.StatusCode; Headers = $h; Content = [string]$res.Content }
    } catch {
        $err = $_
        $response = $err.Exception.Response
        if ($null -eq $response) { return $null }
        $h = @{}
        $body = ""
        if ($response -is [System.Net.HttpWebResponse]) {
            # Windows PowerShell 5.1
            foreach ($k in $response.Headers.AllKeys) { $h[[string]$k] = [string]$response.Headers[$k] }
            $stream = $response.GetResponseStream()
            $reader = New-Object System.IO.StreamReader($stream, [System.Text.Encoding]::UTF8)
            $body = $reader.ReadToEnd()
            $reader.Close()
        } else {
            # PowerShell 7+
            foreach ($kv in $response.Headers) { $h[[string]$kv.Key] = ($kv.Value -join ", ") }
            if ($null -ne $response.Content) {
                foreach ($kv in $response.Content.Headers) { $h[[string]$kv.Key] = ($kv.Value -join ", ") }
            }
            if ($err.ErrorDetails) { $body = [string]$err.ErrorDetails.Message }
        }
        return [PSCustomObject]@{ StatusCode = [int]$response.StatusCode; Headers = $h; Content = $body }
    }
}

# Verifica un raspuns complet: non-null, status, 3 headere de securitate,
# JSON valid si valorile JSON asteptate (chei cu cale punctata, ex. database.available).
function Assert-Response {
    param($res, [string]$name, [int]$expectedStatus, [hashtable]$expectedJson)

    if ($null -eq $res) { Write-Fail "$name - raspuns null (serverul nu a raspuns)"; return }

    if ($res.StatusCode -eq $expectedStatus) { Write-Pass "$name - status $expectedStatus" }
    else { Write-Fail "$name - status $($res.StatusCode), asteptat $expectedStatus" }

    $secHeaders = [ordered]@{
        "X-Content-Type-Options" = "nosniff"
        "Referrer-Policy"        = "no-referrer"
        "X-Frame-Options"        = "DENY"
    }
    foreach ($hn in $secHeaders.Keys) {
        $actual = $res.Headers[$hn]
        if ($actual -eq $secHeaders[$hn]) { Write-Pass "$name - header $hn" }
        else { Write-Fail "$name - header $hn = '$actual', asteptat '$($secHeaders[$hn])'" }
    }

    $ct = [string]$res.Headers["Content-Type"]
    if ($ct -like "application/json*") { Write-Pass "$name - Content-Type JSON" }
    else { Write-Fail "$name - Content-Type '$ct'" }

    $json = $null
    try { $json = $res.Content | ConvertFrom-Json -ErrorAction Stop }
    catch { Write-Fail "$name - corp JSON invalid: $($res.Content)"; return }
    if ($null -eq $json) { Write-Fail "$name - corp JSON gol"; return }
    Write-Pass "$name - corp JSON valid"

    foreach ($path in $expectedJson.Keys) {
        $node = $json
        $found = $true
        foreach ($part in $path.Split(".")) {
            $prop = if ($null -ne $node) { $node.PSObject.Properties[$part] } else { $null }
            if ($null -eq $prop) { $found = $false; break }
            $node = $prop.Value
        }
        $expected = $expectedJson[$path]
        if (-not $found) { Write-Fail "$name - JSON '$path' lipseste" }
        elseif ($null -ne $node -and $node.GetType() -eq $expected.GetType() -and $node -ceq $expected) {
            Write-Pass "$name - JSON $path = $expected"
        } else {
            Write-Fail "$name - JSON $path = '$node', asteptat '$expected'"
        }
    }
}

try {
    New-Item -ItemType Directory -Path $tmpDir -Force | Out-Null
    # Izolare: DB si log in director temporar, nu in var/ din repository.
    $env:APP_ENV = "production"
    $env:DB_PATH = Join-Path $tmpDir "test.sqlite"
    $env:LOG_DIR = Join-Path $tmpDir "logs"

    # 1. Pornire server
    $argList = @("-S", "127.0.0.1:$port", "-t", "`"$baseDir\public`"", "`"$baseDir\public\index.php`"")
    $process = Start-Process -FilePath $php -ArgumentList $argList -PassThru -WindowStyle Hidden
    $serverPid = $process.Id

    # 2. Polling
    $ready = $false
    for ($i = 0; $i -lt 15; $i++) {
        if ($process.HasExited) { break }
        try {
            $probe = Invoke-WebRequest -Uri "$baseUrl/api/health" -Method Get -UseBasicParsing -TimeoutSec 3 -ErrorAction Stop
            if ($probe.StatusCode -eq 200) { $ready = $true; break }
        } catch { Start-Sleep -Seconds 1 }
    }
    if (-not $ready) {
        Write-Host "Server failed to start"
        $script:fail++
        exit 1
    }

    # 3. Teste
    Write-Host "GET /api/health"
    $res = Get-Response "$baseUrl/api/health" "GET"
    Assert-Response $res "GET /api/health" 200 @{ "status" = "ok"; "service" = "central-catalog"; "database.available" = $true }

    Write-Host "GET /inexistent"
    $res = Get-Response "$baseUrl/inexistent" "GET"
    Assert-Response $res "GET /inexistent" 404 @{ "error" = $msgNotFound }

    Write-Host "POST /api/health"
    $res = Get-Response "$baseUrl/api/health" "POST"
    Assert-Response $res "POST /api/health" 405 @{ "error" = $msgNotAllowed }
}
catch {
    Write-Fail "exceptie in test: $($_.Exception.Message)"
}
finally {
    if ($serverPid -ne 0) { Stop-Process -Id $serverPid -Force -ErrorAction SilentlyContinue }
    foreach ($n in $envNames) { [Environment]::SetEnvironmentVariable($n, $savedEnv[$n], "Process") }
    if (Test-Path $tmpDir) { Remove-Item -Recurse -Force $tmpDir -ErrorAction SilentlyContinue }
}

if ($script:fail -eq 0) { Write-Host "Toate testele HTTP au trecut." } else { Write-Host "Teste HTTP esuate: $($script:fail)" }
exit $script:fail
