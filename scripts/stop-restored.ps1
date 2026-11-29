param([string]$Name='acceptance')
. "$PSScriptRoot\recovery-common.ps1"
Stop-RecoveryProcesses (Get-RecoveryRoot $Name)
Write-Output 'Isolated restore stopped; source and restored data preserved.'
