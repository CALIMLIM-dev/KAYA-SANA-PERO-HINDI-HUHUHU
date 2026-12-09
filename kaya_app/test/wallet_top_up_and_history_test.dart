import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:kaya_app/features/credits/widgets/top_up_section.dart';
import 'package:kaya_app/features/credits/widgets/wallet_history.dart';
import 'package:kaya_app/providers/credits_provider.dart';

import 'support/render_harness.dart';

/*
    The wallet's Top-up card and its history.

    The checklist and the packages are one card, and the history is grouped
    by day with a name for every kind of line - it used to print the raw
    database word for anything it did not know, such as job_duration.
*/
void main() {
  const rows = [
    ComparisonRow(label: '20 free barya every month', free: true, toppedUp: true),
    ComparisonRow(
        label: 'Apply to a job (2 barya, about 10 a month on free barya)',
        free: true,
        toppedUp: true),
    ComparisonRow(
        label: 'Boost a job or profile to the top (8 barya, 3 days)',
        free: false,
        toppedUp: true),
    ComparisonRow(
        label: 'Full profile shown to hirers when you apply',
        free: false,
        toppedUp: true),
  ];

  const packages = [
    CreditPackage(id: 1, name: 'Load', credits: 25, amountPhp: 50, passDays: 7,
        perks: ['Boost your job posts and your profile', 'Keep a job post up longer']),
    CreditPackage(id: 2, name: 'Regular', credits: 60, amountPhp: 90, fullPhp: 100, badge: '10% OFF', passDays: 30,
        perks: ['Boost your job posts and your profile', 'Your full profile shown to employers when you apply']),
    CreditPackage(id: 3, name: 'Business Starter', credits: 600, amountPhp: 600, badge: 'Best Value', passDays: 30),
  ];

  List<CreditEntry> entries() {
    final now = DateTime.now();
    return [
      CreditEntry(id: 1, delta: 100, balanceAfter: 134, reason: 'topup', isRefund: false, createdAt: now),
      CreditEntry(id: 2, delta: -8, balanceAfter: 34, reason: 'boost', isRefund: false,
          note: 'Rewire a sari-sari store in Barangay Nancayasan', createdAt: now),
      CreditEntry(id: 3, delta: -1, balanceAfter: 42, reason: 'job_duration', isRefund: false,
          createdAt: now.subtract(const Duration(days: 3))),
      CreditEntry(id: 4, delta: 20, balanceAfter: 43, reason: 'monthly_grant', isRefund: false,
          createdAt: now.subtract(const Duration(days: 3))),
    ];
  }

  Future<List<String>> pump(WidgetTester tester, Widget child,
      {double width = 412, double scale = 1.0}) async {
    final complaints = <String>[];
    final previous = FlutterError.onError;
    FlutterError.onError = (d) {
      if (d.exceptionAsString().contains('overflowed')) {
        complaints.add(d.exceptionAsString().split('\n').first);
        return;
      }
      previous?.call(d);
    };

    try {
      await RenderHarness.loadFonts(tester);
      RenderHarness.stubPlatformChannels(tester);
      tester.view.physicalSize = Size(width * 2, 6000);
      tester.view.devicePixelRatio = 2.0;
      addTearDown(tester.view.reset);

      await tester.pumpWidget(MediaQuery(
        data: MediaQueryData.fromView(tester.view)
            .copyWith(textScaler: TextScaler.linear(scale)),
        child: MaterialApp(
          home: Scaffold(
            body: SingleChildScrollView(
              padding: const EdgeInsets.all(16),
              child: child,
            ),
          ),
        ),
      ));
      await tester.pump();
    } finally {
      FlutterError.onError = previous;
    }
    return complaints;
  }

  Widget topUp({bool toppedUp = false, void Function(CreditPackage)? onBuy}) =>
      TopUpSection(
        packages: packages,
        rows: rows,
        hasToppedUp: toppedUp,
        passUntil: toppedUp ? DateTime(2026, 12, 30) : null,
        buying: false,
        onBuy: onBuy ?? (_) {},
      );

  testWidgets('the checklist and the packages are one card', (tester) async {
    await pump(tester, topUp());

    expect(find.text('Each package opens Top-up features for a number of days.'), findsOneWidget);
    expect(find.text('Boost a job or profile to the top (8 barya, 3 days)'),
        findsOneWidget);
    expect(find.text('₱600'), findsOneWidget);
    expect(find.text('Active'), findsNothing);
  });

  /*
      The panel: the features and benefits of each package told apart, to
      justify the price differences. Each card says what it gives and for how
      long, and a sale shows the old price and how much is off.
  */
  testWidgets('each package says what it gives, for how long, and any sale', (tester) async {
    await pump(tester, topUp());

    expect(find.text('Top-up features for 7 days'), findsOneWidget);
    expect(find.text('Top-up features for 30 days'), findsNWidgets(2));
    expect(find.text('Your full profile shown to employers when you apply'), findsOneWidget);
    expect(find.text('10% OFF'), findsOneWidget);
    expect(find.text('₱100'), findsOneWidget, reason: 'the old price, crossed out');
    expect(find.text('Buy for ₱90'), findsOneWidget);
    expect(find.text('Best Value'), findsOneWidget);
  });

  testWidgets('an account that topped up is told it has it', (tester) async {
    await pump(tester, topUp(toppedUp: true));

    expect(find.text('Active'), findsOneWidget);
    expect(find.text('Your Top-up features run until Dec 30, 2026.'), findsOneWidget);
  });

  // A cheaper package bought during a better one is said as its own stretch.
  testWidgets('two stretches are said with their own dates', (tester) async {
    await pump(tester, TopUpSection(
      packages: packages,
      rows: rows,
      hasToppedUp: true,
      passUntil: DateTime(2027, 2, 5),
      passSteps: [(name: 'Negosyo', until: DateTime(2027, 1, 29)), (name: 'Load', until: DateTime(2027, 2, 5))],
      buying: false,
      onBuy: (_) {},
    ));

    expect(find.text('Your Negosyo features run until Jan 29, 2027, then your Load features until Feb 5, 2027.'),
        findsOneWidget);
  });

  testWidgets('a package button buys that package', (tester) async {
    CreditPackage? bought;
    await pump(tester, topUp(onBuy: (p) => bought = p));

    await tester.tap(find.text('Buy for ₱90'));
    expect(bought?.id, 2);
  });

  testWidgets('history names every line and groups it by day', (tester) async {
    await pump(tester, WalletHistory(entries: entries(), loading: false));

    expect(find.text('Today'), findsOneWidget);
    expect(find.text('Boosted to the Top'), findsOneWidget);
    expect(find.text('Kept a Job Post Up Longer'), findsOneWidget);
    expect(find.text('job_duration'), findsNothing);
    expect(find.text('Balance 134'), findsOneWidget);
  });

  testWidgets('the Received filter hides what was spent', (tester) async {
    await pump(tester, WalletHistory(entries: entries(), loading: false));

    await tester.tap(find.text('Received').last);
    await tester.pump();

    expect(find.text('Topped Up'), findsOneWidget);
    expect(find.text('Boosted to the Top'), findsNothing);
  });

  testWidgets('the wallet shows only the newest lines, no totals or filter',
      (tester) async {
    await pump(tester,
        WalletHistory(entries: entries(), loading: false, previewRows: 3));

    expect(find.text('Topped Up'), findsOneWidget);
    expect(find.text('Kept a Job Post Up Longer'), findsOneWidget);
    // The fourth line lives on the history screen.
    expect(find.text('Free monthly Barya'), findsNothing);
    expect(find.text('Spent'), findsNothing);
    expect(find.text('All'), findsNothing);
  });

  for (final width in <double>[412, 360, 320]) {
    for (final scale in <double>[1.0, 1.3]) {
      testWidgets('fits ${width.toInt()}px at scale $scale', (tester) async {
        final complaints = await pump(
          tester,
          Column(children: [
            topUp(toppedUp: true),
            const SizedBox(height: 16),
            WalletHistory(entries: entries(), loading: false),
          ]),
          width: width,
          scale: scale,
        );

        expect(find.text('₱600'), findsOneWidget);
        expect(find.text('Kept a Job Post Up Longer'), findsOneWidget);
        expect(complaints, isEmpty, reason: complaints.join('\n'));
      });
    }
  }
}
