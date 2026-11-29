param([ValidateSet('pilot','enforce')][string]$Mode='pilot',[switch]$PackageOnly)
. "$PSScriptRoot\recovery-common.ps1"
$version='4.3.0'; $digest='AF5B307881031FD8FF320871CD283ED02B643187277841CDEB1C166E97E19CBC'
$zip=Join-Path $LocalRoot "downloads\wp-2fa.$version.zip"
$destination=Join-Path $WebRoot 'wp-content\plugins\wp-2fa'
if(!(Test-Path -LiteralPath $destination)){
    New-Item -ItemType Directory -Force (Split-Path $zip -Parent)|Out-Null
    if(!(Test-Path -LiteralPath $zip)){Invoke-WebRequest -Uri "https://downloads.wordpress.org/plugin/wp-2fa.$version.zip" -OutFile $zip}
    if((Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ne $digest){throw 'WP 2FA package checksum mismatch; nothing installed.'}
    Expand-Archive -LiteralPath $zip -DestinationPath (Join-Path $WebRoot 'wp-content\plugins')
}
$header=Get-Content -LiteralPath (Join-Path $destination 'wp-2fa.php') -Raw
if($header -notmatch 'Version:\s+4\.3\.0\b'){throw 'Existing WP 2FA differs from the pinned version; left untouched.'}
if ($PackageOnly) { Write-Output 'Pinned WP 2FA package ready; no accounts or factors created.'; return }
$private=Join-Path $LocalRoot 'mfa';New-Item -ItemType Directory -Force $private|Out-Null;Set-RecoveryAcl $private
Invoke-LocalPhp @((Join-Path $PSScriptRoot 'setup-mfa.php'),$Mode)
