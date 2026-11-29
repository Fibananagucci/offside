<?php
/** CLI only; install once, preserve existing content on every later start. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$local = dirname( __DIR__ ) . '/.local';
$credentials = json_decode( file_get_contents( $local . '/credentials.json' ), true, 512, JSON_THROW_ON_ERROR );
if ( getenv( 'OFFSIDE_CONTAINER_DEMO' ) === '1' ) {
    require_once dirname( __DIR__ ) . '/container/context.php';
    offside_container_origin();
    if ( $credentials['db_user'] !== 'offside_demo' || $credentials['db_name'] !== 'offside_demo' ) { throw new RuntimeException( 'Docker demo database identity required.' ); }
    $db = new mysqli( 'database', 'offside_demo', file_get_contents( '/run/offside-app/password' ), 'offside_demo', 3306 );
} else {
    $db = new mysqli( '127.0.0.1', $credentials['db_user'], $credentials['db_password'], $credentials['db_name'], 3307 );
}
$db->query( 'SELECT 1' );
$db->close();
define( 'WP_INSTALLING', true );
require __DIR__ . '/load-local-wordpress.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
if ( ! is_blog_installed() ) {
    $result = wp_install( 'Offside Local', $credentials['admin_user'], $credentials['admin_email'], false, '', $credentials['admin_password'], 'en_US' );
    if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
    update_option( 'blogdescription', 'Local development - synthetic test content only' );
    update_option( 'timezone_string', 'Europe/Kyiv' );
    update_option( 'default_comment_status', 'closed' );
    update_option( 'default_ping_status', 'closed' );
    update_option( 'permalink_structure', '/%postname%/' );
    // Only remove installation fixtures from this newly created database.
    foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'any', 'numberposts' => -1 ) ) as $post ) { wp_delete_post( $post->ID, true ); }
    wp_insert_post( array( 'post_title' => 'Offside: local test / локальний тест', 'post_content' => '<!-- wp:paragraph --><p>This is synthetic test content for local development. Це тестовий матеріал без реальних даних розслідувань.</p><!-- /wp:paragraph -->', 'post_status' => 'publish', 'post_type' => 'post' ), true );
    switch_theme( 'offside' );
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $activation = activate_plugin( 'offside-core/offside-core.php' );
    if ( is_wp_error( $activation ) ) { throw new RuntimeException( $activation->get_error_message() ); }
    flush_rewrite_rules( false );
    echo "WordPress installed with synthetic content.\n";
}
echo 'Database connected; WordPress ' . get_bloginfo( 'version' ) . '; theme ' . get_option( 'stylesheet' ) . "; no credentials printed.\n";
