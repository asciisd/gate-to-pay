<?php

namespace Tests\Feature;

use ASCIISD\GateToPay\Events\ProfileUpdated;
use ASCIISD\GateToPay\Events\WebhookReceived;
use ASCIISD\GateToPay\Helpers\SignatureService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

const WEBHOOK_KEY = '01234567-89ab-cdef-fedc-ba9876543210';
const WEBHOOK_BODY = '{"customerId":"2304251234","action":"created","status":"success"}';

/**
 * Sign independently of the package, following the algorithm in its docs.
 */
function signWebhook(string $body, string $key = WEBHOOK_KEY): string
{
    $key = (string) hex2bin(str_replace('-', '', $key));

    return strtoupper(bin2hex(openssl_encrypt(
        md5($body, true),
        'DES-EDE3',
        $key.substr($key, 0, 8),
        OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING
    )));
}

function useWebhookKey(string $key): void
{
    config()->set('gatetopay.trade_api.api_key', $key);
    app()->forgetInstance(SignatureService::class);
}

function postWebhook(?string $signature, string $body = WEBHOOK_BODY)
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    if ($signature !== null) {
        $server['HTTP_X_SIGNATURE'] = $signature;
    }

    return test()->call('POST', '/gatetopay/webhook', [], [], [], $server, $body);
}

beforeEach(function () {
    Event::fake([WebhookReceived::class, ProfileUpdated::class]);
    config()->set('gatetopay.verify_webhook_signature', true);
    useWebhookKey(WEBHOOK_KEY);
});

it('rejects a webhook without a valid signature', function (?string $signature) {
    postWebhook($signature)->assertForbidden()->assertJson(['success' => false]);

    Event::assertNotDispatched(WebhookReceived::class);
    Event::assertNotDispatched(ProfileUpdated::class);
})->with([
    'no header' => [null],
    'empty header' => [''],
    'zero' => ['0'],
    'wrong signature' => [str_repeat('A', 32)],
]);

it('rejects a signature made for a different body', function () {
    postWebhook(signWebhook('{"customerId":"1"}'))->assertForbidden();

    Event::assertNotDispatched(WebhookReceived::class);
});

it('accepts a correctly signed webhook', function () {
    postWebhook(signWebhook(WEBHOOK_BODY))->assertSuccessful()->assertJson(['action' => 'created']);

    Event::assertDispatched(WebhookReceived::class);
    Event::assertDispatched(ProfileUpdated::class);
});

it('rejects every webhook when the api key cannot sign', function (string $key, string $forgeryKey) {
    useWebhookKey($key);

    postWebhook(signWebhook(WEBHOOK_BODY, $forgeryKey))->assertForbidden();

    Event::assertNotDispatched(WebhookReceived::class);
})->with([
    'empty key' => ['', ''],
    'key that is not hex' => ['your-trade-api-key-here', ''],
    'key that is too short' => ['0123', '0123'],
]);

it('accepts an unsigned webhook when verification is turned off', function () {
    config()->set('gatetopay.verify_webhook_signature', false);

    postWebhook(null)->assertSuccessful();

    Event::assertDispatched(WebhookReceived::class);
});

it('does not write the expected signature to the log', function () {
    config()->set('gatetopay.logging.enabled', true);
    $messages = [];
    Log::shouldReceive('channel')->andReturnSelf();
    Log::shouldReceive('info', 'warning')->andReturnUsing(function ($message) use (&$messages) {
        $messages[] = $message;
    });

    postWebhook('wrong')->assertForbidden();

    expect(implode("\n", $messages))
        ->toContain('signature verification failed')
        ->not->toContain(signWebhook(WEBHOOK_BODY));
});
