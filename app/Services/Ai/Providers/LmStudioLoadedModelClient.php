<?php

namespace App\Services\Ai\Providers;

use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\Exceptions\AiProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class LmStudioLoadedModelClient extends OpenAiLlmClient
{
    protected function preparePayload(array $payload, LlmRequestOptions $options, bool $hasTools): array
    {
        $baseUrl = rtrim($this->baseUrl, '/');
        $inventoryUrl = substr($baseUrl, 0, -strlen('/v1')).'/api/v1/models';

        if (! app()->runningUnitTests()) {
            $cacheKey = 'ai:lmstudio:loaded-model:'.sha1($inventoryUrl);
            $cachedModel = Cache::get($cacheKey);
            if (is_string($cachedModel) && $cachedModel !== '') {
                $payload['model'] = $cachedModel;

                return $payload;
            }
        }

        $timeout = min(5, $options->timeoutSeconds ?? 5);
        $request = Http::connectTimeout(min(3, $timeout))->timeout($timeout)->acceptJson();
        if (filled($this->apiKey)) {
            $request->withToken($this->apiKey);
        }

        try {
            $response = $request->get($inventoryUrl);
        } catch (ConnectionException $exception) {
            throw AiProviderException::transportFailure($exception);
        }

        if (! $response->successful()) {
            throw AiProviderException::forStatus($response->status());
        }

        $modelIds = collect(LlmResponseValidator::list($response->json('models')))
            ->where('type', 'llm')
            ->flatMap(fn (array $model): array => LlmResponseValidator::list($model['loaded_instances'] ?? null))
            ->pluck('id')
            ->filter(fn (mixed $id): bool => is_string($id) && filled($id))
            ->uniqueStrict();

        $error = match ($modelIds->count()) {
            0 => new AiProviderException('lmstudio_no_loaded_model', false, 'Belum ada model chat yang dimuat di LM Studio.'),
            1 => null,
            default => new AiProviderException('lmstudio_multiple_loaded_models', false, 'Ada beberapa model chat yang dimuat di LM Studio.'),
        };
        if ($error !== null) {
            throw $error;
        }

        $selectedModel = $modelIds->first();
        if (! app()->runningUnitTests()) {
            Cache::put('ai:lmstudio:loaded-model:'.sha1($inventoryUrl), $selectedModel, 15);
        }
        $payload['model'] = $selectedModel;

        return $payload;
    }
}
