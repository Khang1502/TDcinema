<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use App\Models\Cinema;
use App\Models\PromotionDisplaySetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PromotionController extends Controller
{
    public function index(Request $request): View
    {
        $query = Promotion::where('is_member_gift', $request->routeIs('admin.gifts.*'));

        $search = trim((string) $request->get('q', ''));
        $status = $request->get('status');
        $type = $request->get('type');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        if (in_array($type, ['percent', 'fixed'], true)) {
            $query->where('type', $type);
        }

        // Trạng thái động dựa trên ngày
        $today = Carbon::today();
        if ($status === 'upcoming') {
            $query->upcoming();
        } elseif ($status === 'active') {
            $query->available();
        } elseif ($status === 'exhausted') {
            $query->where('status', 'active')->whereDate('end_date', '>=', $today)
                ->where(fn ($q) => $q->where('usage_limit', 0)
                    ->orWhere(fn ($budget) => $budget->whereNotNull('budget_limit_amount')
                        ->whereColumn('budget_spent_amount', '>=', 'budget_limit_amount')));
        } elseif ($status === 'expired') {
            $query->where(function ($q) use ($today) {
                $q->whereDate('end_date', '<', $today)
                  ->orWhere('status', 'expired');
            });
        }

        $promotions = $query->orderByDesc('start_date')->paginate(10)->withQueryString();

        $filters = [
            'q' => $search,
            'status' => $status,
            'type' => $type,
        ];

        $countQuery = Promotion::where('is_member_gift', $request->routeIs('admin.gifts.*'));
        $counts = ['total' => (clone $countQuery)->count(), 'active' => (clone $countQuery)->available()->count(), 'upcoming' => (clone $countQuery)->upcoming()->count()];
        return view('admin.promotions.index', compact('promotions', 'filters', 'counts'));
    }

    public function create(): View
    {
        return view('admin.promotions.create', ['cinemas' => Cinema::orderBy('name')->get(['id', 'name'])]);
    }

    public function display(): View
    {
        return view('admin.promotions.display', ['settings'=>PromotionDisplaySetting::current()]);
    }

    public function updateDisplay(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title'=>['required','string','max:120', new \App\Rules\StartsWithLetterOrNumber()], 'eyebrow'=>['required','string','max:120', new \App\Rules\StartsWithLetterOrNumber()],
            'display_mode'=>['required','in:banner,cards'], 'is_visible'=>['required','boolean'],
            'autoplay'=>['required','boolean'], 'interval_seconds'=>['required','integer','between:3,20'],
        ]);
        PromotionDisplaySetting::updateOrCreate(['id'=>1], $data);
        return back()->with('success','Đã cập nhật cách hiển thị khuyến mãi trên trang chủ.');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        unset($data['remove_thumbnail']);
        $data['thumbnail'] = $this->handleThumbnail($request);
        Promotion::create($data);

        return redirect()->route('admin.promotions.index')->with('success', 'Đã tạo khuyến mãi.');
    }

    public function edit(Promotion $promotion): View
    {
        $this->checkCategory($promotion);
        return view('admin.promotions.edit', ['promotion' => $promotion, 'cinemas' => Cinema::orderBy('name')->get(['id', 'name'])]);
    }

    public function update(Request $request, Promotion $promotion): RedirectResponse
    {
        $this->checkCategory($promotion);
        $data = $this->validated($request, $promotion->id);
        $hasUsageLimit = array_key_exists('usage_limit', $data);
        $originalUsageLimit = $data['usage_limit_original'] ?? null;
        unset($data['usage_limit_original']);
        $oldThumbnail = $promotion->thumbnail;
        $newThumbnail = null;
        unset($data['thumbnail'], $data['remove_thumbnail']);
        if ($request->hasFile('thumbnail')) {
            $newThumbnail = $this->handleThumbnail($request);
            $data['thumbnail'] = $newThumbnail;
        } elseif ($request->boolean('remove_thumbnail')) {
            $data['thumbnail'] = null;
        }
        try {
            $query = Promotion::whereKey($promotion->id);
            if ($hasUsageLimit) {
                $originalUsageLimit === null
                    ? $query->whereNull('usage_limit')
                    : $query->where('usage_limit', $originalUsageLimit);
            }
            if (array_key_exists('budget_limit_amount', $data) && $data['budget_limit_amount'] !== null) {
                $query->where('budget_spent_amount', '<=', $data['budget_limit_amount']);
            }
            if (! $query->update($data) && ! $query->exists()) {
                if ($hasUsageLimit && (string) Promotion::whereKey($promotion->id)->value('usage_limit') !== (string) $originalUsageLimit) {
                    throw ValidationException::withMessages(['usage_limit' => 'Số lượt sử dụng đã thay đổi khi bạn đang chỉnh sửa. Tải lại trang trước khi lưu.']);
                }
                throw ValidationException::withMessages(['budget_limit_amount' => 'Ngân sách phải lớn hơn hoặc bằng số tiền ưu đãi đã sử dụng.']);
            }
            $promotion->refresh();
        } catch (\Throwable $exception) {
            if ($newThumbnail) Storage::disk('public')->delete($newThumbnail);
            throw $exception;
        }
        if ($oldThumbnail !== $promotion->thumbnail) $this->deleteThumbnail($oldThumbnail);

        return redirect()->route('admin.promotions.index')->with('success', 'Đã cập nhật khuyến mãi.');
    }

    public function destroy(Promotion $promotion): RedirectResponse
    {
        $this->checkCategory($promotion);
        $thumbnail = $promotion->thumbnail;
        $promotion->delete();
        $this->deleteThumbnail($thumbnail);
        return redirect()->route('admin.promotions.index')->with('success', 'Đã xóa khuyến mãi.');
    }

    private function validated(Request $request, ?int $id = null): array
    {
        $gift = $request->routeIs('admin.gifts.*');
        $request->merge(['code' => strtoupper(trim((string) $request->input('code', ''))),
            'is_member_gift' => $gift,
            'min_member_points' => $gift ? $request->input('min_member_points', 0) : 0,
            'show_on_home' => $gift ? false : $request->boolean('show_on_home', true),
        ]);
        if (! $id || array_key_exists('stack_with_membership', $request->all())) {
            $request->merge(['stack_with_membership' => $request->boolean('stack_with_membership')]);
        }
        $uniqueCode = 'unique:promotions,code';
        if ($id) {
            $uniqueCode .= ',' . $id;
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', new \App\Rules\StartsWithLetterOrNumber()],
            'code' => ['required', 'string', 'max:50', 'regex:/\A[A-Z0-9][A-Z0-9_-]*\z/', $uniqueCode],
            'type' => ['required', 'in:percent,fixed'],
            'value' => ['required', 'integer', 'min:1', $request->input('type') === 'percent' ? 'max:100' : 'max:100000000'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'usage_limit' => ['nullable', 'integer', 'min:0'],
            'usage_limit_original' => $id && array_key_exists('usage_limit', $request->all())
                ? ['present', 'nullable', 'integer', 'min:0'] : ['sometimes', 'nullable', 'integer', 'min:0'],
            'status' => ['required', 'in:active,expired'],
            'thumbnail' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_thumbnail' => ['sometimes', 'boolean'],
            'show_on_home' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'between:0,9999'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_member_gift' => ['sometimes', 'boolean'],
            'min_member_points' => ['sometimes', 'integer', 'between:0,100000000'],
            'minimum_order_amount' => ['sometimes', 'integer', 'between:0,100000000'],
            'maximum_discount_amount' => ['nullable', 'integer', 'between:1,100000000'],
            'cinema_id' => ['nullable', 'integer', 'exists:cinemas,id'],
            'budget_limit_amount' => ['nullable', 'integer', 'between:1,1000000000000'],
            'stack_with_membership' => ['boolean'],
            'priority' => ['sometimes', 'integer', 'between:0,9999'],
        ]);

        if ($id && isset($data['budget_limit_amount'])
            && $data['budget_limit_amount'] < (int) Promotion::whereKey($id)->value('budget_spent_amount')) {
            throw ValidationException::withMessages(['budget_limit_amount' => 'Ngân sách phải lớn hơn hoặc bằng số tiền ưu đãi đã sử dụng.']);
        }

        return $data;
    }

    private function handleThumbnail(Request $request): ?string
    {
        if (!$request->hasFile('thumbnail')) {
            return null;
        }
        return $request->file('thumbnail')->store('promotions', 'public');
    }

    private function deleteThumbnail(?string $path): void
    {
        if ($path && str_starts_with($path, 'promotions/')
            && !Promotion::where('thumbnail', $path)->exists()
            && !\App\Models\Banner::where('image_path', $path)->exists()) {
            Storage::disk('public')->delete($path);
        }
    }

    private function checkCategory(Promotion $promotion): void
    {
        abort_unless($promotion->is_member_gift === request()->routeIs('admin.gifts.*'), 404);
    }
}
