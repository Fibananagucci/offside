<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
$local = dirname( __DIR__ ) . '/.local';
$mfa_fixtures = defined( 'OFFSIDE_EDITORIAL_MFA' ) && OFFSIDE_EDITORIAL_MFA;
$fixture = array();
if ( ! $mfa_fixtures || ! defined( 'OFFSIDE_EDITORIAL_HELPERS_ONLY' ) ) {
    $fixture = json_decode( file_get_contents( $local . '/editorial-fixtures.json' ), true, 512, JSON_THROW_ON_ERROR );
}
// Explicit opt-in for fresh-fixture suites. Never enroll an existing account
// or weaken MFA so that a historical password-only harness can pass.
if ( $mfa_fixtures ) {
    require_once __DIR__ . '/mfa-test-lib.php';
    $accounts = json_decode( file_get_contents( $local . '/mfa/fixtures.json' ), true, 512, JSON_THROW_ON_ERROR );
    foreach ( $accounts as $account ) {
        if ( ! get_user_meta( $account['id'], 'offside_mfa_fixture', true ) ) { throw new RuntimeException( 'Marked MFA fixtures required.' ); }
    }
} else {
    $accounts = json_decode( file_get_contents( $local . '/editorial-accounts.json' ), true, 512, JSON_THROW_ON_ERROR );
    $admin_access = json_decode( file_get_contents( $local . '/credentials.json' ), true );
    $accounts['admin'] = array( 'login' => $admin_access['admin_user'], 'password' => $admin_access['admin_password'] );
}
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'run' => $fixture['run'] ?? null, 'checks' => array() );
function wf_check( $ok, $message ) { global $report; if ( ! $ok ) { throw new RuntimeException( $message ); } $report['checks'][] = $message; echo 'PASS: ' . $message . "\n"; }
function wf_http( $who, $path, $method = 'GET', $data = null, $form = false, $extra_headers = array() ) {
    global $accounts;
    $origin = get_option( 'home' );
    $url = str_starts_with( $path, '/' ) ? $origin . $path : $path;
    if ( $url !== $origin && ! str_starts_with( $url, $origin . '/' ) ) {
        throw new RuntimeException( 'Editorial test refuses a foreign origin.' );
    }
    static $clients = array(), $nonces = array(), $initializing = array();
    if ( ! isset( $clients[ $who ] ) ) {
        $clients[ $who ] = curl_init();
        curl_setopt_array( $clients[ $who ], array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 25, CURLOPT_USERAGENT => 'OffsideEditorialTest/1.0', CURLOPT_COOKIEFILE => '' ) );
        if ( $who !== 'anon' ) {
            $initializing[ $who ] = true;
            if ( defined( 'OFFSIDE_EDITORIAL_MFA' ) && OFFSIDE_EDITORIAL_MFA ) {
                $login = offside_mfa_test_login( $clients[ $who ], $accounts[ $who ] );
            } else {
                wf_http( $who, '/wp-login.php' );
                $login = wf_http( $who, '/wp-login.php', 'POST', array( 'log' => $accounts[ $who ]['login'], 'pwd' => $accounts[ $who ]['password'], 'testcookie' => '1', 'redirect_to' => $origin . '/wp-admin/' ), true );
            }
            if ( ! str_contains( $login['body'], 'wpadminbar' ) ) { throw new RuntimeException( 'Login failed for test role ' . $who ); }
            $edit = wf_http( $who, '/wp-admin/post-new.php?post_type=investigation' );
            preg_match( '/createNonceMiddleware\(\s*["\x27]([a-f0-9]+)["\x27]/', $edit['body'], $match );
            if ( empty( $match[1] ) ) { throw new RuntimeException( 'Editor REST nonce not found for ' . $who . ' (HTTP ' . $edit['status'] . ')' ); }
            $nonces[ $who ] = $match[1]; unset( $initializing[ $who ] );
        }
    }
    $http = $clients[ $who ]; $headers = $extra_headers; $response_headers = array();
    curl_setopt( $http, CURLOPT_HEADERFUNCTION, function ( $ch, $line ) use ( &$response_headers ) { $parts = explode( ':', $line, 2 ); if ( count( $parts ) === 2 ) { $response_headers[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] ); } return strlen( $line ); } );
    if ( isset( $nonces[ $who ] ) ) { $headers[] = 'X-WP-Nonce: ' . $nonces[ $who ]; }
    curl_setopt_array( $http, array( CURLOPT_URL => $url, CURLOPT_HTTPGET => true ) );
    if ( $data !== null ) { $headers[] = 'Content-Type: ' . ( $form ? 'application/x-www-form-urlencoded' : 'application/json' ); curl_setopt( $http, CURLOPT_POSTFIELDS, $form ? http_build_query( $data ) : wp_json_encode( $data ) ); }
    curl_setopt( $http, CURLOPT_CUSTOMREQUEST, $method ); curl_setopt( $http, CURLOPT_HTTPHEADER, $headers );
    $body = curl_exec( $http ); if ( $body === false ) { throw new RuntimeException( 'HTTP error: ' . curl_error( $http ) ); }
    return array( 'status' => curl_getinfo( $http, CURLINFO_HTTP_CODE ), 'body' => $body, 'json' => json_decode( $body, true ), 'headers' => $response_headers );
}
function wf_rest( $who, $id, $data, $change = false ) { return wf_http( $who, '/wp-json/wp/v2/' . ( $change ? 'investigation-changes/' : 'investigations/' ) . $id, 'POST', $data ); }
function wf_action_test( $who, $id, $operation, $expect = 200 ) {
    $result = wf_http( $who, '/wp-json/offside/v1/workflow/' . $id, 'POST', array( 'operation' => $operation ) );
    wf_check( $expect === 200 ? $result['status'] === 200 : ( $result['status'] >= 400 && $result['status'] < 500 ), $who . ' ' . $operation . ' #' . $id . ' HTTP ' . $result['status'] . ' expected ' . $expect );
    return $result['json'];
}
function wf_state_test( $who, $id ) { $r = wf_http( $who, '/wp-json/offside/v1/workflow/' . $id ); return $r['json']; }
function wf_cycle( $id, $submitter = 'journalist' ) { wf_action_test( $submitter, $id, 'submit' ); wf_action_test( 'editor', $id, 'ready' ); wf_action_test( 'publisher', $id, 'approve' ); }
function wf_live_equal( $url, $before, $label ) {
    $now = wf_http( 'anon', $url );
    preg_match( '~<article\b.*?</article>~s', $now['body'], $article );
    wf_check( $now['status'] === 200 && ( $article[0] ?? '' ) === $before, $label );
}
if ( defined( 'OFFSIDE_EDITORIAL_HELPERS_ONLY' ) ) { return; }
try {
    $uk = $fixture['posts']['uk']; $en = $fixture['posts']['en']; $foreign = $fixture['posts']['foreign'];
    foreach ( $fixture['posts'] as $id ) { wf_check( get_post_meta( $id, '_offside_fixture', true ) === 'editorial-v1', 'Only marked synthetic fixture #' . $id ); }
    wf_check( get_post_status( $uk ) === 'draft', 'Fresh first-publication fixture starts in Draft' );
    foreach ( array( 'journalist', 'journalist_other', 'editor', 'publisher', 'admin' ) as $who ) { $r = wf_http( $who, '/wp-json/offside/v1/workflow/' . ( $who === 'journalist_other' ? $foreign : $uk ) ); wf_check( $r['status'] === 200, 'Separate account authenticated: ' . $who ); }
    foreach ( array( 'journalist', 'editor', 'admin', 'publisher' ) as $who ) {
        foreach ( array( 'publish', 'offside_approved', 'future', 'private' ) as $status ) { $r = wf_rest( $who, $uk, array( 'status' => $status ) ); wf_check( $r['status'] >= 400 && $r['status'] < 500, $who . ' cannot bypass workflow using native status=' . $status ); }
    }
    foreach ( array( 'journalist', 'editor', 'admin' ) as $who ) { wf_action_test( $who, $uk, 'approve', 403 ); wf_action_test( $who, $uk, 'publish', 403 ); }
    wf_check( wf_rest( 'journalist', $foreign, array( 'title' => 'FORBIDDEN FOREIGN' ) )['status'] >= 400, 'Journalist cannot edit foreign investigation through REST' );
    wf_check( wf_http( 'journalist', '/wp-admin/post.php?post=' . $foreign . '&action=edit' )['status'] === 403, 'Journalist cannot open foreign editor form' );
    wf_check( wf_http( 'journalist', '/wp-json/wp/v2/templates', 'POST', array( 'slug' => 'wf-forbidden-template', 'content' => 'FORBIDDEN' ) )['status'] === 403, 'Journalist cannot edit global templates' );
    wf_check( wf_http( 'journalist', '/wp-json/wp/v2/global-styles/1', 'POST', array( 'styles' => array() ) )['status'] === 403, 'Journalist cannot edit global styles' );
    $created = wf_http( 'journalist_other', '/wp-json/wp/v2/investigations', 'POST', array( 'title' => 'WF TEST REST created ' . $fixture['run'], 'content' => '<!-- wp:paragraph --><p>SYNTHETIC</p><!-- /wp:paragraph -->', 'status' => 'draft' ) );
    wf_check( $created['status'] === 201 && (int) $created['json']['author'] === (int) $accounts['journalist_other']['id'], 'Journalist creates own draft through native Gutenberg REST' );
    $edit_html = wf_http( 'editor', '/wp-admin/post.php?post=' . $uk . '&action=edit' );
    preg_match( '/name="_wpnonce"[^>]*value="([^"]+)"/', $edit_html['body'], $classic );
    wf_check( ! empty( $classic[1] ), 'Classic form nonce available for channel tests' );
    $form = wf_http( 'editor', '/wp-admin/post.php', 'POST', array( 'action' => 'editpost', 'post_ID' => $uk, 'post_type' => 'investigation', 'post_status' => 'publish', '_wpnonce' => $classic[1], 'post_title' => 'FORBIDDEN CLASSIC' ), true );
    wf_check( $form['status'] === 403, 'Classic form cannot publish without workflow' );
    $list = wf_http( 'editor', '/wp-admin/edit.php?post_type=investigation' );
    preg_match( '/name="_inline_edit"[^>]*value="([^"]+)"/', $list['body'], $inline );
    wf_check( ! empty( $inline[1] ), 'Quick Edit nonce available' );
    $quick = wf_http( 'editor', '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'inline-save', '_inline_edit' => $inline[1], 'post_ID' => $uk, 'post_type' => 'investigation', '_status' => 'publish', 'post_title' => 'FORBIDDEN QUICK' ), true );
    wf_check( $quick['status'] === 403, 'Quick Edit cannot publish without workflow' );
    wf_action_test( 'journalist', $uk, 'submit' );
    wf_check( wf_state_test( 'editor', $uk )['status'] === 'pending', 'Review stage persisted' );
    wf_check( wf_rest( 'journalist', $uk, array( 'content' => 'FORBIDDEN IN REVIEW' ) )['status'] >= 400, 'Journalist cannot alter own submitted Review' );
    wf_action_test( 'publisher', $uk, 'approve', 403 );
    wf_action_test( 'editor', $uk, 'return' );
    wf_check( wf_state_test( 'journalist', $uk )['status'] === 'draft', 'Editor returns Review to Draft' );
    wf_cycle( $uk );
    $approved_edit = wf_rest( 'publisher', $uk, array( 'meta' => array( '_offside_corrections' => 'WF_APPROVAL_RESET_TEST' ) ) );
    wf_check( $approved_edit['status'] === 200 && wf_state_test( 'publisher', $uk )['status'] === 'draft', 'Editing approved public metadata resets initial approval' );
    wf_action_test( 'publisher', $uk, 'publish', 403 );
    // Unlocked media changes must also revoke approval.
    $copy = wf_action_test( 'journalist', $uk, 'clone_media' );
    $new_media = $copy['media_id'];
    wf_cycle( $uk );
    $media_edit = wf_http( 'publisher', '/wp-json/wp/v2/media/' . $new_media, 'POST', array( 'caption' => 'WF_OLD_CAPTION_LOCAL' ) );
    wf_check( $media_edit['status'] === 200 && wf_state_test( 'publisher', $uk )['status'] === 'draft', 'Changing an unshared approved attachment resets approval' );
    wf_cycle( $uk );
    $first = wf_action_test( 'publisher', $uk, 'publish' );
    $url = $first['public_url'];
    $old = wf_http( 'anon', $url ); preg_match( '~<article\b.*?</article>~s', $old['body'], $old_article ); $old_article = $old_article[0] ?? '';
    wf_check( $old['status'] === 200 && str_contains( $old_article, 'WF_OLD_BODY_UK' ) && str_contains( $old_article, 'WF_OLD_FINDINGS_UK' ) && ! str_contains( $old_article, 'WF_NEW' ), 'First publication exposes only approved old fixture content' );
    wf_check( wf_state_test( 'editor', $en )['status'] === 'draft', 'English translation remains Draft after Ukrainian publication' );
    $en_url = get_option( 'home' ) . '/en/investigations/' . get_post_field( 'post_name', $en ) . '/';
    wf_check( wf_http( 'anon', $en_url )['status'] === 404, 'Unapproved English translation unavailable publicly' );
    foreach ( array( 'journalist', 'editor', 'publisher', 'admin' ) as $who ) { wf_check( wf_rest( $who, $uk, array( 'title' => 'FORBIDDEN LIVE ' . $who, 'content' => 'LIVE LEAK', 'meta' => array( '_offside_key_findings' => 'LIVE LEAK' ) ) )['status'] >= 400, $who . ' cannot directly update live post' ); }
    $quick_live = wf_http( 'editor', '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'inline-save', '_inline_edit' => $inline[1], 'post_ID' => $uk, 'post_type' => 'investigation', '_status' => 'publish', 'post_title' => 'QUICK LIVE LEAK' ), true );
    wf_check( $quick_live['status'] === 403, 'Quick Edit cannot change a published article' );
    wf_live_equal( $url, $old_article, 'Rejected direct edits leave the complete public article unchanged' );
    $change = wf_action_test( 'journalist', $uk, 'start_change' ); $revision = $change['id']; $report['change'] = $revision; $report['source'] = $uk; $report['public_url'] = $url;
    $second = wf_action_test( 'publisher', $uk, 'start_change' ); wf_check( $second['id'] === $revision, 'One active change per published language version is reused' );
    wf_check( wf_http( 'anon', '/wp-json/wp/v2/investigation-changes/' . $revision )['status'] >= 400 && wf_http( 'anon', '/wp-json/offside/v1/workflow/' . $revision )['status'] >= 400, 'Private editorial copy and workflow state denied to anonymous REST' );
    wf_check( wf_http( 'anon', '/?post_type=offside_change&p=' . $revision )['status'] === 404, 'Private editorial copy has no public single page' );
    wf_check( wf_rest( 'journalist_other', $revision, array( 'title' => 'FOREIGN CHANGE LEAK' ), true )['status'] >= 400, 'Other journalist cannot edit private editorial copy' );
    $new = wf_rest( 'editor', $revision, array( 'title' => 'WF_NEW_TITLE_UK_' . $fixture['run'], 'content' => '<!-- wp:paragraph --><p>WF_NEW_BODY_UK</p><!-- /wp:paragraph -->', 'excerpt' => 'WF_NEW_LEAD_UK', 'author' => $accounts['editor']['id'], 'investigation-topics' => array( $fixture['topics']['new_uk'] ), 'meta' => array( '_offside_key_findings' => 'WF_NEW_FINDINGS_UK', '_offside_corrections' => 'WF_NEW_CORRECTIONS_UK', '_offside_updated_date' => '2026-11-06', '_offside_caption_override' => true, '_offside_image_caption' => 'WF_NEW_CAPTION_UK', '_offside_related_ids' => array( $fixture['related_new'] ) ) ), true );
    wf_check( $new['status'] === 200 && $new['json']['meta']['_offside_key_findings'] === 'WF_NEW_FINDINGS_UK', 'Separate copy saves new title/body/lead/author/topics/caption/additional fields' );
    wf_live_equal( $url, $old_article, 'All old public fields remain byte-for-byte unchanged while editing' );
    $clone_new = wf_action_test( 'editor', $revision, 'clone_media' );
    wf_check( $clone_new['media_id'] !== $new_media, 'Editorial featured media clone gets a new attachment record' );
    $caption_rejected = wf_http( 'editor', '/wp-json/wp/v2/media/' . $new_media, 'POST', array( 'caption' => 'FORBIDDEN SHARED CAPTION' ) );
    wf_check( $caption_rejected['status'] >= 400, 'Shared media of current publication is immutable even for Editor' );
    $autosave = wf_http( 'editor', '/wp-json/wp/v2/investigation-changes/' . $revision . '/autosaves', 'POST', array( 'content' => '<!-- wp:paragraph --><p>AUTOSAVE_PRIVATE_ONLY</p><!-- /wp:paragraph -->' ) );
    wf_check( in_array( $autosave['status'], array( 200, 201 ), true ), 'Native Gutenberg autosave stores a non-public editorial autosave' );
    wf_live_equal( $url, $old_article, 'Autosave does not change any part of the public version' );
    $saved_again = wf_rest( 'editor', $revision, array( 'content' => '<!-- wp:paragraph --><p>WF_NEW_BODY_UK</p><!-- /wp:paragraph -->' ), true );
    wf_check( $saved_again['status'] === 200, 'Explicitly save the intended staged body after native draft autosave' );
    $state = wf_state_test( 'editor', $revision ); $preview = wf_http( 'editor', $state['preview'] );
    wf_check( $preview['status'] === 200 && str_contains( $preview['body'], 'WF_NEW_BODY_UK' ), 'Authorized protected preview renders saved editorial copy' );
    wf_check( ! str_contains( wf_http( 'anon', $state['preview'] )['body'], 'WF_NEW_BODY_UK' ), 'Preview URL cannot disclose staged text without login' );
    wf_live_equal( $url, $old_article, 'Preview does not change the public version' );
    wf_action_test( 'journalist', $revision, 'submit' ); wf_action_test( 'editor', $revision, 'return' );
    wf_live_equal( $url, $old_article, 'Returning changes for rework leaves live article intact' );
    wf_cycle( $revision );
    wf_live_equal( $url, $old_article, 'Approval alone does not apply new content' );
    wf_action_test( 'editor', $revision, 'publish', 403 ); wf_action_test( 'journalist', $revision, 'publish', 403 );
    $later = wf_rest( 'publisher', $revision, array( 'meta' => array( '_offside_corrections' => 'WF_NEW_CORRECTIONS_FINAL' ) ), true );
    wf_check( $later['status'] === 200 && wf_state_test( 'publisher', $revision )['status'] === 'draft', 'Publisher editing approved copy revokes its approval' );
    wf_action_test( 'publisher', $revision, 'publish', 403 );
    wf_live_equal( $url, $old_article, 'Revoked approval cannot partially leak new fields' );
    wf_cycle( $revision );
    wf_action_test( 'publisher', $revision, 'publish' );
    $published_new = wf_http( 'anon', $url );
    foreach ( array( 'WF_NEW_TITLE_UK', 'WF_NEW_BODY_UK', 'WF_NEW_LEAD_UK', 'WF_NEW_FINDINGS_UK', 'WF_NEW_CORRECTIONS_FINAL', 'WF_NEW_CAPTION_UK', 'Editor Test' ) as $marker ) { wf_check( str_contains( $published_new['body'], $marker ), 'Explicit Publisher apply releases field: ' . $marker ); }
    wf_check( ! str_contains( $published_new['body'], 'WF_OLD_BODY_UK' ) && ! str_contains( $published_new['body'], 'WF_OLD_FINDINGS_UK' ), 'Old content and old additional fields are replaced together' );
    wf_check( ! empty( wf_state_test( 'publisher', $revision )['applied'] ) && wf_rest( 'publisher', $revision, array( 'title' => 'ARCHIVE LEAK' ), true )['status'] >= 400, 'Applied editorial copy becomes read-only archive' );
    $translation = wf_state_test( 'editor', $en ); wf_check( $translation['status'] === 'draft', 'Applying UK change still leaves EN unapproved' );
    clean_post_cache( $uk ); clean_post_cache( $en );
    wf_check( pll_get_post( $uk, 'en' ) === $en && pll_get_post( $en, 'uk' ) === $uk, 'Polylang source IDs and translation relationship survive reapproval' );
    // Even Publisher edits need the same explicit second approval and apply.
    $publisher_copy = wf_action_test( 'publisher', $uk, 'start_change' );
    $own = wf_rest( 'publisher', $publisher_copy['id'], array( 'title' => 'WF_PUBLISHER_OWN_PENDING_' . $fixture['run'] ), true );
    wf_check( $own['status'] === 200 && ! str_contains( wf_http( 'anon', $url )['body'], 'WF_PUBLISHER_OWN_PENDING' ), 'Publisher personal edits also stay in a private copy' );
    wf_action_test( 'publisher', $publisher_copy['id'], 'publish', 403 );
    $report['publisher_pending_copy'] = $publisher_copy['id'];
    $report['status'] = 'passed';
} catch ( Throwable $error ) { $report['status'] = 'failed'; $report['error'] = $error->getMessage(); echo 'FAIL: ' . $error->getMessage() . "\n"; }
file_put_contents( $local . '/editorial-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'Editorial checks: ' . count( $report['checks'] ) . '; status=' . $report['status'] . ". Credentials not printed.\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
