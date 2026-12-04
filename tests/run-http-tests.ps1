$serverPid = 0
$fail = 0

function Assert-Status {
    param($res, $expected, $name)
    if ($res.StatusCode -eq $expected) {
        Write-Host "  [PASS] $name ($expected)"
    } else {
        Write-Host "  [FAIL] $name (Got $($res.StatusCode), expected $expected)"
        $global:fail++
    }
}

function Assert-Headers {
    param($res, $name)
    $h = $res.Headers
    if ($h['X-Content-Type-Options'] -eq 'nosniff' -and $h['Referrer-Policy'] -eq 'no-referrer' -and $h['X-Frame-Options'] -eq 'DENY') {
        Write-Host "  [PASS] $name - Security Headers"
    } else {
        Write-Host "  [FAIL] $name - Security Headers missing"
        $global:fail++
    }
}

try {
    # Pornire server
    $process = Start-Process -FilePath "E:\RUN\php80\php.exe" -ArgumentList "-S", "127.0.0.1:8080", "-t", "E:\central-catalog\public", "E:\central-catalog\public\index.php" -PassThru -WindowStyle Hidden
    $serverPid = $process.Id
    
    # Polling HTTP
    $maxTries = 10
    $ready = $false
    for ($i = 0; $i -lt $maxTries; $i++) {
        if (Get-Process -Id $serverPid -ErrorAction SilentlyContinue) {
            try {
                $res = Invoke-WebRequest -Uri "http://127.0.0.1:8080/api/health" -Method Get -UseBasicParsing -ErrorAction Stop
                if ($res.StatusCode -eq 200) { $ready = $true; break }
            } catch { Start-Sleep -Seconds 1 }
        }
    }
    
    if (-not $ready) { Write-Host "Server failed to start"; exit 1 }
    
    # A. GET /api/health
    $res = Invoke-WebRequest -Uri "http://127.0.0.1:8080/api/health" -Method Get -UseBasicParsing -ErrorAction Continue
    Assert-Status $res 200 "GET /api/health"
    Assert-Headers $res "GET /api/health"
    
    # B. 404
    try {
        Invoke-WebRequest -Uri "http://127.0.0.1:8080/inexistent" -Method Get -UseBasicParsing -ErrorAction Stop
    } catch {
        $res = $_.Exception.Response
        Assert-Status $res 404 "404 Inexistent"
        Assert-Headers $res "404 Inexistent"
    }
    
    # C. 405
    try {
        Invoke-WebRequest -Uri "http://127.0.0.1:8080/api/health" -Method POST -UseBasicParsing -ErrorAction Stop
    } catch {
        $res = $_.Exception.Response
        Assert-Status $res 405 "405 POST /api/health"
        Assert-Headers $res "405 POST /api/health"
    }

} finally {
    if ($serverPid -ne 0) { Stop-Process -Id $serverPid -Force }
}

exit $fail
