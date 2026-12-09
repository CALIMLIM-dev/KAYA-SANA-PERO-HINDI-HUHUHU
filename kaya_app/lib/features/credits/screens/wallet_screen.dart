import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import '../../../core/widgets/loading.dart';

import '../../../core/constants/app_colors.dart';
import '../../../core/constants/credits.dart';
import '../../../core/navigation/app_router.dart';
import '../../../core/widgets/app_toast.dart';
import '../../../core/widgets/hint_bubble.dart';
import '../../../core/widgets/kaya_popup.dart';
import '../../../core/widgets/verify_gate.dart';
import '../../../providers/auth_provider.dart';
import '../../../providers/credits_provider.dart';
import '../../legal/data/legal_documents.dart';
import '../../legal/screens/legal_screen.dart';
import '../widgets/top_up_section.dart';
import 'gcash_pay_screen.dart';
import 'receipt_screen.dart';
import '../widgets/wallet_history.dart';

/// The wallet: what you have, what it costs, and how to get more.
class WalletScreen extends StatefulWidget {
  const WalletScreen({super.key});

  @override
  State<WalletScreen> createState() => _WalletScreenState();
}

class _WalletScreenState extends State<WalletScreen> with WidgetsBindingObserver {
  bool _buying = false;
  /// Which gift is being claimed, or null. A single boolean spun both
  /// buttons at once, which made it look as though both were being taken.
  String? _claiming;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      if (!mounted) return;
      final credits = context.read<CreditsProvider>();
      final userId = context.read<AuthProvider>().user?['id'];
      _credits = credits..addListener(_onPlayMessage);
      _seenPlayMessage = credits.playMessageSeq;
      await credits.refresh();
      credits.loadHistory();
      // On the Play Store: prices from Google Play, and any purchase left
      // unfinished (paid while offline) is credited now.
      if (userId is int) await credits.startPlay(userId);
    });
  }

  CreditsProvider? _credits;
  int _seenPlayMessage = 0;

  /// A Google Play purchase's outcome, said once.
  void _onPlayMessage() {
    final credits = _credits;
    if (!mounted || credits == null || credits.playMessageSeq == _seenPlayMessage) return;
    _seenPlayMessage = credits.playMessageSeq;
    final message = credits.playMessage;
    if (message == null) return;
    credits.playMessageIsError ? AppToast.error(context, message) : AppToast.success(context, message);
    if (!credits.playMessageIsError) credits.loadHistory();
  }

  @override
  void dispose() {
    _credits?.removeListener(_onPlayMessage);
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  // The balance can change while the app is away (a grant, a refund), so
  // coming back is when to ask again.
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && mounted) {
      context.read<CreditsProvider>().refresh();
      context.read<CreditsProvider>().loadHistory();
    }
  }

  Future<void> _claim(String type) async {
    if (_claiming != null) return;
    setState(() => _claiming = type);

    final credits = context.read<CreditsProvider>();
    final claimed = await credits.claim(type);

    if (!mounted) return;
    setState(() => _claiming = null);

    if (claimed > 0) {
      AppToast.success(context, 'You got $claimed ${Credits.plural}.');
      await credits.loadHistory();
      return;
    }

    // Somebody else's tap won the race, or the account is not eligible.
    AppToast.info(context, credits.error ?? 'Nothing to claim.');
  }

  Future<void> _buy(CreditPackage package) async {
    if (_buying) return;

    // Topping up is spending, and the server refuses it unverified.
    if (!await ensureVerified(context, action: 'top up')) return;
    if (!mounted) return;
    setState(() => _buying = true);

    final credits = context.read<CreditsProvider>();

    // Paid to KAYA's GCash QR. One top-up waits to be checked at a time.
    if (credits.usesGcash) {
      setState(() => _buying = false);
      final waiting = credits.gcashWaiting;
      if (waiting != null) {
        AppToast.info(context,
            'Your top-up ${waiting['receipt_no']} is still being checked. You can top up again once it is confirmed.');
        return;
      }
      final receipt = await showKayaPopup<Map<String, dynamic>>(
        context,
        builder: (_) => GcashPayForm(package: package),
      );
      if (!mounted) return;
      if (receipt != null) {
        await showReceipt(context, receipt, justPaid: true);
        if (mounted) await credits.loadHistory();
      }
      return;
    }

    // On the Play Store, Google Play takes the payment; the outcome arrives
    // through _onPlayMessage once the server has credited it.
    if (credits.usesPlay) {
      final problem = await credits.buyWithPlay(package);
      if (!mounted) return;
      setState(() => _buying = false);
      if (problem != null) AppToast.error(context, problem);
      return;
    }

    final message = await credits.topUp(package.id);

    if (!mounted) return;
    setState(() => _buying = false);

    if (message == null) {
      AppToast.error(context, credits.error ?? 'Could not top up. Please try again.');
      return;
    }

    AppToast.success(context, message);
    await credits.loadHistory();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.background,
      appBar: AppBar(
        backgroundColor: AppColors.primary,
        foregroundColor: Colors.white,
        elevation: 0,
        title: const Text('My Wallet', style: TextStyle(fontWeight: FontWeight.w600)),
        actions: [
          IconButton(
            tooltip: 'Receipts',
            icon: const Icon(Icons.receipt_outlined),
            onPressed: () => showReceipts(context),
          ),
          IconButton(
            tooltip: 'History',
            icon: const Icon(Icons.receipt_long_outlined),
            onPressed: () => AppRouter.push(context, AppRouter.walletHistory),
          ),
          const SizedBox(width: 4),
        ],
      ),
      body: Consumer<CreditsProvider>(
        builder: (context, credits, _) {
          if (credits.isLoading && !credits.hasLoadedOnce) {
            return const Loading();
          }

          // A wallet that never loaded is not an empty one. Showing 0 Barya
          // and "no packages" over a failed request reads as money gone.
          if (!credits.hasLoadedOnce && credits.error != null) {
            return RefreshIndicator(
              onRefresh: credits.refresh,
              child: ListView(
                padding: const EdgeInsets.all(32),
                children: [
                  const SizedBox(height: 48),
                  const Icon(Icons.account_balance_wallet_outlined,
                      size: 48, color: AppColors.neutral400),
                  const SizedBox(height: 12),
                  Text(
                    'Your wallet could not be loaded. ${credits.error}',
                    textAlign: TextAlign.center,
                    style: const TextStyle(color: AppColors.neutral600, height: 1.4),
                  ),
                  const SizedBox(height: 12),
                  Center(
                    child: TextButton(
                      onPressed: credits.refresh,
                      child: const Text('Try Again'),
                    ),
                  ),
                ],
              ),
            );
          }

          return RefreshIndicator(
            onRefresh: () async {
              await credits.refresh();
              await credits.loadHistory();
            },
            child: ListView(
              padding: const EdgeInsets.fromLTRB(16, 16, 16, 32),
              children: [
                _balanceCard(credits),
                if (credits.claimableWelcome > 0) ...[
                  const SizedBox(height: 12),
                  _claimCard(
                    type: 'welcome',
                    amount: credits.claimableWelcome,
                    title: 'Welcome Gift',
                    subtitle: 'For joining KAYA',
                    needsVerification: credits.claimNeedsVerification,
                  ),
                ],
                if (credits.claimableMonthly > 0) ...[
                  const SizedBox(height: 12),
                  _claimCard(
                    type: 'monthly',
                    amount: credits.claimableMonthly,
                    title: 'Free This Month',
                    subtitle: 'Yours every month',
                    needsVerification: credits.claimNeedsVerification,
                  ),
                ],
                const SizedBox(height: 22),
                Text('Top Up', style: _sectionStyle),
                const SizedBox(height: 12),
                TopUpSection(
                  packages: credits.packages,
                  rows: credits.comparison,
                  hasToppedUp: credits.hasToppedUp,
                  passUntil: credits.passUntil,
                  passSteps: credits.passSteps,
                  buying: _buying,
                  onBuy: _buy,
                  priceFor: credits.playPrice,
                  note: credits.usesGcash
                      ? 'Paid by QR with GCash, Maya or your bank app. Send your receipt and the Barya is added at once.'
                      : 'Top-ups are free while KAYA is in testing. No payment is taken.',
                ),
                const SizedBox(height: 26),
                // The newest few only. The full history, with this month's
                // totals and the filter, is its own screen.
                Row(
                  children: [
                    Expanded(child: Text('Recent', style: _sectionStyle)),
                    if (credits.entries.isNotEmpty)
                      TextButton(
                        onPressed: () =>
                            AppRouter.push(context, AppRouter.walletHistory),
                        style: TextButton.styleFrom(
                          foregroundColor: AppColors.primary,
                          padding: EdgeInsets.zero,
                          minimumSize: const Size(0, 0),
                          tapTargetSize: MaterialTapTargetSize.shrinkWrap,
                          textStyle: const TextStyle(
                              fontSize: 13, fontWeight: FontWeight.w600),
                        ),
                        child: const Text('See All'),
                      ),
                  ],
                ),
                const SizedBox(height: 10),
                WalletHistory(
                  entries: credits.entries,
                  loading: credits.isHistoryLoading,
                  failed: credits.historyFailed,
                  previewRows: 3,
                ),
                // When Barya comes back, where the question is asked.
                const SizedBox(height: 8),
                Center(
                  child: TextButton(
                    onPressed: () => showKayaPopup(
                      context,
                      tall: true,
                      builder: (_) => const LegalScreen(openSection: LegalDocuments.refundsSection),
                    ),
                    style: TextButton.styleFrom(
                      foregroundColor: AppColors.neutral600,
                      textStyle: const TextStyle(fontSize: 13, fontWeight: FontWeight.w500),
                    ),
                    child: const Text('Refund Policy'),
                  ),
                ),
              ],
            ),
          );
        },
      ),
    );
  }

  static const _sectionStyle = TextStyle(
    fontSize: 16,
    fontWeight: FontWeight.w600,
    color: AppColors.neutral900,
  );

  Widget _balanceCard(CreditsProvider credits) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(22),
      decoration: BoxDecoration(
        color: AppColors.primary,
        borderRadius: BorderRadius.circular(12),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Text(
                'Your Balance',
                style: TextStyle(fontSize: 13, color: Colors.white.withValues(alpha: 0.8)),
              ),
              const SizedBox(width: 6),
              HintBubble(
                iconColor: Colors.white.withValues(alpha: 0.8),
                text: 'KAYA credit. Applying, inviting and boosting cost a few.',
              ),
            ],
          ),
          const SizedBox(height: 8),
          Row(
            crossAxisAlignment: CrossAxisAlignment.center,
            children: [
              const Icon(Credits.icon, color: Colors.white, size: 30),
              const SizedBox(width: 10),
              Text(
                '${credits.balance}',
                style: const TextStyle(
                  fontSize: 38,
                  fontWeight: FontWeight.bold,
                  color: Colors.white,
                  height: 1,
                ),
              ),
              const SizedBox(width: 8),
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text(
                  Credits.plural,
                  style: TextStyle(
                    fontSize: 17,
                    color: Colors.white.withValues(alpha: 0.9),
                  ),
                ),
              ),
            ],
          ),
          if (credits.monthlyGrant > 0) ...[
            const SizedBox(height: 12),
            Text(
              'You get ${credits.monthlyGrant} free every month.',
              style: TextStyle(fontSize: 12.5, color: Colors.white.withValues(alpha: 0.85)),
            ),
          ],
        ],
      ),
    );
  }

  /*
      The free credits, waiting to be collected.

      A claim button rather than a silent deposit. Credits that appear on their
      own are credits nobody notices — the balance is simply bigger than it
      was, which reads as an accounting detail. Pressing something and watching
      the number jump is the same twenty credits and an entirely different
      feeling, and it is the only moment the app gets to say that free credits
      exist at all.

      Hidden completely when there is nothing owed, so it never becomes a dead
      button sitting there greyed out.

      An unverified account keeps the card and loses the Claim button, which
      becomes Verify and opens the verification screen. It is deliberately not
      a disabled Claim: a greyed button that refuses to say why is the inert
      control this project does not allow, and the gift is the best reason
      anybody has to finish verifying — so the card names the amount and then
      offers the one action that unlocks it.
  */
  Widget _claimCard({
    required String type,
    required int amount,
    required String title,
    required String subtitle,
    bool needsVerification = false,
  }) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.fromLTRB(18, 16, 18, 16),
      decoration: BoxDecoration(
        color: AppColors.success.withValues(alpha: 0.09),
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: AppColors.success.withValues(alpha: 0.35)),
      ),
      child: Row(
        children: [
          const Icon(Icons.card_giftcard, color: AppColors.success, size: 26),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  '$title  ·  $amount ${Credits.plural}',
                  style: const TextStyle(
                    fontSize: 15,
                    fontWeight: FontWeight.w700,
                    color: AppColors.neutral900,
                  ),
                ),
                const SizedBox(height: 2),
                Text(
                  needsVerification ? 'Verify your account to claim it' : subtitle,
                  style: const TextStyle(fontSize: 12.5, color: AppColors.neutral600),
                ),
              ],
            ),
          ),
          ElevatedButton(
            /*
                Through the same gate as everything else.

                This pushed the upload screen directly, so an account whose
                documents were already under review was sent to submit them a
                second time. ensureVerified knows the difference between
                "nothing sent" and "waiting on us" and says so.
            */
            onPressed: needsVerification
                ? () => ensureVerified(context, action: 'claim your Barya')
                : (_claiming != null ? null : () => _claim(type)),
            style: ElevatedButton.styleFrom(
              backgroundColor: AppColors.success,
              foregroundColor: Colors.white,
              padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 11),
            ),
            child: _claiming == type
                ? const SmallSpinner.white()
                : Text(
                    needsVerification ? 'Verify' : 'Claim',
                    style: const TextStyle(fontWeight: FontWeight.w700),
                  ),
          ),
        ],
      ),
    );
  }
}
