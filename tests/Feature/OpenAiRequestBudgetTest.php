<?php

namespace Tests\Feature;

use App\Exceptions\OpenAiTimeBudgetExceededException;
use App\Services\OpenAiSalesOrchestrator;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenAiRequestBudgetTest extends TestCase
{
    public function test_moderation_preflight_does_not_retry(): void
    {
        $this->assertSingleAttempt('moderation');
    }

    public function test_catalog_context_preflight_does_not_retry(): void
    {
        $this->assertSingleAttempt('responses.catalog_context');
    }

    public function test_verified_tool_continuation_can_fall_back_after_the_primary_time_budget_expires(): void
    {
        config([
            'services.openai.hybrid_enabled' => true,
            'services.openai.fallback_enabled' => true,
            'services.openai.primary_model' => 'gpt-5.6-luna',
            'services.openai.fallback_model' => 'gpt-5.6-sol',
        ]);

        $method = new \ReflectionMethod(OpenAiSalesOrchestrator::class, 'shouldFallbackAfterPrimaryFailure');
        $eligible = $method->invoke(
            app(OpenAiSalesOrchestrator::class),
            new OpenAiTimeBudgetExceededException('The workflow budget expired after verified tool evidence.'),
            'gpt-5.6-luna',
        );

        $this->assertTrue($eligible);
    }

    private function assertSingleAttempt(string $stage): void
    {
        config(['services.openai.key' => 'test-key', 'services.openai.retries' => 2]);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            return Http::response(['error' => ['message' => 'preflight unavailable']], 503);
        });

        try {
            $method = new \ReflectionMethod(OpenAiSalesOrchestrator::class, 'postJson');
            $method->invoke(app(OpenAiSalesOrchestrator::class), '/responses', ['model' => 'test-model'], $stage, microtime(true) + 10, 5);
            $this->fail("{$stage} should reject a failed request.");
        } catch (RequestException) {
            $this->assertSame(1, $calls, "{$stage} must leave time for the answer.");
        }
    }
}
