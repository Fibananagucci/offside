<?php
/** Fresh, local demo installation. No existing site or user database is overwritten. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
set_exception_handler( function ( $error ) { fwrite( STDERR, $error->getMessage() . PHP_EOL ); exit( 1 ); } );
$root = dirname( __DIR__ ); $local = $root . '/.local'; $phase = $argv[1] ?? '';
$marker = json_decode( file_get_contents( $local . '/demo-installing.json' ), true, 512, JSON_THROW_ON_ERROR );
if ( ( $marker['root'] ?? '' ) !== wp_normalize_path( $root ) || isset( $offside_restore ) ||
    ( defined( 'OFFSIDE_CONTAINER_DEMO' ) && OFFSIDE_CONTAINER_DEMO ? ! offside_container_database_matches() :
        realpath( $wpdb->get_var( 'SELECT @@datadir' ) ) !== realpath( $local . '/data' ) ) || get_option( 'blog_public' ) ) {
    throw new RuntimeException( 'Fresh local demo identity required.' );
}
$raw = file_get_contents( $root . '/demo/data.json' );
$data = json_decode( str_replace( '{{DEMO_ORIGIN}}', home_url(), $raw ), true, 512, JSON_THROW_ON_ERROR );
if ( $data['format'] !== 'offside-demo-v1' || count( $data['accounts'] ) !== 4 || count( $data['investigations'] ) !== 27 || count( $data['pages'] ) !== 10 ) {
    throw new RuntimeException( 'Unexpected demo package.' );
}
function demo_ok( $value ) { if ( is_wp_error( $value ) ) { throw new RuntimeException( $value->get_error_message() ); } return $value; }
function demo_json( $path, $value ) { if ( file_put_contents( $path, wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) ) === false ) { throw new RuntimeException( 'Cannot write private demo state.' ); } }
if ( $phase === 'accounts' ) {
    $users = get_users();
    if ( count( $users ) !== 1 || ! in_array( 'administrator', $users[0]->roles, true ) ||
        (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('investigation','offside_change','page','attachment')" ) !== 0 ) {
        throw new RuntimeException( 'Account creation is only permitted on the new empty demo.' );
    }
    offside_wf_install_roles(); update_option( 'offside_workflow_enabled', true, false );
    $credentials = json_decode( file_get_contents( $local . '/credentials.json' ), true, 512, JSON_THROW_ON_ERROR );
    $accounts = array();
    foreach ( $data['accounts'] as $row ) {
        if ( $row['key'] === 'admin' ) {
            if ( $users[0]->user_login !== $credentials['admin_user'] ) { throw new RuntimeException( 'New administrator mismatch.' ); }
            $id = $users[0]->ID; $password = $credentials['admin_password'];
            demo_ok( wp_update_user( array( 'ID' => $id, 'display_name' => $row['name'] ) ) );
        } else {
            if ( username_exists( $row['login'] ) ) { throw new RuntimeException( 'Demo login already exists.' ); }
            $password = wp_generate_password( 28, false );
            $id = demo_ok( wp_insert_user( array( 'user_login' => $row['login'], 'user_pass' => $password,
                'role' => $row['role'], 'display_name' => $row['name'], 'user_email' => $row['login'] . '@offside.invalid' ) ) );
        }
        $accounts[ $row['key'] ] = array( 'id' => $id, 'login' => get_userdata( $id )->user_login, 'password' => $password, 'role' => $row['role'] );
        demo_json( $local . '/demo-accounts.json', $accounts );
    }
    // New per-installation key: no factors or server secrets are copied from the source laptop.
    $keydir = $local . '/mfa-key';
    if ( is_dir( $keydir ) || defined( 'WP2FA_ENCRYPT_KEY' ) ) { throw new RuntimeException( 'Existing MFA key state requires review.' ); }
    wp_mkdir_p( $keydir ); $key = bin2hex( random_bytes( 32 ) );
    if ( file_put_contents( $keydir . '/encryption.key', $key ) === false ) { throw new RuntimeException( 'Cannot write new private key.' ); }
    $cfg = $local . '/wordpress/wp-config.php'; $config = file_get_contents( $cfg ); $anchor = "if ( ! defined( 'ABSPATH' ) )";
    if ( substr_count( $config, $anchor ) !== 1 ) { throw new RuntimeException( 'Unexpected fresh WordPress configuration.' ); }
    $loader = "require_once dirname( __DIR__, 2 ) . '/scripts/mfa-key-bootstrap.php';\n" .
        "offside_load_mfa_key( dirname( __DIR__ ) . '/mfa-key/encryption.key', '" . hash( 'sha256', $key ) . "' );\n";
    file_put_contents( $cfg, str_replace( $anchor, $loader . $anchor, $config ) ); unset( $key );
    echo "Created exactly four fresh accounts; passwords are stored only in .local/demo-accounts.json.\n"; exit;
}
$accounts = json_decode( file_get_contents( $local . '/demo-accounts.json' ), true, 512, JSON_THROW_ON_ERROR );
if ( count( get_users() ) !== 4 || count( $accounts ) !== 4 ) { throw new RuntimeException( 'Expected exactly four demo accounts.' ); }
if ( $phase === 'activate-mfa' ) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    demo_ok( activate_plugin( 'wp-2fa/wp-2fa.php' ) );
    echo "WP 2FA available for voluntary setup.\n"; exit;
}
if ( $phase !== 'content' || ( get_option( 'offside_mfa_policy' )['mode'] ?? '' ) !== 'optional-demo' ) { throw new RuntimeException( 'Expected optional MFA and explicit content phase.' ); }
foreach ( $accounts as $account ) { if ( get_user_meta( $account['id'], 'wp_2fa_enabled_methods', true ) ) { throw new RuntimeException( 'Fresh demo must have no enrolled factors.' ); } }
if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('investigation','offside_change','page','attachment')" ) ) { throw new RuntimeException( 'Demo content already exists; no overwrite.' ); }
require_once ABSPATH . 'wp-admin/includes/image.php';
offside_wf_lock();
foreach ( $wpdb->get_results( "SELECT ID,post_title FROM {$wpdb->posts} WHERE post_type='post'" ) as $post ) {
    if ( $post->post_title !== 'Offside: local test / локальний тест' ) { throw new RuntimeException( 'Unexpected existing content.' ); }
    wp_delete_post( $post->ID, true );
}
$reserved = array_merge( array_column( $data['investigations'], 'id' ), array_column( $data['pages'], 'id' ), array_column( $data['media'], 'id' ) );
foreach ( $reserved as $id ) { if ( get_post( $id ) ) { throw new RuntimeException( 'Reserved demo ID already exists.' ); } }
// Keep automatically created revision IDs above all explicitly imported public IDs.
$reservation = demo_ok( wp_insert_post( array( 'import_id' => max( $reserved ) + 100, 'post_type' => 'post', 'post_status' => 'auto-draft', 'post_title' => 'Offside demo import reservation' ) ) );
wp_set_current_user( $accounts['editor']['id'] ); $topicmap = array();
foreach ( $data['topics'] as $row ) {
    $term = demo_ok( wp_insert_term( $row['name'], 'investigation_topic', array( 'slug' => $row['slug'], 'description' => $row['description'] ) ) );
    $topicmap[ $row['id'] ] = (int) $term['term_id']; pll_set_term_language( $term['term_id'], $row['language'] );
}
foreach ( $data['topics'] as $row ) { $group = array(); foreach ( $row['translations'] as $lang => $id ) { $group[ $lang ] = $topicmap[ $id ]; } pll_save_term_translations( $group ); }
wp_set_current_user( $accounts['journalist']['id'] );
foreach ( $data['media'] as $row ) {
    $asset = realpath( $root . '/demo/' . $row['asset'] ); $assetroot = realpath( $root . '/demo/assets' );
    if ( ! $asset || ! str_starts_with( wp_normalize_path( $asset ), wp_normalize_path( $assetroot ) . '/' ) || hash_file( 'sha256', $asset ) !== $row['sha256'] ||
        str_contains( $row['relative'], '..' ) || str_contains( $row['relative'], ':' ) || str_starts_with( $row['relative'], '/' ) ) { throw new RuntimeException( 'Invalid demo asset.' ); }
    $target = wp_upload_dir()['basedir'] . '/' . $row['relative'];
    wp_mkdir_p( dirname( $target ) ); if ( file_exists( $target ) || ! copy( $asset, $target ) ) { throw new RuntimeException( 'Cannot import fresh demo media.' ); }
    $id = demo_ok( wp_insert_attachment( array( 'import_id' => $row['id'], 'post_title' => $row['title'], 'post_excerpt' => $row['caption'],
        'post_mime_type' => $row['mime'], 'post_author' => $accounts['journalist']['id'], 'post_status' => 'inherit' ), $target ) );
    if ( $id !== $row['id'] ) { throw new RuntimeException( 'Attachment ID mismatch.' ); }
    wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $target ) );
    update_post_meta( $id, '_wp_attachment_image_alt', $row['alt'] ); pll_set_post_language( $id, $row['language'] );
    demo_ok( offside_clean_prepare( $target ) );
}
$all = array_merge( $data['investigations'], $data['pages'] );
foreach ( $all as $row ) {
    $page = in_array( $row['id'], array_column( $data['pages'], 'id' ), true );
    wp_set_current_user( $accounts[ $page ? 'admin' : 'journalist' ]['id'] );
    $args = $row['core'] + array( 'import_id' => $row['id'], 'post_type' => $page ? 'page' : 'investigation', 'post_status' => 'draft',
        'post_author' => $accounts[ $page ? 'admin' : 'journalist' ]['id'], 'comment_status' => 'closed', 'ping_status' => 'closed', 'meta_input' => array( '_offside_demo_package' => 'v1' ) );
    $id = offside_wf_internal( static fn () => demo_ok( wp_insert_post( wp_slash( $args ), true ) ) );
    if ( $id !== $row['id'] ) { throw new RuntimeException( 'Public post ID mismatch.' ); }
    pll_set_post_language( $id, $row['language'] );
    offside_wf_internal( function () use ( $id, $row ) { foreach ( $row['meta'] as $key => $values ) { foreach ( $values as $value ) { add_post_meta( $id, $key, wp_slash( $value ) ); } } } );
    if ( ! $page ) { demo_ok( wp_set_object_terms( $id, array_map( static fn ( $id ) => $GLOBALS['topicmap'][ $id ], $row['topics'] ), 'investigation_topic' ) ); }
}
foreach ( $all as $row ) { pll_save_post_translations( $row['translations'] ); }
function demo_publish( $id, $change = false ) {
    global $accounts;
    foreach ( array( array( 'journalist', 'submit' ), array( 'editor', 'ready' ), array( 'publisher', 'approve' ), array( 'publisher', 'publish' ) ) as [ $role, $action ] ) {
        wp_set_current_user( $accounts[ $role ]['id'] ); $GLOBALS['post'] = get_post( $id ); setup_postdata( $GLOBALS['post'] );
        demo_ok( offside_wf_action( $id, $action ) );
    }
}
foreach ( $data['investigations'] as $row ) { demo_publish( $row['id'] ); }
// Resolve the complete related-story graph through normal separate editorial changes.
foreach ( $data['investigations'] as $row ) {
    wp_set_current_user( $accounts['publisher']['id'] ); $change = demo_ok( offside_wf_start_change( $row['id'] ) );
    demo_publish( $change['id'], true );
}
wp_set_current_user( $accounts['admin']['id'] );
foreach ( $data['pages'] as $row ) { demo_ok( wp_update_post( array( 'ID' => $row['id'], 'post_status' => 'publish' ), true ) ); }
foreach ( $data['options'] as $key => $value ) { offside_wf_internal( static function () use ( $key, $value ) { update_option( $key, $value, false ); } ); }
update_option( 'blogname', 'Offside Demo' ); update_option( 'offside_design_demo_enabled', true, false );
offside_service_register_rewrites(); flush_rewrite_rules( false ); wp_delete_post( $reservation, true );
$html = '<!doctype html><html lang="uk"><meta charset="utf-8"><title>Offside — демодоступи</title><style>body{font:17px system-ui;max-width:1000px;margin:40px auto;padding:20px}td,th{padding:12px;border:1px solid #ccc;text-align:left}table{border-collapse:collapse}code{user-select:all}</style><h1>Offside — 4 демоакаунти</h1><p><a href="' . esc_url( home_url() ) . '">Сайт</a> · <a href="' . esc_url( admin_url() ) . '">Вхід до CMS</a></p><p>Двофакторка спочатку не підключена. За бажанням: Профіль → Configure 2FA.</p><table><tr><th>Роль</th><th>Логін</th><th>Пароль</th></tr>';
foreach ( $accounts as $role => $account ) { $html .= '<tr><td>' . esc_html( $role ) . '</td><td><code>' . esc_html( $account['login'] ) . '</code></td><td><code>' . esc_html( $account['password'] ) . '</code></td></tr>'; }
file_put_contents( $local . '/demo-access.html', $html . '</table><p>Цей файл з доступами зберігається лише на вашому комп’ютері та не входить до Git.</p></html>' );
demo_json( $local . '/demo-installed.json', array( 'format' => 'offside-demo-v1', 'data_sha256' => hash( 'sha256', $raw ), 'accounts' => 4, 'investigations' => 27, 'pages' => 10, 'mfa' => 'optional', 'installed_utc' => gmdate( 'c' ) ) );
echo "Imported 27 demo investigations, 10 service pages, and their clean assets with the editorial workflow.\n";
