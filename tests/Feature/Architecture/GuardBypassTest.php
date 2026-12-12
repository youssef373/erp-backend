<?php

namespace Tests\Feature\Architecture;

use Tests\Support\Architecture\GuardBypassScanner;
use Tests\TestCase;

/**
 * Fails CI when application code bypasses the model events that guard documents and their lines.
 */
class GuardBypassTest extends TestCase
{
    /**
     * Files allowed to bypass the guard, mapped to the reason. Keep empty unless justified.
     *
     * @var array<string, string>
     */
    private const ALLOWED = [];

    /**
     * Without events is flagged.
     */
    public function test_flags_without_events(): void
    {
        $this->assertViolations(1, 'PurchaseOrder::withoutEvents(fn () => $order->save());');
    }

    /**
     * Raw table update on a guarded table is flagged.
     */
    public function test_flags_raw_table_update_on_guarded_table(): void
    {
        $this->assertViolations(1, "DB::table('purchase_orders')->where('id', 1)->update(['status' => 'confirmed']);");
    }

    /**
     * Raw table update on another table is allowed.
     */
    public function test_allows_raw_table_update_on_other_table(): void
    {
        $this->assertViolations(0, "DB::table('stock_levels')->where('id', 1)->update(['quantity' => 5]);");
    }

    /**
     * Raw statement naming a guarded table is flagged.
     */
    public function test_flags_raw_statement_naming_guarded_table(): void
    {
        $this->assertViolations(1, "DB::statement(\"UPDATE purchase_orders SET status = 'confirmed'\");");
    }

    /**
     * Builder update on a guarded model is flagged.
     */
    public function test_flags_builder_update_on_guarded_model(): void
    {
        $this->assertViolations(1, "PurchaseOrder::where('id', 1)->update(['status' => 'confirmed']);");
        $this->assertViolations(1, 'PurchaseOrderLine::query()->whereKey(3)->delete();');
    }

    /**
     * Static insert and upsert are flagged.
     */
    public function test_flags_static_insert_and_upsert(): void
    {
        $this->assertViolations(1, "PurchaseOrder::insert(['status' => 'confirmed']);");
        $this->assertViolations(1, "PurchaseOrder::upsert([['id' => 1, 'status' => 'confirmed']], ['id']);");
    }

    /**
     * Instance update after find is allowed.
     */
    public function test_allows_instance_update_after_find(): void
    {
        $this->assertViolations(0, "PurchaseOrder::findOrFail(1)->update(['notes' => 'ok']);");
    }

    /**
     * Patterns inside comments are ignored.
     */
    public function test_ignores_patterns_inside_comments(): void
    {
        $this->assertViolations(0, "// PurchaseOrder::where('id', 1)->update([]);\n/* DB::table('purchase_orders')->delete(); */");
    }

    /**
     * Discovery finds documents and lines and maps them to their tables.
     */
    public function test_discover_finds_guarded_documents_and_lines(): void
    {
        $scanner = GuardBypassScanner::discover(base_path('tests/Support/Lifecycle'));

        $this->assertCount(1, $scanner->scanSource('x.php', "<?php\nTestDocument::query()->update(['total' => 1]);"));
        $this->assertCount(1, $scanner->scanSource('x.php', "<?php\nDB::table('test_document_lines')->delete();"));
        $this->assertCount(0, $scanner->scanSource('x.php', "<?php\nTestDocumentStatus::from('draft');"));
    }

    /**
     * App directory has no bypasses.
     */
    public function test_app_directory_has_no_bypasses(): void
    {
        $violations = GuardBypassScanner::discover(app_path())->scanDirectory(app_path());

        $unexpected = array_values(array_filter(
            $violations,
            fn (string $violation): bool => ! array_key_exists(strstr($violation, ':', true), self::ALLOWED),
        ));

        $this->assertSame([], $unexpected);
    }

    /**
     * Asserts how many violations the scanner reports for a PHP snippet.
     */
    private function assertViolations(int $expected, string $snippet): void
    {
        $scanner = new GuardBypassScanner([
            'PurchaseOrder' => 'purchase_orders',
            'PurchaseOrderLine' => 'purchase_order_lines',
        ]);

        $violations = $scanner->scanSource('snippet.php', "<?php\n{$snippet}\n");

        $this->assertCount($expected, $violations, implode("\n", $violations));
    }
}
