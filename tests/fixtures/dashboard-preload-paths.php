<?php
/** Standalone URL-generation fixture: no WordPress bootstrap, database, or network access. */
define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
$input = json_decode( stream_get_contents( STDIN ), true );
/** Use the same site timezone as the JavaScript fixture. @return DateTimeZone */
function wp_timezone() {
	global $input;
	return new DateTimeZone( $input['timezone'] );
}
require dirname( __DIR__, 2 ) . '/build/Dashboard/Preload.php';
echo json_encode( Hizzle\Noptin\Dashboard\Preload::get_paths( $input['data'], new DateTimeImmutable( $input['now'] ) ) );