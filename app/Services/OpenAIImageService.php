<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class OpenAIImageService
{
    private $client;
    private $apiKey;
    private $baseUrl;

    public function __construct()
    {
        $this->client = new Client();
        $this->apiKey = env('OPENAI_API_KEY');
        $this->baseUrl = 'https://api.openai.com/v1';
    }

    private function isGptImageModel(string $model): bool
    {
        return str_starts_with($model, 'gpt-image');
    }

    private function resolveModel(?string $model): string
    {
        $aliases = [
            'dall-e-2' => 'gpt-image-1',
            'dall-e-3' => 'gpt-image-1',
        ];
        $resolved = $aliases[$model ?? ''] ?? ($model ?: 'gpt-image-1');
        return $resolved;
    }

    private function normalizeSize(string $model, ?string $size): string
    {
        if (!$this->isGptImageModel($model)) {
            return $size ?: '1024x1024';
        }
        $map = [
            '256x256' => '1024x1024',
            '512x512' => '1024x1024',
            '1024x1792' => '1024x1536',
            '1792x1024' => '1536x1024',
        ];
        if ($size && isset($map[$size])) {
            return $map[$size];
        }
        return $size ?: '1024x1024';
    }

    private function normalizeQuality(string $model, ?string $quality): ?string
    {
        if (!$this->isGptImageModel($model)) {
            return $quality;
        }
        $map = [
            'standard' => 'medium',
            'hd' => 'high',
        ];
        if ($quality && isset($map[$quality])) {
            return $map[$quality];
        }
        return $quality ?: 'auto';
    }

    private function filterOptionsByModel($model, $options) {
        $gptImageKeys = [
            'prompt', 'model', 'n', 'size', 'quality', 'background', 'moderation',
            'output_compression', 'output_format', 'image', 'mask',
        ];
        $allowed = [
            'dall-e-2' => ['prompt', 'model', 'n', 'size', 'response_format', 'image', 'mask'],
            'dall-e-3' => ['prompt', 'model', 'n', 'size', 'quality', 'style', 'response_format', 'image', 'mask'],
            'gpt-image-1' => $gptImageKeys,
            'gpt-image-1.5' => $gptImageKeys,
            'gpt-image-1-mini' => $gptImageKeys,
            'gpt-image-2' => $gptImageKeys,
        ];
        $keys = $allowed[$model] ?? ($this->isGptImageModel($model) ? $gptImageKeys : []);
        $filtered = [];
        foreach ($keys as $key) {
            if (isset($options[$key])) {
                $filtered[$key] = $options[$key];
            }
        }
        return $filtered;
    }

    private function apiErrorMessage(RequestException $e): string
    {
        if ($e->hasResponse()) {
            $decoded = json_decode((string) $e->getResponse()->getBody(), true);
            if (!empty($decoded['error']['message'])) {
                return $decoded['error']['message'];
            }
        }
        return $e->getMessage();
    }

    /**
     * Generate an image from a prompt
     * 
     * @param string $prompt The text description of the desired image
     * @param array $options Additional options for image generation
     * @return array The generated image data
     */
    public function generateImage(string $prompt, array $options = [])
    {
        TokenBudget::assertCanSpend();
        $model = $this->resolveModel($options['model'] ?? 'gpt-image-1');
        $options['prompt'] = $prompt;
        $options['model'] = $model;
        $options['size'] = $this->normalizeSize($model, $options['size'] ?? null);
        $options['quality'] = $this->normalizeQuality($model, $options['quality'] ?? null);

        if ($model === 'dall-e-2') {
            $options['response_format'] = $options['response_format'] ?? 'url';
        } elseif ($model === 'dall-e-3') {
            $options['response_format'] = $options['response_format'] ?? 'url';
            $options['style'] = $options['style'] ?? 'vivid';
            $options['n'] = 1;
        } elseif ($this->isGptImageModel($model)) {
            unset($options['style'], $options['response_format']);
        }

        $payload = $this->filterOptionsByModel($model, $options);

        try {
            $response = $this->client->post("{$this->baseUrl}/images/generations", [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload
            ]);

            if ($response->getStatusCode() !== 200) {
                throw new \Exception("OpenAI API returned unexpected HTTP code {$response->getStatusCode()}");
            }

            $decoded = json_decode($response->getBody(), true);
            UsageRecorder::recordImages(
                $model,
                count($decoded['data'] ?? []),
                'OpenAIImageService::generateImage',
                ['usage' => $decoded['usage'] ?? null]
            );

            return $decoded;
        } catch (RequestException $e) {
            $message = $this->apiErrorMessage($e);
            Log::error("Image generation request failed: {$message}");
            throw new \Exception($message);
        }
    }

    /**
     * Edit an existing image
     * 
     * @param string $imagePath Path to the image file to edit
     * @param string $prompt The text description of the desired edit
     * @param array $options Additional options for image editing
     * @return array The edited image data
     */
    public function editImage(string $imagePath, string $prompt, array $options = [])
    {
        TokenBudget::assertCanSpend();
        $model = $this->resolveModel($options['model'] ?? 'gpt-image-1');
        $options['prompt'] = $prompt;
        $options['model'] = $model;
        $options['size'] = $this->normalizeSize($model, $options['size'] ?? null);
        $options['quality'] = $this->normalizeQuality($model, $options['quality'] ?? null);
        $options['image'] = fopen($imagePath, 'r');
        if ($this->isGptImageModel($model)) {
            unset($options['style'], $options['response_format']);
        }

        $payload = $this->filterOptionsByModel($model, $options);

        try {
            $multipart = [];
            foreach ($payload as $key => $value) {
                if ($key === 'image' || $key === 'mask') {
                    $multipart[] = [
                        'name' => $key,
                        'contents' => $value
                    ];
                } else {
                    $multipart[] = [
                        'name' => $key,
                        'contents' => (string)$value
                    ];
                }
            }
            $response = $this->client->post("{$this->baseUrl}/images/edits", [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                ],
                'multipart' => $multipart
            ]);

            if ($response->getStatusCode() !== 200) {
                throw new \Exception("OpenAI API returned unexpected HTTP code {$response->getStatusCode()}");
            }

            $decoded = json_decode($response->getBody(), true);
            UsageRecorder::recordImages(
                $model,
                count($decoded['data'] ?? []),
                'OpenAIImageService::editImage',
                ['usage' => $decoded['usage'] ?? null]
            );

            return $decoded;
        } catch (RequestException $e) {
            $message = $this->apiErrorMessage($e);
            Log::error("Image edit request failed: {$message}");
            throw new \Exception($message);
        }
    }

    /**
     * Create a variation of an existing image
     * 
     * @param string $imagePath Path to the image file to create variation from
     * @param array $options Additional options for image variation
     * @return array The variation image data
     */
    public function createVariation(string $imagePath, array $options = [])
    {
        TokenBudget::assertCanSpend();
        $model = $this->resolveModel($options['model'] ?? 'gpt-image-1');
        $options['model'] = $model;
        $options['size'] = $this->normalizeSize($model, $options['size'] ?? null);
        $options['image'] = fopen($imagePath, 'r');
        if ($this->isGptImageModel($model)) {
            unset($options['style'], $options['response_format']);
        }

        $payload = $this->filterOptionsByModel($model, $options);

        try {
            $multipart = [];
            foreach ($payload as $key => $value) {
                if ($key === 'image' || $key === 'mask') {
                    $multipart[] = [
                        'name' => $key,
                        'contents' => $value
                    ];
                } else {
                    $multipart[] = [
                        'name' => $key,
                        'contents' => (string)$value
                    ];
                }
            }
            $response = $this->client->post("{$this->baseUrl}/images/variations", [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                ],
                'multipart' => $multipart
            ]);

            if ($response->getStatusCode() !== 200) {
                throw new \Exception("OpenAI API returned unexpected HTTP code {$response->getStatusCode()}");
            }

            $decoded = json_decode($response->getBody(), true);
            UsageRecorder::recordImages(
                $model,
                count($decoded['data'] ?? []),
                'OpenAIImageService::createVariation',
                ['usage' => $decoded['usage'] ?? null]
            );

            return $decoded;
        } catch (RequestException $e) {
            $message = $this->apiErrorMessage($e);
            Log::error("Image variation request failed: {$message}");
            throw new \Exception($message);
        }
    }

    /**
     * Save an image from URL to storage
     * 
     * @param string $imageUrl The URL of the image to save
     * @param string $path The storage path to save the image to
     * @return string The path where the image was saved
     */
    public function saveImageFromUrl(string $imageUrl, string $path): string
    {
        try {
            $imageContent = file_get_contents($imageUrl);
            if ($imageContent === false) {
                throw new \Exception("Failed to download image from URL");
            }

            Storage::put($path, $imageContent);

            dump($path);
            dump($imageContent);
            exit;

            return $path;
        } catch (\Exception $e) {
            Log::error("Failed to save image: {$e->getMessage()}");
            throw $e;
        }
    }

    public function saveImageFromBase64(string $b64, string $path): string
    {
        try {
            $imageContent = base64_decode($b64);
            if ($imageContent === false) {
                throw new \Exception("Failed to decode base64 image data");
            }
            Storage::put($path, $imageContent);
            return $path;
        } catch (\Exception $e) {
            Log::error("Failed to save base64 image: {$e->getMessage()}");
            throw $e;
        }
    }
} 