<?php
/** Local HTTP/resource diagnostics; never a substitute for visual editor acceptance. */
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true );
require __DIR__ . '/verify-editorial.php';
if ( wp_get_environment_type() !== 'local' ) { throw new RuntimeException( 'Local diagnostics only.' ); }
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'visual_acceptance' => false, 'checks' => array(), 'assets' => array() );
$resources = array();
try {
    $type = get_post_type_object( 'investigation' );
    wf_check( $type && $type->show_in_rest && post_type_supports( 'investigation', 'editor' ), 'Investigation has native editor support and REST enabled' );
    foreach ( array( 'core/paragraph', 'core/heading', 'core/list', 'core/quote', 'core/table', 'core/image' ) as $name ) {
        wf_check( WP_Block_Type_Registry::get_instance()->is_registered( $name ), 'Required native block registered: ' . $name );
    }
    foreach ( array( 'journalist', 'editor' ) as $who ) {
        wp_set_current_user( $accounts[ $who ]['id'] );
        wf_check( current_user_can( $type->cap->create_posts ) && current_user_can( $type->cap->edit_posts ), $who . ' has the capabilities to create and edit investigations' );
        wf_check( ! current_user_can( $type->cap->publish_posts ) && ! current_user_can( 'edit_theme_options' ), $who . ' still has no native publication or global theme permission' );
        $html = wf_http( $who, '/wp-admin/post-new.php?post_type=investigation' );
        wf_check( $html['status'] === 200 && str_contains( $html['body'], 'wp-edit-post' ) && str_contains( $html['body'], 'wp-block-editor' ), $who . ' receives the native Gutenberg editor document' );
        wf_check( str_contains( $html['body'], 'offside-investigation-editor-js' ) && str_contains( $html['body'], 'post_lang_choice' ), $who . ' editor document includes Offside and Polylang integration' );
        $policy = strtolower( trim( $html['headers']['content-security-policy'] ?? '' ) );
        $directives = array_values( array_filter( array_map( 'trim', explode( ';', $policy ) ) ) );
        wf_check( ! $directives || $directives === array( "frame-ancestors 'self'" ), $who . ' editor CSP has only the native frame-ancestors self protection, without frame-src/default-src/sandbox restrictions' );
        $rest = wf_http( $who, '/wp-json/wp/v2/types/investigation?context=edit' );
        wf_check( $rest['status'] === 200 && ! empty( $rest['json']['supports']['editor'] ), $who . ' can read the investigation type through authenticated native REST' );
        $tags = new WP_HTML_Tag_Processor( $html['body'] );
        while ( $tags->next_tag() ) {
            $url = $tags->get_tag() === 'SCRIPT' ? $tags->get_attribute( 'src' ) : ( $tags->get_tag() === 'LINK' && $tags->get_attribute( 'rel' ) === 'stylesheet' ? $tags->get_attribute( 'href' ) : null );
            if ( ! is_string( $url ) ) { continue; }
            $url = html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) { $url = 'http://127.0.0.1:8080' . $url; }
            if ( str_starts_with( $url, 'http://127.0.0.1:8080/' ) ) { $resources[ $url ] = $tags->get_tag() === 'SCRIPT' ? 'script' : 'style'; }
        }
    }
    // This stylesheet is supplied inside the canvas settings, not a parent <link>.
    $resources[ get_template_directory_uri() . '/assets/editor.css' ] = 'style';
    foreach ( array_keys( $resources ) as $url ) {
        $asset = wf_http( 'anon', $url ); $path = parse_url( $url, PHP_URL_PATH );
        $mime = $asset['headers']['content-type'] ?? '';
        $is_css = $resources[ $url ] === 'style';
        wf_check( $asset['status'] === 200 && strlen( $asset['body'] ) > 0 && str_contains( $mime, $is_css ? 'text/css' : 'javascript' ), 'Editor asset has successful response and correct MIME: ' . $path );
        if ( str_ends_with( $path, '.php' ) ) {
            wf_check( strlen( $asset['body'] ) > 256 && ! str_contains( strtolower( $asset['body'] ), '<html' ), 'Dynamic editor bundle returns resource content instead of a login/error document: ' . $path );
        } else {
            $root = realpath( ABSPATH ); $file = realpath( ABSPATH . ltrim( $path, '/' ) );
            wf_check( $file && str_starts_with( $file, $root . DIRECTORY_SEPARATOR ) && hash( 'sha256', $asset['body'] ) === hash_file( 'sha256', $file ), 'Editor asset matches its local file bytes: ' . $path );
        }
        $report['assets'][] = array( 'path' => $path, 'status' => $asset['status'], 'mime' => $mime, 'bytes' => strlen( $asset['body'] ) );
    }
    $report['status'] = 'passed';
} catch ( Throwable $error ) {
    $report['status'] = 'failed'; $report['error'] = $error->getMessage(); echo 'FAIL: ' . $error->getMessage() . "\n";
}
file_put_contents( $local . '/gutenberg-diagnostics.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'HTTP/resource diagnostics: ' . count( $report['checks'] ) . ' checks, ' . count( $report['assets'] ) . ' unique assets, ' . $report['status'] . "; visual acceptance NOT performed.\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
