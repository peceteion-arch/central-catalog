$serverPid = 0
$fail = 0
$baseDir = "E:\central-catalog"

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

function Get-Response {
    param($url, $method)
    try {
        return Invoke-WebRequest -Uri $url -Method $method -UseBasicParsing -ErrorAction Stop
    } catch {
        return $_.Exception.Response
    }
}

try {
    # 1. Pornire server
    $process = Start-Process -FilePath "E:\RUN\php80\php.exe" -ArgumentList "-S", "127.0.0.1:8080", "-t", "$baseDir\public", "$baseDir\public\index.php" -PassThru -WindowStyle Hidden
    $serverPid = $process.Id
    
    # 2. Polling
    $ready = $false
    for ($i = 0; $i -lt 10; $i++) {
        try {
            $res = Invoke-WebRequest -Uri "http://127.0.0.1:8080/api/health" -Method Get -UseBasicParsing -ErrorAction Stop
            if ($res.StatusCode -eq 200) { $ready = $true; break }
        } catch { Start-Sleep -Seconds 1 }
    }
    
    if (-not $ready) { Write-Host "Server failed to start"; exit 1 }
    
    # Teste
    $res = Get-Response "http://127.0.0.1:8080/api/health" "GET"
    Assert-Status $res 200 "GET 200"
    Assert-Headers $res "GET 200"
    
    $res = Get-Response "http://127.0.0.1:8080/inexistent" "GET"
    Assert-Status $res 404 "404"
    Assert-Headers $res "404"
    
    $res = Get-Response "http://127.0.0.1:8080/api/health" "POST"
    Assert-Status $res 405 "405"
    Assert-Headers $res "405"
    
} finally {
    if ($serverPid -ne 0) { Stop-Process -Id $serverPid -Force }
}

exit $fail
