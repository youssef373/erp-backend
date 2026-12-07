<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the append-only audit trail of document state changes.
 *
 * Database triggers refuse every UPDATE and DELETE on the table, so history
 * cannot be rewritten even outside the application. On MySQL with binary
 * logging, creating the triggers needs SUPER or log_bin_trust_function_creators=1;
 * without it this migration fails loudly instead of skipping the triggers.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('document_audit_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('auditable_type');
            $table->unsignedBigInteger('auditable_id');
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->timestamp('created_at')->nullable();

            $table->index(['auditable_type', 'auditable_id', 'id']);
        });

        foreach ($this->triggerStatements() as $statement) {
            DB::unprepared($statement);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS document_audit_entries_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS document_audit_entries_no_delete');

        Schema::dropIfExists('document_audit_entries');
    }

    /**
     * The driver-specific statements that make the table append-only.
     *
     * @return list<string>
     *
     * @throws RuntimeException When the database driver has no trigger syntax defined here.
     */
    private function triggerStatements(): array
    {
        $message = 'document_audit_entries is append-only';

        return match (DB::getDriverName()) {
            'sqlite' => [
                "CREATE TRIGGER document_audit_entries_no_update BEFORE UPDATE ON document_audit_entries BEGIN SELECT RAISE(ABORT, '{$message}'); END",
                "CREATE TRIGGER document_audit_entries_no_delete BEFORE DELETE ON document_audit_entries BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            ],
            'mysql', 'mariadb' => [
                "CREATE TRIGGER document_audit_entries_no_update BEFORE UPDATE ON document_audit_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'",
                "CREATE TRIGGER document_audit_entries_no_delete BEFORE DELETE ON document_audit_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'",
            ],
            default => throw new RuntimeException('No append-only triggers defined for the '.DB::getDriverName().' driver.'),
        };
    }
};
