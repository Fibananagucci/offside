<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$local = dirname( __DIR__ ) . '/.local';
$c = json_decode( file_get_contents( $local . '/credentials.json' ), true, 512, JSON_THROW_ON_ERROR );
$db = new mysqli( '127.0.0.1', $c['db_user'], $c['db_password'], $c['db_name'], 3307 );
try {
    $unsafe = new mysqli( '127.0.0.1', 'root', '', '', 3307 );
    $unsafe->close();
    throw new RuntimeException( 'Root unexpectedly accepts an empty password.' );
} catch ( mysqli_sql_exception $expected ) {
    if ( $expected->getCode() !== 1045 ) { throw $expected; }
}
$admin = new mysqli( '127.0.0.1', 'root', $c['db_root_password'], '', 3307 );
$accounts = $admin->query( "SELECT COUNT(*) FROM mysql.global_priv WHERE User='root' AND (JSON_VALUE(Priv, '$.authentication_string') IS NULL OR JSON_VALUE(Priv, '$.authentication_string')='')" )->fetch_row()[0];
if ( (int) $accounts !== 0 ) { throw new RuntimeException( 'Unsecured root account remains.' ); }
$admin->close();
$db->set_charset( 'utf8mb4' );
$db->begin_transaction();
$key = 'offside_check_' . bin2hex( random_bytes( 8 ) );
$value = 'local-only';
try {
    $stmt = $db->prepare( 'INSERT INTO offside_options (option_name, option_value, autoload) VALUES (?, ?, \'off\')' );
    $stmt->bind_param( 'ss', $key, $value );
    $stmt->execute();
    $stmt = $db->prepare( 'SELECT option_value FROM offside_options WHERE option_name=?' );
    $stmt->bind_param( 's', $key );
    $stmt->execute();
    if ( $stmt->get_result()->fetch_row()[0] !== $value ) { throw new RuntimeException( 'Database write/read failed.' ); }
} finally { $db->rollback(); }
$stmt->execute();
if ( $stmt->get_result()->num_rows !== 0 ) { throw new RuntimeException( 'Rollback failed.' ); }
require __DIR__ . '/load-local-wordpress.php';
if ( get_option( 'stylesheet' ) !== 'offside' || ! in_array( 'offside-core/offside-core.php', get_option( 'active_plugins' ), true ) ) { throw new RuntimeException( 'Theme/plugin not active.' ); }
if ( (int) get_option( 'blog_public' ) !== 0 ) { throw new RuntimeException( 'Local indexing setting incorrect.' ); }
if ( wp_mail( 'nobody@example.invalid', 'Local check', 'Synthetic test only' ) !== true ) { throw new RuntimeException( 'Local mail guard failed.' ); }
printf( "PASS: MariaDB %s read/write/rollback; theme, plugin, noindex and mail guard active\n", $db->server_info );
