<div class="space-y-4">
    <div>
        <label class="block text-sm text-slate-300 mb-1">Tên dịch vụ</label>
        <input type="text" name="name" value="{{ old('name', $food->name ?? '') }}" class="svc-input" required>
    </div>
    <div>
        <label class="block text-sm text-slate-300 mb-1">Mô tả</label>
        <textarea name="description" class="svc-input" rows="3" placeholder="Mô tả ngắn...">{{ old('description', $food->description ?? '') }}</textarea>
    </div>
    <div>
        <label for="food-components" class="block text-sm text-slate-300 mb-1">Thành phần mỗi combo</label>
        <textarea id="food-components" name="components_text" class="svc-input" rows="4" placeholder="1|Bắp lớn&#10;2|Nước ngọt" aria-describedby="food-components-help">{{ old('components_text', collect($food->components ?? [])->map(fn ($part) => $part['quantity'].'|'.$part['name'])->implode("\n")) }}</textarea>
        <p id="food-components-help" class="text-xs text-slate-400 mt-1">Mỗi dòng là số lượng|tên món. Để trống nếu sản phẩm được giao nguyên phần. Đơn đã bán giữ nguyên thành phần cũ.</p>
    </div>
    <div class="grid md:grid-cols-2 gap-4">
        <div>
            <label class="block text-sm text-slate-300 mb-1">Giá (VND)</label>
            <input type="number" step="0.01" min="0" max="99999999.99" name="price" value="{{ old('price', $food->price ?? 0) }}" class="svc-input" required>
        </div>
        <div>
            <label class="block text-sm text-slate-300 mb-1">Trạng thái</label>
            <select name="status" class="svc-select" required>
                @include('admin.foods._status-options', ['selectedStatus' => old('status', $food->status ?? 'available')])
            </select>
        </div>
    </div>
    <div>
        <div>
            <label class="block text-sm text-slate-300 mb-1">Ảnh sản phẩm</label>
            @include('admin.partials.image-upload', ['fieldName' => 'image', 'fieldLabel' => 'Ảnh sản phẩm', 'storedPath' => $food->image ?? null, 'storedUrl' => isset($food) ? $food->imageUrl() : null, 'uploadHint' => 'JPG, PNG, WebP hoặc GIF · Tối đa 2MB.', 'previewClass' => 'is-product'])
        </div>
    </div>
</div>
