<?php

namespace MediaWiki\FileRepo\File;

use MediaWiki\Media\MediaHandlerState;

/**
 * Interface for classes that serve as a source for file metadata.
 *
 * Extends MediaHandlerState because handlers need to cache derived data
 * (e.g. dimensions or page count) alongside the metadata they read.
 * Use MediaHandlerState alone where there is no file yet, such as
 * when metadata is being computed from a path.
 */
interface FileMetadataSource extends MediaHandlerState {

	/**
	 * Get all unserialized handler-specific metadata.
	 *
	 * @return array
	 */
	public function getMetadataArray(): array;

	/**
	 * Get specific elements of the unserialized handler-specific metadata.
	 *
	 * @param string[] $itemNames
	 * @return array
	 */
	public function getMetadataItems( array $itemNames ): array;

	/**
	 * Returns true if file exists.
	 *
	 * @return bool Whether file exists in the repository.
	 */
	public function exists();

	/**
	 * Get the SHA-1 base 36 hash of the file.
	 *
	 * @return string|false Hash string or false (missing file or I/O error).
	 */
	public function getSha1();

	/**
	 * Returns the MIME type of the file.
	 *
	 * @return string
	 */
	public function getMimeType();

	/**
	 * Returns the number of pages of a multipage document,
	 * or false for documents which aren't multipage documents
	 *
	 * @return int|false
	 */
	public function pageCount();

	/**
	 * Return the type of the media in the file.
	 * Use the value returned by this function with the MEDIATYPE_xxx constants.
	 *
	 * @return string
	 */
	public function getMediaType();

	/**
	 * Return the size of the file in bytes.
	 *
	 * @return int|false The size in bytes, or false if it cannot be determined.
	 */
	public function getSize();
}
