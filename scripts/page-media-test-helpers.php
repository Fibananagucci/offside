<?php
/** Local synthetic Page media test utilities. No credentials are printed. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php';
function pm_inputs( $run ) {
    global $local;
    $dir = $local . '/browser-fixtures'; wp_mkdir_p( $dir );
    $png = $dir . '/page-media-' . $run . '.png'; $pdf_file = $dir . '/page-media-' . $run . '.pdf';
    if ( ! is_file( $png ) ) {
        $im = imagecreatetruecolor( 1800, 1000 ); imagefill( $im, 0, 0, imagecolorallocate( $im, 38, 70, 90 ) );
        imagestring( $im, 5, 70, 120, 'OFFSIDE SYNTHETIC PAGE MEDIA ' . $run, imagecolorallocate( $im, 255, 255, 255 ) ); imagepng( $im, $png ); imagedestroy( $im );
    }
    if ( ! is_file( $pdf_file ) ) {
        $stream = 'BT /F1 16 Tf 50 730 Td (OFFSIDE SYNTHETIC PAGE PDF ' . $run . ') Tj ET';
        $objects = array( '<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', '<< /Length ' . strlen( $stream ) . ">>\nstream\n" . $stream . "\nendstream" );
        $pdf = "%PDF-1.4\n"; $offsets = array( 0 );
        foreach ( $objects as $n => $object ) { $offsets[] = strlen( $pdf ); $pdf .= ( $n + 1 ) . " 0 obj\n" . $object . "\nendobj\n"; }
        $xref = strlen( $pdf ); $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        foreach ( array_slice( $offsets, 1 ) as $offset ) { $pdf .= sprintf( "%010d 00000 n \n", $offset ); }
        $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n"; file_put_contents( $pdf_file, $pdf );
    }
    return array( 'image' => $png, 'pdf' => $pdf_file );
}
function pm_upload( $file, $parent ) {
    global $accounts;
    static $client, $nonce;
    if ( ! $client ) {
        $client = curl_init(); curl_setopt_array( $client, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEFILE => '' ) );
        if ( defined( 'OFFSIDE_EDITORIAL_MFA' ) && OFFSIDE_EDITORIAL_MFA ) {
            offside_mfa_test_login( $client, $accounts['admin'] );
        } else {
            curl_setopt( $client, CURLOPT_URL, home_url( '/wp-login.php' ) ); curl_exec( $client );
            curl_setopt_array( $client, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query( array( 'log' => $accounts['admin']['login'], 'pwd' => $accounts['admin']['password'], 'testcookie' => '1', 'redirect_to' => home_url( '/wp-admin/' ) ) ) ) ); curl_exec( $client );
        }
        curl_setopt_array( $client, array( CURLOPT_HTTPGET => true, CURLOPT_URL => home_url( '/wp-admin/post-new.php?post_type=page' ) ) ); $html = curl_exec( $client );
        preg_match( '/createNonceMiddleware\(\s*["\x27]([a-f0-9]+)["\x27]/', $html, $m ); $nonce = $m[1] ?? '';
        if ( ! $nonce ) { throw new RuntimeException( 'Page uploader REST nonce unavailable.' ); }
    }
    curl_setopt_array( $client, array( CURLOPT_URL => home_url( '/wp-json/wp/v2/media' ), CURLOPT_POST => true, CURLOPT_HTTPHEADER => array( 'X-WP-Nonce: ' . $nonce ), CURLOPT_POSTFIELDS => array( 'file' => new CURLFile( $file ), 'post' => $parent, 'title' => 'SYNTHETIC_PRIVATE_MEDIA_' . basename( $file ), 'caption' => 'SYNTHETIC_PRIVATE_CAPTION_' . basename( $file ), 'alt_text' => 'SYNTHETIC_PRIVATE_ALT_' . basename( $file ) ) ) );
    $body = curl_exec( $client ); $status = curl_getinfo( $client, CURLINFO_HTTP_CODE ); $item = json_decode( $body, true );
    if ( $status !== 201 || empty( $item['id'] ) ) { throw new RuntimeException( 'Native media upload failed: HTTP ' . $status . ' ' . ( $item['message'] ?? curl_error( $client ) ) ); }
    return $item;
}
function pm_content( $marker, $image, $pdf, $caption = 'SYNTHETIC_BLOCK_CAPTION_UK' ) {
    return '<!-- wp:paragraph --><p>' . esc_html( $marker ) . '</p><!-- /wp:paragraph -->' .
        '<!-- wp:image {"id":' . $image['id'] . ',"sizeSlug":"large","linkDestination":"none"} --><figure class="wp-block-image size-large"><img src="' . esc_url( $image['source_url'] ) . '" alt="SYNTHETIC BLOCK ALT" class="wp-image-' . $image['id'] . '"/><figcaption class="wp-element-caption">' . esc_html( $caption ) . '</figcaption></figure><!-- /wp:image -->' .
        '<!-- wp:file {"id":' . $pdf['id'] . ',"href":"' . esc_url( $pdf['source_url'] ) . '","displayPreview":false} --><div class="wp-block-file"><a href="' . esc_url( $pdf['source_url'] ) . '">SYNTHETIC PDF DOCUMENT</a><a href="' . esc_url( $pdf['source_url'] ) . '" class="wp-block-file__button wp-element-button" download>Download</a></div><!-- /wp:file -->';
}
