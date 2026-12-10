<?php

namespace App\Services;

use App\Enums\AssignmentStatus;
use App\Enums\UserStatus;
use App\Events\SessionRevoked;
use App\Exceptions\ApiException;
use App\Models\TechnicianPosition;
use App\Models\User;
use App\Rules\SecurePin;
use Illuminate\Support\Facades\DB;

/**
 * Admin actions that change whether a user can sign in. Every action that
 * removes access revokes tokens and notifies open sessions in the same step.
 */
class AccountAdministration
{
    public function __construct(
        private readonly AuthTokenService $tokens,
        private readonly LoginGuard $guard,
    ) {}

    public function approve(User $user, User $admin): void
    {
        $user->forceFill([
            'status' => UserStatus::Active,
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'rejection_reason' => null,
        ])->save();
    }

    public function reject(User $user, User $admin, string $reason): void
    {
        $user->forceFill([
            'status' => UserStatus::Rejected,
            'approved_at' => null,
            'approved_by' => null,
            'rejection_reason' => $reason,
        ])->save();

        $this->endSessions($user, 'REJECTED');
    }

    public function block(User $user, User $admin, ?string $reason): void
    {
        if ($user->is($admin)) {
            throw new ApiException('CANNOT_BLOCK_SELF', 'You cannot block your own account.', 422);
        }

        $user->forceFill([
            'blocked_at' => now(),
            'blocked_by' => $admin->id,
            'block_reason' => $reason,
        ])->save();

        $this->endSessions($user, 'BLOCKED');
    }

    public function unblock(User $user): void
    {
        $user->forceFill(['blocked_at' => null, 'blocked_by' => null, 'block_reason' => null])->save();
    }

    /** Issue a temporary PIN the technician must replace at next login. Returns the PIN. */
    public function resetPin(User $user): string
    {
        if ($user->role->usesConsole()) {
            throw new ApiException('NOT_A_TECHNICIAN', 'Only technician accounts use a PIN.', 422);
        }

        $pin = SecurePin::generate();
        $user->forceFill(['pin_hash' => $pin, 'must_change_pin' => true])->save();
        $this->unlock($user);
        $this->endSessions($user, 'PIN_RESET');

        return $pin;
    }

    public function unlock(User $user): void
    {
        $user->forceFill(['locked_at' => null, 'failed_login_attempts' => 0])->save();
        $this->guard->clear($user->phone_number ?? $user->email);
    }

    /**
     * What deleting this user would do, shown to the admin before confirming.
     *
     * Users with history (any shift worked or missed, GPS data, or, for console
     * users, approvals / blocks / assignments / verifications they made) are
     * archived so timesheets, routes and the audit trail stay intact. Everyone
     * else (pending or rejected registrations, test accounts) is erased.
     *
     * @return array{mode: 'archive'|'delete', blockedBy: ?string, shiftsWorked: int, shiftsMissed: int, upcomingShifts: int, documents: int, actionsOnOthers: int}
     */
    public function deletionImpact(User $user, User $admin): array
    {
        $assignments = DB::table('shift_assignments')->where('user_id', $user->id)
            ->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        $actionsOnOthers = DB::table('users')->where('id', '!=', $user->id)
            ->where(fn ($q) => $q->where('approved_by', $user->id)->orWhere('blocked_by', $user->id)->orWhere('deleted_by', $user->id))->count()
            + DB::table('shift_assignments')->where('assigned_by', $user->id)->where('user_id', '!=', $user->id)->count()
            + DB::table('user_documents')->where('verified_by', $user->id)->count();

        $worked = (int) ($assignments[AssignmentStatus::Completed->value] ?? 0);
        $missed = (int) ($assignments[AssignmentStatus::Absent->value] ?? 0);
        $hasHistory = $worked > 0 || $missed > 0 || $actionsOnOthers > 0
            || DB::table('location_logs')->where('user_id', $user->id)->exists();

        return [
            'mode' => $hasHistory ? 'archive' : 'delete',
            'blockedBy' => match (true) {
                $user->is($admin) => 'CANNOT_DELETE_SELF',
                $user->isArchived() => 'ALREADY_ARCHIVED',
                ($assignments[AssignmentStatus::Active->value] ?? 0) > 0 => 'USER_ON_SHIFT',
                default => null,
            },
            'shiftsWorked' => $worked,
            'shiftsMissed' => $missed,
            'upcomingShifts' => (int) ($assignments[AssignmentStatus::Scheduled->value] ?? 0),
            'documents' => $user->documents()->count(),
            'actionsOnOthers' => $actionsOnOthers,
        ];
    }

    /** Archive or erase the user (see deletionImpact). Returns 'archived' or 'deleted'. */
    public function delete(User $user, User $admin): string
    {
        $impact = $this->deletionImpact($user, $admin);

        match ($impact['blockedBy']) {
            'CANNOT_DELETE_SELF' => throw new ApiException('CANNOT_DELETE_SELF', 'You cannot delete your own account.', 422),
            'ALREADY_ARCHIVED' => throw new ApiException('ALREADY_ARCHIVED', 'This user is already archived.', 409),
            'USER_ON_SHIFT' => throw new ApiException('USER_ON_SHIFT', 'This technician is checked in. Check them out before deleting.', 409),
            default => null,
        };

        $this->endSessions($user, 'DELETED');

        DB::transaction(function () use ($user, $admin, $impact) {
            // Future shifts are never worked by someone who has left.
            $user->assignments()->where('status', AssignmentStatus::Scheduled)->delete();
            TechnicianPosition::where('user_id', $user->id)->delete();

            if ($impact['mode'] === 'archive') {
                $user->forceFill(['deleted_by' => $admin->id])->save();
                $user->delete(); // soft delete

                return;
            }

            // Erase: delete documents through the model so their files go too.
            $user->documents()->get()->each->delete();
            $user->forceDelete();
        });

        return $impact['mode'] === 'archive' ? 'archived' : 'deleted';
    }

    /** Bring an archived user back. They sign in with their existing PIN / password. */
    public function restore(User $user): void
    {
        if (! $user->isArchived()) {
            throw new ApiException('NOT_ARCHIVED', 'This user is not archived.', 409);
        }

        $user->restore();
        $user->forceFill(['deleted_by' => null])->save();
    }

    private function endSessions(User $user, string $reason): void
    {
        $this->tokens->revokeAll($user);
        SessionRevoked::dispatch($user->id, $reason);
    }
}
