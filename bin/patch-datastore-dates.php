<?php
/**
 * Retain the datastore's PHP 7.4 DST fix until it is included in a release.
 *
 * Composer replaces tracked vendor files, so install/update hooks must reapply
 * this compatibility method when the installed release does not provide it.
 */
$target = dirname( __DIR__ ) . '/vendor/hizzle/store/src/Date_Time.php';
$source = file_get_contents( $target );
if ( false === $source ) {
	throw new RuntimeException( 'Could not read the datastore date wrapper.' );
}
if ( preg_match( '/function\s+getTimestamp\s*\(/', $source ) ) {
	return;
}
$method = <<<'PHP'

	/**
	 * Return the instant without recalculating an ambiguous local DST hour.
	 *
	 * PHP before 8.1 can change both the timestamp and offset when the native
	 * getTimestamp() recalculates a named-zone date during the repeated hour.
	 * Formatting U reads the existing instant without that recalculation.
	 *
	 * @return int Unix timestamp.
	 */
	#[\ReturnTypeWillChange]
	public function getTimestamp() {
		return (int) $this->format( 'U' );
	}

PHP;
$newline = false !== strpos( $source, "\r\n" ) ? "\r\n" : "\n";
$anchor = 'class Date_Time extends \DateTime {' . $newline;
if ( 1 !== substr_count( $source, $anchor ) ) {
	throw new RuntimeException( 'The datastore date wrapper changed; review its DST compatibility patch.' );
}
$patched = str_replace( $anchor, $anchor . str_replace( "\n", $newline, $method ) . $newline, $source );
if ( false === file_put_contents( $target, $patched ) ) {
	throw new RuntimeException( 'Could not patch the datastore date wrapper.' );
}
