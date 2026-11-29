<?php
/** Test the attachment notice and native media paths against an isolated restore. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
require __DIR__ . '/mfa-test-lib.php';

if ( ! isset( $offside_restore ) ) { throw new RuntimeException( 'SEC-02 fixtures require an isolated restore.' ); }
$local = dirname( __DIR__ ) . '/.local';
$accounts = json_decode( file_get_contents( $local . '/mfa/fixtures.json' ), true, 512, JSON_THROW_ON_ERROR );
$run = bin2hex( random_bytes( 4 ) );
$notice = '<div class="notice notice-error offside-media-clean-notice">';
$diagnostics = array( 'SYNTHETIC SEC02 A C:/synthetic/private/a.png', 'SYNTHETIC SEC02 B C:/synthetic/private/b.png' );

function sec02_check( $passed, $label ) {
    if ( ! $passed ) { throw new RuntimeException( $label ); }
    echo "PASS: $label\n";
}

function sec02_client( $account ) {
    $client = mf_client();
    offside_mfa_test_login( $client, $account );
    $nonce = mf_http( $client, '/wp-admin/admin-ajax.php?action=rest-nonce' );
    $nonce_value = trim( $nonce['body'] );
    if ( $nonce['status'] !== 200 || ! preg_match( '/^[a-f0-9]{10}$/D', $nonce_value ) ) {
        throw new RuntimeException( 'Valid editor REST nonce required.' );
    }
    return array( $client, array( 'X-WP-Nonce: ' . $nonce_value ) );
}

function sec02_upload( $actor, $file, $parent ) {
    list( $client, $headers ) = $actor;
    curl_setopt_array( $client, array(
        CURLOPT_URL => home_url( '/wp-json/wp/v2/media' ),
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => array( 'file' => new CURLFile( $file ), 'post' => (string) $parent ),
    ) );
    $body = curl_exec( $client );
    return array( curl_getinfo( $client, CURLINFO_HTTP_CODE ), json_decode( $body ?: '', true ) );
}

function sec02_edit( $id ) {
    return '/wp-admin/post.php?action=edit&post=' . (int) $id;
}

function sec02_notice_check( $client, $path, $expected, $label ) {
    global $notice, $diagnostics;
    $response = mf_http( $client, $path );
    $shown = substr_count( $response['body'], $notice );
    $safe = ! str_contains( $response['body'], $diagnostics[0] )
        && ! str_contains( $response['body'], $diagnostics[1] )
        && ! str_contains( $response['body'], 'C:/synthetic/private/' );
    sec02_check( $shown === (int) $expected && $safe,
        sprintf( '%s (HTTP %d, notice count %d, safe body %d)', $label, $response['status'], $shown, $safe ) );
    if ( $expected ) {
        sec02_check( $response['status'] === 200 && str_contains( $response['headers']['cache-control'] ?? '', 'no-store' ),
            "$label uses an uncached edit response" );
    }
    return $response;
}

try {
    $actors = array();
    foreach ( array( 'journalist', 'journalist_other', 'editor', 'publisher', 'admin' ) as $role ) {
        $account = $accounts[$role];
        if ( ! get_user_meta( $account['id'], 'offside_mfa_fixture', true ) || ! user_can( $account['id'], 'upload_files' ) ) {
            throw new RuntimeException( 'Expected marked roles with upload capability.' );
        }
        $actors[$role] = sec02_client( $account );
    }

    $author = $actors['journalist'];
    $draft = mf_http( $author[0], '/wp-json/wp/v2/investigations',
        array( 'title' => 'SYNTHETIC SEC-02 ' . $run, 'status' => 'draft' ), true, $author[1] );
    sec02_check( $draft['status'] === 201, 'A marked test Journalist creates a native Draft after MFA' );
    $parent = (int) $draft['json']['id'];
    offside_wf_internal( function () use ( $parent ) {
        pll_set_post_language( $parent, 'uk' );
        update_post_meta( $parent, '_offside_fixture', 'sec-02' );
    } );
    $file = "$local/sec02-$run.png";
    $image = imagecreatetruecolor( 400, 260 );
    imagefill( $image, 0, 0, imagecolorallocate( $image, 24, 63, 101 ) );
    imagestring( $image, 5, 20, 40, $run, imagecolorallocate( $image, 250, 249, 240 ) );
    imagepng( $image, $file );
    imagedestroy( $image );
    list( $status, $uploaded ) = sec02_upload( $author, $file, $parent );
    sec02_check( $status === 201 && ! empty( $uploaded['id'] ), 'Native PNG upload succeeds after MFA' );
    $id = (int) $uploaded['id'];
    $clean = offside_clean_cached( get_attached_file( $id ) );
    $private = mf_http( $author[0], $uploaded['source_url'] );
    sec02_check( ! is_wp_error( $clean ) && $private['status'] === 200
        && hash( 'sha256', $private['body'] ) === $clean['sha256'], 'Owner receives the certified file' );
    sec02_check( mf_http( mf_client(), $uploaded['source_url'] )['status'] === 404, 'Private file remains unavailable anonymously' );
    $clean_edit = sec02_notice_check( $author[0], sec02_edit( $id ), false, 'Clean attachment has no failure notice' );
    sec02_check( $clean_edit['status'] === 200, 'Uploader can open the native attachment editor' );

    $alias = offside_wf_internal( fn() => wp_insert_attachment(
        array( 'post_title' => 'Synthetic assigned attachment ' . $run, 'post_mime_type' => 'image/png',
            'post_author' => $accounts['editor']['id'], 'post_status' => 'inherit' ),
        get_attached_file( $id ), $parent, true
    ) );
    if ( is_wp_error( $alias ) || ! $alias ) { throw new RuntimeException( 'Synthetic attachment required.' ); }
    offside_wf_internal( function () use ( $id, $alias, $parent, $diagnostics ) {
        wp_update_attachment_metadata( $alias, wp_get_attachment_metadata( $id, true ) );
        pll_set_post_language( $alias, 'uk' );
        update_post_meta( $id, '_offside_clean_error', $diagnostics[0] );
        update_post_meta( $alias, '_offside_clean_error', $diagnostics[1] );
        update_post_meta( $parent, '_offside_clean_error', $diagnostics[1] );
    } );

    foreach ( array( 'journalist', 'editor', 'publisher', 'admin' ) as $role ) {
        sec02_notice_check( $actors[$role][0], sec02_edit( $id ), true, "$role sees only the generic notice on an editable attachment" );
    }
    sec02_notice_check( $actors['editor'][0], sec02_edit( $alias ), true, 'A second diagnostic also renders only the generic notice' );
    $assigned = mf_http( $author[0], '/wp-admin/admin-ajax.php', array( 'action' => 'get-attachment', 'id' => $alias ) );
    sec02_check( $assigned['status'] === 200 && ! empty( $assigned['json']['success'] )
        && (int) ( $assigned['json']['data']['id'] ?? 0 ) === $alias,
        'A Journalist can still read media assigned to their own material in Media Library' );
    $assigned_rest = mf_http( $author[0], "/wp-json/wp/v2/media/$alias", null, false, $author[1] );
    sec02_check( $assigned_rest['status'] === 200 && (int) ( $assigned_rest['json']['id'] ?? 0 ) === $alias
        && ! str_contains( $assigned_rest['body'], 'SYNTHETIC SEC02' ), 'The assigned REST record is readable without internal diagnostics' );
    $blocked = sec02_notice_check( $author[0], sec02_edit( $alias ), false, 'Read permission alone does not grant the editing notice' );
    sec02_check( $blocked['status'] === 403, 'WordPress rejects editing the assigned but non-editable attachment' );
    $foreign = sec02_notice_check( $actors['journalist_other'][0], sec02_edit( $id ), false, 'Another Journalist with upload permission sees neither notice nor diagnostic' );
    sec02_check( $foreign['status'] === 403, 'WordPress rejects editing the unrelated private attachment' );

    $pending = mf_client();
    $challenge = mf_password( $pending, $accounts['journalist'] );
    sec02_check( str_contains( $challenge['body'], 'wp-auth-nonce' ), 'Password step reaches a native MFA challenge without completing it' );
    $pending_response = sec02_notice_check( $pending, sec02_edit( $id ), false, 'The MFA challenge session receives no attachment notice' );
    sec02_check( str_contains( $pending_response['url'], '/wp-login.php' ), 'The unfinished MFA session does not enter the editor' );

    sec02_notice_check( $author[0], sec02_edit( $parent ), false, 'A non-attachment edit screen never renders the notice' );
    sec02_notice_check( $author[0], sec02_edit( PHP_INT_MAX ), false, 'A missing attachment gives no diagnostic' );
    sec02_notice_check( $author[0], '/wp-admin/upload.php?mode=list', false, 'Media Library list shows no record-specific notice' );

    $bad = "$local/sec02-$run.pdf";
    file_put_contents( $bad, "%PDF-1.4\nSYNTHETIC invalid document\n" );
    list( $status, $rejected ) = sec02_upload( $author, $bad, $parent );
    sec02_check( $status >= 400 && str_contains( $rejected['message'] ?? '', 'Offside' ) && empty( $rejected['source_url'] ),
        'A malformed PDF still fails with the normal upload error and no attachment URL' );
} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
