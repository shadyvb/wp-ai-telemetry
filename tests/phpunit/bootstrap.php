<?php
/**
 * PHPUnit bootstrap for wp-ai-telemetry functional tests.
 *
 * Requires wp-env `tests-cli` (or a WordPress test library) with WP_TESTS_DIR set.
 * Run from repo root, e.g.:
 *   npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry ./vendor/bin/phpunit -c phpunit.xml.dist
 *
 * @package WP_AI_Telemetry\Tests
 */

define( 'WP_AI_TELEMETRY_TESTS_DIR', dirname( __DIR__ ) );
define( 'WP_AI_TELEMETRY_PLUGIN_DIR', dirname( __DIR__, 2 ) );

// Allow real HTTP for OpenAI, OTLP export, and observations REST (PHPUnit xml alone does not run for record script / ad-hoc CLI).
if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) ) {
	define( 'WP_HTTP_BLOCK_EXTERNAL', false );
}

require_once WP_AI_TELEMETRY_PLUGIN_DIR . '/vendor/autoload.php';
require_once WP_AI_TELEMETRY_PLUGIN_DIR . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

if ( ! \WP_AI_Telemetry\Tests\TestEnv::isUnitOrMultisiteOnlyRun() ) {
	\WP_AI_Telemetry\Tests\TestEnv::requireKeysForFunctional();
}

// Prime options before WordPress loads (WP test harness merges wp_tests_options).
$GLOBALS['wp_tests_options'] = array_merge(
	(array) ( $GLOBALS['wp_tests_options'] ?? [] ),
	[
		'active_plugins'                    => [
			\WP_AI_Telemetry\Tests\TestEnv::providerPlugin(),
			'wp-ai-telemetry/plugin.php',
		],
		'wp_ai_client_provider_credentials' => \WP_AI_Telemetry\Tests\TestEnv::credentialsOption(),
		'wp_ai_telemetry_settings'          => \WP_AI_Telemetry\Tests\TestEnv::wpAiTelemetrySettings( true ),
	],
	// WordPress 7.0+ reads provider keys from its Connectors settings instead.
	\WP_AI_Telemetry\Tests\TestEnv::connectorKeyOptions()
);

if ( false !== getenv( 'WP_TESTS_DIR' ) ) {
	$wp_tests_dir = getenv( 'WP_TESTS_DIR' );
} elseif ( false !== getenv( 'WP_DEVELOP_DIR' ) ) {
	$wp_tests_dir = getenv( 'WP_DEVELOP_DIR' ) . '/tests/phpunit';
} else {
	$wp_tests_dir = '/tmp/wordpress-tests-lib';
}

require_once $wp_tests_dir . '/includes/functions.php';

// Optional request/response diagnostics on STDERR (no message text): WP_AI_TELEMETRY_TESTS_DEBUG=1.
if ( \WP_AI_Telemetry\Tests\TestEnv::envString( 'WP_AI_TELEMETRY_TESTS_DEBUG' ) === '1' ) {
	\WP_AI_Telemetry\Tests\Support\GenerationDebugLog::register();
}

// Send the provider's requests to a compatible gateway (e.g. LiteLLM) when AI_TEST_BASE_URL is set.
if ( \WP_AI_Telemetry\Tests\TestEnv::baseUrl() !== '' ) {
	if ( \WP_AI_Telemetry\Tests\TestEnv::provider() === 'openai' ) {
		// The OpenAI provider supports alternate endpoints natively; the profile also lists the model,
		// because the provider's own model catalog only recognises OpenAI model ids.
		tests_add_filter(
			'ai_provider_for_openai_api_profile',
			static function () {
				static $compatible = null;
				if ( $compatible === null ) {
					$compatible = new \WP_AI_Telemetry\Tests\Support\OpenAiCompatibleProfile(
						\WP_AI_Telemetry\Tests\TestEnv::baseUrl(),
						\WP_AI_Telemetry\Tests\TestEnv::model()
					);
				}
				return $compatible;
			}
		);
	} else {
		tests_add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) {
				static $redirect = null;
				if ( $redirect === null ) {
					$redirect = new \WP_AI_Telemetry\Tests\Support\EndpointRedirect(
						\WP_AI_Telemetry\Tests\Support\EndpointRedirect::PROVIDER_BASE_URLS[ \WP_AI_Telemetry\Tests\TestEnv::provider() ],
						\WP_AI_Telemetry\Tests\TestEnv::baseUrl()
					);
				}
				return $redirect->maybe_redirect( $preempt, $args, $url );
			},
			10,
			3
		);
	}
}

tests_add_filter(
	'wp_abilities_api_categories_init',
	static function (): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			'wp-ai-telemetry-tests',
			[
				'label'       => 'WP AI Telemetry tests',
				'description' => 'Abilities for functional OTLP trace regression tests.',
			]
		);
	}
);

tests_add_filter(
	'wp_abilities_api_init',
	static function (): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		wp_register_ability(
			'wp-ai-telemetry-tests/return-constant',
			[
				'label'               => 'Return constant',
				'description'         => 'Returns a fixed string for tool-call tests.',
				'category'            => 'wp-ai-telemetry-tests',
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'noop' => [
							'type'        => 'string',
							'description' => 'Unused; OpenAI requires a non-empty properties map.',
						],
					],
					// Providers turn a no-argument call ("{}") into null input; default it to an empty object.
					'default'    => [],
				],
				'execute_callback'    => static function (): string {
					return 'forty-two';
				},
			]
		);

		wp_register_ability(
			'wp-ai-telemetry-tests/add-numbers',
			[
				'label'               => 'Add numbers',
				'description'         => 'Returns the sum of two integers.',
				'category'            => 'wp-ai-telemetry-tests',
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'a' => [
							'type'        => 'integer',
							'description' => 'First operand',
						],
						'b' => [
							'type'        => 'integer',
							'description' => 'Second operand',
						],
					],
					'required'   => [ 'a', 'b' ],
				],
				'execute_callback'    => static function ( array $input ): int {
					return (int) $input['a'] + (int) $input['b'];
				},
			]
		);
	}
);

require $wp_tests_dir . '/includes/bootstrap.php';
