<?php

namespace Tests\Feature;

use ASCIISD\GateToPay\Events\ProfileUpdated;
use ASCIISD\GateToPay\Events\WebhookReceived;
use ASCIISD\GateToPay\Exceptions\GateToPayException;
use ASCIISD\GateToPay\Helpers\SignatureService;
use ASCIISD\GateToPay\Http\ApiClient;
use ASCIISD\GateToPay\Services\GateToPayService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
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

function useWebhookKey(?string $key): void
{
    config()->set('gatetopay.trade_api.api_key', $key);
    app()->forgetInstance(SignatureService::class);
}

function postWebhook(?string $signature, string $body = WEBHOOK_BODY, string $query = '', string $contentType = 'application/json')
{
    $server = ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json'];

    if ($signature !== null) {
        $server['HTTP_X_SIGNATURE'] = $signature;
    }

    return test()->call('POST', '/gatetopay/webhook'.$query, [], [], [], $server, $body);
}

function captureGateToPayLog(): Collection
{
    $logged = new Collection;

    Log::shouldReceive('channel')->andReturnSelf();
    Log::shouldReceive('info', 'warning', 'error')->andReturnUsing(
        fn ($message, array $context = []) => $logged->push($message.' '.json_encode($context))
    );

    return $logged;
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

it('rejects every webhook when no api key is configured', function () {
    useWebhookKey(null);

    postWebhook(signWebhook(WEBHOOK_BODY, ''))->assertForbidden();

    Event::assertNotDispatched(WebhookReceived::class);
});

it('takes the event data only from the signed body', function (string $contentType) {
    $body = '{"customerId":"2304251234"}';

    postWebhook(signWebhook($body), $body, '?customerId=999&action=deleted&extra=1', $contentType)->assertSuccessful();

    Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event) => $event->action === 'updated'
        && $event->data === ['customerId' => '2304251234', 'action' => 'updated']);
})->with(['application/json', 'text/plain']);

it('rejects a signed body that is not a json object', function (string $body) {
    // API requests sign plain strings with the same key
    postWebhook(signWebhook($body), $body, '?customerId=999', 'text/plain')->assertStatus(400);

    Event::assertNotDispatched(WebhookReceived::class);
})->with(['2304251234', 'not json', '']);

it('does not write signatures or the raw body to the log', function () {
    config()->set('gatetopay.logging.enabled', true);
    config()->set('gatetopay.debug', true);
    $logged = captureGateToPayLog();
    $body = '{"customerId":"2304251234","cardNumber":"4111111111111111"}';

    postWebhook('received-signature', $body)->assertForbidden();

    expect($logged->implode("\n"))
        ->toContain('signature verification failed')
        ->not->toContain(signWebhook($body))
        ->not->toContain('received-signature')
        ->not->toContain('4111111111111111');
});

it('does not write signatures of api requests to the log', function () {
    config()->set('gatetopay.logging.enabled', true);
    $logged = captureGateToPayLog();
    $client = new ApiClient('https://example.test', 'key');

    Http::fake(['*' => Http::response(['ok' => true])]);
    $client->request('GET', '/cards', ['customerId' => '1', 'signature' => 'SECRET-SIGNATURE']);
    $client->request('POST', '/cards', [], ['customerId' => '1', 'signature' => 'SECRET-SIGNATURE']);

    expect($logged->implode("\n"))->toContain('Request')->not->toContain('SECRET-SIGNATURE');
});

it('does not write the signature to the log when an api request cannot connect', function () {
    config()->set('gatetopay.logging.enabled', true);
    $logged = captureGateToPayLog();

    Http::fake(fn () => throw new ConnectionException('Timed out for https://example.test/cards?signature=ABC123&customerId=1'));

    expect(fn () => (new ApiClient('https://example.test', 'key'))->request('GET', '/cards'))
        ->toThrow(GateToPayException::class);
    expect($logged->implode("\n"))->toContain('Timed out')->not->toContain('ABC123');
});

it('does not expose the signature through the exception of a failed api request', function () {
    Http::fake(fn () => throw new ConnectionException('Timed out for https://example.test/cards?signature=ABC123&customerId=1'));

    try {
        (new ApiClient('https://example.test', 'key'))->request('GET', '/cards');
        $this->fail('Expected GateToPayException was not thrown');
    } catch (GateToPayException $e) {
        expect((string) $e)->toContain('Timed out')->not->toContain('ABC123');
    }
});

it('does not write credentials of a webhook request to the log', function () {
    config()->set('gatetopay.debug', true);
    $logged = captureGateToPayLog();

    $this->call('POST', '/gatetopay/webhook?signature=SECRET-QUERY', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'PHP_AUTH_USER' => 'SECRET-USER',
        'PHP_AUTH_PW' => 'SECRET-PASSWORD',
    ], WEBHOOK_BODY);

    expect($logged->implode("\n"))->toContain('webhook received')->not->toContain('SECRET');
});

it('explains that the api key is missing when an api request is made', function () {
    useWebhookKey(null);

    expect(fn () => app(GateToPayService::class)->getCustomerCards('1'))
        ->toThrow(GateToPayException::class, 'API key is not configured');
});
