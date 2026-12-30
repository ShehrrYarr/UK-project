<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['staff_notices', 'staff_task_runs', 'staff_task_people', 'staff_tasks', 'announcement_reads', 'announcements', 'leave_requests',
        'attendance_corrections', 'attendance_changes', 'attendance_breaks', 'attendances', 'planned_shifts', 'staff_phones', 'attendance_sites'];

    public function up(): void
    {
        // Where a branch is and which code its QR code and NFC stickers hold.
        Schema::create('attendance_sites', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->char('code', 32)->unique();
            $table->decimal('latitude', 10, 7)->nullable(); // null: the shop's own, from its postcode
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedSmallInteger('radius')->default(150); // metres
            $table->unsignedTinyInteger('late_after')->default(5); // minutes
            $table->timestamps();
            $table->unique('shop_id');
        });

        // The one phone an employee uses, and the one that is waiting to replace it.
        Schema::create('staff_phones', function (Blueprint $table) {
            $this->personOwned($table);
            $table->uuid('uuid')->nullable();
            $table->string('name', 100)->nullable();
            $table->timestamp('since')->nullable();
            $table->uuid('waiting_uuid')->nullable();
            $table->string('waiting_name', 100)->nullable();
            $table->timestamp('waiting_since')->nullable();
            $table->timestamps();
            $table->unique('user_id');
        });

        Schema::create('planned_shifts', function (Blueprint $table) {
            $this->shopOwned($table);
            $this->person($table);
            $table->date('work_date');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('note', 200)->nullable();
            $table->timestamp('published_at')->nullable(); // null: employees do not see it yet
            $table->timestamps();
            $table->index(['shop_id', 'work_date']);
            $table->index(['user_id', 'starts_at']);
        });

        Schema::create('attendances', function (Blueprint $table) {
            $this->shopOwned($table);
            $this->person($table);
            $table->foreignId('planned_shift_id')->nullable()->constrained()->nullOnDelete();
            $table->date('work_date'); // the local day it began
            $table->dateTime('clock_in');
            $table->dateTime('clock_out')->nullable();
            $table->string('in_method', 10); // qr, nfc, manual
            $table->string('out_method', 10)->nullable(); // also auto
            $table->unsignedInteger('in_distance')->nullable(); // metres; the position itself is not kept
            $table->unsignedInteger('out_distance')->nullable();
            $table->uuid('in_phone')->nullable();
            $table->uuid('out_phone')->nullable();
            $table->uuid('in_request')->nullable();
            $table->uuid('out_request')->nullable();
            $table->unsignedSmallInteger('break_minutes')->default(0); // final once it is closed
            $table->unsignedSmallInteger('worked_minutes')->default(0);
            $table->unsignedSmallInteger('late_minutes')->default(0);
            $table->unsignedSmallInteger('early_minutes')->default(0);
            $table->json('flags')->nullable();
            $table->boolean('needs_check')->default(false);
            $table->boolean('is_changed')->default(false);
            $table->string('note', 255)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('reject_reason', 255)->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'work_date']);
            $table->index(['user_id', 'work_date']);
            $table->index(['shop_id', 'needs_check']);
            $table->index(['clock_out', 'clock_in']); // for those nobody closed
            $table->index(['tenant_id', 'in_phone', 'work_date']);
            $table->unique(['user_id', 'in_request']);
            $table->unique(['user_id', 'out_request']);
        });

        Schema::create('attendance_breaks', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->foreignId('attendance_id')->constrained()->cascadeOnDelete();
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->uuid('start_request')->nullable();
            $table->uuid('end_request')->nullable();
            $table->timestamps();
        });

        // Never changed or removed: who altered somebody's hours, and what they were before.
        Schema::create('attendance_changes', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->foreignId('attendance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // null: the system
            $table->string('action', 20);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('attendance_corrections', function (Blueprint $table) {
            $this->shopOwned($table);
            $this->person($table);
            $table->foreignId('attendance_id')->nullable()->constrained()->nullOnDelete(); // null: the whole time is missing
            $table->json('before')->nullable();
            $table->dateTime('clock_in');
            $table->dateTime('clock_out');
            $table->unsignedSmallInteger('break_minutes')->default(0);
            $table->string('reason', 255);
            $this->decided($table);
            $table->index(['shop_id', 'state']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $this->personOwned($table);
            $table->string('type', 10); // holiday, sick, other
            $table->date('from_date');
            $table->date('to_date');
            $table->string('note', 255)->nullable();
            $this->decided($table);
            $table->index(['tenant_id', 'state']);
            $table->index(['user_id', 'from_date']);
        });

        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shop_id')->nullable(); // null: all branches
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('title', 120);
            $table->text('body');
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
            $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
        });

        Schema::create('announcement_reads', function (Blueprint $table) {
            $this->personOwned($table);
            $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['announcement_id', 'user_id']);
        });

        Schema::create('staff_tasks', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('title', 120);
            $table->text('details')->nullable();
            $table->json('lines'); // [{id, text}]
            $table->boolean('for_branch')->default(true); // false: each person in staff_task_people does it
            $table->string('repeats', 10)->default('once'); // once, daily, weekdays
            $table->json('weekdays')->nullable(); // 1 Monday to 7
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->time('due')->nullable();
            $table->boolean('needs_photo')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['shop_id', 'starts_on']);
        });

        Schema::create('staff_task_people', function (Blueprint $table) {
            $this->personOwned($table);
            $table->foreignId('staff_task_id')->constrained()->cascadeOnDelete();
            $table->unique(['staff_task_id', 'user_id']);
        });

        // One row per task, day and person. person_id is 0 for a task the whole branch shares.
        Schema::create('staff_task_runs', function (Blueprint $table) {
            $this->shopOwned($table);
            $table->foreignId('staff_task_id')->constrained()->cascadeOnDelete();
            $this->person($table); // who ticked it last
            $table->unsignedBigInteger('person_id')->default(0);
            $table->date('work_date');
            $table->json('checked');
            $table->string('note', 500)->nullable();
            $table->string('photo_path')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
            $table->unique(['staff_task_id', 'work_date', 'person_id']);
            $table->index('work_date');
        });

        Schema::create('staff_notices', function (Blueprint $table) {
            $this->personOwned($table);
            $table->string('type', 30);
            $table->string('title', 120);
            $table->string('body', 500)->nullable();
            $table->json('target')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });
    }

    private function shopOwned(Blueprint $table): void
    {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->unsignedBigInteger('shop_id');
        $table->foreign(['tenant_id', 'shop_id'])->references(['tenant_id', 'id'])->on('shops')->restrictOnDelete();
    }

    private function personOwned(Blueprint $table): void
    {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $this->person($table);
    }

    private function person(Blueprint $table): void
    {
        $table->unsignedBigInteger('user_id');
        $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
    }

    private function decided(Blueprint $table): void
    {
        $table->string('state', 10)->default('waiting'); // waiting, approved, rejected
        $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamp('decided_at')->nullable();
        $table->string('answer', 255)->nullable();
        $table->timestamps();
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }
};
