<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What a top-up costs.
 *
 * Price and credit count are read from here at checkout and never from the
 * request, so a tampered payload cannot buy 500 credits for one peso.
 */
class CreditPackage extends Model
{
    protected $fillable = ['name', 'play_product_id', 'credits', 'level', 'pass_days', 'amount_centavos', 'discount_percent', 'badge', 'audience', 'is_active', 'sort_order'];

    public const AUDIENCE_ALL = 'all';
    public const AUDIENCE_INDIVIDUAL = 'individual';
    public const AUDIENCE_BUSINESS = 'business';

    /*
        The bundles one account may buy.

        Business tiers are larger and cheaper per credit, and are shown only
        to a verified company. Offering them to everyone would make the
        individual tiers pointless, since nothing would stop a single worker
        buying 3,500 credits at ₱0.80 instead of 25 at ₱2.00 — and the
        discount exists for volume, not for whoever scrolls furthest.

        Unverified and individual accounts see the same list they see today.
    */
    public function scopeForAudience($query, bool $isVerifiedBusiness)
    {
        return $isVerifiedBusiness
            ? $query->whereIn('audience', [self::AUDIENCE_ALL, self::AUDIENCE_BUSINESS])
            : $query->whereIn('audience', [self::AUDIENCE_ALL, self::AUDIENCE_INDIVIDUAL]);
    }

    protected $casts = [
        'credits' => 'integer',
        // Centavos, so no rounding error can creep in.
        'amount_centavos' => 'integer',
        'discount_percent' => 'integer',
        'level' => 'integer',
        'pass_days' => 'integer',
        'is_active' => 'boolean',
    ];

    /** What is charged: the price less any discount, in whole pesos. */
    public function priceCentavos(): int
    {
        return (int) (round($this->amount_centavos * (100 - min(90, $this->discount_percent)) / 100 / 100) * 100);
    }

    /**
     * The features this package opens: its level's and every level below.
     *
     * @return list<string>
     */
    public function perks(): array
    {
        $perks = [];
        for ($l = 1; $l <= $this->level; $l++) {
            $perks = [...$perks, ...(array) config("kaya.passes.perks.{$l}", [])];
        }

        return $perks;
    }

    /** Pesos charged, for display only — never for arithmetic. */
    public function amountPhp(): float
    {
        return $this->priceCentavos() / 100;
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }
}
