'use strict';

/**
 * Entry point that the shared MediaWiki Vue components use to load Codex.
 *
 * The components require this file with a relative path. CodexModule replaces
 * it with a file that reads either the module's own tree-shaken Codex bundle,
 * or the full '@wikimedia/codex' module. Outside of ResourceLoader, such as in
 * Jest tests, this file loads the full library.
 */
module.exports = require( '@wikimedia/codex' );
