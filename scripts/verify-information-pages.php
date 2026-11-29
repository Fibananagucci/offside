<?php
/** Local HTTP/content checks, separate from visual and keyboard browser acceptance. */
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php';
$info = json_decode( file_get_contents( $local . '/information-pages-fixtures.json' ), true );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
$old_settings = get_option( 'offside_presentation' ); $restore = array(); $settings_touched = false;
function info_row( $html, $class ) { preg_match( '~<nav\b[^>]*class="' . preg_quote( $class, '~' ) . '"[^>]*>.*?</nav>~s', $html, $m ); return $m[0] ?? ''; }
function info_settings_save( $values ) {
    $form = wf_http( 'editor', '/wp-admin/edit.php?post_type=investigation&page=offside-presentation' );
    preg_match( '/name="_wpnonce"[^>]*value="([^"]+)"/', $form['body'], $nonce );
    if ( empty( $nonce[1] ) ) { throw new RuntimeException( 'Presentation form nonce missing' ); }
    return wf_http( 'editor', '/wp-admin/options.php', 'POST', array( 'option_page' => 'offside_presentation', 'action' => 'update', '_wpnonce' => $nonce[1], '_wp_http_referer' => '/wp-admin/edit.php?post_type=investigation&page=offside-presentation', 'offside_presentation' => $values ), true );
}
try {
    foreach ( array( 'uk', 'en' ) as $lang ) {
        $settings = offside_presentation_settings( $lang ); $home = pll_home_url( $lang );
        foreach ( array( 'about_page', 'contact_page', 'editorial_page', 'corrections_page', 'privacy_page' ) as $key ) {
            $id = $settings[ $key ]; $p = get_post( $id ); $url = get_permalink( $id );
            wf_check( $id && $p->post_status === 'publish' && pll_get_post_language( $id ) === $lang, "$lang $key is a published CMS page in correct language" );
            $other = pll_get_post( $id, $lang === 'uk' ? 'en' : 'uk' );
            wf_check( $other && pll_get_post( $other, $lang ) === $id, "$lang $key has reciprocal translation relationship" );
            $r = wf_http( 'anon', $url ); $switch = info_row( $r['body'], 'language-switcher' );
            wf_check( $r['status'] === 200 && str_contains( $r['body'], esc_html( $p->post_title ) ) && str_contains( $r['body'], 'page-content' ), "$lang $key renders existing page template" );
            wf_check( str_contains( $switch, esc_url( get_permalink( $other ) ) ), "$lang $key switch targets exact published translation" );
            wf_check( str_contains( $r['body'], 'offside-placeholder-notice' ) && str_contains( $r['body'], $lang === 'uk' ? 'Тимчасовий матеріал' : 'Temporary copy' ), "$lang $key clearly labels temporary copy" );
            foreach ( array( 'about_page', 'contact_page', 'editorial_page', 'corrections_page', 'privacy_page' ) as $target ) { wf_check( str_contains( $r['body'], esc_url( get_permalink( $settings[ $target ] ) ) ), "$lang $key navigation includes $target" ); }
            wf_check( str_contains( $r['body'], 'class="site-brand" href="' . esc_url( $home ) . '"' ) && ! str_contains( $r['body'], 'mailto:demo@offside.invalid' ), "$lang $key home logo and no inactive demo mailto" );
            if ( in_array( $key, array( 'about_page', 'contact_page' ), true ) ) { wf_check( str_contains( info_row( $r['body'], 'primary-navigation' ), 'aria-current="page" href="' . esc_url( $url ) . '"' ), "$lang $key primary menu marks current page" ); }
            $report['urls'][ $lang ][ $key ] = $url;
        }
        $missing = $home . 'offside-service-page-does-not-exist/'; $r = wf_http( 'anon', $missing );
        wf_check( $r['status'] === 404 && str_contains( $r['body'], $lang === 'uk' ? 'Сторінку не знайдено' : 'Page not found' ), "$lang missing URL returns localized 404 body and HTTP status" );
        wf_check( str_contains( $r['body'], '<title>' . ( $lang === 'uk' ? 'Сторінку не знайдено' : 'Page not found' ) ), "$lang 404 browser document title is localized too" );
        wf_check( str_contains( $r['body'], 'href="' . esc_url( $home ) . '"' ) && str_contains( $r['body'], 'href="' . esc_url( $home . 'investigations/' ) . '"' ), "$lang 404 has same-language home and archive routes" );
        wf_check( ! str_contains( info_row( $r['body'], 'language-switcher' ), 'hreflang=' ), "$lang 404 does not invent a translation of missing URL" );
        foreach ( array( $home, $home . 'investigations/' ) as $target ) { wf_check( wf_http( 'anon', $target )['status'] === 200, "$lang 404 return target is accessible: $target" ); }
    }
    $page = offside_presentation_settings( 'uk' )['about_page'];
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page . '?context=edit' )['status'] === 200 && wf_http( 'admin', '/wp-admin/post.php?post=' . $page . '&action=edit' )['status'] === 200, 'Administrator can open Pages REST edit context and native Gutenberg' );
    foreach ( array( 'journalist', 'editor', 'publisher' ) as $role ) {
        wf_check( wf_http( $role, '/wp-json/wp/v2/pages/' . $page . '?context=edit' )['status'] === 403 && wf_http( $role, '/wp-admin/post.php?post=' . $page . '&action=edit' )['status'] === 403, "$role keeps existing restriction on editing information pages" );
    }
    foreach ( $info['posts'] as $key => $id ) {
        wf_check( get_post_meta( $id, '_offside_fixture', true ) === 'information-pages-v1', 'Only isolated synthetic fixture may be changed #' . $id );
        $r = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id . '?context=edit' ); $restore[ $id ] = array( 'status' => $r['json']['status'], 'title' => $r['json']['title']['raw'], 'content' => $r['json']['content']['raw'], 'password' => $r['json']['password'] );
    }
    $uk = $info['posts']['uk']; $en = $info['posts']['en']; $only = $info['posts']['only_uk'];
    $uk_url = get_permalink( $uk ); $en_url = get_permalink( $en );
    $draft = wf_http( 'anon', $uk_url );
    wf_check( ! str_contains( info_row( $draft['body'], 'language-switcher' ), 'hreflang="en"' ), 'Published UK page does not link its Draft EN translation' );
    $denied = wf_http( 'anon', $en_url ); wf_check( $denied['status'] === 404 && ! str_contains( $denied['body'], 'SYNTHETIC INFORMATION PAGE QA en' ), 'Draft EN page body unavailable anonymously' );
    $one = wf_http( 'anon', get_permalink( $only ) ); wf_check( ! str_contains( info_row( $one['body'], 'language-switcher' ), 'hreflang="en"' ), 'One-language page has no invented EN switch target' );
    $publish = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $en, 'POST', array( 'status' => 'publish' ) );
    wf_check( $publish['status'] === 200 && $publish['json']['status'] === 'publish', 'Administrator independently publishes synthetic EN page through native REST' );
    $en_url = $publish['json']['link']; $both = wf_http( 'anon', $uk_url );
    wf_check( str_contains( info_row( $both['body'], 'language-switcher' ), esc_url( $en_url ) ), 'Published EN translation becomes exact switch target' );
    preg_match( '~<article\b.*?</article>~s', $both['body'], $before );
    $edited = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $en, 'POST', array( 'content' => $restore[ $en ]['content'] . '<!-- wp:paragraph --><p>EN_INFORMATION_INDEPENDENT_SAVE</p><!-- /wp:paragraph -->' ) );
    wf_check( $edited['status'] === 200 && str_contains( $edited['json']['content']['raw'], 'EN_INFORMATION_INDEPENDENT_SAVE' ), 'CMS native save persists EN page content' );
    wf_live_equal( $uk_url, $before[0], 'Editing EN information page leaves UK article unchanged' );
    $changed = $old_settings; $changed['uk']['about_page'] = $uk; $settings_touched = true;
    wf_check( info_settings_save( $changed )['status'] === 200 && str_contains( wf_http( 'anon', pll_home_url( 'uk' ) )['body'], esc_url( $uk_url ) ), 'Existing CMS page selector controls real menu target' );
    wf_http( 'admin', '/wp-json/wp/v2/pages/' . $uk, 'POST', array( 'status' => 'draft' ) );
    wf_check( ! str_contains( wf_http( 'anon', pll_home_url( 'uk' ) )['body'], esc_url( $uk_url ) ), 'Menu/footer omit a configured target after it becomes unpublished' );
    wf_check( ! str_contains( info_row( wf_http( 'anon', $en_url )['body'], 'language-switcher' ), 'hreflang="uk"' ), 'EN page stops linking its now-unpublished UK translation' );
    wf_http( 'admin', '/wp-json/wp/v2/pages/' . $uk, 'POST', array( 'status' => 'publish', 'password' => wp_generate_password( 24, true ) ) );
    wf_check( ! str_contains( wf_http( 'anon', pll_home_url( 'uk' ) )['body'], esc_url( $uk_url ) ), 'Menu/footer omit password-protected target too' );
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
finally {
    foreach ( $restore as $id => $values ) { $r = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $id, 'POST', $values ); if ( $r['status'] !== 200 ) { $report['status'] = 'failed'; $report['error'] = 'Fixture restoration failed #' . $id; } }
    if ( $settings_touched && info_settings_save( $old_settings )['status'] !== 200 ) { $report['status'] = 'failed'; $report['error'] = 'Presentation restoration failed'; }
    global $wpdb; $report['settings_restored'] = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", 'offside_presentation' ) ) ) === $old_settings;
    if ( ! $report['settings_restored'] ) { $report['status'] = 'failed'; $report['error'] = 'Presentation differs after restoration'; }
}
file_put_contents( $local . '/information-pages-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'Information page HTTP: ' . count( $report['checks'] ) . '; ' . $report['status'] . '; settings restored=' . ( $report['settings_restored'] ? 'yes' : 'NO' ) . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
