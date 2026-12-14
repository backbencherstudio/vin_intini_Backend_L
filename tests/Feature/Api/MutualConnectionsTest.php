<?php

namespace Tests\Feature\Api;

use App\Models\Connection;
use App\Models\User;
use App\Models\UserFollow;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * "Mutual connections" counts members connected to both people, with the same rule
 * on every list: connections, requests, followers and following.
 */
class MutualConnectionsTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private User $other;

    /** @var list<int> */
    private array $mutualIds;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        $this->viewer = $this->person();
        $this->other = $this->person();

        // Two members connected to both: the only mutual connections.
        $mutuals = [$this->person(), $this->person()];
        foreach ($mutuals as $mutual) {
            $this->connect($this->viewer, $mutual);
            $this->connect($mutual, $this->other);
        }
        $this->mutualIds = array_map(fn (User $user): int => $user->id, $mutuals);

        // Followed by both but connected to neither: not a mutual connection.
        $followedOnly = $this->person();
        UserFollow::create(['follower_id' => $this->viewer->id, 'following_id' => $followedOnly->id]);
        UserFollow::create(['follower_id' => $this->other->id, 'following_id' => $followedOnly->id]);

        // Connected to both but suspended: hidden from the network, so not counted.
        $suspended = $this->person();
        $this->connect($this->viewer, $suspended);
        $this->connect($suspended, $this->other);
        $suspended->update(['is_suspended' => true]);

        // Connected to only one side.
        $this->connect($this->viewer, $this->person());
        $this->connect($this->person(), $this->other);
    }

    private function person(): User
    {
        $user = User::factory()->create(['is_verified' => true, 'username' => 'member-'.fake()->unique()->numberBetween(1000, 999999)]);
        $user->assignRole('user');
        UserProfile::create(['user_id' => $user->id]);

        return $user;
    }

    private function connect(User $sender, User $receiver, string $status = Connection::STATUS_ACCEPTED): Connection
    {
        return Connection::create([
            'sender_id' => $sender->id,
            'receiver_id' => $receiver->id,
            'status' => $status,
            'responded_at' => $status === Connection::STATUS_ACCEPTED ? now() : null,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $item
     */
    private function assertTwoMutuals(?array $item): void
    {
        $this->assertNotNull($item, 'The other member should be listed.');
        $this->assertSame(2, $item['mutual_connections_count']);
        $this->assertCount(1, $item['mutual_connections']);
        $this->assertContains($item['mutual_connections'][0]['id'], $this->mutualIds);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function itemFor(string $url): ?array
    {
        return collect($this->actingAs($this->viewer, 'api')->getJson($url)->assertOk()->json('data'))
            ->first(fn (array $item): bool => (int) ($item['user']['id'] ?? 0) === $this->other->id);
    }

    public function test_followers_count_mutual_connections_not_shared_follows(): void
    {
        UserFollow::create(['follower_id' => $this->other->id, 'following_id' => $this->viewer->id]);

        $this->assertTwoMutuals($this->itemFor('/api/connections/followers'));
    }

    public function test_following_counts_mutual_connections_not_shared_follows(): void
    {
        UserFollow::create(['follower_id' => $this->viewer->id, 'following_id' => $this->other->id]);

        $this->assertTwoMutuals($this->itemFor('/api/connections/following'));
    }

    public function test_my_connections_count_the_same_mutual_connections(): void
    {
        $this->connect($this->viewer, $this->other);

        $this->assertTwoMutuals($this->itemFor('/api/connections'));
    }

    public function test_an_incoming_request_counts_the_same_mutual_connections(): void
    {
        $this->connect($this->other, $this->viewer, Connection::STATUS_PENDING);

        $this->assertTwoMutuals($this->itemFor('/api/connections/requests'));
    }

    public function test_the_profile_shows_the_same_mutual_count(): void
    {
        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/profile/{$this->other->username}")
            ->assertOk()
            ->assertJsonPath('data.mutual_connections.count', 2);
    }
}
