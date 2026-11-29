param([switch]$NoOpen)
. "$PSScriptRoot\recovery-common.ps1"
$done=Join-Path $LocalRoot 'demo-installed.json'
$state=Join-Path $LocalRoot 'demo-installing.json'
if (Test-Path -LiteralPath $done) {
    & "$PSScriptRoot\start.ps1"
    if (!$NoOpen) { Invoke-Item -LiteralPath (Join-Path $LocalRoot 'demo-access.html') }
    Write-Output 'Existing demo started. Accounts, content, passwords and voluntary MFA choices preserved.'
    exit
}
if (!(Test-Path -LiteralPath $state)) {
    if ((Test-Path -LiteralPath (Join-Path $LocalRoot 'credentials.json')) -or (Test-Path -LiteralPath (Join-Path $LocalRoot 'data'))) {
        throw 'Existing site preserved. Download the demo into a new empty project directory; do not install over the working site.'
    }
    if ((Test-LocalPort 8080) -or (Test-LocalPort 3307)) { throw 'Another local site uses 8080/3307. Stop it before starting this independent demo.' }
    New-Item -ItemType Directory -Path $LocalRoot -Force|Out-Null
    Set-RecoveryAcl $LocalRoot
    Write-Utf8 $state (@{root=$ProjectRoot.Replace([char]92,[char]47);phase='dependencies'}|ConvertTo-Json)
}
$s=Get-Content -LiteralPath $state -Raw|ConvertFrom-Json
if ($s.root -ne $ProjectRoot.Replace([char]92,[char]47) -or $s.phase -ne 'dependencies') { throw 'Interrupted import preserved; inspect this demo installation before retrying.' }
$package=Get-Content -LiteralPath (Join-Path $ProjectRoot 'demo/manifest.json') -Raw|ConvertFrom-Json
foreach($entry in $package.files){
    if ($entry.path -match '(^|/)\.\.(/|$)|:|\\' -or $entry.path -notmatch '^(data\.json|assets/[^/]+)$') {throw 'Unsafe demo package path'}
    $file=Join-Path (Join-Path $ProjectRoot 'demo') $entry.path
    if (!(Test-Path -LiteralPath $file) -or (Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash -ne $entry.sha256) {throw 'Demo package checksum mismatch'}
}
& "$PSScriptRoot\setup.ps1"
& "$PSScriptRoot\setup-content.ps1"
& "$PSScriptRoot\setup-media-tools.ps1"
& "$PSScriptRoot\setup-mfa.ps1" -PackageOnly
$pause=Join-Path $LocalRoot 'run/recovery.pause'
if (Test-Path -LiteralPath $pause) {throw 'Existing maintenance marker preserved'}
Write-Utf8 $state (@{root=$s.root;phase='importing'}|ConvertTo-Json)
try {
    Write-Utf8 $pause '{"purpose":"fresh-demo-import"}'
    Invoke-LocalPhp @((Join-Path $PSScriptRoot 'demo-site.php'),'accounts')
    Set-RecoveryAcl (Join-Path $LocalRoot 'mfa-key')
    Invoke-LocalPhp @((Join-Path $PSScriptRoot 'demo-site.php'),'activate-mfa')
    Invoke-LocalPhp @((Join-Path $PSScriptRoot 'configure-mfa-policy.php'),'optional')
    & "$PSScriptRoot\setup-private-media.ps1"
    Invoke-LocalPhp @((Join-Path $PSScriptRoot 'demo-site.php'),'content')
} finally { if (Test-Path -LiteralPath $pause) {Remove-Item -LiteralPath $pause} }
if (!(Test-Path -LiteralPath $done)) {throw 'Demo import did not complete; existing work was not overwritten'}
if (!$NoOpen) { Invoke-Item -LiteralPath (Join-Path $LocalRoot 'demo-access.html') }
Write-Output 'DEMO READY: http://127.0.0.1:8080/ ; exactly four accounts; private access sheet .local/demo-access.html'
