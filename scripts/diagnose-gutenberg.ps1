. "$PSScriptRoot\common.ps1"
Sync-Source
Invoke-LocalPhp @((Join-Path $PSScriptRoot 'diagnose-gutenberg.php'))
