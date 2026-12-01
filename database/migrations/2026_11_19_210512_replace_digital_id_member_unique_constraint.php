<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digital_ids', function (Blueprint $table): void {
            $table->index('member_id', 'digital_ids_member_id_index');
        });

        Schema::table('digital_ids', function (Blueprint $table): void {
            $table->dropUnique('digital_ids_member_id_unique');
        });

        $this->backfillInstitutionalMembers();

        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['sqlite', 'pgsql'], true)) {
            DB::statement("CREATE UNIQUE INDEX digital_ids_one_active_per_member ON digital_ids(member_id) WHERE status = 'active' AND member_id IS NOT NULL");

            return;
        }

        if ($driver === 'mysql') {
            Schema::create('active_digital_id_members', function (Blueprint $table): void {
                $table->foreignId('member_id')->primary()->constrained()->cascadeOnDelete();
                $table->foreignId('digital_id_id')->unique()->constrained('digital_ids')->cascadeOnDelete();
            });

            DB::unprepared('CREATE TRIGGER digital_ids_active_member_insert AFTER INSERT ON digital_ids FOR EACH ROW BEGIN IF NEW.status = \'active\' AND NEW.member_id IS NOT NULL THEN INSERT INTO active_digital_id_members (member_id, digital_id_id) VALUES (NEW.member_id, NEW.id); END IF; END');
            DB::unprepared('CREATE TRIGGER digital_ids_active_member_update AFTER UPDATE ON digital_ids FOR EACH ROW BEGIN DELETE FROM active_digital_id_members WHERE digital_id_id = OLD.id; IF NEW.status = \'active\' AND NEW.member_id IS NOT NULL THEN INSERT INTO active_digital_id_members (member_id, digital_id_id) VALUES (NEW.member_id, NEW.id); END IF; END');
            DB::statement("INSERT INTO active_digital_id_members (member_id, digital_id_id) SELECT member_id, id FROM digital_ids WHERE status = 'active' AND member_id IS NOT NULL");

            return;
        }

        throw new RuntimeException("The {$driver} database driver cannot enforce one active Digital ID per member.");
    }

    public function down(): void
    {
        $duplicatesExist = DB::table('digital_ids')
            ->whereNotNull('member_id')
            ->select('member_id')
            ->groupBy('member_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicatesExist) {
            throw new RuntimeException('Cannot restore the previous Digital ID constraint while historical IDs exist for a member.');
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS digital_ids_active_member_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS digital_ids_active_member_update');
            Schema::dropIfExists('active_digital_id_members');
        } else {
            DB::statement('DROP INDEX digital_ids_one_active_per_member');
        }

        Schema::table('digital_ids', function (Blueprint $table): void {
            $table->unique('member_id');
        });

        Schema::table('digital_ids', function (Blueprint $table): void {
            $table->dropIndex('digital_ids_member_id_index');
        });
    }

    private function backfillInstitutionalMembers(): void
    {
        $users = DB::table('users')
            ->whereIn('role', ['student', 'faculty', 'staff'])
            ->whereNotNull('id_number')
            ->orderBy('id')
            ->get(['id', 'id_number', 'name', 'role', 'department']);

        foreach ($users as $user) {
            $memberId = DB::table('members')
                ->where('institutional_id', $user->id_number)
                ->value('id');

            if ($memberId === null) {
                $memberId = DB::table('members')->insertGetId([
                    'type' => $user->role,
                    'institutional_id' => $user->id_number,
                    'name' => $user->name,
                    'department' => $user->department,
                    'enrollment_status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('digital_ids')
                ->where('user_id', $user->id)
                ->whereNull('member_id')
                ->update(['member_id' => $memberId]);
        }
    }
};
