<?php

namespace Database\Seeders;

use App\Enums\MemberType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Member;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class CampusAccountSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Campus sample accounts may only be seeded in local or testing environments.');
        }

        $accounts = config('campus_accounts.accounts', []);

        foreach ($accounts as $account) {
            if (! is_string($account['password'] ?? null) || $account['password'] === '') {
                throw new RuntimeException('Set all CAMPUS_SEED_PASSWORD_* values in the local environment before seeding.');
            }

            UserRole::tryFrom($account['role'])
                ?? throw new RuntimeException('An account has an unsupported campus role.');
            UserStatus::tryFrom($account['status'])
                ?? throw new RuntimeException('An account has an unsupported campus status.');
        }

        $emails = array_column($accounts, 'email');
        $idNumbers = array_column($accounts, 'id_number');
        $conflictingAccount = User::query()
            ->whereIn('id_number', $idNumbers)
            ->whereNotIn('email', $emails)
            ->first(['email', 'id_number']);

        if ($conflictingAccount) {
            throw new RuntimeException('An institutional ID is already assigned to a different campus account.');
        }

        foreach ($accounts as $accountData) {
            $status = UserStatus::from($accountData['status']);
            $user = User::query()->firstOrNew(['email' => $accountData['email']]);
            $isNewUser = ! $user->exists;
            $user->fill([
                'name' => $accountData['name'],
                'role' => $accountData['role'],
                'status' => $status,
                'is_active' => $status === UserStatus::Active,
                'department' => $accountData['department'],
                'id_number' => $accountData['id_number'],
            ]);

            if ($isNewUser) {
                $user->password = Hash::make($accountData['password']);
                $user->must_change_password = true;
            }

            $user->save();

            if (in_array($accountData['role'], [UserRole::Student->value, UserRole::Faculty->value, UserRole::Staff->value], true)) {
                $member = Member::query()->firstOrNew(['institutional_id' => $accountData['id_number']]);
                $member->fill([
                    'type' => MemberType::from($accountData['role']),
                    'name' => $accountData['name'],
                    'department' => $accountData['department'],
                    'enrollment_status' => $accountData['status'],
                ]);
                $member->save();
            }
        }
    }
}
