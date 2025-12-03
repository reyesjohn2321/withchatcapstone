<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Skill;
use App\Models\Trade;
use App\Models\TradeRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TradeFlowTest extends TestCase
{
    use RefreshDatabase;

    protected $userA;
    protected $userB;
    protected $skillGuitar;
    protected $skillMath;

    protected function setUp(): void
    {
        parent::setUp();

        // Create skills
        $this->skillGuitar = Skill::create(['name' => 'Guitar', 'category' => 'Music']);
        $this->skillMath = Skill::create(['name' => 'Math', 'category' => 'Academics']);

        // Create users
        $this->userA = User::factory()->create([
            'firstname' => 'Alice',
            'skill_id' => $this->skillGuitar->skill_id
        ]);

        $this->userB = User::factory()->create([
            'firstname' => 'Bob',
            'skill_id' => $this->skillMath->skill_id
        ]);
    }

    public function test_trade_session_creation_and_flow()
    {
        // 1. User A creates a post (Offers Guitar, Looks for Math)
        $tradeA = Trade::create([
            'user_id' => $this->userA->id,
            'offering_skill_id' => $this->skillGuitar->skill_id,
            'looking_skill_id' => $this->skillMath->skill_id,
            'start_date' => now(),
            'status' => 'open'
        ]);

        // 2. User B creates a post (Offers Math, Looks for Guitar)
        $tradeB = Trade::create([
            'user_id' => $this->userB->id,
            'offering_skill_id' => $this->skillMath->skill_id,
            'looking_skill_id' => $this->skillGuitar->skill_id,
            'start_date' => now(),
            'status' => 'open'
        ]);

        // Verify match detection logic (User A checks matches)
        $this->actingAs($this->userA);
        // Note: We can't easily test the controller view logic directly without making a request,
        // but we can verify the conditions that 'matches' method uses.

        // User A's offering (Guitar) == Trade B's looking (Guitar)
        // User A's looking (Math) == Trade B's offering (Math)
        $this->assertEquals($tradeA->offering_skill_id, $tradeB->looking_skill_id);
        $this->assertEquals($tradeA->looking_skill_id, $tradeB->offering_skill_id);

        // 4. One user sends a trade request (User A requests Trade B)
        $response = $this->post(route('trades.request', $tradeB->id), [
            'message' => 'Let\'s trade!'
        ]);
        $response->assertRedirect();

        $this->assertDatabaseHas('trade_requests', [
            'trade_id' => $tradeB->id,
            'requester_id' => $this->userA->id,
            'status' => 'pending'
        ]);

        $tradeRequest = TradeRequest::where('trade_id', $tradeB->id)->first();

        // 5. User B accepts the request
        $this->actingAs($this->userB);
        $response = $this->post(route('trades.respond', $tradeRequest->id), [
            'action' => 'accept'
        ]);
        $response->assertRedirect();

        // Check if Trade B became 'ongoing' (Session Created)
        $tradeB->refresh();
        $this->assertEquals('ongoing', $tradeB->status);

        // Check if Trade A (User A's open trade) became 'closed'
        $tradeA->refresh();
        $this->assertEquals('closed', $tradeA->status);

        // Check notifications
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $this->userA->id,
            'type' => 'trade_response',
            'read' => 0
        ]);

        // 6. Test Session Access
        $this->actingAs($this->userA);
        $response = $this->get(route('chat.show', $tradeB->id));
        $response->assertStatus(200);

        $this->actingAs($this->userB);
        $response = $this->get(route('chat.show', $tradeB->id));
        $response->assertStatus(200);

        // 7. Test Finish Trade
        $response = $this->post(route('chat.finish', $tradeB->id));
        $response->assertRedirect(route('trades.ongoing'));

        $tradeB->refresh();
        $this->assertEquals('closed', $tradeB->status);

        // Verify System Message
        $this->assertDatabaseHas('trade_messages', [
            'trade_id' => $tradeB->id,
            'sender_id' => $this->userB->id,
            'message' => '🛑 Session finished by ' . $this->userB->firstname
        ]);
    }

    public function test_cancel_trade_session()
    {
         // Setup similar to above
         $tradeB = Trade::create([
            'user_id' => $this->userB->id,
            'offering_skill_id' => $this->skillMath->skill_id,
            'looking_skill_id' => $this->skillGuitar->skill_id,
            'start_date' => now(),
            'status' => 'ongoing' // Already ongoing
        ]);

        // Mock request accepted
        TradeRequest::create([
            'trade_id' => $tradeB->id,
            'requester_id' => $this->userA->id,
            'status' => 'accepted'
        ]);

        $this->actingAs($this->userA);

        // Test Cancel Trade
        $response = $this->post(route('chat.cancel', $tradeB->id));
        $response->assertRedirect(route('trades.ongoing'));

        $tradeB->refresh();
        $this->assertEquals('closed', $tradeB->status);

        $this->assertDatabaseHas('trade_messages', [
            'trade_id' => $tradeB->id,
            'sender_id' => $this->userA->id,
            'message' => '❌ Session cancelled by ' . $this->userA->firstname
        ]);
    }
}
