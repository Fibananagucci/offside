<?php
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true );
require __DIR__ . '/verify-editorial.php';
$previous = json_decode( file_get_contents( $local . '/editorial-verification.json' ), true );
$source = $previous['source']; $copy = $previous['publisher_pending_copy']; $en = $fixture['posts']['en'];
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array() );
try {
    wf_check( $previous['status'] === 'passed', 'Primary 116-check editorial run passed' );
    $live = wf_http( 'anon', $previous['public_url'] ); preg_match( '~<article\b.*?</article>~s', $live['body'], $before ); $before = $before[0];
    if ( wf_state_test( 'editor', $en )['status'] === 'pending' ) { wf_action_test( 'editor', $en, 'return' ); }
    $html = wf_http( 'journalist', '/wp-admin/post.php?post=' . $en . '&action=edit' );
    preg_match( '/name="_wpnonce"[^>]*value="([^"]+)"/', $html['body'], $nonce );
    preg_match( '/name="_pll_nonce"[^>]*value="([^"]+)"/', $html['body'], $pll_nonce );
    wf_check( ! empty( $nonce[1] ) && ! empty( $pll_nonce[1] ), 'Real post form and Polylang nonces found' );
    $save = wf_http( 'journalist', '/wp-admin/post.php', 'POST', array( 'action' => 'editpost', 'post_ID' => $en, 'post_type' => 'investigation', 'post_status' => 'draft', '_wpnonce' => $nonce[1], '_pll_nonce' => $pll_nonce[1], 'post_title' => 'WF_BROWSER_FORM_EN', 'content' => '<!-- wp:paragraph --><p>WF_BROWSER_PRIVATE_EN</p><!-- /wp:paragraph -->', 'post_lang_choice' => 'en', 'post_tr_lang' => array( 'uk' => $source ) ), true );
    if ( $save['status'] !== 200 ) { preg_match( '~<div class="wp-die-message">(.*?)</div>~s', $save['body'], $failure ); echo 'Form diagnostic HTTP ' . $save['status'] . ': ' . wp_strip_all_tags( $failure[1] ?? substr( $save['body'], -1200 ) ) . "\n"; }
    wf_check( $save['status'] === 200, 'Journalist classic save preserves existing link to differently authored published translation' );
    $saved = wf_http( 'journalist', '/wp-json/wp/v2/investigations/' . $en . '?context=edit' );
    wf_check( $saved['json']['title']['raw'] === 'WF_BROWSER_FORM_EN' && str_contains( $saved['json']['content']['raw'], 'WF_BROWSER_PRIVATE_EN' ), 'Classic form actually persisted English text independently' );
    wf_live_equal( $previous['public_url'], $before, 'Classic save of EN does not alter the UK public article' );
    wf_action_test( 'journalist', $en, 'submit' );
    $list = wf_http( 'editor', '/wp-admin/edit.php?post_type=offside_change' );
    preg_match( '/name="_inline_edit"[^>]*value="([^"]+)"/', $list['body'], $inline );
    wf_check( ! empty( $inline[1] ), 'Editorial queue Quick Edit nonce found' );
    $quick = wf_http( 'editor', '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'inline-save', '_inline_edit' => $inline[1], 'post_ID' => $copy, 'post_type' => 'offside_change', 'screen' => 'edit-offside_change', 'post_view' => 'list', '_status' => 'draft', 'post_title' => 'WF_QUICK_EDIT_PENDING' ), true );
    $copy_data = wf_http( 'editor', '/wp-json/wp/v2/investigation-changes/' . $copy . '?context=edit' );
    wf_check( $quick['status'] === 200 && $copy_data['json']['title']['raw'] === 'WF_QUICK_EDIT_PENDING', 'Quick Edit edits a private draft copy while preserving its origin' );
    wf_live_equal( $previous['public_url'], $before, 'Quick Edit of an editorial copy leaves complete public article unchanged' );
    $topic = wf_http( 'editor', '/wp-json/wp/v2/investigation-topics/' . $fixture['topics']['new_uk'], 'POST', array( 'name' => 'FORBIDDEN GLOBAL TOPIC CHANGE' ) );
    wf_check( $topic['status'] === 403, 'A topic used in a publication cannot be silently renamed' );
    $public_data = wf_http( 'anon', '/wp-json/wp/v2/investigations/' . $source );
    $media = wf_http( 'publisher', '/wp-json/wp/v2/media/' . $public_data['json']['featured_media'], 'DELETE', array( 'force' => true ) );
    wf_check( $media['status'] >= 400 && $media['status'] < 500, 'Publisher cannot delete immutable published media' );
    wf_live_equal( $previous['public_url'], $before, 'Shared-data modification attempts leave the public article unchanged' );
    $foreign = $fixture['posts']['foreign'];
    wf_cycle( $foreign, 'journalist_other' );
    $foreign_public = wf_action_test( 'publisher', $foreign, 'publish' );
    $translation = wf_action_test( 'journalist_other', $foreign, 'create_translation' );
    $translated = wf_http( 'journalist_other', '/wp-json/wp/v2/investigations/' . $translation['id'] . '?context=edit' );
    wf_check( $translated['status'] === 200 && $translated['json']['status'] === 'draft', 'A new translation of a locked published original starts as an independent draft' );
    clean_post_cache( $foreign );
    wf_check( pll_get_post( $foreign, 'en' ) === $translation['id'] && get_post_status( $foreign ) === 'publish', 'Creating translation preserves the source ID and its publication status' );
    wf_check( ! str_contains( wf_http( 'anon', $foreign_public['public_url'] )['body'], 'hreflang="en"' ), 'New translation draft is absent from the published source language links' );
    $report['status'] = 'passed';
} catch ( Throwable $error ) { $report['status'] = 'failed'; $report['error'] = $error->getMessage(); echo 'FAIL: ' . $error->getMessage() . "\n"; }
file_put_contents( $local . '/editorial-followup-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'Editorial follow-up: ' . count( $report['checks'] ) . ' checks; ' . $report['status'] . ".\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
