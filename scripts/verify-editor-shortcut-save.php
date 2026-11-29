<?php
/** Native save/role regression only, never real keyboard or browser acceptance. */
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php';
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'checks' => array(), 'status' => 'running', 'real_keyboard_acceptance' => false );
try {
    $create = wf_http( 'journalist', '/wp-json/wp/v2/investigations', 'POST', array( 'title' => 'CTRL S QA ' . gmdate( 'YmdHis' ), 'content' => '<!-- wp:paragraph --><p>CTRL_S_INITIAL_PARAGRAPH</p><!-- /wp:paragraph -->', 'status' => 'draft' ) );
    wf_check( $create['status'] === 201, 'Fresh synthetic shortcut fixture created, previous material preserved' ); $id = $create['json']['id']; $report['post'] = $id;
    foreach ( array( 'journalist', 'editor' ) as $role ) {
        $save = wf_rest( $role, $id, array( 'content' => '<!-- wp:paragraph --><p>CTRL_S_SAVED_' . $role . '</p><!-- /wp:paragraph -->' ) );
        wf_check( $save['status'] === 200 && $save['json']['status'] === 'draft', $role . ' native save keeps Draft without submitting' );
        wf_action_test( $role, $id, 'approve', 403 );
        wf_check( wf_rest( $role, $id, array( 'status' => 'publish' ) )['status'] === 403, $role . ' still cannot publish with native save' );
    }
    wf_cycle( $id );
    $approved = wf_state_test( 'publisher', $id ); wf_check( $approved['status'] === 'offside_approved', 'Explicit workflow approval remains available only after Editor review' );
    $save = wf_rest( 'publisher', $id, array( 'meta' => array( '_offside_key_findings' => 'CTRL_S_PUBLISHER_SAVED_AFTER_APPROVED' ) ) );
    wf_check( $save['status'] === 200 && $save['json']['status'] === 'draft', 'Publisher native save of Approved revokes approval to Draft' );
    wf_action_test( 'publisher', $id, 'publish', 403 );
    $private = wf_http( 'anon', '/?post_type=investigation&p=' . $id );
    wf_check( $private['status'] === 404 && ! str_contains( $private['body'], 'CTRL_S_SAVED' ), 'Native save did not publish private fixture' );
    $other = wf_rest( 'journalist_other', $id, array( 'content' => 'FORBIDDEN_SHORTCUT_EDIT' ) );
    wf_check( $other['status'] === 403, 'Unrelated Journalist cannot save this material' );
    $editor = wf_http( 'editor', '/wp-admin/post.php?post=' . $id . '&action=edit' );
    wf_check( str_contains( $editor['body'], 'editor-save-shortcut.js?ver=0.5.1' ) && str_contains( $editor['body'], 'editor.js?ver=0.5.1' ), 'Editor loads both updated shortcut and editor assets with new cache version' );
    foreach ( array( '/', '/wp-admin/edit.php?post_type=investigation' ) as $path ) { wf_check( ! str_contains( wf_http( 'editor', $path )['body'], 'editor-save-shortcut.js' ), 'Shortcut is not installed outside editor: ' . $path ); }
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/editor-shortcut-save-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) ); echo 'Native save HTTP: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
