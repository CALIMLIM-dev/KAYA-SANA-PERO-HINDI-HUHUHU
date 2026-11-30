@extends('admin.layouts.app')
@section('page-title', 'Packages')

@section('content')
@php
    $input = 'w-full px-3 py-2 border border-slate-300 rounded-lg text-sm';
    $label = 'block text-xs font-medium text-slate-600 mb-1';
    $audiences = ['all' => 'Everyone', 'individual' => 'People only', 'business' => 'Verified businesses only'];
@endphp

@if ($errors->any())
    <div class="mb-4 px-4 py-3 rounded-lg bg-red-50 text-red-700 text-sm border border-red-200">{{ $errors->first() }}</div>
@endif

<div class="bg-white rounded-xl border border-slate-200 mb-6">
    <div class="px-5 py-4 border-b border-slate-100">
        <h3 class="text-sm font-semibold text-slate-700">Packages</h3>
        <p class="text-xs text-slate-500 mt-1">What people can buy. Each one adds Barya and opens Top-up features for its days. A discount lowers the price charged and shows on the package. Google Play prices are set in the Play Console.</p>
    </div>
    <table class="w-full text-sm">
        <thead class="text-left text-xs text-slate-400">
            <tr><th class="py-3 px-5">Package</th><th class="px-3">Barya</th><th class="px-3">Price</th><th class="px-3">Features</th><th class="px-3">Days</th><th class="px-3">For</th><th class="px-3">Status</th><th class="px-5"></th></tr>
        </thead>
        <tbody>
            @forelse ($packages as $p)
                <tr class="border-t border-slate-100 align-top">
                    <td class="py-3 px-5 font-medium text-slate-800">
                        {{ $p->name }}
                        @if ($p->badge || $p->discount_percent)
                            <span class="ml-1 text-xs px-2 py-0.5 rounded-full bg-blue-50 text-blue-700">{{ $p->badge ?: $p->discount_percent . '% OFF' }}</span>
                        @endif
                    </td>
                    <td class="px-3 py-3 tabular-nums">{{ number_format($p->credits) }}</td>
                    <td class="px-3 py-3 tabular-nums">
                        P{{ number_format($p->amountPhp()) }}
                        @if ($p->discount_percent) <span class="text-xs text-slate-400 line-through">P{{ number_format($p->amount_centavos / 100) }}</span> @endif
                    </td>
                    <td class="px-3 py-3">Level {{ $p->level }}</td>
                    <td class="px-3 py-3 tabular-nums">{{ $p->pass_days }}</td>
                    <td class="px-3 py-3 text-slate-600">{{ $audiences[$p->audience ?? 'all'] ?? $p->audience }}</td>
                    <td class="px-3 py-3">
                        <span class="text-xs px-2 py-0.5 rounded-full {{ $p->is_active ? 'badge-verified' : 'bg-slate-100 text-slate-500' }}">{{ $p->is_active ? 'On sale' : 'Off' }}</span>
                    </td>
                    <td class="px-5 py-3 text-right">
                        <button type="button" onclick="document.getElementById('edit-{{ $p->id }}').classList.toggle('hidden')" class="text-blue-600 text-sm font-medium">Edit</button>
                    </td>
                </tr>
                <tr id="edit-{{ $p->id }}" class="hidden border-t border-slate-100 bg-slate-50">
                    <td colspan="8" class="px-5 py-4">
                        @include('admin.packages.form', ['package' => $p, 'action' => route('admin.packages.update', $p), 'button' => 'Save'])
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-5 py-6 text-slate-500">No packages yet.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="bg-white rounded-xl border border-slate-200 p-5">
    <h3 class="text-sm font-semibold text-slate-700 mb-4">Add a Package</h3>
    @include('admin.packages.form', ['package' => null, 'action' => route('admin.packages.store'), 'button' => 'Add Package'])
</div>

<div class="mt-6 bg-white rounded-xl border border-slate-200 p-5">
    <h3 class="text-sm font-semibold text-slate-700 mb-2">Feature Levels</h3>
    <dl class="text-sm space-y-1">
        @foreach ($levels as $level => $what)
            <div><dt class="inline font-medium text-slate-700">Level {{ $level }}:</dt> <dd class="inline text-slate-600">{{ $what }}{{ $level > 1 ? ', plus everything below' : '' }}</dd></div>
        @endforeach
    </dl>
</div>
@endsection
