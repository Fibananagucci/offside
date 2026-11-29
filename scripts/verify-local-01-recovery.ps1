param([Parameter(Mandatory=$true)][string]$Generation)
. "$PSScriptRoot\recovery-common.ps1"
$parent=Join-Path $LocalRoot 'backups\local-01'
$Generation=Assert-RecoveryChild $Generation $parent
$before=(& $Php -c (Join-Path $LocalRoot 'php.ini') (Join-Path $PSScriptRoot 'repair-local-01.php') --state-hash)
if ($LASTEXITCODE -ne 0) { throw 'Cannot fingerprint current editorial state.' }
$bad=Join-Path $parent ('negative-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory $bad | Out-Null; Set-RecoveryAcl $bad
Copy-Item -LiteralPath (Join-Path $Generation 'plan.json') -Destination (Join-Path $bad 'plan.json')
Copy-Item -LiteralPath (Join-Path $Generation 'plan.sha256') -Destination (Join-Path $bad 'plan.sha256')
[IO.File]::AppendAllText((Join-Path $bad 'plan.json'),' ')
$checks=@()
foreach ($case in @(@{name='corrupt';path=$bad;reason='Recovery plan checksum mismatch'},@{name='stale-or-repeated';path=$Generation;reason='Site changed since plan'})) {
    $log=Join-Path $LocalRoot ('audit\local-01-negative-'+$case.name+'.log')
    try {
        $ErrorActionPreference='Continue' # Non-zero exit/stderr is expected only for these negative probes.
        & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'repair-local-01.ps1') -Mode Apply -Generation $case.path *> $log
        $result=$LASTEXITCODE
    } finally { $ErrorActionPreference='Stop' }
    if ($result -eq 0) { throw ('Unexpected success: '+$case.name) }
    $diagnostic=Get-Content -LiteralPath (Join-Path $case.path 'apply-stderr.log') -Raw
    if ($diagnostic -notmatch [regex]::Escape($case.reason)) { throw ('Unexpected rejection reason: '+$case.name) }
    $after=(& $Php -c (Join-Path $LocalRoot 'php.ini') (Join-Path $PSScriptRoot 'repair-local-01.php') --state-hash)
    if ($LASTEXITCODE -ne 0 -or $after -ne $before) { throw ('Editorial state changed during rejected repair: '+$case.name) }
    if (Test-Path -LiteralPath (Join-Path $LocalRoot 'run\recovery.pause')) { throw 'Maintenance marker was not released.' }
    $checks+=@{case=$case.name;rejected=$true;expected_reason=$true;state_unchanged=$true;gate_released=$true}
}
Write-Utf8 (Join-Path $LocalRoot 'audit\local-01-recovery-negative.json') (@{status='passed';checks=$checks}|ConvertTo-Json -Depth 8)
Write-Output 'PASS: corrupt and stale/repeated repair rejected; editorial state unchanged; gate released.'
