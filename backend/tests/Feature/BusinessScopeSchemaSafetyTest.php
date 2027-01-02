<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Verifies the centralized schema-safe business isolation mechanism.
 *
 * The single enforcement point is Setting::activeBusinessScope(). It must:
 *   1. Apply the (business_type = ? OR business_type IS NULL) constraint ONLY
 *      when the target table actually has a business_type column.
 *   2. Emit NO business constraint for a shared table without the column
 *      (branches) — so a query can never crash with "Unknown column
 *      'business_type'".
 *   3. Apply the full constraint once the column exists (post-migration), so
 *      isolation is NOT disabled globally.
 *
 * On a fully-migrated test DB the additive tagging migrations HAVE run, so
 * customers/products/suppliers/users all carry business_type; branches is the
 * canonical genuinely-shared table that never has it.
 */
class BusinessScopeSchemaSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_scope_applies_constraint_when_column_exists(): void
    {
        Setting::set('business_type', 'retail');

        $this->assertTrue(Schema::hasColumn('customers', 'business_type'));

        $query = DB::table('customers')->where(Setting::activeBusinessScope());
        $sql = $query->toSql();

        $this->assertStringContainsString('business_type', $sql);
        $this->assertStringContainsString('is null', strtolower($sql));
        // The active type is a bound parameter, not inlined into SQL text.
        $this->assertContains('retail', $query->getBindings());
    }

    public function test_scope_applies_constraint_on_suppliers_post_migration(): void
    {
        Setting::set('business_type', 'wholesale');

        $this->assertTrue(Schema::hasColumn('suppliers', 'business_type'));

        $query = DB::table('suppliers')->where(Setting::activeBusinessScope());
        $sql = $query->toSql();

        $this->assertStringContainsString('business_type', $sql);
        $this->assertContains('wholesale', $query->getBindings());
    }

    public function test_scope_skips_constraint_for_shared_table_without_column(): void
    {
        Setting::set('business_type', 'retail');

        // branches is a genuinely shared table with NO business_type column —
        // the scope must not reference the column or the query would crash.
        $this->assertFalse(Schema::hasColumn('branches', 'business_type'));

        $query = DB::table('branches')->where(Setting::activeBusinessScope());
        $sql = $query->toSql();

        $this->assertStringNotContainsString('business_type', $sql);
        // No constraint added at all.
        $this->assertSame([], $query->getBindings());
    }

    public function test_scope_does_not_crash_for_joined_query(): void
    {
        Setting::set('business_type', 'retail');

        // A query that joins two business-tagged tables must still build and
        // apply the scope against the primary table.
        $query = DB::table('pos_orders')
            ->join('customers', 'customers.id', '=', 'pos_orders.customer_id')
            ->where(Setting::activeBusinessScope());
        $sql = $query->toSql();

        $this->assertIsString($sql);
        $this->assertNotEmpty($sql);
        $this->assertStringContainsString('business_type', $sql);
    }

    public function test_scope_handles_aliased_table(): void
    {
        Setting::set('business_type', 'retail');

        // The alias is resolved back to the real table for schema detection.
        $query = DB::table('products as p')->where(Setting::activeBusinessScope());
        $sql = $query->toSql();

        $this->assertStringContainsString('business_type', $sql);
    }

    public function test_scope_never_crashes_on_unknown_table(): void
    {
        Setting::set('business_type', 'retail');

        // A hypothetical table that does not exist / has no column: the guard
        // must degrade to no constraint rather than throw "Unknown column".
        $query = DB::table('branch_stock')->where(Setting::activeBusinessScope());
        $sql = $query->toSql();

        $this->assertStringNotContainsString('business_type', $sql);
    }
}
