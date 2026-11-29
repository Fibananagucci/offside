<?php
/** Targeted local HTTP checks. This is not browser or visual acceptance. */
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true );
require __DIR__ . '/verify-editorial.php';
$design = json_decode( file_get_contents( $local . '/design-demo.json' ), true, 512, JSON_THROW_ON_ERROR );
$accounts['design_author'] = array_intersect_key( $design['author'], array_flip( array( 'login', 'password' ) ) );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
$settings_before = get_option( 'offside_presentation', array() );
$settings_touched = false;

function design_option() {
    wp_cache_delete( 'offside_presentation', 'options' ); wp_cache_delete( 'alloptions', 'options' );
    return get_option( 'offside_presentation', array() );
}
function design_ids( $html, $class = 'investigation-card', $tag = 'ARTICLE' ) {
    $ids = array(); $processor = new WP_HTML_Tag_Processor( $html );
    while ( $processor->next_tag( array( 'tag_name' => $tag, 'class_name' => $class ) ) ) { $ids[] = (int) $processor->get_attribute( 'data-investigation-id' ); }
    return $ids;
}
function design_no_canary( $body, $label ) {
    foreach ( array( 'DESIGN_PRIVATE_DRAFT_CANARY', 'DESIGN_PRIVATE_DRAFT_BODY_NEVER_PUBLIC', 'DESIGN_PRIVATE_EN_TRANSLATION', 'DESIGN_PRIVATE_EN_BODY_NEVER_PUBLIC', 'DESIGN_PRIVATE_PENDING_CHANGE', 'DESIGN_PRIVATE_CHANGE_BODY_NEVER_PUBLIC' ) as $marker ) {
        if ( str_contains( $body, $marker ) ) { throw new RuntimeException( 'Private canary leaked in ' . $label ); }
    }
    wf_check( true, 'No unpublished design canary in ' . $label );
}
function design_public_ids( $ids, $lang, $label, $topic = 0 ) {
    $ok = ! empty( $ids );
    foreach ( $ids as $id ) { $ok = $ok && get_post_type( $id ) === 'investigation' && get_post_status( $id ) === 'publish' && get_post_field( 'post_password', $id ) === '' && pll_get_post_language( $id ) === $lang && ( ! $topic || has_term( $topic, 'investigation_topic', $id ) ); }
    wf_check( $ok, $label . ' contains only published same-language investigations' );
}
function design_ordered( $ids, $ascending = false ) {
    $dates = array_map( function ( $id ) { return get_post_field( 'post_date', $id ); }, $ids );
    $sorted = $dates; $ascending ? sort( $sorted ) : rsort( $sorted );
    return $dates === $sorted;
}
function design_settings_form( $settings, $nonce ) {
    return wf_http( 'editor', '/wp-admin/options.php', 'POST', array( 'option_page' => 'offside_presentation', 'action' => 'update', '_wpnonce' => $nonce, '_wp_http_referer' => '/wp-admin/edit.php?post_type=investigation&page=offside-presentation', 'offside_presentation' => $settings ), true );
}

try {
    wf_check( ! empty( $design['complete'] ) && count( $design['posts']['uk'] ) >= 12 && count( $design['posts']['en'] ) >= 9, 'Complete isolated demonstration edition has 12 UK and at least 9 EN investigations' );
    foreach ( array( 'uk', 'en' ) as $lang ) {
        $home = wf_http( 'anon', $design['urls'][ 'home_' . $lang ] );
        wf_check( $home['status'] === 200 && str_contains( $home['body'], 'class="home-intro"' ) && str_contains( $home['body'], 'class="site-header"' ), $lang . ' homepage renders the new theme' );
        wf_check( str_contains( $home['body'], 'class="demo-notice"' ), $lang . ' homepage visibly labels the synthetic edition' );
        $featured = design_ids( $home['body'], 'featured-investigation', 'SECTION' );
        wf_check( $featured === array( $design['posts'][ $lang ][0] ), $lang . ' homepage uses its CMS-selected published featured investigation' );
        $latest = design_ids( $home['body'] );
        wf_check( count( $latest ) === 6 && ! in_array( $featured[0], $latest, true ), $lang . ' homepage shows six latest cards without repeating the featured story' );
        design_public_ids( $latest, $lang, $lang . ' latest cards' );
        wf_check( design_ordered( $latest ), $lang . ' homepage latest cards are newest first' );
        design_no_canary( $home['body'], $lang . ' homepage' );
        $settings = offside_presentation_settings( $lang );
        foreach ( array( 'about_page', 'contact_page', 'editorial_page', 'corrections_page', 'privacy_page' ) as $key ) { wf_check( $settings[ $key ] && str_contains( $home['body'], esc_url( get_permalink( $settings[ $key ] ) ) ), $lang . ' CMS public page link appears: ' . $key ); }
        $other_home = $design['urls'][ 'home_' . ( $lang === 'uk' ? 'en' : 'uk' ) ];
        wf_check( str_contains( $home['body'], 'hreflang="' . ( $lang === 'uk' ? 'en' : 'uk' ) . '"' ) && str_contains( $home['body'], esc_url( $other_home ) ), $lang . ' homepage language navigation has the matching translated home' );

        $catalog_url = $design['urls'][ 'catalog_' . $lang ]; $catalog = wf_http( 'anon', $catalog_url );
        wf_check( $catalog['status'] === 200 && str_contains( $catalog['body'], 'class="catalog-filter"' ), $lang . ' catalogue and topic/date form render' );
        $ids = design_ids( $catalog['body'] ); wf_check( count( $ids ) === 6, $lang . ' catalogue page one contains six cards' );
        design_public_ids( $ids, $lang, $lang . ' catalogue' ); wf_check( design_ordered( $ids ), $lang . ' catalogue defaults to newest first' );
        $page_two_url = trailingslashit( $catalog_url ) . 'page/2/';
        wf_check( str_contains( $catalog['body'], esc_url( $page_two_url ) ), $lang . ' catalogue exposes a page-two link' );
        $second = wf_http( 'anon', $page_two_url ); $ids_two = design_ids( $second['body'] );
        wf_check( $second['status'] === 200 && count( $ids_two ) === 6 && ! array_intersect( $ids, $ids_two ), $lang . ' pagination returns a distinct second page of six cards' );
        design_public_ids( $ids_two, $lang, $lang . ' catalogue page two' );
        $oldest = wf_http( 'anon', $catalog_url . '?order=asc' ); $oldest_ids = design_ids( $oldest['body'] );
        wf_check( $oldest['status'] === 200 && count( $oldest_ids ) === 6 && design_ordered( $oldest_ids, true ), $lang . ' oldest-first sorting works through the real query parameter' );
        $topic = $design['topics']['money'][ $lang ]; $term = get_term( $topic, 'investigation_topic' );
        $filtered = wf_http( 'anon', $catalog_url . '?topic=' . rawurlencode( $term->slug ) );
        wf_check( $filtered['status'] === 200, $lang . ' topic filter request succeeds' ); design_public_ids( design_ids( $filtered['body'] ), $lang, $lang . ' filtered catalogue', $topic );
        $archive = wf_http( 'anon', get_term_link( $topic, 'investigation_topic' ) );
        wf_check( $archive['status'] === 200 && str_contains( html_entity_decode( wp_strip_all_tags( $archive['body'] ) ), $term->name ), $lang . ' dedicated topic page renders its CMS title' ); design_public_ids( design_ids( $archive['body'] ), $lang, $lang . ' topic archive', $topic );
        $empty = wf_http( 'anon', $catalog_url . '?topic=design-no-such-topic' );
        wf_check( $empty['status'] === 404 && ! design_ids( $empty['body'] ), $lang . ' unknown topic returns a true 404 without exposing other records (SEO policy)' );
        $array_topic = wf_http( 'anon', $catalog_url . '?topic%5B%5D=design-invalid' );
        wf_check( $array_topic['status'] === 404 && ! design_ids( $array_topic['body'] ), $lang . ' array-shaped topic safely returns 404 (SEO policy)' );
        $array_order = wf_http( 'anon', $catalog_url . '?order%5B%5D=asc' );
        wf_check( $array_order['status'] === 200 && design_ids( $array_order['body'] ) === $ids, $lang . ' array-shaped order safely uses the default sort' );
        $other_topic = get_term( $design['topics']['money'][ $lang === 'uk' ? 'en' : 'uk' ], 'investigation_topic' );
        $cross_lang = wf_http( 'anon', $catalog_url . '?topic=' . rawurlencode( $other_topic->slug ) );
        wf_check( $cross_lang['status'] === 404 && ! design_ids( $cross_lang['body'] ), $lang . ' cross-language topic selection returns 404 without foreign-language records (SEO policy)' );
        design_no_canary( $catalog['body'] . $second['body'] . $oldest['body'] . $filtered['body'] . $archive['body'], $lang . ' catalogue, pagination, sorting and topic archives' );

        $article = wf_http( 'anon', $design['urls'][ 'article_' . $lang ] ); $snapshot = offside_wf_publication( $design['posts'][ $lang ][0] );
        wf_check( $article['status'] === 200 && str_contains( $article['body'], 'class="container article-head"' ), $lang . ' long investigation uses the new article layout' );
        wf_check( str_contains( $article['body'], $snapshot['content_html'] ), $lang . ' article renders the complete approved Gutenberg HTML snapshot' );
        wf_check( str_contains( $article['body'], esc_html( $snapshot['core']['post_title'] ) ) && str_contains( $article['body'], esc_html( $snapshot['core']['post_excerpt'] ) ) && str_contains( $article['body'], esc_html( $snapshot['caption'] ) ), $lang . ' approved title, lead and featured caption are visible' );
        foreach ( array( 'wp-block-table', 'wp-block-image', 'wp-block-columns', 'wp-block-quote', 'wp-block-pullquote', 'wp-block-file', '<h2', '<h3', '<ul' ) as $block ) { wf_check( str_contains( $article['body'], $block ), $lang . ' long article includes ' . $block ); }
        $findings = preg_split( '/\R/u', $snapshot['meta']['_offside_key_findings'][0] );
        wf_check( str_contains( $article['body'], esc_html( $findings[0] ) ) && str_contains( $article['body'], esc_html( $snapshot['meta']['_offside_corrections'][0] ) ), $lang . ' approved findings and corrections render' );
        wf_check( str_contains( $article['body'], 'data-article-toc' ) && str_contains( $article['body'], 'class="related-grid"' ), $lang . ' reading-rail enhancement and related stories have semantic containers' );
        $counterpart = $design['urls'][ 'article_' . ( $lang === 'uk' ? 'en' : 'uk' ) ];
        wf_check( str_contains( $article['body'], esc_url( $counterpart ) ) && str_contains( $article['body'], 'hreflang="' . ( $lang === 'uk' ? 'en' : 'uk' ) . '"' ), $lang . ' article language switch links to its exact published counterpart' );
        design_no_canary( $article['body'], $lang . ' long investigation' );
    }

    foreach ( $design['canaries'] as $key => $id ) {
        $change = $key === 'change'; $route = '/wp-json/wp/v2/' . ( $change ? 'investigation-changes/' : 'investigations/' ) . $id;
        foreach ( array( 'anon', 'journalist' ) as $who ) {
            $r = wf_http( $who, $route ); wf_check( $r['status'] >= 400 && $r['status'] < 500, $who . ' cannot read ' . $key . ' canary through REST' ); design_no_canary( $r['body'], $who . ' REST ' . $key );
            $r = wf_http( $who, '/?post_type=' . ( $change ? 'offside_change' : 'investigation' ) . '&p=' . $id . '&preview=true' ); wf_check( $r['status'] >= 400, $who . ' cannot use a direct ' . $key . ' preview' ); design_no_canary( $r['body'], $who . ' direct ' . $key );
        }
    }
    design_no_canary( wf_http( 'anon', '/wp-json/wp/v2/investigations?per_page=100' )['body'], 'anonymous public REST collection' );
    $source = (int) get_post_meta( $design['canaries']['change'], '_offside_wf_origin', true ); $old = offside_wf_publication( $source ); $live = wf_http( 'anon', get_permalink( $source ) );
    wf_check( $source && $old && str_contains( $live['body'], esc_html( $old['core']['post_title'] ) ) && str_contains( $live['body'], $old['content_html'] ), 'An existing pending design change leaves its complete public source snapshot visible' ); design_no_canary( $live['body'], 'public source while a pending change exists' );
    $draft_pair = wf_http( 'anon', get_permalink( $design['posts']['uk'][11] ) );
    wf_check( ! str_contains( $draft_pair['body'], 'hreflang="en"' ), 'A UK demo story with only an EN draft has no public EN language link' );

    foreach ( array_unique( array_merge( array_values( $design['media']['uk'] ), array_values( $design['media']['en'] ) ) ) as $media_id ) {
        foreach ( offside_media_paths( $media_id ) as $path ) {
            $r = wf_http( 'anon', '/wp-content/uploads/' . $path ); $file = wp_upload_dir()['basedir'] . '/' . $path;
            $clean = offside_clean_cached( $file ); wf_check( ! is_wp_error( $clean ) && $r['status'] === 200 && hash( 'sha256', $r['body'] ) === $clean['sha256'], 'Published demo attachment has exact verified clean bytes: ' . basename( $path ) );
            if ( str_ends_with( $path, '.webp' ) ) { wf_check( ( $r['headers']['content-type'] ?? '' ) === 'image/webp', 'WebP derivative has its real MIME type' ); }
            if ( str_ends_with( $path, '.pdf' ) ) { wf_check( str_starts_with( $r['body'], '%PDF-' ), 'Published source document is a PDF response' ); }
        }
    }
    $private = json_decode( file_get_contents( $local . '/private-access-verification.json' ), true );
    foreach ( offside_media_paths( $private['media'] ) as $path ) {
        foreach ( array( 'anon', 'journalist_other' ) as $who ) { $r = wf_http( $who, '/wp-content/uploads/' . $path ); wf_check( $r['status'] === 404 && $r['body'] === 'Not found.' && str_contains( $r['headers']['cache-control'] ?? '', 'no-store' ), $who . ' still cannot read a previously protected original/derivative: ' . basename( $path ) ); }
    }

    $settings_url = '/wp-admin/edit.php?post_type=investigation&page=offside-presentation'; $editor_form = null;
    foreach ( array( 'editor', 'publisher', 'admin', 'journalist' ) as $who ) { $r = wf_http( $who, $settings_url ); wf_check( $who === 'journalist' ? $r['status'] === 403 : ( $r['status'] === 200 && str_contains( $r['body'], 'offside_presentation[uk][featured_id]' ) ), $who . ' homepage settings permission enforced by server' ); if ( $who === 'editor' ) { $editor_form = $r; } }
    preg_match( '/name="_wpnonce"[^>]*value="([^"]+)"/', $editor_form['body'], $nonce ); wf_check( ! empty( $nonce[1] ), 'Real Settings API form nonce obtained from the Editor page' );
    wf_check( design_option() === $settings_before, 'Homepage settings unchanged before the controlled save test' );
    $changed = $settings_before; $changed['en']['contact_email'] = 'design-http-check@offside.invalid'; $settings_touched = true;
    $saved = design_settings_form( $changed, $nonce[1] ); $fresh = design_option(); wf_check( $saved['status'] === 200 && $fresh['en']['contact_email'] === $changed['en']['contact_email'] && $fresh['uk'] === $settings_before['uk'], 'Editor really saves the EN contact field through options.php independently of UK' );
    design_settings_form( $settings_before, $nonce[1] ); wf_check( design_option() === $settings_before, 'Editor restores all original settings through the real options form' );
    foreach ( array( 'draft' => $design['canaries']['draft'], 'unpublished change' => $design['canaries']['change'], 'wrong language' => $design['posts']['en'][0] ) as $label => $bad_id ) {
        $invalid = $settings_before; $invalid['uk']['featured_id'] = $bad_id; $r = design_settings_form( $invalid, $nonce[1] ); wf_check( $r['status'] === 200 && design_option() === $settings_before, 'Server rejects ' . $label . ' as the UK homepage featured selection' );
    }
    $forbidden = wf_http( 'journalist', '/wp-admin/options.php', 'POST', array( 'option_page' => 'offside_presentation', 'action' => 'update', '_wpnonce' => $nonce[1], 'offside_presentation' => $changed ), true );
    wf_check( $forbidden['status'] === 403 && str_contains( $forbidden['body'], 'higher level of permission' ) && design_option() === $settings_before, 'Journalist direct options.php write is denied by capability before nonce processing' );
    foreach ( array( 'design_author', 'editor', 'admin' ) as $who ) { $r = wf_rest( $who, $design['canaries']['draft'], array( 'status' => 'publish' ) ); wf_check( $r['status'] >= 400 && $r['status'] < 500, $who . ' cannot bypass approval with native publish status' ); }
    clean_post_cache( $design['canaries']['draft'] ); wf_check( get_post_status( $design['canaries']['draft'] ) === 'draft', 'The publication-denial canary remains Draft' );
    $foreign = wf_http( 'journalist', '/wp-json/wp/v2/investigations/' . $design['posts']['uk'][0] . '?context=edit' ); wf_check( $foreign['status'] === 403, 'Journalist cannot open another author’s published investigation for editing' );
    $live_id = $design['posts']['uk'][0];
    foreach ( array( 'design_author', 'editor', 'publisher', 'admin' ) as $who ) { $r = wf_rest( $who, $live_id, array( 'title' => get_post_field( 'post_title', $live_id ) ) ); wf_check( $r['status'] >= 400 && $r['status'] < 500, $who . ' cannot write directly to the published source' ); }
    wf_check( wf_http( 'journalist', '/wp-json/wp/v2/global-styles/1', 'POST', array( 'styles' => array() ) )['status'] === 403, 'Journalist cannot write global styles through REST' );
    $report['status'] = 'passed';
} catch ( Throwable $error ) { $report['status'] = 'failed'; $report['error'] = $error->getMessage(); echo 'FAIL: ' . $error->getMessage() . "\n"; }
finally {
    if ( $settings_touched && design_option() !== $settings_before ) { offside_wf_internal( function () use ( $settings_before ) { update_option( 'offside_presentation', $settings_before, false ); } ); }
    $report['settings_restored'] = design_option() === $settings_before;
    if ( ! $report['settings_restored'] ) { $report['status'] = 'failed'; $report['error'] = 'Homepage settings restoration failed'; }
}
file_put_contents( $local . '/design-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'Design HTTP checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . '; settings restored=' . ( $report['settings_restored'] ? 'yes' : 'NO' ) . "\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
