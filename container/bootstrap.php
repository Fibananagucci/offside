<?php
/** Install once in named Docker volumes. Never import the owner's working database. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
require_once __DIR__ . '/context.php';
$origin = offside_container_origin();
$root = dirname( __DIR__ ); $local = $root . '/.local';
umask( 0077 );
set_exception_handler( static function ( $error ) {
    // Details may contain SQL or credentials. Keep diagnostics in the private app volume.
    $log = dirname( __DIR__ ) . '/.local/logs/container-bootstrap.log';
    @file_put_contents( $log, (string) $error . PHP_EOL, FILE_APPEND );
    fwrite( STDERR, "Demo startup stopped; existing volumes preserved. Inspect .local/logs/container-bootstrap.log inside the app volume.\n" );
    exit( 1 );
} );
function container_json( string $path, array $value ): void {
    if ( file_put_contents( $path, json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) ) === false ) {
        throw new RuntimeException( 'Cannot save private demo state.' );
    }
}
function container_copy( string $source, string $target ): void {
    if ( is_link( $source ) || is_link( $target ) ) { throw new RuntimeException( 'Unexpected linked runtime path.' ); }
    if ( is_dir( $source ) ) {
        if ( ! is_dir( $target ) && ! mkdir( $target, 0700, true ) ) { throw new RuntimeException( 'Cannot create runtime directory.' ); }
        foreach ( new DirectoryIterator( $source ) as $item ) {
            if ( ! $item->isDot() ) { container_copy( $item->getPathname(), $target . '/' . $item->getFilename() ); }
        }
    } else {
        if ( ! is_dir( dirname( $target ) ) && ! mkdir( dirname( $target ), 0700, true ) ) { throw new RuntimeException( 'Cannot create runtime parent.' ); }
        if ( ! copy( $source, $target ) ) { throw new RuntimeException( 'Cannot copy runtime source.' ); }
    }
}
function container_phase( string $script, string ...$arguments ): void {
    $pipes = array();
    $process = proc_open( array_merge( array( PHP_BINARY, dirname( __DIR__ ) . '/scripts/' . $script ), $arguments ),
        array( 0 => array( 'pipe', 'r' ), 1 => STDOUT, 2 => array( 'file', dirname( __DIR__ ) . '/.local/logs/container-phases.log', 'a' ) ), $pipes );
    if ( ! is_resource( $process ) ) { throw new RuntimeException( 'Cannot start setup phase.' ); }
    fclose( $pipes[0] );
    if ( proc_close( $process ) !== 0 ) { throw new RuntimeException( 'Setup phase failed: ' . $script ); }
}
foreach ( array( $local, $local . '/logs', $local . '/run', $local . '/sessions', $local . '/private-media' ) as $directory ) {
    if ( is_link( $directory ) ) { throw new RuntimeException( 'Dedicated app-data volume required.' ); }
    if ( ! is_dir( $directory ) && ! mkdir( $directory, 0700, true ) ) { throw new RuntimeException( 'Cannot create private app directories.' ); }
}
$lock = fopen( $local . '/run/container-bootstrap.lock', 'c' );
if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) { throw new RuntimeException( 'Another demo bootstrap is running.' ); }
if ( is_file( $local . '/restore.json' ) ) { throw new RuntimeException( 'A Windows restore is not a Docker demo.' ); }
$db = new mysqli( 'database', 'offside_demo', file_get_contents( '/run/offside-app/password' ), 'offside_demo', 3306 );
$tables = $db->query( 'SHOW TABLES' )->num_rows;
$done = is_file( $local . '/demo-installed.json' );
$identity = $local . '/container.json';
if ( $done ) {
    $state = json_decode( file_get_contents( $identity ), true, 512, JSON_THROW_ON_ERROR );
    if ( ( $state['origin'] ?? '' ) !== $origin || ! $tables || ! is_file( $local . '/wordpress/wp-config.php' ) || ! is_file( $local . '/mfa-key/encryption.key' ) ) {
        throw new RuntimeException( 'Existing Docker identity, origin or required data do not match. No reset performed.' );
    }
} else {
    if ( $tables || is_file( $identity ) || is_file( $local . '/demo-installing.json' ) || is_file( $local . '/credentials.json' ) || is_dir( $local . '/wordpress' ) ) {
        throw new RuntimeException( 'Existing or interrupted installation preserved; inspect before retrying. No overwrite performed.' );
    }
    require __DIR__ . '/check-package.php';
    container_json( $identity, array( 'format' => 'offside-container-v1', 'origin' => $origin ) );
    container_json( $local . '/demo-installing.json', array( 'root' => $root, 'phase' => 'importing' ) );
    $credentials = array( 'admin_user' => 'offside_local_admin', 'admin_password' => bin2hex( random_bytes( 32 ) ),
        'admin_email' => 'admin@offside.invalid', 'db_name' => 'offside_demo', 'db_user' => 'offside_demo', 'salts' => array() );
    foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $key ) {
        $credentials['salts'][ $key ] = bin2hex( random_bytes( 32 ) );
    }
    container_json( $local . '/credentials.json', $credentials ); unset( $credentials );
    container_copy( '/opt/offside/vendor/wordpress', $local . '/wordpress' );
    container_copy( __DIR__ . '/wp-config-template.php', $local . '/wordpress/wp-config.php' );
}
$db->close();
container_copy( $root . '/wp-content/plugins/offside-core', $local . '/wordpress/wp-content/plugins/offside-core' );
container_copy( $root . '/wp-content/themes/offside', $local . '/wordpress/wp-content/themes/offside' );
container_copy( $root . '/scripts/local-guard.php', $local . '/wordpress/wp-content/mu-plugins/offside-local.php' );
if ( $done ) {
    require $root . '/scripts/load-local-wordpress.php';
    if ( ! offside_container_database_matches() || ! is_blog_installed() ) { throw new RuntimeException( 'Existing demo database identity mismatch.' ); }
    echo "Existing Docker demo preserved: accounts, passwords, content and voluntary MFA choices.\n";
    exit;
}
// No HTTP listener is started until all phases finish successfully.
container_phase( 'bootstrap-wordpress.php' );
foreach ( array( 'activate', 'configure', 'rewrite' ) as $phase ) { container_phase( 'setup-content.php', $phase ); }
container_phase( 'demo-site.php', 'accounts' );
container_phase( 'demo-site.php', 'activate-mfa' );
container_phase( 'configure-mfa-policy.php', 'optional' );
container_phase( 'setup-private-media.php' );
container_phase( 'demo-site.php', 'content' );
if ( ! is_file( $local . '/demo-installed.json' ) ) { throw new RuntimeException( 'Demo import did not complete.' ); }
echo "DEMO READY: " . $origin . "; four accounts. Use docker compose exec app php container/show-access.php for local access details.\n";
