<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAction;
use App\Models\CreditPackage;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/*
    The top-up packages: what each costs, what it gives, and any sale.

    Packages are never deleted - a payment points at the one it bought -
    so one that should not be sold any more is turned off.
*/
class PackageController extends Controller
{
    public function index()
    {
        return view('admin.packages.index', [
            'packages' => CreditPackage::orderBy('sort_order')->orderBy('id')->get(),
            'levels' => $this->levels(),
        ]);
    }

    public function store(Request $request)
    {
        $package = CreditPackage::create($this->fields($request));
        AdminAction::record('package.created', 'credit_package', $package->id, "Added the {$package->name} package");

        return back()->with('success', "{$package->name} added.");
    }

    public function update(Request $request, CreditPackage $package)
    {
        $package->update($this->fields($request, $package));
        AdminAction::record('package.updated', 'credit_package', $package->id, "Changed the {$package->name} package");

        return back()->with('success', "{$package->name} saved.");
    }

    private function fields(Request $request, ?CreditPackage $package = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'credits' => ['required', 'integer', 'min:1', 'max:100000'],
            'price' => ['required', 'numeric', 'min:1', 'max:100000'],
            'discount_percent' => ['nullable', 'integer', 'min:0', 'max:90'],
            'badge' => ['nullable', 'string', 'max:20'],
            'level' => ['required', 'integer', Rule::in(array_keys($this->levels()))],
            'pass_days' => ['required', 'integer', 'min:1', 'max:365'],
            'audience' => ['required', Rule::in([CreditPackage::AUDIENCE_ALL, CreditPackage::AUDIENCE_INDIVIDUAL, CreditPackage::AUDIENCE_BUSINESS])],
            'play_product_id' => ['nullable', 'string', 'max:100', Rule::unique('credit_packages', 'play_product_id')->ignore($package?->id)],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        return [
            'name' => trim($data['name']),
            'credits' => (int) $data['credits'],
            // Whole pesos, kept in centavos like every amount.
            'amount_centavos' => (int) round($data['price']) * 100,
            'discount_percent' => (int) ($data['discount_percent'] ?? 0),
            'badge' => filled($data['badge'] ?? null) ? trim($data['badge']) : null,
            'level' => (int) $data['level'],
            'pass_days' => (int) $data['pass_days'],
            'audience' => $data['audience'],
            'play_product_id' => filled($data['play_product_id'] ?? null) ? trim($data['play_product_id']) : null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => $request->boolean('is_active'),
        ];
    }

    /** Level => what it opens, as the admin reads it. */
    private function levels(): array
    {
        $out = [];
        foreach ((array) config('kaya.passes.perks') as $level => $perks) {
            $out[(int) $level] = $perks === [] ? 'The same features, meant for longer passes' : implode('; ', $perks);
        }

        return $out;
    }
}
