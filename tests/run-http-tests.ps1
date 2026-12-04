$serverPid = 0
$serverArgs = "E:\RUN\php80\php.exe -S 127.0.0.1:8080 -t E:\central-catalog\public"
$process = Start-Process -FilePath "E:\RUN\php80\php.exe" -ArgumentList "-S", "127.0.0.1:8080", "-t", "E:\central-catalog\public" -PassThru -WindowStyle Hidden
$serverPid = $process.Id
Start-Sleep -Seconds 3

function Test-Http {
    param($url, $name)
    Write-Host "Testing $name..."
    $res = Invoke-WebRequest -Uri $url -Method Get -UseBasicParsing -ErrorAction SilentlyContinue
    return $res
}

# A. GET /api/health
$res = Test-Http "http://127.0.0.1:8080/api/health" "GET /api/health"
if ($res.StatusCode -eq 200) { Write-Host "[PASS] 200 OK" } else { Write-Host "[FAIL]" }

# B. Rută inexistentă
try { Invoke-WebRequest "http://127.0.0.1:8080/inexistent" -Method Get -UseBasicParsing } catch { if ($_.Exception.Response.StatusCode -eq 404) { Write-Host "[PASS] 404" } }

# C. Metodă HTTP nepermisă
try { Invoke-WebRequest "http://127.0.0.1:8080/api/health" -Method POST -UseBasicParsing } catch { if ($_.Exception.Response.StatusCode -eq 405) { Write-Host "[PASS] 405" } }

# D. Eroare 500 controlată
# E. Configurații

Stop-Process -Id $serverPid
