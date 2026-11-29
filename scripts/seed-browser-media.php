<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$dir = dirname( __DIR__ ) . '/.local/browser-fixtures';
if ( ! is_dir( $dir ) ) { mkdir( $dir, 0700, true ); }
foreach ( array( 'old' => array( 30, 70, 140 ), 'new' => array( 180, 70, 20 ) ) as $label => $rgb ) {
    $file = $dir . '/ui-' . $label . '-0711.png';
    if ( file_exists( $file ) ) { continue; }
    $image = imagecreatetruecolor( 1200, 700 ); imagefill( $image, 0, 0, imagecolorallocate( $image, ...$rgb ) );
    imagestring( $image, 5, 80, 150, 'OFFSIDE SYNTHETIC UI ' . strtoupper( $label ) . ' - 2026-11-07', imagecolorallocate( $image, 255, 255, 255 ) );
    imagepng( $image, $file ); imagedestroy( $image );
}
echo "Synthetic browser upload fixtures ready in .local/browser-fixtures.\n";
