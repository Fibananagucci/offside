. "$PSScriptRoot\common.ps1"
if (!(Test-Path (Join-Path $LocalRoot 'php.ini'))) { throw 'Run scripts/setup.ps1 first.' }
Sync-Source
$dbStarted = $false
if (!(Test-LocalPort 3307)) {
    $args = @("--defaults-file=`"$LocalRoot\mariadb.ini`"", '--console')
    if (Test-Path (Join-Path $LocalRoot 'bootstrap.sql')) { $args += "--init-file=`"$LocalRoot\bootstrap.sql`"" }
    $db = Start-Process -FilePath (Join-Path $MariaRoot 'bin\mariadbd.exe') -ArgumentList $args -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $LocalRoot 'logs\mariadb-stdout.log') -RedirectStandardError (Join-Path $LocalRoot 'logs\mariadb-stderr.log')
    $dbStarted = $true
    for ($i=0; $i -lt 40 -and !(Test-LocalPort 3307); $i++) { Start-Sleep -Milliseconds 250 }
    if (!(Test-LocalPort 3307)) { throw 'MariaDB did not start. See .local/logs.' }
}
# Confirms the dedicated database credentials, rather than trusting an occupied port.
Invoke-LocalPhp @((Join-Path $PSScriptRoot 'bootstrap-wordpress.php'))
if (Test-Path (Join-Path $LocalRoot 'bootstrap.sql')) { Remove-Item -LiteralPath (Join-Path $LocalRoot 'bootstrap.sql') }
if (Test-LocalPort 8080) {
    $response = Invoke-WebRequest -UseBasicParsing 'http://127.0.0.1:8080/'
    if ($response.Content -notmatch 'name="offside-local" content="development"') { throw 'Port 8080 belongs to another application; it was left untouched.' }
    Write-Output 'Offside is already running. Source files synchronized.'
} else {
    $web = Start-Process -FilePath $Php -ArgumentList @('-c', "`"$LocalRoot\php.ini`"", '-S', '127.0.0.1:8080', '-t', "`"$WebRoot`"", "`"$PSScriptRoot\router.php`"") -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $LocalRoot 'logs\web-stdout.log') -RedirectStandardError (Join-Path $LocalRoot 'logs\web-stderr.log')
    Write-Utf8 (Join-Path $LocalRoot 'run\web.json') (@{ Id=$web.Id; StartTimeUtcTicks=$web.StartTime.ToUniversalTime().Ticks.ToString() } | ConvertTo-Json)
    for ($i=0; $i -lt 40 -and !(Test-LocalPort 8080); $i++) { Start-Sleep -Milliseconds 250 }
    if (!(Test-LocalPort 8080)) { throw 'PHP server did not start. See .local/logs.' }
}
Write-Output 'Site: http://127.0.0.1:8080/ | Admin: http://127.0.0.1:8080/wp-admin/'
