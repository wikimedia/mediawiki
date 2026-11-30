<?php

namespace MediaWiki\Tests\Api;

use ArrayAccess;
use LogicException;
use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiErrorFormatter;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiMessage;
use MediaWiki\Api\ApiQueryTokens;
use MediaWiki\Api\ApiResult;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Permissions\Authority;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Request\WebRequest;
use MediaWiki\Session\Session;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWikiLangTestCase;
use PHPUnit\Framework\Constraint\Constraint;
use ReturnTypeWillChange;
use stdClass;

abstract class ApiTestCase extends MediaWikiLangTestCase {
	use MockAuthorityTrait;

	/** @var string */
	protected static $apiUrl;

	/** @var ApiErrorFormatter|null */
	protected static $errorFormatter = null;

	/**
	 * @var ApiTestContext
	 */
	protected $apiContext;

	protected function setUp(): void {
		global $wgServer;

		parent::setUp();
		self::$apiUrl = $wgServer . wfScript( 'api' );

		// HACK: Avoid creating test users in the DB if the test may not need them.
		$getters = [
			'sysop' => $this->getTestSysop( ... ),
			'uploader' => $this->getTestUser( ... ),
		];
		$fakeUserArray = new class ( $getters ) implements ArrayAccess {
			private array $getters;
			private array $extraUsers = [];

			public function __construct( array $getters ) {
				$this->getters = $getters;
			}

			public function offsetExists( $offset ): bool {
				return isset( $this->getters[$offset] ) || isset( $this->extraUsers[$offset] );
			}

			#[ReturnTypeWillChange]
			public function offsetGet( $offset ) {
				if ( isset( $this->getters[$offset] ) ) {
					return ( $this->getters[$offset] )();
				}
				if ( isset( $this->extraUsers[$offset] ) ) {
					return $this->extraUsers[$offset];
				}
				throw new LogicException( "Requested unknown user $offset" );
			}

			public function offsetSet( $offset, $value ): void {
				$this->extraUsers[$offset] = $value;
			}

			public function offsetUnset( $offset ): void {
				unset( $this->getters[$offset] );
				unset( $this->extraUsers[$offset] );
			}
		};

		self::$users = $fakeUserArray;

		$this->setRequest( new FauxRequest( [] ) );

		$this->apiContext = new ApiTestContext();
	}

	protected function tearDown(): void {
		// Avoid leaking session over tests
		RequestContext::getMain()->getRequest()->getSession()->clear();

		ApiBase::clearCacheForTest();

		parent::tearDown();
	}

	/**
	 * Do an API request like doApiRequest(), and format the result with the
	 * JSON printer, as a client receives it. Use this to pin the output of a
	 * module, together with assertSameJson().
	 *
	 * @param array $params Request parameters. format=json is added, and
	 *   formatversion defaults to 2.
	 * @param Authority|null $performer See doApiRequest()
	 * @param string|null $tokenType See doApiRequest(), e.g. 'auto' for
	 *   modules that need a token
	 * @return stdClass The decoded JSON
	 */
	protected function doFormattedApiRequest(
		array $params,
		?Authority $performer = null,
		?string $tokenType = null
	): stdClass {
		[ , , , $main ] = $this->doApiRequest(
			[ 'format' => 'json' ] + $params + [ 'formatversion' => 2 ],
			null,
			true,
			$performer,
			$tokenType
		);
		/** @var ApiMain $main */
		$printer = $main->createPrinterByName( 'json' );
		$printer->execute();
		$data = json_decode( $printer->getBuffer() );

		// In internal mode, ApiMain doesn't use the printer, so it warns that the
		// printer's parameter is unused. Real requests don't get that warning.
		$mainWarnings = $data->warnings->main ?? null;
		foreach ( [ 'warnings', '*' ] as $key ) {
			if ( ( $mainWarnings->$key ?? null ) === 'Unrecognized parameter: formatversion.' ) {
				unset( $data->warnings->main );
			}
		}
		if ( isset( $data->warnings ) && !get_object_vars( $data->warnings ) ) {
			unset( $data->warnings );
		}
		return $data;
	}

	/**
	 * Assert that two decoded JSON values are the same, ignoring the order of
	 * keys in objects, which is not part of the API's output contract. Types
	 * and the order of list elements are compared.
	 *
	 * @param mixed $expected
	 * @param mixed $actual
	 * @param string $message
	 */
	protected function assertSameJson( $expected, $actual, string $message = '' ): void {
		$this->assertSame(
			json_encode( self::sortJsonKeys( $expected ), JSON_PRETTY_PRINT ),
			json_encode( self::sortJsonKeys( $actual ), JSON_PRETTY_PRINT ),
			$message
		);
	}

	/**
	 * @param mixed $value Decoded JSON
	 * @return mixed The same value, with the keys of all objects sorted
	 */
	private static function sortJsonKeys( $value ) {
		if ( $value instanceof stdClass ) {
			$fields = get_object_vars( $value );
			ksort( $fields );
			return (object)array_map( self::sortJsonKeys( ... ), $fields );
		}
		return is_array( $value ) ? array_map( self::sortJsonKeys( ... ), $value ) : $value;
	}

	/**
	 * Does the API request and returns the result.
	 *
	 * @param array $params
	 * @param array|null $session
	 * @param bool $appendModule
	 * @param Authority|null $performer
	 * @param string|null $tokenType Set to a string like 'csrf' to send an
	 *   appropriate token
	 * @param string|null $paramPrefix Prefix to prepend to parameters
	 * @return array{0:array,1:WebRequest,2:array,3?:ApiBase} List of:
	 * - the result data (array)
	 * - the request (WebRequest)
	 * - the session data of the request (array)
	 * - if $appendModule is true, the Api module $module
	 * @throws ApiUsageException
	 */
	protected function doApiRequest( array $params, ?array $session = null,
		$appendModule = false, ?Authority $performer = null, $tokenType = null,
		$paramPrefix = null
	) {
		global $wgRequest;

		// re-use existing global session by default
		$session ??= RequestContext::getMain()->getRequest()->getSessionArray();

		$sessionObj = $this->getServiceContainer()->getSessionManager()->getEmptySession();

		if ( $session !== null ) {
			foreach ( $session as $key => $value ) {
				$sessionObj->set( $key, $value );
			}
		}

		// set up global environment
		if ( !$performer && !$this->needsDB() ) {
			$performer = $this->mockRegisteredUltimateAuthority();
		}
		if ( $performer ) {
			$legacyUser = $this->getServiceContainer()->getUserFactory()->newFromAuthority( $performer );
			$contextUser = $legacyUser;
			// Clone the user object, because something in Session code will replace its user with "Unknown user"
			// if it doesn't exist. But that'll also change $contextUser, and the token won't match (T341953).
			$sessionUser = clone $contextUser;
		} else {
			$contextUser = $this->getTestSysop()->getUser();
			$performer = $contextUser;
			$sessionUser = $contextUser;
		}

		$sessionObj->setUser( $sessionUser );
		if ( $tokenType !== null ) {
			if ( $tokenType === 'auto' ) {
				$tokenType = ( new ApiMain() )->getModuleManager()
					->getModule( $params['action'], 'action' )->needsToken();
			}
			if ( $tokenType !== false ) {
				$params['token'] = ApiQueryTokens::getToken(
					$contextUser,
					$sessionObj,
					ApiQueryTokens::getTokenTypeSalts()[$tokenType]
				)->toString();
			}
		}

		// prepend parameters with prefix
		if ( $paramPrefix !== null && $paramPrefix !== '' ) {
			$prefixedParams = [];
			foreach ( $params as $key => $value ) {
				$prefixedParams[$paramPrefix . $key] = $value;
			}
			$params = $prefixedParams;
		}

		$wgRequest = $this->buildFauxRequest( $params, $sessionObj );
		RequestContext::getMain()->setRequest( $wgRequest );
		RequestContext::getMain()->setAuthority( $performer );
		RequestContext::getMain()->setUser( $sessionUser );

		// set up local environment
		$context = $this->apiContext->newTestContext( $wgRequest, $performer );

		$module = new ApiMain( $context, true );

		// run it!
		try {
			$module->execute();
		} catch ( ApiUsageException $exception ) {
			if ( $this->expectedApiErrorCodeAndData === null ) {
				throw $exception;
			}

			[ $errorCode, $errorData ] = $this->expectedApiErrorCodeAndData;
			$this->assertApiErrorCode( $errorCode, $exception, '', $errorData );
			// Exception used, no failure in post assertion needed
			$this->expectedApiErrorCodeAndData = null;

			// rethrow, no further code in the test class can be executed
			$this->expectException( ApiUsageException::class );
			throw $exception;
		}

		// construct result
		$results = [
			$module->getResult()->getResultData( null, [ 'Strip' => 'all' ] ),
			$context->getRequest(),
			$context->getRequest()->getSessionArray()
		];

		if ( $appendModule ) {
			$results[] = $module;
		}

		return $results;
	}

	/**
	 * @since 1.37
	 * @param array $params
	 * @param Session|array|null $session
	 * @return FauxRequest
	 */
	protected function buildFauxRequest( $params, $session ) {
		return new FauxRequest( $params, true, $session );
	}

	/**
	 * Convenience function to access the token parameter of doApiRequest()
	 * more succinctly.
	 *
	 * @param array $params Key-value API params
	 * @param array|null $session Session array
	 * @param Authority|null $performer A User object for the context
	 * @param string $tokenType Which token type to pass
	 * @param string|null $paramPrefix Prefix to prepend to parameters
	 * @return array Result of the API call
	 */
	protected function doApiRequestWithToken( array $params, ?array $session = null,
		?Authority $performer = null, $tokenType = 'auto', $paramPrefix = null
	) {
		return $this->doApiRequest( $params, $session, false, $performer, $tokenType, $paramPrefix );
	}

	protected static function getErrorFormatter() {
		self::$errorFormatter ??= new ApiErrorFormatter(
			new ApiResult( false ),
			MediaWikiServices::getInstance()->getLanguageFactory()->getLanguage( 'en' ),
			'none'
		);
		return self::$errorFormatter;
	}

	public static function apiExceptionHasCode( ApiUsageException $ex, $code ) {
		return array_any(
			self::getErrorFormatter()->arrayFromStatus( $ex->getStatusValue() ),
			static fn ( $e ) => ( is_array( $e ) && $e['code'] === $code )
		);
	}

	/**
	 * Expect an ApiUsageException to be thrown with the given parameters, which are the same as
	 * ApiUsageException::newWithMessage()'s parameters.  This allows checking for an exception
	 * whose text is given by a message key instead of text, so as not to hard-code the message's
	 * text into test code.
	 *
	 * @deprecated since 1.43; use expectApiErrorCode() instead, it's better to test error codes than messages
	 * @param string|array|Message $msg
	 * @param string|null $code
	 * @param array|null $data
	 * @param int $httpCode
	 */
	protected function setExpectedApiException(
		$msg, $code = null, ?array $data = null, $httpCode = 0
	) {
		$expected = ApiUsageException::newWithMessage( null, $msg, $code, $data, $httpCode );
		$this->expectException( ApiUsageException::class );
		$this->expectExceptionMessage( $expected->getMessage() );
	}

	/** @var ?array{string,?array} */
	private ?array $expectedApiErrorCodeAndData = null;

	/** @postCondition */
	public function expectedApiErrorThrownPostConditions(): void {
		if ( $this->expectedApiErrorCodeAndData !== null ) {
			[ $expectedCode, ] = $this->expectedApiErrorCodeAndData;
			self::fail( sprintf(
				'Failed asserting that exception with API error code "%s" is thrown',
				$expectedCode
			) );
		}
	}

	/**
	 * Expect an ApiUsageException that results in the given API error code to be thrown
	 * on the next doApiRequest() or doApiRequestWithToken() call.
	 *
	 * @since 1.41
	 * @param string $expectedCode
	 * @param ?array $expectedData Optional api data of the exception, set via IApiMessage, since 1.46
	 */
	protected function expectApiErrorCode( string $expectedCode, ?array $expectedData = null ) {
		$this->expectedApiErrorCodeAndData = [ $expectedCode, $expectedData ];
	}

	/**
	 * Expect an ApiUsageException that results in the given API error code to be thrown
	 * from provided callback.
	 *
	 * @since 1.45
	 * @param string $expectedCode
	 */
	protected function expectApiErrorCodeFromCallback( string $expectedCode, callable $callback ): never {
		try {
			$callback();
		} catch ( ApiUsageException $exception ) {
			$this->assertApiErrorCode( $expectedCode, $exception );

			// rethrow, no further code in the test class can be executed
			$this->expectException( ApiUsageException::class );
			throw $exception;
		}
		[ $expectedCode, ] = $this->expectedApiErrorCodeAndData;
		self::fail( sprintf(
			'Failed asserting that exception with API error code "%s" is thrown',
			$expectedCode
		) );
	}

	/**
	 * Assert that an ApiUsageException will result in the given API error code being outputted.
	 *
	 * @since 1.41
	 * @param string $expectedCode
	 * @param ApiUsageException $exception
	 * @param string $message
	 * @param ?array $expectedData since 1.46
	 */
	protected function assertApiErrorCode(
		string $expectedCode, ApiUsageException $exception, string $message = '', ?array $expectedData = null
	) {
		$constraint = new class( $expectedCode, $expectedData ) extends Constraint {
			private string $expectedApiErrorCode;
			private ?array $expectedApiErrorData;

			public function __construct( string $expected, ?array $expectedData ) {
				$this->expectedApiErrorCode = $expected;
				$this->expectedApiErrorData = $expectedData;
			}

			public function toString(): string {
				return 'API error code is ';
			}

			private function getApiErrorCodeAndData( $other ) {
				if ( !$other instanceof ApiUsageException ) {
					return null;
				}
				$errors = $other->getStatusValue()->getMessages();
				if ( count( $errors ) === 0 ) {
					return [
						'(no error)',
						null,
					];
				} elseif ( count( $errors ) > 1 ) {
					return [
						'(multiple errors)',
						null,
					];
				}
				$apiMessage = ApiMessage::create( $errors[0] );
				return [
					$apiMessage->getApiCode(),
					$apiMessage->getApiData(),
				];
			}

			protected function matches( $other ): bool {
				[ $errorCode, $errorData ] = $this->getApiErrorCodeAndData( $other );
				return $this->expectedApiErrorCode === $errorCode
					// ignore the data, when $this->expectedApiErrorData is not given
					&& ( $this->expectedApiErrorData === null || $this->expectedApiErrorData === $errorData );
			}

			protected function failureDescription( $other ): string {
				[ $errorCode, $errorData ] = $this->getApiErrorCodeAndData( $other );
				$exporter = $this->exporter();
				if ( $this->expectedApiErrorData === null ) {
					return sprintf(
						'%s is equal to expected API error code %s',
						$exporter->export( $errorCode ),
						$exporter->export( $this->expectedApiErrorCode )
					);
				}
				return sprintf(
					'%s with data %s is equal to expected API error code %s with data %s',
					$exporter->export( $errorCode ),
					$exporter->export( $errorData ),
					$exporter->export( $this->expectedApiErrorCode ),
					$exporter->export( $this->expectedApiErrorData )
				);
			}
		};

		$this->assertThat( $exception, $constraint, $message );
	}
}

/** @deprecated class alias since 1.42 */
class_alias( ApiTestCase::class, 'ApiTestCase' );
