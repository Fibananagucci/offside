. "$PSScriptRoot\common.ps1"
Sync-Source
Invoke-LocalPhp @((Join-Path $PSScriptRoot 'setup-editorial.php'))
Invoke-LocalPhp @((Join-Path $PSScriptRoot 'seed-editorial-fixtures.php'))
