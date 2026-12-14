<?php

use PHPUnit\Framework\TestCase;

/** Checks which files ship with the packaged plugin. */
class Test_Build_Output extends TestCase {

	/** Repository instructions must stay out of the packaged plugin at every depth. */
	public function test_packaged_plugin_excludes_agent_instructions() {
		$build = dirname( __DIR__ ) . '/build';
		$this->assertDirectoryExists( $build );

		$files      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $build, FilesystemIterator::SKIP_DOTS ) );
		$unexpected = array();
		foreach ( $files as $file ) {
			if ( $file->isFile() && 0 === strcasecmp( 'AGENTS.md', $file->getFilename() ) ) {
				$unexpected[] = substr( $file->getPathname(), strlen( $build ) + 1 );
			}
		}

		sort( $unexpected );
		$this->assertSame( array(), $unexpected, 'Remove repository instructions from the packaged build.' );
	}
}
