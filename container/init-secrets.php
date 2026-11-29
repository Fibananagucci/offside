<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
umask( 0077 );
foreach ( array( '/run/offside-app', '/run/offside-root' ) as $directory ) {
    $path = $directory . '/password';
    if ( ! is_dir( $directory ) || is_link( $directory ) || is_link( $path ) ) { throw new RuntimeException( 'Dedicated secret volume required.' ); }
    if ( ! is_file( $path ) ) {
        $handle = fopen( $path, 'x' );
        if ( ! $handle || fwrite( $handle, bin2hex( random_bytes( 32 ) ) ) !== 64 ) { throw new RuntimeException( 'Cannot create private database secret.' ); }
        fclose( $handle );
    }
    if ( ! preg_match( '/^[a-f0-9]{64}$/D', file_get_contents( $path ) ) ) { throw new RuntimeException( 'Existing database secret is invalid; preserved for review.' ); }
    // MariaDB switches from root to its mysql uid before reading *_PASSWORD_FILE.
    chmod( $directory, 0755 ); chmod( $path, 0444 );
}
echo "Dedicated demo database secrets ready; values are not logged.\n";
