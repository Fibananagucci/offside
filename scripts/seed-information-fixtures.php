<?php
/** Add isolated local layout/navigation fixtures; never reset existing pages. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true ); require __DIR__ . '/load-local-wordpress.php';
$local = dirname( __DIR__ ) . '/.local'; $path = $local . '/information-pages-fixtures.json';
if ( is_file( $path ) ) { echo "Existing information-page fixtures preserved.\n"; return; }
$admins = get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) ); wp_set_current_user( $admins[0] );
$run = gmdate( 'YmdHis' ); $fixture = array( 'run' => $run, 'posts' => array() );
foreach ( array( 'uk', 'en', 'only_uk' ) as $key ) {
    $lang = $key === 'en' ? 'en' : 'uk';
    $title = $lang === 'uk' ? 'ТЕСТ: довгий заголовок інформаційної сторінки для перевірки читабельності, перенесення тексту та мовної навігації' : 'TEST: a long information page heading to check reading width, text wrapping and language navigation';
    $url = 'https://example.invalid/' . str_repeat( 'unbrokensyntheticpath', 25 );
    $content = '<!-- wp:paragraph --><p>SYNTHETIC INFORMATION PAGE QA ' . $key . '</p><!-- /wp:paragraph -->';
    $content .= '<!-- wp:heading --><h2 class="wp-block-heading">' . ( $lang === 'uk' ? 'Довге посилання та читабельність' : 'Long link and readability' ) . '</h2><!-- /wp:heading -->';
    $content .= '<!-- wp:paragraph --><p><a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a></p><!-- /wp:paragraph -->';
    $content .= '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>SYNTHETIC LIST ITEM A</li><!-- /wp:list-item --><!-- wp:list-item --><li>SYNTHETIC LIST ITEM B</li><!-- /wp:list-item --></ul><!-- /wp:list -->';
    $id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => $key === 'en' ? 'draft' : 'publish', 'post_title' => $title . ' ' . $run . ' ' . $key, 'post_name' => 'information-qa-' . $key . '-' . $run, 'post_content' => $content, 'meta_input' => array( '_offside_fixture' => 'information-pages-v1' ) ), true );
    if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
    pll_set_post_language( $id, $lang ); $fixture['posts'][ $key ] = $id;
}
pll_save_post_translations( array( 'uk' => $fixture['posts']['uk'], 'en' => $fixture['posts']['en'] ) );
file_put_contents( $path, wp_json_encode( $fixture, JSON_PRETTY_PRINT ) );
echo 'Synthetic information-page fixture IDs: ' . implode( ', ', $fixture['posts'] ) . ". Existing pages untouched.\n";
