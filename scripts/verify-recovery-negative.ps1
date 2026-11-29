param([Parameter(Mandatory=$true)][string]$Backup,[string]$Name='acceptance')
. "$PSScriptRoot\recovery-common.ps1"
$verified=Test-RecoveryBackup $Backup
$base=Join-Path $LocalRoot ('recovery-negative\'+(Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ'))
New-Item -ItemType Directory -Force $base|Out-Null;Set-RecoveryAcl $base
$working=Get-RecoveryRoot $Name
$markerHash=(Get-FileHash -LiteralPath "$working\.local\RESTORED" -Algorithm SHA256).Hash
$results=@()
foreach($kind in @('missing','checksum')){
    $fixture=Join-Path $base $kind;New-Item -ItemType Directory $fixture|Out-Null
    Copy-Item -LiteralPath (Join-Path $Backup 'manifest.json') -Destination $fixture
    Copy-Item -LiteralPath (Join-Path $Backup 'COMPLETE') -Destination $fixture
    New-Item -ItemType Directory (Join-Path $fixture 'payload')|Out-Null
    if($kind -eq 'checksum'){
        $first=$verified.files[0].path;$dest=Assert-RecoveryChild (Join-Path $fixture $first) $fixture
        New-Item -ItemType Directory -Force (Split-Path $dest -Parent)|Out-Null
        Copy-Item -LiteralPath (Join-Path $Backup $first) -Destination $dest
        [IO.File]::AppendAllText($dest,'SYNTHETIC_CORRUPTION')
    }
    $message='';$rejected=$false
    try{Test-RecoveryBackup $fixture|Out-Null}catch{$rejected=$true;$message=$_.Exception.Message}
    if(!$rejected -or ($kind -eq 'checksum' -and $message -notmatch 'checksum mismatch') -or ($kind -eq 'missing' -and $message -notmatch 'Missing backup file')){throw 'Negative fixture did not produce the expected validation failure.'}
    $probeName='negative-'+$kind+'-'+(New-RecoverySecret).Substring(0,6);$probeRoot=Get-RecoveryRoot $probeName
    $log=Join-Path $fixture 'restore-rejection.log'
    $priorErrorAction=$ErrorActionPreference; $ErrorActionPreference='Continue'
    & powershell -NoProfile -ExecutionPolicy Bypass -File "$PSScriptRoot\restore.ps1" -Backup $fixture -Name $probeName > $log 2>&1
    $exitCode=$LASTEXITCODE; $ErrorActionPreference=$priorErrorAction
    if($exitCode -eq 0 -or (Test-Path -LiteralPath $probeRoot)){throw 'A bad backup created a restore target.'}
    if((Get-FileHash -LiteralPath "$working\.local\RESTORED" -Algorithm SHA256).Hash -ne $markerHash){throw 'Working restore was modified by a negative test.'}
    $results+=@{case=$kind;rejected=$true;target_created=$false;working_restore_marker_unchanged=$true;error=$message}
    Write-Output "PASS: $kind backup rejected before target creation; working instance unchanged."
}
Write-Utf8 (Join-Path $LocalRoot 'recovery-negative-verification.json') (@{status='passed';cases=$results}|ConvertTo-Json -Depth 5)

