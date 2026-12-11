<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->string('source', 20)->index();
            $table->string('event', 60)->index();
            $table->nullableMorphs('auditable');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->json('meta')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        // Append-only at the database level: no UPDATE, no DELETE.
        match (DB::getDriverName()) {
            'sqlite' => $this->sqliteTriggers(),
            'mysql', 'mariadb' => $this->mysqlTriggers(),
            'pgsql' => $this->pgsqlTriggers(),
            default => null,
        };
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS audit_logs_append_only() CASCADE');
        }

        Schema::dropIfExists('audit_logs');
    }

    private function sqliteTriggers(): void
    {
        foreach (['UPDATE', 'DELETE'] as $action) {
            DB::unprepared('CREATE TRIGGER audit_logs_no_'.strtolower($action)." BEFORE {$action} ON audit_logs
                BEGIN SELECT RAISE(ABORT, 'audit_logs is append-only'); END");
        }
    }

    private function mysqlTriggers(): void
    {
        foreach (['UPDATE', 'DELETE'] as $action) {
            DB::unprepared('CREATE TRIGGER audit_logs_no_'.strtolower($action)." BEFORE {$action} ON audit_logs
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'");
        }
    }

    private function pgsqlTriggers(): void
    {
        DB::unprepared("CREATE FUNCTION audit_logs_append_only() RETURNS trigger AS $$
            BEGIN RAISE EXCEPTION 'audit_logs is append-only'; END; $$ LANGUAGE plpgsql");
        DB::unprepared('CREATE TRIGGER audit_logs_no_change BEFORE UPDATE OR DELETE ON audit_logs
            FOR EACH ROW EXECUTE FUNCTION audit_logs_append_only()');
    }
};
