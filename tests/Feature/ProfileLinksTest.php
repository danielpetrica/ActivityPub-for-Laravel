<?php

use DanielPetrica\LaravelActivityPub\Models\Activity;
use DanielPetrica\LaravelActivityPub\Models\Actor;
use DanielPetrica\LaravelActivityPub\Services\ActivityPubService;

function createProfileLinksActor(string $username = 'linksactor'): Actor
{
    $keys = generateTestKeyPair();

    return Actor::query()->create([
        'username' => $username,
        'name' => 'Links Actor',
        'public_key_pem' => $keys['public'],
        'private_key_pem' => $keys['private'],
    ]);
}

it('exposes configured profile links as PropertyValue attachments', function (): void {
    config()->set('activitypub.profile.links', [
        ['name' => 'Website', 'url' => 'https://danielpetrica.com'],
        ['name' => 'GitHub', 'url' => 'https://github.com/danielpetrica'],
        ['name' => 'Unsafe', 'url' => 'javascript:alert(1)'],
        ['name' => 'Example', 'url' => 'https://example.com/path/', 'display' => 'Example'],
    ]);

    createProfileLinksActor();

    $response = $this->getJson(
        uri: route(name: 'activitypub.actor', parameters: ['actor' => 'linksactor']),
        headers: ['Accept' => 'application/activity+json'],
    );

    $response->assertOk();

    $attachments = $response->json('attachment');

    expect($attachments)->toHaveCount(3)
        ->and($attachments[0]['type'])->toBe('PropertyValue')
        ->and($attachments[0]['name'])->toBe('Website')
        ->and($attachments[0]['value'])->toContain('href="https://danielpetrica.com"')
        ->and($attachments[0]['value'])->toContain('>danielpetrica.com</a>')
        ->and($attachments[2]['name'])->toBe('Example')
        ->and($attachments[2]['value'])->toContain('>Example</a>');
});

it('omits attachment when no profile links are configured', function (): void {
    config()->set('activitypub.profile.links', []);

    createProfileLinksActor(username: 'nolinksactor');

    $response = $this->getJson(
        uri: route(name: 'activitypub.actor', parameters: ['actor' => 'nolinksactor']),
        headers: ['Accept' => 'application/activity+json'],
    );

    $response->assertOk();

    expect($response->json('attachment'))->toBeNull();
});

it('includes profile links in an Update(Person) activity', function (): void {
    config()->set('activitypub.federation.enabled', false);
    config()->set('activitypub.profile.links', [
        ['name' => 'Website', 'url' => 'https://danielpetrica.com'],
    ]);

    $actor = createProfileLinksActor(username: 'updateprofileactor');

    app(ActivityPubService::class)->updateActorProfile(actor: $actor);

    $update = Activity::query()
        ->where('type', '=', 'Update')
        ->where('is_incoming', '=', false)
        ->latest('id')
        ->first();

    expect($update)->not->toBeNull()
        ->and($update->payload['object']['attachment'][0]['name'])->toBe('Website')
        ->and($update->payload['object']['attachment'][0]['value'])->toContain('https://danielpetrica.com');
});

it('can cache-bust the actor featured collection URL', function (): void {
    config()->set('activitypub.profile.featured_cache_bust', true);

    $actor = createProfileLinksActor(username: 'cachebustactor');

    $response = $this->getJson(
        uri: route(name: 'activitypub.actor', parameters: ['actor' => 'cachebustactor']),
        headers: ['Accept' => 'application/activity+json'],
    );

    $response->assertOk();

    expect($response->json('featured'))->toMatch('/^'.preg_quote($actor->actor_id, '/').'\/featured\?v=\d+$/');
});
