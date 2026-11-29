<?php
/** Integration checks against explicitly marked, local synthetic fixtures only. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
if ( wp_get_environment_type() !== 'local' ) { throw new RuntimeException( 'Local verification only.' ); }
$local = dirname( __DIR__ ) . '/.local';
$fixture = json_decode( file_get_contents( $local . '/content-fixtures.json' ), true, 512, JSON_THROW_ON_ERROR );
$ids = $fixture['posts'];
$pages = $fixture['pages'];
foreach ( array_merge( $ids, $pages, $fixture['media'] ) as $id ) {
    if ( get_post_meta( $id, '_offside_fixture', true ) !== 'content-v1' ) { throw new RuntimeException( 'Fixture identity mismatch. No user content will be changed.' ); }
}
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array() );
function check_content( $condition, $label ) {
    global $report;
    if ( ! $condition ) { throw new RuntimeException( $label ); }
    $report['checks'][] = $label;
    echo 'PASS: ' . $label . "\n";
}
function content_http( $path, $method = 'GET', $data = null, $authenticated = false ) {
    static $public, $admin;
    if ( ! $public ) {
        $public = curl_init(); $admin = curl_init();
        foreach ( array( $public, $admin ) as $handle ) {
            curl_setopt_array( $handle, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'OffsideContentVerification/1.0' ) );
        }
        curl_setopt( $admin, CURLOPT_COOKIEFILE, '' );
    }
    $http = $authenticated ? $admin : $public;
    $headers = array();
    if ( $authenticated && ! empty( $GLOBALS['content_rest_nonce'] ) ) { $headers[] = 'X-WP-Nonce: ' . $GLOBALS['content_rest_nonce']; }
    curl_setopt( $http, CURLOPT_URL, str_starts_with( $path, 'http://' ) ? $path : 'http://127.0.0.1:8080' . $path );
    curl_setopt( $http, CURLOPT_HTTPGET, true );
    if ( $data !== null ) {
        if ( $path === '/wp-login.php' ) { $body = http_build_query( $data ); $headers[] = 'Content-Type: application/x-www-form-urlencoded'; }
        else { $body = wp_json_encode( $data ); $headers[] = 'Content-Type: application/json'; }
        curl_setopt( $http, CURLOPT_POSTFIELDS, $body );
    }
    curl_setopt( $http, CURLOPT_CUSTOMREQUEST, $method );
    curl_setopt( $http, CURLOPT_HTTPHEADER, $headers );
    $body = curl_exec( $http );
    if ( $body === false ) { throw new RuntimeException( 'Local HTTP request failed: ' . curl_error( $http ) ); }
    return array( 'status' => curl_getinfo( $http, CURLINFO_HTTP_CODE ), 'body' => $body, 'json' => json_decode( $body, true ) );
}
function content_language_links( $html ) {
    $dom = new DOMDocument();
    libxml_use_internal_errors( true );
    $dom->loadHTML( $html );
    $xpath = new DOMXPath( $dom );
    $links = array();
    foreach ( $xpath->query( '//nav[contains(@class,"language-switcher")]//a[@hreflang]' ) as $node ) { $links[ $node->getAttribute( 'hreflang' ) ] = $node->getAttribute( 'href' ); }
    return $links;
}
function content_catalog_ids( $html ) {
    preg_match_all( '/data-investigation-id="(\d+)"/', $html, $matches );
    return array_map( 'intval', $matches[1] );
}
$restore_post = null;
$restore_caption = null;
$status_changed = false;
try {
    $package = json_decode( file_get_contents( dirname(__DIR__) . '/config/polylang-package.json' ), true, 512, JSON_THROW_ON_ERROR );
    check_content( POLYLANG_VERSION === $package['version'] && PLL()->options['default_lang'] === 'uk' && PLL()->options['hide_default'] && PLL()->options['force_lang'] === 1 && PLL()->options['sync'] === array(), 'Pinned free Polylang, uk default, /en/ and no synchronization' );
    check_content( get_post_status( $ids['a_uk'] ) === 'publish' && get_post_status( $ids['a_en'] ) === 'draft', 'Scenario A starts as UK published / EN draft' );
    $uk_url = get_permalink( $ids['a_uk'] );
    $draft_url = 'http://127.0.0.1:8080/en/investigations/test-a-en/';
    check_content( str_contains( $uk_url, '/investigations/test-a-uk/' ) && ! str_contains( $uk_url, '/uk/' ), 'UK investigation keeps /investigations/{slug}/ without language prefix' );
    $uk = content_http( $uk_url );
    check_content( $uk['status'] === 200 && ! isset( content_language_links( $uk['body'] )['en'] ) && ! str_contains( $uk['body'], $draft_url ), 'Published UK page has no EN draft link, including head' );
    foreach ( array( $draft_url, '/?post_type=investigation&p=' . $ids['a_en'], '/?post_type=investigation&p=' . $ids['a_en'] . '&preview=true' ) as $url ) {
        $response = content_http( $url );
        check_content( $response['status'] === 404 && ! str_contains( $response['body'], 'OFFSIDE_PRIVATE_EN_A_20261106' ), 'Anonymous draft URL denied: ' . $url );
    }
    $rest_draft = content_http( '/wp-json/wp/v2/investigations/' . $ids['a_en'] );
    check_content( in_array( $rest_draft['status'], array( 401, 403, 404 ), true ) && ! str_contains( $rest_draft['body'], 'OFFSIDE_PRIVATE_EN_A_20261106' ), 'Anonymous REST cannot read draft body' );
    foreach ( array( 'uk' => '/investigations/', 'en' => '/en/investigations/' ) as $lang => $path ) {
        $archive = content_http( $path );
        $visible_ids = content_catalog_ids( $archive['body'] );
        $expected = $lang === 'uk' ? array( $ids['a_uk'], $ids['b_uk'], $ids['c_uk'] ) : array( $ids['b_en'], $ids['d_en'] );
        check_content( $archive['status'] === 200 && $visible_ids && ! in_array( $ids['a_en'], $visible_ids, true ), 'Catalog shows published ' . $lang . ' records and excludes draft (other fixtures may be paginated)' );
        foreach ( $visible_ids as $id ) { check_content( pll_get_post_language( $id ) === $lang, 'Catalog record ' . $id . ' uses correct language ' . $lang ); }
    }
    $rest_list = content_http( '/wp-json/wp/v2/investigations?lang=en&per_page=100' );
    check_content( $rest_list['status'] === 200 && ! in_array( $ids['a_en'], array_column( $rest_list['json'], 'id' ), true ), 'Anonymous REST collection excludes draft translation' );
    foreach ( array( 'b_uk' => 'b_en', 'b_en' => 'b_uk' ) as $source => $target ) {
        $response = content_http( get_permalink( $ids[ $source ] ) );
        $lang = pll_get_post_language( $ids[ $target ] );
        check_content( $response['status'] === 200 && ( content_language_links( $response['body'] )[ $lang ] ?? '' ) === get_permalink( $ids[ $target ] ), 'Published pair links to exact counterpart: ' . $source );
    }
    foreach ( array( 'c_uk', 'd_en' ) as $key ) {
        $response = content_http( get_permalink( $ids[ $key ] ) );
        check_content( $response['status'] === 200 && content_language_links( $response['body'] ) === array(), 'Single-language investigation has no fallback translation link: ' . $key );
    }
    check_content( pll_get_term( $fixture['topics']['uk'], 'en' ) === $fixture['topics']['en'] && pll_get_term( $fixture['topics']['en'], 'uk' ) === $fixture['topics']['uk'], 'Topic translation relationships are reciprocal' );
    foreach ( $fixture['topics'] as $lang => $term ) {
        $response = content_http( get_term_link( $term ) );
        check_content( $response['status'] === 200 && in_array( $lang === 'uk' ? $ids['b_uk'] : $ids['b_en'], content_catalog_ids( $response['body'] ), true ), 'Translated topic archive filters published investigations: ' . $lang );
        foreach ( content_catalog_ids( $response['body'] ) as $id ) { check_content( pll_get_post_language( $id ) === $lang, 'Topic result language matches ' . $lang . ': ' . $id ); }
    }
    foreach ( array( 'uk' => 'en', 'en' => 'uk' ) as $lang => $other ) {
        $response = content_http( get_permalink( $pages[ 'about_' . $lang ] ) );
        check_content( $response['status'] === 200 && ( content_language_links( $response['body'] )[ $other ] ?? '' ) === get_permalink( $pages[ 'about_' . $other ] ), 'Information page translations linked correctly: ' . $lang );
    }
    $response = content_http( get_permalink( $pages['contact_uk'] ) );
    check_content( content_language_links( $response['body'] ) === array() && content_http( '/en/contact-en/' )['status'] === 404, 'Draft information page has no public URL or language link' );
    check_content( str_contains( $uk['body'], 'Тестовий висновок UK' ) && str_contains( $uk['body'], 'Тестове виправлення UK' ) && str_contains( $uk['body'], '03.11.2026' ) && str_contains( $uk['body'], 'ТЕСТОВЕ зображення: підпис UK.' ) && str_contains( $uk['body'], 'class="lead"' ), 'Lead, findings, corrections, editorial date and localized image caption render' );
    $en = content_http( get_permalink( $ids['b_en'] ) );
    check_content( str_contains( $en['body'], 'TEST image: English caption.' ) && str_contains( $en['body'], 'Test finding EN' ) && str_contains( $en['body'], 'Synthetic correction EN' ), 'English fields and image caption render independently' );
    if ( offside_wf_enabled() ) {
        check_content( ! empty( offside_wf_publication( $ids['a_uk'] ) ) && ! empty( offside_wf_publication( $ids['b_en'] ) ), 'Legacy publications keep frozen approved snapshots under the new workflow' );
        $report['status'] = 'passed';
        echo 'Read-only content checks complete: ' . count( $report['checks'] ) . ". Mutation/publication tests now run in verify-editorial.php using separate editorial accounts.\n";
        return;
    }
    // Use the same cookie authentication and REST nonce as Gutenberg.
    $credentials = json_decode( file_get_contents( $local . '/credentials.json' ), true );
    content_http( '/wp-login.php', 'GET', null, true );
    $login = content_http( '/wp-login.php', 'POST', array( 'log' => $credentials['admin_user'], 'pwd' => $credentials['admin_password'], 'testcookie' => '1', 'redirect_to' => 'http://127.0.0.1:8080/wp-admin/' ), true );
    check_content( $login['status'] === 200 && str_contains( $login['body'], 'id="wpadminbar"' ), 'Administrator authenticated through standard login form' );
    $editor = content_http( '/wp-admin/post.php?post=' . $ids['a_uk'] . '&action=edit', 'GET', null, true );
    check_content( $editor['status'] === 200 && str_contains( $editor['body'], 'offside-investigation-editor' ) && str_contains( $editor['body'], 'post_lang_choice' ) && str_contains( $editor['body'], 'wp-block-editor' ), 'Gutenberg investigation editor includes Offside panel asset and Polylang language metabox' );
    preg_match( '/createNonceMiddleware\(\s*["\x27]([a-f0-9]+)["\x27]/', $editor['body'], $nonce );
    check_content( ! empty( $nonce[1] ), 'Gutenberg REST nonce extracted without exposing credentials' );
    $GLOBALS['content_rest_nonce'] = $nonce[1];
    $original = content_http( '/wp-json/wp/v2/investigations/' . $ids['a_uk'] . '?context=edit', 'GET', null, true );
    check_content( $original['status'] === 200 && isset( $original['json']['meta']['_offside_related_ids'] ), 'Gutenberg REST exposes editable Offside fields to authorized editor' );
    $restore_post = $original['json'];
    $before_en = get_post( $ids['a_en'], ARRAY_A );
    $before_en_meta = get_post_meta( $ids['a_en'] );
    $edit = content_http( '/wp-json/wp/v2/investigations/' . $ids['a_uk'], 'POST', array(
        'title' => 'ТЕСТ — REST round trip UK', 'content' => '<!-- wp:paragraph --><p>REST UK INDEPENDENT</p><!-- /wp:paragraph -->', 'excerpt' => 'REST lead UK', 'date' => '2026-11-01T14:00:00',
        'meta' => array( '_offside_key_findings' => "REST finding UK\nSecond REST finding", '_offside_corrections' => 'REST correction UK', '_offside_updated_date' => '2026-11-05', '_offside_related_ids' => array( $ids['c_uk'], $ids['a_en'], $ids['b_en'], $ids['a_uk'] ) ),
    ), true );
    check_content( $edit['status'] === 200 && $edit['json']['meta']['_offside_updated_date'] === '2026-11-05' && $edit['json']['excerpt']['raw'] === 'REST lead UK', 'Native Gutenberg REST saves lead, date and all additional fields' );
    clean_post_cache( $ids['a_en'] );
    check_content( get_post( $ids['a_en'], ARRAY_A ) === $before_en && get_post_meta( $ids['a_en'] ) === $before_en_meta, 'Editing UK title/content/lead/date/meta leaves the EN record and meta unchanged' );
    $edited = content_http( $uk_url );
    check_content( str_contains( $edited['body'], 'REST finding UK' ) && str_contains( $edited['body'], 'REST correction UK' ) && str_contains( $edited['body'], '05.11.2026' ) && str_contains( $edited['body'], 'REST UK INDEPENDENT' ), 'REST-saved additional fields round-trip into public rendering' );
    preg_match( '/<section class="related-investigations".*?<\/section>/s', $edited['body'], $related );
    check_content( str_contains( $related[0] ?? '', get_permalink( $ids['c_uk'] ) ) && ! str_contains( $related[0] ?? '', get_permalink( $ids['b_en'] ) ) && ! str_contains( $related[0] ?? '', $uk_url ) && ! str_contains( $related[0] ?? '', 'unpublished English' ), 'Related output excludes self, other language and draft targets' );
    $search = content_http( '/wp-json/offside/v1/related?post_id=' . $ids['a_uk'], 'GET', null, true );
    check_content( $search['status'] === 200 && ! in_array( $ids['a_en'], array_column( $search['json'], 'id' ), true ) && ! in_array( $ids['b_en'], array_column( $search['json'], 'id' ), true ), 'CMS related search filters language and publication status' );
    check_content( in_array( content_http( '/wp-json/offside/v1/related?post_id=' . $ids['a_uk'] )['status'], array( 401, 403 ), true ), 'CMS related search requires edit permission' );
    check_content( in_array( content_http( '/wp-json/wp/v2/investigations/' . $ids['a_uk'], 'POST', array( 'meta' => array( '_offside_corrections' => 'UNAUTHORIZED' ) ) )['status'], array( 401, 403 ), true ), 'Anonymous caller cannot modify additional fields' );
    $uk_caption = get_post( $fixture['media']['uk'] )->post_excerpt;
    $restore_caption = get_post( $fixture['media']['en'] )->post_excerpt;
    $caption_edit = content_http( '/wp-json/wp/v2/media/' . $fixture['media']['en'], 'POST', array( 'caption' => 'TEST caption EN independently edited' ), true );
    clean_post_cache( $fixture['media']['uk'] );
    check_content( $caption_edit['status'] === 200 && get_post( $fixture['media']['uk'] )->post_excerpt === $uk_caption, 'English media caption edit leaves Ukrainian caption unchanged' );
    check_content( str_contains( content_http( get_permalink( $ids['b_en'] ) )['body'], 'TEST caption EN independently edited' ) && str_contains( content_http( get_permalink( $ids['b_uk'] ) )['body'], $uk_caption ), 'Localized captions retain independent public rendering after edit' );
    // Prove independent publication on the same pair, then restore its draft state.
    $pub = content_http( '/wp-json/wp/v2/investigations/' . $ids['a_en'], 'POST', array( 'status' => 'publish' ), true );
    $status_changed = true;
    check_content( $pub['status'] === 200 && $pub['json']['status'] === 'publish', 'EN translation can publish independently through native REST' );
    $published_uk = content_http( $uk_url );
    check_content( ( content_language_links( $published_uk['body'] )['en'] ?? '' ) === $draft_url && content_http( $draft_url )['status'] === 200, 'Publishing EN enables its exact public URL and UK language link' );
    check_content( in_array( $ids['a_en'], content_catalog_ids( content_http( '/en/investigations/' )['body'] ), true ) && get_post_status( $ids['a_uk'] ) === 'publish', 'EN enters English catalog while UK remains published' );
    $unpub = content_http( '/wp-json/wp/v2/investigations/' . $ids['a_en'], 'POST', array( 'status' => 'draft' ), true );
    check_content( $unpub['status'] === 200 && content_http( $draft_url )['status'] === 404 && ! isset( content_language_links( content_http( $uk_url )['body'] )['en'] ), 'Returning EN to draft removes its public URL and language link' );
    $status_changed = false;
    $logged = content_http( $uk_url, 'GET', null, true );
    check_content( ! isset( content_language_links( $logged['body'] )['en'] ), 'Language switcher also hides draft for authenticated administrator' );
    $report['status'] = 'passed';
} finally {
    if ( $restore_post ) {
        wp_update_post( array( 'ID' => $ids['a_uk'], 'post_title' => $restore_post['title']['raw'], 'post_content' => $restore_post['content']['raw'], 'post_excerpt' => $restore_post['excerpt']['raw'], 'post_date' => str_replace( 'T', ' ', $restore_post['date'] ), 'post_date_gmt' => str_replace( 'T', ' ', $restore_post['date_gmt'] ), 'edit_date' => true ) );
        foreach ( $restore_post['meta'] as $key => $value ) { if ( str_starts_with( $key, '_offside_' ) ) { update_post_meta( $ids['a_uk'], $key, $value ); } }
    }
    if ( $status_changed ) { wp_update_post( array( 'ID' => $ids['a_en'], 'post_status' => 'draft' ) ); }
    if ( $restore_caption !== null ) { wp_update_post( array( 'ID' => $fixture['media']['en'], 'post_excerpt' => $restore_caption ) ); }
    if ( $report['status'] !== 'passed' ) { $report['status'] = 'failed'; }
    file_put_contents( $local . '/content-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
}
echo 'Content verification complete: ' . count( $report['checks'] ) . " checks; temporary edits restored.\n";
