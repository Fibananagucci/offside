. "$PSScriptRoot\common.ps1"
Sync-Source
Invoke-LocalPhp @((Join-Path $PSScriptRoot 'verify-editorial.php'))
