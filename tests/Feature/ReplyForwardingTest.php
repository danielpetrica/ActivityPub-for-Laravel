<?php

use DanielPetrica\LaravelActivityPub\Actions\InboxProcessor;
use DanielPetrica\LaravelActivityPub\Enums\FollowerStatus;
use DanielPetrica\LaravelActivityPub\Jobs\DeliverForwardedActivity;
use DanielPetrica\LaravelActivityPub\Models\Actor;
use DanielPetrica\LaravelActivityPub\Models\Follower;
use DanielPetrica\LaravelActivityPub\Models\RemoteActor;
use Illuminate\Support\Facades\Bus;

beforeEach(function (): void {
    config()->set('activitypub.federation.enabled', true);
    config()->set('activitypub.federation.forward_replies', true);
    config()->set('activitypub.http_signatures.enabled', false);
    config()->set('activitypub.security.allowed_hosts', ['remote.example.com', 'remote2.example.com']);

    fakeFederationHttp();

    $keys = generateTestKeyPair();

    $this->actor = Actor::query()->create([
        'username' => 'localauthor',
        'name' => 'Local Author',
        'public_key_pem' => $keys['public'],
        'private_key_pem' => $keys['private'],
    ]);

    $this->replier = RemoteActor::query()->create([
        'actor_url' => 'https://remote.example.com/users/replier',
        'inbox_url' => 'https://remote.example.com/users/replier/inbox',
        'shared_inbox_url' => 'https://remote.example.com/inbox',
        'username' => 'replier',
        'domain' => 'remote.example.com',
    ]);

    $this->follower = RemoteActor::query()->create([
        'actor_url' => 'https://remote2.example.com/users/follower',
        'inbox_url' => 'https://remote2.example.com/users/follower/inbox',
        'shared_inbox_url' => 'https://remote2.example.com/inbox',
        'username' => 'follower',
        'domain' => 'remote2.example.com',
    ]);

    foreach ([$this->replier, $this->follower] as $remoteActor) {
        Follower::query()->create([
            'actor_id' => $this->actor->id,
            'remote_actor_id' => $remoteActor->id,
            'status' => FollowerStatus::Accepted,
        ]);
    }
});

it('forwards a reply to a local post to local followers except the replier', function (): void {
    Bus::fake();

    $replyUrl = 'https://remote.example.com/users/replier/statuses/99';

    app(InboxProcessor::class)->process([
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $replyUrl.'/activity',
        'type' => 'Create',
        'actor' => $this->replier->actor_url,
        'object' => [
            'id' => $replyUrl,
            'type' => 'Note',
            'attributedTo' => $this->replier->actor_url,
            'inReplyTo' => $this->actor->getActorId().'/posts/local-post',
            'content' => '<p>Nice post</p>',
            'published' => now()->toIso8601String(),
        ],
    ]);

    Bus::assertDispatchedTimes(DeliverForwardedActivity::class, 1);

    Bus::assertDispatched(DeliverForwardedActivity::class, function (DeliverForwardedActivity $job) use ($replyUrl): bool {
        return $job->inboxUrl === 'https://remote2.example.com/inbox'
            && $job->actorId === $this->actor->id
            && $job->activity['object']['id'] === $replyUrl;
    });

    Bus::assertNotDispatched(DeliverForwardedActivity::class, function (DeliverForwardedActivity $job): bool {
        return str_starts_with($job->inboxUrl, 'https://remote.example.com');
    });
});

it('does not forward a remote post that is not a reply to local content', function (): void {
    Bus::fake();

    app(InboxProcessor::class)->process([
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => 'https://remote.example.com/users/replier/statuses/100/activity',
        'type' => 'Create',
        'actor' => $this->replier->actor_url,
        'object' => [
            'id' => 'https://remote.example.com/users/replier/statuses/100',
            'type' => 'Note',
            'attributedTo' => $this->replier->actor_url,
            'inReplyTo' => 'https://remote2.example.com/users/someone/statuses/1',
            'content' => '<p>Remote thread</p>',
            'published' => now()->toIso8601String(),
        ],
        'to' => [$this->actor->getActorId()],
    ]);

    Bus::assertNotDispatched(DeliverForwardedActivity::class);
});

it('can disable reply forwarding through configuration', function (): void {
    config()->set('activitypub.federation.forward_replies', false);
    Bus::fake();

    app(InboxProcessor::class)->process([
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => 'https://remote.example.com/users/replier/statuses/101/activity',
        'type' => 'Create',
        'actor' => $this->replier->actor_url,
        'object' => [
            'id' => 'https://remote.example.com/users/replier/statuses/101',
            'type' => 'Note',
            'attributedTo' => $this->replier->actor_url,
            'inReplyTo' => $this->actor->getActorId().'/posts/local-post',
            'content' => '<p>Reply</p>',
            'published' => now()->toIso8601String(),
        ],
    ]);

    Bus::assertNotDispatched(DeliverForwardedActivity::class);
});
