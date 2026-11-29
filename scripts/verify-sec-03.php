<?php
/** Verify the public Query Loop policy on an already patched isolated WordPress. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_MFA', true );
require __DIR__ . '/page-media-test-helpers.php';
if ( ! isset( $offside_restore ) || ! function_exists( 'offside_query_loop_snapshot_safe' ) ) {
    throw new RuntimeException( 'A patched isolated restore is required.' );
}

function ql_paragraph( $text ) {
    return '<!-- wp:paragraph --><p>' . esc_html( $text ) . '</p><!-- /wp:paragraph -->';
}

function ql_post( $role, $type, $title, $body, $lang, $extra = array() ) {
    $response = wf_http( $role, '/wp-json/wp/v2/' . $type, 'POST', $extra + array(
        'title' => $title, 'content' => $body, 'status' => 'draft',
    ) );
    wf_check( $response['status'] === 201, 'Created synthetic ' . $type . ' fixture' );
    $id = (int) $response['json']['id'];
    offside_wf_internal( function () use ( $id, $lang ) {
        pll_set_post_language( $id, $lang );
        update_post_meta( $id, '_offside_fixture', 'sec-03' );
    } );
    return $id;
}

function ql_block( $type, $inherit ) {
    $attrs = wp_json_encode( array( 'query' => array(
        'postType' => $type, 'inherit' => $inherit, 'perPage' => 8, 'order' => 'desc', 'orderBy' => 'date',
    ) ) );
    return '<!-- wp:query ' . $attrs . ' --><div class="wp-block-query">'
        . '<!-- wp:post-template --><!-- wp:post-title /--><!-- wp:post-content /--><!-- /wp:post-template -->'
        . '</div><!-- /wp:query -->';
}

function ql_omits( $html, $markers ) {
    foreach ( $markers as $marker ) {
        if ( str_contains( $html, $marker ) ) { return false; }
    }
    return true;
}

try {
    $run = bin2hex( random_bytes( 4 ) );
    $uk_marker = 'Public uk ' . $run;
    $en_marker = 'Public en ' . $run;
    $other_title = 'Synthetic review title ' . $run;
    $other_body = 'Synthetic review body ' . $run;
    $page_body = 'Public page ' . $run;
    $protected = 'Password-protected page ' . $run;
    $draft_page = 'Private page ' . $run;
    $revision_body = 'Private revision ' . $run;
    $own_body = 'Own editorial body ' . $run;
    $closed_markers = array( $other_title, $other_body, $en_marker, $protected, $draft_page, $revision_body );

    $uk = ql_post( 'journalist', 'investigations', 'UK control ' . $run, ql_paragraph( $uk_marker ), 'uk' );
    $en = ql_post( 'journalist_other', 'investigations', 'EN control ' . $run, ql_paragraph( $en_marker ), 'en' );
    offside_wf_internal( fn() => pll_save_post_translations( array( 'uk' => $uk, 'en' => $en ) ) );
    foreach ( array( 'journalist' => $uk, 'journalist_other' => $en ) as $author => $id ) {
        wf_cycle( $id, $author );
        wf_action_test( 'publisher', $id, 'publish' );
    }
    $change = wf_action_test( 'journalist_other', $en, 'start_change' )['id'];
    wf_check( wf_rest( 'journalist_other', $change, array( 'content' => ql_paragraph( $revision_body ) ), true )['status'] === 200,
        'Retained independent unpublished translation revision' );

    ql_post( 'admin', 'pages', 'Page control ' . $run, ql_paragraph( $page_body ), 'uk', array( 'status' => 'publish' ) );
    ql_post( 'admin', 'pages', $protected, ql_paragraph( $protected ), 'uk', array( 'status' => 'publish', 'password' => wp_generate_password() ) );
    ql_post( 'admin', 'pages', $draft_page, ql_paragraph( $draft_page ), 'uk' );
    $other = ql_post( 'journalist_other', 'investigations', $other_title, ql_paragraph( $other_body ), 'uk' );

    // Ordinary public lists without search terms targeting private fixtures.
    $body = ql_paragraph( $own_body ) . ql_block( 'investigation', false )
        . '<!-- wp:group --><div class="wp-block-group">' . ql_block( 'page', true ) . '</div><!-- /wp:group -->';
    $own = ql_post( 'journalist', 'investigations', 'Query Loop control ' . $run, $body, 'uk' );
    wf_check( ! offside_query_loop_snapshot_safe( array( 'core' => array( 'post_content' => $body ) ) ),
        'A legacy Query Loop candidate requires review under the current policy' );
    wf_check( offside_query_loop_snapshot_safe( array( 'core' => array( 'post_content' => ql_paragraph( $own_body ) ) ) ),
        'Legacy candidates without a Query Loop retain their approvals' );
    foreach ( array( 'draft', 'pending', 'offside_approved' ) as $stage ) {
        if ( $stage === 'pending' ) { wf_action_test( 'journalist_other', $other, 'submit' ); }
        if ( $stage === 'offside_approved' ) {
            wf_action_test( 'editor', $other, 'ready' );
            wf_action_test( 'publisher', $other, 'approve' );
        }
        wf_check( wf_state_test( 'editor', $other )['status'] === $stage, "Private control is in $stage" );
        $direct = wf_http( 'journalist', '/wp-json/wp/v2/investigations/' . $other );
        wf_check( $direct['status'] >= 400 && $direct['status'] < 500 && ql_omits( $direct['body'], $closed_markers ),
            "Direct read keeps $stage private" );
        $preview = wf_http( 'journalist', wf_state_test( 'journalist', $own )['preview'] );
        wf_check( $preview['status'] === 200 && str_contains( $preview['headers']['cache-control'] ?? '', 'no-store' )
            && str_contains( $preview['body'], $own_body ) && str_contains( $preview['body'], $uk_marker )
            && str_contains( $preview['body'], $page_body ) && ql_omits( $preview['body'], $closed_markers ), "Own Preview renders only the expected public selections in $stage" );
        $rest = wf_http( 'journalist', '/wp-json/wp/v2/investigations/' . $own . '?context=edit' );
        $rendered = $rest['json']['content']['rendered'] ?? '';
        wf_check( $rest['status'] === 200 && str_contains( $rendered, $own_body ) && str_contains( $rendered, $uk_marker )
            && str_contains( $rendered, $page_body ) && ql_omits( $rendered, $closed_markers ), "REST rendered content uses the same public policy in $stage" );
    }
    wf_cycle( $own );
    clean_post_cache( $own );
    $candidate = get_post_meta( $own, '_offside_wf_candidate', true );
    wf_check( ( $candidate['public_query_policy'] ?? null ) === 1 && str_contains( $candidate['content_html'], $uk_marker )
        && ql_omits( $candidate['content_html'], $closed_markers ), 'Approved snapshot records public selection only' );
    $published = wf_action_test( 'publisher', $own, 'publish' );
    $live = wf_http( 'anon', $published['public_url'] );
    wf_check( $live['status'] === 200 && str_contains( $live['body'], $own_body ) && str_contains( $live['body'], $uk_marker )
        && str_contains( $live['body'], $page_body ) && ql_omits( $live['body'], $closed_markers ), 'Only public selections survive publication' );
    clean_post_cache( $en );
    $en_live = wf_http( 'anon', get_permalink( $en ) );
    wf_check( $en_live['status'] === 200 && str_contains( $en_live['body'], $en_marker )
        && ! str_contains( $en_live['body'], $revision_body ), 'English publication remains independently visible' );
} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
echo 'SEC-03 checks: ' . count( $report['checks'] ) . "; passed\n";
