<?php

use DanielPetrica\LaravelActivityPub\Models\Activity;
use DanielPetrica\LaravelActivityPub\Models\Actor;

function createOutboxRepairFixture(): array
{
    $keys = generateTestKeyPair();

    $actor = Actor::query()->create([
        'username' => 'repairer',
        'name' => 'Repairer',
        'public_key_pem' => $keys['public'],
        'private_key_pem' => $keys['private'],
    ]);

    $objectId = $actor->getActorId().'/posts/legacy-post';

    Activity::query()->forceCreate([
        'actor_id' => $actor->id,
        'type' => 'Update',
        'object_type' => 'Article',
        'object_id' => $objectId,
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $actor->getActorId().'#Update/legacy',
            'type' => 'Update',
            'actor' => $actor->getActorId(),
            'object' => [
                '@context' => 'https://www.w3.org/ns/activitystreams',
                'id' => $objectId,
                'type' => 'Article',
                'attributedTo' => $actor->getActorId(),
                'name' => 'Legacy post',
                'content' => '<p>Hello</p>',
                'url' => 'https://example.com/posts/legacy-post',
                'to' => ['https://www.w3.org/ns/activitystreams#Public'],
                'cc' => [$actor->getFollowersUrl()],
            ],
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc' => [$actor->getFollowersUrl()],
        ],
        'status' => 'delivered',
        'delivered_at' => now(),
        'is_incoming' => false,
    ]);

    return [$actor, $objectId];
}

it('repairs an object that only has Update activities', function (): void {
    [$actor, $objectId] = createOutboxRepairFixture();

    $this->artisan('activitypub:repair-outbox')->assertSuccessful();

    $create = Activity::query()
        ->where('actor_id', '=', $actor->id)
        ->where('type', '=', 'Create')
        ->where('object_id', '=', $objectId)
        ->first();

    expect($create)->not->toBeNull()
        ->and($create->payload['type'])->toBe('Create')
        ->and($create->payload['object']['id'])->toBe($objectId)
        ->and($create->payload['object']['name'])->toBe('Legacy post');

    // A second run must not deliver a duplicate Create.
    $this->artisan('activitypub:repair-outbox')->assertSuccessful();

    expect(Activity::query()
        ->where('actor_id', '=', $actor->id)
        ->where('type', '=', 'Create')
        ->where('object_id', '=', $objectId)
        ->count())->toBe(1);
});

it('does not record a Create on a dry run', function (): void {
    [, $objectId] = createOutboxRepairFixture();

    $this->artisan('activitypub:repair-outbox', ['--dry-run' => true])->assertSuccessful();

    expect(Activity::query()
        ->where('type', '=', 'Create')
        ->where('object_id', '=', $objectId)
        ->exists())->toBeFalse();
});

it('skips objects that already have a Create or have been deleted', function (): void {
    [$actor, $objectId] = createOutboxRepairFixture();

    Activity::query()->forceCreate([
        'actor_id' => $actor->id,
        'type' => 'Create',
        'object_type' => 'Article',
        'object_id' => $objectId,
        'payload' => ['type' => 'Create', 'object' => ['id' => $objectId, 'type' => 'Article']],
        'status' => 'delivered',
        'delivered_at' => now(),
        'is_incoming' => false,
    ]);

    $this->artisan('activitypub:repair-outbox')->assertSuccessful();

    expect(Activity::query()->where('type', '=', 'Create')->count())->toBe(1);
});
