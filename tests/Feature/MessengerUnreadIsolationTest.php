<?php

namespace Tests\Feature;

use App\Models\MessengerMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MessengerUnreadIsolationTest extends TestCase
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

    private function send(User $from, int $peer, string $body): int
    {
        return $this->actingAs($from)->postJson(route('messenger.send', ['peer' => $peer]), [
            'body' => $body, 'client_id' => (string) Str::uuid(),
        ])->assertCreated()->json('message.id');
    }

    public function test_private_outgoing_messages_never_increase_sender_unread_count_even_for_identically_named_accounts(): void
    {
        $me = $this->person('Sender');
        $a = $this->person('Admin');
        $b = $this->person('Admin');
        $out = $this->send($me, $a->id, 'outgoing');
        $incoming = $this->send($b, $me->id, 'incoming from the other Admin');
        $sync = $this->actingAs($me)->getJson(route('messenger.sync', ['list' => 1, 'peer' => $a->id]))
            ->assertOk()->assertJsonPath('count', 1)->assertJsonPath('peer.unread', 0)
            ->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $out)
            ->assertJsonPath('messages.0.mine', true);
        $list = collect($sync->json('conversations'))->keyBy('id');
        $this->assertCount(2, $list);
        $this->assertSame(0, $list[$a->id]['unread']);
        $this->assertTrue($list[$a->id]['last_mine']);
        $this->assertSame(1, $list[$b->id]['unread']);
        $this->assertFalse($list[$b->id]['last_mine']);
        $this->postJson(route('messenger.read', ['peer' => $a->id]), ['ids' => [$out]])->assertForbidden();
        $this->assertNull(MessengerMessage::findOrFail($out)->read_at);
        $this->actingAs($a)->getJson(route('messenger.sync', ['list' => 1, 'peer' => $me->id]))
            ->assertJsonPath('count', 1)->assertJsonPath('peer.unread', 1)->assertJsonPath('messages.0.mine', false);
        $this->postJson(route('messenger.read', ['peer' => $me->id]), ['ids' => [$out]])
            ->assertOk()->assertJsonPath('count', 0)->assertJsonPath('peer_unread', 0);
        $this->actingAs($me)->getJson(route('messenger.sync', ['list' => 1, 'peer' => $a->id]))
            ->assertJsonPath('count', 1)->assertJsonPath('peer.unread', 0);
        $this->postJson(route('messenger.read', ['peer' => $b->id]), ['ids' => [$incoming]])
            ->assertOk()->assertJsonPath('count', 0)->assertJsonPath('peer_unread', 0);
    }

    public function test_a_sent_message_does_not_clear_an_older_genuine_unread_message(): void
    {
        $me = $this->person('Sender');
        $peer = $this->person('Recipient');
        $incoming = $this->send($peer, $me->id, 'unread');
        $outgoing = $this->send($me, $peer->id, 'sent after unread');
        $this->getJson(route('messenger.sync', ['list' => 1, 'peer' => $peer->id]))
            ->assertJsonPath('count', 1)->assertJsonPath('peer.unread', 1)
            ->assertJsonPath('conversations.0.unread', 1)->assertJsonPath('conversations.0.latest_id', $outgoing)
            ->assertJsonPath('conversations.0.last_mine', true);
        $this->postJson(route('messenger.read', ['peer' => $peer->id]), ['ids' => [$incoming]])
            ->assertJsonPath('count', 0)->assertJsonPath('peer_unread', 0);
        $this->assertNull(MessengerMessage::findOrFail($outgoing)->read_at);
    }

    public function test_group_and_private_unread_counts_remain_independent(): void
    {
        $me = $this->person('Sender');
        $peer = $this->person('Recipient');
        $group = $this->actingAs($me)->postJson(route('messenger.groups.create'), ['name' => 'Team', 'members' => [$peer->id]])
            ->assertCreated()->json('group.id');
        $this->send($me, $group, 'my group message');
        $this->send($me, $peer->id, 'my private message');
        $incoming = $this->send($peer, $group, 'unread group message');
        $this->actingAs($me)->getJson(route('messenger.sync', ['list' => 1, 'peer' => $peer->id]))
            ->assertJsonPath('count', 1)->assertJsonPath('peer.unread', 0);
        $this->getJson(route('messenger.sync', ['peer' => $group]))
            ->assertJsonPath('count', 1)->assertJsonPath('peer.unread', 1);
        $this->postJson(route('messenger.read', ['peer' => $group]), ['ids' => [$incoming]])
            ->assertJsonPath('count', 0)->assertJsonPath('peer_unread', 0);
    }
}
