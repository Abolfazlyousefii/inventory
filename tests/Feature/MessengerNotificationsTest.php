<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MessengerNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep the dormant implementation covered; production defaults to off.
        config(['messenger.enabled'=>true]);
    }

    private function person(string $name): User
    {
        return User::factory()->create(['name' => $name, 'is_active' => true, 'can_access_erp' => true]);
    }

    private function send(User $sender, int $peer, string $body): int
    {
        return $this->actingAs($sender)->postJson(route('messenger.send', $peer), [
            'body' => $body, 'client_id' => (string) Str::uuid(),
        ])->assertCreated()->json('message.id');
    }

    private function notifications(User $user): array
    {
        return $this->actingAs($user)->getJson(route('messenger.sync', ['notifications' => 1]))->assertOk()->json();
    }

    public function test_private_notifications_preview_two_then_aggregate_and_never_count_outgoing(): void
    {
        $a = $this->person('Alice'); $b = $this->person('Bob'); $other = $this->person('Bob');
        $first = $this->send($a, $b->id, str_repeat('a', 100));
        $this->assertSame([], $this->notifications($a)['notifications']);
        $one = $this->notifications($b);
        $this->assertSame(1, $one['count']);
        $this->assertSame($a->id, $one['notifications'][0]['peer']['id']);
        $this->assertSame($first, $one['notifications'][0]['latest_id']);
        $this->assertLessThanOrEqual(51, mb_strlen($one['notifications'][0]['previews'][0]['text']));
        $second = $this->send($a, $b->id, 'second');
        $this->send($b, $a->id, 'outgoing');
        $this->send($other, $b->id, 'other conversation');
        $two = collect($this->notifications($b)['notifications'])->firstWhere('peer.id', $a->id);
        $this->assertSame(2, $two['count']);
        $this->assertCount(2, $two['previews']);
        $this->assertSame($second, $two['latest_id']);
        $third = $this->send($a, $b->id, 'third');
        $many = collect($this->notifications($b)['notifications'])->firstWhere('peer.id', $a->id);
        $this->assertSame(3, $many['count']);
        $this->assertSame([], $many['previews']);
        $this->assertSame($third, $many['latest_id']);
        $this->actingAs($b)->postJson(route('messenger.read', $a->id), ['ids' => [$first, $second, $third]])->assertOk();
        $remaining = $this->notifications($b);
        $this->assertSame(1, $remaining['count']);
        $this->assertSame($other->id, $remaining['notifications'][0]['peer']['id']);
    }

    public function test_group_notifications_are_personal_and_respect_membership_and_hidden_messages(): void
    {
        $a = $this->person('Alice'); $b = $this->person('Bob'); $c = $this->person('Carol'); $outside = $this->person('Outside');
        $group = $this->actingAs($a)->postJson(route('messenger.groups.create'), ['name' => 'Team', 'members' => [$b->id, $c->id]])->assertCreated()->json('group.id');
        $id = $this->send($a, $group, 'first group message');
        $this->assertSame([], $this->notifications($a)['notifications']);
        $this->assertSame([], $this->notifications($outside)['notifications']);
        $item = $this->notifications($b)['notifications'][0];
        $this->assertSame($group, $item['peer']['id']);
        $this->assertSame('Alice', $item['previews'][0]['sender']);
        $this->actingAs($b)->postJson(route('messenger.read', $group), ['ids' => [$id]])->assertOk();
        $this->assertSame([], $this->notifications($b)['notifications']);
        $this->assertSame(1, $this->notifications($c)['count']);
        $next = $this->send($a, $group, 'second group message');
        $third = $this->send($b, $group, 'third group message');
        $this->assertSame(3, $this->notifications($c)['notifications'][0]['count']);
        $this->assertSame([], $this->notifications($c)['notifications'][0]['previews']);
        $this->actingAs($c)->postJson(route('messenger.delete', $next), ['scope' => 'me'])->assertOk();
        $this->assertSame(2, $this->notifications($c)['notifications'][0]['count']);
        $this->actingAs($a)->postJson(route('messenger.delete', $id), ['scope' => 'everyone'])->assertOk();
        $this->assertSame($third, $this->notifications($c)['notifications'][0]['latest_id']);
        $this->actingAs($a)->postJson(route('messenger.groups.manage', -$group), ['action' => 'remove', 'user_id' => $c->id])->assertOk();
        $this->assertSame([], $this->notifications($c)['notifications']);
        $this->actingAs($a)->postJson(route('messenger.groups.manage', -$group), ['action' => 'add', 'user_id' => $outside->id])->assertOk();
        $this->assertSame([], $this->notifications($outside)['notifications']);
    }
}
