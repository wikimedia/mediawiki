<?php

namespace MediaWiki\Rest;

use InvalidArgumentException;
use MediaWiki\Api\Vocab\VocabRenderer;
use stdClass;
use Throwable;
use Wikimedia\Message\ITextFormatter;
use Wikimedia\Message\MessageSpecifier;

/**
 * Generates standardized response objects.
 */
class ResponseFactory {
	private const CT_HTML = 'text/html; charset=utf-8';
	private const CT_JSON = 'application/json';

	private readonly ErrorFormatter $errorFormatter;

	/**
	 * @param ErrorFormatter|ITextFormatter[]|null $errorFormatter The ErrorFormatter for building
	 *        error responses. Should always be given, but for backwards
	 *        compatibility it is acceptable to pass an array of ITextFormatter
	 *        objects or nothing. This will however trigger a deprecation warning.
	 * @param VocabRenderer|null $vocabRenderer Renders pages, users and other values of the
	 *        shared vocabulary in JSON responses, in the dialect of the module (see the
	 *        vocabularyDialect key in module definitions). Should always be given: leaving
	 *        it out triggers a deprecation warning, and then nothing is rendered, as before.
	 *        Experimental, see T440117.
	 */
	public function __construct(
		ErrorFormatter|array|null $errorFormatter = null,
		private readonly ?VocabRenderer $vocabRenderer = null,
	) {
		if ( $errorFormatter === null ) {
			wfDeprecatedMsg( 'Calling new ' . __CLASS__ . ' without arguments is ' .
				'deprecated, provide an ErrorFormatter. ' .
				'Tests should use RestTestTrait::newResponseFactory(). ' .
				'The constructor signature is not stable.', '1.48' );
			$errorFormatter = new ErrorFormatterV1( [], false );
		} elseif ( is_array( $errorFormatter ) ) {
			wfDeprecatedMsg( 'Calling new ' . __CLASS__ . ' with an array of ITextFormatters ' .
				'is deprecated, provide an ErrorFormatter instead. ' .
				'Tests should use RestTestTrait::newResponseFactory(). ' .
				'The constructor signature is not stable.', '1.48' );
			$errorFormatter = new ErrorFormatterV1( $errorFormatter, false );
		} elseif ( !$vocabRenderer ) {
			wfDeprecatedMsg( 'Calling new ' . __CLASS__ . ' without a VocabRenderer is ' .
				'deprecated. Tests should use RestTestTrait::newResponseFactory(). ' .
				'The constructor signature is not stable.', '1.48' );
		}

		$this->errorFormatter = $errorFormatter;
	}

	/**
	 * Encode a stdClass object or array to a JSON string
	 *
	 * @param array|stdClass|\JsonSerializable $value
	 * @return string
	 * @throws JsonEncodingException
	 */
	public function encodeJson( $value ) {
		$json = json_encode( $value,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( $json === false ) {
			throw new JsonEncodingException( json_last_error_msg(), json_last_error() );
		}
		return $json;
	}

	/**
	 * Create an unspecified response. It is the caller's responsibility to set specifics
	 * like response code, content type etc.
	 * @return Response
	 */
	public function create() {
		return new Response();
	}

	/**
	 * Create a successful JSON response.
	 * @param array|stdClass|\JsonSerializable $value JSON value
	 * @param string|null $contentType HTTP content type (should be 'application/json+...')
	 *   or null for plain 'application/json'
	 * @return Response
	 */
	public function createJson( $value, $contentType = null ) {
		$contentType ??= self::CT_JSON;
		// Only the deprecated constructor calls leave the renderer out
		if ( $this->vocabRenderer ) {
			$value = $this->vocabRenderer->renderTree( $value );
		}
		$response = new Response( $this->encodeJson( $value ) );
		$response->setHeader( 'Content-Type', $contentType );
		return $response;
	}

	/**
	 * Create a 204 (No Content) response, used to indicate that an operation which does
	 * not return anything (e.g. a PUT request) was successful.
	 *
	 * Headers are generally interpreted to refer to the target of the operation. E.g. if
	 * this was a PUT request, the caller of this method might want to add an ETag header
	 * describing the created resource.
	 *
	 * @return Response
	 */
	public function createNoContent() {
		$response = new Response();
		$response->setStatus( 204 );
		return $response;
	}

	/**
	 * Creates a permanent (301) redirect.
	 * This indicates that the caller of the API should update their indexes and call
	 * the new URL in the future. 301 redirects tend to get cached and are hard to undo.
	 * Client behavior for methods other than GET/HEAD is not well-defined and this type
	 * of response should be avoided in such cases.
	 * @param string $target Redirect target (an absolute URL)
	 * @return Response
	 */
	public function createPermanentRedirect( $target ) {
		$response = $this->createRedirect( $target, 301 );
		return $response;
	}

	/**
	 * Creates a temporary (302) redirect.
	 * HTTP 302 was underspecified and has been superseded by 303 (when the redirected request
	 * should be a GET, regardless of what the current request is) and 307 (when the method should
	 * not be changed), but might still be needed for HTTP 1.0 clients or to match legacy behavior.
	 * @param string $target Redirect target (an absolute URL)
	 * @return Response
	 * @see self::createTemporaryRedirect()
	 * @see self::createSeeOther()
	 */
	public function createLegacyTemporaryRedirect( $target ) {
		$response = $this->createRedirect( $target, 302 );
		return $response;
	}

	/**
	 * Creates a redirect specifying the code.
	 * This indicates that the operation the client was trying to perform can temporarily
	 * be achieved by using a different URL. Clients will preserve the request method when
	 * retrying the request with the new URL.
	 * @param string $target Redirect target
	 * @param int $code Status code
	 * @return Response
	 */
	public function createRedirect( $target, $code ) {
		$response = $this->createRedirectBase( $target );
		$response->setStatus( $code );
		return $response;
	}

	/**
	 * Creates a temporary (307) redirect.
	 * This indicates that the operation the client was trying to perform can temporarily
	 * be achieved by using a different URL. Clients will preserve the request method when
	 * retrying the request with the new URL.
	 * @param string $target Redirect target (an absolute URL)
	 * @return Response
	 */
	public function createTemporaryRedirect( $target ) {
		$response = $this->createRedirect( $target, 307 );
		return $response;
	}

	/**
	 * Creates a See Other (303) redirect.
	 * This indicates that the target resource might be of interest to the client, without
	 * necessarily implying that it is the same resource. The client will always use GET
	 * (or HEAD) when following the redirection. Useful for GET-after-POST.
	 * @param string $target Redirect target (an absolute URL)
	 * @return Response
	 */
	public function createSeeOther( $target ) {
		$response = $this->createRedirect( $target, 303 );
		return $response;
	}

	/**
	 * Create a 304 (Not Modified) response, used when the client has an up-to-date cached response.
	 *
	 * Per RFC 7232 the response should contain all Cache-Control, Content-Location, Date,
	 * ETag, Expires, and Vary headers that would have been sent with the 200 OK answer
	 * if the requesting client did not have a valid cached response. This is the responsibility
	 * of the caller of this method.
	 *
	 * @return Response
	 */
	public function createNotModified() {
		$response = new Response();
		$response->setStatus( 304 );
		return $response;
	}

	/**
	 * @param int $errorCode
	 * @param array $bodyData
	 * @return Response
	 */
	private function wrapHttpError( int $errorCode, array $bodyData = [] ): Response {
		$response = $this->createJson( $bodyData );

		// TODO add link to error code documentation
		$response->setStatus( $errorCode );
		return $response;
	}

	/**
	 * Create a HTTP 4xx or 5xx response.
	 * @param int $errorCode HTTP error code
	 * @param array $bodyData An array of data to be included in the JSON response
	 * @return Response
	 */
	public function createHttpError( $errorCode, array $bodyData = [] ) {
		$bodyData = $this->errorFormatter->formatErrorBody( $errorCode, $bodyData );

		return $this->wrapHttpError( $errorCode, $bodyData );
	}

	/**
	 * @param HttpException $exception
	 * @return Response
	 */
	private function formatHttpException( HttpException $exception, array $extraData = [] ): Response {
		return $this->wrapHttpError(
			$exception->getCode(),
			$this->errorFormatter->formatHttpException(
				$exception->getCode(),
				$exception,
				$extraData
			)
		);
	}

	private function formatException( Throwable $exception, array $extraData = [] ): Response {
		return $this->wrapHttpError(
			500,
			$this->errorFormatter->formatException( 500, $exception, $extraData )
		);
	}

	private function formatLocalizedHttpException(
		LocalizedHttpException $exception,
		array $extraData = []
	): Response {
		return $this->wrapHttpError(
			$exception->getCode(),
			$this->errorFormatter->formatLocalizedHttpException(
				$exception->getCode(), $exception, $extraData
			),
		);
	}

	/**
	 * Create an HTTP 4xx or 5xx response with error message localisation
	 *
	 * @param int $errorCode
	 * @param MessageSpecifier $messageValue Prior to MediaWiki 1.47 this had to be a MessageValue
	 * @param array $extraData An array of additional data to be included in the JSON response
	 *
	 * @return Response
	 */
	public function createLocalizedHttpError(
		$errorCode,
		MessageSpecifier $messageValue,
		array $extraData = []
	) {
		return $this->wrapHttpError(
			$errorCode,
			$this->errorFormatter->formatLocalizedHttpError( $errorCode, $messageValue, $extraData )
		);
	}

	/**
	 * Turn a throwable into a JSON error response.
	 *
	 * @param Throwable $exception
	 * @param array $extraData if present, used to generate a RESTbase-style response
	 * @return Response
	 */
	public function createFromException( Throwable $exception, array $extraData = [] ) {
		switch ( true ) {
			case $exception instanceof LocalizedHttpException:
				return $this->formatLocalizedHttpException(
					$exception, $extraData
				);
			case $exception instanceof ResponseException:
				return $exception->getResponse();
			case $exception instanceof RedirectException:
				return $this->createRedirect( $exception->getTarget(), $exception->getCode() );
			case $exception instanceof HttpException:
				if ( in_array( $exception->getCode(), [ 204, 304 ], true ) ) {
					$response = $this->create();
					$response->setStatus( $exception->getCode() );
				} else {
					$response = $this->formatHttpException( $exception, $extraData );
				}
				return $response;
			default:
				return $this->formatException( $exception, $extraData );
		}
	}

	/**
	 * Create a JSON response from an arbitrary value.
	 * This is a fallback; it's preferable to use createJson() instead.
	 * @param mixed $value A structure containing only scalars, arrays and stdClass objects
	 * @return Response
	 * @throws InvalidArgumentException When $value cannot be reasonably represented as JSON
	 */
	public function createFromReturnValue( $value ) {
		$originalValue = $value;
		if ( is_scalar( $value ) ) {
			$data = [ 'value' => $value ];
		} elseif ( is_array( $value ) || $value instanceof stdClass ) {
			$data = $value;
		} else {
			$type = get_debug_type( $originalValue );
			throw new InvalidArgumentException( __METHOD__ . ": Invalid return value type $type" );
		}
		$response = $this->createJson( $data );
		return $response;
	}

	/**
	 * Create a redirect response with type / response code unspecified.
	 * @param string $target Redirect target (an absolute URL)
	 * @return Response
	 */
	protected function createRedirectBase( $target ) {
		$response = new Response( $this->getHyperLink( $target ) );
		$response->setHeader( 'Content-Type', self::CT_HTML );
		$response->setHeader( 'Location', $target );
		return $response;
	}

	/**
	 * Returns a minimal HTML document that links to the given URL, as suggested by
	 * RFC 7231 for 3xx responses.
	 * @param string $url An absolute URL
	 * @return string
	 */
	protected function getHyperLink( $url ) {
		$url = htmlspecialchars( $url, ENT_COMPAT );
		return "<!doctype html><title>Redirect</title><a href=\"$url\">$url</a>";
	}

	/**
	 * Returns an array of all language codes supported by this instance's text formatters,
	 * in fallback order. Useful for constructing cache keys.
	 *
	 * @return string[]
	 */
	public function getLangCodes(): array {
		return $this->errorFormatter->getLangCodes();
	}

	/**
	 * Tries to return the formatted string(s) for a message object using the
	 * response factory's text formatters. The returned array will either be empty (if there are
	 * no text formatters), or have exactly one key, "messageTranslations", whose value
	 * is an array of formatted strings, keyed by the associated language code.
	 *
	 * @param MessageSpecifier $messageValue The message object to format.
	 *   Prior to MediaWiki 1.47 this had to be a MessageValue.
	 *
	 * @return array
	 */
	public function formatMessage( MessageSpecifier $messageValue ): array {
		return $this->errorFormatter->formatMessage( $messageValue );
	}

	/**
	 * Tries to return one formatted string for a message object. Return value will be:
	 *   1) the formatted string for $preferredLang, if $preferredLang is supplied and the
	 *      formatted string for that language is available.
	 *   2) the first available formatted string, if any are available.
	 *   3) the message key string, if no formatted strings are available.
	 * Callers who need more specific control should call formatMessage() instead.
	 *
	 * @param MessageSpecifier $messageValue The message object to format.
	 *   Prior to MediaWiki 1.47 this had to be a MessageValue
	 * @param string $preferredlang preferred language for the formatted string, if available
	 *
	 * @return string
	 */
	public function getFormattedMessage(
		MessageSpecifier $messageValue, string $preferredlang = ''
	): string {
		$strings = $this->formatMessage( $messageValue );
		if ( !$strings ) {
			return $messageValue->getKey();
		}

		$strings = $strings['messageTranslations'];
		if ( $preferredlang && array_key_exists( $preferredlang, $strings ) ) {
			return $strings[ $preferredlang ];
		} else {
			return reset( $strings );
		}
	}

	/**
	 * Returns OpenAPI schema response components object,
	 * providing information about the structure of some standard responses,
	 * for use in path specs.
	 *
	 * GenericErrorResponseModel is the schema of this factory's error format,
	 * see ErrorFormatter::getOpenApiSchema().
	 *
	 * @see https://swagger.io/specification/#components-object
	 * @see https://swagger.io/specification/#response-object
	 *
	 * @internal For use by ModuleSpecHandler
	 * @return array
	 */
	public function getResponseComponents(): array {
		return [
			'responses' => [
				'GenericErrorResponse' => [
					'description' => 'Generic error response',
					'content' => [
						'application/json' => [
							'schema' => [
								'$ref' => '#/components/schemas/GenericErrorResponseModel'
							]
						],
					],
				]
			],
			'schemas' => [
				'GenericErrorResponseModel' => $this->errorFormatter->getOpenApiSchema(),
			],
		];
	}

}
