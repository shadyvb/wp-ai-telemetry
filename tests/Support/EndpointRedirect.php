<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests\Support;

/**
 * Sends a provider's HTTP requests to another endpoint with the same API, for functional tests.
 *
 * Provider plugins that have no base-URL setting (e.g. Anthropic) can still be pointed at a
 * compatible gateway such as LiteLLM, which serves the Anthropic Messages API at /v1/messages.
 * The WP AI Client sends requests through the WordPress HTTP API, so `pre_http_request` can
 * re-issue them against the gateway. Test-only: enabled when AI_TEST_BASE_URL is set.
 */
final class EndpointRedirect {

	/**
	 * Public API base URL of each provider whose requests can be redirected.
	 */
	public const PROVIDER_BASE_URLS = [
		'anthropic' => 'https://api.anthropic.com/v1',
		'google'    => 'https://generativelanguage.googleapis.com/v1beta',
	];

	private string $from;

	private string $to;

	private bool $in_flight = false;

	public function __construct( string $from, string $to ) {
		$to     = rtrim( $to, '/' );
		$scheme = (string) wp_parse_url( $to, PHP_URL_SCHEME );
		$host   = (string) wp_parse_url( $to, PHP_URL_HOST );
		if ( $host === '' || ( $scheme !== 'https' && ! in_array( $host, [ 'localhost', '127.0.0.1', 'host.docker.internal' ], true ) ) ) {
			throw new \InvalidArgumentException( 'AI_TEST_BASE_URL must be an https URL (http only for localhost).' );
		}
		$this->from = rtrim( $from, '/' );
		$this->to   = $to;
	}

	/**
	 * @param false|array<string, mixed>|\WP_Error $preempt Short-circuit value from earlier filters.
	 * @param array<string, mixed>                 $args    Request arguments.
	 * @param string                               $url     Request URL.
	 * @return false|array<string, mixed>|\WP_Error
	 */
	public function maybe_redirect( $preempt, $args, $url ) {
		if ( $preempt !== false || $this->in_flight || ! is_string( $url ) || ! str_starts_with( $url, $this->from . '/' ) ) {
			return $preempt;
		}
		$args = (array) $args;
		// The request carries the original Host header (PSR-7 sets it from the URI); drop it so the
		// gateway's own host is sent, or virtual-host routing in front of the gateway rejects the call.
		if ( isset( $args['headers'] ) && is_array( $args['headers'] ) ) {
			foreach ( array_keys( $args['headers'] ) as $name ) {
				if ( strtolower( (string) $name ) === 'host' ) {
					unset( $args['headers'][ $name ] );
				}
			}
		}
		$this->in_flight = true;
		try {
			return wp_remote_request( $this->to . substr( $url, strlen( $this->from ) ), $args );
		} finally {
			$this->in_flight = false;
		}
	}
}
