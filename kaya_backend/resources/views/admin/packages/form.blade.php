@php
    $input = 'w-full px-3 py-2 border border-slate-300 rounded-lg text-sm';
    $label = 'block text-xs font-medium text-slate-600 mb-1';
    $v = fn (string $field, $default = null) => old($field, $package?->{$field} ?? $default);
@endphp
<form method="POST" action="{{ $action }}" class="grid grid-cols-4 gap-4">
    @csrf
    <label class="col-span-2"><span class="{{ $label }}">Name</span>
        <input name="name" value="{{ $v('name') }}" maxlength="60" required class="{{ $input }}"></label>
    <label><span class="{{ $label }}">Barya</span>
        <input type="number" name="credits" value="{{ $v('credits') }}" min="1" required class="{{ $input }}"></label>
    <label><span class="{{ $label }}">Price (P)</span>
        <input type="number" name="price" value="{{ old('price', $package ? $package->amount_centavos / 100 : null) }}" min="1" step="1" required class="{{ $input }}"></label>

    <label><span class="{{ $label }}">Discount (% off)</span>
        <input type="number" name="discount_percent" value="{{ $v('discount_percent', 0) }}" min="0" max="90" class="{{ $input }}"></label>
    <label><span class="{{ $label }}">Badge (optional)</span>
        <input name="badge" value="{{ $v('badge') }}" maxlength="20" placeholder="e.g. Best Value" class="{{ $input }}"></label>
    <label><span class="{{ $label }}">Features</span>
        <select name="level" class="{{ $input }}">
            @foreach ($levels as $level => $what)
                <option value="{{ $level }}" @selected((int) $v('level', 1) === $level)>Level {{ $level }}</option>
            @endforeach
        </select></label>
    <label><span class="{{ $label }}">Feature days</span>
        <input type="number" name="pass_days" value="{{ $v('pass_days', 30) }}" min="1" max="365" required class="{{ $input }}"></label>

    <label><span class="{{ $label }}">For</span>
        <select name="audience" class="{{ $input }}">
            @foreach (['all' => 'Everyone', 'individual' => 'People only', 'business' => 'Verified businesses only'] as $key => $text)
                <option value="{{ $key }}" @selected($v('audience', 'all') === $key)>{{ $text }}</option>
            @endforeach
        </select></label>
    <label><span class="{{ $label }}">Google Play product ID</span>
        <input name="play_product_id" value="{{ $v('play_product_id') }}" maxlength="100" class="{{ $input }}"></label>
    <label><span class="{{ $label }}">Order</span>
        <input type="number" name="sort_order" value="{{ $v('sort_order', 0) }}" min="0" class="{{ $input }}"></label>
    <label class="flex items-end gap-2 pb-2 text-sm text-slate-700">
        <input type="hidden" name="is_active" value="0">
        <input type="checkbox" name="is_active" value="1" @checked((bool) $v('is_active', true))> On sale
    </label>

    <div class="col-span-4">
        <button class="px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium">{{ $button }}</button>
    </div>
</form>
