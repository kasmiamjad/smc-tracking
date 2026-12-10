<?php

namespace Tests\Feature;

use App\Enums\AssignmentStatus;
use App\Enums\DocumentType;
use App\Events\SessionRevoked;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\TechnicianPosition;
use App\Models\User;
use App\Services\DocumentStorage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UserDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['smc.shifts.timezone' => 'Asia/Riyadh']);
        $this->travelTo('2026-12-10 08:00:00');
        $this->admin = User::factory()->admin()->create();
    }

    /** A technician with one completed shift on $date (history) and one scheduled tomorrow. */
    private function technicianWithHistory(): User
    {
        $tech = User::factory()->create(['phone_number' => '+966500000555', 'full_name' => 'Ali Hassan']);
        $shift = Shift::factory()->create();
        $done = ShiftAssignment::factory()->for($tech)->for($shift)->create(['shift_date' => '2026-12-09']);
        $done->forceFill(['status' => AssignmentStatus::Active, 'checked_in_at' => CarbonImmutable::parse('2026-12-09 05:00:00')])->save();
        $done->complete(CarbonImmutable::parse('2026-12-09 13:00:00'), null, null);
        DB::table('location_logs')->insert(['user_id' => $tech->id, 'shift_assignment_id' => $done->id, 'latitude' => 24.7, 'longitude' => 46.6, 'recorded_at' => '2026-12-09 06:00:00.000']);
        ShiftAssignment::factory()->for($tech)->for($shift)->create(['shift_date' => '2026-12-11']);

        return $tech;
    }

    public function test_impact_tells_the_admin_what_will_happen(): void
    {
        $tech = $this->technicianWithHistory();
        $pending = User::factory()->pending()->create();
        $this->actingAsUser($this->admin);

        $this->getJson("/api/v1/admin/users/{$tech->id}/deletion-impact")->assertOk()->assertJsonPath('data', [
            'mode' => 'archive', 'blockedBy' => null, 'shiftsWorked' => 1, 'shiftsMissed' => 0,
            'upcomingShifts' => 1, 'documents' => 0, 'actionsOnOthers' => 0,
        ]);
        $this->getJson("/api/v1/admin/users/{$pending->id}/deletion-impact")->assertJsonPath('data.mode', 'delete');
        $this->getJson("/api/v1/admin/users/{$this->admin->id}/deletion-impact")->assertJsonPath('data.blockedBy', 'CANNOT_DELETE_SELF');
    }

    public function test_unused_registration_is_erased_with_its_document_files(): void
    {
        Storage::fake('local');
        Event::fake([SessionRevoked::class]);
        $pending = User::factory()->pending()->create(['phone_number' => '+966500000777']);
        $doc = app(DocumentStorage::class)->store($pending, UploadedFile::fake()->create('id.pdf', 50, 'application/pdf'), DocumentType::NationalId, $pending);
        $this->tokensFor($pending);

        $this->actingAsUser($this->admin)->deleteJson("/api/v1/admin/users/{$pending->id}")
            ->assertOk()->assertJsonPath('result', 'deleted');

        $this->assertNull(User::withTrashed()->find($pending->id));
        $this->assertSame(0, DB::table('user_documents')->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $pending->id)->count());
        Storage::disk('local')->assertMissing($doc->path);

        // The number is free again.
        $this->postJson('/api/v1/auth/register', ['phone' => '+966500000777', 'fullName' => 'New Person', 'pin' => '2580'])->assertCreated();
    }

    public function test_technician_with_history_is_archived_and_history_is_kept(): void
    {
        Event::fake([SessionRevoked::class]);
        $tech = $this->technicianWithHistory();
        $tokens = $this->tokensFor($tech);
        TechnicianPosition::create(['user_id' => $tech->id, 'shift_assignment_id' => ShiftAssignment::first()->id, 'latitude' => 1, 'longitude' => 1, 'recorded_at' => now()->format('Y-m-d H:i:s.v')]);

        $this->actingAsUser($this->admin)->deleteJson("/api/v1/admin/users/{$tech->id}")
            ->assertOk()->assertJsonPath('result', 'archived');

        $tech = User::withTrashed()->find($tech->id);
        $this->assertTrue($tech->isArchived());
        $this->assertSame($this->admin->id, $tech->deleted_by);
        Event::assertDispatched(SessionRevoked::class, fn ($e) => $e->userId === $tech->id && $e->reason === 'DELETED');

        // Signed out and can't sign back in (no hint that the account exists).
        $this->withToken($tokens['token'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login-pin', ['phone' => '+966500000555', 'pin' => '2580'])->assertJsonPath('error', 'INVALID_CREDENTIALS');

        // Upcoming shift and live pin gone; past shift and GPS kept.
        $this->assertSame([AssignmentStatus::Completed], ShiftAssignment::where('user_id', $tech->id)->pluck('status')->all());
        $this->assertSame(1, DB::table('location_logs')->where('user_id', $tech->id)->count());
        $this->assertNull(TechnicianPosition::find($tech->id));

        // Hidden from lists, but timesheets, route history and the profile still work.
        $this->actingAsUser($this->admin);
        $this->assertNotContains($tech->id, array_column($this->getJson('/api/v1/admin/users')->json('data'), 'id'));
        $this->getJson('/api/v1/admin/users?archived=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.archivedAt', '2026-12-10T08:00:00+00:00');
        $this->getJson("/api/v1/admin/users/{$tech->id}")->assertOk()->assertJsonPath('data.fullName', 'Ali Hassan');
        $this->getJson('/api/v1/reports/timesheet?period=daily&startDate=2026-12-09')->assertOk()->assertJsonPath('data.entries.0.user.fullName', 'Ali Hassan');
        $this->getJson("/api/v1/admin/route-history?userId={$tech->id}&from=2026-12-09T00:00:00Z&to=2026-12-10T00:00:00Z")->assertOk()->assertJsonCount(1, 'segments');
    }

    public function test_archived_phone_cannot_be_re_registered_and_restore_brings_the_account_back(): void
    {
        $tech = $this->technicianWithHistory();
        $this->actingAsUser($this->admin)->deleteJson("/api/v1/admin/users/{$tech->id}")->assertOk();

        $this->postJson('/api/v1/auth/register', ['phone' => '+966500000555', 'fullName' => 'Ali Again', 'pin' => '2580'])
            ->assertJsonValidationErrors(['phone' => 'archived account']);

        $this->actingAsUser($this->admin)->postJson("/api/v1/admin/users/{$tech->id}/restore")
            ->assertOk()->assertJsonPath('data.archivedAt', null);
        $this->postJson('/api/v1/auth/login-pin', ['phone' => '+966500000555', 'pin' => '2580'])->assertOk();
    }

    public function test_console_user_who_approved_others_is_archived_not_erased(): void
    {
        $dispatcher = User::factory()->admin()->create();
        User::factory()->create()->forceFill(['approved_by' => $dispatcher->id])->save();

        $this->actingAsUser($this->admin)->deleteJson("/api/v1/admin/users/{$dispatcher->id}")
            ->assertJsonPath('result', 'archived');

        $this->assertSame(1, User::where('approved_by', $dispatcher->id)->count(), 'audit trail intact');
    }

    public function test_refusals(): void
    {
        $onShift = User::factory()->create();
        $a = ShiftAssignment::factory()->for($onShift)->for(Shift::factory())->create();
        $a->forceFill(['status' => AssignmentStatus::Active, 'checked_in_at' => now()])->save();
        $this->actingAsUser($this->admin);

        $this->deleteJson("/api/v1/admin/users/{$this->admin->id}")->assertUnprocessable()->assertJsonPath('error', 'CANNOT_DELETE_SELF');
        $this->deleteJson("/api/v1/admin/users/{$onShift->id}")->assertStatus(409)->assertJsonPath('error', 'USER_ON_SHIFT');

        $tech = $this->technicianWithHistory();
        $this->deleteJson("/api/v1/admin/users/{$tech->id}")->assertOk();
        $this->deleteJson("/api/v1/admin/users/{$tech->id}")->assertStatus(409)->assertJsonPath('error', 'ALREADY_ARCHIVED');
        $this->postJson("/api/v1/admin/users/{$onShift->id}/restore")->assertStatus(409)->assertJsonPath('error', 'NOT_ARCHIVED');
    }

    public function test_only_admins_can_delete(): void
    {
        $victim = User::factory()->pending()->create();

        $this->actingAsUser(User::factory()->dispatcher()->create())->deleteJson("/api/v1/admin/users/{$victim->id}")->assertForbidden();
        $this->actingAsUser(User::factory()->create())->deleteJson("/api/v1/admin/users/{$victim->id}")->assertForbidden();
        $this->assertNotNull(User::find($victim->id));
    }
}
