<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests\Support;

use WP_AI_Telemetry\Tests\TestEnv;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\UserMessage;

/**
 * Runs WP AI Client prompts for functional tests (no wp-ai-demo dependency).
 */
final class AgenticPromptRunner {

	/**
	 * Selects the provider under test (default: AI_TEST_PROVIDER) and, when set, the AI_TEST_MODEL model.
	 *
	 * @param object      $builder  WP AI Client prompt builder.
	 * @param string|null $provider Provider id, or null for the configured one.
	 * @return object
	 */
	private static function forProvider( $builder, ?string $provider ) {
		$builder = $builder->using_provider( $provider ?? TestEnv::provider() );
		$model   = TestEnv::model();
		return $model === '' ? $builder : $builder->using_model_preference( $model );
	}

	public static function withTestMarker( string $prompt, string $marker ): string {
		return $prompt . "\n\nTest run id: " . $marker;
	}

	/**
	 * Single-turn text generation (no tools).
	 */
	public static function runSingleTurnText( string $prompt, ?string $provider = null ): string|\WP_Error {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new \WP_Error( 'no_ai_client', 'wp_ai_client_prompt is not available.' );
		}
		$builder = self::forProvider( wp_ai_client_prompt( $prompt ), $provider )
			->using_system_instruction(
				'You are a test harness assistant. Follow the user instructions exactly. Be brief.'
			);
		try {
			return $builder->generate_text();
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'generation_error', $e->getMessage() );
		}
	}

	/**
	 * Agentic loop with given ability names (full wp-ai-telemetry-tests/... ids).
	 *
	 * @param list<string> $ability_ids
	 */
	public static function runWithAbilities(
		string $prompt,
		?string $provider,
		array $ability_ids,
		int $max_iterations = 6
	): string|\WP_Error {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new \WP_Error( 'no_ai_client', 'wp_ai_client_prompt is not available.' );
		}
		// WordPress 7.0+ ships the resolver in core; earlier versions use the bundled WP AI Client.
		$resolver = class_exists( \WP_AI_Client_Ability_Function_Resolver::class )
			? new \WP_AI_Client_Ability_Function_Resolver( ...$ability_ids )
			: new \WordPress\AI_Client\Builders\Helpers\Ability_Function_Resolver( ...$ability_ids );

		// Full conversation in order. with_history() prepends, so chaining it after each turn would put the
		// tool results before the user's prompt; rebuild the prompt from this list on every turn instead.
		$history = [ new UserMessage( [ new MessagePart( $prompt ) ] ) ];

		for ( $i = 0; $i < $max_iterations; $i++ ) {
			$builder = self::forProvider( wp_ai_client_prompt( $history ), $provider )
				->using_system_instruction(
					'You are a test harness assistant. When a tool is required to answer, call it exactly once with the parameters implied by the user. Then answer using the tool result. Be brief.'
				)
				->using_abilities( ...$ability_ids );
			try {
				$result = $builder->generate_text_result();
			} catch ( \Throwable $e ) {
				return new \WP_Error( 'generation_error', $e->getMessage() );
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$candidates = $result->getCandidates();
			if ( empty( $candidates ) ) {
				return new \WP_Error( 'no_candidates', 'No candidates returned.' );
			}
			// Some OpenAI-compatible gateways (e.g. LiteLLM bridging Responses to chat completions)
			// return an empty message item before the function_call item, and the OpenAI provider
			// maps each output item to its own candidate. Use the first candidate with tool calls.
			$message = $candidates[0]->getMessage();
			foreach ( $candidates as $candidate ) {
				if ( $resolver->has_ability_calls( $candidate->getMessage() ) ) {
					$message = $candidate->getMessage();
					break;
				}
			}
			if ( ! $resolver->has_ability_calls( $message ) ) {
				try {
					return $result->toText();
				} catch ( \Throwable $e ) {
					return new \WP_Error( 'no_text', $e->getMessage() );
				}
			}
			$history[] = $message;
			$history[] = $resolver->execute_abilities( $message );
		}
		return new \WP_Error( 'max_iterations', 'Tool loop exceeded max iterations.' );
	}
}
