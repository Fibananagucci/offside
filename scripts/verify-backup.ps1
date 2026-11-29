param([Parameter(Mandatory=$true)][string]$Backup)
. "$PSScriptRoot\recovery-common.ps1"
$m=Test-RecoveryBackup $Backup
Write-Output "PASS: complete backup; $($m.files.Count) checksummed files; commit $($m.git_commit)"
