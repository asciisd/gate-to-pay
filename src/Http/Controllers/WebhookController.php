<?php

namespace ASCIISD\GateToPay\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use ASCIISD\GateToPay\Events\ProfileUpdated;
use ASCIISD\GateToPay\Events\WebhookReceived;
use ASCIISD\GateToPay\Helpers\SignatureService;

class WebhookController extends Controller
{
    /**
     * The signature service.
     *
     * @var SignatureService
     */
    protected $signatureService;

    /**
     * Create a new controller instance.
     *
     * @param SignatureService $signatureService
     * @return void
     */
    public function __construct(SignatureService $signatureService)
    {
        $this->signatureService = $signatureService;
    }

    /**
     * Handle the incoming webhook request from GateToPay.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handleWebhook(Request $request)
    {
        // Log the incoming webhook if debug is enabled
        if (config('gatetopay.debug', false)) {
            Log::channel(config('gatetopay.logging.channel', 'gatetopay'))
                ->info('GateToPay webhook received', [
                    'payload' => $this->sanitizeDataForLogging($request->all()),
                    'headers' => Arr::except($request->headers->all(), [
                        'x-signature',
                        'cookie',
                        'authorization',
                        'php-auth-user',
                        'php-auth-pw',
                        'php-auth-digest',
                    ]),
                ]);
        }

        // A missing signature is rejected just like a wrong one
        if (config('gatetopay.verify_webhook_signature', true)
            && ! $this->verifySignature($request->getContent(), $request->header('X-Signature'))) {
            Log::channel(config('gatetopay.logging.channel', 'gatetopay'))
                ->warning('GateToPay webhook signature verification failed', [
                    'signature_present' => filled($request->header('X-Signature')),
                ]);

            return response()->json([
                'success' => false,
                'message' => 'Invalid signature'
            ], 403);
        }

        // The signature only covers the body, so nothing else may supply event data
        $data = json_decode($request->getContent(), true);

        // Validate required fields
        if (! is_array($data) || ! isset($data['customerId'])) {
            return response()->json([
                'success' => false,
                'message' => 'Missing required field: customerId'
            ], 400);
        }

        // Get the action (created, updated, deleted) with default as 'updated'
        $action = $data['action'] ?? 'updated';
        
        // Add the action to the data if it's not already there
        if (!isset($data['action'])) {
            $data['action'] = $action;
        }

        // Dispatch a general webhook event
        event(new WebhookReceived($data, $action));
        
        // For backward compatibility, also dispatch the ProfileUpdated event
        event(new ProfileUpdated($data));

        // Return a success response
        return response()->json([
            'success' => true,
            'message' => 'Webhook processed successfully',
            'action' => $action
        ]);
    }

    /**
     * Verify the webhook signature.
     *
     * @param string $payload
     * @param string|null $signature
     * @return bool
     */
    protected function verifySignature($payload, $signature)
    {
        return $this->signatureService->verify($payload, $signature);
    }

    /**
     * Sanitize sensitive data for logging.
     *
     * @param array $data
     * @return array
     */
    protected function sanitizeDataForLogging(array $data): array
    {
        // Create a copy of the data to avoid modifying the original
        $sanitized = $data;

        // List of sensitive fields that should be masked
        $sensitiveFields = [
            'password',
            'cardNumber',
            'cvv',
            'pin',
            'otp',
            'signature',
        ];

        // Mask sensitive fields
        foreach ($sensitiveFields as $field) {
            if (isset($sanitized[$field])) {
                $sanitized[$field] = '********';
            }
        }

        return $sanitized;
    }
}
