<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\ResourceLoader;

use RuntimeException;

/**
 * A local path to a bundled file (such as JavaScript or CSS).
 *
 * This is for use with FileModule. Base path may be `null`, which indicates that the
 * path is expanded relative to the corresponding base path of the FileModule object instead.
 *
 * @ingroup ResourceLoader
 * @since 1.17
 */
class FilePath {
	/** @var string|null Local base path */
	protected ?string $localBasePath;

	/** @var string Path to the file */
	protected string $path;

	/**
	 * @param string $path Relative path to the file, no leading slash.
	 * @param string|null $localBasePath Base path to prepend when generating a local path.
	 */
	public function __construct( string $path, ?string $localBasePath = null ) {
		$this->path = $path;
		$this->localBasePath = $localBasePath;
	}

	/**
	 * @deprecated since 1.48 Use FileModule::getLocalPath() instead
	 * @return string
	 * @throws RuntimeException If the base path was not provided. You must either provide the base
	 *   path in the constructor, or use FileModule::getLocalPath() instead.
	 */
	public function getLocalPath(): string {
		wfDeprecated( __METHOD__, '1.48' );
		if ( $this->localBasePath === null ) {
			throw new RuntimeException( 'Base path was not provided' );
		}
		return "{$this->localBasePath}/{$this->path}";
	}

	public function getLocalBasePath(): ?string {
		return $this->localBasePath;
	}

	public function getPath(): string {
		return $this->path;
	}

	/**
	 * Set the base path if it has not already been set.
	 *
	 * @param string $localBasePath
	 */
	public function initBasePaths( string $localBasePath ) {
		$this->localBasePath ??= $localBasePath;
	}
}
