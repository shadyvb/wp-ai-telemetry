<?php

declare(strict_types=1);

namespace WP_AI_Telemetry\Tests\Integration;

use OpenTelemetry\SDK\Trace\SpanDataInterface;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Messages\Enums\MessagePartChannelEnum;
use WordPress\AiClient\Messages\DTO\UserMessage;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Tools\DTO\FunctionResponse;
use WP_AI_Telemetry\Session;
use WP_AI_Telemetry\Settings;
use WP_AI_Telemetry\Telemetry;
use WP_AI_Telemetry\Tests\Support\FakeProvider;
use WP_AI_Telemetry\Tests\Support\FakeTextModel;
use WP_AI_Telemetry\Tests\Support\SpanCapture;
use WP_UnitTestCase;

/**
 * End-to-end checks against the WP AI Client that ships with the WordPress version under test.
 *
 * Prompts go through `wp_ai_client_prompt()` with a scripted model, so the real client fires
 * `wp_ai_client_before_generate_result` / `wp_ai_client_after_generate_result` and the plugin's
 * spans are captured in memory. If a WordPress release stops firing those hooks, or changes the
 * event objects, these tests fail.
 *
 * @coversNothing
 */
class AiClientTracingTest extends WP_UnitTestCase {

	private const SPAN_NAME = 'chat ' . FakeTextModel::PROVIDER_ID . '/' . FakeTextModel::MODEL_ID;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		FakeProvider::register();
	}

	public function set_up(): void {
		parent::set_up();
		Session::end();
		SpanCapture::reset();
	}

	public function tear_down(): void {
		Session::end();
		parent::tear_down();
	}

	public function test_ai_client_is_available(): void {
		self::assertTrue( function_exists( 'wp_ai_client_prompt' ), 'wp_ai_client_prompt() is missing.' );
		self::assertNotFalse(
			has_action( 'wp_ai_client_before_generate_result' ),
			'The plugin did not hook into wp_ai_client_before_generate_result; is telemetry enabled?'
		);
	}

	public function test_text_prompt_fires_hooks_and_exports_chat_span(): void {
		$before_count = did_action( 'wp_ai_client_before_generate_result' );
		$after_count  = did_action( 'wp_ai_client_after_generate_result' );

		$result = $this->generate( 'Say hello.', FakeTextModel::text( 'Hello from the fake model.' ), 0.2 );

		self::assertSame( 'Hello from the fake model.', $result->toText() );
		self::assertSame( $before_count + 1, did_action( 'wp_ai_client_before_generate_result' ), 'Before-generate hook did not fire.' );
		self::assertSame( $after_count + 1, did_action( 'wp_ai_client_after_generate_result' ), 'After-generate hook did not fire.' );

		$spans = SpanCapture::spans();
		self::assertCount( 1, $spans, 'Expected exactly one exported span.' );
		$span = $spans[0];

		self::assertSame( self::SPAN_NAME, $span->getName() );
		self::assertSame( FakeTextModel::PROVIDER_ID, $this->attr( $span, 'gen_ai.provider.name' ) );
		self::assertSame( 'chat', $this->attr( $span, 'gen_ai.operation.name' ) );
		self::assertSame( FakeTextModel::MODEL_ID, $this->attr( $span, 'gen_ai.request.model' ) );
		self::assertSame( 0.2, $this->attr( $span, 'gen_ai.request.temperature' ) );
		self::assertSame( FakeTextModel::MODEL_ID, $this->attr( $span, 'gen_ai.response.model' ) );
		self::assertSame( FakeTextModel::INPUT_TOKENS, $this->attr( $span, 'gen_ai.usage.input_tokens' ) );
		self::assertSame( FakeTextModel::OUTPUT_TOKENS, $this->attr( $span, 'gen_ai.usage.output_tokens' ) );
		self::assertSame( '["stop"]', $this->attr( $span, 'gen_ai.response.finish_reasons' ) );
		self::assertStringContainsString( 'Say hello.', (string) $this->attr( $span, 'gen_ai.input.messages' ) );
		self::assertStringContainsString( 'Hello from the fake model.', (string) $this->attr( $span, 'gen_ai.output.messages' ) );
		self::assertNotEmpty( $this->attr( $span, 'gen_ai.conversation.id' ), 'A conversation id should be set automatically.' );
	}

	public function test_calls_in_one_session_share_a_conversation_id(): void {
		Session::start( 'integration-session' );

		$this->generate( 'First question.', FakeTextModel::text( 'First answer.' ) );
		$this->generate( 'Second question.', FakeTextModel::text( 'Second answer.' ) );

		$spans = SpanCapture::spans();
		self::assertCount( 2, $spans );
		foreach ( $spans as $span ) {
			self::assertSame( 'integration-session', $this->attr( $span, 'gen_ai.conversation.id' ) );
		}
		self::assertNotSame( $spans[0]->getTraceId(), $spans[1]->getTraceId(), 'Separate prompts should be separate traces.' );
	}

	public function test_tool_call_turns_are_traced_as_one_agentic_trace(): void {
		$model = new FakeTextModel(
			[
				[
					'tool_call' => [
						'id'   => 'call_1',
						'name' => 'get_weather',
						'args' => [ 'city' => 'Cairo' ],
					],
				],
				[ 'text' => 'It is sunny in Cairo.' ],
			]
		);

		$question = new UserMessage( [ new MessagePart( 'What is the weather in Cairo?' ) ] );
		$first    = $this->generate( [ $question ], $model );

		$call = $first->getCandidates()[0]->getMessage()->getParts()[0]->getFunctionCall();
		self::assertNotNull( $call, 'The first turn should return a function call.' );

		$history = [
			$question,
			new ModelMessage( [ new MessagePart( $call ) ] ),
			new UserMessage( [ new MessagePart( new FunctionResponse( 'call_1', 'get_weather', [ 'forecast' => 'sunny' ] ) ) ] ),
		];
		$final   = $this->generate( $history, $model );

		self::assertSame( 'It is sunny in Cairo.', $final->toText() );

		$spans = SpanCapture::spans();
		self::assertCount( 3, $spans, 'Expected the root chat span, the tool span and the second chat span.' );

		$by_name = [];
		foreach ( $spans as $span ) {
			$by_name[ $span->getName() ][] = $span;
		}
		self::assertArrayHasKey( 'execute_tool get_weather', $by_name );
		self::assertCount( 2, $by_name[ self::SPAN_NAME ] ?? [] );

		$tool = $by_name['execute_tool get_weather'][0];
		self::assertSame( 'get_weather', $this->attr( $tool, 'gen_ai.tool.name' ) );
		self::assertSame( 'call_1', $this->attr( $tool, 'gen_ai.tool.call.id' ) );
		self::assertStringContainsString( 'Cairo', (string) $this->attr( $tool, 'gen_ai.tool.call.arguments' ) );
		self::assertStringContainsString( 'sunny', (string) $this->attr( $tool, 'gen_ai.tool.call.result' ) );

		// The first chat span is the root: it ends last and carries the final answer.
		$root = end( $spans );
		self::assertSame( self::SPAN_NAME, $root->getName() );
		self::assertStringContainsString( 'It is sunny in Cairo.', (string) $this->attr( $root, 'gen_ai.output.messages' ) );

		foreach ( $spans as $span ) {
			self::assertSame( $root->getTraceId(), $span->getTraceId(), 'All turns should share one trace.' );
			if ( $span !== $root ) {
				self::assertSame( $root->getSpanId(), $span->getParentSpanId(), $span->getName() . ' should be a child of the root span.' );
			}
		}
	}

	public function test_input_messages_skip_reasoning_parts(): void {
		$history = [
			new UserMessage( [ new MessagePart( 'First question.' ) ] ),
			new ModelMessage(
				[
					new MessagePart( 'Private reasoning about the question.', MessagePartChannelEnum::thought() ),
					new MessagePart( 'First answer.' ),
				]
			),
			new UserMessage( [ new MessagePart( 'Second question.' ) ] ),
		];
		$this->generate( $history, FakeTextModel::text( 'Second answer.' ) );

		$spans = SpanCapture::spans();
		self::assertCount( 1, $spans );
		$input = (string) $this->attr( $spans[0], 'gen_ai.input.messages' );
		self::assertStringContainsString( 'First answer.', $input );
		self::assertStringNotContainsString( 'Private reasoning', $input );
	}

	public function test_finish_reasons_cover_every_candidate(): void {
		// Some providers return one candidate per output item: an empty text item, then the tool call.
		$model = new FakeTextModel(
			[
				[
					'split_candidates' => true,
					'tool_call'        => [
						'id'   => 'call_1',
						'name' => 'get_weather',
						'args' => [ 'city' => 'Cairo' ],
					],
				],
				[ 'text' => 'It is sunny in Cairo.' ],
			]
		);

		$question = new UserMessage( [ new MessagePart( 'What is the weather in Cairo?' ) ] );
		$first    = $this->generate( [ $question ], $model );
		self::assertCount( 2, $first->getCandidates() );

		$call = $first->getCandidates()[1]->getMessage()->getParts()[0]->getFunctionCall();
		self::assertNotNull( $call );
		$this->generate(
			[
				$question,
				new ModelMessage( [ new MessagePart( $call ) ] ),
				new UserMessage( [ new MessagePart( new FunctionResponse( 'call_1', 'get_weather', [ 'forecast' => 'sunny' ] ) ) ] ),
			],
			$model
		);

		$reasons = [];
		$names   = [];
		foreach ( SpanCapture::spans() as $span ) {
			$names[]   = $span->getName();
			$reasons[] = (string) $this->attr( $span, 'gen_ai.response.finish_reasons' );
		}
		self::assertContains( 'execute_tool get_weather', $names, 'The tool call in the second candidate should get a tool span.' );
		self::assertContains( '["stop","tool_calls"]', $reasons, 'The tool-call turn should report the finish reason of both candidates.' );
	}

	public function test_log_prompts_off_drops_all_message_content(): void {
		// Swap the plugin's hooks for an instance with content logging off.
		// WP_UnitTestCase restores the original hooks after the test.
		remove_all_actions( 'wp_ai_client_before_generate_result' );
		remove_all_actions( 'wp_ai_client_after_generate_result' );
		( new Telemetry( array_merge( Settings::get_merged(), [ 'log_prompts' => false ] ) ) )->register_hooks();

		$model = new FakeTextModel(
			[
				[
					'tool_call' => [
						'id'   => 'call_1',
						'name' => 'get_weather',
						'args' => [ 'city' => 'Cairo' ],
					],
				],
				[ 'text' => 'It is sunny in Cairo.' ],
			]
		);

		$question = new UserMessage( [ new MessagePart( 'What is the weather in Cairo?' ) ] );
		$first    = wp_ai_client_prompt( [ $question ] )
			->using_model( $model )
			->using_system_instruction( 'Secret system rule.' )
			->generate_text_result();
		self::assertInstanceOf( GenerativeAiResult::class, $first );
		$call = $first->getCandidates()[0]->getMessage()->getParts()[0]->getFunctionCall();
		self::assertNotNull( $call );

		$this->generate(
			[
				$question,
				new ModelMessage( [ new MessagePart( $call ) ] ),
				new UserMessage( [ new MessagePart( new FunctionResponse( 'call_1', 'get_weather', [ 'forecast' => 'sunny' ] ) ) ] ),
			],
			$model
		);

		$spans = SpanCapture::spans();
		self::assertCount( 3, $spans, 'Expected the root chat span, the tool span and the second chat span.' );

		$content_keys = [
			'gen_ai.system_instructions',
			'gen_ai.input.messages',
			'gen_ai.output.messages',
			'gen_ai.tool.call.arguments',
			'gen_ai.tool.call.result',
		];
		$tool_names   = [];
		foreach ( $spans as $span ) {
			foreach ( $content_keys as $key ) {
				self::assertNull( $this->attr( $span, $key ), $key . ' must not be recorded on ' . $span->getName() . ' when log_prompts is off.' );
			}
			$tool_names[] = $this->attr( $span, 'gen_ai.tool.name' );
		}
		// Metadata still flows.
		self::assertContains( 'get_weather', $tool_names );
		// The root chat span ends last.
		self::assertSame( FakeTextModel::INPUT_TOKENS, $this->attr( end( $spans ), 'gen_ai.usage.input_tokens' ) );
	}

	public function test_log_prompts_on_records_system_instructions(): void {
		$result = wp_ai_client_prompt( 'Say hello.' )
			->using_model( FakeTextModel::text( 'Hello.' ) )
			->using_system_instruction( 'Secret system rule.' )
			->generate_text_result();
		self::assertInstanceOf( GenerativeAiResult::class, $result );

		$spans = SpanCapture::spans();
		self::assertCount( 1, $spans );
		self::assertSame( 'Secret system rule.', $this->attr( $spans[0], 'gen_ai.system_instructions' ) );
	}

	/**
	 * @param string|list<\WordPress\AiClient\Messages\DTO\Message> $prompt      Prompt text or message history.
	 * @param FakeTextModel                                          $model       Scripted model to answer.
	 * @param float|null                                             $temperature Optional sampling temperature.
	 */
	private function generate( string|array $prompt, FakeTextModel $model, ?float $temperature = null ): GenerativeAiResult {
		$builder = wp_ai_client_prompt( $prompt )->using_model( $model );
		if ( $temperature !== null ) {
			$builder = $builder->using_temperature( $temperature );
		}
		$result = $builder->generate_text_result();
		if ( is_wp_error( $result ) ) {
			self::fail( 'generate_text_result() returned WP_Error: ' . $result->get_error_message() );
		}
		self::assertInstanceOf( GenerativeAiResult::class, $result );
		return $result;
	}

	private function attr( SpanDataInterface $span, string $key ): mixed {
		return $span->getAttributes()->get( $key );
	}
}
