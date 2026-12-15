<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\MembershipTransaction;
use App\Models\User;
use App\Services\MembershipPointReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MembershipPointReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_classifies_ledger_gaps_and_missing_invoice_earn_without_writing(): void
    {
        $matched = User::factory()->create(['role' => 'customer', 'points' => 10]);
        $positive = User::factory()->create(['role' => 'customer', 'points' => 20]);
        $negative = User::factory()->create(['role' => 'customer', 'points' => 3]);
        $deleted = User::factory()->create(['role' => 'customer', 'points' => 5]);
        $deleted->delete();
        User::factory()->create(['role' => 'admin', 'points' => 99]);

        $linkedInvoice = Invoice::create(['user_id' => $matched->id,
            'invoice_code' => 'MEM-AUDIT-LINKED', 'total_amount' => 10000, 'points_earned' => 10]);
        Invoice::create(['user_id' => $positive->id,
            'invoice_code' => 'MEM-AUDIT-MISSING', 'total_amount' => 4000, 'points_earned' => 4]);
        Invoice::create(['user_id' => null,
            'invoice_code' => 'MEM-AUDIT-OWNERLESS', 'total_amount' => 3000, 'points_earned' => 3]);
        MembershipTransaction::create(['user_id' => $matched->id,
            'invoice_id' => $linkedInvoice->id, 'points' => 10,
            'balance_after' => 10, 'description' => 'Mua vé']);
        MembershipTransaction::create(['user_id' => $positive->id,
            'points' => 5, 'balance_after' => 20, 'description' => 'Điều chỉnh cũ']);
        MembershipTransaction::create(['user_id' => $negative->id,
            'points' => 7, 'balance_after' => 3, 'description' => 'Lịch sử thiếu']);

        $before = [DB::table('users')->count(), DB::table('invoices')->count(),
            DB::table('membership_transactions')->count(), DB::transactionLevel()];

        $report = app(MembershipPointReconciliationService::class)->report();

        $this->assertSame('sqlite', $report['driver']);
        $this->assertSame(4, $report['totals']['customer_count']);
        $this->assertSame(38, $report['totals']['available_points']);
        $this->assertSame(22, $report['totals']['ledger_net_points']);
        $this->assertSame(20, $report['issues']['positive_gap']['points']);
        $this->assertSame(2, $report['issues']['positive_gap']['count']);
        $this->assertSame(4, $report['issues']['negative_gap']['points']);
        $this->assertSame(1, $report['issues']['negative_gap']['count']);
        $this->assertSame(2, $report['issues']['earned_invoice_without_ledger']['count']);
        $this->assertSame(7, $report['issues']['earned_invoice_without_ledger']['points']);
        $this->assertContains(null,
            array_column($report['issues']['earned_invoice_without_ledger']['examples'], 'user_id'));
        $this->assertContains($deleted->id,
            array_column($report['issues']['positive_gap']['examples'], 'user_id'));
        $this->assertSame($before, [DB::table('users')->count(), DB::table('invoices')->count(),
            DB::table('membership_transactions')->count(), DB::transactionLevel()]);

        $this->assertSame(0, Artisan::call('membership:audit-points', ['--json' => true]));
        $commandReport = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($report, $commandReport);
        $this->assertSame($before, [DB::table('users')->count(), DB::table('invoices')->count(),
            DB::table('membership_transactions')->count(), DB::transactionLevel()]);
    }

    public function test_audit_uses_bounded_ledger_queries_across_member_pages(): void
    {
        $stamp = now();
        $rows = [];
        for ($number = 1; $number <= 501; $number++) {
            $rows[] = ['name' => 'Audit member '.$number,
                'email' => 'audit-member-'.$number.'@example.test',
                'password' => 'test-only', 'role' => 'customer',
                'points' => $number === 501 ? 9 : 0,
                'created_at' => $stamp, 'updated_at' => $stamp];
        }
        foreach (array_chunk($rows, 100) as $batch) {
            DB::table('users')->insert($batch);
        }
        $lastMemberId = DB::table('users')->where('email', 'audit-member-501@example.test')->value('id');
        MembershipTransaction::create(['user_id' => $lastMemberId,
            'points' => 9, 'balance_after' => 9, 'description' => 'Test trang thứ hai']);

        $ledgerQueries = [];
        DB::listen(function ($query) use (&$ledgerQueries): void {
            if (str_contains(strtolower($query->sql), 'sum(points)')
                && str_contains($query->sql, 'membership_transactions')) {
                $ledgerQueries[] = $query->bindings;
            }
        });

        $report = app(MembershipPointReconciliationService::class)->report();

        $this->assertSame(501, $report['totals']['customer_count']);
        $this->assertSame(9, $report['totals']['available_points']);
        $this->assertSame(9, $report['totals']['ledger_net_points']);
        $this->assertSame(0, $report['issues']['positive_gap']['count']);
        $this->assertSame(0, $report['issues']['negative_gap']['count']);
        $this->assertCount(2, $ledgerQueries);
        $this->assertCount(500, $ledgerQueries[0]);
        $this->assertCount(1, $ledgerQueries[1]);
    }
}
