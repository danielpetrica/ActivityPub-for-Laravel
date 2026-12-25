<?php

use DanielPetrica\LaravelActivityPub\Contracts\ActorContract;
use DanielPetrica\LaravelActivityPub\Models\Actor;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class DiscoverTestUser extends Authenticatable implements ActorContract
{
    protected $table = 'users';

    protected $fillable = ['name', 'email', 'password', 'username'];

    public function getPreferredUsername(): string
    {
        return $this->attributes['username'] ?? $this->name;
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
        return url('/users/'.$this->getPreferredUsername());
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

/**
 * Stub the WebFinger and actor documents the Discover page fetches.
 *
 * @param  array<string, mixed>  $actorData
 */
function fakeDiscoverActor(string $handle, array $actorData): void
{
    [$username, $domain] = explode('@', $handle);
    $actorUrl = 'https://'.$domain.'/users/'.$username;

    Http::fake([
        'https://'.$domain.'/.well-known/webfinger*' => Http::response([
            'subject' => 'acct:'.$handle,
            'links' => [
                [
                    'rel' => 'self',
                    'type' => 'application/activity+json',
                    'href' => $actorUrl,
                ],
            ],
        ], 200, ['Content-Type' => 'application/jrd+json']),
        $actorUrl => Http::response($actorData + [
            'id' => $actorUrl,
            'type' => 'Person',
            'preferredUsername' => $username,
            'inbox' => $actorUrl.'/inbox',
        ], 200, ['Content-Type' => 'application/activity+json']),
    ]);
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

    $this->user = DiscoverTestUser::query()->create([
        'name' => 'Discover User',
        'email' => 'discover@test.com',
        'password' => bcrypt('password'),
        'username' => 'discoveruser',
    ]);

    $keys = generateTestKeyPair();

    $this->actor = Actor::query()->create([
        'username' => 'discoveruser',
        'name' => 'Discover User',
        'public_key_pem' => $keys['public'],
        'private_key_pem' => $keys['private'],
    ]);

    config()->set('activitypub.federation.enabled', false);
    config()->set('activitypub.http_signatures.enabled', false);
    config()->set('activitypub.fediverse.enabled', true);
    config()->set('activitypub.fediverse.middleware', ['web']);
    config()->set('activitypub.security.allowed_hosts', ['infosec.exchange', 'mastodon.social']);
});

it('renders a remote actor bio as sanitized html instead of escaped markup', function (): void {
    fakeDiscoverActor('danielpetrica@infosec.exchange', [
        'name' => 'Daniel',
        'summary' => '<p>Andrei-Daniel Petrica.<br>Web developer with 8 years of experience.</p>',
        'icon' => ['type' => 'Image', 'url' => 'https://cdn.example.com/avatar.png'],
    ]);

    $response = $this->actingAs($this->user)->get(route('fediverse.discover'));

    $response->assertOk();
    $response->assertSee('<p>Andrei-Daniel Petrica.<br>Web developer with 8 years of experience.</p>', false);
    $response->assertDontSee('&lt;p&gt;', false);
    $response->assertSee('https://cdn.example.com/avatar.png', false);
});

it('strips script payloads and unsafe links from the bio', function (): void {
    fakeDiscoverActor('danielpetrica@infosec.exchange', [
        'name' => 'Daniel',
        'summary' => '<p>Bio</p><script>alert("xss")</script>'
            .'<p><a href="javascript:alert(1)">click me</a></p>',
    ]);

    $response = $this->actingAs($this->user)->get(route('fediverse.discover'));

    $response->assertOk();
    $response->assertSee('Bio');
    $response->assertSee('click me');
    $response->assertDontSee('<script', false);
    $response->assertDontSee('alert("xss")', false);
    $response->assertDontSee('javascript:', false);
});

it('keeps Mastodon microformats in the rendered bio', function (): void {
    fakeDiscoverActor('danielpetrica@infosec.exchange', [
        'name' => 'Daniel',
        'summary' => '<p>Hi <span class="h-card" translate="no"><a href="https://phpc.social/@LaraPlugins" class="u-url mention">@<span>LaraPlugins</span></a></span></p>',
    ]);

    $response = $this->actingAs($this->user)->get(route('fediverse.discover'));

    $response->assertOk();
    $response->assertSee('class="h-card"', false);
    $response->assertSee('class="u-url mention"', false);
    $response->assertSee('href="https://phpc.social/@LaraPlugins"', false);
});

it('copes with non-string actor fields without breaking the page', function (): void {
    fakeDiscoverActor('danielpetrica@infosec.exchange', [
        'name' => ['unexpected', 'array'],
        'preferredUsername' => ['also', 'wrong'],
        'summary' => ['unexpected', 'array'],
    ]);

    $response = $this->actingAs($this->user)->get(route('fediverse.discover'));

    $response->assertOk();
    $response->assertDontSee('unexpected');
    $response->assertDontSee('Array');
});

it('sanitizes the bio rendered by the resolve route too', function (): void {
    fakeDiscoverActor('alice@mastodon.social', [
        'name' => 'Alice',
        'summary' => '<p>Alice bio</p><script>alert("xss")</script>',
    ]);

    $response = $this->actingAs($this->user)->post(route('fediverse.discover.resolve'), [
        'handle' => 'alice@mastodon.social',
    ]);

    $response->assertOk();
    $response->assertSee('<p>Alice bio</p>', false);
    $response->assertDontSee('&lt;p&gt;', false);
    $response->assertDontSee('<script', false);
});

it('exposes a sanitize blade directive', function (): void {
    $rendered = Blade::render('@sanitize($html)', [
        'html' => '<p>Hi</p><script>alert(1)</script>',
    ]);

    expect($rendered)
        ->toContain('<p>Hi</p>')
        ->not->toContain('<script')
        ->not->toContain('alert(1)');
});
