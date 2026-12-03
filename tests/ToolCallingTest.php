<?php

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\NumberSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Tool as PrismTool;

use function Laravel\Ai\agent;

it('executes a tool and sends its result on the next step', function (string $path) {
    config()->set('ai.providers.spark.url', 'https://spark.test/v1');
    config()->set('ai.providers.spark.models.text.default', 'test-model');
    Http::preventStrayRequests();
    $toolCall = [
        'id' => 'tool-response', 'model' => 'test-model',
        'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
            'id' => 'call-1', 'type' => 'function',
            'function' => ['name' => 'lookup_answer', 'arguments' => '{"topic":"life"}'],
        ]]], 'finish_reason' => 'tool_calls']],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2],
    ];
    $answer = [
        'id' => 'answer-response', 'model' => 'test-model',
        'choices' => [['message' => ['role' => 'assistant', 'content' => '{"answer":42}'], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3],
    ];
    Http::fake(['spark.test/*' => Http::sequence()->push($toolCall)->push($answer)]);

    if ($path === 'sdk') {
        $tool = new class implements Tool
        {
            public function name(): string
            {
                return 'lookup_answer';
            }

            public function description(): string
            {
                return 'Look up an answer.';
            }

            public function schema(JsonSchema $schema): array
            {
                return ['topic' => $schema->string()->required()];
            }

            public function handle(ToolRequest $request): string
            {
                expect($request['topic'])->toBe('life');

                return '42';
            }
        };
        $response = agent('Use the tool.', tools: [$tool])->prompt('Answer?', provider: 'spark');
        expect($response->usage->inputTokens)->toBe(12);
    } else {
        $tool = (new PrismTool)->as('lookup_answer')->for('Look up an answer.')
            ->withStringParameter('topic', 'The topic')->using(function (string $topic): string {
                expect($topic)->toBe('life');

                return '42';
            });
        $request = Prism::{$path}()->using('spark', 'test-model', ['url' => 'https://spark.test/v1'])
            ->withTools([$tool])->withMaxSteps(3)->withPrompt('Answer?');

        if ($path === 'structured') {
            $request->withSchema(new ObjectSchema('answer', 'An answer', [new NumberSchema('answer', 'Answer')], ['answer']));
            $response = $request->asStructured();
            expect($response->structured['answer'])->toBe(42);
        } else {
            $response = $request->asText();
        }
    }

    expect($response->text)->toBe('{"answer":42}');
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => collect($request['messages'])->contains(
        fn (array $message) => $message['role'] === 'tool' && $message['tool_call_id'] === 'call-1' && $message['content'] === '42',
    ));
})->with(['sdk', 'text', 'structured']);

it('preserves mixed reasoning and usage while streaming a prism tool round trip', function () {
    Http::preventStrayRequests();
    $first = [
        'model' => 'test-model',
        'choices' => [['delta' => ['reasoning_content' => 'Checking', 'tool_calls' => [[
            'index' => 0, 'id' => 'call-1', 'type' => 'function',
            'function' => ['name' => 'lookup_answer', 'arguments' => '{}'],
        ]]], 'finish_reason' => 'tool_calls']],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2],
    ];
    $second = [
        'model' => 'test-model',
        'choices' => [['delta' => ['content' => '42'], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3],
    ];
    Http::fake(['spark.test/*' => Http::sequence()
        ->push('data: '.json_encode($first)."\n\ndata: [DONE]\n\n")
        ->push('data: '.json_encode($second)."\n\ndata: [DONE]\n\n")]);
    $tool = (new PrismTool)->as('lookup_answer')->for('Look up an answer.')->using(fn () => '42');
    $events = collect(iterator_to_array(Prism::text()->using('spark', 'test-model', ['url' => 'https://spark.test/v1'])
        ->withTools([$tool])->withMaxSteps(2)->withPrompt('Answer?')->asStream()));

    expect($events->whereInstanceOf(ThinkingEvent::class)->first()->delta)->toBe('Checking')
        ->and($events->whereInstanceOf(TextDeltaEvent::class)->last()->delta)->toBe('42')
        ->and($events->whereInstanceOf(StreamEndEvent::class)->last()->usage->promptTokens)->toBe(12);
    Http::assertSentCount(2);
});
