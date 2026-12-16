<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\ResourceLoader;

use InvalidArgumentException;
use MediaWiki\Config\Config;
use MediaWiki\Html\Html;
use MediaWiki\Html\HtmlJsCode;
use MediaWiki\MainConfigNames;
use MediaWiki\Registration\ExtensionRegistry;
use RuntimeException;

/**
 * Module for codex that has direction-specific style files and a static helper
 * function for embedding icons in package modules. This module also contains
 * logic to support code-splitting (aka tree-shaking) of the Codex library to
 * return only a subset of component JS and/or CSS files.
 *
 * The class also serves the shared MediaWiki Vue components that live under
 * resources/src/components/. They are Codex components themselves, so they use
 * the same bundling machinery. Request them with the 'mwComponents' option:
 *
 *     'example.module' => [
 *         'class' => CodexModule::class,
 *         'mwComponents' => [ 'MwUserLookup' ],
 *         ...
 *     ];
 *
 * The requested components are bundled into the module, along with a synthetic
 * 'mwComponents.js' package file that exports them, e.g.
 * `const { MwUserLookup } = require( './mwComponents.js' );`
 *
 * A module that does not otherwise use Codex gets only the Codex components
 * that the shared components need. A module that already depends on the full
 * '@wikimedia/codex' module keeps that dependency instead.
 *
 * @ingroup ResourceLoader
 * @internal
 */
class CodexModule extends FileModule {
	protected const CODEX_DEFAULT_LIBRARY_DIR = 'resources/lib/codex';
	private const CODEX_MODULE_DEPENDENCIES = [ 'vue' ];

	/** Base directory of the shared MediaWiki component files, relative to $IP. */
	private const string MW_COMPONENTS_BASE_DIR = 'resources/src';

	/** Directory that holds the bundled shared component files inside the package. */
	private const string MW_COMPONENTS_PACKAGE_DIR = '_mw';

	/**
	 * All available shared MediaWiki components, mapped to the files that each
	 * one needs, relative to self::MW_COMPONENTS_BASE_DIR.
	 *
	 * The last file of a list is the component itself, and the files before it
	 * are the files that it requires. ResourceLoader resolves a relative
	 * require() only against the package files, so every file that a component
	 * requires must be listed here.
	 */
	private const array MW_COMPONENTS = [
		'MwUserLookup' => [
			'components/common/utils.js',
			'components/common/MwUserLookup.vue',
		],
	];

	/** Codex components that each shared component needs. */
	private const array MW_COMPONENT_CODEX_COMPONENTS = [
		'MwUserLookup' => [ 'CdxLookup' ],
	];

	/** Messages that each shared component needs. */
	private const array MW_COMPONENT_MESSAGES = [
		'MwUserLookup' => [
			'ip_range_invalid',
			'ip_range_toolarge',
			'nosuchusershort',
		],
	];

	/** Modules that the shared components need. */
	private const MW_COMPONENT_MODULE_DEPENDENCIES = [
		'vue',
		'mediawiki.api',
		'mediawiki.util',
	];

	/** @var array<string,string>|null */
	private static ?array $themeMap = null;

	/**
	 * Cache for getCodexFiles(). Maps manifest file paths to outputs. For more information about
	 * the structure of the outputs, see the documentation comment for getCodexFiles().
	 *
	 * This array looks like:
	 *     [
	 *         '/path/to/manifest.json' => [ 'files' => [ ... ], 'components' => [ ... ] ],
	 *         '/path/to/manifest-rtl.json' => [ 'files' => [ ... ], 'components' => [ ... ] ],
	 *         ...
	 *     ]
	 *
	 * @var array<string,array{files:array<string,array{styles:string[],dependencies:string[]}>,components:array<string,string>}>
	 */
	private static array $codexFilesCache = [];

	/**
	 * Names of the requested components. Comes directly from the 'codexComponents' property in the
	 * module definition.
	 *
	 * @var string[]
	 */
	private array $codexComponents = [];

	/**
	 * Names of the requested shared MediaWiki components. Comes directly from the
	 * 'mwComponents' property in the module definition.
	 *
	 * @var string[]
	 */
	private array $mwComponents = [];

	/**
	 * Whether the module depends on the shared '@wikimedia/codex' module. It
	 * then bundles no Codex of its own, and the shared MediaWiki components
	 * read Codex from that module. Compare $codexFullLibrary, which bundles
	 * the library into this module instead.
	 */
	private bool $dependsOnCodexModule = false;

	private bool $isStyleOnly = false;
	private bool $isScriptOnly = false;
	private bool $codexFullLibrary = false;
	private bool $setupComplete = false;

	/**
	 * @param array $options [optional]
	 *  - codexComponents: array of Codex components to include
	 *  - mwComponents: array of shared MediaWiki components to include
	 *  - codexFullLibrary: whether to load the entire Codex library
	 *  - codexStyleOnly: whether to include only style files
	 *  - codexScriptOnly: whether to include only script files
	 */
	public function __construct( array $options = [] ) {
		if ( isset( $options[ 'codexComponents' ] ) ) {
			if ( !is_array( $options[ 'codexComponents' ] ) || count( $options[ 'codexComponents' ] ) === 0 ) {
				throw new InvalidArgumentException(
					"All 'codexComponents' properties in your module definition file " .
					'must either be omitted or be an array with at least one component name'
				);
			}

			$this->codexComponents = $options[ 'codexComponents' ];
		}

		if ( isset( $options['codexFullLibrary'] ) ) {
			if ( isset( $options[ 'codexComponents' ] ) ) {
				throw new InvalidArgumentException(
					'ResourceLoader modules using the CodexModule class cannot ' .
					"use both 'codexFullLibrary' and 'codexComponents' options. " .
					"Instead, use 'codexFullLibrary' to load the entire library" .
					"or 'codexComponents' to load a subset of components."
				);
			}

			$this->codexFullLibrary = $options[ 'codexFullLibrary' ];
		}

		if ( isset( $options[ 'codexStyleOnly' ] ) ) {
			$this->isStyleOnly = $options[ 'codexStyleOnly' ];
		}

		if ( isset( $options[ 'codexScriptOnly' ] ) ) {
			$this->isScriptOnly = $options[ 'codexScriptOnly' ];
		}

		// Normalize $options[ 'dependencies' ] to always make it an array. It could be unset, or
		// it could be a string.
		$options[ 'dependencies' ] = (array)( $options[ 'dependencies' ] ?? [] );

		$this->dependsOnCodexModule = in_array( '@wikimedia/codex', $options[ 'dependencies' ] );

		if ( isset( $options[ 'mwComponents' ] ) ) {
			if ( !is_array( $options[ 'mwComponents' ] ) || count( $options[ 'mwComponents' ] ) === 0 ) {
				throw new InvalidArgumentException(
					"All 'mwComponents' properties in your module definition file " .
					'must either be omitted or be an array with at least one component name'
				);
			}

			foreach ( $options[ 'mwComponents' ] as $component ) {
				if ( !isset( self::MW_COMPONENTS[ $component ] ) ) {
					throw new InvalidArgumentException(
						"\"$component\" is not a shared MediaWiki component and cannot be " .
						'included in the "mwComponents" array.'
					);
				}
			}

			$this->mwComponents = $options[ 'mwComponents' ];

			// The shared components are Codex components themselves. Bundle the Codex
			// components that they need. Skip this when the module already has all of
			// Codex, either bundled into it or as a dependency.
			if ( !$this->dependsOnCodexModule && !$this->codexFullLibrary ) {
				foreach ( $this->mwComponents as $component ) {
					$this->codexComponents = array_unique( array_merge(
						$this->codexComponents,
						self::MW_COMPONENT_CODEX_COMPONENTS[ $component ] ?? []
					) );
				}
			}

			$options[ 'dependencies' ] = array_unique( array_merge(
				$options[ 'dependencies' ],
				self::MW_COMPONENT_MODULE_DEPENDENCIES
			) );
		}

		// Unlike when the entire @wikimedia/codex module is depended on, when the codexComponents
		// option is used, Vue is not automatically included, though it is required. Add it and
		// other dependencies here.
		if ( !$this->isStyleOnly && count( $this->codexComponents ) > 0 ) {
			$options[ 'dependencies' ] = array_unique( array_merge(
				$options[ 'dependencies' ],
				self::CODEX_MODULE_DEPENDENCIES
			) );
		}

		// A module that bundles Codex must not also depend on the '@wikimedia/codex'
		// module, because the two are different copies of the same library. A module
		// that only asks for shared MediaWiki components bundles no Codex of its own,
		// so it may depend on that module; the shared components then read Codex
		// from it.
		if ( $this->dependsOnCodexModule &&
			( count( $this->codexComponents ) > 0 || $this->codexFullLibrary )
		) {
			throw new InvalidArgumentException(
				'ResourceLoader modules using the CodexModule class cannot ' .
				"list the '@wikimedia/codex' module as a dependency. " .
				"Instead, use 'codexComponents' to require a subset of components."
			);
		}

		parent::__construct( $options );
	}

	/**
	 * Names of the components requested via the 'codexComponents' option, or an empty array for a
	 * module that does not use tree-shaking.
	 *
	 * @internal For use by CodexComponentUsageTest.
	 * @return string[]
	 */
	public function getCodexComponents(): array {
		return $this->codexComponents;
	}

	/**
	 * Retrieve the specified icon definitions from codex-icons.json. Intended as a convenience
	 * function to be used in packageFiles definitions.
	 *
	 * Example:
	 *     "packageFiles": [
	 *         {
	 *             "name": "icons.json",
	 *             "callback": "MediaWiki\\ResourceLoader\\CodexModule::getIcons",
	 *             "callbackParam": [
	 *                 "cdxIconClear",
	 *                 "cdxIconTrash"
	 *             ]
	 *         }
	 *     ]
	 *
	 * @param Context|null $context
	 * @param Config $config
	 * @param string[]|null $iconNames Names of icons to fetch, or null to fetch all icons
	 * @return array
	 */
	public static function getIcons( ?Context $context, Config $config, ?array $iconNames = null ): array {
		static $cachedIcons = null;
		static $cachedIconFilePath = null;

		$iconFile = self::getIconFilePath( $config );
		if ( $cachedIcons === null || $cachedIconFilePath !== $iconFile ) {
			$cachedIcons = json_decode( file_get_contents( $iconFile ), true );
			$cachedIconFilePath = $iconFile;
		}

		if ( $iconNames === null ) {
			return $cachedIcons;
		}
		return array_intersect_key( $cachedIcons, array_flip( $iconNames ) );
	}

	private static function getIconFilePath( Config $config ): string {
		$devDir = $config->get( MainConfigNames::CodexDevelopmentDir );
		$iconsDir = $devDir !== null ?
			"$devDir/packages/codex-icons/dist" :
			MW_INSTALL_PATH . '/resources/lib/codex-icons';
		return "$iconsDir/codex-icons.json";
	}

	/** @inheritDoc */
	public function getMessages() {
		$messages = parent::getMessages();

		// Add messages used inside Codex Vue components. The message keys are defined in the
		// "messageKeys.json" file from the Codex package
		if ( $this->codexFullLibrary || ( !$this->isStyleOnly && count( $this->codexComponents ) > 0 ) ) {
			$messageKeyFilePath = $this->getLocalPath( $this->makeFilePath( 'messageKeys.json' ) );
			$messageKeys = json_decode( file_get_contents( $messageKeyFilePath ), true );
			$messages = array_merge( $messages, $messageKeys );
		}

		// Add the messages used inside the shared MediaWiki components.
		if ( $this->mwComponents ) {
			foreach ( $this->mwComponents as $component ) {
				$messages = array_merge( $messages, self::MW_COMPONENT_MESSAGES[ $component ] ?? [] );
			}
			$messages = array_values( array_unique( $messages ) );
		}

		return $messages;
	}

	// These 3 public methods are the entry points to this class; depending on the
	// circumstances any one of these might be called first.

	/** @inheritDoc */
	public function getPackageFiles( Context $context ) {
		$this->setupCodex( $context );
		return parent::getPackageFiles( $context );
	}

	/** @inheritDoc */
	public function getStyleFiles( Context $context ) {
		$this->setupCodex( $context );
		return parent::getStyleFiles( $context );
	}

	/** @inheritDoc */
	protected function processStyle( $style, $styleLang, $path, Context $context ) {
		$pathAsString = $this->getLocalPath( $path );
		if ( str_starts_with( $pathAsString, $this->getCodexDirectory() ) ) {
			// This is a Codex style file, don't do any processing.
			// We need to avoid CSSJanus flipping in particular, because we're using RTL-specific
			// files instead. Note that we're bypassing all of processStyle() when we really just
			// care about bypassing flipping; that's fine for now, but could be a problem if
			// processStyle() is ever expanded to do more than Less compilation, RTL flipping and
			// image URL remapping.
			return $style;
		}

		return parent::processStyle( $style, $styleLang, $path, $context );
	}

	/** @inheritDoc */
	public function getDefinitionSummary( Context $context ) {
		$this->setupCodex( $context );
		return parent::getDefinitionSummary( $context );
	}

	/** @inheritDoc */
	public function supportsURLLoading() {
		// We need to override this explicitly. The parent method might return true if there are
		// no 'packageFiles' set in the module definition and they're all generated by us.
		// It's possible that this "should" return true in some circumstances (e.g. style-only use
		// of CodexModule combined with non-packageFiles scripts), but those are edge cases that
		// we're choosing not to support here.
		return false;
	}

	/**
	 * Get the theme to use based on the current skin.
	 *
	 * @param Context $context
	 * @return string Name of the current theme
	 */
	private function getTheme( Context $context ): string {
		if ( self::$themeMap === null ) {
			// Initialize self::$themeMap
			$skinCodexThemes = ExtensionRegistry::getInstance()->getAttribute( 'SkinCodexThemes' );
			self::$themeMap = [ 'default' => 'wikimedia-ui' ] + $skinCodexThemes;
		}
		return self::$themeMap[ $context->getSkin() ] ?? self::$themeMap[ 'default' ];
	}

	/**
	 * Build a FilePath object representing the path to a Codex file.
	 *
	 * If $wgCodexDevelopmentDir is set, the returned FilePath object points to
	 * $wgCodexDevelopmentDir/$file. Otherwise, it points to resources/lib/codex/$file.
	 *
	 * @param string $file File name
	 */
	private function makeFilePath( string $file ): FilePath {
		$devDir = $this->getConfig()->get( MainConfigNames::CodexDevelopmentDir );
		if ( $devDir === null ) {
			$filePath = new FilePath(
				static::CODEX_DEFAULT_LIBRARY_DIR . '/' . $file,
				MW_INSTALL_PATH
			);
			if ( !file_exists( $this->getLocalPath( $filePath ) ) ) {
				throw new RuntimeException( "Could not find Codex file `{$this->getLocalPath($filePath)}`" );
			}
			return $filePath;
		}

		$modulesDir = $devDir . '/packages/codex/dist/modules';
		if ( !file_exists( $modulesDir ) ) {
			throw new RuntimeException(
				"Could not find Codex development build, `$modulesDir` does not exist. " .
				"You may need to run `npm run build-all` in the `$devDir` directory, " .
				"or disable Codex development mode by setting \$wgCodexDevelopmentDir = null;"
			);
		}
		$path = new FilePath( $file, $devDir . '/packages/codex/dist' );
		if ( !file_exists( $this->getLocalPath( $path ) ) ) {
			throw new RuntimeException(
				"Could not find Codex file `$file`. " .
				"You may need to run `npm run build-all` in the `$devDir` directory, " .
				"or you may be using a version of Codex that is too old for this version of MediaWiki."
			);
		}
		return $path;
	}

	/**
	 * Get the path to the directory that contains the Codex files.
	 *
	 * In production mode this is resources/lib/codex, but in development mode it can be
	 * somewhere else.
	 *
	 * @return string
	 */
	private function getCodexDirectory() {
		// Reuse the logic in makeFilePath by passing in an empty path
		return $this->getLocalPath( $this->makeFilePath( '' ) );
	}

	private function isDevelopmentMode(): bool {
		return $this->getConfig()->get( MainConfigNames::CodexDevelopmentDir ) !== null;
	}

	private function getDevelopmentWarning(): string {
		return $this->isDevelopmentMode() ?
			Html::encodeJsCall( 'mw.log.warn', [
				"You are using a local development version of Codex, which may not match the latest version. " .
				"To disable this, set \$wgCodexDevelopmentDir = null;"
			] ) :
			'';
	}

	/**
	 * Decide which manifest file to use, based on the theme and the direction (LTR or RTL).
	 *
	 * @param Context $context
	 * @return string Name of the manifest file to use
	 */
	private function getManifestFilePath( Context $context ): string {
		$themeManifestNames = [
			'wikimedia-ui' => [
				'ltr' => 'manifest.json',
				'rtl' => 'manifest-rtl.json',
			],
			'wikimedia-ui-legacy' => [
				'ltr' => 'manifest.json',
				'rtl' => 'manifest-rtl.json',
			],
			'experimental' => [
				'ltr' => 'manifest.json',
				'rtl' => 'manifest-rtl.json',
			]
		];

		$theme = $this->getTheme( $context );
		$direction = $context->getDirection();
		if ( !isset( $themeManifestNames[ $theme ] ) ) {
			throw new InvalidArgumentException( "Unknown Codex theme $theme" );
		}
		$manifestFile = $themeManifestNames[ $theme ][ $direction ];
		$manifestFilePath = $this->makeFilePath( "modules/$manifestFile" );
		return $this->getLocalPath( $manifestFilePath );
	}

	/**
	 * Get information about all available Codex files.
	 *
	 * This transforms the Codex manifest to a more useful format, and caches it so that different
	 * instances of this class don't each parse the manifest separately.
	 *
	 * The returned data structure contains a 'files' key with dependency information about every
	 * file (both entry point and non-entry point files), and a 'component' key that is an array
	 * mapping component names to file names. The full data structure looks like this:
	 *
	 *     [
	 *         'files' => [
	 *             'CdxButtonGroup.js' => [
	 *                 'styles' => [ 'CdxButtonGroup.css' ],
	 *                 'dependencies' => [ 'CdxButton.js', 'buttonHelpers.js' ]
	 *             ],
	 *             // all files are listed here, both entry point and non-entry point files
	 *         ],
	 *         'components' => [
	 *             'CdxButtonGroup' => 'CdxButtonGroup.js',
	 *             // only entry point files are listed here
	 *         ]
	 *     ]
	 *
	 * @param Context $context
	 * @return array{files:array<string,array{styles:string[],dependencies:string[]}>,components:array<string,string>}
	 */
	private function getCodexFiles( Context $context ): array {
		$manifestFilePath = $this->getManifestFilePath( $context );

		if ( isset( self::$codexFilesCache[ $manifestFilePath ] ) ) {
			return self::$codexFilesCache[ $manifestFilePath ];
		}

		$manifest = json_decode( file_get_contents( $manifestFilePath ), true );
		$files = [];
		$components = [];
		foreach ( $manifest as $key => $val ) {
			$files[ $val[ 'file' ] ] = [
				'styles' => $val[ 'css' ] ?? [],
				// $val['imports'] is expressed as manifest keys, transform those to file names
				'dependencies' => array_map( static function ( $manifestKey ) use ( $manifest ) {
					// @phan-suppress-next-line PhanTypeArraySuspiciousNullable
					return $manifest[ $manifestKey ][ 'file' ];
				}, $val[ 'imports' ] ?? [] )
			];

			$isComponent = isset( $val[ 'isEntry' ] ) && $val[ 'isEntry' ];
			if ( $isComponent ) {
				$fileInfo = pathinfo( $val[ 'file' ] );
				// $fileInfo[ 'filename' ] is the file name without the extension.
				// This is the component name (e.g. CdxButton.cjs -> CdxButton).
				$components[ $fileInfo[ 'filename' ] ] = $val[ 'file' ];
			}
		}

		self::$codexFilesCache[ $manifestFilePath ] = [ 'files' => $files, 'components' => $components ];
		return self::$codexFilesCache[ $manifestFilePath ];
	}

	/**
	 * There are several different use-cases for CodexModule. We may be dealing
	 * with:
	 *
	 * - A CSS-only or JS & CSS module for the entire component library
	 * - An otherwise standard module that needs one or more Codex icons
	 * - A CSS-only or CSS-and-JS module that has opted-in to Codex's
	 *   tree-shaking feature by specifying the "codexComponents" option
	 *
	 * Regardless of the kind of CodexModule we are dealing with, some kind of
	 * one-time setup operation may need to be performed.
	 *
	 * In the case of a full-library module, we need to ensure that the correct
	 * theme- and direction-specific CSS file is used.
	 *
	 * In the case of a tree-shaking module, we need to ensure that the CSS
	 * and/or JS files for the specified components (as well as all
	 * dependencies) are added to the module's packageFiles.
	 *
	 * @param Context $context
	 */
	private function setupCodex( Context $context ) {
		if ( $this->setupComplete ) {
			return;
		}

		// Add the shared MediaWiki components first, so that their exports file is the
		// main file of a module that declares no package files of its own.
		if ( !$this->isStyleOnly && count( $this->mwComponents ) > 0 ) {
			$this->addMwComponentFiles();
		}

		// If we are tree-shaking, add component-specific JS/CSS files
		if ( count( $this->codexComponents ) > 0 ) {
			$this->addComponentFiles( $context );
		}

		// If we want to load the entire Codex library (no tree shaking)
		if ( $this->codexFullLibrary ) {
			$this->loadFullCodexLibrary( $context );

		}

		$this->setupComplete = true;
	}

	/**
	 * Resolve the dependencies for a list of files, return flat arrays of both scripts and styles.
	 * The returned arrays include the files in $requestedFiles, plus their dependencies, their
	 * dependencies' dependencies, etc. The returned arrays are ordered in the order that the files
	 * should be loaded in; in other words, the files are ordered such that each file appears after
	 * all of its dependencies.
	 *
	 * @param string[] $requestedFiles File names whose dependencies to resolve
	 * @phpcs:ignore Generic.Files.LineLength, MediaWiki.Commenting.FunctionComment.MissingParamName
	 * @param array{files:array<string,array{styles:string[],dependencies:string[]}>,components:array<string,string>} $codexFiles
	 *   Data structure returned by getCodexFiles()
	 * @return array{scripts:string[],styles:string[]} Resolved dependencies, with script and style
	 *   files listed separately.
	 */
	private function resolveDependencies( array $requestedFiles, array $codexFiles ) {
		$scripts = [];
		$styles = [];

		$gatherDependencies = static function ( $file ) use ( &$scripts, &$styles, $codexFiles, &$gatherDependencies ) {
			foreach ( $codexFiles[ 'files' ][ $file ][ 'dependencies' ] as $dep ) {
				if ( !in_array( $dep, $scripts ) ) {
					$gatherDependencies( $dep );
				}
			}
			$scripts[] = $file;
			$styles = array_merge( $styles, $codexFiles[ 'files' ][ $file ][ 'styles' ] );
		};

		foreach ( $requestedFiles as $requestedFile ) {
			$gatherDependencies( $requestedFile );
		}

		return [ 'scripts' => $scripts, 'styles' => $styles ];
	}

	/**
	 * For Codex modules that rely on tree-shaking, this method determines
	 * which CSS and/or JS files need to be included by consulting the
	 * appropriate manifest file.
	 *
	 * @param Context $context
	 */
	private function addComponentFiles( Context $context ) {
		$codexFiles = $this->getCodexFiles( $context );

		$requestedFiles = array_map( static function ( $component ) use ( $codexFiles ) {
			if ( !isset( $codexFiles[ 'components' ][ $component ] ) ) {
				throw new InvalidArgumentException(
					"\"$component\" is not an export of Codex and cannot be included in the \"codexComponents\" array."
				);
			}
			return $codexFiles[ 'components' ][ $component ];
		}, $this->codexComponents );

		[ 'scripts' => $scripts, 'styles' => $styles ] = $this->resolveDependencies( $requestedFiles, $codexFiles );

		// Add the CSS files to the module's package file (unless this is a script-only module)
		if ( !$this->isScriptOnly ) {
			foreach ( $styles as $fileName ) {
				$this->styles[] = $this->makeFilePath( "modules/$fileName" );
			}
		}

		// Add the JS files to the module's package file (unless this is a style-only module).
		if ( !$this->isStyleOnly ) {
			// Add a synthetic top-level "exports" file
			$exports = [];
			foreach ( $this->codexComponents as $component ) {
				$componentFile = $codexFiles[ 'components' ][ $component ];
				$exports[ $component ] = new HtmlJsCode(
					'require( ' . Html::encodeJsVar( "./_codex/$componentFile" ) . ' )'
				);
			}

			$syntheticExports = Html::encodeJsVar( HtmlJsCode::encodeObject( $exports ) );

			// Add a console warning in development mode
			$devWarning = $this->getDevelopmentWarning();

			// Proxy the synthetic exports object so that we can throw a useful error if a component
			// is not defined in the module definition
			$proxiedSyntheticExports = <<<JAVASCRIPT
			module.exports = new Proxy( $syntheticExports, {
				get( target, prop ) {
					if ( !( prop in target ) ) {
						throw new Error(
							`Codex component "\${prop}" ` +
							'is not listed in the "codexComponents" array ' +
							'of the "{$this->getName()}" module in your module definition file'
						);
					}
					return target[ prop ];
				}
			} );
			$devWarning
			JAVASCRIPT;

			$this->packageFiles[] = [
				'name' => 'codex.js',
				'content' => $proxiedSyntheticExports
			];

			// Add each of the referenced scripts to the package
			foreach ( $scripts as $fileName ) {
				$this->packageFiles[] = [
					'name' => "_codex/$fileName",
					'file' => $this->makeFilePath( "modules/$fileName" )
				];
			}
		}
	}

	/**
	 * Build a FilePath object for a shared MediaWiki component file.
	 *
	 * @param string $file File path relative to self::MW_COMPONENTS_BASE_DIR
	 */
	private function makeMwComponentFilePath( string $file ): FilePath {
		return new FilePath( self::MW_COMPONENTS_BASE_DIR . "/$file", MW_INSTALL_PATH );
	}

	/**
	 * Add the files of the requested shared MediaWiki components, the files that
	 * they require, and a synthetic 'mwComponents.js' file that exports them.
	 */
	private function addMwComponentFiles(): void {
		$packageDir = self::MW_COMPONENTS_PACKAGE_DIR;

		// Collect the files of each requested component, and export the last file
		// of each list, which is the component itself. Two components can share a
		// file, so add each file only once.
		$files = [];
		$exports = [];
		foreach ( $this->mwComponents as $component ) {
			$componentFiles = self::MW_COMPONENTS[ $component ];
			foreach ( $componentFiles as $file ) {
				if ( !in_array( $file, $files ) ) {
					$files[] = $file;
				}
			}
			$entryPoint = end( $componentFiles );
			$exports[ $component ] = new HtmlJsCode(
				'require( ' . Html::encodeJsVar( "./$packageDir/$entryPoint" ) . ' )'
			);
		}

		$syntheticExports = Html::encodeJsVar( HtmlJsCode::encodeObject( $exports ) );

		// Proxy the synthetic exports object so that we can throw a useful error
		// if a component is not defined in the module definition.
		$proxiedSyntheticExports = <<<JAVASCRIPT
		module.exports = new Proxy( $syntheticExports, {
			get( target, prop ) {
				if ( !( prop in target ) ) {
					throw new Error(
						`Shared MediaWiki component "\${prop}" ` +
						'is not listed in the "mwComponents" array ' +
						'of the "{$this->getName()}" module in your module definition file'
					);
				}
				return target[ prop ];
			}
		} );
		JAVASCRIPT;

		// Note that we deliberately never set 'main' => true here. For a module that
		// declares no package files of its own, this is the first script in the package
		// and so becomes the main file. A module that has a main file of its own keeps
		// it, and reads this one with a relative require().
		$this->packageFiles[] = [
			'name' => 'mwComponents.js',
			'content' => $proxiedSyntheticExports,
		];

		// The component files load Codex with a relative path, so that this class can
		// point them at either this module's own bundle or the '@wikimedia/codex'
		// module. In the repository the same path leads to resources/src/codex.js.
		// A request for composables alone needs no Codex at all.
		$hasOwnCodexBundle = $this->codexFullLibrary || count( $this->codexComponents ) > 0;
		if ( $this->dependsOnCodexModule || $hasOwnCodexBundle ) {
			$this->packageFiles[] = [
				'name' => "$packageDir/codex.js",
				'content' => $hasOwnCodexBundle ?
					"module.exports = require( '../codex.js' );\n" :
					"module.exports = require( '@wikimedia/codex' );\n",
			];
		}

		// Add each of the referenced files to the package, preserving their directory
		// structure so that relative require() calls resolve.
		foreach ( $files as $file ) {
			$this->packageFiles[] = [
				'name' => "$packageDir/$file",
				'file' => $this->makeMwComponentFilePath( $file ),
			];
		}
	}

	/**
	 * For loading the entire Codex library, rather than a subset module of it.
	 */
	private function loadFullCodexLibrary( Context $context ) {
		// Add all Codex JS files to the module's package
		if ( !$this->isStyleOnly ) {
			$jsFilePath = $this->makeFilePath( 'codex.umd.cjs' );

			// Add a console warning in development mode
			$devWarning = $this->getDevelopmentWarning();
			if ( $devWarning ) {
				$this->packageFiles[] = [
					'name' => 'codex.js',
					'callback' => function () use ( $jsFilePath, $devWarning ) {
						return $devWarning . ';'
							. file_get_contents( $this->getLocalPath( $jsFilePath ) );
					},
					'versionCallback' => static function () use ( $jsFilePath ) {
						return $jsFilePath;
					}
				];
			} else {
				$this->packageFiles[] = [
					'name' => 'codex.js',
					'file' => $jsFilePath
				];
			}
		}

		// Add all Codex CSS files to the module's package
		if ( !$this->isScriptOnly ) {
			// Theme-specific + direction style files
			$themeStyles = [
				'wikimedia-ui' => [
					'ltr' => 'codex.style.css',
					'rtl' => 'codex.style-rtl.css'
				],
				'wikimedia-ui-legacy' => [
					'ltr' => 'codex.style.css',
					'rtl' => 'codex.style-rtl.css'
				],
				'experimental' => [
					'ltr' => 'codex.style.css',
					'rtl' => 'codex.style-rtl.css'
				]
			];

			$theme = $this->getTheme( $context );
			$direction = $context->getDirection();
			$styleFile = $themeStyles[ $theme ][ $direction ];
			$this->styles[] = $this->makeFilePath( $styleFile );
		}
	}

	/**
	 * @inheritDoc
	 */
	public function getType(): string {
		return $this->isStyleOnly ? self::LOAD_STYLES : self::LOAD_GENERAL;
	}
}
