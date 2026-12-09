import 'package:flutter/material.dart';

import '../../../core/constants/app_colors.dart';
import '../../../core/constants/credits.dart';
import '../../../providers/credits_provider.dart';
import 'plan_comparison.dart';

/*
    Top-up, as one card: what it is, what it adds, and the packages.

    The checklist used to sit above the packages as its own section, so the
    reason to buy and the place to buy were two separate things on the
    screen. Here they are one card: a header that says whether this account
    has it, the Free and Top-up table, then the packages.

    Each package adds Barya and opens Top-up features for its days, and a
    bigger one opens more (TopUpPass on the server). Each card says what it
    gives, so the difference in price has a reason on the same card.
*/
class TopUpSection extends StatelessWidget {
  const TopUpSection({
    super.key,
    required this.packages,
    required this.rows,
    required this.hasToppedUp,
    this.passUntil,
    this.passSteps = const [],
    required this.buying,
    required this.onBuy,
    this.priceFor,
    this.note = 'Top-ups are free while KAYA is in testing. No payment is taken.',
  });

  /// The line under the packages: how a top-up is paid.
  final String note;

  final List<CreditPackage> packages;
  final List<ComparisonRow> rows;
  final bool hasToppedUp;

  /// When the Top-up features running now end.
  final DateTime? passUntil;

  /// Stretch by stretch, so a cheaper package queued after a better one is
  /// not read as the better one lasting longer.
  final List<({String name, DateTime until})> passSteps;
  final bool buying;
  final void Function(CreditPackage package) onBuy;

  /// Google Play's own price for a package, when buying through Play.
  final String? Function(CreditPackage package)? priceFor;

  @override
  Widget build(BuildContext context) {
    return Container(
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: AppColors.primary.withValues(alpha: 0.18)),
        boxShadow: [
          BoxShadow(
            color: AppColors.primary.withValues(alpha: 0.08),
            blurRadius: 14,
            offset: const Offset(0, 4),
          ),
        ],
      ),
      clipBehavior: Clip.antiAlias,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          _header(),
          if (rows.isNotEmpty)
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
              child: PlanComparison(rows: rows),
            ),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 18, 16, 6),
            child: Text(
              hasToppedUp ? 'Add More ${Credits.plural}' : 'Choose a Package',
              style: const TextStyle(
                fontSize: 14,
                fontWeight: FontWeight.w700,
                color: AppColors.neutral900,
              ),
            ),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 0),
            child: packages.isEmpty ? _noPackages() : _grid(),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 16),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Icon(Icons.info_outline, size: 15, color: AppColors.neutral500),
                const SizedBox(width: 6),
                Expanded(
                  child: Text(
                    note,
                    style: const TextStyle(fontSize: 12, color: AppColors.neutral500),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _header() {
    return Container(
      padding: const EdgeInsets.fromLTRB(16, 16, 16, 16),
      decoration: const BoxDecoration(
        gradient: LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [AppColors.primary, AppColors.primaryDark],
        ),
      ),
      child: Row(
        children: [
          Container(
            width: 42,
            height: 42,
            decoration: BoxDecoration(
              color: Colors.white.withValues(alpha: 0.16),
              shape: BoxShape.circle,
            ),
            child: const Icon(Icons.workspace_premium_outlined,
                color: Colors.white, size: 24),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text(
                  'Top-up',
                  style: TextStyle(
                    fontSize: 17,
                    fontWeight: FontWeight.w700,
                    color: Colors.white,
                  ),
                ),
                const SizedBox(height: 2),
                Text(
                  !hasToppedUp
                      ? 'Each package opens Top-up features for a number of days.'
                      : passSteps.isNotEmpty
                          ? _steps()
                          : passUntil != null
                              ? 'Your Top-up features run until ${_date(passUntil!)}.'
                              : 'Your Top-up features are on.',
                  style: TextStyle(
                    fontSize: 12.5,
                    color: Colors.white.withValues(alpha: 0.88),
                  ),
                ),
              ],
            ),
          ),
          if (hasToppedUp)
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
              decoration: BoxDecoration(
                color: Colors.white,
                borderRadius: BorderRadius.circular(20),
              ),
              child: const Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Icon(Icons.check, size: 14, color: AppColors.primary),
                  SizedBox(width: 4),
                  Text(
                    'Active',
                    style: TextStyle(
                      fontSize: 12,
                      fontWeight: FontWeight.w700,
                      color: AppColors.primary,
                    ),
                  ),
                ],
              ),
            ),
        ],
      ),
    );
  }

  static const _months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

  static String _date(DateTime d) => '${_months[d.month - 1]} ${d.day}, ${d.year}';

  /// "Your Negosyo features run until Jan 29, 2027, then your Load features until Feb 5, 2027."
  String _steps() {
    final parts = [
      for (final (i, s) in passSteps.indexed)
        i == 0
            ? 'Your ${s.name} features run until ${_date(s.until)}'
            : 'then your ${s.name} features until ${_date(s.until)}',
    ];
    return '${parts.join(', ')}.';
  }

  static String _peso(double v) => '₱${v.toStringAsFixed(0)}';

  /// One package a row, each saying what it gives.
  Widget _grid() {
    return Column(
      children: [
        for (final (i, p) in packages.indexed) ...[
          if (i > 0) const SizedBox(height: 10),
          _packageTile(p),
        ],
      ],
    );
  }

  Widget _packageTile(CreditPackage package) {
    // Google Play's own price when buying through Play; a sale shows only
    // where KAYA sets the price.
    final playPrice = priceFor?.call(package);
    final onSale = playPrice == null && package.fullPhp != null;

    return Container(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
      decoration: BoxDecoration(
        color: AppColors.primary.withValues(alpha: 0.04),
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: AppColors.primary.withValues(alpha: 0.14)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  package.name,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700, color: AppColors.neutral900),
                ),
              ),
              if (package.badge != null && (playPrice == null || package.fullPhp == null)) _badge(package.badge!),
            ],
          ),
          const SizedBox(height: 6),
          Row(
            crossAxisAlignment: CrossAxisAlignment.end,
            children: [
              const Icon(Credits.icon, color: AppColors.primary, size: 18),
              const SizedBox(width: 4),
              Text(
                '${package.credits} ${Credits.plural}',
                style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800, color: AppColors.neutral900),
              ),
              const Spacer(),
              if (onSale)
                Padding(
                  padding: const EdgeInsets.only(right: 6, bottom: 2),
                  child: Text(
                    _peso(package.fullPhp!),
                    style: const TextStyle(
                      fontSize: 13,
                      color: AppColors.neutral500,
                      decoration: TextDecoration.lineThrough,
                    ),
                  ),
                ),
              Text(
                playPrice ?? _peso(package.amountPhp),
                style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700, color: AppColors.neutral900),
              ),
            ],
          ),
          if (package.passDays > 0) ...[
            const SizedBox(height: 10),
            Text(
              'Top-up features for ${package.passDays} ${package.passDays == 1 ? 'day' : 'days'}',
              style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600, color: AppColors.neutral700),
            ),
            const SizedBox(height: 4),
            for (final perk in package.perks)
              Padding(
                padding: const EdgeInsets.only(top: 3),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Padding(
                      padding: EdgeInsets.only(top: 1),
                      child: Icon(Icons.check, size: 15, color: AppColors.primary),
                    ),
                    const SizedBox(width: 6),
                    Expanded(
                      child: Text(perk, style: const TextStyle(fontSize: 12.5, color: AppColors.neutral700, height: 1.3)),
                    ),
                  ],
                ),
              ),
          ],
          const SizedBox(height: 12),
          SizedBox(
            width: double.infinity,
            child: ElevatedButton(
              onPressed: buying ? null : () => onBuy(package),
              style: ElevatedButton.styleFrom(
                backgroundColor: AppColors.primary,
                foregroundColor: Colors.white,
                elevation: 0,
                padding: const EdgeInsets.symmetric(vertical: 10),
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8)),
                textStyle: const TextStyle(fontSize: 13.5, fontWeight: FontWeight.w700),
              ),
              child: Text('Buy for ${playPrice ?? _peso(package.amountPhp)}'),
            ),
          ),
        ],
      ),
    );
  }

  /// "10% OFF" or the admin's own word, beside the name.
  Widget _badge(String text) => Container(
        margin: const EdgeInsets.only(left: 8),
        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
        decoration: BoxDecoration(
          color: AppColors.primary,
          borderRadius: BorderRadius.circular(20),
        ),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Icon(Icons.local_offer_outlined, size: 12, color: Colors.white),
            const SizedBox(width: 4),
            Text(text, style: const TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: Colors.white)),
          ],
        ),
      );

  Widget _noPackages() {
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: AppColors.neutral50,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: AppColors.neutral200),
      ),
      child: Text(
        'No packages right now. You can still use your free monthly ${Credits.plural}.',
        style: const TextStyle(fontSize: 13, color: AppColors.neutral600),
      ),
    );
  }
}
