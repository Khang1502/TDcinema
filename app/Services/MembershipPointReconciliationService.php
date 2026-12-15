<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class MembershipPointReconciliationService
{
    private const EXAMPLE_LIMIT = 100;

    public function report(): array
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $isolation = DB::selectOne("SHOW SESSION VARIABLES LIKE 'transaction_isolation'")
                ?? DB::selectOne("SHOW SESSION VARIABLES LIKE 'tx_isolation'");
            $level = strtoupper(str_replace('_', '-', (string) ($isolation->Value ?? '')));
            if (! in_array($level, ['REPEATABLE-READ', 'SERIALIZABLE'], true)) {
                throw new RuntimeException('Đối soát Stars cần snapshot REPEATABLE READ hoặc SERIALIZABLE.');
            }
        }

        return DB::transaction(fn () => $this->buildReport());
    }

    private function buildReport(): array
    {
        foreach (['users', 'membership_transactions', 'invoices'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Thiếu bảng {$table}; cần đối chiếu migration trước khi kiểm Stars.");
            }
        }
        foreach (['users.points', 'membership_transactions.points',
            'membership_transactions.user_id', 'membership_transactions.invoice_id',
            'invoices.points_earned', 'invoices.user_id'] as $column) {
            [$table, $name] = explode('.', $column);
            if (! Schema::hasColumn($table, $name)) {
                throw new RuntimeException("Thiếu {$column}; cần đối chiếu migration trước khi kiểm Stars.");
            }
        }
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $engines = DB::table('information_schema.tables')
                ->where('table_schema', DB::getDatabaseName())
                ->whereIn('table_name', ['users', 'membership_transactions', 'invoices'])
                ->selectRaw('TABLE_NAME AS audit_table, ENGINE AS audit_engine')->get()
                ->mapWithKeys(fn ($row) => [$row->audit_table => $row->audit_engine]);
            foreach (['users', 'membership_transactions', 'invoices'] as $table) {
                if (strtolower((string) ($engines[$table] ?? '')) !== 'innodb') {
                    throw new RuntimeException("Bảng {$table} không dùng InnoDB; không thể đối soát Stars theo một snapshot nhất quán.");
                }
            }
        }

        $totals = ['customer_count' => 0, 'available_points' => 0,
            'ledger_net_points' => 0, 'point_debt' => 0];
        $issues = [
            'positive_gap' => ['count' => 0, 'points' => 0, 'examples' => []],
            'negative_gap' => ['count' => 0, 'points' => 0, 'examples' => []],
            'earned_invoice_without_ledger' => ['count' => 0, 'points' => 0, 'examples' => []],
        ];

        $members = DB::table('users as members')
            ->where('members.role', 'customer')
            ->select('members.id as id', 'members.points');
        if (Schema::hasColumn('users', 'points_debt')) {
            $members->addSelect('members.points_debt');
        } else {
            $members->selectRaw('0 AS points_debt');
        }
        $members->chunkById(500, function ($rows) use (&$totals, &$issues): void {
            $ledgerByMember = DB::table('membership_transactions')
                ->whereIn('user_id', $rows->pluck('id')->all())
                ->select('user_id')->selectRaw('SUM(points) AS ledger_net')
                ->groupBy('user_id')->pluck('ledger_net', 'user_id');
            foreach ($rows as $member) {
                $balance = (int) $member->points;
                $net = (int) ($ledgerByMember[$member->id] ?? 0);
                $gap = $balance - $net;
                $totals['customer_count']++;
                $totals['available_points'] += $balance;
                $totals['ledger_net_points'] += $net;
                $totals['point_debt'] += (int) $member->points_debt;
                if ($gap === 0) {
                    continue;
                }

                $name = $gap > 0 ? 'positive_gap' : 'negative_gap';
                $issues[$name]['count']++;
                $issues[$name]['points'] += abs($gap);
                if (count($issues[$name]['examples']) < self::EXAMPLE_LIMIT) {
                    $issues[$name]['examples'][] = [
                        'user_id' => (int) $member->id,
                        'available_points' => $balance,
                        'ledger_net_points' => $net,
                        'gap_points' => $gap,
                    ];
                }
            }
        }, 'members.id', 'id');

        DB::table('invoices as invoices')
            ->where('invoices.points_earned', '>', 0)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('membership_transactions as ledger')
                ->whereColumn('ledger.invoice_id', 'invoices.id'))
            ->select('invoices.id as id', 'invoices.user_id', 'invoices.points_earned')
            ->chunkById(500, function ($rows) use (&$issues): void {
                foreach ($rows as $invoice) {
                    $issue = &$issues['earned_invoice_without_ledger'];
                    $issue['count']++;
                    $issue['points'] += (int) $invoice->points_earned;
                    if (count($issue['examples']) < self::EXAMPLE_LIMIT) {
                        $issue['examples'][] = ['invoice_id' => (int) $invoice->id,
                            'user_id' => $invoice->user_id === null ? null : (int) $invoice->user_id,
                            'points_earned' => (int) $invoice->points_earned];
                    }
                    unset($issue);
                }
            }, 'invoices.id', 'id');

        return ['driver' => DB::getDriverName(), 'database' => DB::getDatabaseName(),
            'totals' => $totals, 'issues' => $issues];
    }
}
