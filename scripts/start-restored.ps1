param([string]$Name='acceptance')
. "$PSScriptRoot\recovery-common.ps1"
$root=Get-RecoveryRoot $Name
if(!(Test-Path -LiteralPath "$root\.local\RESTORED")){throw 'No successfully restored instance with this name.'}
$s=Get-Content -LiteralPath "$root\.local\restore.json" -Raw|ConvertFrom-Json
if((Test-LocalPort $s.db_port) -or (Test-LocalPort $s.web_port)){throw 'Restore ports occupied or already running. No process was touched.'}
try{Start-RecoveryDatabase $root;Start-RecoveryWeb $root}catch{Stop-RecoveryProcesses $root;throw}
Write-Output 'Isolated restore started.'
