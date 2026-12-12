<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests;

use Dotenv\Dotenv;

/**
 * Loads .env from the plugin root and exposes required keys for functional tests.
 */
final class TestEnv {

	private static bool $loaded = false;

	/**
	 * @var array<string, string>
	 */
	private static array $required = [
		'OTLP_ENDPOINT',
		'OTLP_AUTH_USERNAME',
		'OTLP_AUTH_PASSWORD',
		'OTEL_BACKEND_PUBLIC_BASE_URL',
	];

	public static function pluginRoot(): string {
		return dirname( __DIR__, 3 );
	}

	/**
	 * Whether PHPUnit was started in a mode that does not hit OpenAI or the OTLP backend.
	 */
	public static function isUnitOrMultisiteOnlyRun(): bool {
		$argv = $_SERVER['argv'] ?? [];
		for ( $i = 0, $n = count( $argv ); $i < $n; $i++ ) {
			$a = $argv[ $i ];
			if ( $a === '--testsuite' && isset( $argv[ $i + 1 ] ) && $argv[ $i + 1 ] === 'unit' ) {
				return true;
			}
			if ( strncmp( $a, '--testsuite=', 12 ) === 0 && substr( $a, 12 ) === 'unit' ) {
				return true;
			}
			if ( $a === '-c' && isset( $argv[ $i + 1 ] ) && str_contains( (string) $argv[ $i + 1 ], 'multisite.xml' ) ) {
				return true;
			}
		}
		return false;
	}

	public static function loadDotenv(): void {
		if ( self::$loaded ) {
			return;
		}
		$root = self::pluginRoot();
		if ( is_readable( $root . '/.env' ) ) {
			Dotenv::createImmutable( $root )->load();
		}
		self::$loaded = true;
	}

	public static function envString( string $key ): string {
		self::loadDotenv();
		$v = $_ENV[ $key ] ?? $_SERVER[ $key ] ?? getenv( $key );
		if ( $v === false || $v === null ) {
			return '';
		}
		return (string) $v;
	}

	public static function requireKeysForFunctional(): void {
		self::loadDotenv();
		$missing = [];
		if ( self::apiKey() === '' ) {
			$missing[] = self::provider() === 'openai' ? 'AI_TEST_API_KEY (or OPENAI_API_KEY)' : 'AI_TEST_API_KEY';
		}
		foreach ( self::$required as $key ) {
			if ( self::envString( $key ) === '' ) {
				$missing[] = $key;
			}
		}
		if ( $missing !== [] ) {
			throw new \RuntimeException(
				'Missing required environment variables for functional tests: ' . implode( ', ', $missing )
				. '. Copy .env.example to .env in the plugin root and set values.'
			);
		}
	}

	/**
	 * OTLP HTTP base URL for the plugin (OtlpTracerProvider appends `/v1/traces`).
	 */
	public static function otlpEndpoint(): string {
		self::loadDotenv();
		return rtrim( self::envString( 'OTLP_ENDPOINT' ), '/' );
	}

	/**
	 * Base URL for the backend’s public HTTP API used to list traces/observations in functional tests.
	 * Not part of OTLP; must match whatever service exposes `/api/public/traces` and `/api/public/observations`.
	 */
	public static function otelBackendPublicBaseUrl(): string {
		self::loadDotenv();
		return rtrim( self::envString( 'OTEL_BACKEND_PUBLIC_BASE_URL' ), '/' );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function wpAiTelemetrySettings( bool $enabled = true ): array {
		self::loadDotenv();
		return [
			'enabled'         => $enabled,
			'otlp_endpoint'   => self::otlpEndpoint(),
			'auth_public_key' => self::envString( 'OTLP_AUTH_USERNAME' ),
			'auth_secret_key' => self::envString( 'OTLP_AUTH_PASSWORD' ),
			'log_prompts'     => true,
			'sampling_rate'   => 1.0,
		];
	}

	/**
	 * Provider plugins the functional tests can run against: provider id => plugin file.
	 */
	public const PROVIDER_PLUGINS = [
		'openai'    => 'ai-provider-for-openai/plugin.php',
		'anthropic' => 'ai-provider-for-anthropic/plugin.php',
		'google'    => 'ai-provider-for-google/plugin.php',
	];

	/**
	 * Provider id the functional tests use (AI_TEST_PROVIDER), default "openai".
	 */
	public static function provider(): string {
		self::loadDotenv();
		$provider = strtolower( trim( self::envString( 'AI_TEST_PROVIDER' ) ) );
		if ( $provider === '' ) {
			return 'openai';
		}
		if ( ! isset( self::PROVIDER_PLUGINS[ $provider ] ) ) {
			throw new \RuntimeException( 'Unsupported AI_TEST_PROVIDER "' . $provider . '". Use one of: ' . implode( ', ', array_keys( self::PROVIDER_PLUGINS ) ) . '.' );
		}
		return $provider;
	}

	/**
	 * Plugin file of the provider under test, for active_plugins.
	 */
	public static function providerPlugin(): string {
		return self::PROVIDER_PLUGINS[ self::provider() ];
	}

	/**
	 * API key for the provider under test (AI_TEST_API_KEY; OPENAI_API_KEY still works for openai).
	 */
	public static function apiKey(): string {
		return self::providerSetting( 'AI_TEST_API_KEY', 'OPENAI_API_KEY' );
	}

	/**
	 * Optional endpoint to send the provider's requests to instead of its public API, for example
	 * a LiteLLM proxy (AI_TEST_BASE_URL; OPENAI_BASE_URL still works for openai). Empty = public API.
	 */
	public static function baseUrl(): string {
		return rtrim( self::providerSetting( 'AI_TEST_BASE_URL', 'OPENAI_BASE_URL' ), '/' );
	}

	/**
	 * Optional model to request (AI_TEST_MODEL; OPENAI_MODEL still works for openai). Empty = provider default.
	 */
	public static function model(): string {
		return self::providerSetting( 'AI_TEST_MODEL', 'OPENAI_MODEL' );
	}

	/**
	 * Fixture set (sub-directory of tests/fixtures/observations) for this provider/model combination.
	 * Traces legitimately differ between providers (span names, finish reasons, tool-call ids).
	 */
	public static function fixtureSet(): string {
		self::loadDotenv();
		$set = trim( self::envString( 'AI_TEST_FIXTURES' ) );
		$set = $set === '' ? self::provider() : $set;
		if ( preg_match( '/^[a-z0-9][a-z0-9._-]*$/', $set ) !== 1 ) {
			throw new \RuntimeException( 'AI_TEST_FIXTURES must be a simple directory name.' );
		}
		return $set;
	}

	/**
	 * @return array<string, string>
	 */
	public static function credentialsOption(): array {
		return [
			self::provider() => self::apiKey(),
		];
	}

	/**
	 * The same key as a WordPress 7.0+ Connectors option (connectors_ai_{provider}_api_key).
	 *
	 * @return array<string, string>
	 */
	public static function connectorKeyOptions(): array {
		return [
			'connectors_ai_' . self::provider() . '_api_key' => self::apiKey(),
		];
	}

	private static function providerSetting( string $key, string $openai_fallback ): string {
		self::loadDotenv();
		$value = trim( self::envString( $key ) );
		if ( $value === '' && self::provider() === 'openai' ) {
			$value = trim( self::envString( $openai_fallback ) );
		}
		return $value;
	}

	/**
	 * HTTP Basic Authorization value for OTLP export and for the public traces/observations API in functional tests.
	 *
	 * Functional tests require non-empty `OTLP_AUTH_USERNAME` / `OTLP_AUTH_PASSWORD` (see `requireKeysForFunctional()`).
	 */
	public static function otlpBasicAuthHeader(): string {
		self::loadDotenv();
		$user = self::envString( 'OTLP_AUTH_USERNAME' );
		$pass = self::envString( 'OTLP_AUTH_PASSWORD' );
		return 'Basic ' . base64_encode( $user . ':' . $pass );
	}

	/**
	 * Settings merged with defaults when telemetry must be off (no OTLP credentials required).
	 *
	 * @return array<string, mixed>
	 */
	public static function telemetryDisabledSettings(): array {
		return [
			'enabled'         => false,
			'otlp_endpoint'   => '',
			'auth_public_key' => '',
			'auth_secret_key' => '',
			'log_prompts'     => true,
			'sampling_rate'   => 1.0,
		];
	}
}
