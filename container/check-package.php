<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$base = dirname( __DIR__ ) . '/demo/';
$manifest = json_decode( file_get_contents( $base . 'manifest.json' ), true, 512, JSON_THROW_ON_ERROR );
if ( count( $manifest['files'] ?? array() ) !== 11 ) { throw new RuntimeException( 'Expected eleven demo package files.' ); }
foreach ( $manifest['files'] as $file ) {
    if ( ! preg_match( '~^(data\.json|assets/[a-zA-Z0-9._-]+\.(pdf|webp))$~D', $file['path'] ) ||
        ! is_file( $base . $file['path'] ) || hash_file( 'sha256', $base . $file['path'] ) !== $file['sha256'] ) {
        throw new RuntimeException( 'Demo package checksum mismatch.' );
    }
}
echo "All eleven public demo package files verified.\n";
