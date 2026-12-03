<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

use function Laravel\Ai\agent;

it('preserves sdk agent timeout defaults and explicit overrides', function (bool $stream, string $kind, ?int $timeout, int $expected) {
    config()->set('ai.providers.spark.url', 'https://spark.test/v1');
    config()->set('ai.providers.spark.models.text.default', 'test-model');
    config()->set('ai.providers.spark.timeout', 180);

    Http::preventStrayRequests();
    Http::fake(function (Request $request, array $options) use ($stream, $expected) {
        expect($options['timeout'])->toBe($expected);

        $completion = [
            'id' => 'timeout-test',
            'model' => 'test-model',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Done'], 'finish_reason' => 'stop']],
        ];

        if (! $stream) {
            return Http::response($completion);
        }

        $completion['choices'][0]['delta'] = ['content' => 'Done'];

        return Http::response('data: '.json_encode($completion)."\n\ndata: [DONE]\n\n");
    });

    $agent = match ($kind) {
        'attribute' => new #[Timeout(60)] class implements Agent
        {
            use Promptable;

            public function instructions(): string
            {
                return 'Brief.';
            }
        },
        'method' => new class implements Agent
        {
            use Promptable;

            public function instructions(): string
            {
                return 'Brief.';
            }

            public function timeout(): int
            {
                return 75;
            }
        },
        default => agent('Brief.'),
    };

    if ($stream) {
        iterator_to_array($agent->stream('Hi', provider: 'spark', timeout: $timeout));
    } else {
        $agent->prompt('Hi', provider: 'spark', timeout: $timeout);
    }

    Http::assertSentCount(1);
})->with([false, true])->with([
    'sdk default' => ['default', null, 60],
    'attribute with sdk default value' => ['attribute', null, 60],
    'method' => ['method', null, 75],
    'explicit argument' => ['attribute', 7, 7],
    'explicit default value' => ['method', 60, 60],
]);
