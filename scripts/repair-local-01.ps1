param([ValidateSet('Plan','Apply','Rollback')][string]$Mode='Plan',[string]$Generation)
. "$PSScriptRoot\recovery-common.ps1"
$parent=Join-Path $LocalRoot 'backups\local-01'
New-Item -ItemType Directory -Force $parent | Out-Null
Set-RecoveryAcl $parent
if ($Mode -eq 'Plan') {
    if ($Generation) { throw 'Plan creates a new generation; do not pass an existing path.' }
    $Generation=Join-Path $parent ((Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ')+'-'+[guid]::NewGuid().ToString('N').Substring(0,8))
    New-Item -ItemType Directory $Generation | Out-Null
    Set-RecoveryAcl $Generation
} else {
    if (!$Generation) { throw 'An explicit private generation path is required.' }
    $Generation=Assert-RecoveryChild $Generation $parent
}
$pause=Join-Path $LocalRoot 'run\recovery.pause'; $lease=$null; $paused=$false; $failure=$null
try {
    $lease=[IO.File]::Open((Join-Path $LocalRoot 'run\recovery.lock'),'OpenOrCreate','ReadWrite','None')
    if (Test-Path -LiteralPath $pause) { throw 'Existing maintenance marker; do not overwrite it.' }
    Write-Utf8 $pause '{"purpose":"offside-local-01-repair"}'; $paused=$true
    $drained=$false
    try { Invoke-WebRequest -UseBasicParsing 'http://127.0.0.1:8080/?offside-recovery-drain=1' -TimeoutSec 60 | Out-Null } catch {
        if ([int]$_.Exception.Response.StatusCode -eq 503) { $drained=$true }
    }
    if (!$drained) { throw 'Source maintenance/drain failed; no repair attempted.' }
    # Capture native stderr privately. Windows PowerShell callers with Stop must
    # not abort the child before this wrapper releases its maintenance gate.
    $outLog=Join-Path $Generation ($Mode.ToLowerInvariant()+'-stdout.log')
    $errLog=Join-Path $Generation ($Mode.ToLowerInvariant()+'-stderr.log')
    $arguments=@('-c',('"'+(Join-Path $LocalRoot 'php.ini')+'"'),('"'+(Join-Path $PSScriptRoot 'repair-local-01.php')+'"'),$Mode.ToLowerInvariant(),('"'+$Generation+'"'))
    $process=Start-Process -FilePath $Php -ArgumentList $arguments -WindowStyle Hidden -Wait -PassThru -RedirectStandardOutput $outLog -RedirectStandardError $errLog
    if ($process.ExitCode -ne 0) { throw "Repair rejected (exit $($process.ExitCode)); diagnostic: $errLog" }
    Get-Content -LiteralPath $outLog
} catch { $failure=$_.Exception.Message }
finally {
    if ($paused -and (Test-Path -LiteralPath $pause)) { Remove-Item -LiteralPath $pause }
    if ($lease) { $lease.Dispose() }
}
if ($failure) { Write-Output "REPAIR FAILED: $failure"; exit 1 }
Write-Output "$Mode completed: $Generation"
