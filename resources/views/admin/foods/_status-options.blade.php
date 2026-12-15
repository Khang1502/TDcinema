@foreach(\App\Models\FoodItem::SALE_STATUS_LABELS as $value => $label)
    <option value="{{ $value }}" @selected($selectedStatus === $value)>{{ $label }}</option>
@endforeach
