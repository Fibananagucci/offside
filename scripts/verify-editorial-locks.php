<?php
/** Native lock protocol checks, separate from actual browser lifecycle acceptance. */
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php'; require_once ABSPATH . 'wp-admin/includes/post.php';
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'checks' => array(), 'status' => 'running', 'browser_acceptance' => false );
function ui_lock_value( $id ) { clean_post_cache( $id ); wp_cache_delete( $id, 'post_meta' ); return get_post_meta( $id, '_edit_lock', true ); }
try {
    $created = wf_http( 'journalist', '/wp-json/wp/v2/investigations', 'POST', array( 'title' => 'UI QA NATIVE LOCK ' . gmdate( 'YmdHis' ), 'content' => '<!-- wp:paragraph --><p>LOCK_SAVED_CONTENT</p><!-- /wp:paragraph -->', 'status' => 'draft' ) );
    wf_check( $created['status'] === 201, 'Dedicated native lock fixture created' ); $id = $created['json']['id']; $report['post'] = $id;
    $first = wf_http( 'journalist', '/wp-admin/post.php?post=' . $id . '&action=edit' ); $lock = ui_lock_value( $id );
    wf_check( str_ends_with( $lock, ':' . $accounts['journalist']['id'] ), 'Opening editor acquires Journalist native lock' );
    $same = wf_http( 'journalist', '/wp-admin/post.php?post=' . $id . '&action=edit' ); wf_check( str_contains( $same['body'], '"isLocked":false' ), 'Same user can reopen saved draft without Take over' ); $lock = ui_lock_value( $id );
    $other = wf_http( 'editor', '/wp-admin/post.php?post=' . $id . '&action=edit' );
    wf_check( str_contains( $other['body'], '"isLocked":true' ) && ui_lock_value( $id ) === $lock, 'Different user sees real concurrent lock without replacing it' );
    preg_match( '/"unlockNonce"\s*:\s*"([a-f0-9]+)"/', $same['body'], $nonce );
    wf_check( ! empty( $nonce[1] ), 'Native unload unlock nonce extracted' );
    $release = wf_http( 'journalist', '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'wp-remove-post-lock', 'post_ID' => $id, 'active_post_lock' => $lock, '_ajax_nonce' => $nonce[1] ), true );
    $grace = (int) explode( ':', ui_lock_value( $id ) )[0] + 150 - time();
    wf_check( trim( $release['body'] ) === '1' && $grace <= 5 && $grace >= -5, 'Native normal exit releases lock with standard five-second grace' );
    // Age only the isolated fixture lock; do not wait 150 seconds or alter the production lock policy.
    update_post_meta( $id, '_edit_lock', ( time() - 151 ) . ':' . $accounts['journalist']['id'] );
    $stale = wf_http( 'editor', '/wp-admin/post.php?post=' . $id . '&action=edit' );
    wf_check( str_contains( $stale['body'], '"isLocked":false' ) && str_ends_with( ui_lock_value( $id ), ':' . $accounts['editor']['id'] ), 'Expired lock is acquired by next user without Take over' );
    $journalist = wf_http( 'journalist', '/wp-admin/post.php?post=' . $id . '&action=edit' );
    preg_match( '/"postLockUtils"\s*:\s*\{\s*"nonce"\s*:\s*"([a-f0-9]+)"/', $journalist['body'], $takeover );
    wf_check( ! empty( $takeover[1] ), 'Native Take over nonce available only to allowed editor' );
    wf_http( 'journalist', '/wp-admin/post.php?post=' . $id . '&action=edit&get-post-lock=1&_wpnonce=' . $takeover[1] );
    $saved = wf_http( 'journalist', '/wp-json/wp/v2/investigations/' . $id . '?context=edit' );
    wf_check( str_ends_with( ui_lock_value( $id ), ':' . $accounts['journalist']['id'] ) && str_contains( $saved['json']['content']['raw'], 'LOCK_SAVED_CONTENT' ), 'Explicit native Take over preserves saved text' );
    $handoff = wf_action_test( 'journalist', $id, 'submit' ); wf_check( $handoff['handoff'] && ! ui_lock_value( $id ), 'Offside submit releases lock for Editor handoff' );
    wf_http( 'editor', '/wp-admin/post.php?post=' . $id . '&action=edit' ); $ready = wf_action_test( 'editor', $id, 'ready' ); wf_check( $ready['handoff'] && ! ui_lock_value( $id ), 'Offside ready releases lock for Publisher handoff' );
    $publisher = wf_http( 'publisher', '/wp-admin/post.php?post=' . $id . '&action=edit' ); $publisher_lock = ui_lock_value( $id );
    // The block editor's React account menu does not render a server-side logout anchor.
    $profile = wf_http( 'publisher', '/wp-admin/profile.php' );
    preg_match( '/href=["\x27]([^"\x27]*action=logout[^"\x27]*)["\x27]/', $profile['body'], $logout );
    wf_check( ! empty( $logout[1] ), 'Native logout link found for Publisher session' );
    wf_http( 'publisher', html_entity_decode( $logout[1] ) );
    wf_check( wf_http( 'publisher', '/wp-json/offside/v1/workflow/' . $id )['status'] >= 400, 'Logout actually ends Publisher authentication' );
    wf_check( ui_lock_value( $id ) === $publisher_lock, 'Logout alone retains native expiring lock; editor unload/handoff is a separate lifecycle step' );
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/editorial-lock-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) ); echo 'Native lock HTTP: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
