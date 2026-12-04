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
    # Pornire server cu router script
    $process = Start-Process -FilePath "E:\RUN\php80\php.exe" -ArgumentList "-S", "127.0.0.1:8080", "-t", "E:\central-catalog\public", "E:\central-catalog\public\index.php" -PassThru -WindowStyle Hidden
    $serverPid = $process.Id
    Start-Sleep -Seconds 5
    
    # A. GET /api/health
    Write-Host "Testing GET /api/health..."
    $res = Invoke-WebRequest -Uri "http://127.0.0.1:8080/api/health" -Method Get -UseBasicParsing -ErrorAction SilentlyContinue
    Assert-Status $res 200 "GET /api/health"
    Assert-Headers $res "GET /api/health"
    $json = $res.Content | ConvertFrom-Json
    if ($json.status -eq 'ok' -and $json.database.available -eq $true) { Write-Host "  [PASS] Valid JSON" } else { Write-Host "  [FAIL] Invalid JSON"; $global:fail++ }

    # B. 404
    Write-Host "Testing 404..."
    $res = Invoke-WebRequest -Uri "http://127.0.0.1:8080/inexistent" -Method Get -UseBasicParsing -ErrorAction SilentlyContinue
    Assert-Status $res 404 "404 Inexistent"
    Assert-Headers $res "404 Inexistent"

    # C. 405
    Write-Host "Testing 405..."
    $res = Invoke-WebRequest -Uri "http://127.0.0.1:8080/api/health" -Method POST -UseBasicParsing -ErrorAction SilentlyContinue
    Assert-Status $res 405 "405 POST /api/health"
    Assert-Headers $res "405 POST /api/health"

} finally {
    if ($serverPid -ne 0) { Stop-Process -Id $serverPid -Force }
}

exit $fail
