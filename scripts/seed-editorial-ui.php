<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
$local = dirname( __DIR__ ) . '/.local'; $path = $local . '/editorial-ui-fixtures.json';
if ( is_file( $path ) && ( $argv[1] ?? '' ) !== '--new-run' ) { echo "Existing UI fixtures preserved.\n"; return; }
$accounts = json_decode( file_get_contents( $local . '/editorial-accounts.json' ), true );
$run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) );
wp_set_current_user( $accounts['journalist']['id'] );
$ui = array( 'run' => $run, 'posts' => array() );
foreach ( array( 'uk', 'en' ) as $lang ) {
    $id = wp_insert_post( array( 'post_type' => 'investigation', 'post_status' => 'draft', 'post_author' => get_current_user_id(), 'post_title' => 'UI QA OLD ' . $lang . ' ' . $run, 'post_content' => '<!-- wp:paragraph --><p>UI_QA_OLD_BODY_' . $lang . '</p><!-- /wp:paragraph --><!-- wp:table --><figure class="wp-block-table"><table class="has-fixed-layout"><tbody><tr><td>OLD A</td><td>OLD B</td></tr></tbody></table></figure><!-- /wp:table -->', 'post_excerpt' => 'UI_QA_OLD_LEAD_' . $lang, 'post_date' => '2026-11-01 10:00:00', 'meta_input' => array( '_offside_fixture' => 'editorial-ui-v1', '_offside_key_findings' => 'UI_QA_OLD_FINDING_' . $lang, '_offside_corrections' => 'UI_QA_OLD_CORRECTION_' . $lang ) ), true );
    if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
    pll_set_post_language( $id, $lang ); $ui['posts'][ $lang ] = $id;
}
pll_save_post_translations( $ui['posts'] );
$upload = wp_upload_dir(); wp_mkdir_p( $upload['path'] ); $file = $upload['path'] . '/ui-crop-' . $run . '.png';
$image = imagecreatetruecolor( 1200, 800 ); imagefill( $image, 0, 0, imagecolorallocate( $image, 30, 90, 150 ) ); imagefilledrectangle( $image, 0, 0, 599, 399, imagecolorallocate( $image, 200, 70, 35 ) ); imagestring( $image, 5, 30, 30, 'SYNTHETIC UI CROP TEST', imagecolorallocate( $image, 255, 255, 255 ) ); imagepng( $image, $file ); imagedestroy( $image );
$media = wp_insert_attachment( array( 'post_author' => get_current_user_id(), 'post_title' => 'UI QA private crop ' . $run, 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), $file, $ui['posts']['uk'], true );
if ( is_wp_error( $media ) ) { throw new RuntimeException( $media->get_error_message() ); }
wp_update_attachment_metadata( $media, wp_generate_attachment_metadata( $media, $file ) ); pll_set_post_language( $media, 'uk' ); set_post_thumbnail( $ui['posts']['uk'], $media );
$ui['media'] = $media;
file_put_contents( $path, wp_json_encode( $ui, JSON_PRETTY_PRINT ) ); echo "New isolated synthetic UI fixtures prepared. No existing material changed.\n";
