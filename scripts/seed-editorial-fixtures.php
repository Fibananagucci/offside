<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
$local = dirname( __DIR__ ) . '/.local';
if ( ! offside_wf_enabled() ) { throw new RuntimeException( 'Set up editorial roles first.' ); }
$path = $local . '/editorial-fixtures.json';
if ( file_exists( $path ) && ( $argv[1] ?? '' ) !== '--new-run' ) { echo "Existing editorial fixtures preserved.\n"; return; }
$accounts = json_decode( file_get_contents( $local . '/editorial-accounts.json' ), true );
$content = json_decode( file_get_contents( $local . '/content-fixtures.json' ), true );
$run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) );
$fixture = offside_wf_internal( function () use ( $run, $accounts, $content ) {
    $topics = array();
    foreach ( array( 'old_uk', 'new_uk', 'old_en' ) as $key ) {
        $term = wp_insert_term( 'WF TEST ' . $key . ' ' . $run, 'investigation_topic', array( 'slug' => 'wf-' . $key . '-' . $run ) );
        if ( is_wp_error( $term ) ) { throw new RuntimeException( $term->get_error_message() ); }
        $topics[ $key ] = $term['term_id'];
        pll_set_term_language( $term['term_id'], str_ends_with( $key, 'en' ) ? 'en' : 'uk' );
    }
    pll_save_term_translations( array( 'uk' => $topics['old_uk'], 'en' => $topics['old_en'] ) );
    $posts = array();
    foreach ( array( 'uk', 'en', 'foreign' ) as $key ) {
        $lang = $key === 'en' ? 'en' : 'uk';
        $id = wp_insert_post( array( 'post_type' => 'investigation', 'post_status' => 'draft', 'post_title' => 'WF OLD TITLE ' . strtoupper( $key ) . ' ' . $run, 'post_name' => 'wf-' . $key . '-' . $run, 'post_content' => '<!-- wp:paragraph --><p>WF_OLD_BODY_' . strtoupper( $key ) . '</p><!-- /wp:paragraph -->', 'post_excerpt' => 'WF_OLD_LEAD_' . strtoupper( $key ), 'post_author' => $accounts[ $key === 'foreign' ? 'journalist_other' : 'journalist' ]['id'], 'post_date' => '2026-11-05 10:00:00', 'meta_input' => array( '_offside_fixture' => 'editorial-v1', '_offside_key_findings' => 'WF_OLD_FINDINGS_' . strtoupper( $key ), '_offside_corrections' => 'WF_OLD_CORRECTIONS_' . strtoupper( $key ), '_offside_updated_date' => '2026-11-05' ) ), true );
        if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
        pll_set_post_language( $id, $lang );
        wp_set_object_terms( $id, array( $topics[ 'old_' . $lang ] ), 'investigation_topic' );
        set_post_thumbnail( $id, $content['media'][ $lang ] );
        update_post_meta( $id, '_offside_related_ids', array( $content['posts'][ $lang === 'uk' ? 'c_uk' : 'd_en' ] ) );
        $posts[ $key ] = $id;
    }
    pll_save_post_translations( array( 'uk' => $posts['uk'], 'en' => $posts['en'] ) );
    return array( 'run' => $run, 'posts' => $posts, 'topics' => $topics, 'media' => $content['media'], 'related_old' => $content['posts']['c_uk'], 'related_new' => $content['posts']['b_uk'] );
} );
file_put_contents( $path, wp_json_encode( $fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo "New marked editorial fixtures created; manifest in .local/editorial-fixtures.json. No existing content reset.\n";
