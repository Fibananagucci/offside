# One-time setup. Downloads are pinned; no system services or global PATH changes.
. "$PSScriptRoot\common.ps1"
if ((Test-Path -LiteralPath (Join-Path $LocalRoot 'data\mysql')) -and
    !(Test-Path -LiteralPath (Join-Path $LocalRoot 'mariadb.ini'))) {
    throw 'An existing database has no MariaDB profile. Recover its selected configuration before running setup.'
}
foreach ($dir in @('downloads','logs','run','sessions')) {
    New-Item -ItemType Directory -Force (Join-Path $LocalRoot $dir) | Out-Null
}
$phpPackage = Get-Content -LiteralPath (Join-Path $ProjectRoot 'config/php-package.json') -Raw | ConvertFrom-Json
$packages = @(
    @{ Name='php'; Archive=$phpPackage.archive; Url=$phpPackage.url; Hash=$phpPackage.sha256; Target=(Join-Path $LocalRoot 'php'); Probe=$Php },
    @{ Name='mariadb'; Archive=$MariaPackage.archive; Url=$MariaPackage.url; Hash=$MariaPackage.sha256; Target=$LocalRoot; Probe=(Join-Path $MariaRoot 'bin\mariadbd.exe') },
    @{ Name='wordpress'; Archive='wordpress-7.1.5.zip'; Url='https://wordpress.org/wordpress-7.1.5.zip'; Hash='cd44160a3fcce179fe170331132fcfc05e84e2f9284e2aad38df2aea6edaeab1'; Target=$LocalRoot; Probe=(Join-Path $WebRoot 'wp-includes\version.php') }
)
foreach ($package in $packages) {
    if (Test-Path $package.Probe) { continue }
    $archiveName = if ($package.Archive) { $package.Archive } else { "$($package.Name).zip" }
    $archive = Join-Path $LocalRoot "downloads\$archiveName"
    if (!(Test-Path $archive)) { Invoke-WebRequest -UseBasicParsing $package.Url -OutFile $archive }
    if ((Get-FileHash $archive -Algorithm SHA256).Hash -ne $package.Hash) { throw "Checksum mismatch: $($package.Name)" }
    Expand-Archive -LiteralPath $archive -DestinationPath $package.Target
}
& $Php -v
if ($LASTEXITCODE -ne 0) { throw 'PHP cannot run. Check Microsoft Visual C++ 2015-2022 x64 runtime.' }
$credentialPath = Join-Path $LocalRoot 'credentials.json'
if (!(Test-Path $credentialPath)) {
    if (Test-Path (Join-Path $LocalRoot 'data\mysql')) { throw 'Database already exists without credentials; refusing to overwrite it.' }
    function New-Secret {
        $bytes = New-Object byte[] 32
        $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
        try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
        return ([BitConverter]::ToString($bytes)).Replace('-','').ToLowerInvariant()
    }
    $creds = [ordered]@{ admin_user='offside_local_admin'; admin_password=(New-Secret); admin_email='admin@offside.invalid'; db_name='offside_local'; db_user='offside_local'; db_password=(New-Secret); db_root_password=(New-Secret); salts=@{} }
    foreach ($key in @('AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT')) { $creds.salts[$key] = New-Secret }
    Write-Utf8 $credentialPath ($creds | ConvertTo-Json -Depth 4)
}
# Restrict inherited access to the current Windows account and SYSTEM.
$identity = [Security.Principal.WindowsIdentity]::GetCurrent().User
$acl = Get-Acl -LiteralPath $LocalRoot
$acl.SetAccessRuleProtection($true, $false)
foreach ($existing in @($acl.Access)) { $acl.RemoveAccessRuleSpecific($existing) }
foreach ($sid in @($identity, (New-Object Security.Principal.SecurityIdentifier('S-1-5-18')))) {
    $rule = New-Object Security.AccessControl.FileSystemAccessRule($sid, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')
    $acl.AddAccessRule($rule)
}
if ($PSVersionTable.PSVersion.Major -lt 6) {
    # Windows PowerShell Set-Acl may request SACL privilege unnecessarily.
    (Get-Item -LiteralPath $LocalRoot).SetAccessControl($acl)
} else {
    Set-Acl -LiteralPath $LocalRoot -AclObject $acl
}
$localUnix = $LocalRoot.Replace('\','/')
$mariaUnix = $MariaRoot.Replace('\','/')
Write-Utf8 (Join-Path $LocalRoot 'php.ini') @"
extension_dir="$localUnix/php/ext"
extension=mysqli
extension=pdo_mysql
extension=mbstring
extension=intl
extension=openssl
extension=curl
extension=fileinfo
extension=gd
extension=zip
date.timezone=Europe/Kyiv
default_charset=UTF-8
memory_limit=256M
upload_max_filesize=32M
post_max_size=40M
max_execution_time=60
display_errors=Off
log_errors=On
error_log="$localUnix/logs/php-errors.log"
session.save_path="$localUnix/sessions"
sendmail_path="php -r exit(0);"
"@
Write-Utf8 (Join-Path $LocalRoot 'mariadb.ini') @"
[mysqld]
basedir=$mariaUnix
datadir=$localUnix/data
bind-address=127.0.0.1
port=3307
skip-name-resolve
character-set-server=utf8mb4
collation-server=utf8mb4_unicode_ci
innodb-buffer-pool-size=64M
max-connections=20
log-error=$localUnix/logs/mariadb.log
pid-file=$localUnix/run/mariadb.pid
"@
$c = Get-Content -LiteralPath $credentialPath -Raw | ConvertFrom-Json
Write-Utf8 (Join-Path $LocalRoot 'db-admin.ini') @"
[client]
host=127.0.0.1
port=3307
user=root
password=$($c.db_root_password)
protocol=tcp
"@
if (!(Test-Path (Join-Path $LocalRoot 'data\mysql'))) {
    Write-Utf8 (Join-Path $LocalRoot 'bootstrap.sql') @"
ALTER USER 'root'@'localhost' IDENTIFIED BY '$($c.db_root_password)';
ALTER USER IF EXISTS 'root'@'127.0.0.1' IDENTIFIED BY '$($c.db_root_password)';
ALTER USER IF EXISTS 'root'@'::1' IDENTIFIED BY '$($c.db_root_password)';
DELETE FROM mysql.global_priv WHERE User='root' AND Host NOT IN ('localhost','127.0.0.1','::1');
FLUSH PRIVILEGES;
CREATE DATABASE IF NOT EXISTS offside_local CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'offside_local'@'127.0.0.1' IDENTIFIED BY '$($c.db_password)';
GRANT ALL PRIVILEGES ON offside_local.* TO 'offside_local'@'127.0.0.1';
DROP USER IF EXISTS ''@'localhost';
"@
    & (Join-Path $MariaRoot 'bin\mariadb-install-db.exe') "--datadir=$LocalRoot\data" --port=3307
    if ($LASTEXITCODE -ne 0) { throw 'MariaDB initialization failed. Existing files have been preserved.' }
}
if (!(Test-Path (Join-Path $WebRoot 'wp-config.php'))) {
    Copy-Item (Join-Path $PSScriptRoot 'wp-config-local.php') (Join-Path $WebRoot 'wp-config.php')
}
New-Item -ItemType Directory -Force (Join-Path $WebRoot 'wp-content\mu-plugins') | Out-Null
Copy-Item (Join-Path $PSScriptRoot 'local-guard.php') (Join-Path $WebRoot 'wp-content\mu-plugins\offside-local.php') -Force
& "$PSScriptRoot\start.ps1"
