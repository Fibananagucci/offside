<?php
/** Focused local audit: real MFA clients, fresh synthetic records, no policy changes. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
wp_mkdir_p( $local . '/audit' );
$run = gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 2 ) );
$report = array( 'status' => 'running', 'run' => $run, 'checks' => array(), 'findings' => array(), 'browser_acceptance' => false );
try {
    $draft = wf_http( 'journalist', '/wp-json/wp/v2/investigations', 'POST', array( 'title' => 'SYNTHETIC AUDIT PRIVATE ' . $run, 'content' => '<!-- wp:paragraph --><p>AUDIT_PRIVATE_BODY_' . $run . '</p><!-- /wp:paragraph -->', 'status' => 'draft' ) );
    wf_check( $draft['status'] === 201, 'Fresh audit Draft created after native MFA' ); $id = $draft['json']['id']; $report['draft'] = $id;
    offside_wf_internal( function () use ( $id ) { pll_set_post_language( $id, 'uk' ); } );
    foreach ( array( 'journalist', 'editor' ) as $role ) {
        $edit = wf_http( $role, '/wp-admin/post.php?post=' . $id . '&action=edit' );
        preg_match( '/name="_wpnonce"[^>]*value="([^"]+)"/', $edit['body'], $nonce );
        wf_check( ! empty( $nonce[1] ), $role . ' native post form nonce available after MFA' );
        $form = wf_http( $role, '/wp-admin/post.php', 'POST', array( 'action' => 'editpost', 'post_ID' => $id, 'post_type' => 'investigation', 'post_status' => 'publish', '_wpnonce' => $nonce[1], 'post_title' => 'FORBIDDEN AUDIT FORM' ), true );
        wf_check( $form['status'] === 403, $role . ' native post form cannot bypass approval' );
        $list = wf_http( $role, '/wp-admin/edit.php?post_type=investigation' ); preg_match( '/name="_inline_edit"[^>]*value="([^"]+)"/', $list['body'], $inline );
        wf_check( ! empty( $inline[1] ), $role . ' native Quick Edit nonce available' );
        $quick = wf_http( $role, '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'inline-save', '_inline_edit' => $inline[1], 'post_ID' => $id, 'post_type' => 'investigation', '_status' => 'publish', 'post_title' => 'FORBIDDEN AUDIT QUICK' ), true );
        wf_check( $quick['status'] === 403, $role . ' Quick Edit cannot bypass approval' );
    }
    // Search templates legitimately echo the query. Query only the run suffix,
    // then test for the full stored body, not the echoed user input.
    foreach ( array( '/?p=' . $id, '/?post_type=investigation&p=' . $id, '/?preview=true&p=' . $id, '/wp-json/wp/v2/investigations/' . $id, '/wp-json/wp/v2/investigations/' . $id . '?context=edit', '/?rest_route=/wp/v2/investigations/' . $id, '/?s=' . $run, '/?feed=rss2', '/wp-json/wp/v2/search?search=' . $run ) as $path ) {
        $x = wf_http( 'anon', $path ); wf_check( ! str_contains( $x['body'], 'AUDIT_PRIVATE_BODY_' . $run ), 'Anonymous surface excludes Draft body: ' . $path );
    }
    $own = wf_state_test( 'journalist', $id ); $preview = wf_http( 'journalist', $own['preview'] );
    wf_check( str_contains( $preview['body'], 'AUDIT_PRIVATE_BODY_' . $run ) && str_contains( $preview['headers']['cache-control'] ?? '', 'no-store' ), 'Native protected Preview after full MFA is readable and no-store' );
    foreach ( array( 'anon', 'journalist_other' ) as $role ) { $x = wf_http( $role, $own['preview'] ); wf_check( ! str_contains( $x['body'], 'AUDIT_PRIVATE_BODY_' . $run ) && $x['status'] >= 400, $role . ' cannot reuse Preview after authorized read' ); }
    $x = wf_http( 'journalist_other', '/wp-json/wp/v2/investigations/' . $id . '?context=edit' ); wf_check( $x['status'] >= 400 && ! str_contains( $x['body'], 'AUDIT_PRIVATE_BODY_' . $run ), 'Other Journalist after MFA cannot read foreign Draft via REST' );
    $cookie = mf_client(); $challenge = mf_password( $cookie, $accounts['journalist'] );
    wf_check( str_contains( $challenge['body'], 'wp-auth-nonce' ), 'Password still stops at native MFA challenge' );
    $x = mf_http( $cookie, '/wp-json/wp/v2/users/me' ); wf_check( $x['status'] >= 400 && empty( $x['json']['id'] ), 'Incomplete MFA has no REST identity' );
    $wrong = mf_factor( $cookie, $challenge, 'wrong-code' ); wf_check( ! str_contains( $wrong['body'], 'wpadminbar' ), 'Wrong factor does not enter CMS' );
    wf_check( ! wp_is_application_passwords_available() && ! apply_filters( 'xmlrpc_enabled', true ), 'Alternative API password authentication remains disabled' );
    $xss = wf_rest( 'journalist', $id, array( 'content' => '<!-- wp:paragraph --><p onclick="alert(1)">SYNTHETIC AUDIT SAFE<script>alert(1)</script><a href="javascript:alert(1)">link</a></p><!-- /wp:paragraph -->', 'meta' => array( '_offside_key_findings' => '<script>AUDIT_XSS</script>safe', '_offside_seo_description' => '<img src=x onerror=alert(1)>description' ) ) );
    wf_check( $xss['status'] === 200 && ! preg_match( '/<script|onclick=|href="javascript:/i', $xss['json']['content']['raw'] ), 'Journalist content passes native KSES; executable input is stripped' );
    wf_check( ! str_contains( $xss['json']['meta']['_offside_key_findings'] ?? '', '<script' ) && ! str_contains( $xss['json']['meta']['_offside_seo_description'] ?? '', '<img' ), 'Editorial and SEO fields strip executable markup' );
    // Reproduce the outstanding pre-publication attachment alias case on NEW bytes only.
    $inputs = pm_inputs( 'audit-alias-' . $run ); $image = pm_upload( $inputs['image'], $id );
    $alias = offside_wf_internal( function () use ( $image, $accounts, $run ) {
        $id = wp_insert_attachment( array( 'post_title' => 'SYNTHETIC UNSELECTED ALIAS ' . $run, 'post_excerpt' => 'UNSELECTED_ALIAS_PRIVATE_' . $run, 'post_mime_type' => 'image/png', 'post_author' => $accounts['journalist']['id'], 'post_status' => 'inherit' ), get_attached_file( $image['id'] ), 0 );
        wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $image['id'] ) ); return $id;
    } );
    $report['alias'] = array( 'original' => $image['id'], 'unselected_record' => $alias );
    $before = wf_http( 'anon', '/wp-json/wp/v2/media/' . $alias ); wf_check( $before['status'] === 404 && ! str_contains( $before['body'], 'UNSELECTED_ALIAS_PRIVATE_' ), 'Unselected fresh alias metadata is initially private' );
    $content = '<!-- wp:image {"id":' . $image['id'] . '} --><figure class="wp-block-image"><img class="wp-image-' . $image['id'] . '" src="' . esc_url( $image['source_url'] ) . '" alt="SYNTHETIC AUDIT"/></figure><!-- /wp:image -->';
    wf_check( wf_rest( 'journalist', $id, array( 'content' => $content ) )['status'] === 200, 'Only the original attachment is selected in the block' );
    $report['alias']['resolved_media_ids'] = offside_wf_media_ids( $id ); wf_cycle( $id ); wf_action_test( 'publisher', $id, 'publish' );
    $after = wf_http( 'anon', '/wp-json/wp/v2/media/' . $alias ); $leaked = str_contains( $after['body'], 'UNSELECTED_ALIAS_PRIVATE_' . $run );
    $report['alias']['public_status_after'] = $after['status']; $report['alias']['private_caption_leaked'] = $leaked;
    if ( $leaked ) { $report['findings'][] = array( 'id' => 'LOCAL-01', 'priority' => 'P1', 'problem' => 'Investigation URL resolution grants an unselected private alias record on first publication', 'synthetic_only' => true ); echo "FINDING: LOCAL-01 unselected alias metadata released\n"; }
    else { wf_check( ! offside_media_public( $alias ) && $after['status'] >= 400, 'Unselected alias stays private after publication' ); }
    $report['status'] = $report['findings'] ? 'findings' : 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/audit/security-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) );
echo 'Audit security checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
