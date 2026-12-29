<?php

namespace Tests\Feature;

use App\Enums\ClubWalletTransactionDirection;
use App\Enums\ClubWalletTransactionStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatusEnum;
use App\Models\Club\Club;
use App\Models\Club\ClubMember;
use App\Models\Club\ClubWallet;
use App\Models\Club\ClubWalletTransaction;
use App\Models\MiniParticipant;
use App\Models\MiniParticipantPayment;
use App\Models\MiniTournament;
use App\Models\MiniTournamentStaff;
use App\Models\Sport;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PaymentAndClubFundPrivacyTest extends TestCase
{
    use DatabaseTransactions;

    private Sport $sport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sport = Sport::first() ?? Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
    }

    private function makeUser(string $name, array $overrides = []): User
    {
        static $i = 1;

        return User::create(array_merge([
            'full_name' => $name,
            'email' => 'priv_' . ($i++) . '_' . uniqid() . '@picki.test',
            'phone' => '0909' . str_pad((string) ($i * 111), 6, '0', STR_PAD_LEFT),
            'address' => '123 Secret Address',
            'date_of_birth' => '1995-05-15',
            'password' => bcrypt('password'),
            'gender' => 1,
        ], $overrides));
    }

    public function test_mini_tournament_payments_access_control(): void
    {
        $owner = $this->makeUser('Owner');
        $player1 = $this->makeUser('Player 1');
        $player2 = $this->makeUser('Player 2');
        $outsider = $this->makeUser('Outsider');

        $t = MiniTournament::create([
            'created_by' => $owner->id,
            'sport_id' => $this->sport->id,
            'name' => 'Kèo Privacy Test',
            'play_mode' => MiniTournament::PLAY_MODE_CASUAL,
            'format' => MiniTournament::FORMAT_DOUBLE,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addHours(2),
            'duration' => 120,
            'max_players' => 8,
            'has_fee' => true,
            'fee_amount' => 100000,
            'auto_split_fee' => false,
            'status' => MiniTournament::STATUS_OPEN,
            'lifecycle_status' => MiniTournament::LIFECYCLE_PUBLISHED,
        ]);

        MiniTournamentStaff::create([
            'mini_tournament_id' => $t->id,
            'user_id' => $owner->id,
            'role' => MiniTournamentStaff::ROLE_ADMIN,
        ]);

        $p1 = MiniParticipant::create([
            'mini_tournament_id' => $t->id,
            'user_id' => $player1->id,
            'is_confirmed' => true,
            'payment_status' => PaymentStatusEnum::PENDING,
        ]);
        $p2 = MiniParticipant::create([
            'mini_tournament_id' => $t->id,
            'user_id' => $player2->id,
            'is_confirmed' => true,
            'payment_status' => PaymentStatusEnum::CONFIRMED,
        ]);

        MiniParticipantPayment::create([
            'mini_tournament_id' => $t->id,
            'participant_id' => $p1->id,
            'user_id' => $player1->id,
            'amount' => 100000,
            'status' => MiniParticipantPayment::STATUS_PENDING,
        ]);
        MiniParticipantPayment::create([
            'mini_tournament_id' => $t->id,
            'participant_id' => $p2->id,
            'user_id' => $player2->id,
            'amount' => 100000,
            'status' => MiniParticipantPayment::STATUS_CONFIRMED,
        ]);

        // 1. Outsider -> 403
        $this->actingAs($outsider, 'api')
            ->getJson("/api/mini-tournaments/{$t->id}/payments")
            ->assertStatus(403);

        // 2. Player 1 -> 200, ONLY sees Player 1's own payment (not Player 2's)
        $p1Res = $this->actingAs($player1, 'api')
            ->getJson("/api/mini-tournaments/{$t->id}/payments")
            ->assertOk();

        $p1Payments = collect($p1Res->json('data.payments'));
        $this->assertCount(1, $p1Payments);
        $this->assertEquals($player1->id, $p1Payments->first()['user_id']);

        // 3. Organizer -> 200, sees ALL payments (both Player 1 & Player 2)
        $ownerRes = $this->actingAs($owner, 'api')
            ->getJson("/api/mini-tournaments/{$t->id}/payments")
            ->assertOk();

        $ownerUserIds = collect($ownerRes->json('data.payments'))->pluck('user_id')->all();
        $this->assertContains($player1->id, $ownerUserIds);
        $this->assertContains($player2->id, $ownerUserIds);
    }

    public function test_club_fund_and_transactions_require_membership_and_strip_pii(): void
    {
        $creator = $this->makeUser('Club Admin');
        $member = $this->makeUser('Club Member');
        $outsider = $this->makeUser('Club Outsider');

        $club = Club::create([
            'name' => 'CLB Quỹ Privacy',
            'created_by' => $creator->id,
            'is_public' => true,
        ]);

        ClubMember::create([
            'club_id' => $club->id,
            'user_id' => $member->id,
            'membership_status' => 'joined',
            'status' => 'active',
        ]);

        $wallet = ClubWallet::create([
            'club_id' => $club->id,
            'currency' => 'VND',
        ]);

        $tx = ClubWalletTransaction::create([
            'club_wallet_id' => $wallet->id,
            'direction' => ClubWalletTransactionDirection::In,
            'amount' => 500000,
            'payment_method' => PaymentMethod::Cash,
            'status' => ClubWalletTransactionStatus::Confirmed,
            'description' => 'Đóng quỹ tháng',
            'created_by' => $creator->id,
            'confirmed_by' => $creator->id,
            'confirmed_at' => now(),
        ]);

        // 1. Outsider is blocked (403) on fund & transaction endpoints
        $this->actingAs($outsider, 'api')->getJson("/api/clubs/{$club->id}/fund")->assertStatus(403);
        $this->actingAs($outsider, 'api')->getJson("/api/clubs/{$club->id}/fund/overview")->assertStatus(403);
        $this->actingAs($outsider, 'api')->getJson("/api/clubs/{$club->id}/wallets")->assertStatus(403);
        $this->actingAs($outsider, 'api')->getJson("/api/clubs/{$club->id}/wallet-transactions")->assertStatus(403);
        $this->actingAs($outsider, 'api')->getJson("/api/clubs/{$club->id}/wallet-transactions/{$tx->id}")->assertStatus(403);

        // 2. Club member can view fund & transactions, and PII fields are stripped from creator/confirmer
        $this->actingAs($member, 'api')->getJson("/api/clubs/{$club->id}/fund")->assertOk();
        $this->actingAs($member, 'api')->getJson("/api/clubs/{$club->id}/fund/overview")->assertOk();

        $txRes = $this->actingAs($member, 'api')
            ->getJson("/api/clubs/{$club->id}/wallet-transactions")
            ->assertOk();

        $firstTx = $txRes->json('data.transactions.0');
        $this->assertNotNull($firstTx);
        $this->assertArrayHasKey('creator', $firstTx);
        $this->assertArrayNotHasKey('phone', $firstTx['creator']);
        $this->assertArrayNotHasKey('email', $firstTx['creator']);
        $this->assertArrayNotHasKey('address', $firstTx['creator']);
        $this->assertArrayNotHasKey('date_of_birth', $firstTx['creator']);

        $showRes = $this->actingAs($member, 'api')
            ->getJson("/api/clubs/{$club->id}/wallet-transactions/{$tx->id}")
            ->assertOk();

        $creatorData = $showRes->json('data.creator');
        $this->assertArrayNotHasKey('phone', $creatorData);
        $this->assertArrayNotHasKey('email', $creatorData);
        $this->assertArrayNotHasKey('address', $creatorData);
        $this->assertArrayNotHasKey('date_of_birth', $creatorData);
    }
}
