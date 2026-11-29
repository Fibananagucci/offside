. "$PSScriptRoot\recovery-common.ps1"
$backupParent = Join-Path $LocalRoot 'backups\recovery'
New-Item -ItemType Directory -Force $backupParent | Out-Null
Set-RecoveryAcl $backupParent
$id = (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ') + '-' + (New-RecoverySecret).Substring(0,8)
$partial = Assert-RecoveryChild (Join-Path $backupParent "$id.partial") $backupParent
$complete = Assert-RecoveryChild (Join-Path $backupParent $id) $backupParent
$lease=$null; $pause=Join-Path $LocalRoot 'run\recovery.pause'; $paused=$false
try {
    $lease=[IO.File]::Open((Join-Path $LocalRoot 'run\recovery.lock'),'OpenOrCreate','ReadWrite','None')
    if (Test-Path -LiteralPath $pause) { throw 'A previous maintenance marker exists. Check interrupted recovery before clearing .local/run/recovery.pause.' }
    if (!(Test-LocalPort 3307) -or !(Test-LocalPort 8080)) { throw 'Start the prepared source environment before backup.' }
    $sourceHomeResponse=Invoke-WebRequest -UseBasicParsing 'http://127.0.0.1:8080/'
    if ($sourceHomeResponse.Content -notmatch 'offside-local') { throw 'Source web identity mismatch.' }
    New-Item -ItemType Directory $partial | Out-Null; Set-RecoveryAcl $partial
    Write-Utf8 $pause '{"purpose":"offside-consistent-backup"}'; $paused=$true
    $drained=$false
    try { Invoke-WebRequest -UseBasicParsing 'http://127.0.0.1:8080/?offside-recovery-drain=1' -TimeoutSec 90 | Out-Null } catch {
        if ([int]$_.Exception.Response.StatusCode -eq 503) { $drained=$true }
    }
    if (!$drained) { throw 'Maintenance/drain check failed; backup aborted before database capture.' }
    Invoke-RecoveryPhp $Php (Join-Path $LocalRoot 'php.ini') @((Join-Path $PSScriptRoot 'backup-source.php'),$partial)
    & (Join-Path $LocalRoot 'media-tools\Scripts\python.exe') -B (Join-Path $PSScriptRoot 'recovery-files.py') finalize $partial
    if ($LASTEXITCODE -ne 0) { throw 'Backup file integrity/finalization failed.' }
    Move-Item -LiteralPath $partial -Destination $complete
    Write-Utf8 (Join-Path $LocalRoot 'last-recovery-backup.json') (@{path=$complete;id=$id}|ConvertTo-Json)
    Write-Output "SUCCESS: verified backup $complete"
} catch { Write-Error ('BACKUP FAILED: ' + $_.Exception.Message); exit 1 }
finally {
    if ($paused -and (Test-Path -LiteralPath $pause)) { Remove-Item -LiteralPath $pause }
    if ($lease) { $lease.Dispose() }
}
