. "$PSScriptRoot\common.ps1"
function Assert-Check($Condition, $Message) { if (!$Condition) { throw $Message }; Write-Output "PASS: $Message" }
$site = Invoke-WebRequest -UseBasicParsing 'http://127.0.0.1:8080/'
Assert-Check ($site.StatusCode -eq 200 -and $site.Content -match 'offside-local' -and $site.Content -match 'class="site-header"' -and $site.Content -match 'id="content"') 'Homepage renders the custom editorial theme with the local-development marker'
Assert-Check ($site.Headers['X-Robots-Tag'] -match 'noindex') 'Local responses discourage indexing'
$login = Invoke-WebRequest -UseBasicParsing 'http://127.0.0.1:8080/wp-login.php'
Assert-Check ($login.StatusCode -eq 200 -and $login.Content -match 'user_login') 'Login form opens'
# cURL maintains authentication cookies consistently across Windows PowerShell 5.1 and 7.
Invoke-LocalPhp @((Join-Path $PSScriptRoot 'verify-admin.php'))
Invoke-LocalPhp @((Join-Path $PSScriptRoot 'verify-database.php'))
$sourceFiles = Get-ChildItem (Join-Path $ProjectRoot 'wp-content'),$PSScriptRoot -Recurse -Filter '*.php'
foreach ($file in $sourceFiles) {
    & $Php -c (Join-Path $LocalRoot 'php.ini') -l $file.FullName | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "PHP syntax error: $($file.FullName)" }
}
Write-Output "PASS: PHP syntax ($($sourceFiles.Count) source files)"
$report = [ordered]@{ checked_at=(Get-Date).ToUniversalTime().ToString('o'); home=200; login=200; authenticated_dashboard=200; gutenberg_page=200; db='read/write/rollback verified'; php_syntax='passed'; secrets_printed=$false }
Write-Utf8 (Join-Path $LocalRoot 'verification.json') ($report | ConvertTo-Json)
Write-Output 'Verification complete; report saved in .local/verification.json.'
