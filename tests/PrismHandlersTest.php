<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\NumberSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;

beforeEach(fn () => Http::preventStrayRequests());

function sparkPrismRequest(string $kind = 'text')
{
    $request = Prism::{$kind}()->using('spark', 'test-model', ['url' => 'https://spark.test/v1']);

    return $kind === 'structured'
        ? $request->withSchema(new ObjectSchema('score', 'A score', [new NumberSchema('score', 'The score')], ['score']))
        : $request;
}

function sparkPrismCompletion(string $text = 'Done'): array
{
    return [
        'id' => 'prism-test',
        'model' => 'test-model',
        'choices' => [['message' => ['role' => 'assistant', 'content' => $text, 'reasoning_content' => 'Reasoning'], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2],
    ];
}

it('rejects http 200 provider errors before interpreting a finish reason', function (string $kind) {
    Http::fake(['spark.test/*' => Http::response(['error' => ['code' => 'busy', 'message' => 'Model is unavailable']])]);
    $request = sparkPrismRequest($kind)->withPrompt('Hi');

    expect(fn () => $kind === 'text' ? $request->asText() : $request->asStructured())
        ->toThrow(PrismException::class, 'Spark Error: Model is unavailable');
})->with(['text', 'structured']);

it('keeps provider sampling defaults and lets explicit request options override them', function (string $kind, bool $explicit) {
    Http::fake(['spark.test/*' => Http::response(sparkPrismCompletion('{"score":7}'))]);
    $request = sparkPrismRequest($kind)
        ->withProviderOptions(['temperature' => 0.3, 'top_p' => 0.7, 'max_tokens' => 45])
        ->withPrompt('Hi');

    if ($explicit) {
        $request->usingTemperature(0.0)->usingTopP(0.9)->withMaxTokens(12);
    }

    $response = $kind === 'text' ? $request->asText() : $request->asStructured();
    expect($response->additionalContent['reasoning'])->toBe('Reasoning');
    Http::assertSent(fn (Request $request) => $request['temperature'] === ($explicit ? 0.0 : 0.3)
        && $request['top_p'] === ($explicit ? 0.9 : 0.7)
        && $request['max_tokens'] === ($explicit ? 12 : 45)
        && ! isset($request['tools']) && ! isset($request['tool_choice']));
})->with(['text', 'structured'])->with([false, true]);

it('preserves all fields on mixed reasoning stream chunks', function (bool $hasText) {
    $chunk = [
        'model' => 'test-model',
        'choices' => [['delta' => ['reasoning_content' => 'Thinking', ...($hasText ? ['content' => 'Answer'] : [])], 'finish_reason' => 'length']],
        'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 7, 'prompt_tokens_details' => ['cached_tokens' => 4]],
    ];
    Http::fake(['spark.test/*' => Http::response('data: '.json_encode($chunk)."\n\ndata: [DONE]\n\n")]);

    $events = collect(iterator_to_array(sparkPrismRequest()->withPrompt('Hi')->asStream()));
    expect($events->whereInstanceOf(StreamStartEvent::class)->first()->provider)->toBe('spark')
        ->and($events->whereInstanceOf(ThinkingEvent::class)->first()->delta)->toBe('Thinking')
        ->and($events->whereInstanceOf(ThinkingCompleteEvent::class))->toHaveCount(1)
        ->and($events->whereInstanceOf(TextDeltaEvent::class)->pluck('delta')->all())->toBe($hasText ? ['Answer'] : []);
    $end = $events->whereInstanceOf(StreamEndEvent::class)->first();
    expect($end->finishReason)->toBe(FinishReason::Length)
        ->and($end->usage->promptTokens)->toBe(11)
        ->and($end->usage->cacheReadInputTokens)->toBe(4);
})->with([false, true]);

it('rejects malformed or empty embedding responses', function (mixed $data) {
    Http::fake(['spark.test/*' => Http::response(['data' => $data])]);

    expect(fn () => sparkPrismRequest('embeddings')->fromInput('Hello')->asEmbeddings())
        ->toThrow(PrismException::class);
})->with([
    'scalar data' => ['invalid'],
    'empty list' => [[]],
    'scalar item' => [[false]],
    'missing vector' => [[['index' => 0]]],
    'empty vector' => [[['embedding' => []]]],
    'non-numeric vector' => [[['embedding' => [['nested']]]]],
    'empty base64' => [[['embedding' => '====']]],
    'invalid base64' => [[['embedding' => 'invalid!']]],
]);

it('preserves numeric and date retry after headers on prism rate limit errors', function (string $kind) {
    $header = match ($kind) {
        'seconds' => '30',
        'date' => gmdate('D, d M Y H:i:s \G\M\T', time() + 30),
        default => 'invalid',
    };
    Http::fake(['spark.test/*' => Http::response(['error' => ['message' => 'Slow down']], 429, ['Retry-After' => $header])]);

    try {
        sparkPrismRequest()->withPrompt('Hi')->asText();
        $this->fail('Expected rate limit exception');
    } catch (PrismRateLimitedException $e) {
        if ($kind === 'invalid') {
            expect($e->retryAfter)->toBeNull();
        } else {
            expect($e->retryAfter)->toBeBetween(29, 30);
        }
    }
})->with(['seconds', 'date', 'invalid']);
