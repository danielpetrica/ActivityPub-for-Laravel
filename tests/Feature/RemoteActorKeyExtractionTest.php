<?php

use DanielPetrica\LaravelActivityPub\Services\RemoteActorResolver;

it('extracts the public key from publicKey.publicKeyPem', function (): void {
    $keys = generateTestKeyPair();

    $actor = app(RemoteActorResolver::class)->upsertFromData(
        actorUri: 'https://keys.example.com/users/classic',
        data: [
            'preferredUsername' => 'classic',
            'inbox' => 'https://keys.example.com/users/classic/inbox',
            'publicKey' => ['publicKeyPem' => $keys['public']],
        ],
    );

    expect($actor->public_key_pem)->toBe($keys['public']);
});

it('extracts the public key from assertionMethod', function (): void {
    $keys = generateTestKeyPair();

    $actor = app(RemoteActorResolver::class)->upsertFromData(
        actorUri: 'https://keys.example.com/users/assertion',
        data: [
            'preferredUsername' => 'assertion',
            'inbox' => 'https://keys.example.com/users/assertion/inbox',
            'assertionMethod' => [
                'type' => 'Multikey',
                'publicKeyPem' => $keys['public'],
            ],
        ],
    );

    expect($actor->public_key_pem)->toBe($keys['public']);
});

it('extracts the public key from a list of assertionMethod entries', function (): void {
    $keys = generateTestKeyPair();

    $actor = app(RemoteActorResolver::class)->upsertFromData(
        actorUri: 'https://keys.example.com/users/assertion-list',
        data: [
            'preferredUsername' => 'assertion-list',
            'inbox' => 'https://keys.example.com/users/assertion-list/inbox',
            'assertionMethod' => [
                ['type' => 'Multikey', 'publicKeyPem' => $keys['public']],
            ],
        ],
    );

    expect($actor->public_key_pem)->toBe($keys['public']);
});

it('decodes a Multikey publicKeyMultibase carrying a PEM key', function (): void {
    $keys = generateTestKeyPair();

    $multibase = 'u'.rtrim(strtr(base64_encode($keys['public']), '+/', '-_'), '=');

    $actor = app(RemoteActorResolver::class)->upsertFromData(
        actorUri: 'https://keys.example.com/users/multikey',
        data: [
            'preferredUsername' => 'multikey',
            'inbox' => 'https://keys.example.com/users/multikey/inbox',
            'assertionMethod' => [
                'type' => 'Multikey',
                'publicKeyMultibase' => $multibase,
            ],
        ],
    );

    expect($actor->public_key_pem)->toBe($keys['public']);
});

it('returns a null key when no key is present', function (): void {
    $actor = app(RemoteActorResolver::class)->upsertFromData(
        actorUri: 'https://keys.example.com/users/nokey',
        data: [
            'preferredUsername' => 'nokey',
            'inbox' => 'https://keys.example.com/users/nokey/inbox',
        ],
    );

    expect($actor->public_key_pem)->toBeNull();
});

it('stores the avatar url from an Image icon object', function (): void {
    $actor = app(RemoteActorResolver::class)->upsertFromData(
        actorUri: 'https://icons.example.com/users/image-object',
        data: [
            'preferredUsername' => 'image-object',
            'icon' => ['type' => 'Image', 'url' => 'https://cdn.example.com/avatar.png'],
        ],
    );

    expect($actor->icon_url)->toBe('https://cdn.example.com/avatar.png');
});

it('stores the avatar url from a bare string icon', function (): void {
    $actor = app(RemoteActorResolver::class)->upsertFromData(
        actorUri: 'https://icons.example.com/users/string-icon',
        data: [
            'preferredUsername' => 'string-icon',
            'icon' => 'https://cdn.example.com/avatar.png',
        ],
    );

    expect($actor->icon_url)->toBe('https://cdn.example.com/avatar.png');
});

it('stores the avatar url from a list shaped icon', function (): void {
    $actor = app(RemoteActorResolver::class)->upsertFromData(
        actorUri: 'https://icons.example.com/users/list-icon',
        data: [
            'preferredUsername' => 'list-icon',
            'icon' => [['type' => 'Image', 'url' => 'https://cdn.example.com/avatar.png']],
        ],
    );

    expect($actor->icon_url)->toBe('https://cdn.example.com/avatar.png');
});

it('does not store unsafe avatar urls', function (): void {
    $actor = app(RemoteActorResolver::class)->upsertFromData(
        actorUri: 'https://icons.example.com/users/evil-icon',
        data: [
            'preferredUsername' => 'evil-icon',
            'icon' => ['type' => 'Image', 'url' => 'javascript:alert(1)'],
        ],
    );

    expect($actor->icon_url)->toBeNull();
});

it('coerces malformed actor fields instead of failing', function (): void {
    $actor = app(RemoteActorResolver::class)->upsertFromData(
        actorUri: 'https://malformed.example.com/users/weird',
        data: [
            'preferredUsername' => ['not', 'a', 'string'],
            'name' => ['not', 'a', 'string'],
            'inbox' => ['not', 'a', 'string'],
            'endpoints' => 'not-an-array',
            'image' => ['type' => 'Image', 'url' => 'https://cdn.example.com/avatar.png'],
        ],
    );

    expect($actor->username)->toBe('unknown')
        ->and($actor->name)->toBeNull()
        ->and($actor->inbox_url)->toBe('https://malformed.example.com/users/weird/inbox')
        ->and($actor->shared_inbox_url)->toBeNull()
        ->and($actor->icon_url)->toBe('https://cdn.example.com/avatar.png');
});
