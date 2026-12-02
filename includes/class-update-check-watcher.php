<?php
/**
 * Notices when WordPress could not look up updates.
 *
 * @package wp-updates-notifier
 */

namespace WPUN;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // coverage-ignore -- Not loaded by WordPress; the tests always load it inside WordPress.
}

/**
 * Listens to the requests WordPress makes to WordPress.org for core, plugin and theme updates.
 *
 * WordPress marks its update data as checked before it asks, and gives up without a word when the
 * request fails, so the data looks fresh. This class records the answers while a check runs. For each
 * part the last answer counts: core tries plain HTTP again after an HTTPS error. It records short error
 * codes only, never a URL or a message from the HTTP API.
 *
 * @internal
 *
 * @since 3.0.0
 */
final class Update_Check_Watcher {
	/**
	 * Path of the request => part.
	 */
	private const PATHS = array(
		'/core/version-check/'   => 'core',
		'/plugins/update-check/' => 'plugins',
		'/themes/update-check/'  => 'themes',
	);

	/**
	 * Error code by part, or an empty string when the last answer was good.
	 *
	 * @var array<string, string>
	 */
	private $answers = array();

	/**
	 * Start listening, and forget what was recorded.
	 *
	 * @return void
	 */
	public function start(): void {
		$this->answers = array();
		add_action( 'http_api_debug', array( $this, 'record' ), 10, 5 );
	}

	/**
	 * Stop listening.
	 *
	 * @return array<string, string> What failed, by part (`core`, `plugins`, `themes`, in that order).
	 */
	public function stop(): array {
		remove_action( 'http_api_debug', array( $this, 'record' ), 10 );

		$failed = array();
		foreach ( self::PATHS as $part ) {
			if ( isset( $this->answers[ $part ] ) && '' !== $this->answers[ $part ] ) {
				$failed[ $part ] = $this->answers[ $part ];
			}
		}

		return $failed;
	}

	/**
	 * Record the answer to a request, if it is one of the update requests.
	 *
	 * @param mixed  $response The response, or a WP_Error.
	 * @param string $context  `response` once the request is answered.
	 * @param mixed  $transport The transport class.
	 * @param mixed  $args     Request arguments.
	 * @param mixed  $url      Request URL.
	 * @return void
	 */
	public function record( $response, $context = '', $transport = null, $args = null, $url = '' ): void {
		if ( 'response' !== $context || ! is_string( $url ) ) {
			return;
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) ) {
			return;
		}

		foreach ( self::PATHS as $needle => $part ) {
			if ( false !== strpos( $path, $needle ) ) {
				$this->answers[ $part ] = $this->code_for( $response );
				return;
			}
		}
	}

	/**
	 * The error code of an answer.
	 *
	 * @param mixed $response The response, or a WP_Error.
	 * @return string The code, or an empty string if the answer is good.
	 */
	private function code_for( $response ): string {
		if ( is_wp_error( $response ) ) {
			$code = sanitize_key( (string) $response->get_error_code() );
			return '' === $code ? 'http_request_failed' : $code;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return 'http_' . $status;
		}

		$decoded = json_decode( trim( wp_remote_retrieve_body( $response ) ), true );
		return is_array( $decoded ) ? '' : 'invalid_response';
	}
}
