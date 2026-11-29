<?php
// Template contains no secrets. Copied to ignored .local/wordpress/wp-config.php.
$offside = json_decode( file_get_contents( dirname( __DIR__ ) . '/credentials.json' ), true, 512, JSON_THROW_ON_ERROR );
define( 'DB_NAME', $offside['db_name'] );
define( 'DB_USER', $offside['db_user'] );
define( 'DB_PASSWORD', $offside['db_password'] );
define( 'DB_HOST', '127.0.0.1:3307' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
foreach ( $offside['salts'] as $key => $value ) { define( $key, $value ); }
unset( $offside, $key, $value );
$table_prefix = 'offside_';
define( 'WP_HOME', 'http://127.0.0.1:8080' );
define( 'WP_SITEURL', 'http://127.0.0.1:8080' );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', dirname( __DIR__ ) . '/logs/wordpress-debug.log' );
define( 'DISALLOW_FILE_EDIT', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'DISABLE_WP_CRON', true );
define( 'OFFSIDE_MEDIA_ROOT', dirname( __DIR__ ) . '/private-media' );
define( 'OFFSIDE_MEDIA_PYTHON', dirname( __DIR__ ) . '/media-tools/Scripts/python.exe' );
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once ABSPATH . 'wp-settings.php';
