<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FoodItem;
use App\Models\CashierShift;
use App\Models\FoodFulfillment;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Support\AssignedCinema;
use App\Support\CounterSaleShift;
use App\Support\FoodComponents;
use App\Support\FoodPickupQr;
use App\Support\MoneyAmount;
use App\Services\InventoryService;
use App\Services\InventoryAvailabilityService;
use App\Services\MembershipService;
use App\Services\PromotionService;
use App\Support\OrderPublicCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CounterFoodOrderController extends Controller
{
    public function index(Request $request)
    {
        $cinemaId = AssignedCinema::id($request->user());
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'view' => ['nullable', 'in:ready,all,history'],
            'channel' => ['nullable', 'in:online,counter_ticket,counter_only'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $filters = [
            'q' => trim($data['q'] ?? ''),
            'view' => $data['view'] ?? 'ready',
            'channel' => $data['channel'] ?? '',
            'from' => $data['from'] ?? '',
            'to' => $data['to'] ?? '',
        ];

        $base = $this->ordersForCinema($cinemaId);
        if ($filters['q'] !== '') {
            $term = $filters['q'];
            $compactCode = OrderPublicCode::compactLookup($term);
            $base->where(function ($query) use ($term, $compactCode) {
                $query->where('pickup_code', 'like', '%'.$term.'%')
                    ->orWhereHas('order', function ($orders) use ($term, $compactCode) {
                        $orders->where('public_code', 'like', '%'.$term.'%')
                            ->orWhere('legacy_food_code', 'like', '%'.$term.'%')
                            ->orWhere('legacy_ticket_code', 'like', '%'.$term.'%');
                        if ($compactCode) $orders->orWhereRaw("REPLACE(public_code, '-', '') = ?", [$compactCode]);
                    })
                    ->orWhereHas('user', fn ($users) => $users->where('name', 'like', '%'.$term.'%')
                        ->orWhere('email', 'like', '%'.$term.'%')
                        ->orWhere('phone', 'like', '%'.$term.'%'))
                    ->orWhereHas('items.foodItem', fn ($items) => $items->where('name', 'like', '%'.$term.'%'))
                    ->orWhereHas('items', fn ($items) => $items->where('product_name', 'like', '%'.$term.'%'))
                    ->orWhereHas('ticket.showtime.movie', fn ($movies) => $movies->where('title', 'like', '%'.$term.'%'));
                if (ctype_digit($term)) $query->orWhereKey((int) $term);
            });
        }
        if ($filters['channel'] === 'online') {
            $base->whereNull('sold_by')->whereNotNull('ticket_id');
        } elseif ($filters['channel'] === 'counter_ticket') {
            $base->whereNotNull('sold_by')->whereNotNull('ticket_id');
        } elseif ($filters['channel'] === 'counter_only') {
            $base->whereNull('ticket_id');
        }
        if ($filters['from']) $base->whereDate('created_at', '>=', $filters['from']);
        if ($filters['to']) $base->whereDate('created_at', '<=', $filters['to']);

        $counts = [
            'all' => (clone $base)->count(),
            'ready' => (clone $base)->readyForPickup()->count(),
            'history' => (clone $base)->where(fn ($query) => $query->whereNotNull('fulfilled_at')->orWhere('status', 'cancelled'))->count(),
            'online' => (clone $base)->whereNull('sold_by')->whereNotNull('ticket_id')->count(),
        ];
        $orders = (clone $base)->with(['order', 'items.foodItem', 'payment', 'paidPayment', 'ticket.paidPayment', 'ticket.showtime.movie', 'ticket.showtime.room.cinema', 'user', 'seller']);
        if ($filters['view'] === 'ready') {
            $orders->readyForPickup();
        } elseif ($filters['view'] === 'history') {
            $orders->where(fn ($query) => $query->whereNotNull('fulfilled_at')->orWhere('status', 'cancelled'));
        }
        return view('admin.food-orders.index', [
            'orders' => $orders->orderByDesc('created_at')->orderByDesc('id')->paginate(15)->withQueryString(),
            'counts' => $counts,
            'filters' => $filters,
            'saleProducts' => $request->user()->hasAdminPermission('foods.manage')
                ? FoodItem::orderBy('name')->get()
                : collect(),
        ]);
    }

    /** Read a printed pickup code or scanned QR without changing fulfillment state. */
    public function lookup(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:128']]);
        $code = trim($data['code']);
        $compact = OrderPublicCode::compactLookup($code);
        $canonical = $compact
            ? 'TD-'.substr($compact, 2, 4).'-'.substr($compact, 6, 4).'-'.substr($compact, 10, 4)
            : null;
        $matches = $this->ordersForCinema(AssignedCinema::id($request->user()))
            ->where(function ($query) use ($code, $canonical) {
                $query->where('pickup_code', $code)
                    ->orWhereHas('order', function ($orders) use ($code, $canonical) {
                        $orders->where('legacy_food_code', $code)->orWhere('qr_token', $code);
                        if ($canonical) $orders->orWhere('public_code', $canonical);
                    });
                if (ctype_digit($code)) $query->orWhereKey((int) $code);
            })
            ->orderBy('id')->limit(2)->get(['id']);

        if ($matches->isEmpty()) {
            throw ValidationException::withMessages(['code' => 'Không tìm thấy đơn bắp nước phù hợp tại rạp này. Vui lòng kiểm tra lại mã.']);
        }
        if ($matches->count() > 1) {
            throw ValidationException::withMessages(['code' => 'Mã trùng nhiều đơn bắp nước. Vui lòng tra cứu đơn cụ thể trước khi giao.']);
        }

        return redirect()->to(route('admin.food-orders.show', $matches->first()->id).'#food-items-title');
    }

    private function ordersForCinema(?int $cinemaId)
    {
        return FoodOrder::query()->when($cinemaId, function ($base) use ($cinemaId) {
            $base->where(function ($query) use ($cinemaId) {
                $query->whereHas('order', fn ($orders) => $orders->where('cinema_id', $cinemaId))
                    ->orWhere(function ($legacy) use ($cinemaId) {
                        $legacy->whereNull('order_id')->where(function ($origin) use ($cinemaId) {
                            $origin->whereHas('ticket.showtime.room', fn ($rooms) => $rooms->where('cinema_id', $cinemaId))
                                ->orWhere(function ($standalone) use ($cinemaId) {
                                    $standalone->whereNull('ticket_id')
                                        ->whereHas('seller', fn ($sellers) => $sellers->where('cinema_id', $cinemaId));
                                });
                        });
                    });
            });
        });
    }

    public function create(Request $request)
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        $activeShift = CounterSaleShift::active($request);
        $hasShiftAtPreviousCinema = $assignedCinemaId !== null && ! $activeShift
            && CashierShift::where('cashier_id', $request->user()->id)->where('active_claim', 1)->exists();
        $products = FoodItem::when(! $request->user()->hasAdminPermission('foods.manage'), fn ($query) => $query->where('is_hidden', false))
            ->orderBy('name')->get();
        $foodStockLimits = app(InventoryAvailabilityService::class)
            ->limitsForCinema((int) ($activeShift?->cinema_id ?? $assignedCinemaId ?? 0), $products->pluck('id'));
        return view('admin.food-orders.create', [
            'products' => $products,
            'foodStockLimits' => $foodStockLimits,
            'saleToken' => old('sale_token', (string) Str::uuid()),
            'activeShift' => $activeShift,
            'operatingShiftId' => $request->filled('shift_id') ? $activeShift?->id : null,
            'hasShiftAtPreviousCinema' => $hasShiftAtPreviousCinema,
            'cashMethod' => PaymentMethod::where('code', 'cash')->where('is_enabled', true)->first(),
            'transferMethod' => PaymentMethod::where('code', 'bank_transfer')->first(),
        ]);
    }

    public function store(Request $request, MembershipService $membership, PromotionService $promotions)
    {
        $cinemaId = AssignedCinema::id($request->user());
        $request->merge(['payment_method' => $request->input('payment_method') ?: 'cash']);
        if ($request->input('customer_type') !== 'member') {
            $request->merge(['user_id' => null, 'promo_code' => null]);
        }
        $maxFoodQuantity = (int) config('booking_limits.quantity_per_food_item');
        $data = $request->validate([
            'sale_token' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['nullable', 'integer', 'min:0', 'max:'.$maxFoodQuantity],
            'customer_type' => ['nullable', 'in:guest,member'],
            'user_id' => ['nullable', 'required_if:customer_type,member', 'exists:users,id'],
            'promo_code' => ['nullable', 'string', 'max:50'],
            'quoted_amount' => ['nullable', 'integer', 'min:0', 'max:999999999'],
            'payment_method' => ['required', 'in:cash,bank_transfer'],
            'cash_received' => ['required_if:payment_method,cash', 'nullable', 'integer', 'min:0', 'max:999999999'],
            'transfer_amount' => ['nullable', 'integer', 'min:0', 'max:999999999'],
            'transfer_confirmed' => ['nullable', 'in:1'],
            'transfer_bank_bin' => ['nullable', 'digits:6'],
            'transfer_bank_account' => ['nullable', 'string', 'max:19'],
        ], [
            'items.*.max' => 'Mỗi combo hoặc sản phẩm chỉ được chọn tối đa '.$maxFoodQuantity.' phần.',
        ]);
        $quantities = collect($data['items'])->filter(fn ($quantity) => (int) $quantity > 0);
        if ($quantities->isEmpty()) throw ValidationException::withMessages(['items' => 'Chọn ít nhất một sản phẩm.']);
        $orderId = DB::transaction(function () use ($data, $quantities, $request, $membership, $promotions) {
            $existing = FoodOrder::where('sale_token', $data['sale_token'])->first();
            if ($existing) {
                AssignedCinema::foodOrder($request->user(), $existing);
                return $existing->id;
            }
            $shift = CounterSaleShift::active($request, lock: true);
            if (! $shift) throw ValidationException::withMessages(['shift' => 'Mở ca thu ngân trước khi bán bắp nước.']);
            $customer = ($data['customer_type'] ?? 'guest') === 'member'
                ? User::whereKey($data['user_id'])->where('role', 'customer')
                    ->where('status', 'active')->where('is_active', true)->lockForUpdate()->first()
                : null;
            if (($data['customer_type'] ?? 'guest') === 'member' && ! $customer) {
                throw ValidationException::withMessages(['user_id' => 'Chỉ có thể chọn tài khoản khách hàng đang hoạt động.']);
            }
            if (! empty($data['promo_code']) && ! $customer && ($data['customer_type'] ?? 'guest') === 'member') {
                throw ValidationException::withMessages(['promo_code' => 'Chọn thành viên trước khi áp dụng khuyến mãi.']);
            }
            $products = FoodItem::whereIn('id', $quantities->keys())->where('status', 'available')->where('is_hidden', false)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($products->count() !== $quantities->count()) throw ValidationException::withMessages(['items' => 'Có sản phẩm đã ngừng bán. Vui lòng tải lại trang.']);
            $totalCents = $quantities->reduce(fn (int $sum, $quantity, $id) =>
                $sum + MoneyAmount::toCents((string) $products[$id]->price) * (int) $quantity, 0);
            $promotion = $customer && ! empty($data['promo_code'])
                ? $promotions->findAvailableForUser($data['promo_code'], $customer, true, cinemaId: $shift->cinema_id)
                : null;
            $quote = $promotions->quote($promotion, $customer, 0, $totalCents / 100, $shift->cinema_id);
            $dueCents = $quote['amount_due'] === 0 ? 0 : max(0, $totalCents - $quote['total_discount'] * 100);
            if (isset($data['quoted_amount']) && (int) $data['quoted_amount'] !== (int) round($dueCents / 100)) {
                throw ValidationException::withMessages(['quoted_amount' => 'Giá hoặc ưu đãi đã thay đổi. Kiểm tra lại giỏ trước khi thu tiền.']);
            }
            $recordedMethod = $dueCents === 0 ? 'complimentary' : $data['payment_method'];
            if ($dueCents === 0 && $data['payment_method'] === 'bank_transfer' && (int) ($data['transfer_amount'] ?? 0) > 0) {
                throw ValidationException::withMessages(['transfer_amount' => 'Đơn đã giảm về 0 đ. Kiểm tra khoản chuyển trước khi tạo đơn miễn phí.']);
            }
            if ($dueCents === 0 && $data['payment_method'] === 'cash' && (int) ($data['cash_received'] ?? 0) > 0) {
                throw ValidationException::withMessages(['cash_received' => 'Đơn đã giảm về 0 đ. Đối chiếu tiền khách đưa trước khi tạo đơn miễn phí.']);
            }
            if ($recordedMethod === 'cash' && ! PaymentMethod::where('code', 'cash')->where('is_enabled', true)->exists()) {
                return null;
            }
            if ($recordedMethod === 'bank_transfer') {
                $currentTransferMethod = PaymentMethod::where('code', 'bank_transfer')->lockForUpdate()->first();
                if (! $currentTransferMethod?->transferReady()) {
                    throw ValidationException::withMessages(['payment_method' => 'Chuyển khoản chưa được cấu hình hoặc đang tạm dừng.']);
                }
                if (($data['transfer_bank_bin'] ?? null) !== $currentTransferMethod->bank_bin
                    || ($data['transfer_bank_account'] ?? null) !== $currentTransferMethod->bank_account) {
                    $field = ($data['transfer_bank_bin'] ?? null) !== $currentTransferMethod->bank_bin
                        ? 'transfer_bank_bin' : 'transfer_bank_account';
                    throw ValidationException::withMessages([$field => 'Ngân hàng hoặc tài khoản nhận tiền đã thay đổi. Vui lòng tải lại QR và xác nhận chuyển khoản.']);
                }
                if (($data['transfer_confirmed'] ?? null) !== '1') {
                    throw ValidationException::withMessages(['transfer_confirmed' => 'Xác nhận tiền đã về tài khoản trước khi tạo đơn bắp nước.']);
                }
                if ($dueCents % 100 !== 0) {
                    throw ValidationException::withMessages(['transfer_amount' => 'Đơn có giá lẻ dưới 1 đ, chưa thể tạo QR đúng số tiền. Vui lòng chọn tiền mặt.']);
                }
                if ((int) ($data['transfer_amount'] ?? 0) * 100 !== $dueCents) {
                    throw ValidationException::withMessages(['transfer_amount' => 'Số tiền trên QR đã thay đổi. Vui lòng kiểm tra lại và quét mã mới.']);
                }
            }
            if ($recordedMethod === 'cash' && (int) ($data['cash_received'] ?? 0) * 100 < $dueCents) {
                throw ValidationException::withMessages(['cash_received' => 'Tiền khách đưa chưa đủ để thanh toán.']);
            }
            $total = MoneyAmount::fromCents($dueCents);
            $sale = Order::create([
                'idempotency_key' => $data['sale_token'], 'user_id' => $customer?->id,
                'sold_by' => $request->user()->id, 'cinema_id' => $shift->cinema_id,
                'cashier_shift_id' => $shift->id,
                'source' => 'counter', 'status' => 'paid', 'total_amount' => $total,
                'cash_received' => $recordedMethod === 'cash' ? $data['cash_received'] : null,
                'cash_change' => $recordedMethod === 'cash'
                    ? MoneyAmount::fromCents((int) $data['cash_received'] * 100 - $dueCents) : null,
                'paid_at' => now(),
            ]);
            $order = FoodOrder::create(['order_id' => $sale->id, 'user_id' => $customer?->id, 'ticket_id' => null,
                'sold_by' => $request->user()->id, 'sale_token' => $data['sale_token'],
                'total_price' => $total, 'pickup_code' => $sale->qr_token, 'status' => 'completed']);
            $recipeSnapshots = app(InventoryService::class)->consumeForOrder(
                $shift->cinema_id, $sale->id, $quantities->all(), $request->user()->id);
            foreach ($quantities as $id => $quantity) {
                $order->items()->create(['food_item_id' => $id, 'quantity' => (int) $quantity,
                    'price' => MoneyAmount::fromCents(MoneyAmount::toCents((string) $products[$id]->price)),
                    'product_name' => $products[$id]->name, 'components_snapshot' => FoodComponents::snapshot($products[$id]),
                    'recipe_snapshot' => $recipeSnapshots[$id] ?? null,
                    'unit_cost_price' => $products[$id]->cost_price]);
            }
            Payment::create(['order_id' => $sale->id, 'food_order_id' => $order->id, 'amount' => $total,
                'method' => $recordedMethod, 'status' => 'paid', 'paid_at' => now()]);
            $invoice = Invoice::create([
                'order_id' => $sale->id, 'user_id' => $customer?->id, 'ticket_id' => null,
                'promotion_id' => $promotion?->id, 'total_amount' => $total,
                'invoice_code' => 'POS-'.$data['sale_token'],
                'membership_level_name' => $customer ? $membership->levelFor($customer->tierScore())?->name : null,
                'membership_discount' => $quote['member_discount'],
                'promotion_discount_amount' => $quote['promotion_discount'],
                'promotion_stacked' => $promotion?->stack_with_membership,
            ]);
            if ($promotion) $promotions->consume($promotion, $quote['promotion_discount']);
            if ($customer) $membership->award($invoice);
            return $order->id;
        });
        if ($orderId === null) {
            return back()->withInput()->with('error', 'Thanh toán tiền mặt tại quầy đang tạm dừng.');
        }
        return redirect()->route('admin.food-orders.show', $orderId)->with('success', 'Đã xác nhận thanh toán và tạo đơn bắp nước.');
    }

    public function show(Request $request, FoodOrder $foodOrder)
    {
        AssignedCinema::foodOrder($request->user(), $foodOrder);
        return view('admin.food-orders.show', [
            'cashPayoutShiftOpen' => $request->user()->role === 'staff'
                && CashierShift::where('cashier_id', $request->user()->id)
                    ->where('cinema_id', $request->user()->cinema_id)->where('active_claim', 1)->exists(),
            'order' => $foodOrder->load(['order.invoices.promotion', 'items.foodItem', 'fulfillments.item.foodItem', 'fulfillments.actor',
                'payment', 'paidPayment', 'refundRequests.requester', 'refundRequests.approver',
                'refundRequests.rejecter', 'refundRequests.settler',
                'ticket.paidPayment', 'ticket.showtime.movie', 'ticket.showtime.room.cinema', 'ticket.seat', 'user', 'seller']),
        ]);
    }

    public function receipt(Request $request, FoodOrder $foodOrder)
    {
        AssignedCinema::foodOrder($request->user(), $foodOrder);
        $foodOrder->load(['order.cinema', 'order.invoices.promotion', 'items.foodItem', 'payment', 'paidPayment', 'user', 'seller']);
        abort_unless($foodOrder->canPrintCounterReceipt(), 404);

        $subtotalCents = $foodOrder->items->reduce(fn (int $sum, FoodOrderItem $item) =>
            $sum + MoneyAmount::toCents((string) $item->price) * (int) $item->quantity, 0);

        return view('admin.food-orders.receipt', [
            'foodOrder' => $foodOrder,
            'invoice' => $foodOrder->order?->invoices->first(),
            'subtotalCents' => $subtotalCents,
            'pickupQrUrl' => FoodPickupQr::dataUri($foodOrder->pickupQrCode(), 224),
            'paymentLabel' => PaymentMethod::labels()[$foodOrder->paidPayment->method] ?? $foodOrder->paidPayment->method,
        ]);
    }

    public function fulfill(Request $request, FoodOrder $foodOrder)
    {
        AssignedCinema::foodOrder($request->user(), $foodOrder);
        $updated = DB::transaction(function () use ($foodOrder, $request) {
            $order = FoodOrder::with(['payment', 'paidPayment', 'ticket.paidPayment'])->whereKey($foodOrder->id)->lockForUpdate()->firstOrFail();
            if (! $order->isReadyForPickup()) return false;

            $now = now();
            $items = FoodOrderItem::where('food_order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            foreach ($items as $item) {
                if ($item->components_snapshot) {
                    $components = $item->components_snapshot;
                    foreach ($components as $index => &$component) {
                        $remaining = (int) $item->quantity * (int) $component['quantity'] - (int) $component['fulfilled'];
                        if ($remaining <= 0) continue;
                        $component['fulfilled'] += $remaining;
                        FoodFulfillment::create([
                            'order_id' => $order->order_id, 'food_order_id' => $order->id,
                            'food_order_item_id' => $item->id, 'fulfilled_by' => $request->user()->id,
                            'cinema_id' => $order->order?->cinema_id ?? $request->user()->cinema_id,
                            'quantity' => $remaining, 'mode' => 'all', 'fulfilled_at' => $now,
                            'component_index' => $index, 'component_name' => $component['name'],
                        ]);
                    }
                    unset($component);
                    $item->update(['components_snapshot' => $components, 'fulfilled_quantity' => $item->quantity,
                        'fulfilled_at' => $now]);
                    continue;
                }
                $remaining = $item->remainingQuantity();
                if ($remaining === 0) continue;
                $item->update(['fulfilled_quantity' => $item->quantity, 'fulfilled_at' => $now]);
                FoodFulfillment::create([
                    'order_id' => $order->order_id, 'food_order_id' => $order->id,
                    'food_order_item_id' => $item->id, 'fulfilled_by' => $request->user()->id,
                    'cinema_id' => $order->order?->cinema_id ?? $request->user()->cinema_id,
                    'quantity' => $remaining, 'mode' => 'all', 'fulfilled_at' => $now,
                ]);
            }
            $order->update(['fulfilled_at' => $now]);
            return true;
        });

        return back()->with($updated ? 'success' : 'error', $updated
            ? 'Đã xác nhận giao toàn bộ bắp nước còn lại trong lượt đặt.'
            : 'Đơn đã giao hoặc chưa thanh toán.');
    }

    public function fulfillItem(Request $request, FoodOrder $foodOrder, FoodOrderItem $item)
    {
        AssignedCinema::foodOrder($request->user(), $foodOrder);
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:1']]);
        $updated = DB::transaction(function () use ($foodOrder, $item, $data, $request) {
            $order = FoodOrder::with(['payment', 'paidPayment', 'ticket.paidPayment'])->whereKey($foodOrder->id)->lockForUpdate()->firstOrFail();
            $orderItem = FoodOrderItem::where('food_order_id', $order->id)
                ->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $quantity = (int) $data['quantity'];
            if ($orderItem->components_snapshot || ! $order->isReadyForPickup()
                || $quantity > $orderItem->remainingQuantity()) return false;

            $fulfilled = (int) $orderItem->fulfilled_quantity + $quantity;
            $orderItem->update([
                'fulfilled_quantity' => $fulfilled,
                'fulfilled_at' => $fulfilled === (int) $orderItem->quantity ? now() : null,
            ]);
            FoodFulfillment::create([
                'order_id' => $order->order_id, 'food_order_id' => $order->id,
                'food_order_item_id' => $orderItem->id, 'fulfilled_by' => $request->user()->id,
                'cinema_id' => $order->order?->cinema_id ?? $request->user()->cinema_id,
                'quantity' => $quantity, 'mode' => 'selected', 'fulfilled_at' => now(),
            ]);
            if (! FoodOrderItem::where('food_order_id', $order->id)
                ->whereColumn('fulfilled_quantity', '<', 'quantity')->exists()) {
                $order->update(['fulfilled_at' => now()]);
            }
            return true;
        });

        return back()->with($updated ? 'success' : 'error', $updated
            ? 'Đã xác nhận giao '.$data['quantity'].' phần bắp nước.'
            : 'Combo đã giao đủ hoặc đơn chưa sẵn sàng nhận đồ.');
    }

    public function fulfillComponent(Request $request, FoodOrder $foodOrder, FoodOrderItem $item, int $index)
    {
        AssignedCinema::foodOrder($request->user(), $foodOrder);
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:1']]);

        $updated = DB::transaction(function () use ($foodOrder, $item, $index, $data, $request) {
            $order = FoodOrder::with(['payment', 'paidPayment', 'ticket.paidPayment'])->whereKey($foodOrder->id)->lockForUpdate()->firstOrFail();
            $line = FoodOrderItem::where('food_order_id', $order->id)->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! $order->isReadyForPickup()) return false;

            $components = $line->components_snapshot;
            if (! is_array($components) || ! isset($components[$index])) return false;
            $component = &$components[$index];
            $remaining = (int) $line->quantity * (int) $component['quantity'] - (int) $component['fulfilled'];
            $quantity = (int) $data['quantity'];
            if ($quantity > $remaining) return false;
            $component['fulfilled'] += $quantity;
            $name = $component['name'];
            unset($component);
            $complete = FoodComponents::allDelivered($components, (int) $line->quantity);
            $now = now();
            $line->update(['components_snapshot' => $components,
                'fulfilled_quantity' => FoodComponents::completedBundles($components, (int) $line->quantity),
                'fulfilled_at' => $complete ? $now : null]);
            FoodFulfillment::create([
                'order_id' => $order->order_id, 'food_order_id' => $order->id,
                'food_order_item_id' => $line->id, 'fulfilled_by' => $request->user()->id,
                'cinema_id' => $order->order?->cinema_id ?? $request->user()->cinema_id,
                'quantity' => $quantity, 'mode' => 'selected', 'fulfilled_at' => $now,
                'component_index' => $index, 'component_name' => $name,
            ]);
            if (! FoodOrderItem::where('food_order_id', $order->id)
                ->whereColumn('fulfilled_quantity', '<', 'quantity')->exists()) {
                $order->update(['fulfilled_at' => $now]);
            }
            return true;
        });

        return back()->with($updated ? 'success' : 'error', $updated
            ? 'Đã xác nhận giao thành phần bắp nước.' : 'Thành phần đã giao đủ hoặc đơn chưa sẵn sàng nhận đồ.');
    }
}
