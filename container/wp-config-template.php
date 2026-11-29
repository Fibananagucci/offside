<?php
// Secret-free template copied into the private app-data volume once.
require_once dirname( __DIR__, 2 ) . '/container/context.php';
$origin = offside_container_origin();
$offside = json_decode( file_get_contents( dirname( __DIR__ ) . '/credentials.json' ), true, 512, JSON_THROW_ON_ERROR );
define( 'OFFSIDE_CONTAINER_DEMO', true );
define( 'DB_NAME', 'offside_demo' );
define( 'DB_USER', 'offside_demo' );
define( 'DB_PASSWORD', file_get_contents( '/run/offside-app/password' ) );
define( 'DB_HOST', 'database:3306' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
foreach ( $offside['salts'] as $key => $value ) { define( $key, $value ); }
unset( $offside, $key, $value );
$table_prefix = 'offside_';
define( 'WP_HOME', $origin );
define( 'WP_SITEURL', $origin );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', dirname( __DIR__ ) . '/logs/wordpress-debug.log' );
define( 'DISALLOW_FILE_EDIT', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'DISABLE_WP_CRON', true );
define( 'OFFSIDE_MEDIA_ROOT', dirname( __DIR__ ) . '/private-media' );
define( 'OFFSIDE_MEDIA_PYTHON', '/usr/local/bin/python3' );
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once ABSPATH . 'wp-settings.php';
