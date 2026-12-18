<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cinema;
use App\Models\CashierShift;
use App\Models\FoodItem;
use App\Models\FoodOrder;
use App\Models\Invoice;
use App\Models\Movie;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Payment;
use App\Models\Promotion;
use App\Models\RefundRequest;
use App\Models\Seat;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Models\TicketCheckin;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Services\BookingHoldService;
use App\Services\MembershipService;
use App\Services\PromotionService;
use App\Services\TicketExpiryService;
use App\Services\TicketPricingService;
use App\Services\InventoryService;
use App\Services\InventoryAvailabilityService;
use App\Services\PaymentAllocationService;
use App\Support\AssignedCinema;
use App\Support\CounterSaleShift;
use App\Support\MoneyAmount;
use App\Support\OrderPublicCode;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class TicketController extends Controller
{
    /**
     * Danh sách vé với bộ lọc.
     */
    public function index(Request $request, TicketExpiryService $expiry)
    {
        $cinemaId = AssignedCinema::id($request->user());
        $expiry->expireOverdue(cinemaId: $cinemaId);
        $filters = $this->ticketFilters($request);
        $base = Ticket::query();
        if ($cinemaId) $base->whereHas('showtime.room', fn ($room) => $room->where('cinema_id', $cinemaId));
        $this->applyTicketFilters($base,array_replace($filters,['status'=>'','payment_status'=>'']));
        $counts = ['total'=>(clone $base)->count(),
            'ready'=>(clone $base)->where('status','confirmed')->whereHas('showtime', fn ($q) => $q->where('status', 'active'))->wherePaidCapture()->count(),
            'used'=>(clone $base)->where('status','used')->count(),
            'no_show'=>(clone $base)->where('status','no_show')->count(),
            'cancelled'=>(clone $base)->where('status','cancelled')->count()];
        $query = Ticket::with(['showtime.movie','showtime.room.cinema','seat','user','payment','paidPayment','foodOrders','order']);
        if (Schema::hasTable('payment_allocations')) $query->with('paymentAllocations.payment');
        if ($cinemaId) $query->whereHas('showtime.room', fn ($room) => $room->where('cinema_id', $cinemaId));
        $this->applyTicketFilters($query,$filters);
        $tickets = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(15)->withQueryString();
        $bookingTickets = Ticket::with(['seat', 'payment', 'paidPayment', 'foodOrders'])
            ->whereIn('qr_code', $tickets->getCollection()->pluck('qr_code')->filter()->unique())
            ->whereIn('showtime_id', $tickets->getCollection()->pluck('showtime_id')->unique())
            ->orderBy('id')
            ->when(Schema::hasTable('payment_allocations'), fn ($query) => $query->with('paymentAllocations.payment'))
            ->get()
            ->groupBy(fn ($row) => $row->showtime_id.'|'
                .($row->order_id ? 'order:'.$row->order_id : 'legacy:'.$row->qr_code).'|'
                .($row->user_id ? 'member:'.$row->user_id : ($row->order_id ? 'guest' : 'guest:'.$row->id)));
        $showtimeQuery = Showtime::with(['movie:id,title','room:id,cinema_id,name','room.cinema:id,name']);
        if ($cinemaId) $showtimeQuery->whereHas('room', fn ($room) => $room->where('cinema_id', $cinemaId));
        if ($filters['cinema_id']) $showtimeQuery->whereHas('room',fn ($q)=>$q->where('cinema_id',$filters['cinema_id']));
        if ($filters['movie_id']) $showtimeQuery->where('movie_id',$filters['movie_id']);
        if ($filters['showtime_id']) $showtimeQuery->whereKey($filters['showtime_id']);
        elseif ($filters['from'] || $filters['to']) $showtimeQuery->whereHas('tickets',function ($q) use ($filters) {
            if ($filters['from']) $q->whereDate('created_at','>=',$filters['from']);
            if ($filters['to']) $q->whereDate('created_at','<=',$filters['to']);
        });
        else $showtimeQuery->where('start_time','>=',now()->startOfDay());
        $showtimes = $showtimeQuery->orderBy('start_time')->limit(200)->get();
        $seats = collect();
        if ($filters['showtime_id'] && ($roomId = Showtime::whereKey($filters['showtime_id'])
            ->when($cinemaId, fn ($query) => $query->whereHas('room', fn ($room) => $room->where('cinema_id', $cinemaId)))
            ->value('room_id'))) {
            $seats = Seat::with('room.cinema')->where('room_id',$roomId)->orderBy('seat_row')->orderBy('seat_number')->get();
        }
        return view('admin.tickets.index',[
            'tickets'=>$tickets,'bookingTickets'=>$bookingTickets,'counts'=>$counts,'filters'=>$filters,
            'movies'=>\App\Models\Movie::orderBy('title')->get(['id','title']),
            'cinemas'=>Cinema::when($cinemaId, fn ($query) => $query->whereKey($cinemaId))->orderBy('name')->get(['id','name']),
            'showtimes'=>$showtimes,'seats'=>$seats,'statuses'=>['pending','confirmed','used','no_show','cancelled'],
            'payStatuses'=>['unpaid','pending','paid','refunded','failed'],
        ]);
    }

    /** Resolve a scanned public or legacy booking code without changing ticket state. */
    public function lookup(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:128']]);
        $code = trim($data['code']);
        $cinemaId = AssignedCinema::id($request->user());
        $compactCode = OrderPublicCode::compactLookup($code);
        $canonicalCode = $compactCode
            ? 'TD-'.substr($compactCode, 2, 4).'-'.substr($compactCode, 6, 4).'-'.substr($compactCode, 10, 4)
            : null;
        $tickets = Ticket::query()
            ->where(function ($query) use ($code, $canonicalCode) {
                $query->where('qr_code', $code)
                    ->orWhereHas('order', function ($orders) use ($code, $canonicalCode) {
                        $orders->where('legacy_ticket_code', $code);
                        if ($canonicalCode) $orders->orWhere('public_code', $canonicalCode);
                    });
            })
            ->when($cinemaId, fn ($query) => $query->whereHas('showtime.room',
                fn ($room) => $room->where('cinema_id', $cinemaId)))
            ->orderBy('id')->get(['id', 'order_id', 'showtime_id', 'user_id', 'qr_code']);

        if ($tickets->isEmpty()) {
            throw ValidationException::withMessages(['code' => 'Không tìm thấy lượt vé phù hợp tại rạp này. Vui lòng kiểm tra lại mã.']);
        }

        $bookingKeys = $tickets->map(function (Ticket $ticket): string {
            $booking = $ticket->order_id ? 'order:'.$ticket->order_id : 'legacy:'.$ticket->qr_code;
            $buyer = $ticket->user_id
                ? 'member:'.$ticket->user_id
                : ($ticket->order_id ? 'guest' : 'guest:'.$ticket->id);

            return $booking.'|'.$ticket->showtime_id.'|'.$buyer;
        })->unique();
        if ($bookingKeys->count() !== 1) {
            throw ValidationException::withMessages(['code' => 'Mã trùng nhiều lượt đặt. Vui lòng tra cứu vé cụ thể trước khi check-in.']);
        }

        return redirect()->to(route('admin.tickets.show', $tickets->first()).'#ticket-checkin-title');
    }

    private function ticketFilters(Request $request): array
    {
        $data = $request->validate([
            'movie_id'=>['nullable','integer','exists:movies,id'],'cinema_id'=>['nullable','integer','exists:cinemas,id'],
            'showtime_id'=>['nullable','integer','exists:showtimes,id'],'seat_id'=>['nullable','integer','exists:seats,id'],
            'q'=>['nullable','string','max:150'],'user'=>['nullable','string','max:150'],
            'status'=>['nullable','in:pending,confirmed,used,no_show,cancelled'],'payment_status'=>['nullable','in:unpaid,pending,paid,refunded,failed'],
            'from'=>['nullable','date_format:Y-m-d'],
            'to'=>array_filter(['nullable','date_format:Y-m-d',$request->filled('from') ? 'after_or_equal:from' : null]),
        ]);
        $defaults = array_fill_keys(['movie_id','cinema_id','showtime_id','seat_id','q','user','status','payment_status','from','to'],'');
        return array_replace($defaults,array_map(fn ($value)=>is_string($value) ? trim($value) : ($value ?? ''),$data));
    }

    private function applyTicketFilters($query, array $filters): void
    {
        if ($filters['movie_id']) $query->whereHas('showtime',fn ($q)=>$q->where('movie_id',$filters['movie_id']));
        if ($filters['cinema_id']) $query->whereHas('showtime.room',fn ($q)=>$q->where('cinema_id',$filters['cinema_id']));
        if ($filters['showtime_id']) $query->where('showtime_id',$filters['showtime_id']);
        if ($filters['seat_id']) $query->where('seat_id',$filters['seat_id']);
        if ($filters['q'] !== '') {
            $term = $filters['q'];
            $query->where(function ($q) use ($term) {
                $number = ltrim($term,'#');
                if (ctype_digit($number)) $q->orWhere('tickets.id',$number);
                $q->orWhere('tickets.qr_code', 'like', '%'.$term.'%');
                $compactCode = OrderPublicCode::compactLookup($term);
                $q->orWhereHas('order', function ($orders) use ($term, $compactCode) {
                    $orders->where('public_code', 'like', '%'.$term.'%')
                        ->orWhere('legacy_ticket_code', 'like', '%'.$term.'%')
                        ->orWhere('legacy_food_code', 'like', '%'.$term.'%');
                    if ($compactCode) $orders->orWhereRaw("REPLACE(public_code, '-', '') = ?", [$compactCode]);
                });
                $q->orWhereHas('user',fn ($u)=>$u->where('name','like','%'.$term.'%')->orWhere('email','like','%'.$term.'%')->orWhere('phone','like','%'.$term.'%'));
            });
        }
        if ($filters['user'] !== '') {
            $term = $filters['user'];
            $query->whereHas('user',fn ($u)=>$u->where('name','like','%'.$term.'%')->orWhere('email','like','%'.$term.'%')->orWhere('phone','like','%'.$term.'%'));
        }
        if ($filters['status']) $query->where('status',$filters['status']);
        if ($filters['payment_status'] === 'unpaid') $query->whereDoesntHave('payment')
            ->when(Schema::hasTable('payment_allocations'), fn ($unpaid) => $unpaid->whereDoesntHave('paymentAllocations'));
        elseif ($filters['payment_status'] === 'paid') $query->wherePaidCapture();
        elseif ($filters['payment_status']) {
            $query->whereHas('payment', fn ($q) => $q->where('status', $filters['payment_status']))
                ->whereNoPaidCapture();
        }
        if ($filters['from']) $query->whereDate('created_at','>=',$filters['from']);
        if ($filters['to']) $query->whereDate('created_at','<=',$filters['to']);
    }

    /**
     * Form tạo vé thủ công.
     */
    public function create(Request $request, TicketPricingService $pricing)
    {
        $assignedCinemaId = AssignedCinema::id($request->user());
        $activeShift = CounterSaleShift::active($request);
        $selectedShowtimeId = old('showtime_id', $request->query('showtime_id'));
        $selectedSeatId     = old('seat_id', $request->query('seat_id'));

        $movieIds = $this->availableCounterShowtimes($request)->distinct()->pluck('showtimes.movie_id');
        $movies = Movie::where('status', 'now_showing')->whereIn('id', $movieIds)
            ->orderBy('title')->get(['id', 'title']);

        $selectedShowtime = $selectedShowtimeId
            ? $this->availableCounterShowtimes($request)->with(['movie', 'room.cinema'])->find($selectedShowtimeId)
            : null;
        $bookedSeatIds    = collect();
        $seats            = collect();

        if ($selectedShowtime) {
            $bookedSeatIds = Ticket::where('showtime_id', $selectedShowtime->id)
                ->where('status', '!=', 'cancelled')->pluck('seat_id');
            $seats = Seat::with('room.cinema')
                ->where('room_id', $selectedShowtime->room_id)
                ->where('status', 1)
                ->orderBy('seat_row')
                ->orderBy('seat_number')
                ->get();
        }
        $seatPrices = $selectedShowtime
            ? $seats->mapWithKeys(fn ($seat) => [$seat->id => (int) round($pricing->quote($selectedShowtime, $seat)['final_price'] / 100)])
            : collect();

        $selectedCustomer = old('user_id')
            ? User::whereKey(old('user_id'))->where('role', 'customer')->where('status', 'active')->where('is_active', true)->first(['id', 'name', 'email', 'phone'])
            : null;
        $hasShiftAtPreviousCinema = $assignedCinemaId !== null && ! $activeShift
            && CashierShift::where('cashier_id', $request->user()->id)->where('active_claim', 1)->exists();
        $products = FoodItem::where('is_hidden', false)->orderBy('name')->get();
        $stockCinemaId = (int) ($selectedShowtime?->room?->cinema_id ?? $activeShift?->cinema_id ?? $assignedCinemaId ?? 0);
        $foodStockLimits = app(InventoryAvailabilityService::class)
            ->limitsForCinema($stockCinemaId, $products->pluck('id'));

        return view('admin.tickets.create', [
            'movies'       => $movies,
            'seats'        => $seats,
            'seatPrices' => $seatPrices,
            'products'     => $products,
            'foodStockLimits' => $foodStockLimits,
            'selectedCustomer' => $selectedCustomer,
            'prefillSeat'  => $selectedSeatId,
            'selectedShowtime' => $selectedShowtime,
            'bookedSeatIds' => $bookedSeatIds,
            'saleToken' => old('sale_token', (string) Str::uuid()),
            'activeShift' => $activeShift,
            'operatingShiftId' => $request->filled('shift_id') ? $activeShift?->id : null,
            'hasShiftAtPreviousCinema' => $hasShiftAtPreviousCinema,
            'cashMethod' => PaymentMethod::where('code', 'cash')->where('is_enabled', true)->first(),
            'transferMethod' => PaymentMethod::where('code', 'bank_transfer')->first(),
        ]);
    }

    private function availableCounterShowtimes(Request $request)
    {
        $user = $request->user();
        $cinemaId = AssignedCinema::id($user);
        $shiftCinemaId = CounterSaleShift::active($request)?->cinema_id;
        return Showtime::query()
            ->where('showtimes.start_time', '>', now())
            ->where('showtimes.start_time', '<=', $this->counterSaleEndTime())
            ->where('showtimes.status', 'active')
            ->whereHas('movie', fn ($query) => $query->where('status', 'now_showing'))
            ->whereHas('room', fn ($query) => $query->when($cinemaId, fn ($room) => $room->where('cinema_id', $cinemaId))
                ->when($shiftCinemaId, fn ($room) => $room->where('cinema_id', $shiftCinemaId))->where('status', 'active')
                ->whereHas('cinema', fn ($cinema) => $cinema->where('status', 'active')));
    }

    private function counterSaleEndTime(): Carbon
    {
        return now()->startOfDay()->addDays(6)->endOfDay();
    }

    public function showtimeOptions(Request $request)
    {
        $data = $request->validate([
            'stage' => ['required', 'in:cinemas,rooms,dates,showtimes'],
            'movie_id' => ['required', 'integer', 'exists:movies,id'],
            'cinema_id' => ['required_if:stage,rooms,dates,showtimes', 'nullable', 'integer', 'exists:cinemas,id'],
            'room_id' => ['required_if:stage,dates,showtimes', 'nullable', 'integer', 'exists:rooms,id'],
            'date' => ['required_if:stage,showtimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        $query = $this->availableCounterShowtimes($request)->where('showtimes.movie_id', $data['movie_id']);

        $options = match ($data['stage']) {
            'cinemas' => $query->join('rooms', 'rooms.id', '=', 'showtimes.room_id')
                ->join('cinemas', 'cinemas.id', '=', 'rooms.cinema_id')
                ->distinct()->orderBy('cinemas.name')
                ->get(['cinemas.id as value', 'cinemas.name as label']),
            'rooms' => $query->join('rooms', 'rooms.id', '=', 'showtimes.room_id')
                ->where('rooms.cinema_id', $data['cinema_id'])
                ->distinct()->orderBy('rooms.name')
                ->get(['rooms.id as value', 'rooms.name as label']),
            'dates' => $query->where('showtimes.room_id', $data['room_id'])
                ->whereHas('room', fn ($room) => $room->where('cinema_id', $data['cinema_id']))
                ->selectRaw('DATE(showtimes.start_time) as value')->distinct()->orderBy('value')->get()
                ->map(fn ($row) => ['value' => $row->value, 'label' => Carbon::parse($row->value)->format('d/m/Y')]),
            'showtimes' => $query->where('showtimes.room_id', $data['room_id'])
                ->whereHas('room', fn ($room) => $room->where('cinema_id', $data['cinema_id']))
                ->whereDate('showtimes.start_time', $data['date'])
                ->orderBy('showtimes.start_time')->get(['showtimes.id', 'showtimes.start_time', 'showtimes.end_time'])
                ->map(fn ($showtime) => ['value' => $showtime->id,
                    'label' => $showtime->start_time->format('H:i').($showtime->end_time ? ' – '.$showtime->end_time->format('H:i') : '')]),
        };

        return response()->json(['options' => $options]);
    }

    public function memberSearch(Request $request)
    {
        AssignedCinema::id($request->user());
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $term = trim($data['q'] ?? '');

        if (mb_strlen($term) < 2) {
            return response()->json(['members' => []]);
        }

        $members = User::query()
            ->where('role', 'customer')
            ->where('status', 'active')
            ->where('is_active', true)
            ->where(function ($query) use ($term) {
                $query->where('name', 'like', '%'.$term.'%')
                    ->orWhere('phone', 'like', '%'.$term.'%')
                    ->orWhere('email', 'like', '%'.$term.'%');
            })
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'email', 'phone']);

        return response()->json(['members' => $members]);
    }

    public function registerCustomer(Request $request, \App\Services\CustomerRegistrationService $registration)
    {
        AssignedCinema::id($request->user());
        $data = $request->validate($registration->rules(), $registration->messages());
        $customer = $registration->create($data);

        return response()->json(['customer' => $customer->only(['id', 'name', 'email', 'phone'])], 201);
    }

    public function memberPromotions(Request $request, MembershipService $membership, TicketPricingService $pricing)
    {
        AssignedCinema::id($request->user());
        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id'],
            'showtime_id' => ['nullable', 'integer', 'exists:showtimes,id']]);
        $customer = User::whereKey($data['user_id'])->where('role', 'customer')
            ->where('status', 'active')->where('is_active', true)->firstOrFail();
        $level = $membership->levelFor($customer->tierScore());
        $showtime = isset($data['showtime_id'])
            ? $this->availableCounterShowtimes($request)->with('room')->findOrFail($data['showtime_id'])
            : null;
        $seatPrices = $showtime
            ? Seat::where('room_id', $showtime->room_id)->where('status', 1)->get()
                ->mapWithKeys(fn ($seat) => [$seat->id => (int) round($pricing->quote($showtime, $seat, $customer)['final_price'] / 100)])
            : collect();
        $promotions = Promotion::available()->eligibleFor($customer)->orderByDesc('priority')->orderBy('end_date')->get()
            ->map(fn (Promotion $promotion) => [
                'code' => $promotion->code,
                'name' => $promotion->name,
                'description' => $promotion->description,
                'discount_label' => $promotion->discount_label,
                'type' => $promotion->type,
                'value' => $promotion->value,
                'minimum_order_amount' => $promotion->minimum_order_amount,
                'maximum_discount_amount' => $promotion->maximum_discount_amount,
                'cinema_id' => $promotion->cinema_id,
                'budget_limit_amount' => $promotion->budget_limit_amount,
                'budget_spent_amount' => $promotion->budget_spent_amount,
                'stack_with_membership' => $promotion->stack_with_membership,
                'priority' => $promotion->priority,
                'end_date' => $promotion->end_date->format('d/m/Y'),
            ]);

        return response()->json([
            'promotions' => $promotions,
            'seat_prices' => $seatPrices,
            'membership' => [
                'level' => $level?->name,
                'discount_percent' => $membership->settings()->is_enabled ? (float) ($level?->discount_percent ?? 0) : 0,
            ],
        ]);
    }

    /**
     * Lưu vé thủ công (confirmed + thanh toán offline).
     */
    public function store(Request $request, BookingHoldService $holds, MembershipService $membership, PromotionService $promotions, TicketPricingService $pricing)
    {
        if ($request->filled('sale_mode') && $request->input('sale_mode') !== 'tickets') {
            throw ValidationException::withMessages(['sale_mode' => 'Chọn lại chế độ bán hàng và gửi đúng giỏ tại quầy.']);
        }
        $cinemaId = AssignedCinema::id($request->user());
        $request->merge(['payment_method' => $request->input('payment_method') ?: 'cash']);
        if ($request->input('customer_type') === 'guest') {
            $request->merge(['user_id' => null, 'promo_code' => null]);
        }
        $maxSeats = (int) config('booking_limits.seats_per_order');
        $maxFoodQuantity = (int) config('booking_limits.quantity_per_food_item');
        $data = $request->validate([
            'showtime_id' => ['required', 'exists:showtimes,id'],
            'seat_id'     => ['nullable', 'exists:seats,id'],
            'seat_ids'    => ['nullable', 'array', 'min:1', 'max:'.$maxSeats],
            'seat_ids.*'  => ['integer', 'distinct', 'exists:seats,id'],
            'customer_type' => ['nullable', 'in:guest,member'],
            'user_id'     => ['nullable', 'required_if:customer_type,member', 'exists:users,id'],
            'promo_code'  => ['nullable', 'string', 'max:50'],
            'items'       => ['nullable', 'array', 'max:100'],
            'items.*'     => ['nullable', 'integer', 'min:0', 'max:'.$maxFoodQuantity],
            'payment_method' => ['required', 'in:cash,bank_transfer'],
            'cash_received' => ['required_if:payment_method,cash', 'nullable', 'integer', 'min:0', 'max:999999999'],
            'transfer_amount' => ['nullable', 'integer', 'min:0', 'max:999999999'],
            'transfer_confirmed' => ['nullable', 'in:1'],
            'transfer_bank_bin' => ['nullable', 'digits:6'],
            'transfer_bank_account' => ['nullable', 'string', 'max:19'],
            'quoted_amount' => ['nullable', 'integer', 'min:0', 'max:999999999'],
            'sale_token'  => ['nullable', 'uuid'],
        ], [
            'showtime_id.required' => 'Chọn suất chiếu.',
            'seat_ids.max' => 'Chỉ được chọn tối đa '.$maxSeats.' ghế cho mỗi giao dịch.',
            'items.*.max' => 'Mỗi combo hoặc sản phẩm chỉ được chọn tối đa '.$maxFoodQuantity.' phần.',
        ]);
        if (($data['customer_type'] ?? null) === 'guest') {
            $data['user_id'] = null;
            $data['promo_code'] = null;
        }
        $seatIds = collect($data['seat_ids'] ?? (isset($data['seat_id']) ? [$data['seat_id']] : []))->map(fn ($id) => (int) $id)->unique();
        $quantities = collect($data['items'] ?? [])->filter(fn ($quantity) => (int) $quantity > 0);
        if ($seatIds->isEmpty()) throw ValidationException::withMessages(['seat_ids' => 'Chọn ít nhất một ghế.']);
        $isCash = $data['payment_method'] === 'cash';
        if ($isCash && ! PaymentMethod::where('code', 'cash')->where('is_enabled', true)->exists()) {
            return back()->withInput()->with('error', 'Thanh toán tiền mặt tại quầy đang tạm dừng. Vui lòng kiểm tra cấu hình phương thức thanh toán.');
        }
        if (! $isCash && ! PaymentMethod::where('code', 'bank_transfer')->first()?->transferReady()) {
            throw ValidationException::withMessages(['payment_method' => 'Chuyển khoản chưa được cấu hình hoặc đang tạm dừng.']);
        }
        $data['sale_token'] ??= (string) Str::uuid();
        $code = 'POS-'.$data['sale_token'];
        $firstId = DB::transaction(function () use ($data, $seatIds, $quantities, $code, $holds, $membership, $promotions, $pricing, $request, $cinemaId) {
            $existing = Invoice::where('invoice_code', $code)->first();
            if ($existing) {
                AssignedCinema::ticket($request->user(), $existing->ticket);
                return $existing->ticket_id;
            }
            $showtime = Showtime::with(['movie', 'room.cinema'])->whereKey($data['showtime_id'])->lockForUpdate()->firstOrFail();
            abort_if($cinemaId && (int) $showtime->room?->cinema_id !== $cinemaId, 403);
            if ($showtime->status !== 'active' || $showtime->start_time <= now() || $showtime->start_time > $this->counterSaleEndTime()
                || $showtime->movie?->status !== 'now_showing'
                || $showtime->room?->status !== 'active' || $showtime->room?->cinema?->status !== 'active') {
                throw ValidationException::withMessages(['showtime_id' => 'Suất chiếu không còn khả dụng.']);
            }
            $shift = CounterSaleShift::active($request, lock: true);
            if ($shift && (int) $shift->cinema_id !== (int) $showtime->room->cinema_id) {
                throw ValidationException::withMessages(['shift' => 'Suất chiếu không thuộc rạp của ca đang chọn.']);
            }
            if (! $shift) throw ValidationException::withMessages(['shift' => 'Mở ca thu ngân tại rạp này trước khi bán vé.']);
            $seats = Seat::whereIn('id', $seatIds)->where('room_id', $showtime->room_id)->where('status', 1)->orderBy('id')->get();
            if ($seats->count() !== $seatIds->count()) throw ValidationException::withMessages(['seat_ids' => 'Có ghế không khả dụng hoặc khác phòng.']);
            $codes = $seats->map(fn ($s) => $s->seat_row.$s->seat_number);
            if ($holds->heldByOther($showtime->id, $codes)->isNotEmpty()) throw ValidationException::withMessages(['seat_ids' => 'Ghế đang được khách khác giữ.']);
            if (Ticket::where('showtime_id', $showtime->id)->whereIn('seat_id', $seatIds)
                ->where('status', '!=', 'cancelled')->exists()) {
                throw ValidationException::withMessages(['seat_ids' => 'Ghế đã có vé cho suất chiếu này.']);
            }
            $customer = isset($data['user_id']) ? User::whereKey($data['user_id'])->where('role', 'customer')->where('status', 'active')->where('is_active', true)->lockForUpdate()->first() : null;
            if (isset($data['user_id']) && ! $customer) throw ValidationException::withMessages(['user_id' => 'Chỉ có thể chọn tài khoản khách hàng đang hoạt động.']);
            if (! empty($data['promo_code']) && ! $customer) throw ValidationException::withMessages(['promo_code' => 'Chọn thành viên trước khi áp dụng khuyến mãi.']);
            $products = $quantities->isNotEmpty()
                ? FoodItem::whereIn('id', $quantities->keys())->where('status', 'available')->where('is_hidden', false)
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();
            if ($products->count() !== $quantities->count()) throw ValidationException::withMessages(['items' => 'Có sản phẩm đã ngừng bán. Vui lòng tải lại trang.']);
            $foodTotal = $quantities->reduce(fn ($sum, $quantity, $id) => $sum + (int) round((float) $products[$id]->price) * (int) $quantity, 0);
            $pricingQuotes = $seats->mapWithKeys(fn ($seat) => [$seat->id => $pricing->quote($showtime, $seat, $customer)]);
            $seatPrices = $pricingQuotes->map(fn ($quote) => (int) round($quote['final_price'] / 100));
            $gross = $seatPrices->sum();
            $promotion = ! empty($data['promo_code'])
                ? $promotions->findAvailableForUser($data['promo_code'], $customer, true, cinemaId: $showtime->room->cinema_id)
                : null;
            $quote = $promotions->quote($promotion, $customer, $gross, $foodTotal, $showtime->room->cinema_id);
            $membershipDiscount = $quote['member_discount'];
            $promotionDiscount = $quote['promotion_discount'];
            $net = $quote['ticket_due'];
            $foodNet = $quote['food_due'];
            $amountDue = $quote['amount_due'];
            if (isset($data['quoted_amount']) && (int) $data['quoted_amount'] !== $amountDue) {
                throw ValidationException::withMessages(['quoted_amount' => 'Giá hoặc ưu đãi đã thay đổi. Tải lại đơn và xác nhận số tiền mới trước khi thu.']);
            }
            $recordedMethod = $amountDue === 0 ? 'complimentary' : $data['payment_method'];
            if ($amountDue === 0 && $data['payment_method'] === 'bank_transfer' && (int) ($data['transfer_amount'] ?? 0) > 0) {
                throw ValidationException::withMessages(['transfer_amount' => 'Số tiền phải trả đã thay đổi về 0 đ. Kiểm tra khoản chuyển trước khi tạo vé miễn phí.']);
            }
            if ($amountDue === 0 && $data['payment_method'] === 'cash' && (int) ($data['cash_received'] ?? 0) > 0) {
                throw ValidationException::withMessages(['cash_received' => 'Số tiền phải trả đã thay đổi về 0 đ. Đối chiếu tiền khách đưa trước khi tạo vé miễn phí.']);
            }
            if ($recordedMethod === 'bank_transfer') {
                $currentTransferMethod = PaymentMethod::where('code', 'bank_transfer')->lockForUpdate()->first();
                if (! $currentTransferMethod?->transferReady()
                    || ($data['transfer_bank_bin'] ?? null) !== $currentTransferMethod->bank_bin
                    || ($data['transfer_bank_account'] ?? null) !== $currentTransferMethod->bank_account) {
                    $field = ($data['transfer_bank_bin'] ?? null) !== $currentTransferMethod?->bank_bin ? 'transfer_bank_bin' : 'transfer_bank_account';
                    throw ValidationException::withMessages([$field => 'Ngân hàng hoặc tài khoản nhận tiền đã thay đổi. Vui lòng tải lại QR và xác nhận chuyển khoản.']);
                }
                if (($data['transfer_confirmed'] ?? null) !== '1') {
                    throw ValidationException::withMessages(['transfer_confirmed' => 'Xác nhận tiền đã về tài khoản trước khi tạo vé.']);
                }
            }
            if ($recordedMethod === 'cash' && (int) $data['cash_received'] < $amountDue) {
                throw ValidationException::withMessages(['cash_received' => 'Tiền khách đưa chưa đủ để thanh toán.']);
            }
            if ($recordedMethod === 'bank_transfer' && (int) ($data['transfer_amount'] ?? 0) !== $amountDue) {
                throw ValidationException::withMessages(['transfer_amount' => 'Số tiền trên QR đã thay đổi. Vui lòng kiểm tra lại và quét mã mới.']);
            }
            $sale = Order::create([
                'idempotency_key' => $data['sale_token'], 'user_id' => $customer?->id,
                'sold_by' => $request->user()->id, 'cinema_id' => $showtime->room->cinema_id,
                'cashier_shift_id' => $shift->id,
                'source' => 'counter', 'status' => 'paid', 'total_amount' => $amountDue,
                'cash_received' => $recordedMethod === 'cash' ? $data['cash_received'] : null,
                'cash_change' => $recordedMethod === 'cash' ? round((int) $data['cash_received'] - $amountDue, 2) : null,
                'paid_at' => now(),
            ]);
            $recipeSnapshots = app(InventoryService::class)->consumeForOrder(
                $showtime->room->cinema_id, $sale->id, $quantities->all(), $request->user()->id);
            $tickets = collect();
            $remaining = $net;
            foreach ($seats as $index => $seat) {
                $amount = $index === $seats->count() - 1 ? $remaining : round($net * ($seatPrices[$seat->id] / max(1, $gross)), 2);
                $remaining -= $amount;
                $paidCents = MoneyAmount::toCents(number_format($amount, 2, '.', ''));
                $pricingSnapshot = $pricingQuotes[$seat->id] + [
                    'quoted_vnd' => $seatPrices[$seat->id],
                    'paid_cents' => $paidCents,
                    'discount_cents' => $pricingQuotes[$seat->id]['final_price'] - $paidCents,
                    'order_member_discount_cents' => $membershipDiscount * 100,
                    'order_promotion_discount_cents' => $promotionDiscount * 100,
                    'promotion_code' => $promotion?->code,
                ];
                $ticket = Ticket::create(['order_id' => $sale->id, 'user_id' => $customer?->id, 'sold_by' => $request->user()->id, 'sales_channel' => 'counter',
                    'showtime_id' => $showtime->id, 'seat_id' => $seat->id, 'price' => $amount, 'status' => 'confirmed',
                    'pricing_snapshot' => $pricingSnapshot,
                    'qr_code' => $sale->qr_token, 'booked_at' => now()]);
                Payment::create(['order_id' => $sale->id, 'ticket_id' => $ticket->id, 'amount' => $amount,
                    'method' => $recordedMethod, 'status' => 'paid', 'paid_at' => now()]);
                $tickets->push($ticket);
            }
            if ($quantities->isNotEmpty()) {
                $foodOrder = FoodOrder::create(['order_id' => $sale->id, 'user_id' => $customer?->id, 'ticket_id' => $tickets->first()->id,
                    'sold_by' => $request->user()->id, 'sale_token' => $data['sale_token'],
                    'total_price' => $foodNet, 'pickup_code' => $sale->qr_token, 'status' => 'completed']);
                foreach ($quantities as $id => $quantity) {
                    $foodOrder->items()->create(['food_item_id' => $id, 'quantity' => (int) $quantity, 'price' => (int) round((float) $products[$id]->price),
                        'product_name' => $products[$id]->name, 'components_snapshot' => \App\Support\FoodComponents::snapshot($products[$id]),
                        'recipe_snapshot' => $recipeSnapshots[$id] ?? null,
                        'unit_cost_price' => $products[$id]->cost_price]);
                }
                Payment::create(['order_id' => $sale->id, 'food_order_id' => $foodOrder->id, 'amount' => $foodNet,
                    'method' => $recordedMethod, 'status' => 'paid', 'paid_at' => now()]);
            }
            $invoice = Invoice::create(['order_id' => $sale->id, 'user_id' => $customer?->id, 'ticket_id' => $tickets->first()->id,
                'promotion_id' => $promotion?->id, 'total_amount' => $net + $foodNet,
                'invoice_code' => $code, 'membership_level_name' => $customer ? $membership->levelFor($customer->tierScore())?->name : null,
                'membership_discount' => $membershipDiscount, 'promotion_discount_amount' => $promotionDiscount,
                'promotion_stacked' => $promotion?->stack_with_membership]);
            if ($promotion) $promotions->consume($promotion, $promotionDiscount);
            if ($customer) $membership->award($invoice);
            if ($customer) {
                app(\App\Services\TicketEmailService::class)->scheduleAfterCommit($sale->id);
            }
            return $tickets->first()->id;
        });
        return redirect()->route('admin.tickets.show', $firstId)->with('success',
            $quantities->isNotEmpty() ? 'Đã xác nhận thanh toán, tạo vé và đơn bắp nước tại quầy.' : 'Đã xác nhận thanh toán và tạo vé tại quầy.');
    }

    /**
     * Chi tiết vé.
     */
    public function show(Request $request, Ticket $ticket, TicketExpiryService $expiry)
    {
        AssignedCinema::ticket($request->user(), $ticket);
        $expiry->expireOverdue($ticket->id);
        $ticket->refresh();
        $ticket->load([
            'showtime.movie',
            'showtime.room.cinema',
            'seat',
            'user',
            'seller',
            'payment',
            'order',
            'invoice.promotion',
            'refundRequests.requester',
            'refundRequests.approver',
            'refundRequests.rejecter',
            'refundRequests.settler',
            'refundRequests.payment',
            'foodOrders.items.foodItem',
            'paidPayment',
        ]);
        if (Schema::hasTable('payment_allocations')) $ticket->load('paymentAllocations.payment');

        // Bảo đảm vé luôn có QR code (chuỗi) đồng bộ với FE
        $this->generateQrForTicket($ticket);
        $bookingTickets = Ticket::with(['seat', 'payment', 'paidPayment', 'checkin.actor', 'refundRequests'])
            ->where('showtime_id', $ticket->showtime_id)
            ->when($ticket->order_id,
                fn ($query) => $query->where('order_id', $ticket->order_id)
                    ->where('user_id', $ticket->user_id),
                fn ($query) => $query->whereNull('order_id')->where('qr_code', $ticket->qr_code)
                    ->when($ticket->user_id,
                        fn ($tickets) => $tickets->where('user_id', $ticket->user_id),
                        fn ($tickets) => $tickets->whereKey($ticket->id)))
            ->orderBy('id')
            ->when(Schema::hasTable('payment_allocations'), fn ($query) => $query->with('paymentAllocations.payment'))
            ->get();
        $bookingFoodOrders = FoodOrder::with(['order', 'items.foodItem', 'payment', 'paidPayment',
            'ticket.payment', 'refundRequests', 'fulfillments'])
            ->when($ticket->order_id,
                fn ($query) => $query->where('order_id', $ticket->order_id)
                    ->where(fn ($food) => $food->whereIn('ticket_id', $bookingTickets->pluck('id'))
                        ->orWhereNull('ticket_id')),
                fn ($query) => $query->whereIn('ticket_id', $bookingTickets->pluck('id')))
            ->orderBy('id')
            ->get();
        $bookingInvoice = Invoice::with('promotion')
            ->whereIn('ticket_id', $bookingTickets->pluck('id'))
            ->first();

        // Tạo QR inline (data-uri) từ qr_code hiện tại
        $qrText = $ticket->receiptCode();
        $qrSvg = QrCode::format('svg')
            ->encoding('UTF-8')
            ->size(320)
            ->margin(1)
            ->generate($qrText);
        $qrDataUri = 'data:image/svg+xml;base64,' . base64_encode($qrSvg);

        return view('admin.tickets.show', [
            'ticket' => $ticket,
            'qrDataUri' => $qrDataUri,
            'qrText' => $qrText,
            'bookingTickets' => $bookingTickets,
            'bookingFoodOrders' => $bookingFoodOrders,
            'bookingInvoice' => $bookingInvoice,
            'refundSettlementAvailable' => Schema::hasColumn('refund_requests', 'settled_at'),
            'cashPayoutShiftOpen' => $request->user()->role === 'staff'
                && CashierShift::where('cashier_id', $request->user()->id)
                    ->where('cinema_id', $request->user()->cinema_id)->where('active_claim', 1)->exists(),
        ]);
    }

    public function checkinBooking(Request $request, Ticket $ticket)
    {
        AssignedCinema::ticket($request->user(), $ticket);
        $data = $request->validate([
            'selection' => ['required', 'in:selected,all'],
            'ticket_ids' => ['required_if:selection,selected', 'array', 'min:1'],
            'ticket_ids.*' => ['integer', 'distinct'],
        ]);

        // Refund approval locks payment before ticket; retry a deadlock and recheck booking state.
        $updated = DB::transaction(function () use ($ticket, $data, $request): int {
            $ticket->refresh();
            $showtime = Showtime::whereKey($ticket->showtime_id)->lockForUpdate()->first();
            if (! $showtime || $showtime->status !== 'active') {
                throw ValidationException::withMessages(['status' => 'Suất chiếu đã hủy hoặc không còn hoạt động, không thể check-in.']);
            }
            if ($showtime->end_time <= now()) {
                throw ValidationException::withMessages(['status' => 'Suất chiếu đã kết thúc, không thể check-in.']);
            }
            $this->generateQrForTicket($ticket);

            $booking = Ticket::query()
                ->where('showtime_id', $ticket->showtime_id)
                ->when($ticket->order_id,
                    fn ($query) => $query->where('order_id', $ticket->order_id)
                        ->where('user_id', $ticket->user_id),
                    fn ($query) => $query->whereNull('order_id')->where('qr_code', $ticket->qr_code)
                        ->when($ticket->user_id,
                            fn ($tickets) => $tickets->where('user_id', $ticket->user_id),
                            fn ($tickets) => $tickets->whereKey($ticket->id)))
                ->orderBy('id')->lockForUpdate()->get();

            $requested = collect($data['ticket_ids'] ?? [])->map(fn ($id) => (int) $id);
            if ($data['selection'] === 'selected' && $booking->whereIn('id', $requested)->count() !== $requested->count()) {
                throw ValidationException::withMessages(['ticket_ids' => 'Ghế được chọn không thuộc lượt đặt này.']);
            }

            $candidates = $data['selection'] === 'all' ? $booking : $booking->whereIn('id', $requested);
            $payments = Payment::whereIn('ticket_id', $candidates->pluck('id'))
                ->where('status', 'paid')
                ->orderBy('id')->lockForUpdate()->get()->keyBy('ticket_id');
            $allocatedTicketIds = Schema::hasTable('payment_allocations')
                ? \App\Models\PaymentAllocation::whereIn('ticket_id', $candidates->pluck('id'))
                    ->whereHas('payment', fn ($payment) => $payment->where('status', 'paid'))
                    ->lockForUpdate()->pluck('ticket_id')->flip()
                : collect();
            $ready = $candidates->filter(fn ($item) => $item->status === 'confirmed'
                && ($payments->has($item->id) || $allocatedTicketIds->has($item->id)));

            if ($data['selection'] === 'selected' && $ready->count() !== $requested->count()) {
                throw ValidationException::withMessages(['ticket_ids' => 'Có ghế đã check-in, quá hạn hoặc chưa thanh toán. Vui lòng tải lại lượt đặt.']);
            }
            if ($ready->isEmpty()) {
                throw ValidationException::withMessages(['status' => 'Lượt đặt không còn ghế đã thanh toán nào chờ check-in.']);
            }

            foreach ($ready as $item) {
                $item->update(['status' => 'used']);
                TicketCheckin::create([
                    'ticket_id' => $item->id,
                    'order_id' => $item->order_id,
                    'checked_in_by' => $request->user()->id,
                    'selection_type' => $data['selection'],
                    'checked_in_at' => now(),
                ]);
            }

            return $ready->count();
        }, 3);

        return back()->with('success', "Đã check-in {$updated} ghế trong lượt đặt.");
    }

    /** Hủy vé riêng lẻ. */
    public function updateStatus(Request $request, Ticket $ticket, TicketExpiryService $expiry,
        PaymentAllocationService $allocations)
    {
        AssignedCinema::ticket($request->user(), $ticket);
        $expiry->expireOverdue($ticket->id);
        $ticket->refresh();
        $request->validate(['status' => ['required', 'in:cancelled']]);
        if (! in_array($ticket->status, ['pending', 'confirmed'], true)) {
            throw ValidationException::withMessages(['status' => 'Vé không còn ở trạng thái có thể hủy.']);
        }
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $message = DB::transaction(fn () => $this->requestCancellation(
            $ticket, $request->user(), $data['reason'], $allocations), 3);

        return back()->with('success', $message);
    }

    public function cancelBooking(Request $request, Ticket $ticket, PaymentAllocationService $allocations,
        FoodRefundController $foodRefunds)
    {
        AssignedCinema::ticket($request->user(), $ticket);
        $data = $request->validate([
            'ticket_ids' => ['required_without:food_order_ids', 'array', 'min:1'],
            'ticket_ids.*' => ['integer', 'distinct'],
            'food_order_ids' => ['required_without:ticket_ids', 'array', 'min:1'],
            'food_order_ids.*' => ['integer', 'distinct'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $ticketIds = collect($data['ticket_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values();
        $foodIds = collect($data['food_order_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values();
        if ($foodIds->isNotEmpty() && ! $request->user()->hasAdminPermission('food-sales.manage')) abort(403);

        $bookingTicketIds = Ticket::query()->where('showtime_id', $ticket->showtime_id)
            ->when($ticket->order_id,
                fn ($query) => $query->where('order_id', $ticket->order_id)->where('user_id', $ticket->user_id),
                fn ($query) => $query->whereNull('order_id')->where('qr_code', $ticket->qr_code)
                    ->when($ticket->user_id,
                        fn ($tickets) => $tickets->where('user_id', $ticket->user_id),
                        fn ($tickets) => $tickets->whereKey($ticket->id)))
            ->pluck('id');
        if ($ticketIds->diff($bookingTicketIds)->isNotEmpty()) {
            throw ValidationException::withMessages(['ticket_ids' => 'Vé được chọn không thuộc lượt đặt này.']);
        }

        $bookingFoodIds = FoodOrder::query()
            ->when($ticket->order_id,
                fn ($query) => $query->where('order_id', $ticket->order_id)
                    ->where(fn ($food) => $food->whereIn('ticket_id', $bookingTicketIds)->orWhereNull('ticket_id')),
                fn ($query) => $query->whereIn('ticket_id', $bookingTicketIds))
            ->pluck('id');
        if ($foodIds->diff($bookingFoodIds)->isNotEmpty()) {
            throw ValidationException::withMessages(['food_order_ids' => 'Đơn bắp nước được chọn không thuộc lượt đặt này.']);
        }

        DB::transaction(function () use ($request, $ticketIds, $foodIds, $data, $allocations, $foodRefunds) {
            foreach ($ticketIds as $id) {
                $this->requestCancellation(Ticket::findOrFail($id), $request->user(), $data['reason'], $allocations);
            }
            foreach ($foodIds as $id) {
                $foodRefunds->requestForOrder(FoodOrder::findOrFail($id), $request->user(), $data['reason']);
            }
        }, 3);

        return back()->with('success', 'Đã gửi yêu cầu hủy/hoàn cho '
            .$ticketIds->count().' vé và '.$foodIds->count().' đơn bắp nước.');
    }

    public function requestCancellation(Ticket $ticket, User $actor, string $reason,
        PaymentAllocationService $allocations): string
    {
            AssignedCinema::ticket($actor, $ticket);
            // Keep the same lock order as refund approval: payment before ticket.
            $hasAllocations = Schema::hasTable('payment_allocations');
            $paidPayments = Payment::where('status', 'paid')
                ->where(function ($query) use ($ticket, $hasAllocations) {
                    $query->where('ticket_id', $ticket->id);
                    if ($hasAllocations) $query->orWhereHas('allocations',
                        fn ($share) => $share->where('ticket_id', $ticket->id));
                })
                ->orderBy('id')->lockForUpdate()->get();
            $locked = Ticket::with('showtime.room')->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['pending', 'confirmed'], true)) {
                throw ValidationException::withMessages(['status' => 'Vé không còn ở trạng thái có thể hủy.']);
            }
            if (RefundRequest::where('ticket_id', $locked->id)->exists()) {
                throw ValidationException::withMessages(['status' => 'Vé này đã gửi yêu cầu hoàn tiền; không thể gửi thêm lần nữa.']);
            }
            if ($locked->showtime?->start_time <= now()) {
                throw ValidationException::withMessages(['status' => 'Suất chiếu đã bắt đầu; cần xử lý ngoại lệ riêng.']);
            }
            if ($paidPayments->count() > 1) {
                throw ValidationException::withMessages(['status' => 'Vé có nhiều lần thu tiền; cần đối soát từng khoản trước khi hoàn.']);
            }
            $payment = $paidPayments->first();
            if ($payment) {
                $shareCents = $allocations->refundableCents($payment, 'ticket', $locked->id);
                if ($shareCents === null) {
                    $unallocatedFood = FoodOrder::whereDoesntHave('paidPayment')
                        ->where(function ($query) use ($locked) {
                            $query->where('ticket_id', $locked->id);
                            if ($locked->order_id !== null) {
                                $query->orWhere('order_id', $locked->order_id);
                            }
                        })->exists();
                    if ($payment->food_order_id !== null
                        || $unallocatedFood
                        || MoneyAmount::toCents((string) $payment->amount)
                            > MoneyAmount::toCents((string) $locked->price)) {
                        throw ValidationException::withMessages(['status' => 'Khoản thu vé/bắp nước chưa phân bổ rõ; cần đối soát trước khi tạo yêu cầu hoàn.']);
                    }
                }
                $refundCents = $shareCents ?? MoneyAmount::toCents((string) $payment->amount);
                if ($refundCents === 0) {
                    $locked->update(['status' => 'cancelled', 'cancellation_reason' => $reason]);

                    return 'Đã hủy vé 0 đ; không phát sinh hoàn tiền.';
                }
                RefundRequest::create(['order_id' => $locked->order_id, 'ticket_id' => $locked->id,
                    'payment_id' => $payment->id, 'cinema_id' => $locked->showtime->room->cinema_id,
                    'requested_by' => $actor->id, 'amount' => MoneyAmount::fromCents($refundCents),
                    'status' => 'pending', 'reason' => $reason]);
                return 'Đã gửi yêu cầu hủy và hoàn tiền. Vé vẫn còn hiệu lực cho đến khi được duyệt.';
            }

            if ($locked->order_id !== null && Payment::where('order_id', $locked->order_id)
                ->where('status', 'paid')->exists()) {
                throw ValidationException::withMessages(['status' => 'Lượt đặt đã thu tiền nhưng ghế chưa có phân bổ; cần đối soát trước khi hủy.']);
            }

            $locked->update(['status' => 'cancelled', 'cancellation_reason' => $reason]);
            return 'Đã hủy vé chưa thanh toán.';
    }

    /**
     * Đảm bảo vé có mã QR (chuỗi). Không lưu file, dùng cùng mã với FE.
     */
    protected function generateQrForTicket(Ticket $ticket): void
    {
        // Nếu đã có mã (booking code) thì giữ nguyên để đồng bộ FE/BE
        if (!empty($ticket->qr_code)) {
            return;
        }

        // Nếu chưa có, gán mã cơ bản theo ticket id
        $ticket->update(['qr_code' => 'TICKET-' . $ticket->id]);
    }
}
