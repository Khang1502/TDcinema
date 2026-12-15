<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\TicketExpiryService;
use App\Services\OrderBackfillService;
use App\Services\DataReconciliationService;
use App\Services\MembershipPointReconciliationService;
use App\Services\VnPayReconciliationService;
use App\Models\PaymentAttempt;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('tickets:expire', function () {
    $count = app(TicketExpiryService::class)->expireOverdue();
    $this->info("Đã chuyển {$count} vé quá hạn vào mục đã hủy.");
})->purpose('Hủy các vé chưa check-in sau khi suất chiếu kết thúc');

Schedule::command('tickets:expire')->everyMinute()->withoutOverlapping();

Artisan::command('cinema:backfill-orders {--dry-run : Chỉ kiểm đếm, không ghi dữ liệu}', function (OrderBackfillService $backfill) {
    $result = $backfill->run((bool) $this->option('dry-run'));
    foreach ($result as $label => $value) {
        $this->line("{$label}: {$value}");
    }
})->purpose('Liên kết dữ liệu vé và bắp nước cũ vào một đơn hàng chung, có chế độ kiểm tra trước');

Artisan::command('cinema:reconcile {--json : Xuất báo cáo JSON để so sánh giữa các database}', function (DataReconciliationService $reconciliation) {
    $report = $reconciliation->report();
    if ($this->option('json')) {
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return;
    }

    $this->info('Báo cáo đối soát chỉ đọc — không sửa dữ liệu.');
    $this->table(['Bảng', 'Số dòng'], collect($report['counts'])->map(fn ($count, $table) => [$table, $count])->values()->all());
    $this->line('Payment đã thu: '.$report['amounts']['paid_total'].' đ');
    $this->line('Tổng invoice: '.$report['amounts']['invoice_total'].' đ');
    foreach ($report['issues'] as $name => $details) {
        $count = is_array($details) && isset($details['count']) ? $details['count'] : count($details);
        if ($count > 0) {
            $this->warn("{$name}: {$count}");
        }
    }
})->purpose('Đối soát chỉ đọc tiền đã thu, invoice, order và tham chiếu lịch sử');

Artisan::command('membership:audit-points {--json : Xuất báo cáo JSON chỉ đọc}', function (MembershipPointReconciliationService $audit) {
    $report = $audit->report();
    if ($this->option('json')) {
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return;
    }

    $this->info('Đối soát Stars chỉ đọc; chênh lệch lịch sử cần kiểm chứng từ trước khi tạo lô điểm.');
    $this->table(['Chỉ số', 'Giá trị'], collect($report['totals'])
        ->map(fn ($value, $name) => [$name, $value])->values()->all());
    $this->table(['Nhóm cần đối chiếu', 'Tài khoản/hóa đơn', 'Stars'], collect($report['issues'])
        ->map(fn ($issue, $name) => [$name, $issue['count'], $issue['points']])->values()->all());
})->purpose('Đối soát chỉ đọc số dư Stars với ledger và hóa đơn, không tự gán lịch sử');

Artisan::command('cinema:reconcile-vnpay {--run : Gọi QueryDr cho các giao dịch đến hạn} {--limit=25 : Tối đa giao dịch mỗi lần, từ 1 đến 100}', function (VnPayReconciliationService $reconciliation) {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
    if ($limit === false || $limit < 1 || $limit > 100) {
        $this->error('Giới hạn phải từ 1 đến 100.');

        return 1;
    }
    $candidates = PaymentAttempt::where('method', 'vnpay')
        ->where(function ($query) {
            $query->where('status', 'verified')
                ->orWhere(function ($query) {
                    $query->where(function ($query) {
                        $query->whereIn('status', ['pending', 'superseded', 'failed'])
                            ->orWhere(function ($query) {
                                $query->where('status', 'refund_required')
                                    ->whereNull('provider_transaction_id');
                            });
                    })
                        ->where('query_attempts', '<', 3)
                        ->where(function ($query) {
                            $query->where(function ($query) {
                                $query->whereNull('last_query_at')
                                    ->where('created_at', '<=', now()->subMinutes(2));
                            })->orWhere(function ($query) {
                                $query->where('query_attempts', 1)
                                    ->where('last_query_at', '<=', now()->subMinutes(5));
                            })->orWhere(function ($query) {
                                $query->where('query_attempts', 2)
                                    ->where('last_query_at', '<=', now()->subMinutes(15));
                            });
                        });
                });
        })->orderBy('id')->limit($limit)->pluck('id');
    $this->info('Giao dịch đến hạn: '.$candidates->count());
    $manualReview = PaymentAttempt::where('method', 'vnpay')
        ->where(function ($query) {
            $query->whereIn('status', ['pending', 'superseded', 'failed'])
                ->orWhere(function ($query) {
                    $query->where('status', 'refund_required')
                        ->whereNull('provider_transaction_id');
                });
        })
        ->where('query_attempts', '>=', 3)->count();
    $refundRequired = PaymentAttempt::where('method', 'vnpay')
        ->where('status', 'refund_required')->count();
    $this->line('Cần đối soát thủ công: '.$manualReview.'; cần xử lý hoàn: '.$refundRequired);
    if (! $this->option('run')) {
        $this->line('Chỉ đọc. Dùng --run để truy vấn VNPay với cấu hình merchant hợp lệ.');

        return 0;
    }

    $errors = 0;
    foreach ($candidates as $id) {
        try {
            $this->line('#'.$id.': '.$reconciliation->reconcile((int) $id));
        } catch (\Throwable $exception) {
            report($exception);
            $this->warn('#'.$id.': lỗi tra cứu, sẽ thử lại theo giới hạn hoặc cần đối soát thủ công.');
            $errors++;
        }
    }

    return $errors > 0 ? 1 : 0;
})->purpose('Tra cứu trạng thái thanh toán VNPay đến hạn; mặc định chỉ đọc');

Schedule::command('cinema:reconcile-vnpay --run --limit=25')
    ->everyFiveMinutes()->withoutOverlapping()
    ->when(fn () => (bool) config('payments.vnpay.reconcile_enabled', false));
