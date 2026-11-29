<?php
/** Explicit synthetic fixtures; never reset existing records on repeated runs. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
require __DIR__ . '/load-local-wordpress.php';
if ( wp_get_environment_type() !== 'local' || ! function_exists( 'pll_set_post_language' ) ) { throw new RuntimeException( 'Configured local Polylang required.' ); }
$manifest_path = dirname( __DIR__ ) . '/.local/content-fixtures.json';
if ( file_exists( $manifest_path ) ) { echo "Existing fixture manifest preserved; no content overwritten.\n"; return; }
$credentials = json_decode( file_get_contents( dirname( __DIR__ ) . '/.local/credentials.json' ), true );
$author = get_user_by( 'login', $credentials['admin_user'] );
wp_set_current_user( $author->ID );
$posts = array();
function offside_fixture_post( $key, $slug, $title, $lang, $status = 'publish', $type = 'investigation' ) {
    global $author;
    if ( get_page_by_path( $slug, OBJECT, $type ) ) { throw new RuntimeException( 'Fixture slug already exists; existing content preserved: ' . $slug ); }
    $post_id = wp_insert_post( array(
        'post_type' => $type, 'post_title' => $title, 'post_name' => $slug,
        'post_status' => $status, 'post_author' => $author->ID,
        'post_date' => $lang === 'uk' ? '2026-11-01 12:00:00' : '2026-11-02 13:00:00',
        'post_excerpt' => $lang === 'uk' ? 'ТЕСТ: короткий вступ українською. Усі дані синтетичні.' : 'TEST: English lead. All content is synthetic.',
        'post_content' => '<!-- wp:paragraph --><p>' . ( $lang === 'uk' ? 'ТЕСТОВИЙ МАТЕРІАЛ. Жодних реальних даних розслідувань або джерел.' : 'TEST CONTENT. No real investigation or source data.' ) . '</p><!-- /wp:paragraph -->',
        'meta_input' => array( '_offside_fixture' => 'content-v1' ),
    ), true );
    if ( is_wp_error( $post_id ) ) { throw new RuntimeException( $post_id->get_error_message() ); }
    pll_set_post_language( $post_id, $lang );
    if ( $type === 'investigation' ) {
        update_post_meta( $post_id, '_offside_key_findings', $lang === 'uk' ? "Тестовий висновок UK\nДругий тестовий висновок" : "Test finding EN\nSecond synthetic finding" );
        update_post_meta( $post_id, '_offside_corrections', $lang === 'uk' ? '2026-11-03: Тестове виправлення UK.' : '2026-11-04: Synthetic correction EN.' );
        update_post_meta( $post_id, '_offside_updated_date', $lang === 'uk' ? '2026-11-03' : '2026-11-04' );
    }
    return $post_id;
}
$definitions = array(
    'a_uk' => array( 'test-a-uk', 'ТЕСТ A — UK опубліковано, EN чернетка', 'uk', 'publish' ),
    'a_en' => array( 'test-a-en', 'TEST A — unpublished English translation', 'en', 'draft' ),
    'b_uk' => array( 'test-b-uk', 'ТЕСТ B — обидві версії опубліковано', 'uk', 'publish' ),
    'b_en' => array( 'test-b-en', 'TEST B — both versions published', 'en', 'publish' ),
    'c_uk' => array( 'test-c-uk', 'ТЕСТ C — тільки українська версія', 'uk', 'publish' ),
    'd_en' => array( 'test-d-en', 'TEST D — English version only', 'en', 'publish' ),
);
foreach ( $definitions as $key => $args ) { $posts[ $key ] = offside_fixture_post( $key, ...$args ); }
wp_update_post( array( 'ID' => $posts['a_en'], 'post_content' => '<!-- wp:paragraph --><p>OFFSIDE_PRIVATE_EN_A_20261106 — SYNTHETIC DRAFT ONLY.</p><!-- /wp:paragraph -->' ) );
pll_save_post_translations( array( 'uk' => $posts['a_uk'], 'en' => $posts['a_en'] ) );
pll_save_post_translations( array( 'uk' => $posts['b_uk'], 'en' => $posts['b_en'] ) );
$pages = array();
$pages['about_uk'] = offside_fixture_post( 'about_uk', 'about', 'ТЕСТ — Про проєкт', 'uk', 'publish', 'page' );
$pages['about_en'] = offside_fixture_post( 'about_en', 'about-en', 'TEST — About the project', 'en', 'publish', 'page' );
$pages['contact_uk'] = offside_fixture_post( 'contact_uk', 'contact', 'ТЕСТ — Контакти', 'uk', 'publish', 'page' );
$pages['contact_en'] = offside_fixture_post( 'contact_en', 'contact-en', 'TEST — Draft contact page', 'en', 'draft', 'page' );
pll_save_post_translations( array( 'uk' => $pages['about_uk'], 'en' => $pages['about_en'] ) );
pll_save_post_translations( array( 'uk' => $pages['contact_uk'], 'en' => $pages['contact_en'] ) );
$topics = array();
foreach ( array( 'uk' => array( 'test-sport-uk', 'ТЕСТ: Спортивне управління' ), 'en' => array( 'test-sport-en', 'TEST: Sports governance' ) ) as $lang => $args ) {
    $term = wp_insert_term( $args[1], 'investigation_topic', array( 'slug' => $args[0] ) );
    if ( is_wp_error( $term ) ) { throw new RuntimeException( $term->get_error_message() ); }
    $topics[ $lang ] = $term['term_id'];
    pll_set_term_language( $term['term_id'], $lang );
}
pll_save_term_translations( $topics );
foreach ( $posts as $key => $id ) { wp_set_object_terms( $id, array( $topics[ pll_get_post_language( $id ) ] ), 'investigation_topic' ); }
update_post_meta( $posts['a_uk'], '_offside_related_ids', array( $posts['b_uk'], $posts['c_uk'] ) );
update_post_meta( $posts['b_uk'], '_offside_related_ids', array( $posts['a_uk'] ) );
update_post_meta( $posts['b_en'], '_offside_related_ids', array( $posts['d_en'] ) );
// Separate language-specific media records, sharing a harmless generated fixture file.
require_once ABSPATH . 'wp-admin/includes/image.php';
$uploads = wp_upload_dir();
$image_path = $uploads['path'] . '/offside-content-test.png';
if ( ! file_exists( $image_path ) ) {
    $image = imagecreatetruecolor( 640, 360 );
    imagefill( $image, 0, 0, imagecolorallocate( $image, 236, 240, 240 ) );
    imagestring( $image, 5, 190, 170, 'OFFSIDE - SYNTHETIC TEST', imagecolorallocate( $image, 35, 70, 75 ) );
    imagepng( $image, $image_path );
}
$media = array();
foreach ( array( 'uk', 'en' ) as $lang ) {
    $id = wp_insert_attachment( array( 'post_title' => 'OFFSIDE TEST ' . strtoupper( $lang ), 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'post_excerpt' => $lang === 'uk' ? 'ТЕСТОВЕ зображення: підпис UK.' : 'TEST image: English caption.', 'meta_input' => array( '_offside_fixture' => 'content-v1' ) ), $image_path, 0, true );
    if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
    pll_set_post_language( $id, $lang );
    update_post_meta( $id, '_wp_attachment_image_alt', $lang === 'uk' ? 'Синтетичне тестове зображення Offside' : 'Synthetic Offside test image' );
    wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $image_path ) );
    $media[ $lang ] = $id;
}
pll_save_post_translations( $media );
foreach ( $posts as $key => $id ) { set_post_thumbnail( $id, $media[ pll_get_post_language( $id ) ] ); }
$manifest = array( 'version' => 1, 'posts' => $posts, 'pages' => $pages, 'topics' => $topics, 'media' => $media, 'created_at' => gmdate( DATE_ATOM ) );
file_put_contents( $manifest_path, wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
echo "Synthetic fixtures created; IDs saved in .local/content-fixtures.json.\n";
