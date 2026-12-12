<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests\Support;

use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\OpenAiAiProvider\Contracts\OpenAiApiProfileInterface;
use WordPress\OpenAiAiProvider\Provider\OpenAiApiOperation;

/**
 * Sends the OpenAI provider's requests to an OpenAI-compatible endpoint (for example a LiteLLM proxy
 * in front of GLM) instead of api.openai.com. Test-only: enabled when AI_TEST_BASE_URL is set for the openai provider.
 *
 * The endpoint must serve `GET {base}/models` and `POST {base}/responses` (OpenAI Responses API),
 * because ai-provider-for-openai uses the Responses API for text generation.
 *
 * Only the configured model is offered, so `using_provider( 'openai' )` picks it.
 */
final class OpenAiCompatibleProfile implements OpenAiApiProfileInterface {

	private string $base_url;

	private string $model;

	public function __construct( string $base_url, string $model ) {
		$base_url = rtrim( $base_url, '/' );
		$scheme   = (string) wp_parse_url( $base_url, PHP_URL_SCHEME );
		$host     = (string) wp_parse_url( $base_url, PHP_URL_HOST );
		$is_local = in_array( $host, [ 'localhost', '127.0.0.1', 'host.docker.internal' ], true );
		if ( $host === '' || ( $scheme !== 'https' && ! ( $scheme === 'http' && $is_local ) ) ) {
			throw new \InvalidArgumentException( 'AI_TEST_BASE_URL must be an https URL (http only for localhost).' );
		}
		if ( $model === '' ) {
			throw new \InvalidArgumentException( 'AI_TEST_MODEL is required when the OpenAI provider uses AI_TEST_BASE_URL.' );
		}
		$this->base_url = $base_url;
		$this->model    = $model;
	}

	public function getCacheKey(): string {
		return 'wp-ai-telemetry-tests|' . $this->base_url . '|' . $this->model;
	}

	public function supportsOperation( string $operation ): bool {
		return in_array( $operation, [ OpenAiApiOperation::LIST_MODELS, OpenAiApiOperation::GENERATE_TEXT ], true );
	}

	// phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Signature required by the interface.
	public function getRequestUrl( string $default_url, string $path, string $operation ): string {
		return $this->base_url . '/' . ltrim( $path, '/' );
	}

	// phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Signature required by the interface.
	public function prepareRequest( Request $request, string $operation ): Request {
		return $request;
	}

	// phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Signature required by the interface.
	public function normalizeResponse( Response $response, string $operation ): Response {
		return $response;
	}

	/**
	 * The standard parser only recognises OpenAI model ids (gpt-*, o-series), so describe the configured
	 * model as a text model with tool support.
	 *
	 * @return list<ModelMetadata>
	 */
	// phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Signature required by the interface.
	public function parseModelMetadataList( Response $response ): ?array {
		return [
			new ModelMetadata(
				$this->model,
				$this->model,
				[
					CapabilityEnum::textGeneration(),
					CapabilityEnum::chatHistory(),
				],
				[
					new SupportedOption( OptionEnum::systemInstruction() ),
					new SupportedOption( OptionEnum::maxTokens() ),
					new SupportedOption( OptionEnum::temperature() ),
					new SupportedOption( OptionEnum::topP() ),
					new SupportedOption( OptionEnum::stopSequences() ),
					new SupportedOption( OptionEnum::functionDeclarations() ),
					new SupportedOption( OptionEnum::customOptions() ),
					new SupportedOption( OptionEnum::inputModalities(), [ [ ModalityEnum::text() ] ] ),
					new SupportedOption( OptionEnum::outputModalities(), [ [ ModalityEnum::text() ] ] ),
				]
			),
		];
	}
}
