<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FoodItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FoodItemController extends Controller
{
    public function index(Request $request): View
    {
        $query = FoodItem::query()->orderByDesc('created_at');

        $search = trim((string) $request->get('q', ''));
        $status = $request->get('status');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if (is_string($status) && array_key_exists($status, FoodItem::SALE_STATUS_LABELS)) {
            $query->where('status', $status);
        }

        $items = $query->paginate(10)->withQueryString();

        $filters = [
            'q' => $search,
            'status' => $status,
        ];

        return view('admin.foods.index', compact('items', 'filters'));
    }

    public function create(): View
    {
        return view('admin.foods.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', new \App\Rules\StartsWithLetterOrNumber()],
            'description' => ['nullable', 'string'],
            'price' => ['bail', 'required', 'numeric', 'between:0,99999999.99', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'status' => ['required', Rule::in(array_keys(FoodItem::SALE_STATUS_LABELS))],
            'image' => ['nullable', 'image', 'max:2048'],
            'components_text' => ['nullable', 'string', 'max:3000'],
        ]);

        $data['components'] = $this->parseComponents($data['components_text'] ?? '');
        unset($data['image'], $data['components_text']);
        if ($request->hasFile('image')) {
            /** @var UploadedFile $file */
            $file = $request->file('image');
            $data['image'] = $file->store('foods', 'public');
        }

        FoodItem::create($data);

        return redirect()->route('admin.foods.index')->with('success', 'Đã tạo dịch vụ/đồ ăn.');
    }

    public function edit(FoodItem $food): View
    {
        return view('admin.foods.edit', compact('food'));
    }

    public function update(Request $request, FoodItem $food): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', new \App\Rules\StartsWithLetterOrNumber()],
            'description' => ['nullable', 'string'],
            'price' => ['bail', 'required', 'numeric', 'between:0,99999999.99', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'status' => ['required', Rule::in(array_keys(FoodItem::SALE_STATUS_LABELS))],
            'image' => ['nullable', 'image', 'max:2048'],
            'components_text' => ['nullable', 'string', 'max:3000'],
        ]);

        $oldImage = $food->image;
        if (array_key_exists('components_text', $data)) {
            $data['components'] = $this->parseComponents($data['components_text'] ?? '');
        }
        unset($data['image'], $data['components_text']);
        if ($request->hasFile('image')) {
            /** @var UploadedFile $file */
            $file = $request->file('image');
            $data['image'] = $file->store('foods', 'public');
        }

        if ($data['status'] !== FoodItem::STATUS_PAUSED) $data['is_hidden'] = false;
        $food->update($data);
        if ($oldImage !== $food->image) $this->deleteUnusedImage($oldImage);

        return redirect()->route('admin.foods.index')->with('success', 'Đã cập nhật dịch vụ/đồ ăn.');
    }

    public function destroy(FoodItem $food): RedirectResponse
    {
        if ($food->orderItems()->exists()) {
            $food->update(['status' => FoodItem::STATUS_PAUSED]);
            return redirect()->route('admin.foods.index')->with('warning', 'Mục này đã có trong hóa đơn, hệ thống chỉ chuyển sang Ngưng bán.');
        }
        $oldImage = $food->image;
        $food->delete();
        $this->deleteUnusedImage($oldImage);
        return redirect()->route('admin.foods.index')->with('success', 'Đã xóa dịch vụ/đồ ăn.');
    }

    public function updateStatus(Request $request, FoodItem $food): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(FoodItem::SALE_STATUS_LABELS))]]);
        if ($data['status'] !== FoodItem::STATUS_PAUSED) {
            $data['is_hidden'] = false;
        }
        $food->update($data);

        return back()->with('success', 'Đã cập nhật trạng thái bán của '.$food->name.'.');
    }

    public function toggleVisibility(FoodItem $food): RedirectResponse
    {
        if ($food->status !== FoodItem::STATUS_PAUSED) {
            return back()->withErrors(['status' => 'Chỉ có thể ẩn sản phẩm đang ngưng bán.']);
        }

        $food->update(['is_hidden' => ! $food->is_hidden]);

        return back()->with('success', $food->is_hidden ? 'Đã ẩn sản phẩm khỏi trang bán.' : 'Đã hiện lại sản phẩm.');
    }
    private function deleteUnusedImage(?string $path): void
    {
        if ($path && str_starts_with($path, 'foods/') && !FoodItem::where('image', $path)->exists()) {
            Storage::disk('public')->delete($path);
        }
    }

    private function parseComponents(string $input): ?array
    {
        $lines = preg_split('/\R/u', trim($input));
        $lines = array_values(array_filter(array_map('trim', $lines ?: []), fn ($line) => $line !== ''));
        if ($lines === []) return null;
        if (count($lines) > 20) throw ValidationException::withMessages(['components_text' => 'Mỗi combo có tối đa 20 thành phần.']);

        $components = [];
        $names = [];
        foreach ($lines as $line) {
            if (! preg_match('/^([1-9]\d?)\s*\|\s*(.{1,150})$/u', $line, $matches)
                || (int) $matches[1] > 20 || trim($matches[2]) === '') {
                throw ValidationException::withMessages(['components_text' => 'Mỗi dòng nhập theo dạng 2|Nước ngọt, số lượng từ 1 đến 20.']);
            }
            $name = trim($matches[2]);
            if (! preg_match('/\A[\p{L}\p{N}]/u', $name)) {
                throw ValidationException::withMessages(['components_text' => 'Tên thành phần phải bắt đầu bằng chữ hoặc số.']);
            }
            $key = mb_strtolower($name);
            if (isset($names[$key])) throw ValidationException::withMessages(['components_text' => 'Không nhập trùng tên thành phần.']);
            $names[$key] = true;
            $components[] = ['name' => $name, 'quantity' => (int) $matches[1]];
        }

        return $components;
    }
}
