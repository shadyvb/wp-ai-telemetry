<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests\Support;

use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use WordPress\AiClient\Tools\DTO\FunctionCall;

/**
 * Text generation model that answers from a script instead of calling an API.
 *
 * Lets integration tests drive the real WP AI Client (core on WordPress 7.0+,
 * the standalone plugin on 6.x) without network access or API keys.
 *
 * Each turn is either `[ 'text' => string ]` or
 * `[ 'tool_call' => [ 'id' => string, 'name' => string, 'args' => array ] ]`.
 */
final class FakeTextModel implements ModelInterface, TextGenerationModelInterface {

	public const PROVIDER_ID   = 'fake-ai';
	public const MODEL_ID      = 'fake-model-1';
	public const INPUT_TOKENS  = 12;
	public const OUTPUT_TOKENS = 5;

	/**
	 * Remaining scripted turns.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $turns;

	private ModelConfig $config;

	/**
	 * Prompts the model received, one list of messages per call.
	 *
	 * @var list<list<Message>>
	 */
	public array $received = [];

	/**
	 * @param list<array<string, mixed>> $turns Scripted answers, used in order.
	 */
	public function __construct( array $turns ) {
		$this->turns  = $turns;
		$this->config = new ModelConfig();
	}

	public static function text( string $answer ): self {
		return new self( [ [ 'text' => $answer ] ] );
	}

	public function metadata(): ModelMetadata {
		return new ModelMetadata(
			self::MODEL_ID,
			'Fake model',
			[ CapabilityEnum::textGeneration(), CapabilityEnum::chatHistory() ],
			[]
		);
	}

	public function providerMetadata(): ProviderMetadata {
		return new ProviderMetadata( self::PROVIDER_ID, 'Fake AI', ProviderTypeEnum::cloud() );
	}

	public function setConfig( ModelConfig $config ): void {
		$this->config = $config;
	}

	public function getConfig(): ModelConfig {
		return $this->config;
	}

	/**
	 * @param list<Message> $prompt Messages sent to the model.
	 */
	public function generateTextResult( array $prompt ): GenerativeAiResult {
		$this->received[] = $prompt;

		$turn = array_shift( $this->turns );
		if ( $turn === null ) {
			throw new \RuntimeException( 'FakeTextModel has no scripted turn left.' );
		}

		$candidates = [];
		if ( ! empty( $turn['split_candidates'] ) ) {
			// Some providers return one candidate per output item, e.g. an (empty) text item and a tool-call item.
			$candidates[] = new Candidate( new ModelMessage( [ new MessagePart( (string) ( $turn['text'] ?? '' ) ) ] ), FinishReasonEnum::stop() );
		}
		if ( isset( $turn['tool_call'] ) ) {
			$call         = $turn['tool_call'];
			$part         = new MessagePart( new FunctionCall( $call['id'], $call['name'], $call['args'] ) );
			$candidates[] = new Candidate( new ModelMessage( [ $part ] ), FinishReasonEnum::toolCalls() );
		} elseif ( $candidates === [] ) {
			$candidates[] = new Candidate( new ModelMessage( [ new MessagePart( (string) $turn['text'] ) ] ), FinishReasonEnum::stop() );
		}

		return new GenerativeAiResult(
			'fake-result-' . count( $this->received ),
			$candidates,
			new TokenUsage( self::INPUT_TOKENS, self::OUTPUT_TOKENS, self::INPUT_TOKENS + self::OUTPUT_TOKENS ),
			$this->providerMetadata(),
			$this->metadata()
		);
	}
}
