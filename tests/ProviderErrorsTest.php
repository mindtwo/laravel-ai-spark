<?php

use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\AiException;
use mindtwo\LaravelAiSpark\Exceptions\SparkServerException;
use mindtwo\LaravelAiSpark\Facades\Spark;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;

use function Laravel\Ai\agent;

it('reports readable json and proxy errors across request paths', function (string $path, mixed $body, int $status, string $message) {
    config()->set('ai.providers.spark.url', 'https://spark.test/v1');
    config()->set('ai.providers.spark.models.text.default', 'test-model');
    Http::preventStrayRequests();
    Http::fake(['spark.test/*' => Http::response($body, $status)]);

    $call = match ($path) {
        'server' => fn () => Spark::version(),
        'prism' => fn () => Prism::text()->using('spark', 'test-model', ['url' => 'https://spark.test/v1'])->withPrompt('Hi')->asText(),
        default => fn () => agent('Brief.')->prompt('Hi', provider: 'spark'),
    };
    $exception = match ($path) {
        'server' => SparkServerException::class,
        'prism' => PrismException::class,
        default => AiException::class,
    };

    expect($call)->toThrow($exception, $message);
})->with(['agent', 'prism', 'server'])->with([
    'pydantic validation' => [['detail' => [
        ['type' => 'value_error', 'loc' => ['body', 'dimensions'], 'msg' => 'Dimensions must be positive', 'input' => -1],
        ['msg' => 'Model is required'],
    ]], 422, 'Dimensions must be positive, Model is required'],
    'nested details' => [['detail' => [['unexpected' => ['nested' => true]]]], 422, '{"unexpected":{"nested":true}}'],
    'html proxy' => ['<html><head><style>.error{color:red}</style><script>alert("noise")</script></head><body>Access &amp; token denied</body></html>', 403, 'Access & token denied'],
]);
