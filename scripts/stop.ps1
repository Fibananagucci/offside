. "$PSScriptRoot\common.ps1"
$statePath = Join-Path $LocalRoot 'run\web.json'
if (Test-Path $statePath) {
    $state = Get-Content $statePath -Raw | ConvertFrom-Json
    $process = Get-Process -Id $state.Id -ErrorAction SilentlyContinue
    if ($process) {
        if ($state.StartTimeUtcTicks) {
            $sameStart = $process.StartTime.ToUniversalTime().Ticks.ToString() -eq $state.StartTimeUtcTicks
        } else {
            # Earlier PowerShell 5.1 JSON dates lose sub-millisecond precision.
            $sameStart = [Math]::Abs(($process.StartTime.ToUniversalTime() - ([datetime]$state.StartTime).ToUniversalTime()).TotalSeconds) -lt 1
        }
        if ($process.Path -ne $Php -or !$sameStart) { throw 'Process identity changed; refusing to stop an unrelated process.' }
        Stop-Process -Id $process.Id
        $process.WaitForExit(10000) | Out-Null
    }
    Remove-Item -LiteralPath $statePath
}
if (Test-LocalPort 3307) {
    & (Join-Path $MariaRoot 'bin\mariadb-admin.exe') "--defaults-file=$LocalRoot\db-admin.ini" shutdown
    if ($LASTEXITCODE -ne 0) { throw 'Could not gracefully stop the project database.' }
    for ($i=0; $i -lt 40 -and (Test-LocalPort 3307); $i++) { Start-Sleep -Milliseconds 250 }
}
if ((Test-LocalPort 8080) -or (Test-LocalPort 3307)) { throw 'A port remains occupied. No unrelated process was stopped.' }
Write-Output 'Offside stopped. Database and local files preserved.'
