param(
    [Parameter(Mandatory=$true)][string]$Backup,
    [Parameter(Mandatory=$true)][string]$TargetRoot
)
. "$PSScriptRoot\recovery-common.ps1"
$TargetRoot=[IO.Path]::GetFullPath($TargetRoot).TrimEnd([char]92)
if ($TargetRoot -ne $ProjectRoot) { $TargetRoot=Assert-RecoveryChild $TargetRoot (Join-Path $LocalRoot 'restores') }
$m=Test-RecoveryBackup $Backup
if ($m.source.project -ne $ProjectRoot -or $m.versions.polylang -ne '3.9.1' -or $m.versions.core -ne '0.8.1') { throw 'Expected a verified pre-update source code+SQL backup.' }
$targetLocal=Join-Path $TargetRoot '.local'; $port=8080
if ($TargetRoot -ne $ProjectRoot) {
    $r=Get-Content (Join-Path $targetLocal 'restore.json') -Raw | ConvertFrom-Json
    if ($r.backup -ne [IO.Path]::GetFullPath($Backup) -or $r.web_port -eq 8080 -or $r.db_port -eq 3307) { throw 'Restore identity/backup mismatch.' }
    $port=[int]$r.web_port
}
$package=Get-Content (Join-Path $ProjectRoot 'config\polylang-package.json') -Raw | ConvertFrom-Json
$archive=Join-Path $LocalRoot ('downloads\polylang.'+$package.version+'.zip')
$manifest=Join-Path $LocalRoot ('dep-01\checksums-'+$package.version+'.json')
New-Item -ItemType Directory -Force (Split-Path $manifest -Parent) | Out-Null
Set-RecoveryAcl (Split-Path $manifest -Parent)
if (!(Test-Path -LiteralPath $archive)) { Invoke-WebRequest -UseBasicParsing $package.url -OutFile $archive }
if (!(Test-Path -LiteralPath $manifest)) { Invoke-WebRequest -UseBasicParsing $package.checksums_url -OutFile $manifest }
& (Join-Path $LocalRoot 'media-tools\Scripts\python.exe') (Join-Path $PSScriptRoot 'verify-polylang-package.py')
if ($LASTEXITCODE -ne 0) { throw 'Official package validation failed; target left unchanged.' }
$dir=Join-Path $targetLocal 'dep-01';New-Item -ItemType Directory -Force $dir | Out-Null;Set-RecoveryAcl $dir
$pause=Join-Path $targetLocal 'run\recovery.pause';$lease=$null;$paused=$false;$changed=$false;$success=$false;$failure=$null
try {
    $lease=[IO.File]::Open((Join-Path $targetLocal 'run\recovery.lock'),'OpenOrCreate','ReadWrite','None')
    if (Test-Path -LiteralPath $pause) { throw 'Existing maintenance marker; left unchanged.' }
    Write-Utf8 $pause '{"purpose":"offside-polylang-update"}';$paused=$true
    $drained=$false
    try { Invoke-WebRequest -UseBasicParsing "http://127.0.0.1:$port/?offside-recovery-drain=1" -TimeoutSec 60 | Out-Null } catch { if ([int]$_.Exception.Response.StatusCode -eq 503) { $drained=$true } }
    if (!$drained) { throw 'Target maintenance/drain failed.' }
    foreach ($phase in @('before','apply','migrate','verify')) {
        if ($phase -eq 'apply') { $changed=$true }
        $outLog=Join-Path $dir ($phase+'-stdout.log');$errLog=Join-Path $dir ($phase+'-stderr.log')
        $arguments=@('-c',('"'+(Join-Path $targetLocal 'php.ini')+'"'),('"'+(Join-Path $PSScriptRoot 'polylang-maintenance.php')+'"'),$phase,('"'+$TargetRoot+'"'),('"'+$ProjectRoot+'"'))
        $process=Start-Process -FilePath (Join-Path $targetLocal 'php\php.exe') -ArgumentList $arguments -WindowStyle Hidden -Wait -PassThru -RedirectStandardOutput $outLog -RedirectStandardError $errLog
        if ($process.ExitCode -ne 0) { throw "Polylang $phase failed; private diagnostic: $errLog" }
    }
    & (Join-Path $LocalRoot 'media-tools\Scripts\python.exe') (Join-Path $PSScriptRoot 'verify-polylang-package.py') --root $TargetRoot --report (Join-Path $dir 'installed-package.json')
    if ($LASTEXITCODE -ne 0) { throw 'Installed package validation failed.' }
    Write-Utf8 (Join-Path $dir 'recovery-point.json') (@{backup=[IO.Path]::GetFullPath($Backup);old_version='3.9.1';new_version=$package.version;native_upgrader=$true;state='updated-and-invariants-verified'}|ConvertTo-Json)
    $success=$true
} catch { $failure=$_.Exception.Message }
finally {
    if ($paused -and ($success -or !$changed) -and (Test-Path -LiteralPath $pause)) { Remove-Item -LiteralPath $pause }
    if ($lease) { $lease.Dispose() }
}
if ($failure) { Write-Output "UPDATE FAILED: $failure"; if ($changed) { Write-Output 'Target remains in maintenance. Inspect the failure; restore the verified code+SQL pair into a NEW isolated target. Do not restore only the plugin directory.' }; exit 1 }
Write-Output "SUCCESS: Polylang $($package.version); native migration and unchanged protected data verified at $TargetRoot"
