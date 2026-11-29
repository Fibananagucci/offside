param([Parameter(Mandatory=$true)][int]$UserId,[string]$RestoreName)
. "$PSScriptRoot\recovery-common.ps1"
$root=$ProjectRoot
if($RestoreName){$root=Get-RecoveryRoot $RestoreName}
if($UserId -lt 1){throw 'Explicit administrator user ID required.'}
Invoke-RecoveryPhp "$root\.local\php\php.exe" "$root\.local\php.ini" @((Join-Path $PSScriptRoot 'recover-mfa.php'),$root,$UserId.ToString())
