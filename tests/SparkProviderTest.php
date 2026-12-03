<?php

use Illuminate\Http\Client\Request;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Ai;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\StreamStart;
use mindtwo\LaravelAiSpark\Exceptions\UnsupportedAttachmentException;
use mindtwo\LaravelAiSpark\SparkProvider;

use function Laravel\Ai\agent;

beforeEach(function () {
    Http::preventStrayRequests();

    config()->set('ai.providers.spark', [
        'driver' => 'spark',
        'key' => '',
        'url' => 'https://spark.test/v1/',
        'headers' => [
            'CF-Access-Client-Id' => 'client-id',
            'CF-Access-Client-Secret' => 'client-secret',
            'X-Empty' => null,
        ],
        'options' => [
            'chat_template_kwargs' => ['enable_thinking' => false],
        ],
        'models' => [
            'text' => ['default' => 'nvidia/test-model'],
        ],
    ]);
});

function sparkCompletion(string $content): array
{
    return [
        'id' => 'chatcmpl-1',
        'model' => 'nvidia/test-model',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => $content],
            'finish_reason' => 'stop',
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2],
    ];
}

it('resolves the spark driver through the ai manager', function () {
    expect(Ai::textProvider('spark'))
        ->toBeInstanceOf(SparkProvider::class)
        ->defaultTextModel()->toBe('nvidia/test-model');
});

it('sends chat completions with cloudflare access headers and default options', function () {
    Http::fake([
        'spark.test/v1/chat/completions' => Http::response(sparkCompletion('Hallo')),
    ]);

    $response = agent(instructions: 'Be brief.')->prompt('Hello', provider: 'spark');

    expect($response->text)->toBe('Hallo');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://spark.test/v1/chat/completions'
            && $request->header('CF-Access-Client-Id') === ['client-id']
            && $request->header('CF-Access-Client-Secret') === ['client-secret']
            && ! $request->hasHeader('X-Empty')
            && ! $request->hasHeader('Authorization')
            && $request['model'] === 'nvidia/test-model'
            && $request['chat_template_kwargs'] === ['enable_thinking' => false]
            && ! array_key_exists('tools', $request->data())
            && ! array_key_exists('tool_choice', $request->data());
    });
});

it('sends a bearer token when a key is configured', function () {
    config()->set('ai.providers.spark.key', 'secret-key');

    Http::fake([
        'spark.test/v1/chat/completions' => Http::response(sparkCompletion('Hallo')),
    ]);

    agent(instructions: 'Be brief.')->prompt('Hello', provider: 'spark');

    Http::assertSent(fn (Request $request) => $request->header('Authorization') === ['Bearer secret-key']);
});

it('requests structured output without the openrouter only flag', function () {
    Http::fake([
        'spark.test/v1/chat/completions' => Http::response(sparkCompletion('{"score":7}')),
    ]);

    $response = agent(
        instructions: 'Score the text.',
        schema: fn (JsonSchema $schema) => ['score' => $schema->integer()->required()],
    )->prompt('Laravel is great.', provider: 'spark');

    expect($response['score'])->toBe(7);

    Http::assertSent(function (Request $request) {
        return data_get($request->data(), 'response_format.type') === 'json_schema'
            && ! array_key_exists('structured_outputs', $request->data());
    });
});

it('fails with a clear message when cloudflare access redirects to its login page', function () {
    Http::fake([
        'spark.test/v1/chat/completions' => Http::response('', 302, ['Location' => 'https://mindtwo.cloudflareaccess.com/login']),
    ]);

    agent(instructions: 'Be brief.')->prompt('Hello', provider: 'spark');
})->throws(AiException::class, 'Cloudflare Access');

it('omits null max_tokens and extracts vllm prefix cache and reasoning_content usage', function () {
    Http::fake([
        'spark.test/v1/chat/completions' => Http::response([
            'id' => 'chatcmpl-vllm-1',
            'model' => 'nvidia/test-model',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => '42',
                    'reasoning_content' => '6 times 7 equals 42.',
                ],
                'finish_reason' => 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => 80,
                'completion_tokens' => 14,
                'prompt_tokens_details' => ['cached_tokens' => 64, 'created_cache_tokens' => 16],
                'completion_tokens_details' => ['reasoning_tokens' => 11],
            ],
        ]),
    ]);

    $response = agent(instructions: 'Compute.')->prompt('6 * 7', provider: 'spark');

    expect($response->text)->toBe('42')
        ->and($response->reasoning)->toBe('6 times 7 equals 42.')
        ->and($response->usage->inputTokens)->toBe(80)
        ->and($response->usage->outputTokens)->toBe(14)
        ->and($response->usage->cacheWriteInputTokens)->toBe(16)
        ->and($response->usage->cacheReadInputTokens)->toBe(64)
        ->and($response->usage->reasoningTokens)->toBe(11);

    Http::assertSent(fn (Request $request) => ! array_key_exists('max_tokens', $request->data()));
});

it('streams vllm delta.reasoning_content and usage chunks cleanly', function () {
    $sse = implode("\n\n", [
        'data: '.json_encode(['id' => 'c-1', 'model' => 'nvidia/test-model', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'Thinking...'], 'finish_reason' => null]]]),
        'data: '.json_encode(['id' => 'c-1', 'model' => 'nvidia/test-model', 'choices' => [['index' => 0, 'delta' => ['content' => 'Done'], 'finish_reason' => 'stop']]]),
        'data: '.json_encode(['id' => 'c-1', 'model' => 'nvidia/test-model', 'choices' => [], 'usage' => [
            'prompt_tokens' => 20,
            'completion_tokens' => 5,
            'prompt_tokens_details' => ['cached_tokens' => 12, 'created_cache_tokens' => 8],
            'completion_tokens_details' => ['reasoning_tokens' => 4],
        ]]),
        'data: [DONE]',
    ])."\n\n";

    Http::fake([
        'spark.test/v1/chat/completions' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $events = iterator_to_array(agent(instructions: 'Stream.')->stream('Hi', provider: 'spark'));

    $reasoning = array_values(array_filter($events, fn ($e) => $e instanceof ReasoningDelta));
    $ends = array_values(array_filter($events, fn ($e) => $e instanceof StreamEnd));
    $starts = array_values(array_filter($events, fn ($e) => $e instanceof StreamStart));

    expect($reasoning)->toHaveCount(1)
        ->and($starts[0]->provider)->toBe('spark')
        ->and($reasoning[0]->delta)->toBe('Thinking...')
        ->and($ends[0]->usage->cacheWriteInputTokens)->toBe(8)
        ->and($ends[0]->usage->cacheReadInputTokens)->toBe(12)
        ->and($ends[0]->usage->reasoningTokens)->toBe(4);
});

it('retains the response and retry after header on sdk rate limit errors', function () {
    Http::fake(['spark.test/*' => Http::response(['error' => ['message' => 'Slow down']], 429, ['Retry-After' => '30'])]);

    try {
        agent('Brief.')->prompt('Hi', provider: 'spark');
        $this->fail('Expected rate limit exception');
    } catch (RateLimitedException $e) {
        expect($e->getPrevious()->response->header('Retry-After'))->toBe('30');
    }

    Http::assertSentCount(1);
});

it('generates embeddings in float and base64 formats and omits default dimensions unless requested', function () {
    config()->set('ai.providers.spark.models.embeddings', [
        'default' => 'BAAI/bge-m3',
        'dimensions' => 1024,
    ]);

    $expected = array_map(fn (int $i): float => round(($i + 1) / 1024, 5), range(0, 1023));
    $base64 = base64_encode(pack('g*', ...$expected));

    Http::fake([
        'spark.test/v1/embeddings' => Http::sequence()
            ->push([
                'object' => 'list',
                'model' => 'BAAI/bge-m3',
                'data' => [['index' => 0, 'embedding' => $expected]],
                'usage' => ['total_tokens' => 4],
            ])
            ->push([
                'object' => 'list',
                'model' => 'Qwen/Qwen3-Embedding-8B',
                'data' => [['index' => 0, 'embedding' => array_slice($expected, 0, 512)]],
                'usage' => ['total_tokens' => 4],
            ])
            ->push([
                'object' => 'list',
                'model' => 'BAAI/bge-m3',
                'data' => [['index' => 0, 'embedding' => $base64]],
                'usage' => ['total_tokens' => 4],
            ]),
    ]);

    $first = Embeddings::for(['Hello'])->generate(provider: 'spark');
    expect($first->embeddings[0])->toHaveCount(1024);

    $second = Embeddings::for(['Hello'])->dimensions(512)->generate(provider: 'spark', model: 'Qwen/Qwen3-Embedding-8B');
    expect($second->embeddings[0])->toHaveCount(512);

    config()->set('ai.providers.spark.models.embeddings.encoding_format', 'base64');
    Ai::forgetInstance('spark');

    $third = Embeddings::for(['Hello'])->generate(provider: 'spark');
    expect($third->embeddings[0])->toHaveCount(1024)
        ->and(abs($third->embeddings[0][0] - $expected[0]))->toBeLessThan(1e-5);

    $recorded = Http::recorded();
    expect(array_key_exists('dimensions', $recorded[0][0]->data()))->toBeFalse()
        ->and($recorded[1][0]['dimensions'])->toBe(512)
        ->and($recorded[2][0]['encoding_format'])->toBe('base64');
});

it('handles secondary connections without a key entry and parses plain-text proxy errors', function () {
    config()->set('ai.providers.spark-lab', [
        'driver' => 'spark',
        'url' => 'https://spark-lab.test/v1',
        'models' => ['text' => ['default' => 'nvidia/lab-model']],
    ]);

    Http::fake([
        'spark-lab.test/v1/chat/completions' => Http::response('<html><body><h1>401 Unauthorized</h1>Invalid token</body></html>', 401),
    ]);

    agent(instructions: 'Brief.')->prompt('Hi', provider: 'spark-lab');
})->throws(AiException::class, '401 Unauthorized Invalid token');

it('optionally downloads and base64-inlines remote image urls when inline_remote_images is enabled', function () {
    config()->set('ai.providers.spark.attachments', ['inline_remote_images' => true]);
    Ai::forgetInstance('spark');

    Http::fake([
        'internal.example.test/chart.png' => Http::response('png-bytes', 200, ['Content-Type' => 'image/png']),
        'spark.test/v1/chat/completions' => Http::response(sparkCompletion('Chart')),
    ]);

    $response = agent(instructions: 'Describe.')->prompt(
        'Check chart.',
        [Image::fromUrl('https://internal.example.test/chart.png')],
        provider: 'spark',
    );

    expect($response->text)->toBe('Chart');

    Http::assertSentCount(2);

    Http::assertSent(function (Request $request) {
        if ($request->url() !== 'https://spark.test/v1/chat/completions') {
            return false;
        }

        $parts = collect($request['messages'])->firstWhere('role', 'user')['content'];

        return $parts[0]['type'] === 'image_url'
            && $parts[0]['image_url']['url'] === 'data:image/png;base64,'.base64_encode('png-bytes');
    });
});

it('wraps failed or empty image downloads before sending a completion', function (bool $empty) {
    config()->set('ai.providers.spark.attachments.inline_remote_images', true);

    Http::fake(['internal.example.test/chart' => $empty ? Http::response('') : Http::failedConnection()]);

    try {
        agent('Describe.')->prompt('Chart?', [Image::fromUrl('https://internal.example.test/chart')], provider: 'spark');
    } finally {
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/chat/completions'));
    }
})->with([false, true])->throws(UnsupportedAttachmentException::class, 'https://internal.example.test/chart');

it('detects an inline image type from the downloaded bytes without another request', function () {
    config()->set('ai.providers.spark.attachments.inline_remote_images', true);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');

    Http::fake([
        'internal.example.test/chart' => Http::response($png, headers: ['Content-Type' => 'application/octet-stream']),
        'spark.test/v1/chat/completions' => Http::response(sparkCompletion('Chart')),
    ]);

    agent('Describe.')->prompt('Chart?', [Image::fromUrl('https://internal.example.test/chart')], provider: 'spark');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => str_starts_with(
        data_get($request->data(), 'messages.1.content.0.image_url.url', ''),
        'data:image/png;base64,',
    ));
});
