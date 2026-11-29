. "$PSScriptRoot\common.ps1"
Sync-Source
$package=Get-Content (Join-Path $ProjectRoot 'config\polylang-package.json') -Raw | ConvertFrom-Json
$archive = Join-Path $LocalRoot ('downloads\polylang.'+$package.version+'.zip')
$plugin = Join-Path $WebRoot 'wp-content\plugins\polylang\polylang.php'
if (!(Test-Path $plugin)) {
    if (!(Test-Path $archive)) { Invoke-WebRequest -UseBasicParsing $package.url -OutFile $archive }
    if ((Get-FileHash $archive -Algorithm SHA256).Hash.ToLowerInvariant() -ne $package.sha256) { throw 'Polylang archive checksum mismatch.' }
    Expand-Archive -LiteralPath $archive -DestinationPath (Join-Path $WebRoot 'wp-content\plugins')
}
if ((Get-Content $plugin -Raw) -notmatch ('Version:\s+'+[regex]::Escape($package.version)+'\s')) { throw 'Unexpected Polylang version. Existing plugin preserved; use the documented update-polylang.ps1 procedure with a verified code+database backup.' }
foreach ($phase in @('activate','configure','rewrite')) {
    Invoke-LocalPhp @((Join-Path $PSScriptRoot 'setup-content.php'), $phase)
}
Write-Output 'Investigation model and Polylang ready. Test fixtures are a separate explicit command.'
