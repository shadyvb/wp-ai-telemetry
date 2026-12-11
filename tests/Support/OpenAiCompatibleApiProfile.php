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

/**
 * Routes the OpenAI provider to an OpenAI-compatible gateway (e.g. a LiteLLM proxy) in functional tests.
 *
 * Registered via the `ai_provider_for_openai_api_profile` filter only when `OPENAI_BASE_URL` is set.
 * The standard OpenAI model catalog parser only recognises OpenAI model IDs (gpt-*, o*), so this
 * profile advertises the configured `OPENAI_MODEL` as a text-generation model instead.
 *
 * phpcs:disable VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- interface signatures.
 */
final class OpenAiCompatibleApiProfile implements OpenAiApiProfileInterface {

	private string $base_url;

	private string $model_id;

	public function __construct( string $base_url, string $model_id ) {
		$this->base_url = rtrim( $base_url, '/' );
		$this->model_id = $model_id;
	}

	public function getCacheKey(): string {
		return 'wp-ai-telemetry-tests-compat-' . md5( $this->base_url . '|' . $this->model_id );
	}

	public function supportsOperation( string $operation ): bool {
		return true;
	}

	public function getRequestUrl( string $default_url, string $path, string $operation ): string {
		return $this->base_url . '/' . ltrim( $path, '/' );
	}

	public function prepareRequest( Request $request, string $operation ): Request {
		return $request;
	}

	public function normalizeResponse( Response $response, string $operation ): Response {
		return $response;
	}

	/**
	 * @return list<ModelMetadata>
	 */
	public function parseModelMetadataList( Response $response ): ?array {
		$options = [
			new SupportedOption( OptionEnum::systemInstruction() ),
			new SupportedOption( OptionEnum::candidateCount() ),
			new SupportedOption( OptionEnum::maxTokens() ),
			new SupportedOption( OptionEnum::stopSequences() ),
			new SupportedOption( OptionEnum::temperature() ),
			new SupportedOption( OptionEnum::topP() ),
			new SupportedOption( OptionEnum::outputMimeType(), [ 'text/plain', 'application/json' ] ),
			new SupportedOption( OptionEnum::outputSchema() ),
			new SupportedOption( OptionEnum::functionDeclarations() ),
			new SupportedOption( OptionEnum::customOptions() ),
			new SupportedOption( OptionEnum::inputModalities(), [ [ ModalityEnum::text() ] ] ),
			new SupportedOption( OptionEnum::outputModalities(), [ [ ModalityEnum::text() ] ] ),
		];

		return [
			new ModelMetadata(
				$this->model_id,
				$this->model_id,
				[ CapabilityEnum::textGeneration(), CapabilityEnum::chatHistory() ],
				$options
			),
		];
	}
}
