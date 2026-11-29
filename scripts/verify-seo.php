<?php
/** Live HTML/XML/CMS/workflow verification on fresh synthetic SEO fixtures only. */
require __DIR__ . '/page-media-test-helpers.php';
$run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'run' => $run, 'checks' => array(), 'browser_acceptance' => false ); $original_settings = get_option( 'offside_seo_settings', array() ); $settings_changed = false;
function seo_html( $url ) {
    $r = wf_http( 'anon', $url ); $dom = new DOMDocument(); @$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $r['body'] ); $x = new DOMXPath( $dom );
    $r['xpath'] = $x; $r['seo'] = array( 'title' => $x->evaluate( 'string(//head/title)' ), 'description' => $x->evaluate( 'string(//head/meta[@name="description"]/@content)' ), 'canonical' => $x->evaluate( 'string(//head/link[@rel="canonical"]/@href)' ), 'alternates' => array(), 'og' => array(), 'twitter' => array() );
    foreach ( $x->query( '//head/link[@hreflang]' ) as $n ) { $r['seo']['alternates'][ $n->getAttribute( 'hreflang' ) ] = $n->getAttribute( 'href' ); }
    foreach ( $x->query( '//head/meta[starts-with(@property,"og:")]' ) as $n ) { $r['seo']['og'][ $n->getAttribute( 'property' ) ] = $n->getAttribute( 'content' ); }
    foreach ( $x->query( '//head/meta[starts-with(@name,"twitter:")]' ) as $n ) { $r['seo']['twitter'][ $n->getAttribute( 'name' ) ] = $n->getAttribute( 'content' ); }
    return $r;
}
function seo_template( $url, $lang, $canonical = null ) {
    $r = seo_html( $url ); $x = $r['xpath']; $d = $r['seo'];
    wf_check( $r['status'] === 200, 'Public template 200: ' . $url );
    wf_check( $x->query( '//head/title' )->length === 1 && $x->query( '//head/meta[@name="description"]' )->length === 1 && $x->query( '//head/link[@rel="canonical"]' )->length === 1, 'One Title/Description/canonical: ' . $url );
    wf_check( $d['title'] && $d['description'] && ! str_contains( $d['title'], 'Local development' ), 'Meaningful nontechnical metadata: ' . $url );
    wf_check( $x->query( '//h1' )->length === 1, 'Single template H1: ' . $url );
    $levels = $x->query( '//main//*[self::h1 or self::h2 or self::h3]' ); $last = 0; $valid = true; foreach ( $levels as $h ) { $level = (int) substr( $h->nodeName, 1 ); if ( $level > $last + 1 ) { $valid = false; } $last = $level; }
    wf_check( $valid, 'Main H1/H2/H3 hierarchy has no skipped level: ' . $url );
    wf_check( $d['canonical'] === ( $canonical ?: ( str_starts_with( $url, 'http' ) ? $url : home_url( $url ) ) ) && $d['og']['og:url'] === $d['canonical'], 'Exact same-language canonical and OG URL: ' . $url );
    wf_check( $d['og']['og:locale'] === ( $lang === 'en' ? 'en_US' : 'uk_UA' ) && $d['og']['og:title'] === $d['title'] && $d['twitter']['twitter:title'] === $d['title'], 'Social title/locale matches document: ' . $url );
    wf_check( $x->query( '//meta[@property="og:image"]' )->length === 1 && $d['og']['og:image'] && wf_http( 'anon', $d['og']['og:image'] )['status'] === 200, 'Single accessible social image: ' . $url );
    wf_check( str_contains( $r['headers']['x-robots-tag'] ?? '', 'noindex' ) && str_contains( $x->evaluate( 'string(//meta[@name="robots"]/@content)' ), 'noindex' ), 'Local header and HTML forbid indexing: ' . $url );
    foreach ( $d['alternates'] as $code => $target ) {
        wf_check( in_array( $code, array( 'uk', 'en' ), true ), 'Standard hreflang code: ' . $code );
        $other = seo_html( $target ); wf_check( $other['status'] === 200 && ( $other['seo']['alternates'][ $lang ] ?? '' ) === $d['canonical'], 'Reciprocal published hreflang: ' . $target );
    }
    return $r;
}
function seo_settings( $values ) {
    $screen = wf_http( 'editor', '/wp-admin/edit.php?post_type=investigation&page=offside-seo' ); preg_match( '/name="_wpnonce"[^>]*value="([^"]+)"/', $screen['body'], $n ); wf_check( ! empty( $n[1] ), 'SEO settings native form nonce available to Editor' );
    $r = wf_http( 'editor', '/wp-admin/options.php', 'POST', array( 'option_page' => 'offside_seo', 'action' => 'update', '_wpnonce' => $n[1], '_wp_http_referer' => '/wp-admin/edit.php?post_type=investigation&page=offside-seo', 'offside_seo_settings' => $values ), true ); wf_check( $r['status'] === 200, 'Editor saves through the real Settings API form' );
}
try {
    foreach ( array( '', 'en/' ) as $prefix ) { $lang = $prefix ? 'en' : 'uk'; foreach ( array( '', 'investigations/', 'about/', 'contact/', 'editorial-policy/', 'corrections/', 'privacy/' ) as $path ) { seo_template( '/' . $prefix . $path, $lang ); } }
    $design = json_decode( file_get_contents( $local . '/design-demo.json' ), true );
    foreach ( array( 'uk', 'en' ) as $lang ) { seo_template( get_term_link( $design['topics']['governance'][ $lang ] ), $lang ); }
    foreach ( array( '/investigations/page/2/', '/en/investigations/page/2/' ) as $url ) { $r = seo_template( $url, str_contains( $url, '/en/' ) ? 'en' : 'uk' ); wf_check( ! $r['seo']['alternates'], 'Pagination has its own canonical without guessed translation links' ); }
    $topic = get_term( $design['topics']['governance']['uk'] ); $filter = seo_html( '/investigations/?topic=' . $topic->slug ); wf_check( $filter['seo']['canonical'] === get_term_link( $topic ) && ! $filter['seo']['alternates'], 'Topic filter canonical points to clean topic; no invented hreflang' );
    $sorted = seo_html( '/investigations/?order=asc&utm_source=synthetic' ); wf_check( $sorted['seo']['canonical'] === home_url( '/investigations/?order=asc' ) && ! $sorted['seo']['alternates'], 'Sort keeps normalized self canonical and strips tracking' );
    foreach ( array( '/investigations/?topic=missing-synthetic-topic', '/offside-seo-missing/', '/en/offside-seo-missing/' ) as $url ) { $r = seo_html( $url ); wf_check( $r['status'] === 404 && ! $r['seo']['canonical'] && ! $r['seo']['og'] && ! $r['seo']['alternates'], 'True 404 has no misleading canonical/social/alternates: ' . $url ); }
    $report['posts'] = offside_wf_internal( function () use ( $run, $accounts ) {
        $posts = array(); foreach ( array( 'uk', 'en', 'fallback', 'ui' ) as $key ) { $id = wp_insert_post( array( 'post_type' => 'investigation', 'post_status' => 'draft', 'post_author' => $accounts['journalist']['id'], 'post_title' => 'SYNTHETIC SEO ' . $key . ' ' . $run, 'post_content' => '<!-- wp:heading --><h2 class="wp-block-heading">SYNTHETIC SECTION</h2><!-- /wp:heading --><!-- wp:paragraph --><p>SEO_SYNTHETIC_BODY_' . $key . '</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">SYNTHETIC DETAIL</h3><!-- /wp:heading -->', 'post_excerpt' => 'SYNTHETIC LEAD ' . $key, 'meta_input' => array( '_offside_fixture' => 'seo-v1' ) ), true ); pll_set_post_language( $id, $key === 'en' ? 'en' : 'uk' ); $posts[ $key ] = $id; }
        pll_save_post_translations( array( 'uk' => $posts['uk'], 'en' => $posts['en'] ) ); return $posts;
    } );
    $uk = $report['posts']['uk']; $en = $report['posts']['en'];
    $old = pm_upload( pm_inputs( 'seo-' . $run . '-OLD' )['image'], $uk ); $english = pm_upload( pm_inputs( 'seo-' . $run . '-EN' )['image'], $en );
    foreach ( array( 'uk' => array( $uk, $old ), 'en' => array( $en, $english ) ) as $lang => $pair ) {
        wf_check( wf_rest( 'journalist', $pair[0], array( 'meta' => array( '_offside_seo_title' => 'SEO_OLD_TITLE_' . $lang . ' ' . $run, '_offside_seo_description' => 'SEO_OLD_DESCRIPTION_' . $lang . ' ' . $run, '_offside_seo_image' => $pair[1]['id'] ) ) )['status'] === 200, 'Native Gutenberg REST saves independent SEO fields: ' . $lang );
    }
    $pdf = pm_upload( pm_inputs( 'seo-' . $run . '-PDF' )['pdf'], $uk ); wf_check( wf_rest( 'journalist', $uk, array( 'meta' => array( '_offside_seo_image' => $pdf['id'] ) ) )['status'] === 403, 'Social image rejects a PDF on the server' );
    $pm = json_decode( file_get_contents( $local . '/page-media-verification.json' ), true ); wf_check( wf_rest( 'journalist', $uk, array( 'meta' => array( '_offside_seo_image' => $pm['media']['unreferenced'] ) ) )['status'] === 403, 'Social image rejects a foreign private attachment' );
    wf_cycle( $uk ); wf_check( wf_http( 'editor', '/wp-json/wp/v2/media/' . $old['id'], 'POST', array( 'alt_text' => 'SYNTHETIC SOCIAL ALT AFTER APPROVED' ) )['status'] === 200 && wf_state_test( 'journalist', $uk )['status'] === 'draft', 'Editing selected social media revokes Approved' );
    wf_cycle( $uk ); $first = wf_action_test( 'publisher', $uk, 'publish' ); $report['public_url'] = $first['public_url'];
    $one = seo_template( $first['public_url'], 'uk' ); wf_check( ! isset( $one['seo']['alternates']['en'] ) && ! str_contains( wp_json_encode( $one['seo'] ), 'SEO_OLD_TITLE_en' ), 'Draft EN is absent from alternatives and social metadata' );
    wf_check( $one['seo']['og']['og:image'] === $old['source_url'] && wf_http( 'anon', $old['source_url'] )['status'] === 200, 'First approved publication releases the selected social-only image' );
    wf_cycle( $en ); $en_pub = wf_action_test( 'publisher', $en, 'publish' ); $report['english_url'] = $en_pub['public_url']; $en_before = seo_template( $en_pub['public_url'], 'en' )['seo']; $before = seo_template( $first['public_url'], 'uk' )['seo'];
    foreach ( array( 'journalist', 'editor', 'publisher', 'admin' ) as $role ) { wf_check( wf_rest( $role, $uk, array( 'meta' => array( '_offside_seo_title' => 'FORBIDDEN_DIRECT_SEO' ) ) )['status'] >= 400, 'Published SEO cannot bypass workflow: ' . $role ); }
    $change = wf_action_test( 'journalist', $uk, 'start_change' )['id']; $report['change'] = $change; $new = pm_upload( pm_inputs( 'seo-' . $run . '-NEW' )['image'], $change );
    wf_check( wf_rest( 'journalist', $change, array( 'meta' => array( '_offside_seo_title' => 'SEO_NEW_TITLE_uk ' . $run, '_offside_seo_description' => 'SEO_NEW_DESCRIPTION_uk ' . $run, '_offside_seo_image' => $new['id'] ) ), true )['status'] === 200, 'Separate change saves NEW title/description/social image' );
    foreach ( array( 'Draft', 'Review', 'Approved' ) as $stage ) {
        if ( $stage === 'Review' ) { wf_action_test( 'journalist', $change, 'submit' ); }
        if ( $stage === 'Approved' ) { wf_action_test( 'editor', $change, 'ready' ); wf_action_test( 'publisher', $change, 'approve' ); }
        wf_check( seo_html( $first['public_url'] )['seo'] === $before, 'Entire public SEO stays OLD during ' . $stage );
        $file = wf_http( 'anon', $new['source_url'] ); wf_check( $file['status'] === 404 && $file['body'] === 'Not found.', 'New social image bytes remain private during ' . $stage );
    }
    wf_check( wf_rest( 'publisher', $change, array( 'meta' => array( '_offside_seo_description' => 'SEO_NEW_DESCRIPTION_EDITED ' . $run ) ), true )['status'] === 200 && wf_state_test( 'publisher', $change )['status'] === 'draft', 'SEO edit after Approved revokes approval' );
    wf_check( seo_html( $first['public_url'] )['seo'] === $before, 'Approval reset leaves OLD public metadata intact' ); wf_cycle( $change ); wf_action_test( 'publisher', $change, 'publish' );
    $after = seo_template( $first['public_url'], 'uk' )['seo']; wf_check( str_contains( $after['title'], 'SEO_NEW_TITLE_uk' ) && str_contains( $after['description'], 'SEO_NEW_DESCRIPTION_EDITED' ) && $after['og']['og:image'] === $new['source_url'], 'Only explicit approved apply exposes all NEW metadata' );
    wf_check( seo_html( $en_pub['public_url'] )['seo'] === $en_before, 'Applying UK SEO changes leaves published EN metadata byte-for-byte unchanged' );
    $file = wf_http( 'anon', $new['source_url'] ); wf_check( $file['status'] === 200 && hash( 'sha256', $file['body'] ) === hash_file( 'sha256', get_attached_file( $new['id'] ) ), 'Applied social image serves exact original bytes' );
    // A global default is editorial input for future approvals, never a live override of a frozen article.
    $fallback = $report['posts']['fallback']; wf_cycle( $fallback ); $fallback_pub = wf_action_test( 'publisher', $fallback, 'publish' ); $frozen = seo_html( $fallback_pub['public_url'] )['seo'];
    $values = $original_settings; $values['uk']['home_title'] = 'SYNTHETIC HOME SEO ' . $run; $values['uk']['image_id'] = $old['id']; $settings_changed = true; seo_settings( $values );
    wf_check( str_contains( seo_html( '/' )['seo']['title'], 'SYNTHETIC HOME SEO' ) && seo_html( $fallback_pub['public_url'] )['seo'] === $frozen, 'CMS global defaults change home but never override frozen published article SEO' );
    wf_check( wf_http( 'journalist', '/wp-admin/edit.php?post_type=investigation&page=offside-seo' )['status'] === 403, 'Journalist cannot edit global SEO settings' );
    // Native Page and taxonomy controls, with temporary values restored.
    $page = offside_wf_internal( function () use ( $run ) { $id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'SYNTHETIC SEO PAGE ' . $run, 'post_content' => '<!-- wp:paragraph --><p>SYNTHETIC PAGE SEO BODY</p><!-- /wp:paragraph -->', 'meta_input' => array( '_offside_fixture' => 'seo-v1' ) ) ); pll_set_post_language( $id, 'uk' ); return $id; } ); $report['page'] = $page;
    $saved = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'status' => 'publish', 'meta' => array( '_offside_seo_title' => 'SYNTHETIC PAGE META TITLE', '_offside_seo_description' => 'SYNTHETIC PAGE META DESCRIPTION', '_offside_seo_image' => $old['id'] ) ) );
    wf_check( $saved['status'] === 200 && str_contains( seo_template( $saved['json']['link'], 'uk' )['seo']['title'], 'SYNTHETIC PAGE META TITLE' ), 'Administrator saves Page SEO through native CMS REST' );
    foreach ( array( 'editor', 'publisher', 'journalist' ) as $role ) { wf_check( wf_http( $role, '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'meta' => array( '_offside_seo_title' => 'FORBIDDEN_PAGE_SEO' ) ) )['status'] === 403, 'Page SEO keeps existing role restriction: ' . $role ); }
    $term = offside_wf_internal( function () use ( $run, $uk ) { $r = wp_insert_term( 'SYNTHETIC SEO TOPIC ' . $run, 'investigation_topic' ); pll_set_term_language( $r['term_id'], 'uk' ); return $r['term_id']; } ); $report['term'] = $term;
    // Only this fixture's new change assigns the topic via the normal approval path.
    $topic_change = wf_action_test( 'journalist', $uk, 'start_change' )['id']; wf_check( wf_rest( 'journalist', $topic_change, array( 'investigation-topics' => array( $term ) ), true )['status'] === 200, 'Synthetic topic assigned through an editorial change' ); wf_cycle( $topic_change ); wf_action_test( 'publisher', $topic_change, 'publish' );
    wf_check( wf_http( 'editor', '/wp-json/wp/v2/investigation-topics/' . $term, 'POST', array( 'meta' => array( '_offside_seo_title' => 'SYNTHETIC TOPIC SEO TITLE', '_offside_seo_description' => 'SYNTHETIC TOPIC SEO DESCRIPTION', '_offside_seo_image' => $old['id'] ) ) )['status'] === 200 && str_contains( seo_template( get_term_link( $term ), 'uk' )['seo']['title'], 'SYNTHETIC TOPIC SEO TITLE' ), 'Editor controls taxonomy SEO without changing locked topic name' );
    foreach ( array( array( 'local', 'http://127.0.0.1:8080/', true, 1, false ), array( 'staging', 'https://example.com/', true, 1, false ), array( 'production', 'https://example.com/', false, 1, false ), array( 'production', 'https://example.com/', true, 0, false ), array( 'production', 'http://example.com/', true, 1, false ), array( 'production', 'https://127.0.0.1/', true, 1, false ), array( 'production', 'https://site.test/', true, 1, false ), array( 'production', 'https://example.com/', true, 1, true ) ) as $case ) { wf_check( offside_seo_launch_ready( $case[0], $case[1], $case[2], $case[3] ) === $case[4], 'Pure launch-policy decision: ' . implode( ' ', array_map( 'strval', $case ) ) ); }
    wf_check( ! offside_seo_launch_ready() && get_option( 'blog_public' ) === '0', 'Running local environment was never switched to public indexing' );
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
finally { if ( $settings_changed ) { try {
    $restore = $original_settings; foreach ( array( 'uk', 'en' ) as $lang ) { foreach ( array( 'home_title', 'home_description', 'archive_title', 'archive_description', 'image_id' ) as $key ) { $restore[ $lang ][ $key ] = $original_settings[ $lang ][ $key ] ?? ( $key === 'image_id' ? 0 : '' ); } }
    seo_settings( $restore ); wp_cache_delete( 'alloptions', 'options' ); wp_cache_delete( 'offside_seo_settings', 'options' );
    offside_wf_internal( function () use ( $original_settings ) { update_option( 'offside_seo_settings', $original_settings, false ); } );
    $report['settings_restored'] = maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name='offside_seo_settings'" ) ) === $original_settings;
    if ( ! $report['settings_restored'] ) { throw new RuntimeException( 'SEO settings differ from original DB snapshot.' ); }
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['restore_error'] = $e->getMessage(); } } }
file_put_contents( $local . '/seo-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); echo 'SEO checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
