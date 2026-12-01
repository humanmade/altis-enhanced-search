<?php
/**
 * Tests for Elasticsearch request error logging.
 *
 * @package altis/enhanced-search
 */

namespace Integration;

use function Altis\Enhanced_Search\log_remote_request_errors;
use Codeception\TestCase\WPTestCase;
use WP_Error;

/**
 * Test how the logger handles responses and transport errors.
 */
class RemoteRequestErrorsTest extends WPTestCase {
	/**
	 * Check logging for WordPress HTTP responses.
	 *
	 * @dataProvider provideResponses
	 * @param array $args Request arguments.
	 * @param array $response WordPress HTTP response.
	 * @param array $expected Expected warning messages.
	 * @return void
	 */
	public function testResponseLogging( array $args, array $response, array $expected ) {
		$this->assertSame( $expected, $this->captureWarnings( $response, $args ) );
	}

	/**
	 * Provide the responses the logger must distinguish.
	 *
	 * @return array Response cases and their expected warnings.
	 */
	public function provideResponses() : array {
		$empty_response = [
			'response' => [ 'code' => false ],
			'body' => '',
		];

		return [
			'non-blocking without a status' => [
				[ 'blocking' => false ],
				$empty_response,
				[],
			],
			'request without a non-blocking flag or status' => [
				[],
				$empty_response,
				[ 'Error in ElasticPress request: delete  (0)' ],
			],
			'non-blocking with a failure status' => [
				[ 'blocking' => false ],
				[
					'response' => [ 'code' => 503 ],
					'body' => 'Unavailable',
				],
				[ 'Error in ElasticPress request: delete Unavailable (503)' ],
			],
			'Elasticsearch item errors with a successful HTTP status' => [
				[ 'blocking' => true ],
				[
					'response' => [ 'code' => 200 ],
					'body' => '{"errors":true}',
				],
				[ 'Error in ElasticPress request: delete {"errors":true} (200)' ],
			],
		];
	}

	/**
	 * A transport error still produces a warning for a non-blocking request.
	 *
	 * @return void
	 */
	public function testNonBlockingTransportError() {
		$this->assertSame(
			[ 'Error in ElasticPress request: delete Connection failed (http_request_failed)' ],
			$this->captureWarnings( new WP_Error( 'http_request_failed', 'Connection failed' ), [ 'blocking' => false ] )
		);
	}

	/**
	 * Run the logger and collect its warnings.
	 *
	 * @param array|WP_Error $response WordPress HTTP response or transport error.
	 * @param array $args Actual request arguments.
	 * @return array Captured warning messages.
	 */
	private function captureWarnings( $response, array $args ) : array {
		$warnings = [];
		set_error_handler( static function ( $severity, $message ) use ( &$warnings ) {
			$warnings[] = $message;
			return true;
		}, E_USER_WARNING );
		try {
			log_remote_request_errors( [
				'args' => $args,
				'blocking' => true, // ElasticPress sets this even with non-blocking request arguments.
				'request' => $response,
			], 'delete' );
		} finally {
			restore_error_handler();
		}
		return $warnings;
	}
}
