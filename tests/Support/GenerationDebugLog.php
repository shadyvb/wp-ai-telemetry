<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests\Support;

/**
 * Writes a one-line summary of each AI Client request and response to STDERR, plus the plugin's open-span
 * state after each response. Test-only diagnostics, enabled with WP_AI_TELEMETRY_TESTS_DEBUG=1.
 *
 * Logs message roles, part types, function call ids/names and finish reasons, never message text or arguments.
 */
final class GenerationDebugLog {

	public static function register(): void {
		tests_add_filter( 'wp_ai_client_before_generate_result', [ self::class, 'before' ], 20 );
		tests_add_filter( 'wp_ai_client_after_generate_result', [ self::class, 'after' ], 20 );
		tests_add_filter( 'http_api_debug', [ self::class, 'http' ], 10, 5 );
	}

	/**
	 * Logs method, URL (no query string), status and the error message of each HTTP call; never bodies or headers.
	 *
	 * @param array<string, mixed>|\WP_Error $response    HTTP response or error.
	 * @param string                         $context     Context ("response").
	 * @param string                         $transport   Transport class.
	 * @param array<string, mixed>           $args        Request arguments.
	 * @param string                         $url         Request URL.
	 */
	public static function http( $response, $context, $transport, $args, $url ): void {
		unset( $context, $transport );
		$url = strtok( (string) $url, '?' );
		if ( str_contains( (string) $url, '/api/public/' ) ) {
			return; // Langfuse export and lookup calls.
		}
		$status = is_wp_error( $response ) ? 'error: ' . $response->get_error_message() : (string) wp_remote_retrieve_response_code( $response );
		$detail = '';
		if ( ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) >= 400 ) {
			// Error bodies hold the provider's error message, not prompt text.
			$detail = ' body=' . substr( (string) wp_remote_retrieve_body( $response ), 0, 300 );
		}
		self::write( 'http ' . strtoupper( (string) ( $args['method'] ?? 'GET' ) ) . ' ' . $url . ' -> ' . $status . $detail );
	}

	/**
	 * @param object $event BeforeGenerateResultEvent.
	 */
	public static function before( $event ): void {
		$lines = [];
		foreach ( $event->getMessages() as $message ) {
			$lines[] = (string) $message->getRole() . '[' . self::describeParts( $message->getParts() ) . ']';
		}
		self::write( 'before model=' . $event->getModel()->metadata()->getId() . ' messages=' . implode( ' ', $lines ) );
	}

	/**
	 * @param object $event AfterGenerateResultEvent.
	 */
	public static function after( $event ): void {
		$result = $event->getResult();
		$lines  = [];
		foreach ( $result->getCandidates() as $candidate ) {
			$lines[] = 'finish=' . (string) $candidate->getFinishReason()
				. ' parts=[' . self::describeParts( $candidate->getMessage()->getParts() ) . ']';
		}
		self::write( 'after ' . implode( ' | ', $lines ) . ' telemetry=' . self::telemetryState() );
	}

	/**
	 * @param array<int, object> $parts MessagePart list.
	 */
	private static function describeParts( array $parts ): string {
		$out = [];
		foreach ( $parts as $part ) {
			$desc = (string) $part->getType() . '/' . (string) $part->getChannel();
			$call = $part->getFunctionCall();
			if ( $call !== null ) {
				$desc .= '(id=' . self::show( $call->getId() ) . ',name=' . self::show( $call->getName() ) . ')';
			}
			$response = $part->getFunctionResponse();
			if ( $response !== null ) {
				$desc .= '(id=' . self::show( $response->getId() ) . ',name=' . self::show( $response->getName() ) . ')';
			}
			$out[] = $desc;
		}
		return implode( ',', $out );
	}

	/**
	 * Reads the plugin's pending spans and open agentic root span via reflection.
	 */
	private static function telemetryState(): string {
		global $wp_filter;
		$hook = $wp_filter['wp_ai_client_after_generate_result'] ?? null;
		if ( ! $hook instanceof \WP_Hook ) {
			return 'no-hook';
		}
		foreach ( $hook->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				if ( ! is_array( $fn ) || ! $fn[0] instanceof \WP_AI_Telemetry\Telemetry ) {
					continue;
				}
				$ref   = new \ReflectionObject( $fn[0] );
				$state = [];
				foreach ( [ 'pending_spans', 'pending_tool_spans', 'agentic_root_span', 'carry_scope' ] as $name ) {
					if ( ! $ref->hasProperty( $name ) ) {
						continue;
					}
					$prop = $ref->getProperty( $name );
					$prop->setAccessible( true );
					$value          = $prop->getValue( $fn[0] );
					$state[ $name ] = is_array( $value ) ? 'keys:' . implode( ',', array_keys( $value ) ) : ( $value === null ? 'null' : 'set' );
				}
				return (string) wp_json_encode( $state );
			}
		}
		return 'no-instance';
	}

	private static function show( ?string $value ): string {
		return $value === null ? 'null' : "'" . $value . "'";
	}

	private static function write( string $line ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Test diagnostics to STDERR.
		fwrite( STDERR, '[wp-ai-telemetry-debug] ' . $line . "\n" );
	}
}
