. "$PSScriptRoot\common.ps1"
Sync-Source
Invoke-LocalPhp @((Join-Path $PSScriptRoot 'setup-design-demo.php'))
