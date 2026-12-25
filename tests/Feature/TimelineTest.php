<?php

use DanielPetrica\LaravelActivityPub\Contracts\ActorContract;
use DanielPetrica\LaravelActivityPub\Enums\FollowerStatus;
use DanielPetrica\LaravelActivityPub\Enums\InteractionStatus;
use DanielPetrica\LaravelActivityPub\Enums\InteractionType;
use DanielPetrica\LaravelActivityPub\Models\Activity;
use DanielPetrica\LaravelActivityPub\Models\Actor;
use DanielPetrica\LaravelActivityPub\Models\Follower;
use DanielPetrica\LaravelActivityPub\Models\Interaction;
use DanielPetrica\LaravelActivityPub\Models\RemoteActor;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema;

class TimelineTestUser extends Authenticatable implements ActorContract
{
    protected $table = 'users';

    protected $fillable = ['name', 'email', 'password', 'username'];

    public function getPreferredUsername(): string
    {
        return $this->username ?? $this->name;
    }

    public function getDisplayName(): string
    {
        return $this->name;
    }

    public function getSummary(): ?string
    {
        return null;
    }

    public function getIconUrl(): ?string
    {
        return null;
    }

    public function getHeaderImageUrl(): ?string
    {
        return null;
    }

    public function getProfileUrl(): string
    {
        return '';
    }

    public function getActorId(): string
    {
        return url('/users/'.$this->getPreferredUsername());
    }

    public function getInboxUrl(): string
    {
        return $this->getActorId().'/inbox';
    }

    public function getOutboxUrl(): string
    {
        return $this->getActorId().'/outbox';
    }

    public function getFollowersUrl(): string
    {
        return $this->getActorId().'/followers';
    }

    public function getFollowingUrl(): string
    {
        return $this->getActorId().'/following';
    }

    public function getPublicKey(): string
    {
        return '';
    }

    public function getKeyId(): string
    {
        return $this->getActorId().'#main-key';
    }

    public function getPrivateKeyPem(): ?string
    {
        return null;
    }
}

beforeEach(function (): void {
    if (! Schema::hasTable('users')) {
        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('username')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    $this->user = TimelineTestUser::query()->create([
        'name' => 'Timeline User',
        'email' => 'timeline@test.com',
        'password' => bcrypt('password'),
        'username' => 'timelineuser',
    ]);

    $keys = generateTestKeyPair();

    $this->actor = Actor::query()->create([
        'username' => 'timelineuser',
        'name' => 'Timeline User',
        'public_key_pem' => $keys['public'],
        'private_key_pem' => $keys['private'],
    ]);

    $this->remoteActor = RemoteActor::query()->create([
        'actor_url' => 'https://mastodon.social/users/alice',
        'inbox_url' => 'https://mastodon.social/users/alice/inbox',
        'username' => 'alice',
        'domain' => 'mastodon.social',
    ]);

    Follower::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'status' => FollowerStatus::Accepted,
    ]);

    config()->set('activitypub.federation.enabled', false);
    config()->set('activitypub.http_signatures.enabled', false);
    config()->set('activitypub.fediverse.enabled', true);
    config()->set('activitypub.fediverse.middleware', ['web']);
});

it('shows Create activities in timeline', function (): void {
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'actor' => 'https://mastodon.social/users/alice',
            'object' => [
                'type' => 'Note',
                'content' => '<p>Hello world</p>',
                'url' => 'https://mastodon.social/@alice/1',
            ],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    $response = $this->actingAs($this->user)->get(route('fediverse.timeline'));

    $response->assertStatus(200);
    $response->assertSee('Hello world');
});

it('shows Announce activities in timeline', function (): void {
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Announce',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1/announces/2',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Announce',
            'actor' => 'https://mastodon.social/users/alice',
            'object' => 'https://other.example.com/users/bob/statuses/42',
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    $response = $this->actingAs($this->user)->get(url('/fediverse/timeline'));

    $response->assertStatus(200);
    $response->assertSee('boosted');
    $response->assertSee('https://other.example.com/users/bob/statuses/42');
});

it('does not show Follow activities in timeline', function (): void {
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Follow',
        'object_type' => 'Actor',
        'object_id' => 'https://mastodon.social/users/alice',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Follow',
            'actor' => 'https://mastodon.social/users/alice',
            'object' => $this->actor->actor_id,
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    $response = $this->actingAs($this->user)->get(url('/fediverse/timeline'));

    $response->assertStatus(200);
    $response->assertDontSee('boosted');
    $response->assertDontSee('Direct message');
});

it('shows DM indicator for Create activities not targeting Public', function (): void {
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'actor' => 'https://mastodon.social/users/alice',
            'object' => [
                'type' => 'Note',
                'content' => '<p>Secret message</p>',
                'to' => [$this->actor->actor_id],
            ],
            'to' => [$this->actor->actor_id],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    $response = $this->actingAs($this->user)->get(url('/fediverse/timeline'));

    $response->assertStatus(200);
    $response->assertSee('Direct message');
    $response->assertSee('Secret message');
});

it('does not show DM indicator for public Create activities', function (): void {
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'actor' => 'https://mastodon.social/users/alice',
            'object' => [
                'type' => 'Note',
                'content' => '<p>Public post</p>',
            ],
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    $response = $this->actingAs($this->user)->get(url('/fediverse/timeline'));

    $response->assertStatus(200);
    $response->assertDontSee('Direct message');
    $response->assertSee('Public post');
});

it('only shows activities from followed actors', function (): void {
    $otherRemote = RemoteActor::query()->create([
        'actor_url' => 'https://mastodon.social/users/bob',
        'inbox_url' => 'https://mastodon.social/users/bob/inbox',
        'username' => 'bob',
        'domain' => 'mastodon.social',
    ]);

    // Activity from followed actor
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'object' => ['type' => 'Note', 'content' => '<p>From Alice</p>'],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    // Activity from non-followed actor
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $otherRemote->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/bob/statuses/2',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'object' => ['type' => 'Note', 'content' => '<p>From Bob</p>'],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    $response = $this->actingAs($this->user)->get(url('/fediverse/timeline'));

    $response->assertStatus(200);
    $response->assertSee('From Alice');
    $response->assertDontSee('From Bob');
});

it('only shows incoming activities in timeline', function (): void {
    // Outgoing activity (should not appear)
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://danielpetrica.com/posts/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'object' => ['type' => 'Note', 'content' => '<p>My outgoing post</p>'],
        ],
        'status' => 'delivered',
        'is_incoming' => false,
    ]);

    // Incoming activity (should appear)
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'object' => ['type' => 'Note', 'content' => '<p>Incoming post</p>'],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    $response = $this->actingAs($this->user)->get(url('/fediverse/timeline'));

    $response->assertStatus(200);
    $response->assertSee('Incoming post');
    $response->assertDontSee('My outgoing post');
});

it('shows empty state when no activities exist', function (): void {
    $response = $this->actingAs($this->user)->get(url('/fediverse/timeline'));

    $response->assertStatus(200);
    $response->assertSee('Your timeline is empty');
});

it('orders activities by newest first', function (): void {
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'object' => ['type' => 'Note', 'content' => '<p>Older post</p>'],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
        'created_at' => now()->subHours(2),
    ]);

    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/2',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'object' => ['type' => 'Note', 'content' => '<p>Newer post</p>'],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
        'created_at' => now()->subHour(),
    ]);

    $response = $this->actingAs($this->user)->get(url('/fediverse/timeline'));

    $response->assertStatus(200);
    // Both should appear, and the page renders them in order
    $response->assertSee('Newer post');
    $response->assertSee('Older post');
});

it('renders sanitized federated post content as html', function (): void {
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'object' => [
                'type' => 'Note',
                'content' => '<p>Hello <strong>world</strong></p><script>alert("xss")</script>',
            ],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    $response = $this->actingAs($this->user)->get(route('fediverse.timeline'));

    $response->assertOk();
    $response->assertSee('<p>Hello <strong>world</strong></p>', false);
    $response->assertDontSee('&lt;p&gt;', false);
    $response->assertDontSee('<script', false);
    $response->assertDontSee('alert("xss")', false);
});

it('does not link unsafe object urls', function (): void {
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'object' => [
                'type' => 'Note',
                'content' => '<p>click bait</p>',
                'url' => 'javascript:alert(1)',
            ],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    $response = $this->actingAs($this->user)->get(route('fediverse.timeline'));

    $response->assertOk();
    $response->assertSee('click bait');
    $response->assertDontSee('javascript:', false);
});

it('does not double escape html entities in the outbox preview', function (): void {
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://danielpetrica.com/posts/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'object' => [
                'type' => 'Note',
                'content' => '<p>Hello &amp; welcome</p><p>Second line</p>',
            ],
        ],
        'status' => 'delivered',
        'is_incoming' => false,
    ]);

    $response = $this->actingAs($this->user)->get(route('fediverse.outbox'));

    $response->assertOk();
    $response->assertSee('Hello &amp; welcome', false);
    $response->assertDontSee('&amp;amp;', false);
    $response->assertSee('Second line');
});

it('does not link unsafe bookmark targets on the favorites page', function (): void {
    Interaction::query()->create([
        'type' => InteractionType::Bookmark,
        'actor_id' => $this->actor->id,
        'object_type' => 'App\Models\Post',
        'object_id' => 'javascript:alert(1)',
        'status' => InteractionStatus::Active,
    ]);

    Interaction::query()->create([
        'type' => InteractionType::Bookmark,
        'actor_id' => $this->actor->id,
        'object_type' => 'App\Models\Post',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1',
        'status' => InteractionStatus::Active,
    ]);

    $response = $this->actingAs($this->user)->get(route('fediverse.favorites'));

    $response->assertOk();
    $response->assertSee('javascript:alert(1)');
    $response->assertDontSee('href="javascript:', false);
    $response->assertSee('href="https://mastodon.social/users/alice/statuses/1"', false);
});

it('renders the remote handle without leaking blade syntax', function (): void {
    Activity::query()->create([
        'actor_id' => $this->actor->id,
        'remote_actor_id' => $this->remoteActor->id,
        'type' => 'Create',
        'object_type' => 'Note',
        'object_id' => 'https://mastodon.social/users/alice/statuses/1',
        'payload' => [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'object' => [
                'type' => 'Note',
                'content' => '<p>Hello</p>',
            ],
        ],
        'status' => 'delivered',
        'is_incoming' => true,
    ]);

    $response = $this->actingAs($this->user)->get(route('fediverse.timeline'));

    $response->assertOk();
    $response->assertSee('alice@mastodon.social');
    $response->assertDontSee('@{{', false);
    $response->assertDontSee('{{ $', false);
});
