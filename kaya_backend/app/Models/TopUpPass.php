<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/*
    The Top-up features one purchase opened, and until when.

    A package's level says which features (config kaya.passes.features), its
    pass days say for how long. An account has the features of its highest
    pass running now. A pass bought while one of the same or a higher level is
    running starts when that one ends, so buying again adds days and never
    wastes them; a lower one bought meanwhile runs alongside.
*/
class TopUpPass extends Model
{
    protected $fillable = ['user_id', 'credit_payment_id', 'level', 'starts_at', 'ends_at'];

    protected $casts = [
        'level' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public static function grant(User $user, int $level, int $days, ?int $paymentId = null): self
    {
        $after = static::where('user_id', $user->id)->where('level', '>=', $level)
            ->where('ends_at', '>', now())->max('ends_at');
        $start = $after ? max(now(), \Illuminate\Support\Carbon::parse($after)) : now();

        return static::create([
            'user_id' => $user->id,
            'credit_payment_id' => $paymentId,
            'level' => max(1, $level),
            'starts_at' => $start,
            'ends_at' => $start->copy()->addDays(max(1, $days)),
        ]);
    }

    public function payment()
    {
        return $this->belongsTo(CreditPayment::class, 'credit_payment_id');
    }

    /**
     * What runs from now, stretch by stretch: a cheaper package bought during
     * a better one waits for it, so one end date would say the full features
     * last longer than they do.
     *
     * @return list<array{level: int, until: \Illuminate\Support\Carbon, name: string}>
     */
    public static function timeline(int $userId): array
    {
        $passes = static::with('payment.package:id,name')->where('user_id', $userId)
            ->where('ends_at', '>', now())->orderBy('starts_at')->get();

        $steps = [];
        $t = now();
        while (count($steps) < 20) {
            $covering = $passes->filter(fn ($p) => $p->starts_at->lte($t) && $p->ends_at->gt($t));
            if ($covering->isEmpty()) {
                break;
            }
            $level = (int) $covering->max('level');

            // This level, for as long as passes of it or higher follow on without a gap.
            $end = $t;
            do {
                $next = $passes->filter(fn ($p) => $p->level >= $level && $p->starts_at->lte($end) && $p->ends_at->gt($end))->max('ends_at');
                if ($next) {
                    $end = $next;
                }
            } while ($next);

            // Unless a better one starts first.
            $higher = $passes->filter(fn ($p) => $p->level > $level && $p->starts_at->gt($t) && $p->starts_at->lt($end))->min('starts_at');
            if ($higher) {
                $end = $higher;
            }

            $steps[] = [
                'level' => $level,
                'until' => $end,
                'name' => $covering->firstWhere('level', $level)?->payment?->package?->name ?? 'Top-up',
            ];
            $t = $end;
        }

        return $steps;
    }

    /** The passes running now. */
    public function scopeRunning($query)
    {
        return $query->where('starts_at', '<=', now())->where('ends_at', '>', now());
    }

    /** The level running now, 0 for none. */
    public static function levelOf(int $userId): int
    {
        return (int) static::running()->where('user_id', $userId)->max('level');
    }

    /**
     * Levels running now for many accounts, in one query.
     *
     * @return array<int, int> user id => level
     */
    public static function levelsAmong(iterable $userIds): array
    {
        $ids = collect($userIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return static::running()->whereIn('user_id', $ids)
            ->selectRaw('user_id, MAX(level) as level')->groupBy('user_id')
            ->pluck('level', 'user_id')->map(fn ($l) => (int) $l)->all();
    }

    /** When the features of this level or higher run out, or null with none running. */
    public static function until(int $userId, int $level = 1): ?\Illuminate\Support\Carbon
    {
        $passes = static::where('user_id', $userId)->where('level', '>=', $level)->where('ends_at', '>', now())
            ->orderBy('starts_at')->get(['starts_at', 'ends_at']);

        // Back to back passes are one stretch; a gap ends it.
        $end = null;
        foreach ($passes as $p) {
            if ($end === null) {
                if ($p->starts_at->gt(now())) {
                    return null;
                }
                $end = $p->ends_at;
            } elseif ($p->starts_at->lte($end)) {
                $end = $p->ends_at->gt($end) ? $p->ends_at : $end;
            }
        }

        return $end;
    }
}
