<?php

use DanielPetrica\LaravelActivityPub\Contracts\ActorContract;
use DanielPetrica\LaravelActivityPub\Contracts\FederatableContentContract;
use DanielPetrica\LaravelActivityPub\Models\Activity;
use DanielPetrica\LaravelActivityPub\Models\Actor;
use DanielPetrica\LaravelActivityPub\Services\ActivityPubService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class ContentUpdateTestPost extends Model implements FederatableContentContract
{
    protected $table = 'content_update_test_posts';

    protected $fillable = ['title', 'body', 'published_at'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    public function shouldFederate(): bool
    {
        return true;
    }

    public function isActivityPubPinned(): bool
    {
        return false;
    }

    public function activityPubActor(): ActorContract
    {
        return Actor::first();
    }

    public function getActivityPubId(): string
    {
        return url('/posts/'.$this->id);
    }

    public function getActivityPubType(): string
    {
        return 'Article';
    }

    public function getActivityPubName(): ?string
    {
        return $this->title;
    }

    public function getActivityPubContent(): string
    {
        return (string) $this->body;
    }

    public function getActivityPubSummary(): ?string
    {
        return null;
    }

    public function getActivityPubUrl(): string
    {
        return $this->getActivityPubId();
    }

    public function getActivityPubPublishedAt(): string
    {
        return ($this->published_at ?? $this->created_at)->toIso8601String();
    }

    public function getActivityPubAttributedTo(): string
    {
        return $this->activityPubActor()->getActorId();
    }

    public function getActivityPubTo(): string
    {
        return 'https://www.w3.org/ns/activitystreams#Public';
    }

    public function getActivityPubCc(): string
    {
        return '';
    }

    public function getActivityPubAttachments(): array
    {
        return [];
    }

    public function getActivityPubTags(): array
    {
        return [];
    }
}

beforeEach(function (): void {
    Schema::create('content_update_test_posts', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->text('body')->nullable();
        $table->timestamp('published_at')->nullable();
        $table->timestamps();
    });

    $keys = generateTestKeyPair();

    Actor::query()->create([
        'username' => 'updateactor',
        'name' => 'Update Actor',
        'public_key_pem' => $keys['public'],
        'private_key_pem' => $keys['private'],
    ]);

    config()->set('activitypub.federation.enabled', false);
    config()->set('activitypub.http_signatures.enabled', false);
});

afterEach(function (): void {
    Schema::dropIfExists('content_update_test_posts');
});

it('sends the content updated timestamp on Update activities', function (): void {
    $post = ContentUpdateTestPost::query()->create([
        'title' => 'Original title',
        'body' => 'Original body',
        'published_at' => Carbon::parse('2026-12-26 12:00:00 UTC'),
    ]);

    app(ActivityPubService::class)->sendCreate(content: $post);

    $updatedAt = Carbon::parse('2026-12-31 12:00:00 UTC');

    $post->title = 'Edited title';
    $post->updated_at = $updatedAt;
    $post->save();

    app(ActivityPubService::class)->sendUpdate(content: $post);

    $update = Activity::query()
        ->where('type', '=', 'Update')
        ->where('is_incoming', '=', false)
        ->latest('id')
        ->first();

    expect($update)->not->toBeNull()
        ->and($update->payload['object']['title'] ?? null)->toBeNull()
        ->and($update->payload['object']['name'])->toBe('Edited title')
        ->and($update->payload['object']['updated'])->toBe($updatedAt->toIso8601String());
});

it('does not send an Update when no federated field changed', function (): void {
    $post = ContentUpdateTestPost::query()->create([
        'title' => 'Original title',
        'body' => 'Original body',
        'published_at' => Carbon::parse('2026-12-26 12:00:00 UTC'),
    ]);

    app(ActivityPubService::class)->sendCreate(content: $post);

    // Simulate a save that changed only bookkeeping fields.
    $post->updated_at = Carbon::parse('2026-12-31 12:00:00 UTC');
    $post->save();

    app(ActivityPubService::class)->sendUpdate(content: $post);

    expect(Activity::query()->where('type', '=', 'Update')->count())->toBe(0);

    $post->title = 'Edited title';
    $post->save();

    app(ActivityPubService::class)->sendUpdate(content: $post);

    expect(Activity::query()->where('type', '=', 'Update')->count())->toBe(1);
});

it('does not send an Update when only the published date changed', function (): void {
    $post = ContentUpdateTestPost::query()->create([
        'title' => 'Original title',
        'body' => 'Original body',
        'published_at' => Carbon::parse('2026-12-26 12:00:00 UTC'),
    ]);

    app(ActivityPubService::class)->sendCreate(content: $post);

    $post->published_at = Carbon::parse('2026-12-31 12:00:00 UTC');
    $post->save();

    app(ActivityPubService::class)->sendUpdate(content: $post);

    expect(Activity::query()->where('type', '=', 'Update')->count())->toBe(0);
});
