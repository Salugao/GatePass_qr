<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SecurityPersonnelSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $personnel = [
            ['name' => 'Arramei Demida', 'password' => 'security12026'],
            ['name' => 'Jinggo Caliso', 'password' => 'security22026'],
            ['name' => 'Dennis Salazar', 'password' => 'security32026'],
            ['name' => 'Irnel Gonzaga', 'password' => 'security42026'],
            ['name' => 'Sandy Solidarios', 'password' => 'security52026'],
        ];

        foreach ($personnel as $index => $guard) {
            $email = 'security.'.Str::slug($guard['name']).'@gatepassqr.local';
            $user = User::query()->firstOrNew(['email' => $email]);
            $isNewUser = ! $user->exists;
            $user->fill([
                'name' => $guard['name'],
                'role' => UserRole::Security->value,
                'department' => 'Campus Security',
                'id_number' => 'SEC-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'is_active' => true,
                'must_change_password' => false,
            ]);

            if ($isNewUser) {
                $user->password = Hash::make($guard['password']);
            }

            $user->save();
        }
    }
}
