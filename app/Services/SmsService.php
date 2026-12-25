<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsService
{
    public function sendOtp(string $phone, string $message): array
    {
        $baseUrl = (string) config('services.sms.base_url');
        $apiKey = (string) config('services.sms.api_key');

        if ($baseUrl === '') {
            Log::warning('SMS endpoint is missing, skipping SMS send.');
            return [
                'success' => false,
                'message' => 'SMS endpoint is not configured.',
            ];
        }

        $payload = [
            'phone' => ltrim($phone, '+'),
            'message' => $message,
        ];

        // Logged before the call so the attempt shows up even if it fails.
        // The message carries the login code, a credential, so in production
        // the code is masked; everywhere else the payload is logged as sent.
        $loggedPayload = $payload;
        if (app()->environment('production')) {
            $loggedPayload['message'] = preg_replace('/\d{6}/', '******', $message);
        }
        Log::info('Sending SMS request to provider.', [
            'url' => $baseUrl,
            'api_key_sent' => $apiKey !== '',
            'payload' => $loggedPayload,
        ]);

        try {
            $request = Http::timeout(15)
                ->acceptJson()
                ->asJson();

            if ($apiKey !== '') {
                $request = $request->withHeaders([
                    'X-API-KEY' => $apiKey,
                ]);
            }

            $response = $request->post($baseUrl, $payload);

            $raw = $response->body();
            $decoded = json_decode($raw, true);

            if (!$response->successful()) {
                Log::error('SMS provider request failed.', [
                    'status' => $response->status(),
                    'phone' => $phone,
                    'response' => $raw,
                ]);

                return [
                    'success' => false,
                    'message' => 'SMS provider rejected request.',
                    'status_code' => $response->status(),
                    'provider_response' => $decoded ?? $raw,
                ];
            }

            Log::info('SMS provider accepted request.', [
                'status' => $response->status(),
                'phone' => $phone,
                'response' => $decoded ?? $raw,
            ]);

            return [
                'success' => true,
                'message' => 'SMS sent successfully.',
                'provider_response' => $decoded ?? $raw,
            ];
        } catch (\Throwable $e) {
            Log::error('Failed sending SMS OTP.', [
                'phone' => $phone,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'SMS send failed.',
            ];
        }
    }
}
